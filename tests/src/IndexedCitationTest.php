<?php

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flat_browser\Service\IndexedNode;
use Drupal\flat_browser\Service\IndexedRepository;
use Drupal\flat_browser\SolrConnector;
use Drupal\flat_citation\Service\CitationGenerator;
use Drupal\search_api\IndexInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Serializer\Encoder\EncoderInterface;

final class IndexedCitationTest extends TestCase {
  protected function setUp(): void {
    // The generator's texts go through t(), which needs the translation service.
    $container = new ContainerBuilder();
    $container->set('string_translation', new \Drupal\Core\StringTranslation\TranslationManager(new \Drupal\Core\Language\LanguageDefault(['id' => 'en'])));
    Drupal::setContainer($container);
  }
  protected function tearDown(): void { Drupal::unsetContainer(); }

  private function node(int $id, string $model, array $doc = []): IndexedNode {
    return new IndexedNode((string) $id, 'fid:' . $id, 'Title ' . $id, $model, NULL, [], $doc,
      ['has_cmdi_metadata' => 'cmdi', 'fedora_filtered_contributors' => 'authors', 'cmd_date_start' => 'start', 'cmd_date_end' => 'end', 'citation_title' => 'title']);
  }

  private function generator(array $nodes, array &$exports): CitationGenerator {
    $config = $this->createMock(ConfigFactoryInterface::class);
    $config->method('get')->willReturnCallback(function ($name) {
      $settings = $this->createMock(ImmutableConfig::class);
      $data = $name === 'system.site' ? ['name' => 'Archive'] : ($name === 'flat_browser.settings' ? ['search_api_index' => 'archive'] : []);
      $settings->method('get')->willReturnCallback(static fn($key) => $data[$key] ?? NULL); return $settings;
    });
    $time = $this->createMock(TimeInterface::class); $time->method('getRequestTime')->willReturn(strtotime('2026-10-12T12:00:00Z'));
    $encoder = $this->createMock(EncoderInterface::class);
    $encoder->method('encode')->willReturnCallback(static function ($data, $format) use (&$exports) { $exports[$format] = $data; return json_encode($data); });
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $index = $this->createMock(IndexInterface::class); $index->method('getPropertyDefinitions')->willReturn([]); $index->method('getFields')->willReturn([]);
    $storage = $this->createMock(EntityStorageInterface::class); $storage->method('load')->with('archive')->willReturn($index);
    $entities->method('getStorage')->with('search_api_index')->willReturn($storage);
    $repo = $this->createMock(IndexedRepository::class);
    $repo->expects(self::once())->method('byFid')->with('fid:42', 'archive')->willReturn($nodes[0] ?? NULL);
    if ($nodes) $repo->method('ancestry')->with($nodes[0], 'archive')->willReturn($nodes);
    else $repo->expects(self::never())->method('ancestry');
    return new CitationGenerator($config, new NullLogger(), $time, $entities, $encoder, $encoder, $this->createMock(SolrConnector::class), $repo);
  }

  public function testAllCitationFormatsUseIndexedAncestryWithoutLoadingNodes(): void {
    $file = $this->node(42, 'File', ['title' => 'Recording']);
    $bundle = $this->node(11, 'Compound Object', ['authors' => ['Doe, Jane'], 'start' => '2004-01-01T00:00:00Z', 'end' => '2006-12-31T23:59:59Z']);
    $collection = $this->node(1, 'Collection', ['cmdi' => TRUE, 'title' => 'Collection']);
    $file->parent = $bundle; $bundle->parent = $collection; $exports = [];
    $html = $this->generator([$file, $bundle, $collection], $exports)->generate('fid:42', '/islandora/object/fid:42');
    self::assertStringContainsString('flat-citation-output', $html);
    self::assertStringContainsString('Recording', $html); self::assertStringContainsString('Collection', $html);
    self::assertStringContainsString('Doe', $html);
    self::assertSame('2004-2006', $exports['bibtex']['year']);
    self::assertSame('Date range: 2004-2006', $exports['ris']['N1']);
    self::assertStringContainsString('data-citation-format="csl-json"', $html);
    self::assertStringContainsString('APA (7th edition)', $html);
    self::assertStringNotContainsString('(adapted)', $html);
    self::assertStringNotContainsString('Citation dates represent data collection or creation.', $html);
  }

  public function testTheInterfaceTextsOfTheCitationBlockAreTranslatable(): void {
    // A translator that marks every string it is asked for.
    $translator = new class implements \Drupal\Core\StringTranslation\Translator\TranslatorInterface {
      public function getStringTranslation($langcode, $string, $context) { return 'NL:' . $string; }
      public function reset() {}
    };
    $manager = new \Drupal\Core\StringTranslation\TranslationManager(new \Drupal\Core\Language\LanguageDefault(['id' => 'nl']));
    $manager->setDefaultLangcode('nl');
    $manager->addTranslator($translator);
    $container = new ContainerBuilder();
    $container->set('string_translation', $manager);
    Drupal::setContainer($container);

    $file = $this->node(42, 'File', ['title' => 'Recording']);
    $collection = $this->node(1, 'Collection', ['cmdi' => TRUE, 'title' => 'Collection']);
    $file->parent = $collection; $exports = [];
    $html = $this->generator([$file, $collection], $exports)->generate('fid:42', '/islandora/object/fid:42');
    foreach (['Citation', 'Citation format', 'Copy citation', 'Author information could not be extracted automatically for this resource.'] as $text) {
      self::assertStringContainsString('NL:' . $text, $html, $text);
    }
    self::assertStringNotContainsString('>Citation<', $html);
  }

  public function testHighestCmdiCollectionWinsAcrossDcOnlyGap(): void {
    $file = $this->node(42, 'File', ['title' => 'Recording']);
    $near = $this->node(12, 'Collection', ['cmdi' => TRUE, 'title' => 'Local collection']);
    $gap = $this->node(8, 'Collection', ['cmdi' => FALSE]);
    $root = $this->node(3, 'Collection', ['cmdi' => TRUE, 'title' => 'Archive root']);
    $dc = $this->node(1, 'Collection', ['cmdi' => FALSE, 'title' => 'DC umbrella']);
    $file->parent = $near; $near->parent = $gap; $gap->parent = $root; $root->parent = $dc;
    $exports = [];
    $this->generator([$file, $near, $gap, $root, $dc], $exports)->generate('fid:42', '/islandora/object/fid:42');
    self::assertStringContainsString('in collection "Archive root"', $exports['bibtex']['title']);
    self::assertStringNotContainsString('Local collection', $exports['bibtex']['title']);
    self::assertStringNotContainsString('DC umbrella', $exports['bibtex']['title']);
  }

  public function testAbsentOrFalseFlagDoesNotInferCmdiFromOtherMetadata(): void {
    foreach ([[], ['cmdi' => FALSE], ['cmdi' => 'false']] as $document) {
      $exports = [];
      $document += ['title' => 'Grouping and metadata alone are insufficient'];
      self::assertSame('', $this->generator([$this->node(42, 'Collection', $document)], $exports)->generate('fid:42'));
    }
  }

  public function testUnavailableOrInvisibleCurrentDocumentDoesNotFallBackToDatabase(): void {
    $exports = []; self::assertSame('', $this->generator([], $exports)->generate('fid:42', '/islandora/object/fid:42'));
  }

  public function testIndexedCollectionWithoutCmdiRetainsNoCitationBehaviour(): void {
    $exports = []; self::assertSame('', $this->generator([$this->node(42, 'Collection')], $exports)->generate('fid:42', '/islandora/object/fid:42'));
  }
}
