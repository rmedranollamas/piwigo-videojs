<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Sync;

use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Config\SyncOptions;
use PiwigoVideoJs\Metadata\CompositeMetadataExtractor;
use PiwigoVideoJs\Metadata\MetadataFormatter;
use PiwigoVideoJs\Metadata\VideoMetadata;
use PiwigoVideoJs\Security\MetadataCodec;
use PiwigoVideoJs\Security\ProcessRunner;
use Throwable;

/**
 * Explicit atomic finite-state-machine orchestrator for video synchronization.
 * Enforces per-video execution isolation (zero loop carryover), strict simulate=true
 * zero-FS/zero-DB purity, sibling temp-file staging with guaranteed rollback on failure,
 * SEC-MISSED-001 tag sanitization, and JSON metadata persistence via MetadataCodec.
 */
final class VideoSyncCoordinator
{
    public function __construct(
        private readonly PosterExtractor $posterExtractor = new PosterExtractor(),
        private readonly ThumbnailExtractor $thumbnailExtractor = new ThumbnailExtractor(),
        private readonly ?CompositeMetadataExtractor $metadataExtractor = null,
        private readonly ?string $tablePrefix = null,
    ) {}

    /**
     * Runs the explicit atomic state machine for a single video row.
     *
     * @param array<string, mixed>   $row      DB row containing id, path, file, representative_ext
     * @param SyncOptions            $options  Validated synchronization options
     * @param array<string, ?string> $binaries Discovered allowlisted tool paths
     * @param array<string, mixed>   $conf     Piwigo configuration array
     */
    public function syncVideo(
        array $row,
        SyncOptions $options,
        array $binaries,
        array $conf,
    ): VideoSyncResult {
        $state = VideoSyncState::Unsynced;
        /** @var list<VideoSyncState> $transitions */
        $transitions = [$state];
        $transition = static function (VideoSyncState $next) use (&$state, &$transitions): void {
            $state = $state->assertTransition($next);
            $transitions[] = $state;
        };

        $imageId = isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : 0;
        $filename = isset($row['path']) && is_string($row['path']) ? $row['path'] : '';
        $tablePrefix = $this->resolveTablePrefix();

        /** @var list<string> $errors */
        $errors = [];
        /** @var list<string> $warnings */
        $warnings = [];
        /** @var list<string> $infos */
        $infos = [];
        /** @var array<string, mixed> $syncInfos */
        $syncInfos = [];
        /** @var list<string> $stagedTempFiles */
        $stagedTempFiles = [];

        $videoMetadata = null;
        /** @var array<string, mixed> $metadataExif */
        $metadataExif = [];
        $posterPath = null;
        $representativeExt = null;
        /** @var list<string> $thumbPaths */
        $thumbPaths = [];
        $posterCreated = false;
        $thumbsCreated = 0;
        $metadataUpdated = false;

        // 1. Validate local file existence before Probing (reject remote URLs — BUG-MEDIA-050)
        if (
            $filename === ''
            || (function_exists('url_is_remote') && \url_is_remote($filename))
            || !is_file($filename)
        ) {
            $errors[] = self::t('VIDEO') . ' ' . $filename . ' — ' . self::t('FILE_NOT_READABLE');
            self::logDebug('sync: No full-res. file "' . $filename . '"');
            $transition(VideoSyncState::Failed);

            return new VideoSyncResult(
                imageId: $imageId,
                state: $state,
                transitions: $transitions,
                errors: $errors,
                warnings: $warnings,
                infos: $infos,
                syncInfos: [],
            );
        }

        $syncInfos = ['file' => $filename];
        self::logDebug('sync: $filename = ' . $filename);

        if (!is_readable($filename)) {
            $errors[] = self::t('VIDEO') . ' ' . $filename . ' — ' . self::t('FILE_NOT_READABLE');
            self::logDebug('sync: Unable to read file for synchronisation process');
            $transition(VideoSyncState::Failed);

            return new VideoSyncResult(
                imageId: $imageId,
                state: $state,
                transitions: $transitions,
                errors: $errors,
                warnings: $warnings,
                infos: $infos,
                syncInfos: $syncInfos,
            );
        }

        try {
            // 2. Probing: extract fresh metadata or read cached duration without mutating FS/DB
            $transition(VideoSyncState::Probing);

            $allExtractorsFailed = false;
            if ($options->metadata) {
                $extractor = $this->metadataExtractor ?? CompositeMetadataExtractor::fromBinaries($binaries);
                $diag = $extractor->extractWithDiagnostics($filename);

                foreach ($diag['warnings'] as $w) {
                    $warnings[] = $w;
                }
                foreach ($diag['errors'] as $e) {
                    $errors[] = $e;
                }

                $extracted = $diag['metadata'];
                if (!$extracted->isEmpty()) {
                    $videoMetadata = $extracted;
                    $metadataExif = $extracted->toLegacyExifArray();
                    $metadataSummary = rtrim(self::formatMetadataKeysSummary($metadataExif, ''), ', ');
                    $infos[] = self::t('VIDEO') . ': ' . $filename;
                    $infos[] = self::t('METADATA_COUNT') . ' ' . count($metadataExif);
                    $infos[] = self::t('SYNC_METADATA') . ': ' . $metadataSummary;
                    $syncInfos['metadataCount'] = count($metadataExif);
                    $syncInfos['metadata'] = $metadataSummary;
                } elseif ($diag['errors'] !== []) {
                    $allExtractorsFailed = true;
                }
            } elseif ($options->poster || $options->thumb) {
                $metaQuery = 'SELECT * FROM ' . $tablePrefix . 'image_videojs WHERE `id`=' . $imageId . ';';
                $sqlMetadata = \pwg_query($metaQuery);
                $rowMeta = \pwg_db_fetch_assoc($sqlMetadata);
                if (is_array($rowMeta) && isset($rowMeta['metadata'])) {
                    $decoded = MetadataCodec::decode($rowMeta['metadata']);
                    if ($decoded !== []) {
                        /** @var array<string, mixed> $stringKeyed */
                        $stringKeyed = [];
                        foreach ($decoded as $k => $v) {
                            $stringKeyed[(string) $k] = $v;
                        }
                        $videoMetadata = VideoMetadata::fromLegacyExifArray($stringKeyed);
                        $metadataExif = $stringKeyed;
                    }
                }
            }

            $durationSec = $videoMetadata?->durationSeconds;
            if ($durationSec === null && isset($metadataExif['DurationSeconds']) && is_numeric($metadataExif['DurationSeconds'])) {
                $candidateDur = (float) $metadataExif['DurationSeconds'];
                if (is_finite($candidateDur) && $candidateDur > 0.0) {
                    $durationSec = $candidateDur;
                }
            }

            // Emit duration warning regardless of metadata=true or metadata=false (BUG-MEDIA-039)
            if (($options->poster || $options->thumb) && $durationSec === null) {
                $warnings[] = self::t('VIDEO') . ' ' . $filename . ' — ' . self::t('SYNC_DURATION_ERROR');
            }

            $baseName = pathinfo($filename, PATHINFO_FILENAME);
            $outputDir = dirname($filename) . '/pwg_representative/';
            $keepPoster = !$options->posteroverwrite && !empty($row['representative_ext']);

            // 3. Pure dry-run branch: ZERO mkdir(), ZERO unlink(), ZERO rename(), ZERO FFmpeg writes, ZERO SQL writes!
            if ($options->simulate) {
                if ($options->poster && !$keepPoster) {
                    $targetOut = $outputDir . $baseName . '.' . $options->output;
                    if ($baseName === '') {
                        $errors[] = self::t('VIDEO') . ' ' . $filename . ' — ' . self::t('FILE_NOT_READABLE');
                    } elseif (is_link(rtrim($outputDir, "/\\")) || is_link($targetOut)) {
                        $errors[] = self::t('VIDEO') . ' ' . $filename . ' — ' . self::t('POSTER_ERROR');
                    } elseif (!PosterExtractor::ensureRepresentativeDir($outputDir, true)) {
                        $errors[] = self::t('VIDEO') . ' ' . $filename . ' — ' . self::t('DIR_NOT_WRITABLE');
                    } elseif ($durationSec !== null && $options->postersec >= $durationSec && $durationSec > 0.0) {
                        $warnings[] = self::t('VIDEO') . ' ' . $filename . ' — ' . self::t('SYNC_DURATION_SHORT');
                    }
                }

                if ($options->representative && $baseName !== '') {
                    $adoptPeek = $this->posterExtractor->adoptExisting($row, $outputDir, $baseName, true);
                    if ($adoptPeek['adopted'] && $adoptPeek['path'] !== null) {
                        $posterPath = $adoptPeek['path'];
                        $representativeExt = $adoptPeek['ext'];
                        $infos[] = self::t('POSTER') . ': ' . $adoptPeek['path'];
                        $syncInfos['poster'] = $adoptPeek['path'];
                    }
                }

                if ($options->thumb && $durationSec !== null && $options->thumbsec >= 1) {
                    if ($baseName === '') {
                        $errors[] = self::t('VIDEO') . ' ' . $filename . ' — ' . self::t('FILE_NOT_READABLE');
                    } elseif (!PosterExtractor::ensureRepresentativeDir($outputDir, true)) {
                        $errors[] = self::t('VIDEO') . ' ' . $filename . ' — ' . self::t('DIR_NOT_WRITABLE');
                    }
                }

                $transition(VideoSyncState::Simulated);
                return new VideoSyncResult(
                    imageId: $imageId,
                    state: $state,
                    transitions: $transitions,
                    errors: $errors,
                    warnings: $warnings,
                    infos: $infos,
                    syncInfos: $syncInfos,
                    metadata: $videoMetadata,
                    posterPath: $posterPath,
                    representativeExt: $representativeExt,
                    thumbs: [],
                    posterCreated: false,
                    thumbsCreated: 0,
                    metadataUpdated: false,
                );
            }

            // If metadata was the sole requested operation and every extractor failed, fail cleanly
            if ($allExtractorsFailed && !$options->representative && !$options->poster && !$options->thumb) {
                $transition(VideoSyncState::Failed);
                return new VideoSyncResult(
                    imageId: $imageId,
                    state: $state,
                    transitions: $transitions,
                    errors: $errors,
                    warnings: $warnings,
                    infos: $infos,
                    syncInfos: $syncInfos,
                    metadata: null,
                );
            }

            $ffmpegBin = $binaries['ffmpeg'] ?? '';

            // 4. ExtractingPoster: stage new poster to sibling tmp file (+ optional GD overlay)
            $stagedPoster = null;
            $shouldExtractPoster = $options->poster
                && !$keepPoster
                && ($durationSec !== null && $options->postersec >= 0.0 || $baseName === '');

            if ($shouldExtractPoster) {
                $transition(VideoSyncState::ExtractingPoster);
                $stagedPoster = $this->posterExtractor->stageToTemp(
                    $ffmpegBin,
                    $filename,
                    $outputDir,
                    $baseName,
                    $durationSec ?? 0.0,
                    $options
                );

                foreach ($stagedPoster['warnings'] as $w) {
                    $warnings[] = $w;
                }
                if ($stagedPoster['tmpPath'] !== null) {
                    $stagedTempFiles[] = $stagedPoster['tmpPath'];
                }

                if (!$stagedPoster['ok']) {
                    foreach ($stagedPoster['errors'] as $e) {
                        $errors[] = $e;
                    }
                    $transition(VideoSyncState::Failed);
                    return new VideoSyncResult(
                        imageId: $imageId,
                        state: $state,
                        transitions: $transitions,
                        errors: $errors,
                        warnings: $warnings,
                        infos: $infos,
                        syncInfos: $syncInfos,
                        metadata: $videoMetadata,
                    );
                }
            }

            // 5. AdoptingPoster: read-only plan when manual adoption is enabled and no poster was staged
            $adoptPlan = null;
            if ($options->representative && $stagedPoster === null) {
                $transition(VideoSyncState::AdoptingPoster);
                self::logDebug(self::t('VIDEO') . ' ' . $filename . ' — Adopt poster…');
                $adoptPlan = $this->posterExtractor->adoptExisting($row, $outputDir, $baseName, true);
            }

            // 6. GeneratingThumbs: stage all thumbnails to sibling tmp files before committing
            $stagedThumbs = null;
            if ($options->thumb && $durationSec !== null && $options->thumbsec >= 1) {
                $transition(VideoSyncState::GeneratingThumbs);
                $stagedThumbs = $this->thumbnailExtractor->stageToTemp(
                    $ffmpegBin,
                    $filename,
                    $outputDir,
                    $baseName,
                    $durationSec,
                    $options
                );

                foreach ($stagedThumbs['staged'] as $item) {
                    $stagedTempFiles[] = $item['tmp'];
                }

                if (!$stagedThumbs['ok']) {
                    foreach ($stagedThumbs['errors'] as $e) {
                        $errors[] = $e;
                    }
                    $transition(VideoSyncState::Failed);
                    return new VideoSyncResult(
                        imageId: $imageId,
                        state: $state,
                        transitions: $transitions,
                        errors: $errors,
                        warnings: $warnings,
                        infos: $infos,
                        syncInfos: $syncInfos,
                        metadata: $videoMetadata,
                    );
                }
            }

            // 7. Committing: persist metadata, swap staged files atomically, update DB & invalidate derivatives
            $transition(VideoSyncState::Committing);

            if ($options->metadata && $videoMetadata !== null && !$videoMetadata->isEmpty()) {
                $this->persistMetadata($imageId, $videoMetadata, $conf, $tablePrefix);
                $metadataUpdated = true;
            }

            if ($stagedPoster !== null && $stagedPoster['tmpPath'] !== null && $stagedPoster['targetPath'] !== null) {
                $committed = $this->posterExtractor->commitStaged(
                    $stagedPoster['tmpPath'],
                    $stagedPoster['targetPath'],
                    $outputDir,
                    $baseName,
                    $stagedPoster['ext']
                );
                if (!$committed) {
                    $errors[] = self::t('VIDEO') . ' ' . $filename . ' — ' . self::t('POSTER_ERROR');
                    $transition(VideoSyncState::Failed);
                    return new VideoSyncResult(
                        imageId: $imageId,
                        state: $state,
                        transitions: $transitions,
                        errors: $errors,
                        warnings: $warnings,
                        infos: $infos,
                        syncInfos: $syncInfos,
                        metadata: $videoMetadata,
                        metadataUpdated: $metadataUpdated,
                    );
                }

                $posterCreated = true;
                $posterPath = $stagedPoster['targetPath'];
                $representativeExt = $stagedPoster['ext'];
                $infos[] = self::t('POSTER') . ': ' . $posterPath;
                $syncInfos['poster'] = $posterPath;
                self::logDebug('sync: $out = ' . $posterPath);

                $extEsc = \pwg_db_real_escape_string($representativeExt);
                \pwg_query('UPDATE ' . IMAGES_TABLE . " SET `representative_ext`='" . $extEsc . "' WHERE `id`=" . $imageId . ';');

                $prevExt = isset($row['representative_ext']) && is_string($row['representative_ext'])
                    ? strtolower(trim($row['representative_ext']))
                    : '';
                PosterExtractor::invalidateDerivatives($row, $prevExt, $representativeExt);
            } elseif ($adoptPlan !== null && $adoptPlan['path'] !== null) {
                $adopted = $this->posterExtractor->adoptExisting($row, $outputDir, $baseName, false);
                if ($adopted['adopted'] && $adopted['path'] !== null) {
                    $posterCreated = true;
                    $posterPath = $adopted['path'];
                    $representativeExt = $adopted['ext'];
                    $infos[] = self::t('POSTER') . ': ' . $posterPath;
                    $syncInfos['poster'] = $posterPath;
                    self::logDebug('sync: adopt poster ' . $posterPath);
                }
            }

            if ($stagedThumbs !== null && !$stagedThumbs['skipped'] && $stagedThumbs['staged'] !== []) {
                $thumbCommit = $this->thumbnailExtractor->commitStaged(
                    $stagedThumbs['staged'],
                    $stagedThumbs['existing'],
                    $filename
                );
                if (!$thumbCommit['ok']) {
                    foreach ($thumbCommit['errors'] as $e) {
                        $errors[] = $e;
                    }
                    $transition(VideoSyncState::Failed);
                    return new VideoSyncResult(
                        imageId: $imageId,
                        state: $state,
                        transitions: $transitions,
                        errors: $errors,
                        warnings: $warnings,
                        infos: $infos,
                        syncInfos: $syncInfos,
                        metadata: $videoMetadata,
                        posterPath: $posterPath,
                        representativeExt: $representativeExt,
                        thumbs: $thumbCommit['paths'],
                        posterCreated: $posterCreated,
                        thumbsCreated: count($thumbCommit['paths']),
                        metadataUpdated: $metadataUpdated,
                    );
                }

                $thumbPaths = $thumbCommit['paths'];
                $thumbsCreated = count($thumbPaths);
                if ($thumbCommit['lines'] !== []) {
                    $infos[] = self::t('SYNC_THUMB') . ':';
                    foreach ($thumbCommit['lines'] as $line) {
                        $infos[] = '    ' . $line;
                        $syncInfos['thumbnails'][] = $line;
                    }
                }
            }

            // 8. Synced
            $transition(VideoSyncState::Synced);
            return new VideoSyncResult(
                imageId: $imageId,
                state: $state,
                transitions: $transitions,
                errors: $errors,
                warnings: $warnings,
                infos: $infos,
                syncInfos: $syncInfos,
                metadata: $videoMetadata,
                posterPath: $posterPath,
                representativeExt: $representativeExt,
                thumbs: $thumbPaths,
                posterCreated: $posterCreated,
                thumbsCreated: $thumbsCreated,
                metadataUpdated: $metadataUpdated,
            );
        } catch (Throwable $e) {
            $errors[] = self::t('VIDEO') . ' ' . $filename . ' — ' . $e->getMessage();
            if (!$state->isTerminal()) {
                $transition(VideoSyncState::Failed);
            }
            return new VideoSyncResult(
                imageId: $imageId,
                state: $state,
                transitions: $transitions,
                errors: $errors,
                warnings: $warnings,
                infos: $infos,
                syncInfos: $syncInfos,
                metadata: $videoMetadata,
                posterPath: $posterPath,
                representativeExt: $representativeExt,
                thumbs: $thumbPaths,
                posterCreated: $posterCreated,
                thumbsCreated: $thumbsCreated,
                metadataUpdated: $metadataUpdated,
            );
        } finally {
            foreach ($stagedTempFiles as $tmpFile) {
                if ($tmpFile !== '' && is_file($tmpFile) && !is_link($tmpFile)) {
                    @unlink($tmpFile);
                }
            }
        }
    }

    /**
     * Orchestrates batch synchronization over a list of Piwigo video rows with full
     * per-video isolation and zero cross-video carryover.
     *
     * @param list<array<string, mixed>> $rows
     * @param SyncOptions                $options
     * @param array<string, ?string>     $binaries
     * @param array<string, mixed>       $conf
     * @param list<string>               $initialWarnings
     * @return array{
     *   errors: list<string>,
     *   warnings: list<string>,
     *   infos: list<string>,
     *   sync_infos: list<array<string, mixed>>,
     *   results: list<VideoSyncResult>,
     *   videos: int,
     *   metadata: int,
     *   posters: int,
     *   thumbs: int,
     *   summary: array{
     *     NB_ELEMENTS_POSTER: int,
     *     NB_ELEMENTS_THUMB: int,
     *     NB_ELEMENTS_EXIF: int,
     *     NB_ELEMENTS_CANDIDATES: int,
     *     NB_ERRORS: int,
     *     NB_WARNINGS: int
     *   }
     * }
     */
    public function syncRows(
        array $rows,
        SyncOptions $options,
        array $binaries,
        array $conf,
        array $initialWarnings = [],
    ): array {
        return $this->syncRowsInternal($rows, $options, $binaries, $conf, $initialWarnings, false);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param SyncOptions                $options
     * @param array<string, ?string>     $binaries
     * @param array<string, mixed>       $conf
     * @param list<string>               $initialWarnings
     * @return array{
     *   errors: list<string>,
     *   warnings: list<string>,
     *   infos: list<string>,
     *   sync_infos: list<array<string, mixed>>,
     *   results: list<VideoSyncResult>,
     *   videos: int,
     *   metadata: int,
     *   posters: int,
     *   thumbs: int,
     *   summary: array{
     *     NB_ELEMENTS_POSTER: int,
     *     NB_ELEMENTS_THUMB: int,
     *     NB_ELEMENTS_EXIF: int,
     *     NB_ELEMENTS_CANDIDATES: int,
     *     NB_ERRORS: int,
     *     NB_WARNINGS: int
     *   }
     * }
     */
    private function syncRowsInternal(
        array $rows,
        SyncOptions $options,
        array $binaries,
        array $conf,
        array $initialWarnings,
        bool $allowEmptyOps,
    ): array {
        $errors = [];
        $warnings = array_values($initialWarnings);
        $infos = [];
        $syncInfos = [];
        $results = [];
        $videos = 0;
        $metadataCount = 0;
        $posters = 0;
        $thumbs = 0;

        if (!$allowEmptyOps && !$options->metadata && !$options->representative && !$options->poster && !$options->thumb) {
            $errors[] = self::t('SYNC_NONE');
            return self::buildBatchResponse($errors, $warnings, $infos, $syncInfos, $results, 0, 0, 0, 0);
        }

        foreach ($rows as $row) {
            $res = $this->syncVideo($row, $options, $binaries, $conf);
            $results[] = $res;

            foreach ($res->errors as $e) {
                $errors[] = $e;
            }
            foreach ($res->warnings as $w) {
                $warnings[] = $w;
            }
            foreach ($res->infos as $info) {
                $infos[] = $info;
            }

            if ($res->syncInfos !== []) {
                $videos++;
                $syncInfos[] = $res->syncInfos;
            }

            if (
                $res->metadataUpdated
                || ($res->state === VideoSyncState::Simulated && $options->metadata && $res->metadata !== null && !$res->metadata->isEmpty())
            ) {
                $metadataCount++;
            }

            if ($res->posterCreated) {
                $posters++;
            }

            $thumbs += $res->thumbsCreated;
        }

        return self::buildBatchResponse($errors, $warnings, $infos, $syncInfos, $results, $videos, $metadataCount, $posters, $thumbs);
    }

    /**
     * High-level entry point executing tool discovery, SQL row fetching, and batch state-machine sync.
     * Used by the thin `vjs_run_sync()` adapter in `include/function_sync.php`.
     *
     * @param SyncOptions|array<string, mixed> $syncOptions
     * @param array<string, mixed>             $conf
     * @param list<string>                     $initialWarnings
     * @return array{
     *   errors: list<string>,
     *   warnings: list<string>,
     *   infos: list<string>,
     *   sync_infos: list<array<string, mixed>>,
     *   results: list<VideoSyncResult>,
     *   videos: int,
     *   metadata: int,
     *   posters: int,
     *   thumbs: int,
     *   summary: array{
     *     NB_ELEMENTS_POSTER: int,
     *     NB_ELEMENTS_THUMB: int,
     *     NB_ELEMENTS_EXIF: int,
     *     NB_ELEMENTS_CANDIDATES: int,
     *     NB_ERRORS: int,
     *     NB_WARNINGS: int
     *   }
     * }
     */
    public static function runQuery(
        string $query,
        SyncOptions|array $syncOptions,
        array $conf,
        string $tablePrefix,
        array $initialWarnings = [],
    ): array {
        $opts = $syncOptions instanceof SyncOptions
            ? $syncOptions
            : SyncOptions::fromConfig($syncOptions);

        $warnings = array_values($initialWarnings);

        // Short-circuit cleanly before tool probing or DB query when caller enabled no operations (BUG-MEDIA-042 / PS-027)
        if (!$opts->metadata && !$opts->representative && !$opts->poster && !$opts->thumb) {
            return self::buildBatchResponse([self::t('SYNC_NONE')], $warnings, [], [], [], 0, 0, 0, 0);
        }

        $runtimeOpts = $opts->toRuntimeArray();
        $binaries = self::discoverDependencies($conf, $runtimeOpts, $warnings);

        $effectiveOpts = new SyncOptions(
            metadata: !empty($runtimeOpts['metadata']),
            representative: !empty($runtimeOpts['representative']),
            poster: !empty($runtimeOpts['poster']),
            postersec: $opts->postersec,
            output: $opts->output,
            posteroverlay: $opts->posteroverlay,
            posteroverwrite: $opts->posteroverwrite,
            thumb: !empty($runtimeOpts['thumb']),
            thumbsec: $opts->thumbsec,
            thumbsize: $opts->thumbsize,
            thumbWidth: $opts->thumbWidth,
            thumbHeight: $opts->thumbHeight,
            thumboverwrite: $opts->thumboverwrite,
            simulate: $opts->simulate,
            catId: $opts->catId,
            subcatsIncluded: $opts->subcatsIncluded,
        );

        $postDiscoveryErrors = [];
        $allDisabledByDiscovery = !$effectiveOpts->metadata
            && !$effectiveOpts->representative
            && !$effectiveOpts->poster
            && !$effectiveOpts->thumb;
        if ($allDisabledByDiscovery) {
            $postDiscoveryErrors[] = self::t('SYNC_NONE');
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = [];
        $result = \pwg_query($query);
        while (is_array($row = \pwg_db_fetch_assoc($result))) {
            $rows[] = $row;
        }

        $coordinator = new self(tablePrefix: $tablePrefix);
        $batch = $coordinator->syncRowsInternal($rows, $effectiveOpts, $binaries, $conf, $warnings, $allDisabledByDiscovery);
        if ($postDiscoveryErrors !== []) {
            $mergedErrors = array_values(array_merge($postDiscoveryErrors, $batch['errors']));
            $batch['errors'] = $mergedErrors;
            $batch['summary']['NB_ERRORS'] = count($mergedErrors);
        }

        return $batch;
    }

    /**
     * Validates and probes a single allowlisted external binary without shell execution.
     */
    public static function checkBinary(mixed $binary): bool
    {
        if (!is_string($binary) || trim($binary) === '') {
            return false;
        }

        $trimmed = trim($binary);
        $base = basename($trimmed);
        $baseLower = strtolower($base);
        $toolMap = [
            'exiftool'      => ['exiftool', ['-ver']],
            'exiftool.exe'  => ['exiftool', ['-ver']],
            'ffmpeg'        => ['ffmpeg', ['-version']],
            'ffmpeg.exe'    => ['ffmpeg', ['-version']],
            'ffprobe'       => ['ffprobe', ['-version']],
            'ffprobe.exe'   => ['ffprobe', ['-version']],
            'mediainfo'     => ['mediainfo', ['--Version']],
            'mediainfo.exe' => ['mediainfo', ['--Version']],
        ];

        if (!isset($toolMap[$baseLower])) {
            return false;
        }

        [$tool, $versionArgs] = $toolMap[$baseLower];
        $dir = (str_contains($trimmed, '/') || str_contains($trimmed, '\\')) ? dirname($trimmed) : null;
        $resolved = ProcessRunner::resolveBinary($tool, $dir, $base);
        if ($resolved === null) {
            self::logDebug('ERROR: Calling ' . $tool . ' did fail (binary not resolved).');
            return false;
        }

        $result = ProcessRunner::run($tool, $resolved, $versionArgs, 10);
        if ($result->succeeded()) {
            return true;
        }

        self::logDebug('ERROR: Calling ' . $tool . ' did fail.');
        return false;
    }

    /**
     * Discovers allowlisted external binaries via ProcessRunner::discoverTools($conf)
     * and updates runtime $syncOptions and $warnings without shell calls.
     *
     * @param array<string, mixed> $conf
     * @param array<string, mixed> $syncOptions
     * @param list<string>         $warnings
     * @return array<string, ?string>
     */
    public static function discoverDependencies(array $conf, array &$syncOptions, array &$warnings): array
    {
        if (!empty($syncOptions['posteroverlay']) && !function_exists('gd_info')) {
            $warnings[] = self::t('SYNC_POSTEROVERLAY_ERROR');
        }

        $discovery = ProcessRunner::discoverTools($conf);
        $binaries = $discovery['binaries'];

        foreach ($discovery['warnings'] as $warning) {
            if ($warning !== '') {
                $warnings[] = $warning;
            }
        }

        if (!class_exists(\SimpleXMLElement::class)) {
            $binaries['mediainfo'] = null;
            $miWarning = self::t('SYNC_MEDIAINFO_ERROR');
            if (!empty($syncOptions['metadata']) && !in_array($miWarning, $warnings, true)) {
                $warnings[] = $miWarning;
            }
        }

        foreach (['mediainfo', 'ffprobe', 'exiftool', 'ffmpeg'] as $tool) {
            $resolved = $binaries[$tool] ?? null;
            if (is_string($resolved) && $resolved !== '') {
                $syncOptions[$tool] = $resolved;
            } else {
                $syncOptions[$tool] = false;
                if ($tool === 'ffmpeg') {
                    $warnings[] = self::t('SYNC_POSTER_ERROR');
                    $syncOptions['poster'] = false;
                    $syncOptions['thumb'] = false;
                }
            }
        }

        if (empty($syncOptions['mediainfo']) && empty($syncOptions['exiftool']) && empty($syncOptions['ffprobe'])) {
            $warnings[] = self::t('SYNC_METADATA_ERROR');
            $syncOptions['metadata'] = false;
        }

        return $binaries;
    }

    /**
     * Sanitizes untrusted text metadata (author, name, comment) before DB persistence.
     *
     * @param array<string, mixed> $conf
     */
    public static function sanitizeMetadataText(string $value, int $maxChars, array $conf): string
    {
        return MetadataFormatter::sanitizeText($value, $maxChars, !empty($conf['allow_html_in_metadata']));
    }

    /**
     * Splits, cleans, deduplicates, and bounds untrusted video metadata keywords.
     * Neutralizes Piwigo internal ~~<id>~~ tag-ID spoofing, caps <= 50 tags and <= 255 chars each.
     *
     * @return list<string>
     */
    public static function sanitizeMetadataTags(string $rawTags): array
    {
        $parts = explode(',', $rawTags);
        $seen = [];
        $cleanTags = [];
        $lowerFn = function_exists('mb_strtolower')
            ? static fn(string $s): string => mb_strtolower($s, 'UTF-8')
            : static fn(string $s): string => strtolower($s);

        foreach ($parts as $part) {
            if (count($cleanTags) >= 50) {
                break;
            }
            $tag = trim(strip_tags($part));
            if ($tag === '') {
                continue;
            }
            // Reject Piwigo internal ~~<id>~~ tag-ID injection/spoofing syntax (SEC-MISSED-001)
            if (preg_match('/~~\d+~~/', $tag) === 1) {
                continue;
            }
            $tag = trim(str_replace(',', '', $tag));
            if ($tag === '') {
                continue;
            }
            $tag = function_exists('mb_substr')
                ? mb_substr($tag, 0, 255, 'UTF-8')
                : substr($tag, 0, 255);
            $tag = trim($tag);
            if ($tag === '') {
                continue;
            }

            $key = $lowerFn($tag);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $cleanTags[] = $tag;
            }
        }

        return $cleanTags;
    }

    /**
     * Safely synchronizes video metadata tags via get_tag_ids() and add_tags().
     * Escapes every sanitized tag with pwg_db_real_escape_string() before passing to get_tag_ids()
     * to neutralize SEC-MISSED-001 (SQLi + ~~<id>~~ spoofing).
     *
     * @return list<int>
     */
    public static function syncMetadataTags(string $rawTags, int $imageId): array
    {
        $cleanTags = self::sanitizeMetadataTags($rawTags);
        if ($cleanTags === [] || $imageId <= 0) {
            return [];
        }

        if (
            (!function_exists('get_tag_ids') || !function_exists('add_tags'))
            && defined('PHPWG_ROOT_PATH')
            && is_file(PHPWG_ROOT_PATH . 'admin/include/functions.php')
        ) {
            include_once PHPWG_ROOT_PATH . 'admin/include/functions.php';
        }

        $escapedTags = array_map(
            static fn(string $tag): string => \pwg_db_real_escape_string($tag),
            $cleanTags
        );
        $escapedCsv = implode(',', $escapedTags);
        $allowCreate = !function_exists('is_admin') || \is_admin();

        $tagIds = \get_tag_ids($escapedCsv, $allowCreate);
        $cleanIds = [];
        foreach ($tagIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $cleanIds[$intId] = $intId;
            }
        }
        $cleanIds = array_values($cleanIds);

        if ($cleanIds !== []) {
            \add_tags($cleanIds, [$imageId]);
        }

        return $cleanIds;
    }

    /**
     * Formats an allowlisted set of SQL column assignments from $source without any superglobal fallback.
     */
    public static function formatDbSet(mixed $fields, mixed $source = []): string
    {
        if (!is_array($fields) || !is_array($source) || $fields === [] || $source === []) {
            return '';
        }

        $parts = [];
        foreach ($fields as $field) {
            if (!is_string($field) || $field === '' || preg_match('/^[a-zA-Z0-9_]+$/', $field) !== 1) {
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

            $parts[] = '`' . $field . "`='" . \pwg_db_real_escape_string($strVal) . "'";
        }

        return implode(', ', $parts);
    }

    /**
     * Formats metadata keys in deterministic display order (lowercase Piwigo columns first).
     *
     * @param array<int|string, mixed> $array
     */
    public static function formatMetadataKeysSummary(
        array $array,
        string $glue = '<br/>&nbsp;&nbsp;&nbsp;&nbsp;',
        int $size = 6,
    ): string {
        if ($array === []) {
            return '';
        }

        $chunkSize = max(1, $size);
        $keys = array_keys($array);
        usort($keys, static function (int|string $a, int|string $b): int {
            $strA = (string) $a;
            $strB = (string) $b;
            $lowerA = (int) ctype_lower(substr($strA, 0, 1));
            $lowerB = (int) ctype_lower(substr($strB, 0, 1));
            return $lowerA !== $lowerB ? $lowerB - $lowerA : strcasecmp($strA, $strB);
        });

        $chunks = array_chunk($keys, $chunkSize, true);
        $output = '';
        foreach ($chunks as $chunk) {
            foreach ($chunk as $key) {
                $output .= $key . ', ';
            }
            $output .= $glue;
        }

        if ($glue !== '') {
            return substr($output, 0, -strlen(', ' . $glue));
        }

        return rtrim($output, ', ');
    }

    /**
     * Aligns `representative_ext` in Piwigo's images table during upload/file replacement
     * before Piwigo reads metadata. Isolates exceptions cleanly.
     */
    public static function alignUploadedRepresentativeExt(mixed $representativeExt, mixed $filePath): mixed
    {
        if (!is_string($filePath) || $filePath === '') {
            return $representativeExt;
        }

        try {
            $query = 'SELECT id FROM ' . IMAGES_TABLE
                . " WHERE path = '" . \pwg_db_real_escape_string($filePath) . "' AND " . MediaTypeRegistry::sqlVideosClause() . ';';
            $result = \pwg_query($query);
            $row = \pwg_db_fetch_assoc($result);
            if (is_array($row) && isset($row['id']) && is_numeric($row['id'])) {
                $value = is_string($representativeExt) && $representativeExt !== ''
                    ? "'" . \pwg_db_real_escape_string($representativeExt) . "'"
                    : 'NULL';
                \pwg_query('UPDATE ' . IMAGES_TABLE . ' SET representative_ext = ' . $value . ' WHERE id = ' . (int) $row['id'] . ';');
            }
        } catch (Throwable $e) {
            self::logError('[vjs_upload_file] ' . $e->getMessage());
        }

        return $representativeExt;
    }

    /**
     * Refreshes metadata, poster, and thumbnails after a video is uploaded or replaced.
     * Respects $conf['enable_synchronization'] (SEC-MISSED-004), cleans stale artifacts,
     * resets stale GPS/date_creation (BUG-MEDIA-029), preserves working on-disk posters if
     * FFmpeg fails, and isolates all exceptions so Piwigo's upload/JSON API never breaks.
     *
     * @param array<string, mixed> $conf
     */
    public static function syncUploadedElement(mixed $imageInfos, array $conf, string $tablePrefix): void
    {
        if (empty($conf['enable_synchronization'])) {
            return;
        }

        if (!is_array($imageInfos) || !isset($imageInfos['id']) || !is_numeric($imageInfos['id'])) {
            return;
        }
        $imageId = (int) $imageInfos['id'];
        if ($imageId <= 0) {
            return;
        }

        try {
            $query = 'SELECT id, file, path, representative_ext'
                . ' FROM ' . IMAGES_TABLE
                . ' WHERE id = ' . $imageId . ' AND ' . MediaTypeRegistry::sqlVideosClause() . ';';
            $result = \pwg_query($query);
            $row = \pwg_db_fetch_assoc($result);
            if (!is_array($row)) {
                return;
            }

            (new ArtifactCleaner())->deleteForElements([$imageId], $conf, $tablePrefix);

            // Reset stale replacement metadata (GPS & date_creation) without wiping an existing valid poster (BUG-MEDIA-029)
            $clearRepExt = false;
            $existingRepExt = isset($row['representative_ext']) && is_string($row['representative_ext'])
                ? trim($row['representative_ext'])
                : '';
            if ($existingRepExt !== '') {
                $vidPath = isset($row['path']) && is_string($row['path']) ? $row['path'] : '';
                $baseName = $vidPath !== '' ? pathinfo($vidPath, PATHINFO_FILENAME) : '';
                $expectedPoster = $vidPath !== '' && $baseName !== ''
                    ? dirname($vidPath) . '/pwg_representative/' . $baseName . '.' . $existingRepExt
                    : '';
                if ($expectedPoster === '' || !is_file($expectedPoster) || is_link($expectedPoster)) {
                    $clearRepExt = true;
                }
            }

            $resetSql = 'UPDATE ' . IMAGES_TABLE
                . ' SET `latitude` = NULL, `longitude` = NULL, `date_creation` = NULL'
                . ($clearRepExt ? ', `representative_ext` = NULL' : '')
                . ' WHERE `id` = ' . $imageId . ';';
            \pwg_query($resetSql);

            $baseOpts = SyncOptions::fromConfig($conf['vjs_sync'] ?? [], true);
            $uploadOpts = new SyncOptions(
                metadata: true,
                representative: true,
                poster: true,
                postersec: $baseOpts->postersec,
                output: $baseOpts->output,
                posteroverlay: $baseOpts->posteroverlay,
                posteroverwrite: true,
                thumb: $baseOpts->thumb,
                thumbsec: $baseOpts->thumbsec,
                thumbsize: $baseOpts->thumbsize,
                thumbWidth: $baseOpts->thumbWidth,
                thumbHeight: $baseOpts->thumbHeight,
                thumboverwrite: true,
                simulate: false,
                catId: 0,
                subcatsIncluded: false,
            );

            $syncQuery = 'SELECT id, file, path, representative_ext FROM ' . IMAGES_TABLE . ' WHERE id = ' . $imageId . ';';
            $syncResult = self::runQuery($syncQuery, $uploadOpts, $conf, $tablePrefix);

            foreach (array_merge($syncResult['errors'], $syncResult['warnings']) as $message) {
                self::logWarn('[vjs_end_add_uploaded_file] #' . $imageId . ' ' . $message);
            }
        } catch (Throwable $e) {
            self::logError('[vjs_end_add_uploaded_file] #' . $imageId . ' ' . $e->getMessage());
        }
    }

    /**
     * Persists canonical VideoMetadata to `images`, sanitized Piwigo tags, and JSON `image_videojs`.
     *
     * @param array<string, mixed> $conf
     */
    private function persistMetadata(
        int $imageId,
        VideoMetadata $metadata,
        array $conf,
        string $tablePrefix,
    ): void {
        $allowHtml = !empty($conf['allow_html_in_metadata']);
        $columns = $metadata->toPiwigoColumns($allowHtml);

        $directFields = ['filesize', 'width', 'height', 'latitude', 'longitude', 'date_creation', 'rotation'];
        $set = self::formatDbSet($directFields, $columns);

        foreach (['author', 'name', 'comment'] as $textField) {
            if (isset($columns[$textField]) && is_string($columns[$textField]) && $columns[$textField] !== '') {
                $textEsc = \pwg_db_real_escape_string($columns[$textField]);
                $set .= ($set !== '' ? ', ' : '')
                    . '`' . $textField . '`=IF(`' . $textField . '` IS NULL OR `' . $textField . "`='', '"
                    . $textEsc . "', `" . $textField . '`)';
            }
        }

        $updateQuery = 'UPDATE ' . IMAGES_TABLE . ' SET ' . $set . ($set !== '' ? ', ' : '')
            . '`date_metadata_update`=CURDATE() WHERE `id`=' . $imageId . ';';
        \pwg_query($updateQuery);

        if ($metadata->tags !== []) {
            self::syncMetadataTags(implode(',', $metadata->tags), $imageId);
        }

        $sqlMetadata = \pwg_db_real_escape_string(MetadataCodec::encode($metadata->toJsonPayload($allowHtml)));
        $vjsQuery = 'INSERT INTO ' . $tablePrefix . 'image_videojs (`metadata`, `date_metadata_update`, `id`)'
            . " VALUES ('" . $sqlMetadata . "', CURDATE(), " . $imageId . ')'
            . " ON DUPLICATE KEY UPDATE `metadata`='" . $sqlMetadata . "', `date_metadata_update`=CURDATE();";
        \pwg_query($vjsQuery);
    }

    private function resolveTablePrefix(): string
    {
        if ($this->tablePrefix !== null) {
            return $this->tablePrefix;
        }
        return isset($GLOBALS['prefixeTable']) && is_string($GLOBALS['prefixeTable'])
            ? $GLOBALS['prefixeTable']
            : '';
    }

    /**
     * @param list<string>               $errors
     * @param list<string>               $warnings
     * @param list<string>               $infos
     * @param list<array<string, mixed>> $syncInfos
     * @param list<VideoSyncResult>      $results
     * @return array{
     *   errors: list<string>,
     *   warnings: list<string>,
     *   infos: list<string>,
     *   sync_infos: list<array<string, mixed>>,
     *   results: list<VideoSyncResult>,
     *   videos: int,
     *   metadata: int,
     *   posters: int,
     *   thumbs: int,
     *   summary: array{
     *     NB_ELEMENTS_POSTER: int,
     *     NB_ELEMENTS_THUMB: int,
     *     NB_ELEMENTS_EXIF: int,
     *     NB_ELEMENTS_CANDIDATES: int,
     *     NB_ERRORS: int,
     *     NB_WARNINGS: int
     *   }
     * }
     */
    private static function buildBatchResponse(
        array $errors,
        array $warnings,
        array $infos,
        array $syncInfos,
        array $results,
        int $videos,
        int $metadata,
        int $posters,
        int $thumbs,
    ): array {
        return [
            'errors'     => $errors,
            'warnings'   => $warnings,
            'infos'      => $infos,
            'sync_infos' => $syncInfos,
            'results'    => $results,
            'videos'     => $videos,
            'metadata'   => $metadata,
            'posters'    => $posters,
            'thumbs'     => $thumbs,
            'summary'    => [
                'NB_ELEMENTS_POSTER'     => $posters,
                'NB_ELEMENTS_THUMB'      => $thumbs,
                'NB_ELEMENTS_EXIF'       => $metadata,
                'NB_ELEMENTS_CANDIDATES' => $videos,
                'NB_ERRORS'              => count($errors),
                'NB_WARNINGS'            => count($warnings),
            ],
        ];
    }

    private static function t(string $key): string
    {
        return function_exists('l10n') ? \l10n($key) : $key;
    }

    private static function logDebug(string $message): void
    {
        if (isset($GLOBALS['logger']) && is_object($GLOBALS['logger']) && method_exists($GLOBALS['logger'], 'debug')) {
            $GLOBALS['logger']->debug($message);
        }
    }

    private static function logWarn(string $message): void
    {
        if (isset($GLOBALS['logger']) && is_object($GLOBALS['logger']) && method_exists($GLOBALS['logger'], 'warn')) {
            $GLOBALS['logger']->warn($message);
        }
    }

    private static function logError(string $message): void
    {
        if (isset($GLOBALS['logger']) && is_object($GLOBALS['logger']) && method_exists($GLOBALS['logger'], 'error')) {
            $GLOBALS['logger']->error($message);
        }
    }
}
