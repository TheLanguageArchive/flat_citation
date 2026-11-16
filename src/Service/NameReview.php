<?php

declare(strict_types=1);

namespace Drupal\flat_citation\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flat_browser\SolrConnector;

/** Extracts distinct indexed names and persists explicitly reviewed decisions. */
final class NameReview {
  public function __construct(private readonly ConfigFactoryInterface $configFactory, private readonly SolrConnector $solr) {}

  public function export(string $collection = '', ?string $order = NULL, array $fields = [], int $pageSize = 500): array {
    if ($collection !== '' && !preg_match('/^[1-9][0-9]*$/D', $collection)) throw new \InvalidArgumentException('Collection must be a positive Drupal node ID.');
    if ($order !== NULL && !in_array($order, NameInterpreter::ORDERS, TRUE)) throw new \InvalidArgumentException('Unknown name order.');
    if ($pageSize < 1 || $pageSize > 5000) throw new \InvalidArgumentException('Page size must be 1–5000.');
    $browser = $this->configFactory->get('flat_browser.settings');
    $settings = $this->configFactory->get('flat_citation.settings')->getRawData();
    $index = (string) ($browser->get('search_api_index') ?: 'default_solr_index');
    $connection = $this->solr->getConnectionInfo($index);
    if (!$connection) throw new \RuntimeException('The configured Search API index has no Solr connection.');
    $map = $connection['mapping'];
    $explicit = $fields !== [];
    $fields = array_values(array_unique($fields ?: ($settings['field_mappings']['authors'] ?? CitationGenerator::DEFAULT_FIELD_MAPPINGS['authors'])));
    if (!$fields) throw new \RuntimeException('No author fields configured. Supply --fields with indexed name field IDs.');
    $missing = array_values(array_filter($fields, static fn($field) => !isset($map[$field])));
    if ($explicit && $missing) throw new \InvalidArgumentException('Unknown indexed fields: ' . implode(', ', $missing));
    $fields = array_values(array_diff($fields, $missing));
    if (!$fields) throw new \RuntimeException('None of the configured author fields is indexed.');
    $filters = [($map['status'] ?? 'bs_status') . ':true'];
    if ($collection !== '') {
      $ancestor = (string) ($browser->get('search_api_ancestor_field') ?: 'field_descendant_of');
      if (!isset($map[$ancestor], $map['nid'])) throw new \RuntimeException('Collection export requires indexed ancestor and nid fields.');
      $filters[] = '(' . $map[$ancestor] . ':"' . $collection . '" OR ' . $map['nid'] . ':"' . $collection . '")';
    }
    $this->solr->applyNamespaceFilter($filters, $connection);
    $this->solr->applyVisibilityFilter($filters, $connection);
    $interpreter = new NameInterpreter($settings);
    $names = [];
    foreach ($fields as $field) {
      if (preg_match('/^t[ms]_/', $map[$field])) throw new \RuntimeException('Name export needs an exact-value string field; ' . $field . ' is a fulltext field. Index a string copy and select it with --fields.');
      for ($offset = 0; ; $offset += $pageSize) {
        $params = ['q' => '*:*', 'rows' => 0, 'wt' => 'json', 'json.nl' => 'map', 'facet' => 'true', 'facet.mincount' => 1, 'facet.sort' => 'index', 'facet.limit' => $pageSize, 'facet.offset' => $offset, 'facet.field' => [$map[$field]]];
        $response = $this->solr->queryRaw($this->solr->buildSolrUrl($connection['url'], $params, $filters), ['timeout' => 60]);
        if (!empty($response['error']) || !empty($response['error_debug']) || !empty($response['responseHeader']['partialResults']) || !isset($response['facet_counts']['facet_fields'][$map[$field]])) {
          throw new \RuntimeException('Incomplete or failed Solr name export for field ' . $field . '; no review file was produced.');
        }
        $values = $response['facet_counts']['facet_fields'][$map[$field]];
        if (!is_array($values)) throw new \RuntimeException('Invalid Solr facet response.');
        foreach ($values as $value => $count) {
          if (!is_numeric($count) || $count < 1) throw new \RuntimeException('Invalid Solr name count.');
          foreach (array_unique(NameInterpreter::names((string) $value)) as $name) {
            if (!isset($names[$name])) $names[$name] = $interpreter->interpret($name, $collection === '' ? [] : [$collection], $order) + ['source_counts' => []];
            $names[$name]['source_counts'][$field] = ($names[$name]['source_counts'][$field] ?? 0) + (int) $count;
          }
        }
        if (count($values) < $pageSize) break;
      }
    }
    uksort($names, 'strnatcasecmp');
    return ['format' => 'flat-citation-name-review-v1', 'index' => $index, 'collection' => $collection,
      'proposal_order' => $interpreter->orderFor($collection === '' ? [] : [$collection], $order),
      'fields' => $fields, 'unavailable_fields' => $missing,
      'notes' => 'Published names visible to the executing account, from the selected indexed fields. Counts sum source-value document frequencies per field, not unique people or exact document totals. Proposals remain pending until reviewed. Collection order rules apply only to the selected collection; use separate exports for different collection conventions.',
      'names' => array_values($names)];
  }

  /** Returns the number of reviewed decisions; dry-run is the default. */
  public function import(array $report, bool $apply = FALSE): int {
    $index = (string) ($this->configFactory->get('flat_browser.settings')->get('search_api_index') ?: 'default_solr_index');
    if (($report['index'] ?? '') !== $index) throw new \InvalidArgumentException('The review belongs to a different Search API index.');
    $overrides = NameInterpreter::reviewedOverrides($report);
    $config = $this->configFactory->getEditable('flat_citation.settings');
    $merged = $config->get('name_overrides') ?? [];
    foreach ($overrides as $override) {
      $merged = array_values(array_filter($merged, static fn(array $existing): bool => $existing['original'] !== $override['original'] || ($existing['collection'] ?? '') !== $override['collection']));
      $merged[] = $override;
    }
    if ($apply && $overrides) $config->set('name_overrides', $merged)->save();
    return count($overrides);
  }
}
