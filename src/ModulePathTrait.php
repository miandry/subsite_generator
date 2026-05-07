<?php

namespace Drupal\subsite_generator;

/**
 * Provides a helper that resolves the subsite_generator module path at runtime.
 *
 * Using this trait avoids every class hard-coding
 * "modules/custom/subsite_generator", which breaks if the module is ever moved
 * (e.g. to a contrib or profile directory).
 */
trait ModulePathTrait {

  /**
   * Returns the module's path relative to the Drupal root (no trailing slash).
   *
   * Example return value: "modules/custom/subsite_generator"
   */
  private static function modulePath(): string {
    return \Drupal::service('module_handler')
      ->getModule('subsite_generator')
      ->getPath();
  }

}
