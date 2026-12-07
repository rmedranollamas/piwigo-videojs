<?php
/***********************************************
* File      :   admin_sync.php
* Project   :   piwigo-videojs
* Descr     :   Generate the admin sync panel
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

// Defense-in-depth administrator & synchronization policy checks
check_status(ACCESS_ADMINISTRATOR);
global $template, $conf, $page, $prefixeTable;
if (empty($conf['enable_synchronization']))
{
    access_denied();
    return;
}

require_once dirname(__DIR__) . '/include/VjsMetadataCodec.php';
require_once dirname(__DIR__) . '/include/VjsSyncOptions.php';
require_once dirname(__DIR__) . '/include/function_common.php';

// Hydrate validated sync options from persisted config
$syncOptsObj = VjsSyncOptions::fromConfig($conf['vjs_sync'] ?? array());
$sync_options = $syncOptsObj->toPersistedArray();

// Update sync options if submitted in admin site
if (isset($_POST['submit']) && isset($_POST['postersec']))
{
    check_pwg_token();

    $parsed = VjsSyncOptions::fromPost($_POST, $syncOptsObj, '', false);
    $syncOptsObj = $parsed['options'];
    $warnings = $parsed['warnings'];

    // Update sync options in DB as a native PHP array in simulation mode
    $persisted = $syncOptsObj->toPersistedArray();
    conf_update_param('vjs_sync', $persisted, true);

    // Filter on selected album safely (fixes empty IN() & MySQL ONLY_FULL_GROUP_BY)
    $query = null;
    if ($syncOptsObj->catId > 0)
    {
        $catId = $syncOptsObj->catId;
        $catQuery = 'SELECT id FROM ' . CATEGORIES_TABLE . ' WHERE '
            . ($syncOptsObj->subcatsIncluded
                ? "uppercats REGEXP '(^|,)" . $catId . "(,|$)'"
                : 'id = ' . $catId);
        $cat_ids = array_values(array_unique(array_filter(
            array_map('intval', array_from_query($catQuery, 'id')),
            static function (int $id): bool {
                return $id > 0;
            }
        )));
        if ($cat_ids !== array())
        {
            $query = 'SELECT DISTINCT i.id, i.file, i.path, i.representative_ext'
                . ' FROM ' . IMAGES_TABLE . ' i'
                . ' INNER JOIN ' . IMAGE_CATEGORY_TABLE . ' ic ON i.id = ic.image_id'
                . ' WHERE ' . SQL_VIDEOS
                . ' AND ic.category_id IN (' . implode(',', $cat_ids) . ')';
        }
    }
    else
    {
        $query = 'SELECT id, file, path, representative_ext'
            . ' FROM ' . IMAGES_TABLE
            . ' WHERE ' . SQL_VIDEOS . ';';
    }

    if ($query !== null)
    {
        // Load function_sync.php without triggering procedural auto-run when $query is set
        if (!function_exists('vjs_run_sync'))
        {
            $savedQuery = $query;
            unset($query);
            require_once dirname(__DIR__) . '/include/function_sync.php';
            $query = $savedQuery;
        }

        $syncResult = vjs_run_sync($query, $syncOptsObj, $warnings);

        // Send sync result to template
        $template->assign('sync_errors', $syncResult['errors']);
        $template->assign('sync_warnings', $syncResult['warnings']);
        if (!empty($syncResult['sync_infos']))
        {
            $template->assign('sync_infos', $syncResult['sync_infos']);
        }
        $template->assign('update_result', $syncResult['summary']);
    }
    else
    {
        $warnings[] = l10n('No matching album found for synchronization.');
        $template->assign('sync_errors', array());
        $template->assign('sync_warnings', $warnings);
        $template->assign(
            'update_result',
            array(
                'NB_ELEMENTS_POSTER'     => 0,
                'NB_ELEMENTS_THUMB'      => 0,
                'NB_ELEMENTS_EXIF'       => 0,
                'NB_ELEMENTS_CANDIDATES' => 0,
                'NB_ERRORS'              => 0,
                'NB_WARNINGS'            => count($warnings),
            )
        );
    }

    // Reset simulate checkbox back to safe dry-run default after execution (fixes BUG-ADMIN-012)
    $sync_options = $persisted;
}

// Send user options result to template
$template->assign($sync_options);

/* Get statistics */
// All videos with supported extensions by VideoJS
$query = 'SELECT COUNT(*) FROM ' . IMAGES_TABLE . ' WHERE ' . SQL_VIDEOS . ';';
$row = pwg_db_fetch_row(pwg_query($query));
$nb_videos = (is_array($row) && isset($row[0])) ? (int) $row[0] : 0;

// All videos with supported extensions by VideoJS and thumb
$query = 'SELECT COUNT(*) FROM ' . IMAGES_TABLE . ' WHERE `representative_ext` IS NOT NULL AND ' . SQL_VIDEOS . ';';
$row = pwg_db_fetch_row(pwg_query($query));
$nb_videos_thumb = (is_array($row) && isset($row[0])) ? (int) $row[0] : 0;

// All videos with supported extensions by VideoJS and with GPS data
$query = 'SELECT COUNT(*) FROM ' . IMAGES_TABLE . ' WHERE `latitude` IS NOT NULL AND `longitude` IS NOT NULL AND ' . SQL_VIDEOS . ';';
$row = pwg_db_fetch_row(pwg_query($query));
$nb_videos_geotagged = (is_array($row) && isset($row[0])) ? (int) $row[0] : 0;

$cat_selected = $syncOptsObj->catId > 0 ? array($syncOptsObj->catId) : array(0);
$query = "SELECT id, CONCAT(name, IF(dir IS NULL, ' (V)', '') ) AS name, uppercats, global_rank FROM " . CATEGORIES_TABLE;
display_select_cat_wrapper(
    $query,
    $cat_selected,
    'categories',
    false
);

// Send value to template
$template->assign(
    array(
        'PWG_TOKEN'                => get_pwg_token(),
        'SUBCATS_INCLUDED_CHECKED' => !empty($sync_options['subcats_included']) ? 'checked="checked"' : '',
        'NB_VIDEOS'                => $nb_videos,
        'NB_VIDEOS_GEOTAGGED'      => $nb_videos_geotagged,
        'NB_VIDEOS_THUMB'          => $nb_videos_thumb,
        'VIDEOJS_PATH'             => VIDEOJS_PATH,
    )
);

?>
