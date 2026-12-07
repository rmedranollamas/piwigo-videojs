<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Sync;

use DirectoryIterator;
use PiwigoVideoJs\Config\MediaTypeRegistry;

/**
 * Policy-aware cleaner for VideoJS database metadata rows and derived files
 * (.vtt/.srt subtitles, extra video streams, and bracket-safe -th_* thumbnails).
 */
final class ArtifactCleaner
{
    /**
     * Cleans up image_videojs metadata rows and derived artifacts for a batch of element IDs.
     * - Always deletes orphaned rows from `{prefix}image_videojs` (BUG-MEDIA-041 / PS-008)
     * - Strictly honors `$conf['never_delete_originals']` (BUG-MEDIA-010)
     * - Uses DirectoryIterator (avoids glob() bracket bugs BUG-MEDIA-038)
     * - Refuses symlinks (SEC-EXEC-010)
     * - Continues cleaning remaining artifacts past individual unlink errors
     *
     * @param array<int|string, mixed> $ids
     * @param array<string, mixed>     $conf
     */
    public function deleteForElements(array $ids, array $conf, string $prefixeTable): bool
    {
        $cleanIds = [];
        foreach ($ids as $rawId) {
            if (is_int($rawId) || is_string($rawId) || is_float($rawId)) {
                $intId = (int) $rawId;
                if ($intId > 0) {
                    $cleanIds[$intId] = $intId;
                }
            }
        }
        $cleanIds = array_values($cleanIds);

        if ($cleanIds === []) {
            return true;
        }

        $idList = implode(',', $cleanIds);

        // Always remove orphaned VideoJS metadata rows from image_videojs (BUG-MEDIA-041 / PS-008)
        \pwg_query('DELETE FROM `' . $prefixeTable . 'image_videojs` WHERE `id` IN (' . $idList . ');');

        // Strictly honor Piwigo's $conf['never_delete_originals'] safeguard (BUG-MEDIA-010)
        if (!empty($conf['never_delete_originals'])) {
            return true;
        }

        $allOk = true;
        $query = 'SELECT id, path, representative_ext'
            . ' FROM ' . IMAGES_TABLE
            . ' WHERE id IN (' . $idList . ') AND ' . MediaTypeRegistry::sqlVideosClause() . ';';
        $result = \pwg_query($query);

        while (is_array($row = \pwg_db_fetch_assoc($result))) {
            if (!isset($row['path']) || !is_string($row['path']) || $row['path'] === '') {
                continue;
            }
            if (function_exists('url_is_remote') && \url_is_remote($row['path'])) {
                continue;
            }

            $path = function_exists('get_element_path') ? \get_element_path($row) : $row['path'];
            if ($path === '') {
                continue;
            }

            if (!$this->deleteDirectoryArtifacts($path)) {
                $allOk = false;
            }
        }

        return $allOk;
    }

    /**
     * Deletes derived VideoJS artifacts (extra streams, subtitles, thumbnails) in
     * pwg_representative/ for a single local video path without touching the video
     * itself, the main representative poster, unrelated files, or symlink targets.
     */
    public function deleteDirectoryArtifacts(string $videoPath): bool
    {
        $baseName = pathinfo($videoPath, PATHINFO_FILENAME);
        $repDir = dirname($videoPath) . '/pwg_representative';
        if ($baseName === '' || !is_dir($repDir) || is_link($repDir)) {
            return true;
        }

        $extraExts = array_merge(
            MediaTypeRegistry::extraSourceExtensions(),
            MediaTypeRegistry::subtitleExtensions()
        );
        $subExtsRegex = implode('|', array_map(
            static fn(string $ext): string => preg_quote($ext, '/'),
            MediaTypeRegistry::subtitleExtensions()
        ));

        $prefixLower = strtolower($baseName);
        $thumbPattern = '/^' . preg_quote($baseName, '/') . '-th_\d+(?:\.\d+)?\.(?:jpe?g|png|gif)$/i';
        $langSubPattern = '/^' . preg_quote($baseName, '/') . '\.[a-z0-9_-]+\.(?:' . $subExtsRegex . ')$/i';
        $allOk = true;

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
                || preg_match($langSubPattern, $fname) === 1;
            $isThumb = preg_match($thumbPattern, $fname) === 1;

            if (($isExtraOrSub || $isThumb) && !@unlink($entry->getPathname())) {
                $allOk = false;
                trigger_error('"' . $entry->getPathname() . '" cannot be removed', E_USER_WARNING);
                // Continue deleting remaining artifacts (no premature break)
            }
        }

        return $allOk;
    }
}
