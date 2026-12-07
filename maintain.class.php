<?php
defined('PHPWG_ROOT_PATH') or die('Hacking attempt!');

require_once __DIR__ . '/include/VjsMetadataCodec.php';

/**
 * This class is used to expose maintenance methods to the plugins manager
 * It must extends PluginMaintain and be named "PLUGINID_maintain"
 * where PLUGINID is the directory name of your plugin.
 */
class piwigo_videojs_maintain extends PluginMaintain
{
  private const LEGACY_PLAYERS = array(
    'vjs-4-player.tpl',
    'vjs-5-player.tpl',
    'vjs-6-player.tpl',
  );

  private $default_conf = array(
    'skin' => 'vjs-default-skin',
    'max_height' => '720',
    'preload' => 'auto',
    'controls' => true,
    'autoplay' => false,
    'loop' => false,
    'volume' => '1',
    'upscale' => false,
    'plugins' => array(
      'zoomrotate' => false,
      'thumbnails' => false,
      'watermark' => false,
      'resolution' => false,
    ),
    'player' => 'html5-player.tpl',
    'metadata' => true,
  );

  private $default_sync_options = array(
    'metadata' => true,
    'representative' => true,
    'poster' => true,
    'postersec' => 4,
    'output' => 'jpg',
    'posteroverlay' => false,
    'posteroverwrite' => false,
    'thumb' => false,
    'thumbsec' => 5,
    'thumbsize' => '120x68',
    'thumboverwrite' => false,
    'simulate' => true,
    'cat_id' => 0,
    'subcats_included' => true,
  );

  private $table;

  function __construct($plugin_id)
  {
    parent::__construct($plugin_id); // always call parent constructor

    global $prefixeTable;

    // Class members can't be declared with computed values so initialization is done here
    $this->table = (isset($prefixeTable) && is_string($prefixeTable) ? $prefixeTable : '') . 'image_videojs';
  }

  /**
   * Normalizes vjs_conf, migrating purged legacy Video.js v4/v5/v6 player templates
   * to vjs-7-player.tpl and removing missing legacy skin names.
   *
   * @param array<string, mixed> $config
   * @return array<string, mixed>
   */
  private function normalizePlayerConf(array $config): array
  {
    if (isset($config['player']) && in_array($config['player'], self::LEGACY_PLAYERS, true))
    {
      $config['player'] = 'vjs-7-player.tpl';
    }
    if (isset($config['skin']) && $config['skin'] === 'vjs-redtube-skin')
    {
      $config['skin'] = 'vjs-default-skin';
    }
    return $config;
  }

  /**
   * Migrates persisted vjs_conf when a legacy Video.js 4/5/6 player template is configured.
   */
  private function migrateLegacyConfigIfNeeded(): void
  {
    global $conf;

    if (empty($conf['vjs_conf']))
    {
      return;
    }

    $decoded = VjsMetadataCodec::decodeConfig($conf['vjs_conf'], $this->default_conf);
    $normalized = $this->normalizePlayerConf($decoded);

    if ($normalized !== $decoded || !is_array($conf['vjs_conf']))
    {
      conf_update_param('vjs_conf', $normalized, true);
    }
  }

  /**
   * Plugin installation
   *
   * Perform here all needed step for the plugin installation such as create default config,
   * add database tables, add fields to existing tables, create local folders...
   */
  function install($plugin_version, &$errors=array())
  {
    global $conf;

    // add config parameter (always pass native PHP array to conf_update_param)
    if (empty($conf['vjs_conf']))
    {
      conf_update_param('vjs_conf', $this->default_conf, true);

      /* Add a comment to the entry */
      $q = 'UPDATE ' . CONFIG_TABLE . " SET `comment` = 'Player settings for piwigo-videojs plugin' WHERE `param` = 'vjs_conf';";
      pwg_query($q);
    }
    else
    {
      $old_conf = VjsMetadataCodec::decodeConfig($conf['vjs_conf'], $this->default_conf);
      $old_conf = $this->normalizePlayerConf($old_conf);
      conf_update_param('vjs_conf', $old_conf, true);
    }

    // add sync parameters (native array, never storing executable binary paths in DB)
    if (empty($conf['vjs_sync']))
    {
      conf_update_param('vjs_sync', $this->default_sync_options, true);

      /* Add a comment to the entry */
      $q = 'UPDATE ' . CONFIG_TABLE . " SET `comment` = 'Sync settings for piwigo-videojs plugin' WHERE `param` = 'vjs_sync';";
      pwg_query($q);
    }
    else
    {
      $old_sync = VjsMetadataCodec::decodeConfig($conf['vjs_sync'], $this->default_sync_options);
      unset($old_sync['mediainfo'], $old_sync['ffmpeg'], $old_sync['exiftool'], $old_sync['ffprobe']);
      conf_update_param('vjs_sync', $old_sync, true);
    }

    // Keep customCSS separate as it can be big entry
    if (!isset($conf['vjs_customcss']))
    {
      conf_update_param('vjs_customcss', '', true);
    }

    // add a new table using InnoDB + utf8mb4 + MEDIUMTEXT
    pwg_query('
CREATE TABLE IF NOT EXISTS `' . $this->table . '` (
  `id` int(11) unsigned NOT NULL,
  `metadata` MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `date_metadata_update` DATE DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');
  }

  /**
   * Plugin activation
   *
   * This function is triggered after installation, by manual activation or after a plugin update
   * for this last case you must manage updates tasks of your plugin in this function
   */
  function activate($plugin_version, &$errors=array())
  {
    $this->migrateLegacyConfigIfNeeded();
  }

  /**
   * Plugin deactivation
   *
   * Triggered before uninstallation or by manual deactivation
   */
  function deactivate()
  {
  }

  /**
   * Plugin (auto)update
   *
   * This function is called when Piwigo detects that the registered version of
   * the plugin is older than the version exposed in main.inc.php
   * Thus it's called after a plugin update from admin panel or a manual update by FTP
   */
  function update($old_version, $new_version, &$errors=array())
  {
    // Handle config defaults, legacy player migration, and table creation
    $this->install($new_version, $errors);

    // Upgrade pre-existing MyISAM/utf8/TEXT table to InnoDB/utf8mb4/MEDIUMTEXT
    pwg_query(
      'ALTER TABLE `' . $this->table . '` '
      . 'ENGINE=InnoDB, '
      . 'CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci, '
      . 'MODIFY `metadata` MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL;'
    );
  }

  /**
   * Plugin uninstallation
   *
   * Perform here all cleaning tasks when the plugin is removed
   * you should revert all changes made in 'install'
   */
  function uninstall()
  {
    // delete configuration
    conf_delete_param('vjs_conf');
    conf_delete_param('vjs_sync');
    conf_delete_param('vjs_customcss');

    // delete table safely
    pwg_query('DROP TABLE IF EXISTS `' . $this->table . '`;');
  }
}
