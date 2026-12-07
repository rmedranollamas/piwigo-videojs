<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Admin;

use DirectoryIterator;
use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Security\MetadataCodec;

/**
 * Encapsulates single-video admin photo edit operations: strict image_id parsing,
 * case-insensitive deduplicated extra source/poster/thumbnail/subtitle discovery,
 * strict 90-degree CCW rotation handling, safe metadata decoding, and message escaping.
 */
final class PhotoEditController
{
    /** @var list<int> */
    private const ALLOWED_ROTATION_ANGLES = [0, 90, 180, 270];

    /** @var list<string> */
    private const POSTER_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif'];

    /**
     * Strictly parses a positive integer image_id from a GET parameter map.
     *
     * @param array<string, mixed> $get
     */
    public static function parseImageId(array $get): ?int
    {
        if (!isset($get['image_id']) || (!is_int($get['image_id']) && !is_string($get['image_id']))) {
            return null;
        }

        $raw = (string) $get['image_id'];
        $patternId = defined('PATTERN_ID') ? (string) PATTERN_ID : '/^\d+$/';
        if (preg_match($patternId, $raw) !== 1 || preg_match('/^\d+$/', $raw) !== 1) {
            return null;
        }

        $id = (int) $raw;

        return $id > 0 ? $id : null;
    }

    /**
     * Adds the VideoJS tab to Piwigo's photo edit tabsheet when the target image is a video,
     * replacing Piwigo's photo-only Rotate and Center of Interest tabs.
     *
     * @param array<string, mixed> $sheets
     * @param array<string, mixed> $get
     * @return array<string, mixed>
     */
    public static function addPhotoTab(array $sheets, string $id, array $get, string $pluginDir): array
    {
        if ($id !== 'photo') {
            return $sheets;
        }

        $imageId = self::parseImageId($get);
        if ($imageId === null) {
            return $sheets;
        }

        $query = 'SELECT id FROM ' . IMAGES_TABLE . ' WHERE ' . MediaTypeRegistry::sqlVideosClause() . ' AND id = ' . $imageId . ';';
        $result = \pwg_query($query);
        if (\pwg_db_num_rows($result) === 0) {
            return $sheets;
        }

        $rootUrl = function_exists('get_root_url') ? \get_root_url() : './';
        $sheets['videojs'] = [
            'caption' => 'VideoJS',
            'url'     => $rootUrl . 'admin.php?page=plugin&amp;section=' . rawurlencode($pluginDir . '/admin/admin_photo.php') . '&amp;image_id=' . $imageId,
        ];

        // Replace photo-only tabs while leaving third-party tabs (e.g. Photo Update) intact
        unset($sheets['coi'], $sheets['rotate']);

        return $sheets;
    }

    /**
     * Discovers the primary video path plus any alternate video sources in pwg_representative/,
     * deduplicating across case-insensitive filesystems and symlinks via canonical realpath/lowercase.
     *
     * @return list<string>
     */
    public static function findExtraSources(string $videoPath): array
    {
        if ($videoPath === '') {
            return [];
        }

        $sources = [];
        $seen = [];

        $primaryReal = @realpath($videoPath);
        $primaryKey = strtolower($primaryReal !== false ? $primaryReal : $videoPath);
        $seen[$primaryKey] = true;
        $sources[] = self::embellish($videoPath);

        $outputDir = dirname($videoPath) . '/pwg_representative/';
        $baseName = pathinfo($videoPath, PATHINFO_FILENAME);
        $allowedExts = MediaTypeRegistry::extraSourceExtensions();

        if ($baseName === '' || !is_dir($outputDir)) {
            return $sources;
        }

        $matches = [];
        foreach (new DirectoryIterator($outputDir) as $entry) {
            if (!$entry->isFile()) {
                continue;
            }
            $ext = $entry->getExtension();
            $extLc = strtolower($ext);
            $stem = $ext !== '' ? $entry->getBasename('.' . $ext) : $entry->getFilename();
            if ($stem === $baseName && in_array($extLc, $allowedExts, true)) {
                $matches[] = $entry->getFilename();
            }
        }

        usort($matches, static function (string $a, string $b) use ($outputDir): int {
            $ci = strcasecmp($a, $b);
            if ($ci !== 0) {
                return $ci;
            }
            $aLink = is_link($outputDir . $a) ? 1 : 0;
            $bLink = is_link($outputDir . $b) ? 1 : 0;
            if ($aLink !== $bLink) {
                return $aLink <=> $bLink;
            }

            return strcmp($b, $a);
        });
        foreach ($matches as $extraFile) {
            $fullPath = $outputDir . $extraFile;
            $real = @realpath($fullPath);
            $dedupKey = strtolower($real !== false ? $real : $fullPath);
            if (!isset($seen[$dedupKey])) {
                $seen[$dedupKey] = true;
                $sources[] = self::embellish($fullPath);
            }
        }

        return $sources;
    }

    /**
     * Detects an existing representative poster in pwg_representative/ (both lowercase and uppercase extensions).
     */
    public static function findPoster(string $videoPath): string
    {
        if ($videoPath === '') {
            return '';
        }

        $outputDir = dirname($videoPath) . '/pwg_representative/';
        $baseName = pathinfo($videoPath, PATHINFO_FILENAME);
        if ($baseName === '' || !is_dir($outputDir)) {
            return '';
        }

        foreach (self::POSTER_EXTENSIONS as $ext) {
            $lower = $outputDir . $baseName . '.' . strtolower($ext);
            if (is_file($lower)) {
                return self::embellish($lower);
            }

            $upper = $outputDir . $baseName . '.' . strtoupper($ext);
            if (is_file($upper)) {
                return self::embellish($upper);
            }
        }

        return '';
    }

    /**
     * Discovers and numerically sorts storyboard thumbnails via DirectoryIterator + preg_quote + usort,
     * avoiding glob() bracket bugs and PHP 8 array_multisort ValueError (BUG-ADMIN-005).
     *
     * @return list<array{second: int|float, source: string}>
     */
    public static function findThumbnails(string $videoPath): array
    {
        if ($videoPath === '') {
            return [];
        }

        $outputDir = rtrim(dirname($videoPath) . '/pwg_representative', "/\\");
        $baseName = pathinfo($videoPath, PATHINFO_FILENAME);
        if ($baseName === '' || !is_dir($outputDir)) {
            return [];
        }

        $regex = '/^' . preg_quote($baseName, '/') . '-th_(\d+(?:\.\d+)?)\.(?:jpe?g|png)$/i';
        $thumbnails = [];

        foreach (new DirectoryIterator($outputDir) as $entry) {
            if (!$entry->isFile()) {
                continue;
            }
            if (preg_match($regex, $entry->getFilename(), $m) === 1) {
                $sec = str_contains($m[1], '.') ? (float) $m[1] : (int) $m[1];
                $thumbnails[] = [
                    'second' => $sec,
                    'source' => self::embellish($outputDir . '/' . $entry->getFilename()),
                ];
            }
        }

        usort($thumbnails, static function (array $a, array $b): int {
            $cmp = ((float) $a['second']) <=> ((float) $b['second']);

            return $cmp !== 0 ? $cmp : strcmp($a['source'], $b['source']);
        });

        return $thumbnails;
    }

    /**
     * Discovers a matching WebVTT subtitle file (.vtt or .VTT) in pwg_representative/.
     */
    public static function findSubtitle(string $videoPath, string $rootUrl = ''): ?string
    {
        if ($videoPath === '') {
            return null;
        }

        $outputDir = dirname($videoPath) . '/pwg_representative/';
        $baseName = pathinfo($videoPath, PATHINFO_FILENAME);
        if ($baseName === '' || !is_dir($outputDir)) {
            return null;
        }

        foreach (['vtt', 'VTT'] as $ext) {
            $vttFile = $outputDir . $baseName . '.' . $ext;
            if (is_file($vttFile)) {
                return self::embellish($rootUrl . $vttFile);
            }
        }

        return null;
    }

    /**
     * Composes the structured media summary array assigned to admin_photo.tpl's INFOS variable.
     *
     * @return array{
     *   videoCount: int,
     *   videos: list<string>,
     *   poster: string,
     *   thumbnailCount: int,
     *   thumbnails: list<array{second: int|float, source: string}>,
     *   subtitle?: string
     * }
     */
    public static function buildMediaSummary(string $videoPath, string $rootUrl = ''): array
    {
        $sources = self::findExtraSources($videoPath);
        $thumbnails = self::findThumbnails($videoPath);

        $summary = [
            'videoCount'     => count($sources),
            'videos'         => $sources,
            'poster'         => self::findPoster($videoPath),
            'thumbnailCount' => count($thumbnails),
            'thumbnails'     => $thumbnails,
        ];

        $subtitle = self::findSubtitle($videoPath, $rootUrl);
        if ($subtitle !== null) {
            $summary['subtitle'] = $subtitle;
        }

        return $summary;
    }

    /**
     * Strictly validates a submitted rotation angle choice against [0, 90, 180, 270].
     */
    public static function normalizeRotationChoice(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return in_array($raw, self::ALLOWED_ROTATION_ANGLES, true) ? $raw : null;
        }

        if (!is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if (preg_match('/^(?:0|90|180|270)$/', $trimmed) !== 1) {
            return null;
        }

        return (int) $trimmed;
    }

    /**
     * Converts a Piwigo DB CCW rotation code (strictly 0..3) to integer degrees (0, 90, 180, 270).
     * Out-of-range legacy codes safely return 0 (never null or bare degree symbol).
     */
    public static function rotationCodeToAngle(mixed $code): int
    {
        if (is_int($code)) {
            $intCode = $code;
        } elseif (is_string($code) && is_numeric(trim($code))) {
            $intCode = (int) trim($code);
        } elseif (is_float($code) && is_finite($code)) {
            $intCode = (int) $code;
        } else {
            return 0;
        }

        if ($intCode < 0 || $intCode > 3) {
            return 0;
        }

        if (class_exists('pwg_image') && method_exists('pwg_image', 'get_rotation_angle_from_code')) {
            /** @var mixed $angle */
            $angle = \pwg_image::get_rotation_angle_from_code($intCode);

            return is_numeric($angle) ? (int) $angle : 0;
        }

        return $intCode * 90;
    }

    /**
     * Unified Piwigo CCW rotation radio choices (270° CCW = 90° right, 90° CCW = 90° left).
     *
     * @return list<array{value: int, name: string}>
     */
    public static function rotationAnglesCatalog(): array
    {
        return [
            ['value' => 0, 'name' => self::t('0°')],
            ['value' => 270, 'name' => self::t('90° right')],
            ['value' => 90, 'name' => self::t('90° left')],
            ['value' => 180, 'name' => self::t('180°')],
        ];
    }

    /**
     * Decodes stored video metadata via MetadataCodec::decode() (blocking object injection),
     * normalizes Resolution and CCW rotation codes (0..3 -> degrees), and returns sorted key/value rows.
     *
     * @return array<string, string>
     */
    public static function buildMetadataRows(mixed $rawMetadata): array
    {
        $decoded = MetadataCodec::decode($rawMetadata);
        if ($decoded === []) {
            return [];
        }

        $exif = [];
        foreach ($decoded as $metaKey => $metaVal) {
            $key = (string) $metaKey;
            if (is_array($metaVal)) {
                $exif[$key] = MetadataCodec::encode($metaVal);
            } elseif (is_scalar($metaVal) || $metaVal === null) {
                $exif[$key] = (string) $metaVal;
            }
        }

        if (
            isset($exif['width'], $exif['height'])
            && is_numeric($exif['width'])
            && is_numeric($exif['height'])
            && (int) $exif['width'] > 0
            && (int) $exif['height'] > 0
        ) {
            $exif['Resolution'] = $exif['width'] . 'x' . $exif['height'];
            unset($exif['resolution']);
        } elseif (isset($exif['resolution']) && !isset($exif['Resolution'])) {
            $exif['Resolution'] = $exif['resolution'];
            unset($exif['resolution']);
        }

        if (isset($exif['rotation']) && is_numeric($exif['rotation'])) {
            $exif['rotation'] = self::rotationCodeToAngle($exif['rotation']) . '°';
        }

        ksort($exif);

        return $exif;
    }

    /**
     * HTML-escapes diagnostic messages destined for Piwigo's unescaped $page['errors'/'warnings'/'infos'].
     *
     * @param array<int|string, mixed> $messages
     * @return list<string>
     */
    public static function escapePageMessages(array $messages): array
    {
        $escaped = [];
        foreach ($messages as $message) {
            if (is_scalar($message)) {
                $escaped[] = htmlspecialchars((string) $message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }

        return $escaped;
    }

    private static function embellish(string $url): string
    {
        return function_exists('embellish_url') ? \embellish_url($url) : $url;
    }

    private static function t(string $key): string
    {
        return function_exists('l10n') ? \l10n($key) : $key;
    }
}
