<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Admin;

use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Config\SyncOptions;
use PiwigoVideoJs\Sync\VideoSyncCoordinator;

/**
 * Encapsulates Piwigo Batch Manager prefilters, escaped form rendering (without hidden required
 * attributes), SQL_VIDEOS-filtered batch query construction, and global sync action execution.
 */
final class BatchManagerController
{
    /**
     * Appends VideoJS video filter presets to Piwigo's Batch Manager prefilters.
     *
     * @param array<int, array<string, mixed>> $prefilters
     * @return array<int, array<string, mixed>>
     */
    public static function registerPrefilters(array $prefilters): array
    {
        $prefilters[] = ['ID' => 'videojs0', 'NAME' => self::t('VIDEOS_ALL')];
        $prefilters[] = ['ID' => 'videojs1', 'NAME' => self::t('VIDEOS_W_POSTER')];
        $prefilters[] = ['ID' => 'videojs2', 'NAME' => self::t('VIDEOS_WO_POSTER')];

        return $prefilters;
    }

    /**
     * Builds the SQL query for a VideoJS Batch Manager prefilter key, or null if unrelated.
     */
    public static function buildPrefilterQuery(string $prefilter): ?string
    {
        $suffix = match ($prefilter) {
            'videojs0' => '',
            'videojs1' => 'AND `representative_ext` IS NOT NULL',
            'videojs2' => 'AND `representative_ext` IS NULL',
            default    => null,
        };

        if ($suffix === null) {
            return null;
        }

        return 'SELECT id FROM ' . IMAGES_TABLE . ' WHERE ' . MediaTypeRegistry::sqlVideosClause() . ' ' . $suffix;
    }

    /**
     * Executes a VideoJS Batch Manager prefilter query and appends matching IDs to $filterSets.
     *
     * @param array<int, mixed> $filterSets
     * @return array<int, mixed>
     */
    public static function performPrefilter(array $filterSets, string $prefilter): array
    {
        $query = self::buildPrefilterQuery($prefilter);
        if ($query !== null) {
            $filterSets[] = \array_from_query($query, 'id');
        }

        return $filterSets;
    }

    /**
     * Renders the Batch Manager sync options form fragment from a typed SyncOptions DTO.
     * Never emits HTML5 `required` attributes on hidden batch inputs (BUG-ADMIN-007) and
     * HTML-escapes 100% of dynamic values and labels.
     *
     * @param array<string, mixed> $tools Optional tool availability flags (e.g. ['ffmpeg' => bool, 'metadata' => bool])
     */
    public static function renderBatchFormHtml(
        SyncOptions $opts,
        array $tools = [],
        bool $metadataTitle = true,
        bool $thumbsizeInline = false,
    ): string {
        return self::renderRawOptionsHtml($opts->toRuntimeArray(), $tools, $metadataTitle, $thumbsizeInline);
    }

    /**
     * Renders the Batch Manager sync options form fragment from either SyncOptions or a raw options map,
     * preserving strict htmlspecialchars() escaping across all values and translated strings.
     *
     * @param SyncOptions|array<string, mixed> $syncOptions
     * @param array<string, mixed>             $tools
     */
    public static function renderRawOptionsHtml(
        SyncOptions|array $syncOptions,
        array $tools = [],
        bool $metadataTitle = true,
        bool $thumbsizeInline = false,
    ): string {
        if ($syncOptions instanceof SyncOptions) {
            $opts = $syncOptions->toRuntimeArray();
        } else {
            $opts = array_merge((new SyncOptions())->toRuntimeArray(), $syncOptions);
        }

        $metadataChecked = !empty($opts['metadata']) ? 'checked="checked"' : '';
        $representativeChecked = !empty($opts['representative']) ? 'checked="checked"' : '';
        $posterChecked = !empty($opts['poster']) ? 'checked="checked"' : '';
        $posterOverwriteChecked = !empty($opts['posteroverwrite']) ? 'checked="checked"' : '';
        $outputRaw = (isset($opts['output']) && is_scalar($opts['output'])) ? strtolower((string) $opts['output']) : 'jpg';
        $jpgOutputChecked = $outputRaw === 'png' ? '' : 'checked="checked"';
        $pngOutputChecked = $outputRaw === 'png' ? 'checked="checked"' : '';
        $posterOverlayChecked = !empty($opts['posteroverlay']) ? 'checked="checked"' : '';
        $thumbChecked = !empty($opts['thumb']) ? 'checked="checked"' : '';
        $thumbOverwriteChecked = !empty($opts['thumboverwrite']) ? 'checked="checked"' : '';

        $postersecVal = self::e($opts['postersec'] ?? 4);
        $thumbsecVal = self::e($opts['thumbsec'] ?? 5);
        $thumbsizeVal = self::e($opts['thumbsize'] ?? SyncOptions::DEFAULT_THUMBSIZE);

        $metadataToolNotice = (array_key_exists('metadata', $tools) && !$tools['metadata'])
            ? '<p class="vjs-tool-warning">' . self::e(self::t('SYNC_METADATA_ERROR')) . '</p>'
            : '';
        $ffmpegToolNotice = (array_key_exists('ffmpeg', $tools) && !$tools['ffmpeg'])
            ? '<p class="vjs-tool-warning">' . self::e(self::t('SYNC_POSTER_ERROR')) . '</p>'
            : '';

        return '
    ' . ($metadataTitle ? '<legend>' . self::e(self::t('SYNC_METADATA')) . '</legend>' : '') . '
    <small><strong>' . self::t('SYNC_REQUIRE') . '</strong></small>' . $metadataToolNotice . '
    <ul>
      <li>
        <label><input type="checkbox" name="vjs_metadata" value="1" ' . $metadataChecked . '/> ' . self::e(self::t('Synchronize metadata')) . '</label>
        <a class="icon-info-circled-1" title="' . self::e(self::t('SYNC_METADATA_DESC')) . '"></a>
      </li>
    </ul>
    <legend>' . self::e(self::t('SYNC_POSTER_TITLE')) . '</legend>
    <ul>
      <li>
        <label><input type="checkbox" name="vjs_representative" value="1" ' . $representativeChecked . '/> ' . self::e(self::t('SYNC_REPRESENTATIVES')) . ' </label>
        <a class="icon-info-circled-1" title="' . self::e(self::t('SYNC_REPRESENTATIVES_DESC')) . '"></a>
      </li>
    </ul>
    <small><strong>' . self::t('SYNC_POSTER_REQUIRE') . '</strong></small>' . $ffmpegToolNotice . '
    <ul>
      <li>
        <label><input type="checkbox" name="vjs_poster" value="1" data-vjs-toggle-target="poster" ' . $posterChecked . '/> ' . self::e(self::t('SYNC_POSTER')) . '</label>
        <span data-vjs-toggle-group="poster"><input type="text" name="vjs_postersec" value="' . $postersecVal . '" size="2"/></span>
        <a class="icon-info-circled-1" title="' . self::e(self::t('SYNC_POSTER_DESC')) . '"></a>
      </li>
      <li data-vjs-toggle-group="poster">
        <label><input type="checkbox" name="vjs_posteroverwrite" value="1" ' . $posterOverwriteChecked . '/> ' . self::e(self::t('SYNC_POSTEROVERWRITE')) . '</label>
        <a class="icon-info-circled-1" title="' . self::e(self::t('SYNC_POSTEROVERWRITE_DESC')) . '"></a>
      </li>
      <li data-vjs-toggle-group="poster">
        <label>' . self::e(self::t('SYNC_OUTPUT')) . '</label>
        <label><input type="radio" name="vjs_output" value="jpg" ' . $jpgOutputChecked . '/> JPG</label>
        &nbsp;<label><input type="radio" name="vjs_output" value="png" ' . $pngOutputChecked . '/> PNG</label>
        <a class="icon-info-circled-1" title="' . self::e(self::t('SYNC_OUTPUT_DESC')) . '"></a>
      </li>
      <li data-vjs-toggle-group="poster">
        <label><input type="checkbox" name="vjs_posteroverlay" value="1" ' . $posterOverlayChecked . '/> ' . self::e(self::t('SYNC_POSTEROVERLAY')) . '</label>
        <a class="icon-info-circled-1" title="' . self::e(self::t('SYNC_POSTEROVERLAY_DESC')) . '"></a>
      </li>
    </ul>
    <legend>' . self::e(self::t('SYNC_THUMB')) . '</legend>
    <small><strong>' . self::t('SYNC_POSTER_REQUIRE') . '</strong></small>
    <ul>
      <li>
        <label><input type="checkbox" name="vjs_thumb" value="1" data-vjs-toggle-target="thumb" ' . $thumbChecked . '/> ' . self::e(self::t('SYNC_THUMBSEC')) . '</label>
        <span data-vjs-toggle-group="thumb"><input type="text" name="vjs_thumbsec" value="' . $thumbsecVal . '" size="2"/></span>
        <a class="icon-info-circled-1" title="' . self::e(self::t('SYNC_THUMBSEC_DESC')) . '"></a>
      </li>
      <li data-vjs-toggle-group="thumb">
        <label><input type="checkbox" name="vjs_thumboverwrite" value="1" ' . $thumbOverwriteChecked . '/> ' . self::e(self::t('SYNC_THUMBOVERWRITE')) . '</label>
        <a class="icon-info-circled-1" title="' . self::e(self::t('SYNC_THUMBOVERWRITE_DESC')) . '"></a>
      </li>
      <li data-vjs-toggle-group="thumb">
        <label>' . self::e(self::t('SYNC_THUMBSIZE')) . '</label>' . ($thumbsizeInline ? '' : '<br/>') . '
        <input type="text" name="vjs_thumbsize" value="' . $thumbsizeVal . '" size="6" placeholder="120x68"/>
        <a class="icon-info-circled-1" title="' . self::e(self::t('SYNC_THUMBSIZE_DESC')) . '"></a>
      </li>
    </ul>
';
    }

    /**
     * Builds the Batch Manager candidate query restricted to positive unique integer IDs AND SQL_VIDEOS,
     * ensuring regular JPEG/PNG photos are never processed (BUG-ADMIN-001).
     *
     * @param array<int|string, mixed> $collection
     */
    public static function buildBatchQuery(array $collection): ?string
    {
        $ids = [];
        foreach ($collection as $rawId) {
            if (is_int($rawId) || is_float($rawId) || (is_string($rawId) && is_numeric(trim($rawId)))) {
                $id = (int) $rawId;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        $ids = array_values($ids);
        if ($ids === []) {
            return null;
        }

        return 'SELECT id, file, path, representative_ext'
            . ' FROM ' . IMAGES_TABLE
            . ' WHERE id IN (' . implode(',', $ids) . ') AND ' . MediaTypeRegistry::sqlVideosClause() . ';';
    }

    /**
     * Parses POSTed vjs_-prefixed sync options, forcing simulate=false for immediate execution
     * while optionally persisting simulate=true defaults as a native PHP array.
     *
     * @param array<string, mixed> $post
     * @return array{
     *   options: SyncOptions,
     *   runtime: array<string, mixed>,
     *   persisted: ?array<string, mixed>,
     *   warnings: list<string>
     * }
     */
    public static function parsePostedOptions(array $post, mixed $storedConfig, bool $saveDefaults = true): array
    {
        $base = $storedConfig instanceof SyncOptions
            ? $storedConfig
            : SyncOptions::fromConfig($storedConfig);

        $parsed = SyncOptions::fromPost($post, $base, 'vjs_', true);
        $validated = $parsed['options'];
        $persisted = null;

        if ($saveDefaults) {
            $persisted = $validated->toPersistedArray();
            if (function_exists('conf_update_param')) {
                \conf_update_param('vjs_sync', $persisted, true);
            }
        }

        return [
            'options'   => $validated,
            'runtime'   => $validated->toRuntimeArray(),
            'persisted' => $persisted,
            'warnings'  => $parsed['warnings'],
        ];
    }

    /**
     * Handles Piwigo's element_set_global_action hook for the 'videojs' batch action,
     * returning strictly HTML-escaped error/warning/info lists for Piwigo's $page queues.
     *
     * @param array<int|string, mixed>                                           $collection
     * @param array<string, mixed>                                               $post
     * @param array<string, mixed>                                               $conf
     * @param ?callable(string, array<string, mixed>, list<string>): array<string, mixed> $syncRunner
     * @return array{
     *   errors: list<string>,
     *   warnings: list<string>,
     *   infos: list<string>,
     *   persisted: ?array<string, mixed>
     * }
     */
    public static function handleGlobalAction(
        string $action,
        array $collection,
        array $post,
        array $conf,
        string $prefixeTable = '',
        ?callable $syncRunner = null,
    ): array {
        if ($action !== 'videojs') {
            return ['errors' => [], 'warnings' => [], 'infos' => [], 'persisted' => null];
        }

        $query = self::buildBatchQuery($collection);
        if ($query === null) {
            return ['errors' => [], 'warnings' => [], 'infos' => [], 'persisted' => null];
        }

        $baseOpts = SyncOptions::fromConfig($conf['vjs_sync'] ?? []);
        $parseWarnings = [];
        $persisted = null;

        if (isset($post['submit'])) {
            $parsed = self::parsePostedOptions($post, $baseOpts, true);
            $runtimeOpts = $parsed['runtime'];
            $persisted = $parsed['persisted'];
            $parseWarnings = $parsed['warnings'];
        } else {
            $runtimeOpts = $baseOpts->toRuntimeArray();
            $runtimeOpts['simulate'] = false;
        }

        $syncResult = $syncRunner !== null
            ? $syncRunner($query, $runtimeOpts, $parseWarnings)
            : VideoSyncCoordinator::runQuery($query, $runtimeOpts, $conf, $prefixeTable, $parseWarnings);

        return [
            'errors'    => PhotoEditController::escapePageMessages(is_array($syncResult['errors'] ?? null) ? $syncResult['errors'] : []),
            'warnings'  => PhotoEditController::escapePageMessages(is_array($syncResult['warnings'] ?? null) ? $syncResult['warnings'] : []),
            'infos'     => PhotoEditController::escapePageMessages(is_array($syncResult['infos'] ?? null) ? $syncResult['infos'] : []),
            'persisted' => $persisted,
        ];
    }

    /**
     * Merges escaped errors/warnings/infos into Piwigo's global $page queues without
     * overwriting pre-existing messages (BUG-ADMIN-009).
     *
     * @param array<string, mixed>                                                  $page
     * @param array{errors: list<string>, warnings: list<string>, infos: list<string>} $messages
     */
    public static function mergePageMessages(array &$page, array $messages): void
    {
        foreach (['errors', 'warnings', 'infos'] as $channel) {
            $existing = (isset($page[$channel]) && is_array($page[$channel])) ? $page[$channel] : [];
            $page[$channel] = array_merge($existing, $messages[$channel]);
        }
    }

    private static function e(mixed $value): string
    {
        return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function t(string $key): string
    {
        return function_exists('l10n') ? \l10n($key) : $key;
    }
}
