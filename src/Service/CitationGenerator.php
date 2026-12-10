<?php

declare(strict_types=1);

namespace Drupal\flat_citation\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\flat_browser\SolrConnector;
use Drupal\node\NodeInterface;
use Drupal\flat_browser\Service\IndexedNode;
use Drupal\flat_browser\Service\IndexedRepository;
use Drupal\flat_browser\Service\CmdiDateParser;
use Drupal\search_api\Processor\ProcessorPropertyInterface;
use Seboettg\CiteProc\CiteProc;
use Seboettg\CiteProc\StyleSheet;
use Symfony\Component\Serializer\Encoder\EncoderInterface;
use Psr\Log\LoggerInterface;

/** Builds citations from normalized CMDI metadata and indexed hierarchy. */
final class CitationGenerator {
  use StringTranslationTrait;

  private static array $styleCache = [];
  public const DEFAULT_FIELD_MAPPINGS = [
    'title' => ['citation_title', 'field_full_title', 'field_alt_title'],
    'authors' => ['citation_authors', 'fedora_filtered_contributors', 'field_linked_agent_name'],
    'date' => ['citation_date', 'creation_date', 'field_edtf_date_created'],
    'persistent_identifier' => ['citation_persistent_identifier'],
    'comment' => ['citation_comment'],
    'isbn' => ['field_isbn'],
    'edition' => ['field_edition'],
    'oclc_number' => ['field_oclc_number'],
    'related_authors' => ['related_citation_authors'],
    'related_date' => ['related_citation_date'],
    'related_title' => ['related_citation_title'],
    'related_publication' => ['related_citation_publication'],
    'related_publisher' => ['related_citation_publisher'],
    'related_persistent_identifier' => ['related_citation_persistent_identifier'],
    'related_comment' => ['related_citation_comment'],
  ];
  private const STYLES = [
    'apa' => 'APA (7th edition)',
    'modern-language-association' => 'MLA (9th edition)',
    'chicago-author-date' => 'Chicago (author-date, 18th edition)',
    'american-medical-association' => 'AMA (11th edition)',
    'vancouver' => 'Vancouver',
    'ieee' => 'IEEE',
  ];

  /**
   * Longest reuse of a generated citation (seconds).
   *
   * Cache tags cover Search API indexing, node saves, the hierarchy and the
   * settings; this bounds what they cannot report, such as a Solr outage the
   * index reader returns as "no result".
   */
  public const CACHE_SECONDS = 3600;

  /**
   * Reuse of an empty or incomplete result, which may be a transient failure.
   */
  public const RETRY_SECONDS = 300;

  /**
   * Distinct descendant values read per field for a collection citation.
   *
   * One more is requested to detect truncation: authors are then limited to
   * the first values (by index order); a truncated date facet is not used
   * for the date range, which then comes from the paired date-bound stats.
   */
  public const COLLECTION_FACET_LIMIT = 500;

  /** Whether a Solr query failed while building the current citation. */
  private bool $incomplete = FALSE;

  public function __construct(private readonly ConfigFactoryInterface $configFactory, private readonly LoggerInterface $logger, private readonly TimeInterface $time, private readonly EntityTypeManagerInterface $entityTypeManager, private readonly EncoderInterface $bibtexEncoder, private readonly EncoderInterface $risEncoder, private readonly SolrConnector $solrConnector, private readonly ?IndexedRepository $indexedRepository = NULL, private readonly ?CacheBackendInterface $cache = NULL, private readonly ?LanguageManagerInterface $languageManager = NULL) {}

  /**
   * Like generate(), but reuses the markup across requests.
   *
   * FLAT Browser builds the citation block directly (outside the render
   * cache), so the markup is cached here, per object, path, Solr visibility
   * identity, language and UTC day (the CSL "accessed" date). The
   * cacheability generate() collected is stored with it and applied to
   * $cacheability on every call. The max-age never passes the end of the UTC
   * day or CACHE_SECONDS, and is RETRY_SECONDS after an empty or incomplete
   * lookup; failed lookups are not cached.
   */
  public function generateCached(string $fid, string $currentPath, CacheableMetadata $cacheability): string {
    $now = $this->time->getRequestTime();
    $cacheability->mergeCacheMaxAge(min(self::CACHE_SECONDS, 86400 - $now % 86400));
    if (!$this->cache) {
      return $this->generate($fid, $currentPath, $cacheability);
    }
    $cid = 'flat_citation:markup:1:' . hash('sha256', serialize([
      $fid, $currentPath, $this->solrConnector->getVisibilityCacheKey(),
      $this->languageManager?->getCurrentLanguage()->getId(), gmdate('Y-m-d', $now),
    ]));
    $cached = $this->cache->get($cid);
    if ($cached && is_array($cached->data) && isset($cached->data['markup'], $cached->data['tags'], $cached->data['expire'])) {
      $cacheability->addCacheTags($cached->data['tags']);
      $cacheability->mergeCacheMaxAge(max(1, $cached->data['expire'] - $now));
      return $cached->data['markup'];
    }
    $collected = new CacheableMetadata();
    $markup = $this->generate($fid, $currentPath, $collected);
    $cacheability->addCacheableDependency($collected);
    $maxAge = $cacheability->getCacheMaxAge();
    if ($maxAge > 0) {
      $this->cache->set($cid, ['markup' => $markup, 'tags' => $collected->getCacheTags(), 'expire' => $now + $maxAge], $now + $maxAge, $collected->getCacheTags());
    }
    return $markup;
  }

  public function generate(string $fid, string $currentPath = '', ?CacheableMetadata $cache = NULL): string {
    $indexId = $this->searchApiIndexId();
    $this->incomplete = FALSE;
    $cache?->addCacheableDependency($this->configFactory->get('flat_citation.settings'));
    $cache?->addCacheableDependency($this->configFactory->get('flat_browser.settings'));
    $cache?->addCacheableDependency($this->configFactory->get('system.site'));
    // Every input below comes from the Search API index. Indexing invalidates
    // search_api_list:<index> (also once changed visibility or hierarchy is
    // reindexed); the other tags cover saves before they are reindexed.
    $cache?->addCacheTags(['search_api_list:' . $indexId, 'config:search_api.index.' . $indexId, 'node_list', 'flat_browser_hierarchy', 'config:flat_permissions.settings']);
    if ($this->shouldHide($currentPath) || !$this->indexedRepository) return '';
    try {
      $current = $this->indexedRepository->byFid($fid, $indexId);
      if (!$current) {
        // Not indexed, not visible, or Solr could not be reached.
        $cache?->mergeCacheMaxAge(self::RETRY_SECONDS);
        return '';
      }
      $nodes = $this->indexedRepository->ancestry($current, $indexId);
      $metadata = $this->metadataFromDocuments($nodes);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Unable to obtain indexed citation: @message', ['@message' => $e->getMessage()]);
      $cache?->mergeCacheMaxAge(0);
      return '';
    }
    $cache?->addCacheTags(array_map(static fn($node) => 'node:' . $node->id(), $nodes));
    $kind = $this->kind($current);
    if ($kind === 'collection' && !$this->hasCmdi($this->forNode($current, $metadata))) return '';
    $currentData = $this->forNode($current, $metadata);
    $title = $this->mappedFirst($currentData, 'title') ?: $current->label();
    [$authorValues, $date] = $this->citationDetails($nodes, $metadata, $kind, $indexId);
    if ($this->incomplete) $cache?->mergeCacheMaxAge(self::RETRY_SECONDS);
    $authors = implode('; ', $authorValues);
    $url = $this->mappedFirst($currentData, 'persistent_identifier') ?: ($currentPath ?: '/islandora/object/' . rawurlencode($fid));
    $collection = $this->topCmdiCollection($nodes, $metadata);
    $top = $kind === 'collection' && $collection && (string) $collection->id() === (string) $current->id();
    $collectionTitle = $collection ? ($this->mappedFirst($this->forNode($collection, $metadata), 'title') ?: $collection->label()) : '';
    $bundle = $kind === 'file' ? $this->nearestAncestorOfKind($nodes, 'bundle') : NULL;
    $bundleTitle = $bundle ? ($this->mappedFirst($this->forNode($bundle, $metadata), 'title') ?: $bundle->label()) : '';
    if ($title === '') return $this->noCitation();

    $objectTitle = match (TRUE) {
      $kind === 'file' && $collectionTitle !== '' && $bundleTitle !== '' => 'File "' . $title . '" in collection "' . $collectionTitle . '", bundle "' . $bundleTitle . '"',
      $kind === 'file' && $collectionTitle !== '' => 'File "' . $title . '" in collection "' . $collectionTitle . '"',
      $kind === 'file' && $bundleTitle !== '' => 'File "' . $title . '" in bundle "' . $bundleTitle . '"',
      $kind === 'file' => 'File "' . $title . '"',
      $top => 'Collection "' . $title . '"',
      $collectionTitle === '' => 'Item "' . $title . '"',
      default => 'Item "' . $title . '" in collection "' . $collectionTitle . '"',
    };
    $comment = $this->mappedAncestorFirst($nodes, $metadata, 'comment');
    $publisher = (string) $this->configFactory->get('system.site')->get('name');
    $record = $this->cslRecord($objectTitle, $authors, $date, $url, $publisher, $currentData, array_map(static fn($node) => (string) $node->id(), $nodes));
    $styleRecord = $this->styleRecord($record);

    $outputs = [];
    foreach (self::STYLES as $styleFile => $label) {
      try {
        $styleId = pathinfo($styleFile, PATHINFO_FILENAME);
        $style = $this->citationStyle($styleFile, $record);
        $processor = new CiteProc($style, 'en-US');
        $rendered = $processor->render([$styleRecord], 'bibliography');
        if ($rendered !== '') $outputs[$styleId] = ['label' => $label, 'markup' => Xss::filterAdmin($rendered), 'text' => html_entity_decode(trim(strip_tags($rendered)), ENT_QUOTES | ENT_HTML5, 'UTF-8')];
      }
      catch (\Throwable $e) {
        $this->logger->warning('Unable to render citation style @style: @message', ['@style' => $styleId, '@message' => $e->getMessage()]);
      }
    }
    $bibtex = $this->bibtexRecord($record, $objectTitle, $date, $publisher, $url, $currentData);
    if ($bibtex !== '') $outputs['bibtex'] = ['label' => 'BibTeX', 'markup' => '<pre>' . $this->escape($bibtex) . '</pre>', 'text' => $bibtex];
    $cslJson = $this->cslJson($record);
    if ($cslJson !== '') $outputs['csl-json'] = ['label' => 'CSL JSON', 'markup' => '<pre>' . $this->escape($cslJson) . '</pre>', 'text' => $cslJson];
    $ris = $this->risRecord($record, $date, $publisher, $url, $currentData);
    if ($ris !== '') $outputs['ris'] = ['label' => 'RIS', 'markup' => '<pre>' . $this->escape($ris) . '</pre>', 'text' => $ris];
    if (!$outputs) return $this->noCitation();
    $firstFormat = isset($outputs['apa']) ? 'apa' : array_key_first($outputs);
    $controls = '<div class="flat-citation-controls"><label><span>' . $this->escape((string) $this->t('Citation format')) . '</span><select class="flat-citation-format">';
    foreach ($outputs as $format => $output) $controls .= '<option value="' . $this->escape($format) . '"' . ($format === $firstFormat ? ' selected' : '') . '>' . $this->escape($output['label']) . '</option>';
    $controls .= '</select></label><button type="button" class="flat-citation-copy">' . $this->escape((string) $this->t('Copy citation')) . '</button><span class="flat-citation-copy-status" aria-live="polite"></span></div>';
    $result = '<div class="flat-citation-output"><h2>' . $this->escape((string) $this->t('Citation')) . '</h2><div class="flat-citation-variants">';
    foreach ($outputs as $format => $output) {
      $hidden = $format === $firstFormat ? '' : ' hidden';
      $result .= '<div class="flat-citation-variant" data-citation-format="' . $this->escape($format) . '" data-citation-text="' . $this->escape($output['text']) . '"' . $hidden . '>' . $output['markup'] . '</div>';
    }
    $result .= '</div>';
    if ($comment !== '') $result .= '<p class="comment">' . $this->escape($comment) . '</p>';
    if ($authors === '') $result .= '<p class="flat-citation-note"><i><small>' . $this->escape((string) $this->t('Author information could not be extracted automatically for this resource.')) . '</small></i></p>';
    if ($related = $this->relatedCitation($nodes, $metadata)) $result .= '<p>' . $this->escape((string) $this->t('When using this resource, please cite the following publication as well:')) . '</p><p>' . $related . '</p>';
    if ($relatedComment = $this->mappedAncestorFirst($nodes, $metadata, 'related_comment')) $result .= '<p class="comment">' . $this->escape($relatedComment) . '</p>';
    return $result . $controls . '</div>';
  }

  /** Builds the CSL-JSON item rendered by citeproc-php. */
  private function cslRecord(string $objectTitle, string $authors, string $date, string $url, string $publisher, array $metadata, array $nameContext = []): array {
    $dateParts = $this->dateRangeParts($date);
    $record = [
      'id' => 'flat-citation',
      'type' => 'webpage',
      'title' => $objectTitle,
      'author' => $this->parseAuthors($authors, $nameContext),
      'publisher' => $publisher,
      'URL' => $url,
      'accessed' => ['date-parts' => [[gmdate('Y', $this->time->getRequestTime()), gmdate('n', $this->time->getRequestTime()), gmdate('j', $this->time->getRequestTime())]]],
    ];
    // Repository convention: collection/creation dates occupy the citation-date
    // slot, including in structured exports; they do not assert publication.
    if ($dateParts) $record['issued'] = ['date-parts' => $dateParts];
    if ($value = $this->mappedFirst($metadata, 'isbn')) $record['ISBN'] = $value;
    if ($value = $this->mappedFirst($metadata, 'edition')) $record['edition'] = $value;
    if ($value = $this->mappedFirst($metadata, 'oclc_number')) $record['call-number'] = $value;
    return $record;
  }

  /** Adapt styles to citeproc-php without changing source dates or exports. */
  private function citationStyle(string $styleFile, array $record): string {
    $parts = $record['issued']['date-parts'] ?? [];
    $yearRange = count($parts) === 2 && count($parts[0]) === 1 && count($parts[1]) === 1;
    $archivalOnline = ($record['type'] ?? '') === 'webpage' && in_array($styleFile, ['ieee', 'american-medical-association'], TRUE);
    $key = $styleFile . ($yearRange ? ':year-range' : ':standard') . ($archivalOnline ? ':archival-online' : '');
    if (isset(self::$styleCache[$key])) return self::$styleCache[$key];
    // Webpage records have no pages; this renderer cannot parse Chicago's enum.
    $style = str_replace(' page-range-format="chicago-16"', '', StyleSheet::loadStyleSheet($styleFile));
    if ($yearRange || $archivalOnline) {
      $document = new \DOMDocument();
      $document->loadXML($style);
      $xpath = new \DOMXPath($document);
      $xpath->registerNamespace('csl', 'http://purl.org/net/xbiblio/csl');
      if ($archivalOnline) {
        if ($styleFile === 'ieee') {
          $branch = '//csl:bibliography/csl:layout/csl:choose/csl:else-if[@type="webpage post-weblog post"]/csl:group';
          // The stock webpage branch omits the citation date. Preserve the
          // repository's collection year/range alongside its repository name.
          foreach ($xpath->query($branch) as $group) {
            $date = $document->createElementNS('http://purl.org/net/xbiblio/csl', 'date');
            $date->setAttribute('variable', 'issued');
            $part = $document->createElementNS('http://purl.org/net/xbiblio/csl', 'date-part');
            $part->setAttribute('name', 'year');
            $date->appendChild($part);
            $group->appendChild($date);
          }
        }
        else {
          $branch = '//csl:bibliography/csl:layout/csl:choose/csl:else-if[@type="webpage post post-weblog"]';
        }
        // These webpage branches expect the site in container-title. The
        // repository is supplied as publisher; adjust just these branches to
        // retain it without duplicating it in the other four styles.
        foreach ($xpath->query($branch . '/csl:text[@variable="container-title"]') as $site) $site->setAttribute('variable', 'publisher');
      }
      if ($yearRange) {
        // Suppress separators for absent month/day parts in year-only ranges.
        foreach ($xpath->query('//csl:date[@variable="issued"]') as $date) {
          if ($date->hasAttribute('form')) $date->setAttribute('date-parts', 'year');
          foreach ($xpath->query('csl:date-part[@name!="year"]', $date) as $part) $date->removeChild($part);
          if (!$date->hasAttribute('form') && !$xpath->query('csl:date-part', $date)->length) $date->parentNode->removeChild($date);
        }
      }
      $style = $document->saveXML();
    }
    return self::$styleCache[$key] = $style;
  }

  /** Adapts literal names for the installed citeproc-php renderer only. */
  private function styleRecord(array $record): \stdClass {
    // This citeproc version ignores literal names. An undivided family value
    // with no given name displays the full string without initials/inversion.
    // Keep this compatibility representation out of all exported records.
    foreach ($record['author'] as &$name) {
      if (isset($name['literal'])) $name = ['family' => $name['literal'], 'given' => ''];
    }
    unset($name);
    // citeproc-php expects CSL items and nested name/date data as objects.
    return json_decode(json_encode($record, JSON_THROW_ON_ERROR), FALSE, 512, JSON_THROW_ON_ERROR);
  }

  /** Only reviewed name interpretations affect citations and their exports. */
  private function parseAuthors(string $authors, array $context = []): array {
    $interpreter = new NameInterpreter(['name_overrides' => $this->configFactory->get('flat_citation.settings')->get('name_overrides') ?? []]);
    return array_map(static fn(string $name): array => $interpreter->cslName($name, $context), NameInterpreter::names($authors));
  }

  /** @param list<NodeInterface> $nodes @param array<string, array<string, list<string>>> $metadata @param list<string> $fields @return list<string> */
  private function valuesFromAncestors(array $nodes, array $metadata, array $fields): array {
    foreach ($fields as $field) foreach ($nodes as $node) {
      $data = $this->forNode($node, $metadata);
      if (!empty($data[$field])) return $data[$field];
    }
    return [];
  }

  /** Resolve collection overrides before aggregating automatic descendant data. */
  private function citationDetails(array $nodes, array $metadata, string $kind, string $indexId): array {
    $authors = $this->mappedAncestorValues($nodes, $metadata, 'authors');
    $date = $this->citationDate($nodes, $metadata);
    if ($kind !== 'collection') return [$authors, $date];
    $mappings = $this->fieldMappings();
    try {
      $index = $this->entityTypeManager->getStorage('search_api_index')->load($indexId);
      $fields = $index ? $index->getFields() : [];
      // Keep custom mappings authoritative, and recognize aliases of the
      // standard automatic fields by their Search API property path.
      $automatic = [
        'authors' => ['fedora_filtered_contributors', 'field_linked_agent_name'],
        'date' => ['creation_date', 'field_edtf_date_created', ...$this->dateBoundFields()],
      ];
      $overrides = []; $facets = [];
      foreach (['authors', 'date'] as $element) {
        $overrideFields = [];
        foreach ($mappings[$element] as $fieldId) {
          $property = isset($fields[$fieldId]) ? $fields[$fieldId]->getPropertyPath() : $fieldId;
          if (!in_array($fieldId, $automatic[$element], TRUE) && !in_array($property, $automatic[$element], TRUE)) $overrideFields[] = $fieldId;
          // Descendant citation overrides belong to those items, not to their
          // enclosing collection. Only aggregate automatic or custom fields.
          $isBound = $element === 'date' && (in_array($fieldId, $this->dateBoundFields(), TRUE) || in_array($property, $this->dateBoundFields(), TRUE));
          if (!$isBound && $fieldId !== 'citation_' . $element && $property !== 'citation_' . $element) $facets[$element][] = $fieldId;
        }
        $overrides[$element] = $this->valuesFromAncestors($nodes, $metadata, $overrideFields);
      }
      $needAuthors = (bool) $mappings['authors'] && !$overrides['authors'];
      $needDate = (bool) $mappings['date'] && !$overrides['date'];
      $aggregate = ($needAuthors || $needDate)
        ? $this->collectionMetadata($nodes[0], $indexId, $needAuthors ? ($facets['authors'] ?? []) : [], $needDate ? ($facets['date'] ?? []) : [], $needDate)
        : ['authors' => [], 'date' => ''];
      return [
        $overrides['authors'] ?: ($aggregate['authors'] ?: $authors),
        $overrides['date'][0] ?? ($aggregate['date'] ?: $date),
      ];
    }
    catch (\Throwable $e) {
      $this->logger->warning('Unable to obtain collection citation metadata: @message', ['@message' => $e->getMessage()]);
      $this->incomplete = TRUE;
      return [$authors, $date];
    }
  }

  /** Aggregate the entire visible subtree, independently of browser filters. */
  private function collectionMetadata(NodeInterface|IndexedNode $node, string $indexId, array $authorFields, array $dateFields, bool $needDate): array {
    $result = ['authors' => [], 'date' => ''];
    $connection = $this->solrConnector->getConnectionInfo($indexId);
    if (!$connection) return $result;
    $map = $connection['mapping'];
    $ancestorId = (string) ($this->configFactory->get('flat_browser.settings')->get('search_api_ancestor_field') ?: 'field_descendant_of');
    if (empty($map[$ancestorId])) {
      $this->logger->warning('Unable to aggregate collection citation metadata: the active Search API index has no ancestor mapping for @field.', ['@field' => $ancestorId]);
      return $result;
    }
    $filters = [
      ($map['status'] ?? 'bs_status') . ':true',
      $map[$ancestorId] . ':"' . $this->solrConnector->escapeSolrPhrase((string) $node->id()) . '"',
    ];
    $this->solrConnector->applyNamespaceFilter($filters, $connection);
    $this->solrConnector->applyVisibilityFilter($filters, $connection);
    $facetFields = [];
    foreach (array_merge($authorFields, $dateFields) as $field) if (isset($map[$field])) $facetFields[] = $map[$field];
    if ($facetFields) {
      // Bounded: a large subtree can hold many thousands of distinct values.
      $response = $this->collectionQuery($connection, [
        'q' => '*:*', 'rows' => 0, 'wt' => 'json', 'json.nl' => 'map',
        'facet' => 'true', 'facet.mincount' => 1, 'facet.limit' => self::COLLECTION_FACET_LIMIT + 1,
        'facet.sort' => 'index', 'facet.field' => array_values(array_unique($facetFields)),
      ], $filters);
      $facets = $response['facet_counts']['facet_fields'] ?? [];
      foreach ($authorFields as $field) {
        $values = isset($map[$field]) ? $this->facetValues($facets[$map[$field]] ?? []) : [];
        if ($values) { $result['authors'] = array_slice(array_values(array_unique($values)), 0, self::COLLECTION_FACET_LIMIT); break; }
      }
      foreach ($dateFields as $field) {
        $facet = isset($map[$field]) ? ($facets[$map[$field]] ?? []) : [];
        // A truncated (index-ordered) facet would understate the last year.
        if ($this->facetSize($facet) > self::COLLECTION_FACET_LIMIT) continue;
        if ($range = $this->collectionDateRange($this->facetValues($facet))) { $result['date'] = $range; break; }
      }
    }
    // The paired CMDI date fields also support collections whose legacy
    // creation_date field is not indexed. Require both bounds on each item.
    [$startId, $endId] = $this->dateBoundFields();
    if ($needDate && $result['date'] === '' && isset($map[$startId], $map[$endId])) {
      $pairFilters = array_merge($filters, [$map[$startId] . ':[* TO *]', $map[$endId] . ':[* TO *]']);
      $response = $this->collectionQuery($connection, [
        'q' => '*:*', 'rows' => 0, 'wt' => 'json', 'stats' => 'true',
        'stats.field' => array_values(array_unique([$map[$startId], $map[$endId]])),
      ], $pairFilters);
      $stats = $response['stats']['stats_fields'] ?? [];
      $start = $this->indexedDate((string) ($stats[$map[$startId]]['min'] ?? ''));
      $end = $this->indexedDate((string) ($stats[$map[$endId]]['max'] ?? ''));
      if ($start !== NULL && $end !== NULL && $start <= $end) {
        $result['date'] = $this->collectionDateRange([gmdate('Y-m-d', $start), gmdate('Y-m-d', $end)]);
      }
    }
    return $result;
  }

  /** A failed date query must not discard successful contributor aggregation. */
  private function collectionQuery(array $connection, array $parameters, array $filters): array {
    try {
      $response = $this->solrConnector->queryRaw($this->solrConnector->buildSolrUrl($connection['url'], $parameters, $filters), ['timeout' => 5]) ?? [];
      // SolrConnector reports transport errors as an array, not an exception.
      if (!$response || isset($response['error']) || isset($response['error_debug'])) $this->incomplete = TRUE;
      return $response;
    }
    catch (\Throwable $e) {
      $this->logger->warning('Unable to query collection citation metadata: @message', ['@message' => $e->getMessage()]);
      $this->incomplete = TRUE;
      return [];
    }
  }

  /** Number of values in a Solr facet (map or alternating value/count list). */
  private function facetSize(array $facet): int {
    return array_is_list($facet) ? intdiv(count($facet), 2) : count($facet);
  }

  /** Accept Solr's map and alternating value/count facet representations. */
  private function facetValues(array $facet): array {
    $values = [];
    if (array_is_list($facet)) {
      for ($i = 0; $i + 1 < count($facet); $i += 2) if ((int) $facet[$i + 1] > 0) $values[] = trim((string) $facet[$i]);
    }
    else {
      foreach ($facet as $value => $count) if ((int) $count > 0) $values[] = trim((string) $value);
    }
    return array_values(array_filter($values, static fn (string $value): bool => $value !== ''));
  }

  /** Turn valid descendant creation dates into one inclusive year range. */
  private function collectionDateRange(array $values): string {
    $years = [];
    foreach ($values as $value) {
      if ($period = CmdiDateParser::parse((string) $value)) {
        $years[] = (int) gmdate('Y', $period['start']);
        $years[] = (int) gmdate('Y', $period['end']);
      }
    }
    if (!$years || min($years) < 1 || max($years) > 9999) return '';
    return min($years) === max($years) ? (string) min($years) : min($years) . '-' . max($years);
  }

  /** Resolve explicit citation mappings first, then one node's paired CMDI dates. */
  private function citationDate(array $nodes, array $metadata): string {
    // An explicitly empty date mapping remains an instruction to omit the date.
    if (empty($this->fieldMappings()['date'])) return '';
    if ($date = $this->mappedAncestorFirst($nodes, $metadata, 'date')) return $date;
    [$startField, $endField] = $this->dateBoundFields();
    foreach ($nodes as $node) {
      $data = $this->forNode($node, $metadata);
      $starts = $data[$startField] ?? [];
      $ends = $data[$endField] ?? [];
      // Never combine different nodes or arbitrary values from multi-value dates.
      if (count($starts) !== 1 || count($ends) !== 1) continue;
      $start = $this->indexedDate((string) $starts[0]);
      $end = $this->indexedDate((string) $ends[0]);
      if ($start === NULL || $end === NULL || $start > $end) continue;
      $startYear = gmdate('Y', $start); $endYear = gmdate('Y', $end);
      if ((int) $startYear < 1 || (int) $endYear > 9999) continue;
      return $startYear === $endYear ? $startYear : $startYear . '-' . $endYear;
    }
    return '';
  }

  /** @return array{0: string, 1: string} */
  private function dateBoundFields(): array {
    $browser = $this->configFactory->get('flat_browser.settings');
    return [
      (string) ($browser->get('date_facet_start_field') ?: 'cmd_date_start'),
      (string) ($browser->get('date_facet_end_field') ?: 'cmd_date_end'),
    ];
  }

  /** Accept Search API timestamps or explicit UTC/offset Solr date strings. */
  private function indexedDate(string $value): ?int {
    if (preg_match('/^-?\d+$/D', $value)) {
      $timestamp = filter_var($value, FILTER_VALIDATE_INT);
      return $timestamp !== FALSE ? $timestamp : NULL;
    }
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D', $value, $m)) return NULL;
    if ((int) $m[1] < 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
      || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) return NULL;
    if ($m[7] !== 'Z' && ((int) substr($m[7], 1, 2) > 14 || (int) substr($m[7], 4, 2) > 59
      || ((int) substr($m[7], 1, 2) === 14 && substr($m[7], 4, 2) !== '00'))) return NULL;
    try { return (new \DateTimeImmutable($value))->getTimestamp(); }
    catch (\Exception) { return NULL; }
  }

  /** CSL represents an interval with two date-parts arrays. */
  private function dateRangeParts(string $date): array {
    if (preg_match('/^\s*(\d{4})\s*[-–\/]\s*(\d{4})\s*$/Du', $date, $m)) {
      $start = (int) $m[1]; $end = (int) $m[2];
      if ($start < 1 || $start > $end) return [];
      return $start === $end ? [[$start]] : [[$start], [$end]];
    }
    // Preserve both years of explicitly mapped ISO date intervals as well.
    if (str_contains($date, '/')) {
      $parts = explode('/', $date);
      if (count($parts) !== 2) return [];
      $start = $this->dateParts($parts[0]); $end = $this->dateParts($parts[1]);
      if (!$start || !$end) return [];
      $startOrder = [$start[0], $start[1] ?? 1, $start[2] ?? 1];
      $endOrder = [$end[0], $end[1] ?? 12, $end[2] ?? 31];
      if ($startOrder > $endOrder) return [];
      return $start === $end ? [$start] : [$start, $end];
    }
    $parts = $this->dateParts($date);
    return $parts ? [$parts] : [];
  }

  /** Year or year interval for formats without a structured interval date. */
  private function citationYears(string $date): string {
    $parts = $this->dateRangeParts($date);
    if (!$parts) return '';
    $first = (string) $parts[0][0]; $last = (string) end($parts)[0];
    return $first === $last ? $first : $first . '-' . $last;
  }

  /** Extracts a CSL date-parts array from an ISO/EDTF-like year value. */
  private function dateParts(string $date): array {
    if (!preg_match('/^\s*(-?\d{1,4})(?:-(\d{1,2})(?:-(\d{1,2}))?)?/u', $date, $matches)) return [];
    if ((int) $matches[1] === 0 || (!empty($matches[2]) && ((int) $matches[2] < 1 || (int) $matches[2] > 12))) return [];
    if (!empty($matches[3]) && !checkdate((int) ($matches[2] ?? 1), (int) $matches[3], abs((int) $matches[1]))) return [];
    $parts = [(int) $matches[1]];
    if (!empty($matches[2])) $parts[] = (int) $matches[2];
    if (!empty($matches[3])) $parts[] = (int) $matches[3];
    return $parts;
  }

  /** Serializes a compact BibTeX record through BibCite's encoder. */
  private function bibtexRecord(array $record, string $objectTitle, string $date, string $publisher, string $url, array $metadata): string {
    $bib = [
      'type' => 'misc',
      'reference' => 'flat-' . substr(hash('sha256', $url), 0, 12),
      'title' => $this->escapeBibtex($objectTitle),
      // Protect each literal name from BibTeX's own name/list parsing.
      'author' => array_map(fn (array $name): string => isset($name['literal']) ? '{' . $this->escapeBibtex($name['literal']) . '}' : $this->escapeBibtex(trim(($name['family'] ?? '') . ', ' . ($name['given'] ?? ''), ', ')), $record['author']),
      'year' => $this->citationYears($date),
      'publisher' => $this->escapeBibtex($publisher),
      'url' => $this->escapeBibtex($url),
    ];
    if ($value = $this->mappedFirst($metadata, 'isbn')) $bib['isbn'] = $this->escapeBibtex($value);
    if ($value = $this->mappedFirst($metadata, 'edition')) $bib['edition'] = $this->escapeBibtex($value);
    if ($value = $this->mappedFirst($metadata, 'oclc_number')) $bib['note'] = $this->escapeBibtex('OCLC ' . $value);
    $bib = array_filter($bib, static fn ($value): bool => $value !== '' && $value !== []);
    try { return trim($this->bibtexEncoder->encode($bib, 'bibtex')); }
    catch (\Throwable $e) { $this->logger->warning('Unable to serialize BibTeX citation: @message', ['@message' => $e->getMessage()]); return ''; }
  }

  /** Encodes the normalized citation record in CSL JSON. */
  private function cslJson(array $record): string {
    try {
      return json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Unable to encode CSL JSON citation: @message', ['@message' => $e->getMessage()]);
      return '';
    }
  }

  /** Encodes a reference-manager-friendly RIS record through BibCite. */
  private function risRecord(array $record, string $date, string $publisher, string $url, array $metadata): string {
    $ris = [
      'TY' => 'ELEC',
      'TI' => $record['title'],
      'AU' => array_map(static fn (array $name): string => $name['literal'] ?? trim(($name['family'] ?? '') . ', ' . ($name['given'] ?? ''), ', '), $record['author']),
      'PY' => (string) ($this->dateRangeParts($date)[0][0] ?? ''),
      'N1' => count($this->dateRangeParts($date)) === 2 ? 'Date range: ' . $this->citationYears($date) : '',
      'PB' => $publisher,
      'UR' => $url,
    ];
    if ($value = $this->mappedFirst($metadata, 'isbn')) $ris['SN'] = $value;
    if ($value = $this->mappedFirst($metadata, 'edition')) $ris['ET'] = $value;
    if ($value = $this->mappedFirst($metadata, 'oclc_number')) $ris['CN'] = 'OCLC ' . $value;
    $ris = array_filter($ris, static fn ($value): bool => $value !== '' && $value !== []);
    try { return trim($this->risEncoder->encode($ris, 'ris')); }
    catch (\Throwable $e) { $this->logger->warning('Unable to encode RIS citation: @message', ['@message' => $e->getMessage()]); return ''; }
  }

  private function escapeBibtex(string $value): string {
    return strtr($value, ['\\' => '\\textbackslash{}', '{' => '\\{', '}' => '\\}', '&' => '\\&', '%' => '\\%', '$' => '\\$', '#' => '\\#', '_' => '\\_']);
  }

  private function noCitation(): string { return '<h2>' . $this->escape((string) $this->t('Citation')) . '</h2>' . $this->escape((string) $this->t('A citation could not be generated automatically with the available metadata. Please contact the archive staff for help on how to cite this resource.')); }
  private function shouldHide(string $path): bool { return (bool) preg_match('/.*islandora\/object\/.+\/.+/', $path); }
  private function parent(NodeInterface|IndexedNode $node): NodeInterface|IndexedNode|null {
    if ($node instanceof IndexedNode) return $node->parent;
    $parent = $node->hasField('field_member_of') ? $node->get('field_member_of')->entity : NULL;
    return $parent instanceof NodeInterface ? $parent : NULL;
  }

  private function nodeFid(NodeInterface|IndexedNode $node): string {
    return $node instanceof IndexedNode ? $node->fid : (string) $node->get('field_fid')->value;
  }

  /** Converts already-fetched Solr documents to the citation field map. */
  private function metadataFromDocuments(array $nodes): array {
    $data = [];
    foreach ($nodes as $node) {
      foreach ($node->mapping as $id => $column) {
        if (is_string($column)) $data[$node->fid][$id] = $this->solrValues($node->document, $column);
      }
    }
    return $data;
  }

  /** @param list<NodeInterface> $nodes @return array<string, array<string, list<string>>> */
  private function indexedMetadata(array $nodes, string $indexId): array {
    $fids = array_values(array_unique(array_filter(array_map(
      static fn (NodeInterface $node): string => (string) $node->get('field_fid')->value,
      $nodes,
    ), static fn (string $fid): bool => $fid !== '')));
    if (!$fids) return [];
    try {
      $index = $this->entityTypeManager->getStorage('search_api_index')->load($indexId);
      if (!$index) return [];
      $connection = $this->solrConnector->getConnectionInfo($indexId);
      if (!$connection) return [];
      $map = $connection['mapping'];
      $fidFieldId = (string) ($this->configFactory->get('flat_browser.settings')->get('fid_field') ?: 'field_fid');
      $fidField = $map[$fidFieldId] ?? NULL;
      if (!$fidField) {
        $this->logger->warning('Unable to obtain citation metadata: the active Search API index has no FID mapping for @field.', ['@field' => $fidFieldId]);
        return [];
      }
      $cmdiFields = [];
      $properties = $index->getPropertyDefinitions(NULL);
      foreach ($index->getFields() as $fieldId => $field) {
        if ($field->getDatasourceId() !== NULL || $field->getPropertyPath() === 'grouping_id') continue;
        $property = $properties[$field->getPropertyPath()] ?? NULL;
        if ($property instanceof ProcessorPropertyInterface && $property->getProcessorId() === 'fedora_xml_metadata_processor' && isset($map[$fieldId])) {
          $cmdiFields[] = $fieldId;
        }
      }
      $requestedFields = array_unique(array_merge(['has_cmdi_metadata'], $cmdiFields, $this->dateBoundFields(), ...array_values($this->fieldMappings())));
      $fields = [$fidField];
      foreach ($requestedFields as $fieldId) if (isset($map[$fieldId])) $fields[] = $map[$fieldId];
      $fields = array_values(array_unique($fields));
      $quotedFids = array_map(
        fn (string $fid): string => '"' . $this->solrConnector->escapeSolrPhrase($fid) . '"',
        $fids,
      );
      $filters = [
        ($map['status'] ?? 'bs_status') . ':true',
        $fidField . ':(' . implode(' OR ', $quotedFids) . ')',
      ];
      $this->solrConnector->applyNamespaceFilter($filters, $connection);
      $this->solrConnector->applyVisibilityFilter($filters, $connection);
      $url = $this->solrConnector->buildSolrUrl($connection['url'], [
        'q' => '*:*',
        'fl' => implode(',', $fields),
        'rows' => max(10, count($fids) * 4),
        'wt' => 'json',
      ], $filters);
      $response = $this->solrConnector->queryRaw($url, ['timeout' => 5]);
      $wantedFids = array_fill_keys($fids, TRUE);
      $data = [];
      foreach (($response['response']['docs'] ?? []) as $document) {
        $fid = $this->solrValues($document, $fidField)[0] ?? '';
        if (!isset($wantedFids[$fid])) continue;
        foreach ($requestedFields as $field) {
          $values = isset($map[$field]) ? $this->solrValues($document, $map[$field]) : [];
          if ($values || !isset($data[$fid][$field])) $data[$fid][$field] = $values;
        }

      }
      return $data;
    }
    catch (\Throwable $e) { $this->logger->warning('Unable to obtain citation metadata: @message', ['@message' => $e->getMessage()]); return []; }
  }
  /** Returns the Search API index selected in FLAT Browser settings. */
  private function searchApiIndexId(): string {
    return (string) ($this->configFactory->get('flat_browser.settings')->get('search_api_index') ?: 'default_solr_index');
  }
  /** @return list<string> */
  private function solrValues(array $document, string $field): array {
    return array_values(array_filter(array_map('strval', (array) ($document[$field] ?? [])), static fn (string $value): bool => $value !== ''));
  }
  /** @return array<string, list<string>> */
  private function fieldMappings(): array {
    $configured = $this->configFactory->get('flat_citation.settings')->get('field_mappings') ?? [];
    if (!is_array($configured)) $configured = [];
    $mappings = self::DEFAULT_FIELD_MAPPINGS;
    foreach ($mappings as $element => $defaults) {
      if (isset($configured[$element]) && is_array($configured[$element])) {
        $mappings[$element] = array_values(array_filter($configured[$element], static fn ($value): bool => is_string($value) && $value !== ''));
      }
    }
    return $mappings;
  }
  /** @param array<string, list<string>> $metadata */
  private function mappedFirst(array $metadata, string $element): string {
    return $this->first($metadata, $this->fieldMappings()[$element] ?? []);
  }
  /** @param list<NodeInterface> $nodes @param array<string, array<string, list<string>>> $metadata @return list<string> */
  private function mappedAncestorValues(array $nodes, array $metadata, string $element): array {
    return $this->valuesFromAncestors($nodes, $metadata, $this->fieldMappings()[$element] ?? []);
  }
  /** @param list<NodeInterface> $nodes @param array<string, array<string, list<string>>> $metadata */
  private function mappedAncestorFirst(array $nodes, array $metadata, string $element): string {
    return $this->fromAncestors($nodes, $metadata, $this->fieldMappings()[$element] ?? []);
  }
  /** @param array<string, array<string, list<string>>> $metadata @return array<string, list<string>> */
  private function forNode(NodeInterface|IndexedNode $node, array $metadata): array { return $metadata[$this->nodeFid($node)] ?? []; }
  /** @param array<string, list<string>> $metadata */
  private function hasCmdi(array $metadata): bool {
    $value = strtolower(trim((string) ($metadata['has_cmdi_metadata'][0] ?? '')));
    return in_array($value, ['1', 'true', 'yes', 'on'], TRUE);
  }
  /** @param array<string, list<string>> $metadata @param list<string> $fields */
  private function first(array $metadata, array $fields): string { foreach ($fields as $field) if (!empty($metadata[$field][0])) return $metadata[$field][0]; return ''; }
  /** @param list<NodeInterface> $nodes @param array<string, array<string, list<string>>> $metadata @param list<string> $fields */
  private function fromAncestors(array $nodes, array $metadata, array $fields): string { foreach ($fields as $field) foreach ($nodes as $node) if ($value = $this->first($this->forNode($node, $metadata), [$field])) return $value; return ''; }
  private function kind(NodeInterface|IndexedNode $node): string { if ($node instanceof IndexedNode) return match (strtolower($node->model)) { 'collection', 'compound collection' => 'collection', 'compound object' => 'bundle', default => 'file' }; foreach ($node->get('field_model')->referencedEntities() as $model) { if (in_array($model->label(), ['Collection', 'Compound Collection'], TRUE)) return 'collection'; if ($model->label() === 'Compound Object') return 'bundle'; } return 'file'; }
  /** Highest visible CMDI-bearing collection, including across DC-only gaps. */
  private function topCmdiCollection(array $nodes, array $metadata): NodeInterface|IndexedNode|null {
    foreach (array_reverse($nodes) as $node) {
      if ($this->kind($node) === 'collection' && $this->hasCmdi($this->forNode($node, $metadata))) return $node;
    }
    return NULL;
  }
  /** @param list<NodeInterface> $nodes */
  private function nearestAncestorOfKind(array $nodes, string $kind): NodeInterface|IndexedNode|null { foreach (array_slice($nodes, 1) as $node) if ($this->kind($node) === $kind) return $node; return NULL; }
  /** @param list<NodeInterface> $nodes @param array<string, array<string, list<string>>> $metadata */
  private function relatedCitation(array $nodes, array $metadata): string {
    $authors = $this->mappedAncestorFirst($nodes, $metadata, 'related_authors'); $date = $this->mappedAncestorFirst($nodes, $metadata, 'related_date'); $title = $this->mappedAncestorFirst($nodes, $metadata, 'related_title'); $publication = $this->mappedAncestorFirst($nodes, $metadata, 'related_publication'); $publisher = $this->mappedAncestorFirst($nodes, $metadata, 'related_publisher'); $identifier = $this->mappedAncestorFirst($nodes, $metadata, 'related_persistent_identifier');
    if ($authors === '' || $date === '' || $title === '' || $publisher === '') return '';
    return $this->escape($authors) . ' (' . $this->escape($date) . '). ' . ($publication === '' ? '<i>' . $this->escape($title) . '</i>. ' : $this->escape($title) . '. <i>' . $this->escape($publication) . '</i>. ') . $this->escape($publisher) . '. ' . $this->escape($identifier);
  }
  private function escape(string $value): string { return Html::escape($value); }
}
