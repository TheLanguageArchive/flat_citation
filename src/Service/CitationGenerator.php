<?php

declare(strict_types=1);

namespace Drupal\flat_citation\Service;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Component\Datetime\TimeInterface;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

final class CitationGenerator {

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerInterface $logger,
    private readonly TimeInterface $time,
  ) {}

  public function generate(string $pid, string $currentPath = ''): string {
    $today = gmdate('Y-m-d', $this->time->getRequestTime());
    $settings = $this->configFactory->get('flat_citation.settings');
    $siteName = (string) $this->configFactory->get('system.site')->get('name');

    if ($this->shouldHide($currentPath)) {
      return '';
    }

    $authors = '[author(s)]';
    $overrulingAuthors = '';
    $date = '';
    $overrulingDate = '';
    $title = '';
    $bundleTitle = '';
    $collectionTitle = '';
    $url = '';
    $type = '';
    $comment = '';
    $relatedCitation = '';
    $relatedCitationAuthors = '';
    $relatedCitationDate = '';
    $relatedCitationTitle = '';
    $relatedCitationPublication = '';
    $relatedCitationPublisher = '';
    $relatedCitationPersistentIdentifier = '';
    $relatedCitationComment = '';

    $result = '<h2>Citation</h2>';
    $message = 'This citation was extracted automatically from the available metadata and may contain inaccuracies. In case of multiple authors, the ordering is arbitrary. Please contact the archive staff in case you need help on how to cite this resource.';
    $noCitationMessage = 'A citation could not be generated automatically with the available metadata. Please contact the archive staff for help on how to cite this resource.';

    $ancestors = $this->ancestors($pid, (string) $settings->get('namespace_restriction'));
    if (empty($ancestors)) {
      return '';
    }

    $info = $this->ancestorInfo($ancestors);
    if (empty($info)) {
      return '';
    }

    $index = $this->indexByPid($info);
    if (!isset($index[$ancestors[0]])) {
      return '';
    }

    $current = $index[$ancestors[0]];
    $type = 'file';
    if (isset($current['RELS_EXT_hasModel_uri_ms']) && is_array($current['RELS_EXT_hasModel_uri_ms'])) {
      $models = $current['RELS_EXT_hasModel_uri_ms'];
      if (in_array('info:fedora/islandora:collectionCModel', $models, TRUE) && !in_array('info:fedora/islandora:sp_cmdiCModel', $models, TRUE)) {
        return '';
      }
      if (in_array('info:fedora/islandora:collectionCModel', $models, TRUE)) {
        $type = 'collection';
      }
      if (in_array('info:fedora/islandora:compoundCModel', $models, TRUE) && !in_array('info:fedora/islandora:collectionCModel', $models, TRUE)) {
        $type = 'bundle';
      }
    }

    $title = $this->firstField($current, [
      'CMD_Components_lat-corpus_Citation_Title_ms',
      'CMD_Components_lat-session_Citation_Title_ms',
      'CMD_Components_MPI_Collection_Citation_Title_ms',
      'CMD_Components_MPI_Bundle_Citation_Title_ms',
      'CMD_Components_lat-SL-session_Citation_Title_ms',
      'dc.title',
    ]);

    $url = $this->firstField($current, ['cmd.url']);

    foreach ($ancestors as $ancestor) {
      if (!isset($index[$ancestor])) {
        continue;
      }
      $doc = $index[$ancestor];
      $comment = $this->firstField($doc, [
        'CMD_Components_lat-corpus_Citation_Comment_ms',
        'CMD_Components_MPI_Collection_Citation_Comment_ms',
        'CMD_Components_lat-SL-corpus_Citation_Comment_ms',
      ]);
      if ($comment !== '') {
        break;
      }
    }

    foreach ($ancestors as $ancestor) {
      if (!isset($index[$ancestor])) {
        continue;
      }
      $doc = $index[$ancestor];
      $relatedCitationAuthors = $this->firstField($doc, [
        'CMD_Components_lat-corpus_RelatedCitation_Authors_ms',
        'CMD_Components_MPI_Collection_RelatedCitation_Authors_ms',
        'CMD_Components_lat-SL-corpus_RelatedCitation_Authors_ms',
      ]);
      $relatedCitationDate = $this->firstField($doc, [
        'CMD_Components_lat-corpus_RelatedCitation_Date_ms',
        'CMD_Components_MPI_Collection_RelatedCitation_Date_ms',
        'CMD_Components_lat-SL-corpus_RelatedCitation_Date_ms',
      ]);
      $relatedCitationTitle = $this->firstField($doc, [
        'CMD_Components_lat-corpus_RelatedCitation_Title_ms',
        'CMD_Components_MPI_Collection_RelatedCitation_Title_ms',
        'CMD_Components_lat-SL-corpus_RelatedCitation_Title_ms',
      ]);
      $relatedCitationPublication = $this->firstField($doc, [
        'CMD_Components_lat-corpus_RelatedCitation_Publication_ms',
        'CMD_Components_MPI_Collection_RelatedCitation_Publication_ms',
        'CMD_Components_lat-SL-corpus_RelatedCitation_Publication_ms',
      ]);
      $relatedCitationPublisher = $this->firstField($doc, [
        'CMD_Components_lat-corpus_RelatedCitation_Publisher_ms',
        'CMD_Components_MPI_Collection_RelatedCitation_Publisher_ms',
        'CMD_Components_lat-SL-corpus_RelatedCitation_Publisher_ms',
      ]);
      $relatedCitationPersistentIdentifier = $this->firstField($doc, [
        'CMD_Components_lat-corpus_RelatedCitation_PersistentIdentifier_ms',
        'CMD_Components_MPI_Collection_RelatedCitation_PersistentIdentifier_ms',
        'CMD_Components_lat-SL-corpus_RelatedCitation_PersistentIdentifier_ms',
      ]);
      $relatedCitationComment = $this->firstField($doc, [
        'CMD_Components_lat-corpus_RelatedCitation_Comment_ms',
        'CMD_Components_MPI_Collection_RelatedCitation_Comment_ms',
        'CMD_Components_lat-SL-corpus_RelatedCitation_Comment_ms',
      ]);
      if ($relatedCitationAuthors !== '') {
        break;
      }
    }

    if ($type === 'bundle' || $type === 'file') {
      foreach ($ancestors as $ancestor) {
        if (!isset($index[$ancestor])) {
          continue;
        }
        $doc = $index[$ancestor];
        $overrulingAuthors = $this->firstField($doc, [
          'CMD_Components_lat-corpus_Citation_Authors_ms',
          'CMD_Components_MPI_Collection_Citation_Authors_ms',
        ]);
        if ($overrulingAuthors !== '') {
          $authors = $overrulingAuthors;
          break;
        }
      }

      if ($overrulingAuthors === '') {
        foreach ($ancestors as $ancestor) {
          if (!isset($index[$ancestor])) {
            continue;
          }
          $doc = $index[$ancestor];
          if (!empty($doc['cmd.Contributor']) && is_array($doc['cmd.Contributor'])) {
            $authors = $this->authorsList($doc['cmd.Contributor']);
            break;
          }
        }
      }

      foreach ($ancestors as $ancestor) {
        if (!isset($index[$ancestor])) {
          continue;
        }
        $doc = $index[$ancestor];
        $overrulingDate = $this->firstField($doc, [
          'CMD_Components_lat-corpus_Citation_Date_ms',
          'CMD_Components_MPI_Collection_Citation_Date_ms',
        ]);
        if ($overrulingDate !== '') {
          $date = $overrulingDate;
          break;
        }
      }

      if ($overrulingDate === '') {
        foreach ($ancestors as $ancestor) {
          if (!isset($index[$ancestor])) {
            continue;
          }
          $doc = $index[$ancestor];
          $dateValue = $this->firstField($doc, ['cmd.CreationDate']);
          if ($dateValue === '') {
            continue;
          }
          $date = in_array($dateValue, ['Unspecified', 'Unknown'], TRUE) ? 'Date unknown' : substr($dateValue, 0, 4);
          break;
        }
      }
    }

    if ($type === 'file') {
      if (!empty($current['dc.identifier']) && is_array($current['dc.identifier'])) {
        foreach ($current['dc.identifier'] as $identifier) {
          if (is_string($identifier) && str_starts_with($identifier, 'https://hdl.handle.net')) {
            $url = $identifier;
            break;
          }
        }
      }

      $parent = $this->firstField($current, ['RELS_EXT_isConstituentOf_uri_ms']);
      if ($parent !== '') {
        $parent = str_replace('info:fedora/', '', $parent);
        $parentInfo = $this->ancestorInfo([$parent]);
        $parentIndex = $this->indexByPid($parentInfo);

        if (isset($parentIndex[$parent])) {
          $parentDoc = $parentIndex[$parent];
          $bundleTitle = $this->firstField($parentDoc, [
            'CMD_Components_lat-session_Citation_Title_ms',
            'CMD_Components_MPI_Bundle_Citation_Title_ms',
            'CMD_Components_lat-SL-session_Citation_Title_ms',
            'dc.title',
          ]);

          $overrulingDate = $this->firstField($parentDoc, [
            'CMD_Components_lat-session_Citation_Date_ms',
            'CMD_Components_MPI_Bundle_Citation_Date_ms',
            'CMD_Components_lat-SL-session_Citation_Date_ms',
          ]);
          if ($overrulingDate !== '') {
            $date = $overrulingDate;
          }
          else {
            $dateValue = $this->firstField($parentDoc, ['cmd.CreationDate']);
            if ($dateValue !== '') {
              $date = in_array($dateValue, ['Unspecified', 'Unknown'], TRUE) ? 'Date unknown' : substr($dateValue, 0, 4);
            }
          }

          $overrulingAuthors = $this->firstField($parentDoc, [
            'CMD_Components_lat-session_Citation_Authors_ms',
            'CMD_Components_MPI_Bundle_Citation_Authors_ms',
            'CMD_Components_lat-SL-session_Citation_Authors_ms',
          ]);
          if ($overrulingAuthors !== '') {
            $authors = $overrulingAuthors;
          }
          elseif (!empty($parentDoc['cmd.Contributor']) && is_array($parentDoc['cmd.Contributor'])) {
            $authors = $this->authorsList($parentDoc['cmd.Contributor']);
          }

          $comment = $this->firstField($parentDoc, [
            'CMD_Components_lat-session_Citation_Comment_ms',
            'CMD_Components_MPI_Bundle_Citation_Comment_ms',
            'CMD_Components_lat-SL-session_Citation_Comment_ms',
          ]);

          $relatedCitationAuthors = $this->firstField($parentDoc, [
            'CMD_Components_lat-session_RelatedCitation_Authors_ms',
            'CMD_Components_MPI_Bundle_RelatedCitation_Authors_ms',
            'CMD_Components_lat-SL-session_RelatedCitation_Authors_ms',
          ]);
          $relatedCitationDate = $this->firstField($parentDoc, [
            'CMD_Components_lat-session_RelatedCitation_Date_ms',
            'CMD_Components_MPI_Bundle_RelatedCitation_Date_ms',
            'CMD_Components_lat-SL-session_RelatedCitation_Date_ms',
          ]);
          $relatedCitationTitle = $this->firstField($parentDoc, [
            'CMD_Components_lat-session_RelatedCitation_Title_ms',
            'CMD_Components_MPI_Bundle_RelatedCitation_Title_ms',
            'CMD_Components_lat-SL-session_RelatedCitation_Title_ms',
          ]);
          $relatedCitationPublication = $this->firstField($parentDoc, [
            'CMD_Components_lat-session_RelatedCitation_Publication_ms',
            'CMD_Components_MPI_Bundle_RelatedCitation_Publication_ms',
            'CMD_Components_lat-SL-session_RelatedCitation_Publication_ms',
          ]);
          $relatedCitationPublisher = $this->firstField($parentDoc, [
            'CMD_Components_lat-session_RelatedCitation_Publisher_ms',
            'CMD_Components_MPI_Bundle_RelatedCitation_Publisher_ms',
            'CMD_Components_lat-SL-session_RelatedCitation_Publisher_ms',
          ]);
          $relatedCitationComment = $this->firstField($parentDoc, [
            'CMD_Components_lat-session_RelatedCitation_Comment_ms',
            'CMD_Components_MPI_Bundle_RelatedCitation_Comment_ms',
            'CMD_Components_lat-SL-session_RelatedCitation_Comment_ms',
          ]);
          $relatedCitationPersistentIdentifier = $this->firstField($parentDoc, [
            'CMD_Components_lat-session_RelatedCitation_PersistentIdentifier_ms',
            'CMD_Components_MPI_Bundle_RelatedCitation_PersistentIdentifier_ms',
            'CMD_Components_lat-SL-session_RelatedCitation_PersistentIdentifier_ms',
          ]);
        }
      }
    }

    if ($type === 'collection') {
      $topCollection = TRUE;
      foreach (array_slice($ancestors, 1) as $ancestor) {
        if (!isset($index[$ancestor])) {
          continue;
        }
        if ($this->firstField($index[$ancestor], ['cmd.url']) !== '') {
          $topCollection = FALSE;
          break;
        }
      }
      if ($topCollection) {
        $type = 'top-collection';
      }

      foreach ($ancestors as $ancestor) {
        if (!isset($index[$ancestor])) {
          continue;
        }
        $doc = $index[$ancestor];
        $overrulingAuthors = $this->firstField($doc, [
          'CMD_Components_lat-corpus_Citation_Authors_ms',
          'CMD_Components_MPI_Collection_Citation_Authors_ms',
        ]);
        if ($overrulingAuthors !== '') {
          $authors = $overrulingAuthors;
          break;
        }
      }

      foreach ($ancestors as $ancestor) {
        if (!isset($index[$ancestor])) {
          continue;
        }
        $doc = $index[$ancestor];
        $overrulingDate = $this->firstField($doc, [
          'CMD_Components_lat-corpus_Citation_Date_ms',
          'CMD_Components_MPI_Collection_Citation_Date_ms',
        ]);
        if ($overrulingDate !== '') {
          $date = $overrulingDate;
          break;
        }
      }

      if ($date === '' || $overrulingAuthors === '') {
        $facetResult = $this->query(
          sprintf('ancestors_ms:("info:fedora/%s" OR "%s")', $pid, $pid),
          [
            'rows' => '0',
            'facet' => 'true',
            'facet.mincount' => '1',
            'facet.field' => ['cmd.Contributor', 'cmd.CreationDate'],
            'fl' => 'PID',
          ],
        );

        $facetFields = $facetResult['facet_counts']['facet_fields'] ?? [];
        $contributors = isset($facetFields['cmd.Contributor']) && is_array($facetFields['cmd.Contributor']) ? array_keys($facetFields['cmd.Contributor']) : [];
        $dateValues = isset($facetFields['cmd.CreationDate']) && is_array($facetFields['cmd.CreationDate']) ? array_keys($facetFields['cmd.CreationDate']) : [];

        if (!empty($dateValues) && $date === '') {
          $date = $this->dateRange($dateValues);
        }
        if (!empty($contributors) && $overrulingAuthors === '') {
          $authors = $this->authorsList($contributors);
        }
      }
    }

    if ($type !== 'top-collection') {
      $topDown = array_reverse($ancestors);
      foreach ($topDown as $ancestor) {
        if (!isset($index[$ancestor])) {
          continue;
        }
        $doc = $index[$ancestor];
        if ($this->firstField($doc, ['cmd.url']) === '') {
          continue;
        }
        $collectionTitle = $this->firstField($doc, [
          'CMD_Components_lat-corpus_Citation_Title_ms',
          'CMD_Components_MPI_Collection_Citation_Title_ms',
          'dc.title',
        ]);
        if ($collectionTitle !== '') {
          break;
        }
      }
    }

    if (($type === 'top-collection' && ($date === '' || $title === '' || $url === '')) || ($type !== 'top-collection' && ($date === '' || $title === '' || $collectionTitle === '' || $url === ''))) {
      return $result . $this->escape($noCitationMessage);
    }

    switch ($type) {
      case 'file':
        $object = 'File <i>"' . $this->escape($title) . '"</i> in collection "' . $this->escape($collectionTitle) . '", bundle "' . $this->escape($bundleTitle) . '"';
        break;

      case 'bundle':
      case 'collection':
        $object = 'Item <i>"' . $this->escape($title) . '"</i> in collection "' . $this->escape($collectionTitle) . '"';
        break;

      case 'top-collection':
      default:
        $object = 'Collection <i>"' . $this->escape($title) . '"</i>';
        break;
    }

    if ($authors === '[author(s)]') {
      $message .= ' Author information could not be extracted automatically for this resource.';
    }

    $result .= '<div class="well citation"><p>' .
      $this->escape($authors) . ' (' . $this->escape($date) . '). ' .
      $object . '. ' . $this->escape($siteName) . '. ' .
      '<a href="' . $this->escape($url) . '" rel="noopener">' . $this->escape($url) . '</a>. ' .
      '(Accessed ' . $this->escape($today) . ')</p>';

    if ($comment !== '') {
      $result .= '<p class="comment">' . $this->escape($comment) . '</p>';
    }

    if ($overrulingAuthors === '' && $overrulingDate === '') {
      $result .= '<p><i><small>Note: ' . $this->escape($message) . '</small></i></p>';
    }

    if ($relatedCitationAuthors !== '' && $relatedCitationTitle !== '' && $relatedCitationDate !== '' && $relatedCitationPublication !== '' && $relatedCitationPublisher !== '') {
      $relatedCitation = $this->escape($relatedCitationAuthors) . ' (' . $this->escape($relatedCitationDate) . '). ' . $this->escape($relatedCitationTitle) . '. <i>' . $this->escape($relatedCitationPublication) . '</i>. ' . $this->escape($relatedCitationPublisher) . '. ';
    }
    elseif ($relatedCitationAuthors !== '' && $relatedCitationTitle !== '' && $relatedCitationDate !== '' && $relatedCitationPublisher !== '') {
      $relatedCitation = $this->escape($relatedCitationAuthors) . ' (' . $this->escape($relatedCitationDate) . '). <i>' . $this->escape($relatedCitationTitle) . '</i>. ' . $this->escape($relatedCitationPublisher) . '. ';
    }

    if ($relatedCitationPersistentIdentifier !== '') {
      $relatedCitation .= $this->escape($relatedCitationPersistentIdentifier);
    }

    if ($relatedCitation !== '') {
      $result .= '<p>When using this resource, please cite the following publication as well:</p>';
      $result .= '<p>' . $relatedCitation . '</p>';
    }

    if ($relatedCitationComment !== '') {
      $result .= '<p class="comment">' . $this->escape($relatedCitationComment) . '</p>';
    }

    $result .= '</div>';
    return Xss::filterAdmin($result);
  }

  private function shouldHide(string $path): bool {
    return (bool) preg_match('/.*islandora\/object\/.+\/.+/', $path);
  }

  /**
   * @return string[]
   *   Ancestor PIDs, including the current PID.
   */
  private function ancestors(string $pid, string $namespaceRestriction): array {
    $params = [
      'fl' => 'ancestors_ms',
      'rows' => '1',
    ];

    $namespaceList = trim($namespaceRestriction);
    if ($namespaceList !== '') {
      $namespaces = preg_split('/[,|\s]+/', $namespaceList) ?: [];
      $clauses = [];
      foreach (array_filter($namespaces) as $namespace) {
        $clauses[] = sprintf('PID:%s\\:*', $namespace);
      }
      if (!empty($clauses)) {
        $params['fq'] = implode(' OR ', $clauses);
      }
    }

    $data = $this->query(sprintf('PID:"%s"', $pid), $params);
    $first = $data['response']['docs'][0]['ancestors_ms'] ?? [];
    if (!is_array($first)) {
      return [];
    }

    array_unshift($first, $pid);
    return $first;
  }

  /**
   * @param string[] $ancestors
   *   Ancestor PIDs.
   *
   * @return list<array<string, mixed>>
   *   Solr documents for the ancestors.
   */
  private function ancestorInfo(array $ancestors): array {
    if (empty($ancestors)) {
      return [];
    }

    $data = $this->query($this->ancestorsQuery($ancestors), ['fl' => $this->fieldsList()]);
    if (($data['response']['numFound'] ?? 0) === 0) {
      return [];
    }
    return isset($data['response']['docs']) && is_array($data['response']['docs']) ? $data['response']['docs'] : [];
  }

  /**
   * @param string[] $ancestors
   *   Ancestor PIDs.
   */
  private function ancestorsQuery(array $ancestors): string {
    $parts = [];
    foreach ($ancestors as $ancestor) {
      $parts[] = sprintf('PID:("info:fedora/%1$s" OR "%1$s")', $ancestor);
    }
    return implode(' OR ', $parts);
  }

  private function fieldsList(): string {
    return 'PID,dc.title,cmd.Contributor,cmd.CreationDate,cmd.url,RELS_EXT_hasModel_uri_ms,RELS_EXT_isConstituentOf_uri_ms,dc.identifier,CMD_Components_lat-corpus_Citation_Authors_ms,CMD_Components_lat-corpus_Citation_Date_ms,CMD_Components_lat-corpus_Citation_Title_ms,CMD_Components_lat-corpus_Citation_Comment_ms,CMD_Components_lat-session_Citation_Authors_ms,CMD_Components_lat-session_Citation_Date_ms,CMD_Components_lat-session_Citation_Title_ms,CMD_Components_lat-session_Citation_Comment_ms,CMD_Components_MPI_Collection_Citation_Authors_ms,CMD_Components_MPI_Collection_Citation_Date_ms,CMD_Components_MPI_Collection_Citation_Title_ms,CMD_Components_MPI_Collection_Citation_Comment_ms,CMD_Components_MPI_Bundle_Citation_Authors_ms,CMD_Components_MPI_Bundle_Citation_Date_ms,CMD_Components_MPI_Bundle_Citation_Title_ms,CMD_Components_MPI_Bundle_Citation_Comment_ms,CMD_Components_lat-SL-session_Citation_Authors_ms,CMD_Components_lat-SL-session_Citation_Date_ms,CMD_Components_lat-SL-session_Citation_Title_ms,CMD_Components_lat-SL-session_Citation_Comment_ms,CMD_Components_lat-corpus_RelatedCitation_Authors_ms,CMD_Components_lat-corpus_RelatedCitation_Date_ms,CMD_Components_lat-corpus_RelatedCitation_Title_ms,CMD_Components_lat-corpus_RelatedCitation_Publication_ms,CMD_Components_lat-corpus_RelatedCitation_Publisher_ms,CMD_Components_lat-corpus_RelatedCitation_PersistentIdentifier_ms,CMD_Components_lat-corpus_RelatedCitation_Comment_ms,CMD_Components_lat-session_RelatedCitation_Authors_ms,CMD_Components_lat-session_RelatedCitation_Date_ms,CMD_Components_lat-session_RelatedCitation_Title_ms,CMD_Components_lat-session_RelatedCitation_Publication_ms,CMD_Components_lat-session_RelatedCitation_Publisher_ms,CMD_Components_lat-session_RelatedCitation_PersistentIdentifier_ms,CMD_Components_lat-session_RelatedCitation_Comment_ms,CMD_Components_MPI_Collection_RelatedCitation_Authors_ms,CMD_Components_MPI_Collection_RelatedCitation_Date_ms,CMD_Components_MPI_Collection_RelatedCitation_Title_ms,CMD_Components_MPI_Collection_RelatedCitation_Publication_ms,CMD_Components_MPI_Collection_RelatedCitation_Publisher_ms,CMD_Components_MPI_Collection_RelatedCitation_PersistentIdentifier_ms,CMD_Components_MPI_Collection_RelatedCitation_Comment_ms,CMD_Components_MPI_Bundle_RelatedCitation_Authors_ms,CMD_Components_MPI_Bundle_RelatedCitation_Date_ms,CMD_Components_MPI_Bundle_RelatedCitation_Title_ms,CMD_Components_MPI_Bundle_RelatedCitation_Publication_ms,CMD_Components_MPI_Bundle_RelatedCitation_Publisher_ms,CMD_Components_MPI_Bundle_RelatedCitation_PersistentIdentifier_ms,CMD_Components_MPI_Bundle_RelatedCitation_Comment_ms,CMD_Components_lat-SL-session_RelatedCitation_Authors_ms,CMD_Components_lat-SL-session_RelatedCitation_Date_ms,CMD_Components_lat-SL-session_RelatedCitation_Title_ms,CMD_Components_lat-SL-session_RelatedCitation_Publication_ms,CMD_Components_lat-SL-session_RelatedCitation_Publisher_ms,CMD_Components_lat-SL-session_RelatedCitation_PersistentIdentifier_ms,CMD_Components_lat-SL-session_RelatedCitation_Comment_ms,CMD_Components_lat-SL-corpus_Citation_Comment_ms,CMD_Components_lat-SL-corpus_RelatedCitation_Authors_ms,CMD_Components_lat-SL-corpus_RelatedCitation_Date_ms,CMD_Components_lat-SL-corpus_RelatedCitation_Title_ms,CMD_Components_lat-SL-corpus_RelatedCitation_Publication_ms,CMD_Components_lat-SL-corpus_RelatedCitation_Publisher_ms,CMD_Components_lat-SL-corpus_RelatedCitation_PersistentIdentifier_ms,CMD_Components_lat-SL-corpus_RelatedCitation_Comment_ms';
  }

  /**
   * @param array<string, mixed> $params
   *   Solr query parameters.
   *
   * @return array<string, mixed>
   *   Decoded Solr response.
   */
  private function query(string $query, array $params = []): array {
    $solrUrl = rtrim((string) $this->configFactory->get('flat_citation.settings')->get('solr_url'), '/');
    if ($solrUrl === '') {
      return [];
    }

    $params = array_merge([
      'q' => $query,
      'wt' => 'json',
      'start' => '0',
      'rows' => '1000',
    ], $params);

    try {
      $response = $this->httpClient->request('GET', $solrUrl . '/select', ['query' => $params]);
      $decoded = json_decode((string) $response->getBody(), TRUE);
      return is_array($decoded) ? $decoded : [];
    }
    catch (\Throwable $e) {
      $this->logger->error('Error searching Solr index: @message', ['@message' => $e->getMessage()]);
      return [];
    }
  }

  /**
   * @param mixed[] $dates
   *   Date values from metadata.
   */
  private function dateRange(array $dates): string {
    $years = [];
    foreach ($dates as $date) {
      if (!is_string($date) || str_contains($date, 'Un')) {
        continue;
      }
      $years[] = substr($date, 0, 4);
    }
    sort($years);
    if (empty($years)) {
      return '';
    }
    $first = reset($years);
    $last = end($years);
    return $first === $last ? (string) $first : $first . ' - ' . $last;
  }

  /**
   * @param mixed[] $authors
   *   Author values from metadata.
   */
  private function authorsList(array $authors): string {
    $authors = array_values(array_filter($authors, fn ($value) => is_string($value) && $value !== ''));
    $count = count($authors);
    if ($count === 0) {
      return '[author(s)]';
    }
    if ($count === 1) {
      return $authors[0];
    }
    if ($count === 2) {
      return implode(' and ', $authors);
    }
    $last = array_pop($authors);
    return implode(', ', $authors) . ', and ' . $last;
  }

  /**
   * @param array<string, mixed> $doc
   *   Solr document.
   * @param string[] $fieldNames
   *   Candidate field names.
   */
  private function firstField(array $doc, array $fieldNames): string {
    foreach ($fieldNames as $fieldName) {
      if (!array_key_exists($fieldName, $doc)) {
        continue;
      }
      $value = $doc[$fieldName];
      if (is_array($value)) {
        $value = $value[0] ?? '';
      }
      if (is_string($value) && $value !== '') {
        return $value;
      }
    }
    return '';
  }

  /**
   * @param list<array<string, mixed>> $docs
   *   Solr documents.
   *
   * @return array<string, array<string, mixed>>
   *   Documents keyed by PID.
   */
  private function indexByPid(array $docs): array {
    $index = [];
    foreach ($docs as $doc) {
      if (!is_array($doc) || !isset($doc['PID']) || !is_string($doc['PID'])) {
        continue;
      }
      $index[$doc['PID']] = $doc;
    }
    return $index;
  }

  private function escape(string $value): string {
    return Html::escape($value);
  }

}
