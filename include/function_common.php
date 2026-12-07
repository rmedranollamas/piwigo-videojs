<?php
/***********************************************
* File      :   function_common.php
* Project   :   piwigo-videojs
* Descr     :   Helpers shared by the admin panel, the sync and the upload hook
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

// Define all videos with supported extensions (including .strm per BUG-MEDIA-041 / PS-012)
if (!defined('SQL_VIDEOS')) {
    define(
        'SQL_VIDEOS',
        "(LOWER(`file`) LIKE '%.ogg' OR LOWER(`file`) LIKE '%.ogv' OR "
        . "LOWER(`file`) LIKE '%.mp4' OR LOWER(`file`) LIKE '%.m4v' OR "
        . "LOWER(`file`) LIKE '%.webm' OR LOWER(`file`) LIKE '%.webmv' OR "
        . "LOWER(`file`) LIKE '%.strm')"
    );
}


// Function to delete extra elements created by the plugin
if (!function_exists('vjs_begin_delete_elements')) {
    /**
     * Cleans up VideoJS metadata rows and derived artifacts (extra sources, .vtt/.srt subtitles,
     * and -th_* thumbnails) when elements are deleted. Respects $conf['never_delete_originals']
     * and refuses symlinks.
     *
     * @param mixed $ids List of Piwigo image IDs
     */
    function vjs_begin_delete_elements($ids): bool
    {
        global $conf, $prefixeTable;

        if (!is_array($ids)) {
            return false;
        }

        $cleanIds = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn(int $id): bool => $id > 0
        )));
        if ($cleanIds === []) {
            return true;
        }

        $idList = implode(',', $cleanIds);
        $tablePrefix = isset($prefixeTable) && is_string($prefixeTable) ? $prefixeTable : '';

        // Always remove orphaned VideoJS metadata rows from image_videojs (BUG-MEDIA-041 / PS-008)
        pwg_query('DELETE FROM `' . $tablePrefix . 'image_videojs` WHERE `id` IN (' . $idList . ');');

        // Strictly honor Piwigo's $conf['never_delete_originals'] safeguard (BUG-MEDIA-010)
        if (isset($conf) && is_array($conf) && !empty($conf['never_delete_originals'])) {
            return true;
        }

        $extraExts = ['ogg', 'ogv', 'mp4', 'm4v', 'webm', 'webmv', 'vtt', 'srt'];
        $allOk = true;

        // Find details based on ID and supported video files
        $query = 'SELECT id, path, representative_ext'
            . ' FROM ' . IMAGES_TABLE
            . ' WHERE id IN (' . $idList . ') AND ' . SQL_VIDEOS . ';';
        $result = pwg_query($query);

        while ($row = pwg_db_fetch_assoc($result)) {
            if (!isset($row['path']) || !is_string($row['path']) || url_is_remote($row['path'])) {
                continue;
            }

            $path = get_element_path($row);
            if (!is_string($path) || $path === '') {
                continue;
            }

            // Don't delete the actual video or main representative poster (handled by Piwigo core)
            $baseName = pathinfo($path, PATHINFO_FILENAME);
            $repDir = dirname($path) . '/pwg_representative';
            if ($baseName === '' || !is_dir($repDir) || is_link($repDir)) {
                continue;
            }

            $prefixLower = strtolower($baseName);
            $thumbPattern = '/^' . preg_quote($baseName, '/') . '-th_\d+(?:\.\d+)?\.(?:jpe?g|png|gif)$/i';
            $langSubPattern = '/^' . preg_quote($baseName, '/') . '\.[a-z0-9_-]+\.(?:vtt|srt)$/i';

            // Enumerate with DirectoryIterator (avoids glob() bracket bugs BUG-MEDIA-038)
            foreach (new DirectoryIterator($repDir) as $entry) {
                if (!$entry->isFile() || $entry->isLink()) {
                    continue;
                }

                $fname = $entry->getFilename();
                $extLc = strtolower($entry->getExtension());
                $stemLc = $extLc !== ''
                    ? strtolower($entry->getBasename('.' . $entry->getExtension()))
                    : strtolower($fname);

                $isExtraOrSub = ($stemLc === $prefixLower && in_array($extLc, $extraExts, true))
                    || (bool) preg_match($langSubPattern, $fname);
                $isThumb = (bool) preg_match($thumbPattern, $fname);

                if (($isExtraOrSub || $isThumb) && !@unlink($entry->getPathname())) {
                    $allOk = false;
                    trigger_error('"' . $entry->getPathname() . '" cannot be removed', E_USER_WARNING);
                    // Continue deleting remaining artifacts (no premature break)
                }
            }
        }

        return $allOk;
    }
}

/* Plugin admin functions */

/* Parse array fields to SQL SET assignments cleanly without superglobal fallback */
if (!function_exists('vjs_dbSet')) {
    /**
     * Formats an allowlisted set of SQL column assignments from $source.
     * Never falls back to any superglobal, preserves numeric 0/'0', skips null/bool/non-scalars,
     * and always returns a string ('' when empty).
     *
     * @param mixed $fields
     * @param mixed $source
     */
    function vjs_dbSet($fields, $source = array()): string
    {
        if (!is_array($fields) || !is_array($source) || $fields === [] || $source === []) {
            return '';
        }

        $parts = [];
        foreach ($fields as $field) {
            if (!is_string($field) || $field === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $field)) {
                continue;
            }
            if (!array_key_exists($field, $source)) {
                continue;
            }

            $value = $source[$field];
            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                continue;
            }
            if (is_float($value) && !is_finite($value)) {
                continue;
            }

            $strVal = (string) $value;
            if ($strVal === '') {
                continue;
            }

            $parts[] = '`' . $field . "`='" . pwg_db_real_escape_string($strVal) . "'";
        }

        return implode(', ', $parts);
    }
}

/* Pretty Print recursive */
if (!function_exists('vjs_pprint_r')) {
    function vjs_pprint_r(array $array, $glue = '<br/>&nbsp;&nbsp;&nbsp;&nbsp;', $size = 6): string
    {
        if ($array === []) {
            return '';
        }

        $chunkSize = max(1, (int) $size);

        // Sort the keys alphabetically, the ones starting with a lowercase letter (Piwigo fields) first
        $keys = array_keys($array);
        usort($keys, function ($a, $b) {
            $lowerA = (int) ctype_lower(substr((string) $a, 0, 1));
            $lowerB = (int) ctype_lower(substr((string) $b, 0, 1));
            return $lowerA !== $lowerB ? $lowerB - $lowerA : strcasecmp((string) $a, (string) $b);
        });

        // Split $EXIF keys array in chunks of $chunkSize for nicer display
        $chunk_arr = array_chunk($keys, $chunkSize, true);

        // Generate output
        $glueStr = (string) $glue;
        $output = '';
        foreach ($chunk_arr as $row) {
            foreach ($row as $key) {
                $output .= $key . ', ';
            }
            $output .= $glueStr;
        }

        // Removes last separator/glue from string
        if ($glueStr !== '') {
            $output = substr($output, 0, -strlen(', ' . $glueStr));
        } else {
            $output = rtrim($output, ', ');
        }

        return (string) $output;
    }
}

