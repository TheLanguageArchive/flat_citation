<?php

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flat_browser\SolrConnector;
use Drupal\flat_citation\Service\CitationGenerator;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Serializer\Encoder\EncoderInterface;

final class CitationDateTest extends TestCase {

  private function generator(?array $mappings = NULL, array $browserSettings = [], ?array &$exports = NULL): CitationGenerator {
    $config = $this->createMock(ConfigFactoryInterface::class);
    $config->method('get')->willReturnCallback(function ($name) use ($mappings, $browserSettings) {
      $data = $name === 'flat_citation.settings' ? ['field_mappings' => $mappings ?? []] : $browserSettings;
      $item = $this->createMock(ImmutableConfig::class); $item->method('get')->willReturnCallback(static fn($key) => $data[$key] ?? NULL);
      return $item;
    });
    $time = $this->createMock(TimeInterface::class); $time->method('getRequestTime')->willReturn(strtotime('2026-10-11T12:00:00Z'));
    $encoder = $this->createMock(EncoderInterface::class);
    $encoder->method('encode')->willReturnCallback(static function ($data, $format) use (&$exports) { $exports[$format] = $data; return json_encode($data); });
    return new CitationGenerator($config, new NullLogger(), $time, $this->createMock(EntityTypeManagerInterface::class), $encoder, $encoder, $this->createMock(SolrConnector::class));
  }

  private function node(string $fid): NodeInterface {
    $node = $this->createMock(NodeInterface::class); $node->method('get')->with('field_fid')->willReturn((object) ['value' => $fid]);
    $node->expects(self::never())->method('save');
    return $node;
  }

  private function invoke(CitationGenerator $generator, string $method, ...$args): mixed {
    return (new ReflectionMethod($generator, $method))->invoke($generator, ...$args);
  }

  public function testMainDatesYieldYearOrYearRangeIncludingInheritedBundleDates(): void {
    $generator = $this->generator(); $file = $this->node('file:1'); $bundle = $this->node('bundle:1');
    foreach ([
      ['2004-01-01T00:00:00Z', '2004-12-31T23:59:59Z', '2004'],
      ['2004-06-01T00:00:00Z', '2004-06-30T23:59:59Z', '2004'],
      ['2004-06-12T00:00:00Z', '2004-06-12T23:59:59Z', '2004'],
      ['2004-01-01T00:00:00.000Z', '2006-06-30T23:59:59.000Z', '2004-2006'],
      [(string) strtotime('1900-01-01T00:00:00Z'), (string) strtotime('1902-12-31T23:59:59Z'), '1900-1902'],
      ['0', '31535999', '1970'],
    ] as [$start, $end, $expected]) {
      $metadata = ['bundle:1' => ['cmd_date_start' => [$start], 'cmd_date_end' => [$end]]];
      self::assertSame($expected, $this->invoke($generator, 'citationDate', [$file, $bundle], $metadata));
    }
  }

  public function testExplicitMappingsAndOptOutRemainAuthoritative(): void {
    $nodes = [$this->node('file:1'), $this->node('bundle:1')];
    $metadata = ['file:1' => ['cmd_date_start' => ['2004-01-01T00:00:00Z'], 'cmd_date_end' => ['2006-12-31T23:59:59Z']], 'bundle:1' => ['citation_date' => ['1999']]];
    self::assertSame('1999', $this->invoke($this->generator(), 'citationDate', $nodes, $metadata));
    self::assertSame('', $this->invoke($this->generator(['date' => []]), 'citationDate', $nodes, $metadata));
    $metadata['file:1']['custom_publication_date'] = ['2015'];
    self::assertSame('2015', $this->invoke($this->generator(['date' => ['custom_publication_date']]), 'citationDate', $nodes, $metadata));
  }

  public function testMalformedReversedOrUnpairedBoundsNeverInventACitationYear(): void {
    $nodes = [$this->node('file:1'), $this->node('bundle:1')]; $generator = $this->generator();
    foreach ([
      ['file:1' => ['cmd_date_start' => ['2004-01-01T00:00:00Z']], 'bundle:1' => ['cmd_date_end' => ['2006-12-31T23:59:59Z']]],
      ['file:1' => ['cmd_date_start' => ['2004-02-31T00:00:00Z'], 'cmd_date_end' => ['2006-12-31T23:59:59Z']]],
      ['file:1' => ['cmd_date_start' => ['2006-01-01T00:00:00Z'], 'cmd_date_end' => ['2004-12-31T23:59:59Z']]],
      ['file:1' => ['cmd_date_start' => ['Unknown'], 'cmd_date_end' => ['Unspecified']]],
      ['file:1' => ['cmd_date_start' => ['2004-01-01T00:00:00Z', '2005-01-01T00:00:00Z'], 'cmd_date_end' => ['2006-12-31T23:59:59Z']]],
    ] as $metadata) self::assertSame('', $this->invoke($generator, 'citationDate', $nodes, $metadata));
  }

  public function testConfiguredDateBoundFieldIdsAreUsedTogether(): void {
    $generator = $this->generator(NULL, ['date_facet_start_field' => 'recorded_start', 'date_facet_end_field' => 'recorded_end']);
    $metadata = ['record:1' => ['recorded_start' => ['2004-01-01T00:00:00Z'], 'recorded_end' => ['2006-12-31T23:59:59Z']]];
    self::assertSame('2004-2006', $this->invoke($generator, 'citationDate', [$this->node('record:1')], $metadata));
  }

  public function testCslBibtexAndRisPreserveYearRanges(): void {
    $exports = []; $generator = $this->generator(NULL, [], $exports);
    $record = $this->invoke($generator, 'cslRecord', 'Recording', 'Doe, Jane', '2004-2006', 'https://example.test/record', 'Archive', []);
    self::assertSame([[2004], [2006]], $record['issued']['date-parts']);
    self::assertSame([[2004], [2006]], json_decode($this->invoke($generator, 'cslJson', $record), TRUE)['issued']['date-parts']);
    $this->invoke($generator, 'bibtexRecord', $record, 'Recording', '2004-2006', 'Archive', 'https://example.test/record', []);
    self::assertSame('2004-2006', $exports['bibtex']['year']);
    $this->invoke($generator, 'risRecord', $record, '2004-2006', 'Archive', 'https://example.test/record', []);
    self::assertSame('2004', $exports['ris']['PY']); self::assertSame('Date range: 2004-2006', $exports['ris']['N1']);
    foreach (['2004/2006', '2004–2006'] as $date) self::assertSame([[2004], [2006]], $this->invoke($generator, 'dateRangeParts', $date));
    self::assertSame([[2004, 6, 12], [2006, 6]], $this->invoke($generator, 'dateRangeParts', '2004-06-12/2006-06'));
    self::assertSame([[2004, 6, 12]], $this->invoke($generator, 'dateRangeParts', '2004-06-12'));
    self::assertSame([], $this->invoke($generator, 'dateRangeParts', '2006-2004'));
    self::assertSame([], $this->invoke($generator, 'dateRangeParts', 'Unknown'));
    self::assertSame([], $this->invoke($generator, 'dateRangeParts', '2004-02-31'));
  }

  public function testCiteprocRendersBothYearsInAllSupportedStyles(): void {
    if (!class_exists(\Seboettg\CiteProc\CiteProc::class)) $this->markTestSkipped('Set FLAT_CITATION_CSL_AUTOLOAD to the citeproc vendor autoloader.');
    $generator = $this->generator();
    $record = $this->invoke($generator, 'cslRecord', 'Recording', 'Doe, Jane', '2004-2006', 'https://example.test/record', 'Archive', []);
    foreach (['apa', 'modern-language-association', 'chicago-author-date', 'american-medical-association', 'vancouver', 'ieee'] as $style) {
      $xml = $this->invoke($generator, 'citationStyle', $style, $record);
      $processor = new \Seboettg\CiteProc\CiteProc($xml, 'en-US');
      $html = $processor->render([$this->invoke($generator, 'styleRecord', $record)], 'bibliography');
      $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
      self::assertDoesNotMatchRegularExpression('/(?:,\s*[–-]|[–-]\s*[).])/u', $text, $style . ': ' . $text);
      self::assertMatchesRegularExpression('/2004\s*[–-]\s*(?:2006|06|6)/u', $text, $style . ': ' . $text);
      self::assertSame(1, substr_count($text, 'Archive'), $style . ': ' . $text);
      if ($style === 'ieee') self::assertStringContainsString('Accessed:', $text);
    }
  }

  public function testYearRangePunctuationFixPreservesPreciseDatesAndStyleCaches(): void {
    if (!class_exists(\Seboettg\CiteProc\CiteProc::class)) $this->markTestSkipped('Set FLAT_CITATION_CSL_AUTOLOAD to the citeproc vendor autoloader.');
    $generator = $this->generator();
    foreach (['2005–2008', '2005', '2005-06-12', '2005-06-12/2008-07-14', '2005/2008', 'Unknown'] as $date) {
      $record = $this->invoke($generator, 'cslRecord', 'Recording, – source title', 'Doe, Jane', $date, 'https://example.test/record', 'Archive', []);
      foreach (['apa', 'modern-language-association', 'chicago-author-date', 'american-medical-association', 'vancouver', 'ieee'] as $style) {
        $xml = $this->invoke($generator, 'citationStyle', $style, $record);
        $processor = new \Seboettg\CiteProc\CiteProc($xml, 'en-US');
        $text = html_entity_decode(strip_tags($processor->render([$this->invoke($generator, 'styleRecord', $record)], 'bibliography')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        self::assertStringContainsString('recording, – source title', mb_strtolower($text));
        if (in_array($date, ['2005–2008', '2005/2008'], TRUE)) {
          if ($style === 'apa') self::assertStringContainsString('(2005–2008).', $text);
          if ($style === 'chicago-author-date') self::assertStringNotContainsString('”. –.', $text);
          self::assertSame([[2005], [2008]], json_decode($this->invoke($generator, 'cslJson', $record), TRUE)['issued']['date-parts']);
        }
        elseif (!in_array($style, ['ieee', 'american-medical-association'], TRUE)) {
          // The other styles retain their single-date rules and cache variant.
          self::assertSame(str_replace(' page-range-format="chicago-16"', '', \Seboettg\CiteProc\StyleSheet::loadStyleSheet($style)), $xml);
        }
        if ($date === '2005-06-12' && $style === 'apa') self::assertStringContainsString('(2005, June 12).', $text);
        if ($date === '2005' && $style === 'apa') self::assertStringContainsString('(2005).', $text);
        if ($style === 'american-medical-association') self::assertStringContainsString('Accessed October 11, 2026.', $text);
        self::assertSame(1, substr_count($text, 'Archive'), $style . ': ' . $text);
        if ($style === 'ieee' && $date === '2005') self::assertStringContainsString('2005', $text);
      }
    }
  }

  public function testArchivalOnlineAdaptationsDoNotLeakIntoOtherRecordTypes(): void {
    if (!class_exists(\Seboettg\CiteProc\CiteProc::class)) $this->markTestSkipped('Set FLAT_CITATION_CSL_AUTOLOAD to the citeproc vendor autoloader.');
    $generator = $this->generator();
    foreach (['ieee', 'american-medical-association'] as $style) {
      foreach (['webpage', 'dataset', 'webpage'] as $type) {
        $record = ['type' => $type, 'issued' => ['date-parts' => [[2005]]]];
        $xml = $this->invoke($generator, 'citationStyle', $style, $record);
        $original = \Seboettg\CiteProc\StyleSheet::loadStyleSheet($style);
        if ($type === 'dataset') self::assertSame($original, $xml);
        else self::assertNotSame($original, $xml);
      }
    }
  }

  public function testSolrLookupRequestsThePairAndRetainsAccessFilters(): void {
    $config = $this->createMock(ConfigFactoryInterface::class);
    $item = $this->createMock(ImmutableConfig::class); $config->method('get')->willReturn($item);
    $index = $this->createMock(\Drupal\search_api\IndexInterface::class);
    $index->method('getPropertyDefinitions')->willReturn([]); $index->method('getFields')->willReturn([]);
    $storage = $this->createMock(\Drupal\Core\Entity\EntityStorageInterface::class); $storage->method('load')->with('archive')->willReturn($index);
    $entities = $this->createMock(EntityTypeManagerInterface::class); $entities->method('getStorage')->with('search_api_index')->willReturn($storage);
    $connector = $this->createMock(SolrConnector::class);
    $connector->method('getConnectionInfo')->with('archive')->willReturn(['url' => 'http://example.invalid/solr/test', 'mapping' => ['field_fid' => 'ss_fid', 'cmd_date_start' => 'ds_start', 'cmd_date_end' => 'ds_end']]);
    $connector->method('escapeSolrPhrase')->willReturnArgument(0);
    $connector->method('applyNamespaceFilter')->willReturnCallback(static function (&$filters) { $filters[] = 'index_id:archive'; });
    $connector->method('applyVisibilityFilter')->willReturnCallback(static function (&$filters) { $filters[] = 'visibility:allowed'; });
    $connector->expects(self::once())->method('buildSolrUrl')->willReturnCallback(static function ($url, $parameters, $filters) {
      self::assertSame('ss_fid,ds_start,ds_end', $parameters['fl']);
      self::assertContains('bs_status:true', $filters); self::assertContains('index_id:archive', $filters); self::assertContains('visibility:allowed', $filters);
      self::assertContains('ss_fid:("file:1")', $filters);
      return $url;
    });
    $connector->method('queryRaw')->willReturn(['response' => ['docs' => [['ss_fid' => 'file:1', 'ds_start' => '2004-01-01T00:00:00Z', 'ds_end' => '2006-12-31T23:59:59Z']]]]);
    $encoder = $this->createMock(EncoderInterface::class); $time = $this->createMock(TimeInterface::class);
    $generator = new CitationGenerator($config, new NullLogger(), $time, $entities, $encoder, $encoder, $connector);
    $data = $this->invoke($generator, 'indexedMetadata', [$this->node('file:1')], 'archive');
    self::assertSame(['2004-01-01T00:00:00Z'], $data['file:1']['cmd_date_start']);
    self::assertSame('2004-2006', $this->invoke($generator, 'citationDate', [$this->node('file:1')], $data));
  }
}
