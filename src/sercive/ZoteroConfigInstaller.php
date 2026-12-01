<?php

namespace Drupal\zotero_integration\Service;

use Drupal\Core\Config\FileStorage;

/**
 * Installiert fehlende Zotero-Konfigurationen.
 */
class ZoteroConfigInstaller {

  /**
   * Erstellt fehlende Konfigurationsentitäten.
   */
  public function installMissingConfig(): array {

    $module_path = \Drupal::service('extension.list.module')
      ->getPath('zotero_integration');

    // Verzeichnisse mit Konfigurationsdateien.
    $directories = [
      'config/install',
      'config/publication/fields',
      'config/publication/taxonomy',
      'config/publication/displays',
    ];

    $active = \Drupal::service('config.storage');
    $entity_type_manager = \Drupal::entityTypeManager();

    $installed = [];

    // Reihenfolge der Konfigurationsentitäten.
    $types = [
      'node.type.' => 'node_type',
      'taxonomy.vocabulary.' => 'taxonomy_vocabulary',
      'core.base_field_override.' => 'base_field_override',
      'field.storage.' => 'field_storage_config',
      'field.field.' => 'field_config',
      'core.entity_form_display.' => 'entity_form_display',
      'core.entity_view_display.' => 'entity_view_display',
    ];

    foreach ($types as $prefix => $entity_type) {

      foreach ($directories as $directory) {

        $path = $module_path . '/' . $directory;

        // Noch nicht vorhandene Ordner überspringen.
        if (!is_dir($path)) {
          continue;
        }

        $source = new FileStorage($path);

        foreach ($source->listAll($prefix) as $name) {

          // Bestehende Konfiguration nicht überschreiben.
          if ($active->exists($name)) {
            continue;
          }

          $data = $source->read($name);

          if (!$data) {
            continue;
          }

          $entity_type_manager
            ->getStorage($entity_type)
            ->create($data)
            ->save();

          $installed[] = $name;
        }
      }
    }

    return $installed;
  }

}