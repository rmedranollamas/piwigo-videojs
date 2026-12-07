<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Player;

use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Config\PluginConfig;
use PiwigoVideoJs\Security\MetadataCodec;

/**
 * Encapsulates public picture-page VideoJS metadata availability checks,
 * EXIF merge formatting, safe database metadata loading, and XSS-escaped
 * `?metadata` table section building.
 */
final class PublicMetadataInjector
{
    /**
     * Loads and normalizes VideoJS metadata from `{prefix}image_videojs`.
     * Guards legacy out-of-range rotation codes (outside 0..3) cleanly to '0°'.
     *
     * @return array<string, mixed>
     */
    public function loadVideoMetadata(int $imageId, string $prefixeTable, bool $stringifyValues = false): array
    {
        if ($imageId <= 0) {
            return [];
        }

        $query = 'SELECT * FROM ' . $prefixeTable . 'image_videojs WHERE `id`=' . $imageId . ';';
        $result = \pwg_query($query);
        $row = \pwg_db_fetch_assoc($result);
        if (!is_array($row) || !isset($row['metadata'])) {
            return [];
        }

        $decoded = MetadataCodec::decode($row['metadata']);
        if ($decoded === []) {
            return [];
        }

        $meta = [];
        foreach ($decoded as $k => $v) {
            if ($stringifyValues) {
                if (is_array($v)) {
                    $meta[(string) $k] = MetadataCodec::encode($v);
                } elseif (is_scalar($v) || $v === null) {
                    $meta[(string) $k] = (string) $v;
                }
            } else {
                $meta[(string) $k] = $v;
            }
        }

        $meta = $this->normalizeDisplayFields($meta);
        ksort($meta);

        return $meta;
    }

    /**
     * Merges stored VideoJS metadata into Piwigo's EXIF array (`format_exif_data` hook).
     * Safely initializes an empty array when `$exif` is null/false (PNG, GIF, or posterless videos).
     *
     * @param array<string, mixed> $picture
     * @param array<string, mixed> $conf
     */
    public function formatExifData(mixed $exif, array $picture, array $conf, string $prefixeTable): mixed
    {
        $pluginConfig = PluginConfig::fromRaw($conf['vjs_conf'] ?? null);
        if (!$pluginConfig->metadata) {
            return $exif;
        }

        $current = isset($picture['current']) && is_array($picture['current']) ? $picture['current'] : null;
        if ($current === null || !isset($current['path']) || !is_string($current['path'])) {
            return $exif;
        }
        if (self::isOriginalImage($current)) {
            return $exif;
        }
        if (!MediaTypeRegistry::isSupportedExtension(self::extractExtension($current['path']))) {
            return $exif;
        }

        $imageId = isset($current['id']) && is_numeric($current['id']) ? (int) $current['id'] : 0;
        if ($imageId <= 0) {
            return $exif;
        }

        $videoMetadata = $this->loadVideoMetadata($imageId, $prefixeTable, false);
        if ($videoMetadata === []) {
            return $exif;
        }

        $merged = is_array($exif) ? $exif : [];
        $merged = array_merge($merged, $videoMetadata);
        $merged = $this->normalizeDisplayFields($merged);
        ksort($merged);

        return $merged;
    }

    /**
     * Checks whether VideoJS metadata is enabled and present for a video item;
     * never overrides Piwigo's `$showMetadata` flag for regular photos or non-video files.
     *
     * @param array<string, mixed> $conf
     * @param array<string, mixed> $picture
     */
    public function isMetadataAvailable(
        mixed $showMetadata,
        mixed $elementInfo,
        array $conf,
        array $picture,
        string $prefixeTable,
    ): mixed {
        $path = '';
        $imageId = 0;

        if (is_array($elementInfo)) {
            if (self::isOriginalImage($elementInfo)) {
                return $showMetadata;
            }
            $path = isset($elementInfo['path']) && is_string($elementInfo['path']) ? $elementInfo['path'] : '';
            $imageId = isset($elementInfo['id']) && is_numeric($elementInfo['id']) ? (int) $elementInfo['id'] : 0;
        } elseif (is_string($elementInfo)) {
            $path = $elementInfo;
            if (
                isset($picture['current'])
                && is_array($picture['current'])
                && isset($picture['current']['id'])
                && is_numeric($picture['current']['id'])
            ) {
                $imageId = (int) $picture['current']['id'];
            }
        } else {
            return $showMetadata;
        }

        if ($path === '' || !MediaTypeRegistry::isSupportedExtension(self::extractExtension($path))) {
            return $showMetadata;
        }

        $pluginConfig = PluginConfig::fromRaw($conf['vjs_conf'] ?? null);
        if (!$pluginConfig->metadata) {
            return false;
        }

        if (array_key_exists('show_exif', $conf) && empty($conf['show_exif'])) {
            return false;
        }

        if ($imageId <= 0) {
            return false;
        }

        $query = 'SELECT `id` FROM ' . $prefixeTable . 'image_videojs WHERE `id`=' . $imageId
            . " AND `metadata` IS NOT NULL AND `metadata` != '' LIMIT 1;";
        $result = \pwg_query($query);

        return \pwg_db_num_rows($result) > 0;
    }

    /**
     * Builds the public `?metadata` section for Piwigo's `loc_end_picture` hook.
     * Filters internal `'warning'`/`'error'` keys and HTML-escapes BOTH keys and values.
     *
     * @param array<string, mixed> $get
     * @param array<string, mixed> $conf
     * @param array<string, mixed> $picture
     * @return ?array{TITLE: string, LINES: array<string, string>}
     */
    public function buildPublicMetadataSection(
        array $get,
        array $conf,
        array $picture,
        string $prefixeTable,
    ): ?array {
        if (!array_key_exists('metadata', $get)) {
            return null;
        }

        $pluginConfig = PluginConfig::fromRaw($conf['vjs_conf'] ?? null);
        if (!$pluginConfig->metadata) {
            return null;
        }

        if (array_key_exists('show_exif', $conf) && empty($conf['show_exif'])) {
            return null;
        }

        $current = isset($picture['current']) && is_array($picture['current']) ? $picture['current'] : null;
        if ($current === null || !isset($current['path']) || !is_string($current['path'])) {
            return null;
        }
        if (self::isOriginalImage($current)) {
            return null;
        }
        if (!MediaTypeRegistry::isSupportedExtension(self::extractExtension($current['path']))) {
            return null;
        }

        $imageId = isset($current['id']) && is_numeric($current['id']) ? (int) $current['id'] : 0;
        if ($imageId <= 0) {
            return null;
        }

        $rawLines = $this->loadVideoMetadata($imageId, $prefixeTable, true);
        $escapedLines = [];
        foreach ($rawLines as $metaKey => $metaVal) {
            $keyStr = (string) $metaKey;
            if (in_array(strtolower($keyStr), ['warning', 'error'], true)) {
                continue;
            }
            if (!is_scalar($metaVal) && $metaVal !== null) {
                continue;
            }
            $safeKey = htmlspecialchars($keyStr, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeVal = htmlspecialchars((string) $metaVal, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $escapedLines[$safeKey] = $safeVal;
        }

        if ($escapedLines === []) {
            return null;
        }

        return [
            'TITLE' => function_exists('l10n') ? \l10n('VideoJS Metadata') : 'VideoJS Metadata',
            'LINES' => $escapedLines,
        ];
    }

    /**
     * Normalizes `Resolution` casing and formats numeric Piwigo rotation codes (0..3) safely as integer degrees.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function normalizeDisplayFields(array $meta): array
    {
        if (
            isset($meta['width'], $meta['height'])
            && is_numeric($meta['width'])
            && is_numeric($meta['height'])
            && (int) $meta['width'] > 0
            && (int) $meta['height'] > 0
        ) {
            $meta['Resolution'] = (string) $meta['width'] . 'x' . (string) $meta['height'];
            unset($meta['resolution']);
        } elseif (isset($meta['resolution']) && !isset($meta['Resolution'])) {
            $meta['Resolution'] = $meta['resolution'];
            unset($meta['resolution']);
        }

        if (isset($meta['rotation']) && is_numeric($meta['rotation'])) {
            $meta['rotation'] = self::formatRotationCode((int) $meta['rotation']);
        }

        return $meta;
    }

    /**
     * Converts a Piwigo DB rotation code (0..3) into display degrees ('0°', '90°', '180°', '270°').
     * Out-of-range legacy codes always return '0°' (never null or bare '°').
     */
    public static function formatRotationCode(int $code): string
    {
        if ($code < 0 || $code > 3) {
            return '0°';
        }

        if (!class_exists(\pwg_image::class) && defined('PHPWG_ROOT_PATH') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php')) {
            include_once PHPWG_ROOT_PATH . 'admin/include/image.class.php';
        }

        if (class_exists(\pwg_image::class)) {
            /** @var mixed $rawAngle */
            $rawAngle = \pwg_image::get_rotation_angle_from_code($code);
            $angle = is_numeric($rawAngle) ? (int) $rawAngle : 0;
        } else {
            $angle = match ($code) {
                1 => 90,
                2 => 180,
                3 => 270,
                default => 0,
            };
        }

        return $angle . '°';
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function isOriginalImage(array $item): bool
    {
        if (!isset($item['src_image']) || !is_object($item['src_image'])) {
            return false;
        }
        $callable = [$item['src_image'], 'is_original'];
        return is_callable($callable) && (bool) $callable();
    }

    private static function extractExtension(string $path): string
    {
        return function_exists('get_extension')
            ? \get_extension($path)
            : pathinfo($path, PATHINFO_EXTENSION);
    }
}
