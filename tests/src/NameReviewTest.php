<?php

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\flat_browser\SolrConnector;
use Drupal\flat_citation\Service\NameReview;
use PHPUnit\Framework\TestCase;

final class NameReviewTest extends TestCase {
  public function testCommandServiceLoadsFromTheDrupalModuleServicesFile(): void {
    $module = dirname(__DIR__, 2);
    self::assertFileDoesNotExist($module . '/drush.services.yml');
    $container = new \Drupal\Core\DependencyInjection\ContainerBuilder();
    (new \Drupal\Core\DependencyInjection\YamlFileLoader($container))->load($module . '/flat_citation.services.yml');
    self::assertArrayHasKey('flat_citation.name_review_commands', $container->findTaggedServiceIds('drush.command'));
    // Compile the command and its actual dependency definitions, isolating
    // unrelated logger/generator services whose dependencies belong to core.
    $container->removeDefinition('logger.channel.flat_citation');
    $container->removeDefinition('flat_citation.citation_generator');
    $container->set('config.factory', $this->factory());
    $container->set('flat_browser.solr_connector', $this->createMock(SolrConnector::class));
    $container->compile();
    $commands = $container->get('flat_citation.name_review_commands');
    self::assertInstanceOf(\Drupal\flat_citation\Drush\Commands\NameReviewCommands::class, $commands);
    $factory = new \Consolidation\AnnotatedCommand\AnnotatedCommandFactory();
    $factory->setIncludeAllPublicMethods(FALSE);
    $names = array_map(static fn($command) => $command->getName(), $factory->createCommandsFromClass($commands));
    self::assertContains('flat-citation:names-export', $names);
    self::assertContains('flat-citation:names-import', $names);
  }

  public function testDrushDiscoveryExportAndDryRunImport(): void {
    $editable = $this->createMock(Config::class);
    $editable->method('get')->willReturn([]);
    $editable->expects(self::never())->method('save');
    $solr = $this->createMock(SolrConnector::class);
    $solr->method('getConnectionInfo')->willReturn(['url' => 'http://example.invalid', 'mapping' => ['names' => 'sm_names']]);
    $solr->method('buildSolrUrl')->willReturn('http://example.invalid');
    $solr->method('queryRaw')->willReturn(['facet_counts' => ['facet_fields' => ['sm_names' => ['Jean Ngue Um' => 12]]]]);
    $service = new NameReview($this->factory(['field_mappings' => ['authors' => ['names']]], $editable), $solr);
    $commands = new \Drupal\flat_citation\Drush\Commands\NameReviewCommands($service);
    $commands->setLogger(new \Drush\Log\DrushLoggerManager());
    $factory = new \Consolidation\AnnotatedCommand\AnnotatedCommandFactory();
    $factory->setIncludeAllPublicMethods(FALSE);
    $discovered = $factory->createCommandsFromClass($commands);
    $names = array_map(static fn($command) => $command->getName(), $discovered);
    self::assertContains('flat-citation:names-export', $names);
    self::assertContains('flat-citation:names-import', $names);
    $path = sys_get_temp_dir() . '/flat-citation-names-' . bin2hex(random_bytes(8)) . '.json';
    try {
      self::assertSame(0, $commands->export($path));
      $report = json_decode(file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
      self::assertSame('Ngue Um', $report['names'][0]['family']);
      $report['names'][0]['decision'] = 'approved';
      file_put_contents($path, json_encode($report, JSON_THROW_ON_ERROR));
      self::assertSame(0, $commands->import($path));
      $before = file_get_contents($path);
      try { $commands->export($path); self::fail('Existing review overwritten'); }
      catch (RuntimeException $error) { self::assertStringContainsString('Cannot create review file', $error->getMessage()); }
      self::assertSame($before, file_get_contents($path));
    }
    finally { if (is_file($path)) unlink($path); }
  }

  private function factory(array $settings = [], ?Config $editable = NULL): ConfigFactoryInterface {
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->willReturnCallback(function ($name) use ($settings) {
      $values = $name === 'flat_browser.settings' ? ['search_api_index' => 'archive'] : $settings;
      $config = $this->createMock(ImmutableConfig::class);
      $config->method('get')->willReturnCallback(static fn($key) => $values[$key] ?? NULL);
      $config->method('getRawData')->willReturn($values);
      return $config;
    });
    if ($editable) $factory->method('getEditable')->with('flat_citation.settings')->willReturn($editable);
    return $factory;
  }

  public function testAllFacetPagesAreReadWithScopesAndSourceCounts(): void {
    $solr = $this->createMock(SolrConnector::class);
    $solr->method('getConnectionInfo')->willReturn(['url' => 'http://example.invalid/solr', 'mapping' => ['names' => 'sm_names', 'other' => 'sm_other', 'nid' => 'its_nid', 'field_descendant_of' => 'im_ancestors']]);
    $solr->method('applyNamespaceFilter')->willReturnCallback(static function (&$filters) { $filters[] = 'index_id:archive'; });
    $solr->method('applyVisibilityFilter')->willReturnCallback(static function (&$filters) { $filters[] = 'visibility:allowed'; });
    $requests = [];
    $solr->method('buildSolrUrl')->willReturnCallback(static function ($url, $params, $filters) use (&$requests) {
      $requests[] = $params;
      self::assertContains('index_id:archive', $filters);
      self::assertContains('visibility:allowed', $filters);
      self::assertContains('bs_status:true', $filters);
      self::assertContains('(im_ancestors:"42" OR its_nid:"42")', $filters);
      return $url;
    });
    $pages = [
      ['sm_names' => ['Jean Ngue Um' => 3, 'John Smith; Jane Doe' => 2]],
      ['sm_names' => ['Ludwig van Beethoven' => 1]],
      ['sm_other' => ['Jean Ngue Um' => 4]],
    ];
    $solr->method('queryRaw')->willReturnCallback(static function () use (&$pages) { return ['facet_counts' => ['facet_fields' => array_shift($pages)]]; });
    $review = new NameReview($this->factory(['field_mappings' => ['authors' => ['names', 'other', 'missing']]]), $solr);
    $report = $review->export('42', 'given-first', [], 2);
    self::assertCount(4, $report['names']);
    self::assertSame([0, 2, 0], array_column($requests, 'facet.offset'));
    self::assertSame(['missing'], $report['unavailable_fields']);
    $names = array_column($report['names'], NULL, 'original');
    self::assertSame('Ngue Um', $names['Jean Ngue Um']['family']);
    self::assertSame(['names' => 3, 'other' => 4], $names['Jean Ngue Um']['source_counts']);
    self::assertSame('pending', $names['Jean Ngue Um']['decision']);
    self::assertSame('Jane', $names['Jane Doe']['given']);
  }

  public function testPartialOrFailedQueryIsNeverReportedAsACompleteExport(): void {
    foreach ([['error_debug' => 'timeout'], ['responseHeader' => ['partialResults' => TRUE], 'facet_counts' => ['facet_fields' => ['sm_names' => []]]], []] as $response) {
      $solr = $this->createMock(SolrConnector::class);
      $solr->method('getConnectionInfo')->willReturn(['url' => 'http://example.invalid', 'mapping' => ['names' => 'sm_names']]);
      $solr->method('buildSolrUrl')->willReturn('http://example.invalid');
      $solr->method('queryRaw')->willReturn($response);
      try { (new NameReview($this->factory(), $solr))->export('', NULL, ['names']); self::fail('Incomplete export accepted'); }
      catch (RuntimeException $error) { self::assertStringContainsString('Incomplete', $error->getMessage()); }
    }
  }

  public function testImportIsDryRunByDefaultAndMergesOnlyReviewedNames(): void {
    $report = ['format' => 'flat-citation-name-review-v1', 'index' => 'archive', 'collection' => '42', 'names' => [
      ['original' => 'Jean Ngue Um', 'given' => 'Jean', 'family' => 'Ngue Um', 'decision' => 'approved'],
      ['original' => 'John Smith', 'given' => 'John', 'family' => 'Smith', 'decision' => 'pending'],
    ]];
    $existing = ['original' => 'Jean Ngue Um', 'given' => '', 'family' => '', 'decision' => 'literal', 'collection' => ''];
    foreach ([FALSE, TRUE] as $apply) {
      $config = $this->createMock(Config::class); $config->method('get')->with('name_overrides')->willReturn([$existing]);
      $config->expects($apply ? self::once() : self::never())->method('save')->willReturnSelf();
      $config->expects($apply ? self::once() : self::never())->method('set')->with('name_overrides', [$existing, $report['names'][0] + ['collection' => '42']])->willReturnSelf();
      $service = new NameReview($this->factory([], $config), $this->createMock(SolrConnector::class));
      self::assertSame(1, $service->import($report, $apply));
    }
  }

  public function testInvalidLaterRowPreventsAllWrites(): void {
    $factory = $this->factory(); $factory->expects(self::never())->method('getEditable');
    $service = new NameReview($factory, $this->createMock(SolrConnector::class));
    $this->expectException(InvalidArgumentException::class);
    $service->import(['format' => 'flat-citation-name-review-v1', 'index' => 'archive', 'names' => [
      ['original' => 'Jean Ngue Um', 'given' => 'Jean', 'family' => 'Ngue Um', 'decision' => 'approved'],
      ['original' => 'Other Name', 'given' => 'Other', 'family' => '', 'decision' => 'approved'],
    ]], TRUE);
  }
}
