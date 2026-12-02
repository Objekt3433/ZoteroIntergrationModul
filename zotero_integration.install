<?php

/**
 * @file
 * Installations- und Update-Funktionen für Zotero Integration.
 */

/**
 * Implements hook_install().
 */
function zotero_integration_install() {

  \Drupal::service('zotero_integration.config_installer')
    ->installMissingConfig();

}