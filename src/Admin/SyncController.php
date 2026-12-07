<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Admin;

use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Config\SyncOptions;
use PiwigoVideoJs\Sync\VideoSyncCoordinator;

/**
 * Encapsulates gallery-wide video synchronization album query construction,
 * strict POST option validation/persistence, and sync delegation.
 */
final class SyncController
{
    /**
     * Builds the category lookup SQL for a positive album ID (optionally including sub-albums).
     */
    public static function buildCategoryLookupQuery(int $catId, bool $subcatsIncluded): string
    {
        $safeCatId = max(0, $catId);

        return 'SELECT id FROM ' . CATEGORIES_TABLE . ' WHERE '
            . ($subcatsIncluded
                ? "uppercats REGEXP '(^|,)" . $safeCatId . "(,|$)'"
                : 'id = ' . $safeCatId);
    }

    /**
     * Builds an ONLY_FULL_GROUP_BY-safe video selection query for all albums ($catId <= 0)
     * or a validated list of resolved category IDs ($catId > 0). Returns null if $catId > 0
     * resolves to zero valid categories (preventing malformed `IN ()` SQL).
     *
     * @param array<int|string, mixed> $catIds
     */
    public static function buildAlbumQuery(int $catId, bool $subcatsIncluded, array $catIds = []): ?string
    {
        $sqlVideos = MediaTypeRegistry::sqlVideosClause();

        if ($catId <= 0) {
            return 'SELECT id, file, path, representative_ext'
                . ' FROM ' . IMAGES_TABLE
                . ' WHERE ' . $sqlVideos . ';';
        }

        $cleanCatIds = [];
        foreach ($catIds as $rawId) {
            if (is_int($rawId)) {
                $id = $rawId;
            } elseif (is_string($rawId) && preg_match('/^\d+$/', trim($rawId)) === 1) {
                $id = (int) trim($rawId);
            } else {
                continue;
            }

            if ($id <= 0) {
                continue;
            }
            if (!$subcatsIncluded && $id !== $catId) {
                continue;
            }
            $cleanCatIds[$id] = $id;
        }

        $cleanCatIds = array_values($cleanCatIds);
        if ($cleanCatIds === []) {
            return null;
        }

        return 'SELECT DISTINCT i.id, i.file, i.path, i.representative_ext'
            . ' FROM ' . IMAGES_TABLE . ' i'
            . ' INNER JOIN ' . IMAGE_CATEGORY_TABLE . ' ic ON i.id = ic.image_id'
            . ' WHERE ' . $sqlVideos
            . ' AND ic.category_id IN (' . implode(',', $cleanCatIds) . ')';
    }

    /**
     * Parses POSTed sync options via SyncOptions::fromPost(), persists them as a native array
     * with simulate=true, resolves the album video query, and delegates execution.
     *
     * @param array<string, mixed>                                               $post
     * @param array<string, mixed>                                               $conf
     * @param ?callable(string, SyncOptions, list<string>): array<string, mixed> $syncRunner
     * @return array{
     *   options: SyncOptions,
     *   persisted: array<string, mixed>,
     *   query: ?string,
     *   sync_errors: list<string>,
     *   sync_warnings: list<string>,
     *   sync_infos: list<array<string, mixed>>,
     *   update_result: array{
     *     NB_ELEMENTS_POSTER: int,
     *     NB_ELEMENTS_THUMB: int,
     *     NB_ELEMENTS_EXIF: int,
     *     NB_ELEMENTS_CANDIDATES: int,
     *     NB_ERRORS: int,
     *     NB_WARNINGS: int
     *   }
     * }
     */
    public static function handlePost(
        array $post,
        array $conf,
        string $prefixeTable = '',
        ?callable $syncRunner = null,
    ): array {
        $baseOpts = SyncOptions::fromConfig($conf['vjs_sync'] ?? []);
        $parsed = SyncOptions::fromPost($post, $baseOpts, '', false);
        $options = $parsed['options'];
        $warnings = $parsed['warnings'];

        // Always persist native array with simulate=true safety guard (BUG-ADMIN-012)
        $persisted = $options->toPersistedArray();
        if (function_exists('conf_update_param')) {
            \conf_update_param('vjs_sync', $persisted, true);
        }

        if ($options->catId > 0) {
            $catQuery = self::buildCategoryLookupQuery($options->catId, $options->subcatsIncluded);
            $rawCatIds = \array_from_query($catQuery, 'id');
            $query = self::buildAlbumQuery($options->catId, $options->subcatsIncluded, $rawCatIds);
        } else {
            $query = self::buildAlbumQuery(0, $options->subcatsIncluded, []);
        }

        if ($query === null) {
            $warnings[] = function_exists('l10n')
                ? \l10n('No matching album found for synchronization.')
                : 'No matching album found for synchronization.';

            return [
                'options'       => $options,
                'persisted'     => $persisted,
                'query'         => null,
                'sync_errors'   => [],
                'sync_warnings' => $warnings,
                'sync_infos'    => [],
                'update_result' => [
                    'NB_ELEMENTS_POSTER'     => 0,
                    'NB_ELEMENTS_THUMB'      => 0,
                    'NB_ELEMENTS_EXIF'       => 0,
                    'NB_ELEMENTS_CANDIDATES' => 0,
                    'NB_ERRORS'              => 0,
                    'NB_WARNINGS'            => count($warnings),
                ],
            ];
        }

        $syncResult = $syncRunner !== null
            ? $syncRunner($query, $options, $warnings)
            : VideoSyncCoordinator::runQuery($query, $options, $conf, $prefixeTable, $warnings);

        $syncErrors = self::extractStringList($syncResult['errors'] ?? []);
        $syncWarnings = self::extractStringList($syncResult['warnings'] ?? []);
        $syncInfos = self::extractSyncInfos($syncResult['sync_infos'] ?? []);
        $summary = self::extractSummary($syncResult['summary'] ?? [], count($syncErrors), count($syncWarnings));

        return [
            'options'       => $options,
            'persisted'     => $persisted,
            'query'         => $query,
            'sync_errors'   => $syncErrors,
            'sync_warnings' => $syncWarnings,
            'sync_infos'    => $syncInfos,
            'update_result' => $summary,
        ];
    }

    /**
     * @return list<string>
     */
    private static function extractStringList(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (is_scalar($item)) {
                $out[] = (string) $item;
            }
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function extractSyncInfos(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $row = [];
            foreach ($entry as $k => $v) {
                $row[(string) $k] = $v;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @return array{
     *   NB_ELEMENTS_POSTER: int,
     *   NB_ELEMENTS_THUMB: int,
     *   NB_ELEMENTS_EXIF: int,
     *   NB_ELEMENTS_CANDIDATES: int,
     *   NB_ERRORS: int,
     *   NB_WARNINGS: int
     * }
     */
    private static function extractSummary(mixed $raw, int $fallbackErrors, int $fallbackWarnings): array
    {
        $src = is_array($raw) ? $raw : [];

        return [
            'NB_ELEMENTS_POSTER'     => self::intField($src, 'NB_ELEMENTS_POSTER', 0),
            'NB_ELEMENTS_THUMB'      => self::intField($src, 'NB_ELEMENTS_THUMB', 0),
            'NB_ELEMENTS_EXIF'       => self::intField($src, 'NB_ELEMENTS_EXIF', 0),
            'NB_ELEMENTS_CANDIDATES' => self::intField($src, 'NB_ELEMENTS_CANDIDATES', 0),
            'NB_ERRORS'              => self::intField($src, 'NB_ERRORS', $fallbackErrors),
            'NB_WARNINGS'            => self::intField($src, 'NB_WARNINGS', $fallbackWarnings),
        ];
    }

    /**
     * @param array<int|string, mixed> $src
     */
    private static function intField(array $src, string $key, int $default): int
    {
        return (isset($src[$key]) && is_numeric($src[$key])) ? (int) $src[$key] : $default;
    }
}
