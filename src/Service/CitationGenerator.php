<?php

declare(strict_types=1);

namespace Drupal\flat_citation\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/** Builds citations from normalized CMDI metadata and the Drupal hierarchy. */
final class CitationGenerator {
  private const FIELDS = ['field_fid', 'has_cmdi_metadata', 'citation_authors', 'citation_comment', 'citation_date', 'citation_persistent_identifier', 'citation_title', 'creation_date', 'fedora_filtered_contributors', 'related_citation_authors', 'related_citation_comment', 'related_citation_date', 'related_citation_persistent_identifier', 'related_citation_publication', 'related_citation_publisher', 'related_citation_title'];

  public function __construct(private readonly ConfigFactoryInterface $configFactory, private readonly LoggerInterface $logger, private readonly TimeInterface $time, private readonly EntityTypeManagerInterface $entityTypeManager) {}

  public function generate(string $fid, string $currentPath = ''): string {
    if ($this->shouldHide($currentPath) || !($current = $this->nodeByFid($fid))) return '';
    $nodes = $this->nodeAncestors($current);
    $metadata = $this->indexedMetadata($nodes);
    if (!$this->hasCmdi($this->forNode($current, $metadata))) return '';

    $kind = $this->kind($current);
    $top = $kind === 'collection' && $this->isTopCmdiCollection($current, $metadata);
    $currentData = $this->forNode($current, $metadata);
    $title = $this->first($currentData, ['citation_title']) ?: $current->label();
    $authors = $this->fromAncestors($nodes, $metadata, ['citation_authors', 'fedora_filtered_contributors']);
    $date = $this->fromAncestors($nodes, $metadata, ['citation_date', 'creation_date']);
    $url = $this->first($currentData, ['citation_persistent_identifier']) ?: ($currentPath ?: '/islandora/object/' . rawurlencode($fid));
    $collection = $this->topCmdiCollection($nodes, $metadata);
    $collectionTitle = $collection ? ($this->first($this->forNode($collection, $metadata), ['citation_title']) ?: $collection->label()) : '';
    $bundle = $kind === 'file' ? $this->nearestAncestorOfKind($nodes, 'bundle') : NULL;
    $bundleTitle = $bundle ? ($this->first($this->forNode($bundle, $metadata), ['citation_title']) ?: $bundle->label()) : '';
    if ($date === '' || $title === '' || (!$top && $collectionTitle === '')) return $this->noCitation();

    $object = match (TRUE) {
      $kind === 'file' => 'File <i>"' . $this->escape($title) . '"</i> in collection "' . $this->escape($collectionTitle) . '", bundle "' . $this->escape($bundleTitle) . '"',
      $top => 'Collection <i>"' . $this->escape($title) . '"</i>',
      default => 'Item <i>"' . $this->escape($title) . '"</i> in collection "' . $this->escape($collectionTitle) . '"',
    };
    $result = '<h2>Citation</h2><div class="well citation"><p>' . $this->escape($authors ?: '[author(s)]') . ' (' . $this->escape($date) . '). ' . $object . '. ' . $this->escape((string) $this->configFactory->get('system.site')->get('name')) . '. <a href="' . $this->escape($url) . '" rel="noopener">' . $this->escape($url) . '</a>. (Accessed ' . $this->escape(gmdate('Y-m-d', $this->time->getRequestTime())) . ')</p>';
    if ($comment = $this->fromAncestors($nodes, $metadata, ['citation_comment'])) $result .= '<p class="comment">' . $this->escape($comment) . '</p>';
    if ($authors === '') $result .= '<p><i><small>Note: ' . $this->escape('Author information could not be extracted automatically for this resource.') . '</small></i></p>';
    if ($related = $this->relatedCitation($nodes, $metadata)) $result .= '<p>When using this resource, please cite the following publication as well:</p><p>' . $related . '</p>';
    if ($comment = $this->fromAncestors($nodes, $metadata, ['related_citation_comment'])) $result .= '<p class="comment">' . $this->escape($comment) . '</p>';
    return Xss::filterAdmin($result . '</div>');
  }

  private function noCitation(): string { return '<h2>Citation</h2>' . $this->escape('A citation could not be generated automatically with the available metadata. Please contact the archive staff for help on how to cite this resource.'); }
  private function shouldHide(string $path): bool { return (bool) preg_match('/.*islandora\/object\/.+\/.+/', $path); }
  private function nodeByFid(string $fid): ?NodeInterface {
    $ids = $this->entityTypeManager->getStorage('node')->getQuery()->accessCheck(FALSE)->condition('type', 'islandora_object')->condition('field_fid', $fid)->range(0, 1)->execute();
    $node = $ids ? $this->entityTypeManager->getStorage('node')->load((int) reset($ids)) : NULL;
    return $node instanceof NodeInterface ? $node : NULL;
  }
  /** @return list<NodeInterface> */
  private function nodeAncestors(NodeInterface $node): array {
    $nodes = []; $seen = [];
    while (!isset($seen[$node->id()])) { $nodes[] = $node; $seen[$node->id()] = TRUE; $parent = $this->parent($node); if (!$parent) break; $node = $parent; }
    return $nodes;
  }
  private function parent(NodeInterface $node): ?NodeInterface { $parent = $node->hasField('field_member_of') ? $node->get('field_member_of')->entity : NULL; return $parent instanceof NodeInterface ? $parent : NULL; }
  /** @param list<NodeInterface> $nodes @return array<string, array<string, list<string>>> */
  private function indexedMetadata(array $nodes): array {
    $fids = array_values(array_filter(array_map(fn (NodeInterface $node): string => (string) $node->get('field_fid')->value, $nodes)));
    if (!$fids) return [];
    try {
      $index = $this->entityTypeManager->getStorage('search_api_index')->load('default_solr_index');
      if (!$index) return [];
      $items = $index->query()->addCondition('field_fid', $fids, 'IN')->range(0, count($fids))->execute()->getResultItems();
      $data = [];
      foreach ($items as $item) { $fid = $this->values($item, 'field_fid')[0] ?? ''; if ($fid !== '') foreach (self::FIELDS as $field) $data[$fid][$field] = $this->values($item, $field); }
      return $data;
    }
    catch (\Throwable $e) { $this->logger->warning('Unable to obtain citation metadata: @message', ['@message' => $e->getMessage()]); return []; }
  }
  /** @return list<string> */
  private function values(object $item, string $field): array { try { return array_values(array_filter(array_map('strval', $item->getField($field)->getValues()), static fn (string $value): bool => $value !== '')); } catch (\Throwable) { return []; } }
  /** @param array<string, array<string, list<string>>> $metadata @return array<string, list<string>> */
  private function forNode(NodeInterface $node, array $metadata): array { return $metadata[(string) $node->get('field_fid')->value] ?? []; }
  /** @param array<string, list<string>> $metadata */
  private function hasCmdi(array $metadata): bool { return !empty($metadata['has_cmdi_metadata']); }
  /** @param array<string, list<string>> $metadata @param list<string> $fields */
  private function first(array $metadata, array $fields): string { foreach ($fields as $field) if (!empty($metadata[$field][0])) return $metadata[$field][0]; return ''; }
  /** @param list<NodeInterface> $nodes @param array<string, array<string, list<string>>> $metadata @param list<string> $fields */
  private function fromAncestors(array $nodes, array $metadata, array $fields): string { foreach ($nodes as $node) if ($value = $this->first($this->forNode($node, $metadata), $fields)) return $value; return ''; }
  private function kind(NodeInterface $node): string { foreach ($node->get('field_model')->referencedEntities() as $model) { if (in_array($model->label(), ['Collection', 'Compound Collection'], TRUE)) return 'collection'; if ($model->label() === 'Compound Object') return 'bundle'; } return 'file'; }
  /** @param array<string, array<string, list<string>>> $metadata */
  private function isTopCmdiCollection(NodeInterface $node, array $metadata): bool { $parent = $this->parent($node); return !$parent || !$this->hasCmdi($this->forNode($parent, $metadata)); }
  /** @param list<NodeInterface> $nodes @param array<string, array<string, list<string>>> $metadata */
  private function topCmdiCollection(array $nodes, array $metadata): ?NodeInterface { foreach ($nodes as $node) if ($this->kind($node) === 'collection' && $this->hasCmdi($this->forNode($node, $metadata)) && $this->isTopCmdiCollection($node, $metadata)) return $node; return NULL; }
  /** @param list<NodeInterface> $nodes */
  private function nearestAncestorOfKind(array $nodes, string $kind): ?NodeInterface { foreach (array_slice($nodes, 1) as $node) if ($this->kind($node) === $kind) return $node; return NULL; }
  /** @param list<NodeInterface> $nodes @param array<string, array<string, list<string>>> $metadata */
  private function relatedCitation(array $nodes, array $metadata): string {
    $authors = $this->fromAncestors($nodes, $metadata, ['related_citation_authors']); $date = $this->fromAncestors($nodes, $metadata, ['related_citation_date']); $title = $this->fromAncestors($nodes, $metadata, ['related_citation_title']); $publication = $this->fromAncestors($nodes, $metadata, ['related_citation_publication']); $publisher = $this->fromAncestors($nodes, $metadata, ['related_citation_publisher']); $identifier = $this->fromAncestors($nodes, $metadata, ['related_citation_persistent_identifier']);
    if ($authors === '' || $date === '' || $title === '' || $publisher === '') return '';
    return $this->escape($authors) . ' (' . $this->escape($date) . '). ' . ($publication === '' ? '<i>' . $this->escape($title) . '</i>. ' : $this->escape($title) . '. <i>' . $this->escape($publication) . '</i>. ') . $this->escape($publisher) . '. ' . $this->escape($identifier);
  }
  private function escape(string $value): string { return Html::escape($value); }
}
