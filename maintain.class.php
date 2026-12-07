<?php
defined('PHPWG_ROOT_PATH') or die('Hacking attempt!');

require_once __DIR__ . '/include/autoload.php';

use PiwigoVideoJs\Config\PluginConfig;
use PiwigoVideoJs\Config\SyncOptions;
use PiwigoVideoJs\Security\MetadataCodec;

/**
 * This class is used to expose maintenance methods to the plugins manager.
 * It must extend PluginMaintain and be named "PLUGINID_maintain"
 * where PLUGINID is the directory name of your plugin.
 */
class piwigo_videojs_maintain extends PluginMaintain
{
  private string $table;

  public function __construct(string $plugin_id)
  {
    parent::__construct($plugin_id);

    global $prefixeTable;

    $this->table = (isset($prefixeTable) && is_string($prefixeTable) ? $prefixeTable : '') . 'image_videojs';
  }

  /**
   * Migrates persisted vjs_conf via PluginConfig when legacy templates, skins,
   * or serialized payloads are detected.
   */
  private function migrateLegacyConfigIfNeeded(): void
  {
    global $conf;

    if (empty($conf['vjs_conf']))
    {
      return;
    }

    $decoded = MetadataCodec::decodeConfig($conf['vjs_conf'], PluginConfig::defaults());
    $normalized = PluginConfig::migrateLegacyConfig($decoded);

    if ($normalized !== $decoded || !is_array($conf['vjs_conf']))
    {
      conf_update_param('vjs_conf', $normalized, true);
    }
  }

  /**
   * Plugin installation: seeds canonical PluginConfig & SyncOptions defaults and creates
   * the InnoDB + utf8mb4 + MEDIUMTEXT metadata table.
   */
  public function install($plugin_version, &$errors = array()): void
  {
    global $conf;

    // Player configuration (canonical PluginConfig native array)
    if (empty($conf['vjs_conf']))
    {
      conf_update_param('vjs_conf', PluginConfig::defaults(), true);

      $q = 'UPDATE ' . CONFIG_TABLE . " SET `comment` = 'Player settings for piwigo-videojs plugin' WHERE `param` = 'vjs_conf';";
      pwg_query($q);
    }
    else
    {
      conf_update_param('vjs_conf', PluginConfig::fromRaw($conf['vjs_conf'])->toArray(), true);
    }

    // Sync configuration (canonical SyncOptions native array, never persisting binary paths)
    if (empty($conf['vjs_sync']))
    {
      conf_update_param('vjs_sync', SyncOptions::defaults(), true);

      $q = 'UPDATE ' . CONFIG_TABLE . " SET `comment` = 'Sync settings for piwigo-videojs plugin' WHERE `param` = 'vjs_sync';";
      pwg_query($q);
    }
    else
    {
      conf_update_param('vjs_sync', SyncOptions::fromConfig($conf['vjs_sync'])->toPersistedArray(), true);
    }

    // Keep customCSS separate as it can be a large entry
    if (!isset($conf['vjs_customcss']))
    {
      conf_update_param('vjs_customcss', '', true);
    }

    // Create table using InnoDB + utf8mb4 + MEDIUMTEXT
    pwg_query('
CREATE TABLE IF NOT EXISTS `' . $this->table . '` (
  `id` int(11) unsigned NOT NULL,
  `metadata` MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `date_metadata_update` DATE DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
  }

  /**
   * Plugin activation: migrates legacy player templates and serialized payloads if needed.
   */
  public function activate($plugin_version, &$errors = array()): void
  {
    $this->migrateLegacyConfigIfNeeded();
  }

  /**
   * Plugin deactivation.
   */
  public function deactivate(): void
  {
  }

  /**
   * Plugin (auto)update: migrates config/defaults and upgrades pre-existing tables to InnoDB/utf8mb4/MEDIUMTEXT.
   */
  public function update($old_version, $new_version, &$errors = array()): void
  {
    $this->install($new_version, $errors);

    pwg_query(
      'ALTER TABLE `' . $this->table . '` '
      . 'ENGINE=InnoDB, '
      . 'CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci, '
      . 'MODIFY `metadata` MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL;'
    );
  }

  /**
   * Plugin uninstallation: removes config parameters and drops metadata table safely.
   */
  public function uninstall(): void
  {
    conf_delete_param('vjs_conf');
    conf_delete_param('vjs_sync');
    conf_delete_param('vjs_customcss');

    pwg_query('DROP TABLE IF EXISTS `' . $this->table . '`;');
  }
}
