<?php

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flat_browser\SolrConnector;
use Drupal\flat_browser\Service\IndexedNode;
use Drupal\flat_browser\Service\IndexedRepository;
use Drupal\flat_citation\Plugin\Block\FlatCitationBlock;
use Drupal\flat_citation\Service\CitationGenerator;
use Drupal\node\NodeInterface;
use Drupal\search_api\IndexInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\Encoder\EncoderInterface;

final class CollectionCitationTest extends TestCase {

  private function node(string $fid = 'collection:1', int $id = 42): NodeInterface {
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn($id);
    $node->method('label')->willReturn('Collection');
    $node->method('get')->willReturnCallback(static fn ($name) => $name === 'field_model'
      ? new class {
        public function referencedEntities(): array { return [new class { public function label(): string { return 'Collection'; } }]; }
      }
      : (object) ['value' => $fid]);
    $node->expects(self::never())->method('save');
    return $node;
  }

  private function invoke(CitationGenerator $generator, string $method, ...$args): mixed {
    return (new ReflectionMethod($generator, $method))->invoke($generator, ...$args);
  }

  private function generator(array $responses = [], array $mappings = [], array $browser = [], ?array $map = NULL, array $properties = [], ?array &$requests = NULL, ?NodeInterface $current = NULL, ?CacheBackendInterface $cache = NULL, string $visibility = 'a'): CitationGenerator {
    $config = $this->createMock(ConfigFactoryInterface::class);
    $config->method('get')->willReturnCallback(function ($name) use ($mappings, $browser) {
      $data = match ($name) {
        'flat_citation.settings' => ['field_mappings' => $mappings],
        'flat_browser.settings' => ['search_api_index' => 'archive', ...$browser],
        default => ['name' => 'Archive'],
      };
      $item = $this->createMock(ImmutableConfig::class);
      $item->method('get')->willReturnCallback(static fn ($key) => $data[$key] ?? NULL);
      $item->method('getCacheTags')->willReturn(['config:' . $name]);
      $item->method('getCacheContexts')->willReturn([]);
      $item->method('getCacheMaxAge')->willReturn(Cache::PERMANENT);
      return $item;
    });
    $fields = [];
    foreach ($properties as $fieldId => $property) {
      $field = $this->createMock(\Drupal\search_api\Item\FieldInterface::class);
      $field->method('getPropertyPath')->willReturn($property);
      $fields[$fieldId] = $field;
    }
    $index = $this->createMock(IndexInterface::class);
    $index->method('getFields')->willReturn($fields);
    $index->method('getPropertyDefinitions')->willReturn([]);
    $indexStorage = $this->createMock(EntityStorageInterface::class);
    $indexStorage->method('load')->with('archive')->willReturn($index);
    $nodeStorage = $this->createMock(EntityStorageInterface::class);
    if ($current) {
      $query = $this->createMock(\Drupal\Core\Entity\Query\QueryInterface::class);
      foreach (['accessCheck', 'condition', 'range'] as $method) $query->method($method)->willReturnSelf();
      $query->method('execute')->willReturn([42]);
      $nodeStorage->method('getQuery')->willReturn($query);
      $nodeStorage->method('load')->willReturn($current);
    }
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $entities->method('getStorage')->willReturnCallback(static fn ($type) => $type === 'node' ? $nodeStorage : $indexStorage);
    $connector = $this->createMock(SolrConnector::class);
    $connector->method('getConnectionInfo')->with('archive')->willReturn([
      'url' => 'http://example.invalid/solr/archive',
      'mapping' => $map ?? [
        'field_fid' => 'ss_fid', 'field_descendant_of' => 'im_ancestors',
        'citation_authors' => 'sm_citation_authors', 'citation_date' => 'ss_citation_date',
        'fedora_filtered_contributors' => 'sm_contributors', 'field_linked_agent_name' => 'sm_agents',
        'creation_date' => 'sm_dates', 'field_edtf_date_created' => 'ss_edtf',
        'cmd_date_start' => 'ds_start', 'cmd_date_end' => 'ds_end', 'has_cmdi_metadata' => 'bs_cmdi',
      ],
    ]);
    $connector->method('escapeSolrPhrase')->willReturnArgument(0);
    $connector->method('getVisibilityCacheKey')->willReturn($visibility);
    $connector->method('applyNamespaceFilter')->willReturnCallback(static function (&$filters) { $filters[] = 'index_id:archive'; });
    $connector->method('applyVisibilityFilter')->willReturnCallback(static function (&$filters) { $filters[] = 'visibility:allowed'; });
    $connector->method('buildSolrUrl')->willReturnCallback(static function ($url, $parameters, $filters) use (&$requests) {
      $requests[] = ['parameters' => $parameters, 'filters' => $filters];
      return $url;
    });
    $connector->method('queryRaw')->willReturnCallback(static function () use (&$responses) {
      $response = array_shift($responses);
      if ($response instanceof \Throwable) throw $response;
      return $response;
    });
    $encoder = $this->createMock(EncoderInterface::class);
    $encoder->method('encode')->willReturnCallback(static fn ($data) => json_encode($data));
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(strtotime('2026-10-12T12:00:00Z'));
    $repository = $this->createMock(IndexedRepository::class);
    if ($current) {
      $indexed = new IndexedNode('42', 'collection:1', 'Collection', 'Collection', NULL, [],
        ['bs_cmdi' => TRUE], ['has_cmdi_metadata' => 'bs_cmdi']);
      $repository->method('byFid')->willReturn($indexed);
      $repository->method('ancestry')->willReturn([$indexed]);
    }
    return new CitationGenerator($config, new NullLogger(), $time, $entities, $encoder, $encoder, $connector, $repository, $cache);
  }

  /** Cacheability merges validate context tokens through the container. */
  private function contextsContainer(): void {
    $contexts = $this->createMock(CacheContextsManager::class);
    $contexts->method('assertValidTokens')->willReturn(TRUE);
    $container = new ContainerBuilder();
    $container->set('cache_contexts_manager', $contexts);
    $container->set('string_translation', new \Drupal\Core\StringTranslation\TranslationManager(new \Drupal\Core\Language\LanguageDefault(['id' => 'en'])));
    \Drupal::setContainer($container);
  }

  protected function setUp(): void {
    // The generator's texts go through t(), which needs the translation service.
    $container = new ContainerBuilder();
    $container->set('string_translation', new \Drupal\Core\StringTranslation\TranslationManager(new \Drupal\Core\Language\LanguageDefault(['id' => 'en'])));
    \Drupal::setContainer($container);
  }

  protected function tearDown(): void {
    if (\Drupal::hasContainer()) \Drupal::unsetContainer();
  }

  public function testCollectionsUseAllDescendantsInsteadOfAncestorAutomaticValues(): void {
    $requests = [];
    $contributors = [];
    for ($i = 1; $i <= 150; $i++) $contributors['Contributor ' . $i] = 2;
    $generator = $this->generator([['facet_counts' => ['facet_fields' => [
      'sm_contributors' => $contributors,
      'sm_dates' => ['2004-06-12' => 2, '2006' => 1, 'Unknown' => 20, '2000-02-31' => 1],
    ]]]], requests: $requests);
    $node = $this->node(); $parent = $this->node('parent:1', 1);
    $metadata = ['parent:1' => ['fedora_filtered_contributors' => ['Parent author'], 'creation_date' => ['1999']]];
    [$authors, $date] = $this->invoke($generator, 'citationDetails', [$node, $parent], $metadata, 'collection', 'archive');
    self::assertCount(150, $authors); self::assertContains('Contributor 150', $authors);
    self::assertNotContains('Parent author', $authors); self::assertSame('2004-2006', $date);
    self::assertCount(1, $requests);
    $request = $requests[0];
    self::assertSame(0, $request['parameters']['rows']); self::assertSame(CitationGenerator::COLLECTION_FACET_LIMIT + 1, $request['parameters']['facet.limit']);
    self::assertSame('*:*', $request['parameters']['q']);
    self::assertSame(['bs_status:true', 'im_ancestors:"42"', 'index_id:archive', 'visibility:allowed'], $request['filters']);
    self::assertNotContains('sm_citation_authors', $request['parameters']['facet.field']);
    self::assertNotContains('ss_citation_date', $request['parameters']['facet.field']);
  }

  public function testTruncatedFacetsKeepTheFirstAuthorsAndTakeTheDateFromBoundStats(): void {
    $requests = [];
    $contributors = $dates = [];
    for ($i = 0; $i <= CitationGenerator::COLLECTION_FACET_LIMIT; $i++) {
      $contributors[sprintf('Contributor %04d', $i)] = 1;
      $dates[(string) (1400 + $i)] = 1;
    }
    $generator = $this->generator([
      ['facet_counts' => ['facet_fields' => ['sm_contributors' => $contributors, 'sm_dates' => $dates]]],
      ['stats' => ['stats_fields' => ['ds_start' => ['min' => '1400-01-01T00:00:00Z'], 'ds_end' => ['max' => '2030-12-31T23:59:59Z']]]],
    ], requests: $requests);
    [$authors, $date] = $this->invoke($generator, 'citationDetails', [$this->node()], [], 'collection', 'archive');
    self::assertCount(CitationGenerator::COLLECTION_FACET_LIMIT, $authors);
    self::assertSame('Contributor 0000', $authors[0]);
    self::assertSame('1400-2030', $date, 'A truncated date facet must not understate the range.');
    self::assertCount(2, $requests);
    self::assertSame('true', $requests[1]['parameters']['stats']);
  }

  public function testCitationMarkupIsReusedAcrossRequestsUntilItsInputsChange(): void {
    $this->contextsContainer();
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(strtotime('2026-10-12T12:00:00Z'));
    $cache = new MemoryBackend($time);
    $facets = ['facet_counts' => ['facet_fields' => ['sm_contributors' => ['Doe, Jane' => 4], 'sm_dates' => ['2004' => 4]]]];
    $render = function (string $visibility = 'a', array $responses = []) use ($cache): array {
      $requests = [];
      $generator = $this->generator($responses, requests: $requests, current: $this->node(), cache: $cache, visibility: $visibility);
      $metadata = new CacheableMetadata();
      $html = $generator->generateCached('collection:1', '/islandora/object/collection:1', $metadata);
      return [$html, $metadata, count($requests)];
    };

    [$html, $metadata, $queries] = $render('a', [$facets]);
    self::assertStringContainsString('flat-citation-output', $html);
    self::assertSame(1, $queries);
    self::assertSame(CitationGenerator::CACHE_SECONDS, $metadata->getCacheMaxAge());
    foreach (['search_api_list:archive', 'config:search_api.index.archive', 'node:42', 'node_list', 'flat_browser_hierarchy', 'config:flat_citation.settings'] as $tag) {
      self::assertContains($tag, $metadata->getCacheTags());
    }

    [$again, $reused, $queries] = $render();
    self::assertSame($html, $again);
    self::assertSame(0, $queries, 'A later request reuses the citation without Solr queries.');
    self::assertSame($metadata->getCacheTags(), $reused->getCacheTags());
    self::assertSame(CitationGenerator::CACHE_SECONDS, $reused->getCacheMaxAge());

    self::assertSame(1, $render('u:other', [$facets])[2], 'Another visibility identity is generated separately.');
    $cache->invalidateTags(['search_api_list:archive']);
    self::assertSame(1, $render('a', [$facets])[2], 'Indexing invalidates the citation.');
    $cache->invalidateTags(['node:42']);
    self::assertSame(1, $render('a', [$facets])[2]);

    // A failed aggregation is retried soon instead of being kept all day.
    $cache->invalidateTags(['node_list']);
    [, $degraded] = $render('a', [new \RuntimeException('Solr unavailable')]);
    self::assertSame(CitationGenerator::RETRY_SECONDS, $degraded->getCacheMaxAge());

    // Unknown or invisible objects (or Solr outages) are kept briefly too.
    $requests = [];
    $missing = new CacheableMetadata();
    self::assertSame('', $this->generator(requests: $requests, cache: $cache)->generateCached('missing:1', '/islandora/object/missing:1', $missing));
    self::assertSame(CitationGenerator::RETRY_SECONDS, $missing->getCacheMaxAge());
    self::assertContains('search_api_list:archive', $missing->getCacheTags());
  }

  public function testCitationBlockIsCacheableAndNeverDisablesThePageCache(): void {
    // No page_cache_kill_switch service: triggering it would fail.
    $this->contextsContainer();
    $settings = $this->createMock(ImmutableConfig::class);
    $settings->method('getCacheTags')->willReturn(['config:flat_citation.settings']);
    $settings->method('getCacheContexts')->willReturn([]);
    $settings->method('getCacheMaxAge')->willReturn(Cache::PERMANENT);
    $config = $this->createMock(ConfigFactoryInterface::class);
    $config->method('get')->willReturn($settings);
    $requests = new RequestStack();
    $requests->push(Request::create('/islandora/object/collection:1'));
    $generator = $this->generator([['facet_counts' => ['facet_fields' => ['sm_contributors' => ['Doe, Jane' => 1], 'sm_dates' => ['2004' => 1]]]]], current: $this->node());
    $block = new FlatCitationBlock([], 'flat_citation_block', ['provider' => 'flat_citation'], $generator, $requests, $config);

    self::assertTrue($block->access($this->createMock(\Drupal\Core\Session\AccountInterface::class)));
    self::assertNotSame(0, $block->getCacheMaxAge());
    self::assertContains('user', $block->getCacheContexts());
    $build = $block->build();
    self::assertStringContainsString('flat-citation-output', (string) $build['content']['#markup']);
    self::assertSame(CitationGenerator::CACHE_SECONDS, $build['#cache']['max-age']);
    foreach (['url.path', 'user', 'languages:language_interface'] as $context) {
      self::assertContains($context, $build['#cache']['contexts']);
    }
    self::assertContains('search_api_list:archive', $build['#cache']['tags']);
    self::assertContains('node:42', $build['#cache']['tags']);
  }

  public function testExplicitAncestorOverridesSkipAggregationEntirely(): void {
    $requests = []; $generator = $this->generator(requests: $requests);
    $nodes = [$this->node(), $this->node('parent:1', 1)];
    $metadata = [
      'collection:1' => ['fedora_filtered_contributors' => ['Local automatic author'], 'creation_date' => ['2004']],
      'parent:1' => ['citation_authors' => ['Curated author'], 'citation_date' => ['1990']],
    ];
    self::assertSame([['Curated author'], '1990'], $this->invoke($generator, 'citationDetails', $nodes, $metadata, 'collection', 'archive'));
    self::assertSame([], $requests);
  }

  public function testIndependentOverridesAndExplicitOptOut(): void {
    $node = $this->node();
    $requests = [];
    $generator = $this->generator([['facet_counts' => ['facet_fields' => ['sm_dates' => ['2004' => 2, '2006' => 3]]]]], requests: $requests);
    self::assertSame([['Curated author'], '2004-2006'], $this->invoke($generator, 'citationDetails', [$node], ['collection:1' => ['citation_authors' => ['Curated author']]], 'collection', 'archive'));
    self::assertSame(['sm_dates', 'ss_edtf'], $requests[0]['parameters']['facet.field']);
    $requests = [];
    $generator = $this->generator([['facet_counts' => ['facet_fields' => ['sm_contributors' => ['Doe, Jane', 4, 'Smith, John', 1]]]]], requests: $requests);
    self::assertSame([['Doe, Jane', 'Smith, John'], '1990'], $this->invoke($generator, 'citationDetails', [$node], ['collection:1' => ['citation_date' => ['1990']]], 'collection', 'archive'));
    self::assertSame(['sm_contributors', 'sm_agents'], $requests[0]['parameters']['facet.field']);
    $requests = [];
    $generator = $this->generator(mappings: ['authors' => [], 'date' => []], requests: $requests);
    self::assertSame([[], ''], $this->invoke($generator, 'citationDetails', [$node], [], 'collection', 'archive'));
    self::assertSame([], $requests);
  }

  public function testCmdiBoundsUsePairedDescendantStatsAndConfiguredHierarchy(): void {
    $requests = [];
    $generator = $this->generator([
      ['facet_counts' => ['facet_fields' => []]],
      ['stats' => ['stats_fields' => [
        'ds_first' => ['min' => '2004-01-01T00:00:00Z'],
        'ds_last' => ['max' => '2008-12-31T23:59:59Z'],
      ]]],
    ], browser: ['search_api_ancestor_field' => 'ancestors', 'date_facet_start_field' => 'recorded_start', 'date_facet_end_field' => 'recorded_end'], map: [
      'ancestors' => 'im_custom_ancestors', 'fedora_filtered_contributors' => 'sm_contributors',
      'recorded_start' => 'ds_first', 'recorded_end' => 'ds_last',
    ], requests: $requests);
    self::assertSame([[], '2004-2008'], $this->invoke($generator, 'citationDetails', [$this->node()], [], 'collection', 'archive'));
    self::assertCount(2, $requests);
    self::assertSame(['ds_first', 'ds_last'], $requests[1]['parameters']['stats.field']);
    self::assertSame(['bs_status:true', 'im_custom_ancestors:"42"', 'index_id:archive', 'visibility:allowed', 'ds_first:[* TO *]', 'ds_last:[* TO *]'], $requests[1]['filters']);
  }

  public function testMappingAliasesAndCustomOverridesRemainAuthoritative(): void {
    $requests = [];
    $generator = $this->generator([['facet_counts' => ['facet_fields' => ['sm_people' => ['Descendant author' => 1]]]]],
      mappings: ['authors' => ['curated_people', 'people'], 'date' => ['published']],
      map: ['field_descendant_of' => 'im_ancestors', 'people' => 'sm_people'],
      properties: ['curated_people' => 'citation_authors', 'people' => 'fedora_filtered_contributors'], requests: $requests);
    $metadata = ['collection:1' => ['people' => ['Local author'], 'published' => ['2020']]];
    self::assertSame([['Descendant author'], '2020'], $this->invoke($generator, 'citationDetails', [$this->node()], $metadata, 'collection', 'archive'));
    self::assertSame(['sm_people'], $requests[0]['parameters']['facet.field']);
    $metadata['collection:1']['curated_people'] = ['Curated author'];
    $requests = [];
    self::assertSame([['Curated author'], '2020'], $this->invoke($generator, 'citationDetails', [$this->node()], $metadata, 'collection', 'archive'));
    self::assertSame([], $requests);
  }

  public function testMissingHierarchyEmptySubtreesAndSolrFailuresKeepExistingFallbacks(): void {
    $node = $this->node();
    $metadata = ['collection:1' => ['fedora_filtered_contributors' => ['Local author'], 'creation_date' => ['2004']]];
    foreach ([
      $this->generator(map: ['fedora_filtered_contributors' => 'sm_contributors']),
      $this->generator([NULL, NULL]),
      $this->generator([new \RuntimeException('Unavailable')]),
    ] as $generator) {
      self::assertSame([['Local author'], '2004'], $this->invoke($generator, 'citationDetails', [$node], $metadata, 'collection', 'archive'));
    }
    foreach (['file', 'bundle'] as $kind) {
      $requests = []; $generator = $this->generator(requests: $requests);
      self::assertSame([['Local author'], '2004'], $this->invoke($generator, 'citationDetails', [$node], $metadata, $kind, 'archive'));
      self::assertSame([], $requests);
    }
  }

  public function testInvalidDatesAreSkippedAndIntervalsRetainBothYears(): void {
    $generator = $this->generator();
    self::assertSame('2004-2008', $this->invoke($generator, 'collectionDateRange', ['Unspecified', 'Unknown', 'junk', '1900-02-29', '2004/2008']));
    self::assertSame('2004', $this->invoke($generator, 'collectionDateRange', ['2004-01', '2004-12-31']));
    self::assertSame('', $this->invoke($generator, 'collectionDateRange', ['2008/2004', '0000', '2004-02-31']));
  }

  public function testFailedDateStatsKeepAggregatedAuthorsAndLocalDate(): void {
    $generator = $this->generator([
      ['facet_counts' => ['facet_fields' => ['sm_contributors' => ['Descendant author' => 2]]]],
      new \RuntimeException('Date stats unavailable'),
    ]);
    $metadata = ['collection:1' => ['creation_date' => ['1999']]];
    self::assertSame([['Descendant author'], '1999'], $this->invoke($generator, 'citationDetails', [$this->node()], $metadata, 'collection', 'archive'));
  }

  public function testExplicitlyMappedBoundsStillRequirePairedStats(): void {
    foreach ([
      ['2004-01-01T00:00:00Z', '2004-12-31T23:59:59Z', '2004'],
      ['0', '31535999', '1970'],
      ['2006-01-01T00:00:00Z', '2004-12-31T23:59:59Z', ''],
      ['2004-02-31T00:00:00Z', '2006-12-31T23:59:59Z', ''],
      ['2004-01-01T00:00:00Z', '', ''],
    ] as [$start, $end, $expected]) {
      $requests = [];
      $generator = $this->generator([
        ['stats' => ['stats_fields' => ['ds_start' => ['min' => $start], 'ds_end' => ['max' => $end]]]],
      ], mappings: ['authors' => [], 'date' => ['cmd_date_start', 'cmd_date_end']], requests: $requests);
      self::assertSame([[], $expected], $this->invoke($generator, 'citationDetails', [$this->node()], [], 'collection', 'archive'));
      self::assertCount(1, $requests); self::assertArrayNotHasKey('facet', $requests[0]['parameters']);
      self::assertContains('ds_start:[* TO *]', $requests[0]['filters']);
      self::assertContains('ds_end:[* TO *]', $requests[0]['filters']);
    }
  }

  public function testGeneratedCollectionCslUsesFacetAuthorsAndDateRange(): void {
    $node = $this->node(); $requests = [];
    $generator = $this->generator([
      ['facet_counts' => ['facet_fields' => ['sm_contributors' => ['Doe, Jane' => 4, 'Smith, John' => 2], 'sm_dates' => ['2004' => 4, '2006' => 2]]]],
    ], requests: $requests, current: $node);
    $html = $generator->generate('collection:1', '/islandora/object/collection:1');
    $dom = new \DOMDocument(); @$dom->loadHTML($html);
    $variant = (new \DOMXPath($dom))->query('//*[@data-citation-format="csl-json"]')->item(0);
    self::assertNotNull($variant);
    $record = json_decode($variant->getAttribute('data-citation-text'), TRUE, 512, JSON_THROW_ON_ERROR);
    self::assertSame([['literal' => 'Doe, Jane'], ['literal' => 'Smith, John']], $record['author']);
    self::assertSame([[2004], [2006]], $record['issued']['date-parts']);
    self::assertSame('Collection "Collection"', $record['title']);
    self::assertCount(1, $requests);
  }
}
