<?php
/***********************************************
* File      :   admin_batchmanager.php
* Project   :   piwigo-videojs
* Descr     :   handle batch manager
*
* Created   :   4.06.2013
*
* Copyright 2012-2025 <xbgmsharp@gmail.com>
*
*
* This program is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* This program is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with this program.  If not, see <http://www.gnu.org/licenses/>.
*
************************************************/

// Check whether we are indeed included by Piwigo.
if (!defined('PHPWG_ROOT_PATH')) die('Hacking attempt!');

require_once dirname(__DIR__) . '/include/VjsMetadataCodec.php';
require_once dirname(__DIR__) . '/include/VjsSyncOptions.php';
require_once dirname(__DIR__) . '/include/function_common.php';

// Hook to add a new filter in the batch mode
add_event_handler('get_batch_manager_prefilters', 'vjs_get_batch_manager_prefilters');
function vjs_get_batch_manager_prefilters($prefilters)
{
    $prefilters[] = array('ID' => 'videojs0', 'NAME' => l10n('VIDEOS_ALL'));
    $prefilters[] = array('ID' => 'videojs1', 'NAME' => l10n('VIDEOS_W_POSTER'));
    $prefilters[] = array('ID' => 'videojs2', 'NAME' => l10n('VIDEOS_WO_POSTER'));
    return $prefilters;
}

// Hook to perform the filter in the batch mode
add_event_handler('perform_batch_manager_prefilters', 'vjs_perform_batch_manager_prefilters', 50);
function vjs_perform_batch_manager_prefilters($filter_sets, $prefilter)
{
    if ($prefilter === 'videojs0')
        $filter = '';
    else if ($prefilter === 'videojs1')
        $filter = 'AND `representative_ext` IS NOT NULL';
    else if ($prefilter === 'videojs2')
        $filter = 'AND `representative_ext` IS NULL';

    if (isset($filter))
    {
        $query = 'SELECT id FROM ' . IMAGES_TABLE . ' WHERE ' . SQL_VIDEOS . ' ' . $filter;
        $filter_sets[] = array_from_query($query, 'id');
    }
    return $filter_sets;
}

// Hook to show action when selected
add_event_handler('loc_end_element_set_global', 'vjs_loc_end_element_set_global');
function vjs_loc_end_element_set_global()
{
    global $template, $conf;

    $template->append(
        'element_set_global_plugins_actions',
        array(
            'ID'      => 'videojs',
            'NAME'    => l10n('VIDEOS_METADATA_POSTERS'),
            'CONTENT' => vjs_sync_options_html($conf['vjs_sync'] ?? array()),
        )
    );
}

// Build the sync options form fields, shared with the VideoJS tab of the photo edit page
function vjs_sync_options_html($sync_options, $metadata_title = true, $thumbsize_inline = false)
{
    if ($sync_options instanceof VjsSyncOptions)
    {
        $opts = $sync_options->toRuntimeArray();
    }
    elseif (is_array($sync_options))
    {
        $defaults = (new VjsSyncOptions())->toRuntimeArray();
        $opts = array_merge($defaults, $sync_options);
    }
    else
    {
        $opts = VjsSyncOptions::fromConfig($sync_options)->toRuntimeArray();
    }

    $e = static function ($value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };

    $metadata_checked = !empty($opts['metadata']) ? 'checked="checked"' : '';
    $representative_checked = !empty($opts['representative']) ? 'checked="checked"' : '';
    $poster_checked = !empty($opts['poster']) ? 'checked="checked"' : '';
    $posteroverwrite_checked = !empty($opts['posteroverwrite']) ? 'checked="checked"' : '';
    $output = isset($opts['output']) ? strtolower((string) $opts['output']) : 'jpg';
    $jpg_output_checked = ($output === 'png') ? '' : 'checked="checked"';
    $png_output_checked = ($output === 'png') ? 'checked="checked"' : '';
    $posteroverlay_checked = !empty($opts['posteroverlay']) ? 'checked="checked"' : '';
    $thumb_checked = !empty($opts['thumb']) ? 'checked="checked"' : '';
    $thumboverwrite_checked = !empty($opts['thumboverwrite']) ? 'checked="checked"' : '';

    $postersec_val = $e($opts['postersec'] ?? 4);
    $thumbsec_val = $e($opts['thumbsec'] ?? 5);
    $thumbsize_val = $e($opts['thumbsize'] ?? VjsSyncOptions::DEFAULT_THUMBSIZE);

    return '
    ' . ($metadata_title ? '<legend>' . $e(l10n('SYNC_METADATA')) . '</legend>' : '') . '
    <small><strong>' . l10n('SYNC_REQUIRE') . '</strong></small>
    <ul>
      <li>
        <label><input type="checkbox" name="vjs_metadata" value="1" ' . $metadata_checked . '/> ' . $e(l10n('Synchronize metadata')) . '</label>
        <a class="icon-info-circled-1" title="' . $e(l10n('SYNC_METADATA_DESC')) . '"></a>
      </li>
    </ul>
    <legend>' . $e(l10n('SYNC_POSTER_TITLE')) . '</legend>
    <ul>
      <li>
        <label><input type="checkbox" name="vjs_representative" value="1" ' . $representative_checked . '> ' . $e(l10n('SYNC_REPRESENTATIVES')) . ' </label>
        <a class="icon-info-circled-1" title="' . $e(l10n('SYNC_REPRESENTATIVES_DESC')) . '"></a>
      </li>
    </ul>
    <small><strong>' . l10n('SYNC_POSTER_REQUIRE') . '</strong></small>
    <ul>
      <li>
        <label><input type="checkbox" name="vjs_poster" value="1" ' . $poster_checked . '> ' . $e(l10n('SYNC_POSTER')) . '</label>
        <input type="text" name="vjs_postersec" value="' . $postersec_val . '" size="2"/>
        <a class="icon-info-circled-1" title="' . $e(l10n('SYNC_POSTER_DESC')) . '"></a>
      </li>
      <li>
        <label><input type="checkbox" name="vjs_posteroverwrite" value="1" ' . $posteroverwrite_checked . '> ' . $e(l10n('SYNC_POSTEROVERWRITE')) . '</label>
        <a class="icon-info-circled-1" title="' . $e(l10n('SYNC_POSTEROVERWRITE_DESC')) . '"></a>
      </li>
      <li>
        <label>' . $e(l10n('SYNC_OUTPUT')) . '</label>
        <label><input type="radio" name="vjs_output" value="jpg" ' . $jpg_output_checked . '/> JPG</label>
        &nbsp;<label><input type="radio" name="vjs_output" value="png" ' . $png_output_checked . '/> PNG</label>
        <a class="icon-info-circled-1" title="' . $e(l10n('SYNC_OUTPUT_DESC')) . '"></a>
      </li>
      <li>
        <label><input type="checkbox" name="vjs_posteroverlay" value="1" ' . $posteroverlay_checked . '> ' . $e(l10n('SYNC_POSTEROVERLAY')) . '</label>
        <a class="icon-info-circled-1" title="' . $e(l10n('SYNC_POSTEROVERLAY_DESC')) . '"></a>
      </li>
    </ul>
    <legend>' . $e(l10n('SYNC_THUMB')) . '</legend>
    <small><strong>' . l10n('SYNC_POSTER_REQUIRE') . '</strong></small>
    <ul>
      <li>
        <label><input type="checkbox" name="vjs_thumb" value="1" ' . $thumb_checked . '/> ' . $e(l10n('SYNC_THUMBSEC')) . '</label>
        <input type="text" name="vjs_thumbsec" value="' . $thumbsec_val . '" size="2"/>
        <a class="icon-info-circled-1" title="' . $e(l10n('SYNC_THUMBSEC_DESC')) . '"></a>
      </li>
      <li>
        <label><input type="checkbox" name="vjs_thumboverwrite" value="1" ' . $thumboverwrite_checked . '> ' . $e(l10n('SYNC_THUMBOVERWRITE')) . '</label>
        <a class="icon-info-circled-1" title="' . $e(l10n('SYNC_THUMBOVERWRITE_DESC')) . '"></a>
      </li>
      <li>
        <label>' . $e(l10n('SYNC_THUMBSIZE')) . '</label>' . ($thumbsize_inline ? '' : '<br/>') . '
        <input type="text" name="vjs_thumbsize" value="' . $thumbsize_val . '" size="6" placeholder="120x68"/>
        <a class="icon-info-circled-1" title="' . $e(l10n('SYNC_THUMBSIZE_DESC')) . '"></a>
      </li>
    </ul>
';
}

// Read the sync options submitted by the form built by vjs_sync_options_html(),
// validate strictly via VjsSyncOptions::fromPost(), and optionally persist as a native array
function vjs_sync_options_from_post($sync_options, ?array &$warnings = null, bool $save_defaults = true)
{
    $base = $sync_options instanceof VjsSyncOptions
        ? $sync_options
        : VjsSyncOptions::fromConfig($sync_options);

    $parsed = VjsSyncOptions::fromPost($_POST, $base, 'vjs_', true);
    $validated = $parsed['options'];
    $warnings = $parsed['warnings'];

    // Update sync options in DB as a native PHP array in simulation mode unless suppressed (BUG-ADMIN-011)
    if ($save_defaults)
    {
        conf_update_param('vjs_sync', $validated->toPersistedArray(), true);
    }

    return $validated->toRuntimeArray();
}

// Hook to perform the action in global mode
add_event_handler('element_set_global_action', 'vjs_element_set_global_action', 50);
function vjs_element_set_global_action($action, $collection)
{
    if ($action !== 'videojs')
        return;

    global $page, $conf, $prefixeTable;

    $ids = array_values(array_unique(array_filter(
        array_map('intval', is_array($collection) ? $collection : array()),
        static function (int $id): bool {
            return $id > 0;
        }
    )));
    if ($ids === array())
    {
        return;
    }

    // Mandatory AND SQL_VIDEOS prevents running FFmpeg/metadata tools on regular JPEG/PNG photos (BUG-ADMIN-001)
    $query = 'SELECT id, file, path, representative_ext'
        . ' FROM ' . IMAGES_TABLE
        . ' WHERE id IN (' . implode(',', $ids) . ') AND ' . SQL_VIDEOS . ';';

    // Update sync options if submitted in admin site
    $parseWarnings = array();
    $baseOpts = VjsSyncOptions::fromConfig($conf['vjs_sync'] ?? array());
    if (isset($_POST['submit']))
    {
        $sync_options = vjs_sync_options_from_post($baseOpts, $parseWarnings, true);
    }
    else
    {
        $sync_options = $baseOpts->toRuntimeArray();
        $sync_options['simulate'] = false;
    }

    // Do the work, shared with admin sync and photo
    if (!function_exists('vjs_run_sync'))
    {
        $savedQuery = $query;
        unset($query);
        require_once dirname(__DIR__) . '/include/function_sync.php';
        $query = $savedQuery;
    }
    $syncResult = vjs_run_sync($query, $sync_options, $parseWarnings);

    // Append escaped diagnostics cleanly without overwriting prior Piwigo $page queues (BUG-ADMIN-009)
    $escapeMsg = static function ($m): string {
        return htmlspecialchars((string) $m, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    foreach (array('errors', 'warnings', 'infos') as $channel)
    {
        if (!isset($page[$channel]) || !is_array($page[$channel]))
        {
            $page[$channel] = array();
        }
        $page[$channel] = array_merge($page[$channel], array_map($escapeMsg, $syncResult[$channel]));
    }
}
?>
