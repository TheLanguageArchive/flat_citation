<?php

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flat_browser\SolrConnector;
use Drupal\flat_citation\Service\CitationGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Serializer\Encoder\EncoderInterface;

final class CitationNameTest extends TestCase {

  private function generator(array $overrides = []): CitationGenerator {
    $config = $this->createMock(ConfigFactoryInterface::class);
    $settings = $this->createMock(ImmutableConfig::class);
    $settings->method('get')->willReturnCallback(static fn($key) => $key === 'name_overrides' ? $overrides : NULL);
    $config->method('get')->willReturn($settings);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(strtotime('2026-10-13T12:00:00Z'));
    $bibcite = (getenv('FLAT_CITATION_BIBCITE_MODULES') ?: dirname(__DIR__, 4) . '/contrib/bibcite/modules');
    if (is_file($bibcite . '/bibcite_bibtex/src/Encoder/BibtexEncoder.php')) {
      require_once $bibcite . '/bibcite_bibtex/src/Encoder/BibtexEncoder.php';
      require_once $bibcite . '/bibcite_ris/src/Encoder/RISEncoder.php';
    }
    return new CitationGenerator($config, new NullLogger(), $time,
      $this->createMock(EntityTypeManagerInterface::class),
      class_exists(\Drupal\bibcite_bibtex\Encoder\BibtexEncoder::class) ? new \Drupal\bibcite_bibtex\Encoder\BibtexEncoder() : $this->createMock(EncoderInterface::class),
      class_exists(\Drupal\bibcite_ris\Encoder\RISEncoder::class) ? new \Drupal\bibcite_ris\Encoder\RISEncoder() : $this->createMock(EncoderInterface::class),
      $this->createMock(SolrConnector::class));
  }

  private function invoke(CitationGenerator $generator, string $method, ...$args): mixed {
    return (new ReflectionMethod($generator, $method))->invoke($generator, ...$args);
  }

  private function names(): array {
    return ['David Lloyd George', 'María García Márquez', 'Ludwig van Beethoven',
      'Wang Xiaoming', '王小明', 'Sukarno', 'Doe, Jane', 'Martin Luther King, Jr.',
      'Research and Development', 'Archive & Museum', 'University of California, Berkeley'];
  }

  public function testNamesAndOrganizationsArePreservedWithoutGuessing(): void {
    $generator = $this->generator();
    foreach ($this->names() as $name) {
      self::assertSame([['literal' => $name]], $this->invoke($generator, 'parseAuthors', '  ' . $name . '  '));
    }
    self::assertSame([['literal' => 'María  García Márquez']], $this->invoke($generator, 'parseAuthors', 'María  García Márquez'));
    self::assertSame([], $this->invoke($generator, 'parseAuthors', " ; | \r\n "));
  }

  public function testExplicitListSeparatorsKeepAuthorsSeparateAndOrdered(): void {
    $generator = $this->generator();
    foreach (["; ", '|', "\n", "\r\n", "\r"] as $separator) {
      self::assertSame(array_map(static fn ($name) => ['literal' => $name], $this->names()),
        $this->invoke($generator, 'parseAuthors', implode($separator, $this->names())));
    }
  }

  public function testRealEncodersPreserveFullNamesAndProtectBibtexLiterals(): void {
    if (!class_exists(\Drupal\bibcite_bibtex\Encoder\BibtexEncoder::class)) $this->markTestSkipped('Set FLAT_CITATION_BIBCITE_MODULES to the BibCite modules directory.');
    $generator = $this->generator();
    $names = 'David Lloyd George; Research and Development; Archive & Museum; Doe, Jane; Team {A}';
    $record = $this->invoke($generator, 'cslRecord', 'Recording', $names, '2004', 'https://example.test/record', 'Archive', []);
    $json = json_decode($this->invoke($generator, 'cslJson', $record), TRUE, 512, JSON_THROW_ON_ERROR);
    self::assertSame(array_map(static fn ($name) => ['literal' => $name], explode('; ', $names)), $json['author']);
    $bibtex = $this->invoke($generator, 'bibtexRecord', $record, 'Recording', '2004', 'Archive', 'https://example.test/record', []);
    self::assertStringContainsString('author = {{David Lloyd George} and {Research and Development} and {Archive \\& Museum} and {Doe, Jane} and {Team \\{A\\}}}', $bibtex);
    $ris = $this->invoke($generator, 'risRecord', $record, '2004', 'Archive', 'https://example.test/record', []);
    foreach (explode('; ', $names) as $name) self::assertStringContainsString('AU - ' . $name . "\n", $ris);
    self::assertSame(5, substr_count($ris, 'AU - '));
  }

  public function testAllSixStylesPreserveNamesInsteadOfInitializingOrInverting(): void {
    if (!class_exists(\Seboettg\CiteProc\CiteProc::class)) $this->markTestSkipped('Set FLAT_CITATION_CSL_AUTOLOAD to the citeproc vendor autoloader.');
    $generator = $this->generator();
    foreach (['apa', 'modern-language-association', 'chicago-author-date', 'american-medical-association', 'vancouver', 'ieee'] as $style) {
      $xml = str_replace(' page-range-format="chicago-16"', '', \Seboettg\CiteProc\StyleSheet::loadStyleSheet($style));
      foreach ($this->names() as $name) {
        $record = $this->invoke($generator, 'cslRecord', 'Recording', $name, '2004', 'https://example.test/record', 'Archive', []);
        $processor = new \Seboettg\CiteProc\CiteProc($xml, 'en-US');
        $html = $processor->render([$this->invoke($generator, 'styleRecord', $record)], 'bibliography');
        self::assertSame([['literal' => $name]], $record['author']);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        self::assertStringContainsString($name, $text, $style . ': ' . $text);
      }
    }
  }

  public function testApprovedPartsDriveStylesAndExportsWhileOtherNamesStayLiteral(): void {
    $generator = $this->generator([
      ['original' => 'Jean Ngue Um', 'given' => 'Jean', 'family' => 'Ngue Um', 'decision' => 'approved', 'collection' => '42'],
    ]);
    $args = ['Recording', 'Jean Ngue Um; Archive & Museum', '2004', 'https://example.test/record', 'Archive', []];
    $outside = $this->invoke($generator, 'cslRecord', ...$args);
    self::assertSame(['literal' => 'Jean Ngue Um'], $outside['author'][0]);
    $record = $this->invoke($generator, 'cslRecord', ...[...$args, ['9', '42']]);
    self::assertSame([['given' => 'Jean', 'family' => 'Ngue Um'], ['literal' => 'Archive & Museum']], $record['author']);
    self::assertSame($record['author'], json_decode($this->invoke($generator, 'cslJson', $record), TRUE)['author']);
    $bibtex = $this->invoke($generator, 'bibtexRecord', $record, 'Recording', '2004', 'Archive', 'https://example.test/record', []);
    self::assertStringContainsString('Ngue Um, Jean', $bibtex);
    self::assertStringContainsString('{Archive \\& Museum}', $bibtex);
    $ris = $this->invoke($generator, 'risRecord', $record, '2004', 'Archive', 'https://example.test/record', []);
    self::assertStringContainsString('AU - Ngue Um, Jean', $ris);
    if (!class_exists(\Seboettg\CiteProc\CiteProc::class)) $this->markTestSkipped('Set FLAT_CITATION_CSL_AUTOLOAD to the citeproc vendor autoloader.');
    foreach (['apa', 'modern-language-association', 'chicago-author-date', 'american-medical-association', 'vancouver', 'ieee'] as $style) {
      $processor = new \Seboettg\CiteProc\CiteProc($this->invoke($generator, 'citationStyle', $style, $record), 'en-US');
      $text = html_entity_decode(strip_tags($processor->render([$this->invoke($generator, 'styleRecord', $record)], 'bibliography')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
      self::assertStringContainsString('Ngue Um', $text);
      self::assertStringContainsString('Archive & Museum', $text);
      if ($style === 'apa') self::assertStringContainsString('Ngue Um, J.', $text);
      if ($style === 'chicago-author-date') self::assertStringContainsString('Ngue Um, Jean', $text);
    }
  }
}
