<?php

declare(strict_types=1);

namespace Drupal\flat_citation\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\flat_citation\Service\CitationGenerator;
use Drupal\flat_citation\Service\NameInterpreter;

/** Configures the Search API fields used to build citations. */
final class SettingsForm extends ConfigFormBase {

  /**
   * The citation elements and their labels.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   */
  private function elements(): array {
    return [
      'title' => $this->t('Title'),
      'authors' => $this->t('Authors / contributors'),
      'date' => $this->t('Data collection / creation date'),
      'persistent_identifier' => $this->t('Persistent identifier / URL'),
      'comment' => $this->t('Citation note'),
      'isbn' => $this->t('ISBN'),
      'edition' => $this->t('Edition'),
      'oclc_number' => $this->t('OCLC number'),
      'related_authors' => $this->t('Related publication authors'),
      'related_date' => $this->t('Related publication date'),
      'related_title' => $this->t('Related publication title'),
      'related_publication' => $this->t('Related journal or publication'),
      'related_publisher' => $this->t('Related publisher'),
      'related_persistent_identifier' => $this->t('Related persistent identifier'),
      'related_comment' => $this->t('Related citation note'),
    ];
  }

  public function getFormId(): string {
    return 'flat_citation_settings';
  }

  protected function getEditableConfigNames(): array {
    return ['flat_citation.settings'];
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('flat_citation.settings');
    $indexId = (string) ($this->config('flat_browser.settings')->get('search_api_index') ?: 'default_solr_index');
    $index = \Drupal::entityTypeManager()->getStorage('search_api_index')->load($indexId);
    $available = $index ? array_keys($index->getFields()) : [];

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Map citation elements to field IDs in the FLAT Browser Search API index (@index). Enter one field ID per line, in preference order. The first populated field is used. Changes to these mappings do not require reindexing when the fields are already indexed.', ['@index' => $indexId]) . '</p>',
    ];
    $form['available_fields'] = [
      '#type' => 'details',
      '#title' => $this->t('Available indexed field IDs'),
      '#open' => FALSE,
    ];
    $form['available_fields']['list'] = [
      '#markup' => $available
        ? '<code>' . implode('</code>, <code>', array_map([\Drupal\Component\Utility\Html::class, 'escape'], $available)) . '</code>'
        : '<p>' . $this->t('The selected Search API index could not be loaded.') . '</p>',
    ];

    $form['path_prefix'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Object path prefix'),
      '#default_value' => $config->get('path_prefix') ?: '/islandora/object/',
      '#description' => $this->t('Canonical prefix for Islandora object URLs.'),
    ];

    $configured = $config->get('field_mappings') ?? [];
    foreach (['primary' => $this->t('Citation fields'), 'related' => $this->t('Related publication fields')] as $group => $label) {
      $form[$group] = [
        '#type' => 'details',
        '#title' => $label,
        '#open' => $group === 'primary',
        '#tree' => TRUE,
      ];
    }
    foreach ($this->elements() as $element => $label) {
      $group = str_starts_with($element, 'related_') ? 'related' : 'primary';
      $fields = $configured[$element] ?? CitationGenerator::DEFAULT_FIELD_MAPPINGS[$element];
      $form[$group][$element] = [
        '#type' => 'textarea',
        '#title' => $label,
        '#default_value' => implode("\n", is_array($fields) ? $fields : []),
        '#rows' => 2,
        '#description' => match ($element) {
          'authors' => $this->t('Search API field IDs, one per line. Citation authors and custom fields on the object or its ancestors take priority. Collections otherwise aggregate contributors from their visible descendants. Leave empty to omit authors.'),
          'date' => $this->t('Search API field IDs, one per line. Data collection or creation dates supply the citation year or range. Citation-date overrides and custom fields on the object or its ancestors take priority. Collections otherwise aggregate visible descendant dates into a year range. Indexed CMDI start/end dates supply a fallback when creation dates are missing. Leave empty to omit the date.'),
          default => $this->t('Search API field IDs, one per line. Leave empty to omit this element.'),
        },
      ];
    }

    $form['names'] = ['#type' => 'details', '#title' => $this->t('Name interpretation proposals'), '#tree' => TRUE];
    $form['names']['name_order'] = [
      '#type' => 'select', '#title' => $this->t('Default name order'),
      '#options' => ['given-first' => $this->t('Given names first'), 'family-first' => $this->t('Family name first'), 'unknown' => $this->t('Unknown; do not propose a split')],
      '#default_value' => $config->get('name_order') ?? 'given-first',
      '#description' => $this->t('Used by the name review export. Only approved interpretations change citations; unreviewed names stay intact.'),
    ];
    $form['names']['name_particles'] = [
      '#type' => 'textarea', '#title' => $this->t('Surname particles'),
      '#default_value' => implode("\n", $config->get('name_particles') ?? NameInterpreter::PARTICLES),
      '#description' => $this->t('One particle or sequence per line, such as van der or de la. Proposals still require review.'),
    ];
    $form['names']['name_compound_surnames'] = [
      '#type' => 'textarea', '#title' => $this->t('Known compound surnames'),
      '#default_value' => implode("\n", $config->get('name_compound_surnames') ?? ['Ngue Um']),
      '#description' => $this->t('One surname per line, such as Ngue Um. The longest matching surname takes priority.'),
    ];
    $form['names']['name_collection_orders'] = [
      '#type' => 'textarea', '#title' => $this->t('Collection name-order conventions'),
      '#default_value' => implode("\n", array_map(static fn(array $rule): string => $rule['collection'] . '|' . $rule['order'], $config->get('name_collection_orders') ?? [])),
      '#description' => $this->t('One collection node ID and order per line: 42|given-first, 73|family-first, or 81|unknown. Used when exporting that collection. A command-line order overrides this setting.'),
    ];
    return parent::buildForm($form, $form_state);
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    $seen = [];
    foreach (NameInterpreter::lines((string) $form_state->getValue(['names', 'name_collection_orders'])) as $line) {
      $rule = array_map('trim', explode('|', $line));
      if (count($rule) !== 2 || !preg_match('/^[1-9][0-9]*$/D', $rule[0]) || !in_array($rule[1], NameInterpreter::ORDERS, TRUE) || isset($seen[$rule[0]])) {
        $form_state->setErrorByName('names][name_collection_orders', $this->t('Each collection needs one unique node ID and a valid order, such as 42|given-first.'));
      }
      $seen[$rule[0]] = TRUE;
    }
    foreach ($this->elements() as $element => $label) {
      $group = str_starts_with($element, 'related_') ? 'related' : 'primary';
      foreach ($this->parseFields((string) $form_state->getValue([$group, $element])) as $fieldId) {
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $fieldId)) {
          $form_state->setErrorByName($group . '][' . $element, $this->t('@element contains an invalid Search API field ID: @field', ['@element' => $label, '@field' => $fieldId]));
        }
      }
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    $mappings = [];
    foreach ($this->elements() as $element => $label) {
      $group = str_starts_with($element, 'related_') ? 'related' : 'primary';
      $mappings[$element] = $this->parseFields((string) $form_state->getValue([$group, $element]));
    }
    $this->config('flat_citation.settings')
      ->set('path_prefix', (string) $form_state->getValue('path_prefix'))
      ->set('field_mappings', $mappings)
      ->set('name_order', $form_state->getValue(['names', 'name_order']) ?? 'given-first')
      ->set('name_particles', NameInterpreter::lines((string) $form_state->getValue(['names', 'name_particles'])))
      ->set('name_compound_surnames', NameInterpreter::lines((string) $form_state->getValue(['names', 'name_compound_surnames'])))
      ->set('name_collection_orders', array_map(static function (string $line): array {
        [$collection, $order] = array_map('trim', explode('|', $line));
        return ['collection' => $collection, 'order' => $order];
      }, NameInterpreter::lines((string) $form_state->getValue(['names', 'name_collection_orders']))))
      ->save();
  }

  /** @return list<string> */
  private function parseFields(string $value): array {
    return array_values(array_unique(array_filter(preg_split('/[\s,]+/', trim($value)) ?: [])));
  }

}
