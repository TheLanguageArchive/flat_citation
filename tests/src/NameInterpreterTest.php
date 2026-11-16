<?php

use Drupal\flat_citation\Service\NameInterpreter;
use PHPUnit\Framework\TestCase;

final class NameInterpreterTest extends TestCase {
  public function testProposalsRetainParticlesCompoundSurnamesAndUnicode(): void {
    $parser = new NameInterpreter();
    foreach ([
      'Ludwig van Beethoven' => ['Ludwig', 'van Beethoven'],
      'María de la Cruz' => ['María', 'de la Cruz'],
      'Jan van der Meer' => ['Jan', 'van der Meer'],
      'Jean Ngue Um' => ['Jean', 'Ngue Um'],
      'John Michael Smith' => ['John Michael', 'Smith'],
      'Anne-Marie O’Neill' => ['Anne-Marie', 'O’Neill'],
    ] as $original => [$given, $family]) {
      $row = $parser->interpret($original);
      self::assertSame([$given, $family, 'pending'], [$row['given'], $row['family'], $row['decision']]);
      self::assertSame(['literal' => $original], $parser->cslName($original));
    }
    $row = (new NameInterpreter(['name_compound_surnames' => ['Um', 'Ngue Um']]))->interpret('Jean Ngue Um');
    self::assertSame('Ngue Um', $row['family']);
  }

  public function testUnknownOrderOrganizationsAndSuffixesAreFlagged(): void {
    foreach (['Sukarno', '王小明', 'University of California, Berkeley', 'Research and Development', 'Martin Luther King, Jr.', 'Doe, Jane'] as $name) {
      self::assertSame('', (new NameInterpreter())->interpret($name)['given']);
      self::assertSame(['literal' => $name], (new NameInterpreter())->cslName($name));
    }
    $row = (new NameInterpreter(['name_order' => 'unknown']))->interpret('Wang Xiaoming');
    self::assertSame(['', ''], [$row['given'], $row['family']]);
  }

  public function testCollectionOrdersAndExplicitOrderOverride(): void {
    $parser = new NameInterpreter(['name_collection_orders' => [['collection' => '42', 'order' => 'family-first']]]);
    $row = $parser->interpret('Ngue Um Jean', ['9', '42']);
    self::assertSame(['Jean', 'Ngue Um'], [$row['given'], $row['family']]);
    self::assertSame('given-first', $parser->orderFor(['42'], 'given-first'));
    $row = $parser->interpret('van der Meer Jan', ['42']);
    self::assertSame(['Jan', 'van der Meer'], [$row['given'], $row['family']]);
  }

  public function testOnlyReviewedDecisionsApplyWithNearestScopeTakingPriority(): void {
    $parser = new NameInterpreter(['name_overrides' => [
      ['original' => 'John Michael Smith', 'given' => 'John', 'family' => 'Michael Smith', 'decision' => 'approved', 'collection' => ''],
      ['original' => 'John Michael Smith', 'given' => '', 'family' => '', 'decision' => 'literal', 'collection' => '42'],
      ['original' => 'John Michael Smith', 'given' => 'John Michael', 'family' => 'Smith', 'decision' => 'approved', 'collection' => '7'],
    ]]);
    self::assertSame(['given' => 'John', 'family' => 'Michael Smith'], $parser->cslName('John Michael Smith'));
    self::assertSame(['literal' => 'John Michael Smith'], $parser->cslName('John Michael Smith', ['9', '42']));
    self::assertSame(['given' => 'John Michael', 'family' => 'Smith'], $parser->cslName('John Michael Smith', ['9', '7', '42']));
    self::assertSame(['literal' => 'john michael smith'], $parser->cslName('john michael smith'));
  }

  public function testReviewValidationPreservesManualCorrectionsAndSkipsPending(): void {
    $rows = [
      ['original' => 'David Lloyd George', 'given' => 'David', 'family' => 'Lloyd George', 'decision' => 'approved'],
      ['original' => 'Team A', 'given' => 'Team', 'family' => 'A', 'decision' => 'literal'],
      ['original' => 'John Smith', 'given' => 'John', 'family' => 'Smith', 'decision' => 'pending'],
    ];
    $report = ['format' => 'flat-citation-name-review-v1', 'collection' => '42', 'names' => $rows];
    $overrides = NameInterpreter::reviewedOverrides($report);
    self::assertCount(2, $overrides);
    self::assertSame('Lloyd George', $overrides[0]['family']);
    self::assertSame('', $overrides[1]['family']);
    self::assertSame('42', $overrides[1]['collection']);
    foreach ([['family' => ''], ['decision' => 'yes'], ['original' => ''], ['given' => 'John; Jane']] as $bad) {
      $report['names'] = [array_replace($rows[0], $bad)];
      try { NameInterpreter::reviewedOverrides($report); self::fail('Malformed decision accepted'); }
      catch (InvalidArgumentException $error) { self::assertNotSame('', $error->getMessage()); }
    }
    $report['names'] = [$rows[0], $rows[0]];
    $this->expectException(InvalidArgumentException::class);
    NameInterpreter::reviewedOverrides($report);
  }
}
