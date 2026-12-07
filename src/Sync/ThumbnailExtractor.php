<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Sync;

use DirectoryIterator;
use PiwigoVideoJs\Config\SyncOptions;
use PiwigoVideoJs\Security\ProcessRunner;
use Throwable;

/**
 * Handles bracket-safe thumbnail discovery, thumb-only pwg_representative/ provisioning,
 * simulate=true zero-FS-mutation purity, and atomic sibling-temp thumbnail generation.
 */
final class ThumbnailExtractor
{
    /**
     * Enumerates existing thumbnail files safely using DirectoryIterator (avoids glob() bracket bugs)
     * and ignores symlinks.
     *
     * @return list<string>
     */
    public static function findExisting(string $outputDir, string $baseName): array
    {
        $trimmed = rtrim($outputDir, "/\\");
        if ($baseName === '' || $trimmed === '' || !is_dir($trimmed) || is_link($trimmed)) {
            return [];
        }

        $pattern = '/^' . preg_quote($baseName, '/') . '-th_\d+(?:\.\d+)?\.(?:jpe?g|png|gif)$/i';
        $found = [];

        foreach (new DirectoryIterator($trimmed) as $entry) {
            if (!$entry->isFile() || $entry->isLink()) {
                continue;
            }
            if (preg_match($pattern, $entry->getFilename()) === 1) {
                $found[] = $trimmed . '/' . $entry->getFilename();
            }
        }

        return $found;
    }

    /**
     * Stages all thumbnails for a video into sibling temp files (`*.vjs.tmp.<pid>.*`)
     * without touching existing thumbnails. Guarantees full rollback of staged temps if
     * any frame fails to extract.
     *
     * @return array{
     *   ok: bool,
     *   skipped: bool,
     *   existing: list<string>,
     *   staged: list<array{second: int, tmp: string, target: string}>,
     *   errors: list<string>
     * }
     */
    public function stageToTemp(
        string $ffmpegBin,
        string $videoPath,
        string $outputDir,
        string $baseName,
        float $durationSeconds,
        SyncOptions $options,
    ): array {
        $errors = [];

        if ($baseName === '') {
            $errors[] = self::t('VIDEO') . ' ' . $videoPath . ' — ' . self::t('FILE_NOT_READABLE');
            return [
                'ok' => false,
                'skipped' => false,
                'existing' => [],
                'staged' => [],
                'errors' => $errors,
            ];
        }

        $trimmedDir = rtrim($outputDir, "/\\");
        $normalizedDir = $trimmedDir . '/';

        // Ensures pwg_representative/ exists even in thumb-only mode (ARCH-MISSED-002), never mutating when simulate=true
        if (!PosterExtractor::ensureRepresentativeDir($normalizedDir, $options->simulate)) {
            $errors[] = self::t('VIDEO') . ' ' . $videoPath . ' — ' . self::t('DIR_NOT_WRITABLE');
            return [
                'ok' => false,
                'skipped' => false,
                'existing' => [],
                'staged' => [],
                'errors' => $errors,
            ];
        }

        $existing = self::findExisting($normalizedDir, $baseName);
        $keepThumbs = !$options->thumboverwrite && $existing !== [];

        if ($options->simulate || $keepThumbs || $options->thumbsec < 1 || $durationSeconds <= 0.0) {
            return [
                'ok' => true,
                'skipped' => true,
                'existing' => $existing,
                'staged' => [],
                'errors' => [],
            ];
        }

        /** @var list<array{second: int, tmp: string, target: string}> $staged */
        $staged = [];
        $failed = false;

        try {
            // Strict `< $durationSeconds` avoids seeking to EOF on exact multiples (BUG-MEDIA-040)
            for ($second = 0; $second < $durationSeconds; $second += $options->thumbsec) {
                $target = $normalizedDir . $baseName . '-th_' . $second . '.' . $options->output;
                if (is_link($target)) {
                    $failed = true;
                    $errors[] = self::t('VIDEO') . ' ' . $videoPath . ' — ' . self::t('SYNC_THUMB_ERROR');
                    continue;
                }

                $tmpThumb = $normalizedDir . '.' . $baseName . '-th_' . $second
                    . '.vjs.tmp.' . (int) getmypid() . '.' . bin2hex(random_bytes(4)) . '.' . $options->output;

                $thumbRes = ProcessRunner::extractFrameWithFfmpeg(
                    $ffmpegBin,
                    $videoPath,
                    $tmpThumb,
                    (float) $second,
                    $options->output,
                    $options->thumbWidth,
                    true
                );

                $tmpSize = is_file($tmpThumb) ? @filesize($tmpThumb) : false;
                if (!$thumbRes->succeeded() || $tmpSize === false || $tmpSize === 0) {
                    self::unlinkTempQuietly($tmpThumb);
                    $failed = true;
                    $errors[] = self::t('VIDEO') . ' ' . $videoPath . ' — ' . self::t('SYNC_THUMB_ERROR');
                    continue;
                }

                $staged[] = [
                    'second' => $second,
                    'tmp' => $tmpThumb,
                    'target' => $target,
                ];
            }

            if ($failed || $staged === []) {
                self::cleanupStagedList($staged);
                return [
                    'ok' => false,
                    'skipped' => false,
                    'existing' => $existing,
                    'staged' => [],
                    'errors' => $errors,
                ];
            }

            return [
                'ok' => true,
                'skipped' => false,
                'existing' => $existing,
                'staged' => $staged,
                'errors' => [],
            ];
        } catch (Throwable $e) {
            self::cleanupStagedList($staged);
            throw $e;
        }
    }

    /**
     * Atomically renames staged thumbnail temp files into place and cleans up stale
     * pre-existing thumbnails ONLY after new thumbnails are committed.
     *
     * @param list<array{second: int, tmp: string, target: string}> $staged
     * @param list<string>                                          $existing
     * @return array{
     *   ok: bool,
     *   paths: list<string>,
     *   lines: list<string>,
     *   errors: list<string>
     * }
     */
    public function commitStaged(array $staged, array $existing, string $videoPath): array
    {
        $writtenTargets = [];
        $paths = [];
        $lines = [];
        $errors = [];
        $renameFailed = false;

        try {
            foreach ($staged as $item) {
                if (is_link($item['target']) || !@rename($item['tmp'], $item['target'])) {
                    $renameFailed = true;
                    $errors[] = self::t('VIDEO') . ' ' . $videoPath . ' — ' . self::t('SYNC_THUMB_ERROR');
                    continue;
                }
                $writtenTargets[$item['target']] = true;
                $paths[] = $item['target'];
                $lines[] = $item['second'] . ' s — ' . $item['target'];
            }

            // Clean up stale old thumbnails ONLY after new thumbnails are atomically committed
            if ($writtenTargets !== [] && !$renameFailed) {
                $newTargetPaths = array_keys($writtenTargets);
                foreach ($existing as $oldFile) {
                    if (isset($writtenTargets[$oldFile])) {
                        continue;
                    }
                    if (is_file($oldFile) && !is_link($oldFile)) {
                        $isSameAsNew = false;
                        foreach ($newTargetPaths as $newTarget) {
                            if (PosterExtractor::isSameFile($oldFile, $newTarget)) {
                                $isSameAsNew = true;
                                break;
                            }
                        }
                        if (!$isSameAsNew) {
                            @unlink($oldFile);
                        }
                    }
                }
            }

            return [
                'ok' => !$renameFailed,
                'paths' => $paths,
                'lines' => $lines,
                'errors' => $errors,
            ];
        } finally {
            self::cleanupStagedList($staged);
        }
    }

    /**
     * One-shot atomic thumbnail generation (stage -> rename -> stale cleanup) with guaranteed rollback.
     *
     * @return array{
     *   ok: bool,
     *   skipped: bool,
     *   paths: list<string>,
     *   lines: list<string>,
     *   errors: list<string>
     * }
     */
    public function generateAtomic(
        string $ffmpegBin,
        string $videoPath,
        string $outputDir,
        string $baseName,
        float $durationSeconds,
        SyncOptions $options,
    ): array {
        $staged = $this->stageToTemp($ffmpegBin, $videoPath, $outputDir, $baseName, $durationSeconds, $options);
        if (!$staged['ok'] || $staged['skipped'] || $staged['staged'] === []) {
            return [
                'ok' => $staged['ok'],
                'skipped' => $staged['skipped'],
                'paths' => [],
                'lines' => [],
                'errors' => $staged['errors'],
            ];
        }

        $commit = $this->commitStaged($staged['staged'], $staged['existing'], $videoPath);
        return [
            'ok' => $commit['ok'],
            'skipped' => false,
            'paths' => $commit['paths'],
            'lines' => $commit['lines'],
            'errors' => array_values(array_merge($staged['errors'], $commit['errors'])),
        ];
    }

    /**
     * @param list<array{second: int, tmp: string, target: string}> $staged
     */
    private static function cleanupStagedList(array $staged): void
    {
        foreach ($staged as $item) {
            self::unlinkTempQuietly($item['tmp']);
        }
    }

    private static function unlinkTempQuietly(string $path): void
    {
        if ($path !== '' && is_file($path) && !is_link($path)) {
            @unlink($path);
        }
    }

    private static function t(string $key): string
    {
        return function_exists('l10n') ? \l10n($key) : $key;
    }
}
