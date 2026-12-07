<?php
/***********************************************
* File      :   function_common.php
* Project   :   piwigo-videojs
* Descr     :   Thin backward-compatible adapter delegating shared helpers to src/Config & src/Sync
*
* Created   :   6.06.2013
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

require_once __DIR__ . '/autoload.php';

use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Sync\ArtifactCleaner;
use PiwigoVideoJs\Sync\VideoSyncCoordinator;

// Canonical SQL predicate matching all supported video extensions (including .strm)
if (!defined('SQL_VIDEOS')) {
    define('SQL_VIDEOS', MediaTypeRegistry::sqlVideosClause());
}

if (!function_exists('vjs_begin_delete_elements')) {
    /**
     * Cleans up VideoJS metadata rows and derived artifacts via ArtifactCleaner.
     *
     * @param mixed $ids List of Piwigo image IDs
     */
    function vjs_begin_delete_elements($ids): bool
    {
        global $conf, $prefixeTable;

        if (!is_array($ids)) {
            return false;
        }

        $confArray = (isset($conf) && is_array($conf)) ? $conf : [];
        $tablePrefix = (isset($prefixeTable) && is_string($prefixeTable)) ? $prefixeTable : '';

        return (new ArtifactCleaner())->deleteForElements($ids, $confArray, $tablePrefix);
    }
}

if (!function_exists('vjs_dbSet')) {
    /**
     * Formats an allowlisted set of SQL column assignments cleanly without superglobal fallback.
     *
     * @param mixed $fields
     * @param mixed $source
     */
    function vjs_dbSet($fields, $source = array()): string
    {
        return VideoSyncCoordinator::formatDbSet($fields, $source);
    }
}

if (!function_exists('vjs_pprint_r')) {
    /**
     * Formats metadata keys in deterministic display order.
     *
     * @param array<int|string, mixed> $array
     * @param mixed                    $glue
     * @param mixed                    $size
     */
    function vjs_pprint_r(array $array, $glue = '<br/>&nbsp;&nbsp;&nbsp;&nbsp;', $size = 6): string
    {
        return VideoSyncCoordinator::formatMetadataKeysSummary($array, (string) $glue, (int) $size);
    }
}
