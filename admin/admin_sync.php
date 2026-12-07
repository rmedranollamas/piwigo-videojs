<?php
/***********************************************
* File      :   admin_sync.php
* Project   :   piwigo-videojs
* Descr     :   Thin delegating admin synchronization entrypoint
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

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

check_status(ACCESS_ADMINISTRATOR);
global $template, $conf, $page, $prefixeTable;

if (empty($conf['enable_synchronization'])) {
    access_denied();
    return;
}

require_once dirname(__DIR__) . '/include/autoload.php';
require_once dirname(__DIR__) . '/include/function_common.php';

use PiwigoVideoJs\Admin\ConfigController;
use PiwigoVideoJs\Admin\SyncController;
use PiwigoVideoJs\Config\SyncOptions;

$syncOptsObj = SyncOptions::fromConfig($conf['vjs_sync'] ?? []);
$sync_options = $syncOptsObj->toPersistedArray();

if (isset($_POST['submit'])) {
    check_pwg_token();

    if (!function_exists('vjs_run_sync')) {
        (static function (): void {
            require_once dirname(__DIR__) . '/include/function_sync.php';
        })();
    }

    $result = SyncController::handlePost(
        $_POST,
        is_array($conf) ? $conf : [],
        is_string($prefixeTable ?? null) ? $prefixeTable : '',
        static fn(string $q, SyncOptions $opts, array $warnings): array => vjs_run_sync($q, $opts, $warnings)
    );

    $template->assign('sync_errors', $result['sync_errors']);
    $template->assign('sync_warnings', $result['sync_warnings']);
    if ($result['sync_infos'] !== []) {
        $template->assign('sync_infos', $result['sync_infos']);
    }
    $template->assign('update_result', $result['update_result']);

    $syncOptsObj = $result['options'];
    $sync_options = $result['persisted'];
}

$template->assign($sync_options);

$stats = ConfigController::fetchGalleryStats();

$cat_selected = $syncOptsObj->catId > 0 ? [$syncOptsObj->catId] : [0];
$catListQuery = "SELECT id, CONCAT(name, IF(dir IS NULL, ' (V)', '') ) AS name, uppercats, global_rank FROM " . CATEGORIES_TABLE;
display_select_cat_wrapper($catListQuery, $cat_selected, 'categories', false);

$template->assign([
    'PWG_TOKEN'                => get_pwg_token(),
    'VJS_SYNC_FIELDS_TPL'      => __DIR__ . '/partials/sync_options_fields.tpl',
    'SUBCATS_INCLUDED_CHECKED' => !empty($sync_options['subcats_included']) ? 'checked="checked"' : '',
    'NB_VIDEOS'                => $stats['nb_videos'],
    'NB_VIDEOS_GEOTAGGED'      => $stats['nb_videos_geotagged'],
    'NB_VIDEOS_THUMB'          => $stats['nb_videos_thumb'],
    'VIDEOJS_PATH'             => VIDEOJS_PATH,
]);
