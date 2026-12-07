<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Config;

use PiwigoVideoJs\Security\MetadataCodec;

/**
 * Single canonical source of truth for VideoJS player configuration, defaults,
 * allowlisted catalogs, and legacy config migration (eliminates DUP-004).
 */
final class PluginConfig
{
    public const DEFAULT_SKIN = 'vjs-default-skin';
    public const DEFAULT_MAX_HEIGHT = '720';
    public const DEFAULT_PRELOAD = 'auto';
    public const DEFAULT_VOLUME = '1';
    public const DEFAULT_LANGUAGE = 'en';
    public const DEFAULT_PLAYER = 'html5-player.tpl';
    public const VIDEOJS_V7_PLAYER = 'vjs-7-player.tpl';

    /** @var list<string> */
    private const LEGACY_PLAYERS = [
        'vjs-4-player.tpl',
        'vjs-5-player.tpl',
        'vjs-6-player.tpl',
    ];

    /** @var array<string, string> */
    private const LEGACY_SKIN_MAP = [
        'vjs-redtube-skin' => self::DEFAULT_SKIN,
    ];

    /** @var array<string, string> */
    private const SKIN_CSS_FILES = [
        self::DEFAULT_SKIN => 'video-js.min.css',
    ];

    /** @var list<string> */
    private const PLUGIN_KEYS = [
        'zoomrotate',
        'thumbnails',
        'watermark',
        'resolution',
    ];

    /**
     * @param array{zoomrotate: bool, thumbnails: bool, watermark: bool, resolution: bool} $plugins
     */
    public function __construct(
        public readonly string $skin = self::DEFAULT_SKIN,
        public readonly string $maxHeight = self::DEFAULT_MAX_HEIGHT,
        public readonly string $preload = self::DEFAULT_PRELOAD,
        public readonly bool $controls = true,
        public readonly bool $autoplay = false,
        public readonly bool $loop = false,
        public readonly string $volume = self::DEFAULT_VOLUME,
        public readonly string $language = self::DEFAULT_LANGUAGE,
        public readonly bool $upscale = false,
        public readonly array $plugins = [
            'zoomrotate' => false,
            'thumbnails' => false,
            'watermark'  => false,
            'resolution' => false,
        ],
        public readonly string $player = self::DEFAULT_PLAYER,
        public readonly bool $metadata = true,
    ) {}

    /**
     * Canonical default player configuration array.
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
    public static function defaults(): array
    {
        return [
            'skin'       => self::DEFAULT_SKIN,
            'max_height' => self::DEFAULT_MAX_HEIGHT,
            'preload'    => self::DEFAULT_PRELOAD,
            'controls'   => true,
            'autoplay'   => false,
            'loop'       => false,
            'volume'     => self::DEFAULT_VOLUME,
            'language'   => self::DEFAULT_LANGUAGE,
            'upscale'    => false,
            'plugins'    => [
                'zoomrotate' => false,
                'thumbnails' => false,
                'watermark'  => false,
                'resolution' => false,
            ],
            'player'     => self::DEFAULT_PLAYER,
            'metadata'   => true,
        ];
    }

    /**
     * Supported player templates keyed by template filename.
     *
     * @return array<string, string>
     */
    public static function availablePlayers(): array
    {
        return [
            self::DEFAULT_PLAYER    => 'Native Browser',
            self::VIDEOJS_V7_PLAYER => 'Video.js v7',
        ];
    }

    /**
     * Supported player skins backed by existing CSS assets.
     *
     * @return array<string, string>
     */
    public static function availableSkins(): array
    {
        return [
            self::DEFAULT_SKIN => 'default',
        ];
    }

    /**
     * Resolves CSS filename for an allowlisted skin key.
     */
    public static function skinCssFile(string $skin): string
    {
        return self::SKIN_CSS_FILES[$skin] ?? self::SKIN_CSS_FILES[self::DEFAULT_SKIN];
    }

    /**
     * Supported HTML5 / Video.js preload modes.
     *
     * @return array<string, string>
     */
    public static function availablePreloads(): array
    {
        return [
            'auto'     => 'Auto',
            'metadata' => 'Metadata',
            'none'     => 'None',
        ];
    }

    /**
     * Supported initial player volume levels (0.0 to 1.0 in 0.1 steps).
     *
     * @return array<int|string, string>
     */
    public static function availableVolumes(): array
    {
        return [
            '0'   => '0%',
            '0.1' => '10%',
            '0.2' => '20%',
            '0.3' => '30%',
            '0.4' => '40%',
            '0.5' => '50%',
            '0.6' => '60%',
            '0.7' => '70%',
            '0.8' => '80%',
            '0.9' => '90%',
            '1'   => '100%',
        ];
    }

    /**
     * Supported player max-height presets.
     *
     * @return array<int, string>
     */
    public static function availableHeights(): array
    {
        return [
            '480'  => 'EDTV: (720x480) ie: 480p',
            '576'  => 'EDTV: (720×576) ie: 576p',
            '720'  => 'HDReady: (1280x720) ie: 720p',
            '1080' => 'FullHD: (1920x1080) ie: 1080p',
            '2160' => '4k UHDTV: (3840×2160) ie: 2160p',
            '4320' => '8k UHDTV: (7680×4320) ie: 4320p',
        ];
    }

    /**
     * Scans a Video.js language directory and returns sorted, valid ISO language codes (always includes 'en').
     *
     * @return array<string, string>
     */
    public static function availableLanguages(string $langDir): array
    {
        $languages = [self::DEFAULT_LANGUAGE => self::DEFAULT_LANGUAGE];
        if ($langDir !== '' && is_dir($langDir)) {
            $handle = @opendir($langDir);
            if ($handle !== false) {
                try {
                    while (false !== ($entry = readdir($handle))) {
                        if (!str_ends_with($entry, '.js')) {
                            continue;
                        }
                        $code = substr($entry, 0, -3);
                        if (preg_match('/^[a-z]{2}(?:-[A-Za-z]{2,4})?$/', $code) === 1) {
                            $languages[$code] = $code;
                        }
                    }
                } finally {
                    closedir($handle);
                }
            }
        }
        ksort($languages);
        return $languages;
    }

    /**
     * Resolves a configured player template against the strict allowlist,
     * mapping purged legacy v4/v5/v6 templates to vjs-7-player.tpl.
     */
    public static function resolvePlayerTemplate(mixed $configuredPlayer): string
    {
        if (!is_string($configuredPlayer)) {
            return self::DEFAULT_PLAYER;
        }
        $trimmed = trim($configuredPlayer);
        if (in_array($trimmed, self::LEGACY_PLAYERS, true)) {
            return self::VIDEOJS_V7_PLAYER;
        }
        $players = self::availablePlayers();
        return isset($players[$trimmed]) ? $trimmed : self::DEFAULT_PLAYER;
    }

    /**
     * Normalizes a raw decoded configuration map:
     * - maps legacy vjs-{4,5,6}-player.tpl -> vjs-7-player.tpl
     * - maps legacy vjs-redtube-skin -> vjs-default-skin
     * - normalizes language (rejecting legacy numeric readdir indices), volume, preload, max_height, booleans
     * - strips dead or unrecognized top-level and plugin keys
     *
     * @param array<int|string, mixed> $raw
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
    public static function migrateLegacyConfig(array $raw): array
    {
        $skins = self::availableSkins();
        $rawSkin = isset($raw['skin']) && is_string($raw['skin']) ? trim($raw['skin']) : self::DEFAULT_SKIN;
        if (isset(self::LEGACY_SKIN_MAP[$rawSkin])) {
            $rawSkin = self::LEGACY_SKIN_MAP[$rawSkin];
        }
        $skin = isset($skins[$rawSkin]) ? $rawSkin : self::DEFAULT_SKIN;

        $heights = self::availableHeights();
        $rawHeight = isset($raw['max_height']) && is_scalar($raw['max_height'])
            ? trim((string) $raw['max_height'])
            : self::DEFAULT_MAX_HEIGHT;
        $maxHeight = isset($heights[$rawHeight]) ? $rawHeight : self::DEFAULT_MAX_HEIGHT;

        $preloads = self::availablePreloads();
        $rawPreload = isset($raw['preload']) && is_string($raw['preload'])
            ? strtolower(trim($raw['preload']))
            : self::DEFAULT_PRELOAD;
        $preload = isset($preloads[$rawPreload]) ? $rawPreload : self::DEFAULT_PRELOAD;

        $volume = self::normalizeVolume($raw['volume'] ?? null);

        $rawLang = isset($raw['language']) && is_string($raw['language']) ? trim($raw['language']) : self::DEFAULT_LANGUAGE;
        $language = preg_match('/^[a-z]{2}(?:-[A-Za-z]{2,4})?$/', $rawLang) === 1
            ? $rawLang
            : self::DEFAULT_LANGUAGE;

        $rawPlugins = isset($raw['plugins']) && is_array($raw['plugins']) ? $raw['plugins'] : [];
        $plugins = [
            'zoomrotate' => self::toBool($rawPlugins['zoomrotate'] ?? null, false),
            'thumbnails' => self::toBool($rawPlugins['thumbnails'] ?? null, false),
            'watermark'  => self::toBool($rawPlugins['watermark'] ?? null, false),
            'resolution' => self::toBool($rawPlugins['resolution'] ?? null, false),
        ];

        $player = self::resolvePlayerTemplate($raw['player'] ?? self::DEFAULT_PLAYER);

        return [
            'skin'       => $skin,
            'max_height' => $maxHeight,
            'preload'    => $preload,
            'controls'   => self::toBool($raw['controls'] ?? null, true),
            'autoplay'   => self::toBool($raw['autoplay'] ?? null, false),
            'loop'       => self::toBool($raw['loop'] ?? null, false),
            'volume'     => $volume,
            'language'   => $language,
            'upscale'    => self::toBool($raw['upscale'] ?? null, false),
            'plugins'    => $plugins,
            'player'     => $player,
            'metadata'   => self::toBool($raw['metadata'] ?? null, true),
        ];
    }

    /**
     * Hydrates a strictly typed immutable PluginConfig from persisted storage
     * (native array, JSON string, legacy serialized string, or null).
     */
    public static function fromRaw(mixed $stored): self
    {
        $decoded = MetadataCodec::decode($stored);
        $normalized = self::migrateLegacyConfig($decoded);

        return new self(
            skin: $normalized['skin'],
            maxHeight: $normalized['max_height'],
            preload: $normalized['preload'],
            controls: $normalized['controls'],
            autoplay: $normalized['autoplay'],
            loop: $normalized['loop'],
            volume: $normalized['volume'],
            language: $normalized['language'],
            upscale: $normalized['upscale'],
            plugins: $normalized['plugins'],
            player: $normalized['player'],
            metadata: $normalized['metadata'],
        );
    }

    /**
     * Converts this configuration object to the canonical persisted array shape.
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
    public function toArray(): array
    {
        return [
            'skin'       => $this->skin,
            'max_height' => $this->maxHeight,
            'preload'    => $this->preload,
            'controls'   => $this->controls,
            'autoplay'   => $this->autoplay,
            'loop'       => $this->loop,
            'volume'     => $this->volume,
            'language'   => $this->language,
            'upscale'    => $this->upscale,
            'plugins'    => $this->plugins,
            'player'     => $this->player,
            'metadata'   => $this->metadata,
        ];
    }

    public function volumeFloat(): float
    {
        return max(0.0, min(1.0, (float) $this->volume));
    }

    public function maxHeightInt(): int
    {
        return max(1, (int) $this->maxHeight);
    }

    public function hasPlugin(string $name): bool
    {
        if (!in_array($name, self::PLUGIN_KEYS, true)) {
            return false;
        }
        return $this->plugins[$name];
    }

    private static function normalizeVolume(mixed $value): string
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric(trim($value)))) {
            return self::DEFAULT_VOLUME;
        }
        $floatVal = (float) $value;
        if (!is_finite($floatVal) || $floatVal < 0.0 || $floatVal > 1.0) {
            return self::DEFAULT_VOLUME;
        }
        $rounded = round($floatVal, 1);
        if ($rounded == 0.0) {
            return '0';
        }
        if ($rounded == 1.0) {
            return '1';
        }
        return sprintf('%.1F', $rounded);
    }

    private static function toBool(mixed $value, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
            return $default;
        }
        return (bool) $value;
    }
}
