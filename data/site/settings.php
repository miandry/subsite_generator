<?php

// ── Subsite Generator template settings.php ────────────────────────────────
//
// Tokens replaced at provisioning time:
//   {{site_name}}        → subsite machine name (also used as DB name by default)
//   {{site_label}}       → human-readable site title
//   {{site_description}} → site tagline
//   {{site_logo}}        → URL to the site logo
//   {{site_theme}}       → default theme machine name
//   {{parent_site}}      → base URL of the parent/hub Drupal site
//   {{site_id}}          → node/entity ID on the parent site
//   {{uid}}              → user ID of the provisioning admin
//   {{email}}            → email of the provisioning admin
//   {{username}}         → username of the provisioning admin
//   {{user_database}}    → MySQL username
//   {{pass_database}}    → MySQL password
//   {{name_database}}    → MySQL database name (or SQLite path for SQLite driver)
//   {{default_config}}   → config sync directory name (usually == machine name)
//
// The $databases block below is replaced wholesale by SubsiteProvisioner::writeSiteSettings().

$databases['default']['default'] = [
  'database' => '{{name_database}}',
  'username' => '{{user_database}}',
  'password' => '{{pass_database}}',
  'host'     => '127.0.0.1',
  'port'     => '3306',
  'driver'   => 'mysql',
  'prefix'   => '',
];

$settings['hash_salt'] = 'REPLACE_WITH_RANDOM_HASH_SALT_{{site_name}}';
$settings['update_free_access'] = FALSE;
$settings['container_yamls'][] = $app_root . '/' . $site_path . '/services.yml';
$settings['file_scan_ignore_directories'] = ['node_modules', 'bower_components'];
$settings['entity_update_batch_size'] = 50;

// Config sync directory.
$settings['config_sync_directory'] = '../config/{{default_config}}';

// ── Custom subsite context (available to the site's own code) ──────────────
$settings['subsite_name']        = '{{site_name}}';
$settings['subsite_label']       = '{{site_label}}';
$settings['subsite_description'] = '{{site_description}}';
$settings['subsite_logo']        = '{{site_logo}}';
$settings['subsite_theme']       = '{{site_theme}}';
$settings['subsite_parent']      = '{{parent_site}}';
$settings['subsite_id']          = '{{site_id}}';
$settings['subsite_uid']         = '{{uid}}';
$settings['subsite_email']       = '{{email}}';
$settings['subsite_username']    = '{{username}}';
