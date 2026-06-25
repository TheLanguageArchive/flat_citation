<?php

declare(strict_types=1);

namespace Drupal\flat_citation\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Config\ConfigFactoryInterface;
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
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function build(): array {
    $request = $this->requestStack->getCurrentRequest();
    if (!$request) {
      return [];
    }

    $path = $request->getPathInfo();
    $pid = $this->extractPid($path);
    if ($pid === NULL) {
      return [];
    }

    $markup = $this->citationGenerator->generate($pid, $path);
    if ($markup === '') {
      return [];
    }

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['flat-citation-container']],
      'content' => [
        '#markup' => $markup,
      ],
      '#cache' => [
        'contexts' => ['url.path', 'route'],
      ],
    ];
  }

  protected function blockAccess(\Drupal\Core\Session\AccountInterface $account): \Drupal\Core\Access\AccessResult {
    $request = $this->requestStack->getCurrentRequest();
    if (!$request) {
      return \Drupal\Core\Access\AccessResult::forbidden();
    }

    $pid = $this->extractPid($request->getPathInfo());
    return $pid !== NULL ? \Drupal\Core\Access\AccessResult::allowed() : \Drupal\Core\Access\AccessResult::forbidden();
  }

  private function extractPid(string $path): ?string {
    $prefix = rtrim((string) $this->configFactory->get('flat_citation.settings')->get('path_prefix'), '/') . '/';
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
