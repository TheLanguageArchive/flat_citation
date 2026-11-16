<?php

declare(strict_types=1);

namespace Drupal\flat_citation\Service;

/** Reviewable name proposals; only explicit decisions become CSL name parts. */
final class NameInterpreter {
  public const ORDERS = ['given-first', 'family-first', 'unknown'];
  public const PARTICLES = ['van', 'van de', 'van den', 'van der', 'de', 'de la', 'de las', 'de los', 'del', 'da', 'das', 'do', 'dos', 'von', 'von der'];

  public static function names(string $value): array {
    return array_values(array_filter(array_map('trim', preg_split('/[;|\r\n]+/u', $value) ?: []), static fn(string $name): bool => $name !== ''));
  }

  public static function lines(string $value): array {
    return array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/u', $value) ?: []), static fn(string $line): bool => $line !== '')));
  }

  public function __construct(private readonly array $settings = []) {}

  public function orderFor(array $context = [], ?string $order = NULL): string {
    if ($order === NULL) {
      foreach ($context as $scope) {
        foreach ($this->settings['name_collection_orders'] ?? [] as $rule) {
          if ((string) $scope === $rule['collection']) { $order = $rule['order']; break 2; }
        }
      }
      $order ??= $this->settings['name_order'] ?? 'given-first';
    }
    if (!in_array($order, self::ORDERS, TRUE)) throw new \InvalidArgumentException('Unknown name order: ' . $order);
    return $order;
  }

  /** Context is current object followed by ancestors, nearest first. */
  public function interpret(string $original, array $context = [], ?string $order = NULL): array {
    $original = trim($original);
    $row = ['original' => $original, 'given' => '', 'family' => '', 'decision' => 'pending', 'reason' => 'Name order is unknown.'];
    foreach ([...array_map('strval', $context), ''] as $scope) {
      foreach ($this->settings['name_overrides'] ?? [] as $override) {
        if (($override['original'] ?? '') === $original && ($override['collection'] ?? '') === $scope) {
          return array_replace($row, array_intersect_key($override, $row), ['reason' => 'Reviewed interpretation.']);
        }
      }
    }
    $order = $this->orderFor($context, $order);
    // These are review flags, not assertions of a person's identity or culture.
    if (preg_match('/[,;&|\d{}]|\b(?:university|universit[eé]|universiteit|institute|institut|archive|museum|team|project|department|foundation|committee|association|and|jr|sr)\b/iu', $original)) {
      return array_replace($row, ['reason' => 'Organization, suffix or punctuation requires manual review.']);
    }
    $tokens = preg_split('/\s+/u', $original) ?: [];
    if (count($tokens) < 2) return array_replace($row, ['reason' => 'Single name: keep literal unless authoritative parts are available.']);
    if ($order === 'unknown') return $row;
    $familyLength = 1;
    $reason = 'Assumed ' . $order . ' order; middle components may belong to a compound surname.';
    $compounds = $this->settings['name_compound_surnames'] ?? ['Ngue Um'];
    usort($compounds, static fn(string $a, string $b): int => count(preg_split('/\s+/u', $b)) <=> count(preg_split('/\s+/u', $a)));
    foreach ($compounds as $compound) {
      $parts = preg_split('/\s+/u', trim($compound)) ?: [];
      $length = count($parts);
      $candidate = array_slice($tokens, $order === 'given-first' ? -$length : 0, $length);
      if ($length < count($tokens) && mb_strtolower(implode(' ', $candidate)) === mb_strtolower(implode(' ', $parts))) {
        $familyLength = $length;
        $reason = 'Registered compound surname; assumed ' . $order . ' order.';
        break;
      }
    }
    if ($familyLength === 1) {
      foreach ($this->settings['name_particles'] ?? self::PARTICLES as $particle) {
        $parts = preg_split('/\s+/u', trim($particle)) ?: [];
        $length = count($parts);
        for ($i = $order === 'given-first' ? 1 : 0; $i < count($tokens) - $length; $i++) {
          if ($order === 'family-first' && $i !== 0) break;
          if (mb_strtolower(implode(' ', array_slice($tokens, $i, $length))) === mb_strtolower(implode(' ', $parts))) {
            $familyLength = max($familyLength, $order === 'given-first' ? count($tokens) - $i : $length + 1);
            $reason = 'Recognized surname particle; assumed ' . $order . ' order. Review the boundary.';
          }
        }
      }
    }
    if ($familyLength >= count($tokens)) return array_replace($row, ['reason' => 'No separate given name could be identified.']);
    $family = array_slice($tokens, $order === 'given-first' ? -$familyLength : 0, $familyLength);
    $given = $order === 'given-first' ? array_slice($tokens, 0, -$familyLength) : array_slice($tokens, $familyLength);
    return array_replace($row, ['given' => implode(' ', $given), 'family' => implode(' ', $family), 'reason' => $reason]);
  }

  public function cslName(string $original, array $context = []): array {
    $name = $this->interpret($original, $context);
    return $name['decision'] === 'approved'
      ? ['given' => $name['given'], 'family' => $name['family']]
      : ['literal' => trim($original)];
  }

  /** Validate the complete review before making any configuration changes. */
  public static function reviewedOverrides(array $report): array {
    if (($report['format'] ?? '') !== 'flat-citation-name-review-v1' || !is_array($report['names'] ?? NULL)) throw new \InvalidArgumentException('Not a FLAT citation name review.');
    $scope = $report['collection'] ?? '';
    if (!is_string($scope) || ($scope !== '' && !preg_match('/^[1-9][0-9]*$/D', $scope))) throw new \InvalidArgumentException('Invalid collection node ID.');
    $result = []; $seen = [];
    foreach ($report['names'] as $row) {
      if (!is_array($row)) throw new \InvalidArgumentException('Invalid name review row.');
      foreach (['original', 'given', 'family', 'decision'] as $key) {
        if (!is_string($row[$key] ?? NULL)) throw new \InvalidArgumentException('Each name needs original, given, family and decision strings.');
      }
      $original = trim($row['original']);
      if ($original === '' || preg_match('/[;|\r\n]/u', $original) || isset($seen[$original])) throw new \InvalidArgumentException('Empty, duplicate or unsplit original name: ' . $original);
      $seen[$original] = TRUE;
      if (!in_array($row['decision'], ['pending', 'approved', 'literal'], TRUE)) throw new \InvalidArgumentException('Unknown review decision for ' . $original);
      if ($row['decision'] === 'pending') continue;
      $given = trim($row['given']); $family = trim($row['family']);
      if ($row['decision'] === 'approved' && ($given === '' || $family === '')) throw new \InvalidArgumentException('Approved names need both given and family parts: ' . $original);
      if (preg_match('/[;|\r\n]/u', $given . $family)) throw new \InvalidArgumentException('Name parts cannot contain list separators: ' . $original);
      $result[] = ['original' => $original, 'given' => $row['decision'] === 'literal' ? '' : $given, 'family' => $row['decision'] === 'literal' ? '' : $family, 'decision' => $row['decision'], 'collection' => $scope];
    }
    return $result;
  }
}
