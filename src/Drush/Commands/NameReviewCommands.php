<?php

declare(strict_types=1);

namespace Drupal\flat_citation\Drush\Commands;

use Drupal\flat_citation\Service\NameReview;
use Drush\Commands\DrushCommands;

/** Export and review proposed contributor-name interpretations. */
final class NameReviewCommands extends DrushCommands {
  public function __construct(private readonly NameReview $review) { parent::__construct(); }

  /**
   * Export all distinct names from the configured indexed author fields.
   *
   * @command flat-citation:names-export
   * @param destination New local JSON file to create; existing files are never overwritten.
   * @option collection Restrict to this collection node ID and its descendants.
   * @option order Proposal order: given-first, family-first or unknown. Defaults to settings.
   * @option fields Comma-separated Search API field IDs; defaults to citation author fields.
   */
  public function export(string $destination, array $options = ['collection' => '', 'order' => '', 'fields' => '']): int {
    $fields = array_values(array_filter(array_map('trim', explode(',', (string) $options['fields']))));
    $report = $this->review->export((string) $options['collection'], $options['order'] === '' ? NULL : (string) $options['order'], $fields);
    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $file = @fopen($destination, 'x');
    if (!$file) throw new \RuntimeException('Cannot create review file (it may already exist): ' . $destination);
    try {
      if (fwrite($file, $json) !== strlen($json)) throw new \RuntimeException('Incomplete review file write.');
    }
    catch (\Throwable $error) { fclose($file); unlink($destination); throw $error; }
    fclose($file);
    $this->logger()->notice('Exported ' . count($report['names']) . ' distinct names to ' . $destination . '. Citations were not changed.');
    if ($report['unavailable_fields']) $this->logger()->warning('Unindexed default fields skipped: ' . implode(', ', $report['unavailable_fields']));
    return self::EXIT_SUCCESS;
  }

  /**
   * Validate a reviewed export; save approved/literal decisions only with --apply.
   *
   * @command flat-citation:names-import
   * @param source Reviewed JSON export; edit given/family and decision, preserving original.
   * @option apply Save reviewed decisions to citation configuration. Otherwise dry-run.
   */
  public function import(string $source, array $options = ['apply' => FALSE]): int {
    $json = file_get_contents($source);
    if ($json === FALSE) throw new \RuntimeException('Cannot read review file.');
    $report = json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($report)) throw new \InvalidArgumentException('Expected a JSON review object.');
    $count = $this->review->import($report, (bool) $options['apply']);
    $this->logger()->notice($count . ' reviewed decisions ' . ($options['apply'] ? 'saved.' : 'validated; no changes saved. Use --apply to save.'));
    return self::EXIT_SUCCESS;
  }
}
