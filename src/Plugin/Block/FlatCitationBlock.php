<?php

declare(strict_types=1);

namespace Drupal\flat_citation\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\flat_citation\Service\CitationGenerator;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

#[Block(
  id: 'flat_citation_block',
  admin_label: new \Drupal\Core\StringTranslation\TranslatableMarkup('FLAT citation from CMDI metadata'),
  category: new \Drupal\Core\StringTranslation\TranslatableMarkup('FLAT'),
)]
final class FlatCitationBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs a FLAT citation block.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly CitationGenerator $citationGenerator,
    private readonly RequestStack $requestStack,
    private readonly ConfigFactoryInterface $configFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('flat_citation.citation_generator'),
      $container->get('request_stack'),
      $container->get('config.factory'),
    );
  }

  /**
   * Cache contexts the citation varies by.
   *
   * The object comes from the path; the Solr visibility filter depends on
   * the user (allow-listed principals, bypass roles); the indexed document
   * language follows the interface language.
   */
  private const CACHE_CONTEXTS = ['url.path', 'route', 'user', 'languages:language_interface'];

  /**
   * {@inheritdoc}
   *
   * @return string[]
   *   The cache contexts.
   */
  public function getCacheContexts(): array {
    return Cache::mergeContexts(parent::getCacheContexts(), self::CACHE_CONTEXTS);
  }

  /**
   * {@inheritdoc}
   *
   * The citation's tags and its bounded max-age (end of the UTC day for the
   * "accessed" date, sooner after a failed lookup) come from the generator
   * and are attached to the build.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function build(): array {
    $cache = (new CacheableMetadata())->setCacheContexts(self::CACHE_CONTEXTS);
    $request = $this->requestStack->getCurrentRequest();
    if (!$request) {
      return ['#cache' => ['max-age' => 0]];
    }

    $path = (string) ($this->configuration['citation_path'] ?? $request->getPathInfo());
    $pid = $this->extractPid($path);
    if ($pid === NULL) {
      $build = [];
      $cache->applyTo($build);
      return $build;
    }

    $markup = $this->citationGenerator->generateCached($pid, $path, $cache);
    if ($markup === '') {
      $build = [];
      $cache->applyTo($build);
      return $build;
    }

    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['flat-citation-container']],
      '#attached' => ['library' => ['flat_citation/citations']],
      'content' => [
        '#markup' => $markup,
        // The default admin tag list removes interactive citation controls.
        // Keep Drupal's filtering, with only the required control tags added.
        '#allowed_tags' => array_merge(Xss::getAdminTagList(), ['label', 'select', 'option', 'button']),
      ],
    ];
    $cache->applyTo($build);
    return $build;
  }

  protected function blockAccess(\Drupal\Core\Session\AccountInterface $account): \Drupal\Core\Access\AccessResult {
    $request = $this->requestStack->getCurrentRequest();
    if (!$request) {
      return \Drupal\Core\Access\AccessResult::forbidden();
    }

    $path = (string) ($this->configuration['citation_path'] ?? $request->getPathInfo());
    $pid = $this->extractPid($path);
    // The decision depends on the path and the configured prefix.
    $result = $pid !== NULL ? \Drupal\Core\Access\AccessResult::allowed() : \Drupal\Core\Access\AccessResult::forbidden();
    return $result
      ->addCacheContexts(['url.path'])
      ->addCacheableDependency($this->configFactory->get('flat_citation.settings'));
  }

  private function extractPid(string $path): ?string {
    $prefix = rtrim((string) ($this->configFactory->get('flat_citation.settings')->get('path_prefix') ?: '/islandora/object/'), '/') . '/';
    if (!str_starts_with($path, $prefix)) {
      return NULL;
    }

    $suffix = substr($path, strlen($prefix));
    if ($suffix === FALSE || $suffix === '') {
      return NULL;
    }

    $parts = explode('/', trim($suffix, '/'));
    if (count($parts) !== 1 || $parts[0] === '') {
      return NULL;
    }

    return $parts[0];
  }

}
