<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Admin;

use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Config\PluginConfig;
use PiwigoVideoJs\Security\CssSanitizer;

/**
 * Encapsulates VideoJS admin configuration catalogs, legacy config normalization,
 * strict POST validation with CSS sanitization, and gallery video statistics queries.
 */
final class ConfigController
{
    /** @var list<string> */
    private const MANDATORY_BOOL_FIELDS = [
        'vjs_controls',
        'vjs_autoplay',
        'vjs_loop',
        'vjs_upscale',
        'vjs_zoomrotate',
        'vjs_metadata',
    ];

    /** @var list<string> */
    private const OPTIONAL_LEGACY_PLUGIN_BOOL_FIELDS = [
        'vjs_thumbnails',
        'vjs_watermark',
        'vjs_resolution',
    ];

    /**
     * Returns all allowlisted admin configuration option catalogs backed by PluginConfig.
     *
     * @return array{
     *   players: array<string, string>,
     *   skins: array<string, string>,
     *   preload: array<string, string>,
     *   languages: array<string, string>,
     *   height: array<int, string>,
     *   volumes: array<int|string, string>
     * }
     */
    public static function availableOptions(string $pluginRoot): array
    {
        $langDir = rtrim($pluginRoot, "/\\") . '/video-js-7/lang';

        return [
            'players'   => PluginConfig::availablePlayers(),
            'skins'     => PluginConfig::availableSkins(),
            'preload'   => PluginConfig::availablePreloads(),
            'languages' => PluginConfig::availableLanguages($langDir),
            'height'    => PluginConfig::availableHeights(),
            'volumes'   => PluginConfig::availableVolumes(),
        ];
    }

    /**
     * Loads and normalizes persisted vjs_conf against PluginConfig and installed languages.
     *
     * @return array{
     *   skin: string,
     *   max_height: string,
     *   preload: string,
     *   controls: bool,
     *   autoplay: bool,
     *   loop: bool,
     *   volume: string,
     *   language: string,
     *   upscale: bool,
     *   plugins: array{zoomrotate: bool, thumbnails: bool, watermark: bool, resolution: bool},
     *   player: string,
     *   metadata: bool
     * }
     */
    public static function loadCurrentConfig(mixed $storedConf, string $pluginRoot): array
    {
        $options = self::availableOptions($pluginRoot);
        $normalized = PluginConfig::fromRaw($storedConf)->toArray();

        if (!isset($options['languages'][$normalized['language']])) {
            $normalized['language'] = PluginConfig::DEFAULT_LANGUAGE;
        }

        return $normalized;
    }

    /**
     * Validates and applies a configuration POST submission, sanitizing custom CSS strictly.
     * Dead Video.js v4/v5/v6 plugin checkboxes (thumbnails/watermark/resolution) are optional so
     * submissions from the cleaned v7 admin UI succeed cleanly while still accepting legacy POSTs.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $currentConf
     * @return array{
     *   conf: array<string, mixed>,
     *   customcss: string,
     *   infos: list<string>,
     *   errors: list<string>
     * }
     */
    public static function handlePost(array $post, array $currentConf, string $pluginRoot): array
    {
        $options = self::availableOptions($pluginRoot);
        $errors = [];

        $skinPattern = self::buildKeysPattern(array_keys($options['skins']));
        $heightPattern = self::buildKeysPattern(array_keys($options['height']));
        $preloadPattern = self::buildKeysPattern(array_keys($options['preload']));
        $volumePattern = '/^(?:0(?:\.\d)?|1(?:\.0)?)$/';
        $langPattern = self::buildKeysPattern(array_keys($options['languages']));
        $playerPattern = self::buildKeysPattern(array_keys($options['players']));
        $boolPattern = '/^(?:true|false)$/';

        $mandatoryPatterns = [
            'vjs_skin'       => $skinPattern,
            'vjs_max_height' => $heightPattern,
            'vjs_preload'    => $preloadPattern,
            'vjs_volume'     => $volumePattern,
            'vjs_language'   => $langPattern,
            'vjs_player'     => $playerPattern,
        ];

        foreach ($mandatoryPatterns as $param => $pattern) {
            if (function_exists('check_input_parameter')) {
                \check_input_parameter($param, $post, false, $pattern, true);
            }
            if (!self::matchesScalarPattern($post, $param, $pattern, true)) {
                $errors[] = 'Invalid parameter: ' . $param;
            }
        }

        foreach (self::MANDATORY_BOOL_FIELDS as $boolField) {
            if (function_exists('check_input_parameter')) {
                \check_input_parameter($boolField, $post, false, $boolPattern, true);
            }
            if (!self::matchesScalarPattern($post, $boolField, $boolPattern, true)) {
                $errors[] = 'Invalid parameter: ' . $boolField;
            }
        }

        foreach (self::OPTIONAL_LEGACY_PLUGIN_BOOL_FIELDS as $optionalField) {
            if (function_exists('check_input_parameter')) {
                \check_input_parameter($optionalField, $post, false, $boolPattern, false);
            }
            if (!self::matchesScalarPattern($post, $optionalField, $boolPattern, false)) {
                $errors[] = 'Invalid parameter: ' . $optionalField;
            }
        }

        // Undo Piwigo include/common.inc.php recursive addslashes() and sanitize CSS strictly
        $rawCustomCss = (isset($post['vjs_customcss']) && is_string($post['vjs_customcss']))
            ? stripslashes($post['vjs_customcss'])
            : '';
        $customCss = CssSanitizer::sanitize($rawCustomCss);

        if ($errors !== []) {
            return [
                'conf'      => $currentConf,
                'customcss' => $customCss,
                'infos'     => [],
                'errors'    => $errors,
            ];
        }

        $newConf = [
            'skin'       => self::readString($post, 'vjs_skin', PluginConfig::DEFAULT_SKIN),
            'max_height' => self::readString($post, 'vjs_max_height', PluginConfig::DEFAULT_MAX_HEIGHT),
            'preload'    => self::readString($post, 'vjs_preload', PluginConfig::DEFAULT_PRELOAD),
            'controls'   => self::readBool($post, 'vjs_controls', true),
            'autoplay'   => self::readBool($post, 'vjs_autoplay', false),
            'loop'       => self::readBool($post, 'vjs_loop', false),
            'volume'     => self::readString($post, 'vjs_volume', PluginConfig::DEFAULT_VOLUME),
            'language'   => self::readString($post, 'vjs_language', PluginConfig::DEFAULT_LANGUAGE),
            'upscale'    => self::readBool($post, 'vjs_upscale', false),
            'plugins'    => [
                'zoomrotate' => self::readBool($post, 'vjs_zoomrotate', false),
                'thumbnails' => self::readBool($post, 'vjs_thumbnails', false),
                'watermark'  => self::readBool($post, 'vjs_watermark', false),
                'resolution' => self::readBool($post, 'vjs_resolution', false),
            ],
            'player'     => self::readString($post, 'vjs_player', PluginConfig::DEFAULT_PLAYER),
            'metadata'   => self::readBool($post, 'vjs_metadata', true),
        ];

        $savedMsg = function_exists('l10n')
            ? \l10n('Your configuration settings are saved')
            : 'Your configuration settings are saved';

        return [
            'conf'      => $newConf,
            'customcss' => $customCss,
            'infos'     => [$savedMsg],
            'errors'    => [],
        ];
    }

    /**
     * Fetches total videos, videos with posters, and geotagged videos counts for admin panels.
     *
     * @return array{nb_videos: int, nb_videos_thumb: int, nb_videos_geotagged: int}
     */
    public static function fetchGalleryStats(): array
    {
        $sqlVideos = MediaTypeRegistry::sqlVideosClause();

        return [
            'nb_videos' => self::fetchSingleCount(
                'SELECT COUNT(*) FROM ' . IMAGES_TABLE . ' WHERE ' . $sqlVideos . ';'
            ),
            'nb_videos_thumb' => self::fetchSingleCount(
                'SELECT COUNT(*) FROM ' . IMAGES_TABLE . ' WHERE `representative_ext` IS NOT NULL AND ' . $sqlVideos . ';'
            ),
            'nb_videos_geotagged' => self::fetchSingleCount(
                'SELECT COUNT(*) FROM ' . IMAGES_TABLE . ' WHERE `latitude` IS NOT NULL AND `longitude` IS NOT NULL AND ' . $sqlVideos . ';'
            ),
        ];
    }

    /**
     * @param list<int|string> $keys
     */
    private static function buildKeysPattern(array $keys): string
    {
        $escaped = array_map(
            static fn(int|string $k): string => preg_quote((string) $k, '/'),
            $keys
        );

        return '/^(' . implode('|', $escaped) . ')$/';
    }

    /**
     * @param array<string, mixed> $post
     */
    private static function matchesScalarPattern(array $post, string $param, string $pattern, bool $mandatory): bool
    {
        $present = array_key_exists($param, $post) && $post[$param] !== '' && $post[$param] !== null;
        if (!$present) {
            return !$mandatory;
        }

        if (!is_scalar($post[$param])) {
            return false;
        }

        return preg_match($pattern, (string) $post[$param]) === 1;
    }

    /**
     * @param array<string, mixed> $post
     */
    private static function readString(array $post, string $key, string $default): string
    {
        return (isset($post[$key]) && is_scalar($post[$key])) ? (string) $post[$key] : $default;
    }

    /**
     * @param array<string, mixed> $post
     */
    private static function readBool(array $post, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $post) || $post[$key] === null || $post[$key] === '') {
            return $default;
        }

        if (function_exists('get_boolean')) {
            return \get_boolean($post[$key], $default);
        }

        $normalized = strtolower(trim((string) (is_scalar($post[$key]) ? $post[$key] : '')));
        if ($normalized === 'true' || $normalized === '1' || $normalized === 'yes') {
            return true;
        }
        if ($normalized === 'false' || $normalized === '0' || $normalized === 'no') {
            return false;
        }

        return $default;
    }

    private static function fetchSingleCount(string $query): int
    {
        $row = \pwg_db_fetch_row(\pwg_query($query));
        if (is_array($row) && isset($row[0]) && is_numeric($row[0])) {
            return (int) $row[0];
        }

        return 0;
    }
}
