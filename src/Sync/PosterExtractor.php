<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Sync;

use GdImage;
use PiwigoVideoJs\Config\SyncOptions;
use PiwigoVideoJs\Security\ProcessRunner;
use Throwable;

/**
 * Handles atomic FFmpeg poster extraction, inode-safe manual poster adoption,
 * representative directory provisioning, and memory-safe GD film-frame overlays.
 */
final class PosterExtractor
{
    public const MAX_FRAME_DIMENSION = 8192;
    public const MAX_FRAME_PIXELS = 33_554_432; // 32 MiPx (covers up to 8K UHD, rejects decompression bombs)

    /** @var list<string> */
    public const ALLOWED_POSTER_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif'];

    /**
     * Case-insensitive filesystem-safe test: returns true if two paths point to the same inode/file.
     */
    public static function isSameFile(string $pathA, string $pathB): bool
    {
        $statA = @stat($pathA);
        $statB = @stat($pathB);
        if (is_array($statA) && is_array($statB)) {
            if ($statA['ino'] !== 0 && $statB['ino'] !== 0) {
                return $statA['dev'] === $statB['dev'] && $statA['ino'] === $statB['ino'];
            }
        }

        $inoA = @fileinode($pathA);
        $inoB = @fileinode($pathB);
        if (is_int($inoA) && is_int($inoB) && $inoA !== 0 && $inoB !== 0) {
            $devA = is_array($statA) ? $statA['dev'] : null;
            $devB = is_array($statB) ? $statB['dev'] : null;
            if ($devA === $devB) {
                return $inoA === $inoB;
            }
        }

        $realA = @realpath($pathA);
        $realB = @realpath($pathB);
        if ($realA === false || $realB === false) {
            return false;
        }

        return DIRECTORY_SEPARATOR === '\\'
            ? strcasecmp($realA, $realB) === 0
            : $realA === $realB;
    }

    /**
     * Ensures pwg_representative/ exists (with index.php guard) only when $simulate is false,
     * and strictly refuses symlinked directories.
     */
    public static function ensureRepresentativeDir(string $outputDir, bool $simulate): bool
    {
        $trimmed = rtrim($outputDir, "/\\");
        if ($trimmed === '' || is_link($trimmed)) {
            return false;
        }
        if (is_dir($outputDir)) {
            return is_writable($outputDir);
        }
        if ($simulate) {
            return is_writable(dirname($trimmed));
        }
        if (!@mkdir($outputDir, 0755, true) && !is_dir($outputDir)) {
            return false;
        }
        $guard = $trimmed . DIRECTORY_SEPARATOR . 'index.php';
        if (!file_exists($guard) && !is_link($guard)) {
            @file_put_contents($guard, "<?php\n// Silence is golden.\n");
        }
        return is_writable($outputDir);
    }

    /**
     * Draws a filled rectangle with rounded corners on a GD image.
     */
    public static function drawFilledRoundRectangle(
        GdImage $img,
        float|int $x1,
        float|int $y1,
        float|int $x2,
        float|int $y2,
        int $color,
        float|int $radius,
    ): void {
        $ix1 = (int) round((float) $x1);
        $iy1 = (int) round((float) $y1);
        $ix2 = (int) round((float) $x2);
        $iy2 = (int) round((float) $y2);
        if ($ix2 < $ix1 || $iy2 < $iy1) {
            return;
        }

        $r = max(0, (int) floor((float) $radius));
        $maxR = (int) floor(min($ix2 - $ix1, $iy2 - $iy1) / 2);
        $r = min($r, $maxR);

        imagefilledrectangle($img, $ix1 + $r, $iy1, $ix2 - $r, $iy2, $color);

        if ($r > 0) {
            imagefilledrectangle($img, $ix1, $iy1 + $r, $ix2, $iy2 - $r, $color);
            $d = $r * 2;
            imagefilledellipse($img, $ix1 + $r, $iy1 + $r, $d, $d, $color);
            imagefilledellipse($img, $ix2 - $r, $iy1 + $r, $d, $d, $color);
            imagefilledellipse($img, $ix1 + $r, $iy2 - $r, $d, $d, $color);
            imagefilledellipse($img, $ix2 - $r, $iy2 - $r, $d, $d, $color);
        }
    }

    /**
     * Adds a film-strip movie frame overlay around an image using GD.
     * Guards against missing GD codecs, corrupt images, decompression memory bombs,
     * symlinks, preserves PNG alpha transparency, releases all GD buffers in finally,
     * and returns strict bool.
     */
    public static function applyFilmFrameOverlay(string $src, ?string $dest = null): bool
    {
        if ($src === '') {
            return false;
        }
        if ($dest === null || $dest === '') {
            $dest = $src;
        }

        // Refuse missing/unreadable sources and symlinks (SEC-EXEC-010)
        if (is_link($src) || is_link($dest) || !is_file($src) || !is_readable($src)) {
            return false;
        }

        // Verify required core GD functions are present
        if (
            !function_exists('imagecreatetruecolor')
            || !function_exists('imagecopy')
            || !function_exists('imagefilledrectangle')
            || !function_exists('getimagesize')
        ) {
            return false;
        }

        $srcExt = self::lowercaseExtension($src);
        $destExt = self::lowercaseExtension($dest);

        if (!self::hasCodec($srcExt, true) || !self::hasCodec($destExt, false)) {
            return false;
        }

        // Pre-decode dimension & memory-bomb guard before allocating pixel buffers
        $imgInfo = @getimagesize($src);
        if (!is_array($imgInfo)) {
            return false;
        }
        $probeW = (int) $imgInfo[0];
        $probeH = (int) $imgInfo[1];
        if (
            $probeW <= 0
            || $probeH <= 0
            || $probeW > self::MAX_FRAME_DIMENSION
            || $probeH > self::MAX_FRAME_DIMENSION
            || ($probeW * $probeH) > self::MAX_FRAME_PIXELS
        ) {
            return false;
        }

        $srcImage = null;
        $imgBand = null;

        try {
            $loaded = self::loadGdImage($src, $srcExt);
            if (!$loaded instanceof GdImage) {
                return false;
            }
            $srcImage = $loaded;

            $srcWidth = imagesx($srcImage);
            $srcHeight = imagesy($srcImage);
            if (
                $srcWidth > self::MAX_FRAME_DIMENSION
                || $srcHeight > self::MAX_FRAME_DIMENSION
                || ($srcWidth * $srcHeight) > self::MAX_FRAME_PIXELS
            ) {
                return false;
            }

            // Geometry scaled safely by min dimension to prevent ultra-wide overlap & tiny negative coords (BUG-MEDIA-045)
            $const = max(1, (int) round(min($srcWidth, $srcHeight) * 0.04));
            $bandRadius = (int) floor($const / 8);
            $bandWidth = $srcWidth + 6 * $const;
            $bandHeight = $srcHeight + 3 * $const;

            if (
                $bandWidth > (self::MAX_FRAME_DIMENSION + 1024)
                || $bandHeight > (self::MAX_FRAME_DIMENSION + 1024)
                || ($bandWidth * $bandHeight) > self::MAX_FRAME_PIXELS
            ) {
                return false;
            }

            $created = @imagecreatetruecolor($bandWidth, $bandHeight);
            if (!$created instanceof GdImage) {
                return false;
            }
            $imgBand = $created;

            $isPngDest = ($destExt === 'png');
            if ($isPngDest) {
                imagealphablending($imgBand, false);
                imagesavealpha($imgBand, true);
                $black = imagecolorallocatealpha($imgBand, 0, 0, 0, 0);
                $white = imagecolorallocatealpha($imgBand, 245, 245, 245, 0);
            } else {
                $black = imagecolorallocate($imgBand, 0, 0, 0);
                $white = imagecolorallocate($imgBand, 245, 245, 245);
            }

            if ($black === false || $white === false) {
                return false;
            }

            imagefilledrectangle($imgBand, 0, 0, $bandWidth - 1, $bandHeight - 1, $black);

            // Sprocket holes with guaranteed spacing and single center-row draw
            $yStart = (int) floor($bandHeight / 2);
            $aug = max((int) floor($yStart / 5) + 1, (int) ceil($const * 1.5));
            $leftX1 = (int) round(0.75 * $const);
            $leftX2 = max($leftX1, (int) round(2.25 * $const) - 1);
            $rightX1 = $srcWidth + (int) round(3.75 * $const);
            $rightX2 = max($rightX1, $srcWidth + (int) round(5.25 * $const) - 1);
            $halfH = (int) floor($const / 2);

            for ($i = 0; $yStart + $i * $aug < $bandHeight; ++$i) {
                $yPos = $yStart + $i * $aug;
                self::drawFilledRoundRectangle($imgBand, $leftX1, $yPos - $halfH, $leftX2, $yPos + $halfH, $white, $bandRadius);
                self::drawFilledRoundRectangle($imgBand, $rightX1, $yPos - $halfH, $rightX2, $yPos + $halfH, $white, $bandRadius);

                if ($i > 0) {
                    $yNeg = $yStart - $i * $aug;
                    if ($yNeg + $halfH >= 0) {
                        self::drawFilledRoundRectangle($imgBand, $leftX1, $yNeg - $halfH, $leftX2, $yNeg + $halfH, $white, $bandRadius);
                        self::drawFilledRoundRectangle($imgBand, $rightX1, $yNeg - $halfH, $rightX2, $yNeg + $halfH, $white, $bandRadius);
                    }
                }
            }

            // Copy source frame onto band (imagealphablending=false for PNG preserves alpha pixels verbatim)
            $destX = 3 * $const;
            $destY = (int) floor(1.5 * $const);
            imagecopy($imgBand, $srcImage, $destX, $destY, 0, 0, $srcWidth, $srcHeight);

            // Release source buffer early before encoding output to reduce peak RAM
            imagedestroy($srcImage);
            $srcImage = null;

            return self::saveGdImage($imgBand, $dest, $destExt);
        } finally {
            if ($srcImage instanceof GdImage) {
                imagedestroy($srcImage);
            }
            if ($imgBand instanceof GdImage) {
                imagedestroy($imgBand);
            }
        }
    }

    /**
     * Adopts an existing manual poster in pwg_representative/ safely.
     * Protects against case-insensitive FS self-deletion (BUG-MEDIA-002), enforces simulate=true purity
     * (BUG-MEDIA-003), stops on deterministic first match to prevent multi-extension ping-pong
     * (ARCH-MISSED-001), uses $row['representative_ext'] directly (BUG-MEDIA-031), and invalidates
     * Piwigo derivatives on adoption.
     *
     * @param array<string, mixed> $row
     * @return array{adopted: bool, path: ?string, ext: ?string}
     */
    public function adoptExisting(array $row, string $outputDir, string $baseName, bool $simulate): array
    {
        if ($baseName === '') {
            return ['adopted' => false, 'path' => null, 'ext' => null];
        }

        $trimmedDir = rtrim($outputDir, "/\\");
        if ($trimmedDir === '' || is_link($trimmedDir) || !is_dir($trimmedDir)) {
            return ['adopted' => false, 'path' => null, 'ext' => null];
        }
        $normalizedDir = $trimmedDir . '/';

        $currentExt = isset($row['representative_ext']) && is_string($row['representative_ext'])
            ? strtolower(trim($row['representative_ext']))
            : '';

        foreach (self::ALLOWED_POSTER_EXTENSIONS as $ext) {
            $lcFile = $normalizedDir . $baseName . '.' . $ext;
            $ucFile = $normalizedDir . $baseName . '.' . strtoupper($ext);
            $hasLc = is_file($lcFile) && !is_link($lcFile);
            $hasUc = is_file($ucFile) && !is_link($ucFile);

            if (!$hasLc && !$hasUc) {
                continue;
            }

            // Case-insensitive FS / same-inode guard: NEVER unlink() $ucFile when it refers to the same inode as $lcFile!
            $sameFile = $hasLc && $hasUc && self::isSameFile($lcFile, $ucFile);

            if ($hasUc && !$sameFile && !$simulate) {
                if ($hasLc) {
                    @unlink($ucFile);
                } else {
                    @rename($ucFile, $lcFile);
                    $hasLc = is_file($lcFile) && !is_link($lcFile);
                }
            } elseif ($sameFile && !$simulate) {
                // On single-entry case-insensitive FS (Windows/macOS/SMB), normalize casing via two-step rename
                $statUc = @stat($ucFile);
                $realUc = @realpath($ucFile);
                if (
                    is_array($statUc)
                    && $statUc['nlink'] === 1
                    && $realUc !== false
                    && basename($realUc) !== $baseName . '.' . $ext
                ) {
                    $tmpCase = $normalizedDir . '.' . $baseName . '.vjs.tmp.' . (int) getmypid() . '.' . $ext;
                    if (!is_link($tmpCase) && @rename($ucFile, $tmpCase)) {
                        @rename($tmpCase, $lcFile);
                    }
                }
            }

            $finalPath = $hasLc ? $lcFile : $ucFile;
            if ($currentExt === $ext) {
                // Already aligned — return immediately to prevent multi-extension ping-pong (ARCH-MISSED-001)
                return ['adopted' => false, 'path' => $finalPath, 'ext' => $ext];
            }

            if (!$simulate) {
                $imageId = isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : 0;
                $extEsc = \pwg_db_real_escape_string($ext);
                \pwg_query('UPDATE ' . IMAGES_TABLE . " SET `representative_ext`='" . $extEsc . "' WHERE `id`=" . $imageId . ';');
                self::invalidateDerivatives($row, $currentExt, $ext);
            }

            return ['adopted' => true, 'path' => $finalPath, 'ext' => $ext];
        }

        return ['adopted' => false, 'path' => null, 'ext' => null];
    }

    /**
     * Stages a poster frame into a sibling temp file (`*.vjs.tmp.<pid>.*`) and optionally applies
     * the GD film-frame overlay BEFORE exposing the file via atomic rename().
     * On any failure, cleans up the staged temp file immediately and returns ok=false.
     *
     * @return array{
     *   ok: bool,
     *   tmpPath: ?string,
     *   targetPath: ?string,
     *   ext: string,
     *   seekSeconds: float,
     *   warnings: list<string>,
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
        $warnings = [];
        $errors = [];
        $outputExt = $options->output;

        if ($baseName === '') {
            $errors[] = self::t('VIDEO') . ' ' . $videoPath . ' — ' . self::t('FILE_NOT_READABLE');
            return [
                'ok' => false,
                'tmpPath' => null,
                'targetPath' => null,
                'ext' => $outputExt,
                'seekSeconds' => 0.0,
                'warnings' => $warnings,
                'errors' => $errors,
            ];
        }

        $trimmedDir = rtrim($outputDir, "/\\");
        $normalizedDir = $trimmedDir . '/';
        $targetPath = $normalizedDir . $baseName . '.' . $outputExt;

        // Refuse symlinked output directory or symlinked target file (SEC-EXEC-010)
        if ($trimmedDir === '' || is_link($trimmedDir) || is_link($targetPath)) {
            $errors[] = self::t('VIDEO') . ' ' . $videoPath . ' — ' . self::t('POSTER_ERROR');
            return [
                'ok' => false,
                'tmpPath' => null,
                'targetPath' => $targetPath,
                'ext' => $outputExt,
                'seekSeconds' => 0.0,
                'warnings' => $warnings,
                'errors' => $errors,
            ];
        }

        if (!self::ensureRepresentativeDir($normalizedDir, false)) {
            $errors[] = self::t('VIDEO') . ' ' . $videoPath . ' — ' . self::t('DIR_NOT_WRITABLE');
            return [
                'ok' => false,
                'tmpPath' => null,
                'targetPath' => $targetPath,
                'ext' => $outputExt,
                'seekSeconds' => 0.0,
                'warnings' => $warnings,
                'errors' => $errors,
            ];
        }

        // Strict >= 0.0 allows postersec=0 (ARCH-MISSED-003); >= duration prevents EOF seek (BUG-MEDIA-040)
        $posterSec = max(0.0, $options->postersec);
        if ($posterSec >= $durationSeconds && $durationSeconds > 0.0) {
            $shortMsg = self::t('VIDEO') . ' ' . $videoPath . ' — ' . self::t('SYNC_DURATION_SHORT');
            $warnings[] = $shortMsg;
            $posterSec = round($durationSeconds / 2.0, 3, PHP_ROUND_HALF_DOWN);
            self::logDebug($shortMsg);
        }

        $tmpOut = $normalizedDir . '.' . $baseName . '.vjs.tmp.' . (int) getmypid() . '.' . bin2hex(random_bytes(4)) . '.' . $outputExt;

        try {
            $extractRes = ProcessRunner::extractFrameWithFfmpeg(
                $ffmpegBin,
                $videoPath,
                $tmpOut,
                $posterSec,
                $outputExt,
                null,
                true
            );

            $tmpSize = is_file($tmpOut) ? @filesize($tmpOut) : false;
            if (!$extractRes->succeeded() || $tmpSize === false || $tmpSize === 0) {
                self::unlinkTempQuietly($tmpOut);
                $errMsg = self::t('VIDEO') . ' ' . $videoPath . ' — ' . self::t('POSTER_ERROR');
                $errors[] = $errMsg;
                self::logDebug($errMsg);
                return [
                    'ok' => false,
                    'tmpPath' => null,
                    'targetPath' => $targetPath,
                    'ext' => $outputExt,
                    'seekSeconds' => $posterSec,
                    'warnings' => $warnings,
                    'errors' => $errors,
                ];
            }

            if ($options->posteroverlay) {
                $overlayOk = self::applyFilmFrameOverlay($tmpOut, $tmpOut);
                if (!$overlayOk) {
                    self::unlinkTempQuietly($tmpOut);
                    $errors[] = self::t('VIDEO') . ' ' . $videoPath . ' — ' . self::t('POSTER_ERROR');
                    self::logDebug(self::t('VIDEO') . ' ' . $videoPath . ' — Poster overlay failed');
                    return [
                        'ok' => false,
                        'tmpPath' => null,
                        'targetPath' => $targetPath,
                        'ext' => $outputExt,
                        'seekSeconds' => $posterSec,
                        'warnings' => $warnings,
                        'errors' => $errors,
                    ];
                }
            }

            return [
                'ok' => true,
                'tmpPath' => $tmpOut,
                'targetPath' => $targetPath,
                'ext' => $outputExt,
                'seekSeconds' => $posterSec,
                'warnings' => $warnings,
                'errors' => $errors,
            ];
        } catch (Throwable $e) {
            self::unlinkTempQuietly($tmpOut);
            throw $e;
        }
    }

    /**
     * Atomically commits a staged temp poster to its final path via rename() and removes
     * stale alternate-extension posters (refusing symlinks and self-deletion).
     */
    public function commitStaged(
        string $tmpPath,
        string $targetPath,
        string $outputDir,
        string $baseName,
        string $outputExt,
    ): bool {
        if ($tmpPath === '' || $targetPath === '' || !is_file($tmpPath) || is_link($tmpPath) || is_link($targetPath)) {
            self::unlinkTempQuietly($tmpPath);
            return false;
        }

        if (!@rename($tmpPath, $targetPath)) {
            self::unlinkTempQuietly($tmpPath);
            return false;
        }

        $normalizedDir = rtrim($outputDir, "/\\") . '/';
        foreach (self::ALLOWED_POSTER_EXTENSIONS as $ext) {
            if ($ext === $outputExt) {
                continue;
            }
            foreach ([$ext, strtoupper($ext)] as $variant) {
                $stale = $normalizedDir . $baseName . '.' . $variant;
                if (is_file($stale) && !is_link($stale) && !self::isSameFile($stale, $targetPath)) {
                    @unlink($stale);
                }
            }
        }

        return true;
    }

    /**
     * One-shot atomic poster extraction: stage to sibling temp -> optional GD film-frame overlay
     * -> atomic rename -> stale alt-ext cleanup, with guaranteed tmp removal in finally.
     *
     * @return array{
     *   ok: bool,
     *   path: ?string,
     *   ext: string,
     *   seekSeconds: float,
     *   warnings: list<string>,
     *   errors: list<string>
     * }
     */
    public function extractAtomic(
        string $ffmpegBin,
        string $videoPath,
        string $outputDir,
        string $baseName,
        float $durationSeconds,
        SyncOptions $options,
    ): array {
        $staged = $this->stageToTemp($ffmpegBin, $videoPath, $outputDir, $baseName, $durationSeconds, $options);
        if (!$staged['ok'] || $staged['tmpPath'] === null || $staged['targetPath'] === null) {
            return [
                'ok' => false,
                'path' => null,
                'ext' => $staged['ext'],
                'seekSeconds' => $staged['seekSeconds'],
                'warnings' => $staged['warnings'],
                'errors' => $staged['errors'],
            ];
        }

        $tmpPath = $staged['tmpPath'];
        $targetPath = $staged['targetPath'];
        $errors = $staged['errors'];

        try {
            $committed = $this->commitStaged($tmpPath, $targetPath, $outputDir, $baseName, $staged['ext']);
            if (!$committed) {
                $errors[] = self::t('VIDEO') . ' ' . $videoPath . ' — ' . self::t('POSTER_ERROR');
                return [
                    'ok' => false,
                    'path' => null,
                    'ext' => $staged['ext'],
                    'seekSeconds' => $staged['seekSeconds'],
                    'warnings' => $staged['warnings'],
                    'errors' => $errors,
                ];
            }

            return [
                'ok' => true,
                'path' => $targetPath,
                'ext' => $staged['ext'],
                'seekSeconds' => $staged['seekSeconds'],
                'warnings' => $staged['warnings'],
                'errors' => $errors,
            ];
        } finally {
            self::unlinkTempQuietly($tmpPath);
        }
    }

    /**
     * Invalidates Piwigo derivatives for both previous and updated representative_ext values.
     *
     * @param array<string, mixed> $row
     */
    public static function invalidateDerivatives(array $row, string $previousExt, string $newExt): void
    {
        if (
            !function_exists('delete_element_derivatives')
            && defined('PHPWG_ROOT_PATH')
            && is_file(PHPWG_ROOT_PATH . 'admin/include/functions.php')
        ) {
            include_once PHPWG_ROOT_PATH . 'admin/include/functions.php';
        }

        if (function_exists('delete_element_derivatives')) {
            if ($previousExt !== '' && $previousExt !== $newExt) {
                \delete_element_derivatives($row);
            }
            $updatedRow = $row;
            $updatedRow['representative_ext'] = $newExt;
            \delete_element_derivatives($updatedRow);
        }
    }

    private static function lowercaseExtension(string $path): string
    {
        $ext = function_exists('get_extension')
            ? \get_extension($path)
            : pathinfo($path, PATHINFO_EXTENSION);
        return strtolower($ext);
    }

    private static function hasCodec(string $ext, bool $forLoad): bool
    {
        return match ($ext) {
            'jpg', 'jpeg' => function_exists($forLoad ? 'imagecreatefromjpeg' : 'imagejpeg'),
            'png'         => function_exists($forLoad ? 'imagecreatefrompng' : 'imagepng'),
            'gif'         => function_exists($forLoad ? 'imagecreatefromgif' : 'imagegif'),
            default       => false,
        };
    }

    private static function loadGdImage(string $path, string $ext): GdImage|false
    {
        return match ($ext) {
            'jpg', 'jpeg' => @imagecreatefromjpeg($path),
            'png'         => @imagecreatefrompng($path),
            'gif'         => @imagecreatefromgif($path),
            default       => false,
        };
    }

    private static function saveGdImage(GdImage $img, string $dest, string $ext): bool
    {
        if ($ext === 'jpg' || $ext === 'jpeg') {
            return (bool) @imagejpeg($img, $dest, 85);
        }
        if ($ext === 'png') {
            imagesavealpha($img, true);
            return (bool) @imagepng($img, $dest);
        }
        if ($ext === 'gif') {
            return (bool) @imagegif($img, $dest);
        }
        return false;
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

    private static function logDebug(string $message): void
    {
        if (isset($GLOBALS['logger']) && is_object($GLOBALS['logger']) && method_exists($GLOBALS['logger'], 'debug')) {
            $GLOBALS['logger']->debug($message);
        }
    }
}
