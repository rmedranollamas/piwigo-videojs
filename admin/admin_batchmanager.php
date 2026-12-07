<?php
/***********************************************
* File      :   admin_batchmanager.php
* Project   :   piwigo-videojs
* Descr     :   Thin Batch Manager hook adapter delegating to BatchManagerController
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

require_once dirname(__DIR__) . '/include/autoload.php';
require_once dirname(__DIR__) . '/include/function_common.php';

use PiwigoVideoJs\Admin\BatchManagerController;
use PiwigoVideoJs\Config\SyncOptions;

add_event_handler('get_batch_manager_prefilters', 'vjs_get_batch_manager_prefilters');
function vjs_get_batch_manager_prefilters($prefilters)
{
    return BatchManagerController::registerPrefilters(is_array($prefilters) ? $prefilters : []);
}

add_event_handler('perform_batch_manager_prefilters', 'vjs_perform_batch_manager_prefilters', EVENT_HANDLER_PRIORITY_NEUTRAL);
function vjs_perform_batch_manager_prefilters($filter_sets, $prefilter)
{
    return BatchManagerController::performPrefilter(
        is_array($filter_sets) ? $filter_sets : [],
        (string) $prefilter
    );
}

add_event_handler('loc_end_element_set_global', 'vjs_loc_end_element_set_global');
function vjs_loc_end_element_set_global()
{
    global $template, $conf;

    $template->append(
        'element_set_global_plugins_actions',
        [
            'ID'      => 'videojs',
            'NAME'    => l10n('VIDEOS_METADATA_POSTERS'),
            'CONTENT' => vjs_sync_options_html($conf['vjs_sync'] ?? []),
        ]
    );
}

/**
 * Renders the escaped Batch Manager / photo-edit sync options form fields.
 *
 * @param mixed $sync_options
 */
function vjs_sync_options_html($sync_options, $metadata_title = true, $thumbsize_inline = false): string
{
    if ($sync_options instanceof SyncOptions) {
        return BatchManagerController::renderBatchFormHtml(
            $sync_options,
            [],
            (bool) $metadata_title,
            (bool) $thumbsize_inline
        );
    }

    if (is_array($sync_options)) {
        return BatchManagerController::renderRawOptionsHtml(
            $sync_options,
            [],
            (bool) $metadata_title,
            (bool) $thumbsize_inline
        );
    }

    return BatchManagerController::renderBatchFormHtml(
        SyncOptions::fromConfig($sync_options),
        [],
        (bool) $metadata_title,
        (bool) $thumbsize_inline
    );
}

/**
 * Parses and validates POSTed vjs_-prefixed sync options, optionally persisting defaults.
 *
 * @param mixed               $sync_options
 * @param ?array<int, string> $warnings
 * @return array<string, mixed>
 */
function vjs_sync_options_from_post($sync_options, ?array &$warnings = null, bool $save_defaults = true): array
{
    $parsed = BatchManagerController::parsePostedOptions($_POST, $sync_options, $save_defaults);
    $warnings = $parsed['warnings'];

    return $parsed['runtime'];
}

add_event_handler('element_set_global_action', 'vjs_element_set_global_action', EVENT_HANDLER_PRIORITY_NEUTRAL);
function vjs_element_set_global_action($action, $collection)
{
    if ($action !== 'videojs') {
        return;
    }

    global $page, $conf, $prefixeTable;

    if (!function_exists('vjs_run_sync')) {
        (static function (): void {
            require_once dirname(__DIR__) . '/include/function_sync.php';
        })();
    }

    $result = BatchManagerController::handleGlobalAction(
        (string) $action,
        is_array($collection) ? $collection : [],
        $_POST,
        is_array($conf) ? $conf : [],
        is_string($prefixeTable ?? null) ? $prefixeTable : '',
        static fn(string $q, array $opts, array $warnings): array => vjs_run_sync($q, $opts, $warnings)
    );

    if (!isset($page) || !is_array($page)) {
        $page = [];
    }
    BatchManagerController::mergePageMessages($page, $result);
}
