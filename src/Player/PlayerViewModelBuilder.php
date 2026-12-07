<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Player;

use DirectoryIterator;
use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Config\PluginConfig;
use PiwigoVideoJs\Metadata\MetadataFormatter;
use PiwigoVideoJs\Security\CssSanitizer;
use PiwigoVideoJs\Security\StrmUrlValidator;

/**
 * Pure, deterministic view-model builder for the unified CSP-safe player template
 * (`template/vjs-player.tpl`), supporting both Video.js 7 and native HTML5 playback.
 */
final class PlayerViewModelBuilder
{
    public const UNIFIED_TEMPLATE = 'vjs-player.tpl';
    public const ENGINE_VIDEOJS = 'videojs';
    public const ENGINE_HTML5 = 'html5';

    /** @var list<float|int> */
    private const DEFAULT_PLAYBACK_RATES = [0.5, 1, 1.25, 1.5, 2];

    /**
     * Maps stored player template identifiers (including legacy v4/v5/v6 templates)
     * to the unified player engine name ('videojs' or 'html5').
     */
    public static function resolveEngine(mixed $configuredPlayer): string
    {
        $resolved = PluginConfig::resolvePlayerTemplate($configuredPlayer);
        return $resolved === PluginConfig::VIDEOJS_V7_PLAYER
            ? self::ENGINE_VIDEOJS
            : self::ENGINE_HTML5;
    }

    /**
     * Resolves the target video row from Piwigo's `$element_info` parameter without
     * shadowing it with global `$picture` (only falls back when `$element_info` is null).
     * Returns null for regular images or unsupported file extensions.
     *
     * @return ?array<string, mixed>
     */
    public static function resolveRenderTarget(mixed $elementInfo, mixed $globalPicture = null): ?array
    {
        $current = null;
        if (is_array($elementInfo) && isset($elementInfo['path'])) {
            $current = $elementInfo;
        } elseif (is_array($elementInfo) && isset($elementInfo['current']) && is_array($elementInfo['current'])) {
            $current = $elementInfo['current'];
        } elseif (
            $elementInfo === null
            && is_array($globalPicture)
            && isset($globalPicture['current'])
            && is_array($globalPicture['current'])
        ) {
            $current = $globalPicture['current'];
        }

        if ($current === null || !isset($current['path']) || !is_string($current['path'])) {
            return null;
        }
        if (isset($current['src_image']) && is_object($current['src_image'])) {
            $isOriginal = [$current['src_image'], 'is_original'];
            if (is_callable($isOriginal) && (bool) $isOriginal()) {
                return null;
            }
        }

        $ext = function_exists('get_extension')
            ? \get_extension($current['path'])
            : pathinfo($current['path'], PATHINFO_EXTENSION);
        if (!MediaTypeRegistry::isSupportedExtension($ext)) {
            return null;
        }

        return $current;
    }

    /**
     * Escapes glob() metacharacters ([ ] * ?) portably across POSIX and Windows.
     */
    public static function escapeGlobPattern(string $pattern): string
    {
        return strtr($pattern, [
            '[' => '[[]',
            ']' => '[]]',
            '*' => '[*]',
            '?' => '[?]',
        ]);
    }

    /**
     * Pure sizing & ZoomRotate calculator with strict PHP 8 DivisionByZeroError and TypeError guards.
     *
     * @return array{
     *   width: int,
     *   height: int,
     *   aspect_ratio: float,
     *   padding_top_percent: float,
     *   deriv_max_height: int,
     *   deriv_max_width: int,
     *   zoomrotate: array<string, int|float>
     * }
     */
    public static function computeDimensions(
        mixed $rawWidth,
        mixed $rawHeight,
        mixed $confMaxHeight = 720,
        mixed $userMaxHeight = null,
        mixed $userMaxWidth = null,
        bool $upscale = false,
        bool $zoomrotateEnabled = false,
        mixed $rotationCode = null,
    ): array {
        $maxHeight = (is_numeric($confMaxHeight) && (int) $confMaxHeight > 0)
            ? (int) $confMaxHeight
            : 720;
        if (is_numeric($userMaxHeight) && (int) $userMaxHeight > 0) {
            $maxHeight = (int) $userMaxHeight;
        }
        $maxWidth = (is_numeric($userMaxWidth) && (int) $userMaxWidth > 0)
            ? (int) $userMaxWidth
            : 0;

        $width = is_numeric($rawWidth) ? (int) $rawWidth : 0;
        $height = is_numeric($rawHeight) ? (int) $rawHeight : 0;
        if ($width <= 0 || $height <= 0) {
            $height = 480;
            $width = (int) round(16 * 480 / 9, 0);
        }

        $aspectRatio = $width / $height;

        if ($height > $maxHeight) {
            $height = $maxHeight;
            $width = max(1, (int) round($aspectRatio * $maxHeight, 0));
        }

        if ($upscale && $height < $maxHeight) {
            $height = $maxHeight;
            $width = max(1, (int) round($aspectRatio * $maxHeight, 0));
        }

        if ($maxWidth > 0 && $width > $maxWidth) {
            $width = $maxWidth;
            $height = max(1, (int) round($maxWidth / $aspectRatio, 0));
        }

        // ZoomRotate: convert Piwigo CCW DB code to CSS CW angle; swap W/H ONLY for 90°/270°
        $zoomrotate = [];
        if ($zoomrotateEnabled && $rotationCode !== null && $rotationCode !== '' && is_numeric($rotationCode)) {
            $cssRotateCw = MetadataFormatter::piwigoCodeToCssCw((int) $rotationCode);
            if ($cssRotateCw !== 0) {
                $isQuarterTurn = ($cssRotateCw === 90 || $cssRotateCw === 270);
                $zoom = $isQuarterTurn
                    ? round(max($width, $height) / max(1, min($width, $height)), 2)
                    : 1.0;
                $zoomrotate = [
                    'rotate' => $cssRotateCw,
                    'zoom'   => $zoom,
                ];
                if ($isQuarterTurn) {
                    [$width, $height] = [$height, $width];
                    $aspectRatio = $width / max(1, $height);
                    if ($height > $maxHeight) {
                        $height = $maxHeight;
                        $width = max(1, (int) round($aspectRatio * $maxHeight, 0));
                    }
                    if ($maxWidth > 0 && $width > $maxWidth) {
                        $width = $maxWidth;
                        $height = max(1, (int) round($maxWidth / $aspectRatio, 0));
                    }
                }
            }
        }

        $aspectRatio = $width / max(1, $height);
        $paddingTopPercent = round(($height / max(1, $width)) * 100.0, 2);
        $derivMaxHeight = 480;
        $derivMaxWidth = max(1, (int) round($aspectRatio * $derivMaxHeight, 0));

        return [
            'width'               => $width,
            'height'              => $height,
            'aspect_ratio'        => $aspectRatio,
            'padding_top_percent' => $paddingTopPercent,
            'deriv_max_height'    => $derivMaxHeight,
            'deriv_max_width'     => $derivMaxWidth,
            'zoomrotate'          => $zoomrotate,
        ];
    }

    /**
     * Discovers and numerically sorts VideoJS storyboard thumbnails (`<base>-th_<sec>.(jpg|jpeg|png)`)
     * using bracket-safe DirectoryIterator traversal and usort() (never throws PHP 8 ValueError).
     *
     * @return list<array{second: int|float, source: string, rotate?: int}>
     */
    public static function findThumbnails(
        string $repDir,
        string $fileBase,
        string $urlPrefix = '',
        ?int $rotate = null,
    ): array {
        if ($fileBase === '' || !is_dir($repDir)) {
            return [];
        }

        $normalizedDir = rtrim($repDir, '/\\');
        $regex = '/^' . preg_quote($fileBase, '/') . '-th_(\d+(?:\.\d+)?)\.(?:jpe?g|png)$/i';
        $thumbnails = [];

        foreach (new DirectoryIterator($normalizedDir) as $entry) {
            if (!$entry->isFile()) {
                continue;
            }
            $baseName = $entry->getFilename();
            if (preg_match($regex, $baseName, $m) !== 1) {
                continue;
            }
            $sec = str_contains($m[1], '.') ? (float) $m[1] : (int) $m[1];
            $filename = $normalizedDir . '/' . $baseName;
            $entryData = [
                'second' => $sec,
                'source' => self::embellishUrl($urlPrefix . $filename),
            ];
            if ($rotate !== null) {
                $entryData['rotate'] = $rotate;
            }
            $thumbnails[] = $entryData;
        }

        usort($thumbnails, static function (array $a, array $b): int {
            $cmp = ((float) $a['second']) <=> ((float) $b['second']);
            return $cmp !== 0 ? $cmp : strcmp($a['source'], $b['source']);
        });

        return $thumbnails;
    }

    /**
     * Discovers WebVTT subtitle tracks (`.vtt`/`.VTT` and optional `<base>.<lang>.vtt`)
     * under `pwg_representative/`, returning clean `src`, `lang`, `srclang`, and `label` entries.
     * Omits direct filesystem paths when `original_url_protection` is enabled or media is remote.
     *
     * @return list<array{src: string, lang: string, srclang: string, label: string}>
     */
    public function findSubtitles(
        string $currentPath,
        string $defaultLanguage,
        string $rootUrl,
        bool $isProtected,
    ): array {
        if ($isProtected || $currentPath === '' || (function_exists('url_is_remote') && \url_is_remote($currentPath))) {
            return [];
        }

        $fileBase = pathinfo($currentPath, PATHINFO_FILENAME);
        $fileDir = dirname($currentPath);
        $repDir = $fileDir . '/pwg_representative';
        if ($fileBase === '' || !is_dir($repDir)) {
            return [];
        }

        $safeLang = preg_match('/^[a-z]{2}(?:-[A-Za-z]{2,4})?$/', $defaultLanguage) === 1
            ? $defaultLanguage
            : PluginConfig::DEFAULT_LANGUAGE;

        $baseRegex = '/^' . preg_quote($fileBase, '/') . '\.vtt$/i';
        $langRegex = '/^' . preg_quote($fileBase, '/') . '\.([a-z]{2}(?:-[A-Za-z]{2,4})?)\.vtt$/i';

        $primaryCandidates = [];
        $langTracks = [];
        $seenReal = [];

        foreach (new DirectoryIterator($repDir) as $entry) {
            if (!$entry->isFile()) {
                continue;
            }
            $fname = $entry->getFilename();
            $real = $entry->getRealPath();
            if ($real !== false && isset($seenReal[$real])) {
                continue;
            }

            if (preg_match($baseRegex, $fname) === 1) {
                if ($real !== false) {
                    $seenReal[$real] = true;
                }
                $primaryCandidates[] = $fname;
            } elseif (preg_match($langRegex, $fname, $m) === 1) {
                if ($real !== false) {
                    $seenReal[$real] = true;
                }
                $trackLang = $m[1];
                $langKey = strtolower($trackLang);
                if (!isset($langTracks[$langKey])) {
                    $langTracks[$langKey] = [
                        'src'     => self::embellishUrl($rootUrl . $fileDir . '/pwg_representative/' . $fname),
                        'lang'    => $trackLang,
                        'srclang' => $trackLang,
                        'label'   => strtoupper($trackLang),
                    ];
                }
            }
        }

        $tracks = [];
        if ($primaryCandidates !== []) {
            // Prefer lowercase .vtt deterministically before .VTT if both exist on a case-sensitive FS
            usort($primaryCandidates, static function (string $a, string $b): int {
                $aLower = str_ends_with($a, '.vtt') ? 0 : 1;
                $bLower = str_ends_with($b, '.vtt') ? 0 : 1;
                return $aLower !== $bLower ? $aLower <=> $bLower : strcmp($a, $b);
            });
            $tracks[] = [
                'src'     => self::embellishUrl($rootUrl . $fileDir . '/pwg_representative/' . $primaryCandidates[0]),
                'lang'    => $safeLang,
                'srclang' => $safeLang,
                'label'   => strtoupper($safeLang),
            ];
        }

        ksort($langTracks);
        foreach ($langTracks as $track) {
            $tracks[] = $track;
        }

        return $tracks;
    }

    /**
     * Builds and sorts playable video sources (HLS/STRM -> MP4 -> WebM -> Ogg).
     * Enforces `.strm` validation via StrmUrlValidator, `original_url_protection` via get_action_url(),
     * and HD format authorization via BOTH `$conf['enable_formats']` and `$user['enabled_high']`.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $conf
     * @param array<string, mixed> $user
     * @return list<array{src: string, ext: string, resolution: string}>
     */
    public function buildSources(array $current, array $conf, array $user, string $rootUrl): array
    {
        $currentPath = isset($current['path']) && is_string($current['path']) ? $current['path'] : '';
        $rawExt = function_exists('get_extension')
            ? \get_extension($currentPath)
            : pathinfo($currentPath, PATHINFO_EXTENSION);
        $mimeType = MediaTypeRegistry::mimeTypeForExtension($rawExt) ?? 'application/octet-stream';
        $isProtected = !empty($conf['original_url_protection']);
        $imageId = isset($current['id']) && is_numeric($current['id']) ? (int) $current['id'] : 0;
        $fileBase = pathinfo($currentPath, PATHINFO_FILENAME);
        $fileDir = dirname($currentPath);
        $isRemote = function_exists('url_is_remote') && \url_is_remote($currentPath);

        $videos = [];
        if (strtolower($rawExt) === 'strm') {
            $strmUrl = StrmUrlValidator::readStrmFile($currentPath);
            if ($strmUrl !== null) {
                $videos[] = [
                    'src'        => $strmUrl,
                    'ext'        => $mimeType,
                    'resolution' => 'SD',
                ];
            }
        } else {
            if ($isProtected) {
                $primarySrc = \get_action_url($imageId, 'e', false);
            } else {
                $elementUrl = (isset($current['element_url']) && is_string($current['element_url']) && $current['element_url'] !== '')
                    ? $current['element_url']
                    : ($rootUrl . $currentPath);
                $primarySrc = self::embellishUrl($elementUrl);
            }
            $videos[] = [
                'src'        => $primarySrc,
                'ext'        => $mimeType,
                'resolution' => 'SD',
            ];
        }

        // Alternative representative streams: ONLY emit direct pwg_representative URLs when original_url_protection is OFF
        if (!$isProtected && !$isRemote && $fileBase !== '') {
            $seenReal = [];
            $repDir = $fileDir . '/pwg_representative';
            if (is_dir($repDir)) {
                $extraExts = MediaTypeRegistry::extraSourceExtensions();
                foreach (new DirectoryIterator($repDir) as $entry) {
                    if (!$entry->isFile()) {
                        continue;
                    }
                    $extLc = strtolower($entry->getExtension());
                    $base = $extLc !== ''
                        ? $entry->getBasename('.' . $entry->getExtension())
                        : $entry->getFilename();
                    if ($base === $fileBase && in_array($extLc, $extraExts, true)) {
                        $real = $entry->getRealPath();
                        if ($real !== false && !isset($seenReal[$real])) {
                            $seenReal[$real] = true;
                            $videos[] = [
                                'src'        => self::embellishUrl($rootUrl . $fileDir . '/pwg_representative/' . $entry->getFilename()),
                                'ext'        => MediaTypeRegistry::mimeTypeForExtension($extLc) ?? 'application/octet-stream',
                                'resolution' => 'SD',
                            ];
                        }
                    }
                }
            }
        }

        // HD video format: enforce BOTH $conf['enable_formats'] AND $user['enabled_high']
        $userEnabledHigh = isset($user['enabled_high']) && (
            $user['enabled_high'] === true
            || $user['enabled_high'] === 'true'
            || $user['enabled_high'] === 1
            || $user['enabled_high'] === '1'
        );
        if (
            defined('IMAGE_FORMAT_TABLE')
            && !empty($conf['enable_formats'])
            && $userEnabledHigh
            && $imageId > 0
        ) {
            $sdVideoExt = strtolower($rawExt);
            $hdVideoExtEsc = \pwg_db_real_escape_string('hd.' . $sdVideoExt);
            $query = 'SELECT format_id, ext FROM ' . IMAGE_FORMAT_TABLE
                . " WHERE image_id = {$imageId} AND LOWER(ext) = '{$hdVideoExtEsc}' LIMIT 1;";
            $formats = \query2array($query);

            if (count($formats) === 1 && is_array($formats[0]) && isset($formats[0]['ext']) && is_string($formats[0]['ext'])) {
                $formatId = isset($formats[0]['format_id']) && is_numeric($formats[0]['format_id'])
                    ? (int) $formats[0]['format_id']
                    : null;
                $hdSrc = $isProtected
                    ? \get_action_url($imageId, 'e', false, $formatId)
                    : self::embellishUrl(\original_to_format(\get_element_path($current), $formats[0]['ext']));
                $videos[] = [
                    'src'        => $hdSrc,
                    'ext'        => $mimeType,
                    'resolution' => 'HD',
                ];
            }
        }

        // Deterministic MP4-first iOS ordering via canonical MediaTypeRegistry::mimePriorityRank()
        if (count($videos) > 1) {
            usort($videos, static function (array $a, array $b): int {
                return MediaTypeRegistry::mimePriorityRank($a['ext']) <=> MediaTypeRegistry::mimePriorityRank($b['ext']);
            });
        }

        return $videos;
    }

    /**
     * Encodes player options for `<script type="application/json">` with strict HTML/script breakout escaping.
     *
     * @param array<string, mixed> $config
     */
    public static function encodePlayerConfig(array $config): string
    {
        return json_encode(
            $config,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Builds the complete Smarty template variable map for `template/vjs-player.tpl`.
     *
     * @param array<string, mixed>                    $current
     * @param array<string, mixed>                    $conf
     * @param array<string, mixed>                    $user
     * @param array<string, mixed>                    $page
     * @param ?array{max_height: int, max_width: int} $derivativeLimits
     * @return array<string, mixed>
     */
    public function build(
        array $current,
        array $conf,
        array $user = [],
        array $page = [],
        string $pluginDir = '',
        string $pluginRelPath = '',
        ?array $derivativeLimits = null,
    ): array {
        $pluginConfig = PluginConfig::fromRaw($conf['vjs_conf'] ?? null);
        $engine = self::resolveEngine($pluginConfig->player);

        $dims = self::computeDimensions(
            $current['width'] ?? 0,
            $current['height'] ?? 0,
            $pluginConfig->maxHeightInt(),
            $user['maxheight'] ?? null,
            $user['maxwidth'] ?? null,
            $pluginConfig->upscale,
            $pluginConfig->hasPlugin('zoomrotate'),
            $current['rotation'] ?? null,
        );

        $controls = $pluginConfig->controls;
        $autoplay = $pluginConfig->autoplay;
        $loop = $pluginConfig->loop;
        $preload = $pluginConfig->preload;
        if (!empty($page['slideshow'])) {
            $autoplay = true;
            $loop = false;
        }

        $rootUrl = function_exists('get_root_url') ? \get_root_url() : './';
        $relPath = $pluginRelPath !== ''
            ? $pluginRelPath
            : (defined('VIDEOJS_PATH') ? (string) VIDEOJS_PATH : 'plugins/piwigo-videojs/');
        $relPath = rtrim($relPath, '/') . '/';
        $videojsPath = self::embellishUrl($rootUrl . $relPath);

        $resolvedPluginDir = $pluginDir !== '' ? rtrim($pluginDir, '/\\') : dirname(__DIR__, 2);
        $language = $pluginConfig->language;
        $languageExists = ($language !== 'en' && is_file($resolvedPluginDir . '/video-js-7/lang/' . $language . '.js'));

        $rawCustomCss = (isset($conf['vjs_customcss']) && is_string($conf['vjs_customcss'])) ? $conf['vjs_customcss'] : '';
        $customCss = CssSanitizer::sanitize($rawCustomCss);

        $imageId = isset($current['id']) && is_numeric($current['id']) ? (int) $current['id'] : 0;
        $currentPath = isset($current['path']) && is_string($current['path']) ? $current['path'] : '';
        $isProtected = !empty($conf['original_url_protection']);

        $posterTarget = (isset($current['src_image']) && is_object($current['src_image']))
            ? $current['src_image']
            : $current;
        $posterUrl = \DerivativeImage::url(IMG_MEDIUM, $posterTarget);

        $videos = $this->buildSources($current, $conf, $user, $rootUrl);
        $subtitleTracks = $this->findSubtitles($currentPath, $language, $rootUrl, $isProtected);
        $primarySubtitle = $subtitleTracks[0] ?? null;

        $thumbnails = [];
        if (
            $pluginConfig->hasPlugin('thumbnails')
            && !$isProtected
            && $currentPath !== ''
            && !(function_exists('url_is_remote') && \url_is_remote($currentPath))
        ) {
            $thumbRotate = isset($current['rotation']) && is_numeric($current['rotation'])
                ? MetadataFormatter::piwigoCodeToCssCw((int) $current['rotation'])
                : 0;
            $thumbnails = self::findThumbnails(
                dirname($currentPath) . '/pwg_representative',
                pathinfo($currentPath, PATHINFO_FILENAME),
                $rootUrl,
                $thumbRotate,
            );
        }

        $watermark = $this->resolveWatermark($pluginConfig, $rootUrl);

        $derivMaxHeight = ($derivativeLimits !== null && $derivativeLimits['max_height'] > 0)
            ? $derivativeLimits['max_height']
            : $dims['deriv_max_height'];
        $derivMaxWidth = ($derivativeLimits !== null && $derivativeLimits['max_width'] > 0)
            ? $derivativeLimits['max_width']
            : $dims['deriv_max_width'];

        $rotationCw = isset($dims['zoomrotate']['rotate']) ? (int) $dims['zoomrotate']['rotate'] : 0;
        $rotationZoom = isset($dims['zoomrotate']['zoom']) ? (float) $dims['zoomrotate']['zoom'] : 1.0;

        $playerConfigJson = self::encodePlayerConfig([
            'domId'         => 'vjs-player-' . $imageId,
            'engine'        => $engine,
            'controls'      => $controls,
            'autoplay'      => $autoplay,
            'loop'          => $loop,
            'preload'       => $preload,
            'volume'        => $pluginConfig->volumeFloat(),
            'language'      => $language,
            'aspectRatio'   => $dims['width'] . ':' . $dims['height'],
            'rotationCw'    => $rotationCw,
            'rotationZoom'  => $rotationZoom,
            'playbackRates' => self::DEFAULT_PLAYBACK_RATES,
        ]);

        return [
            'PLAYER_ENGINE'       => $engine,
            'IMAGE_ID'            => $imageId,
            'WIDTH'               => $dims['width'],
            'HEIGHT'              => $dims['height'],
            'RATIO'               => $dims['padding_top_percent'],
            'DERIV_MAX_HEIGHT'    => $derivMaxHeight,
            'DERIV_MAX_WIDTH'     => $derivMaxWidth,
            'CONTROLS'            => $controls,
            'AUTOPLAY'            => $autoplay,
            'LOOP'                => $loop,
            'PRELOAD'             => $preload,
            'VJS_CONTROLS'        => $controls,
            'VJS_AUTOPLAY'        => $autoplay,
            'VJS_LOOP'            => $loop,
            'VJS_PRELOAD'         => $preload,
            'VIDEOJS_POSTER_URL'  => $posterUrl,
            'VIDEOJS_PATH'        => $videojsPath,
            'VIDEOJS_REL_PATH'    => $relPath,
            'VIDEOJS_LANG'        => $language,
            'VIDEOJS_LANG_EXISTS' => $languageExists,
            'VIDEOJS_SKIN'        => $pluginConfig->skin,
            'VIDEOJS_SKINCSS'     => PluginConfig::skinCssFile($pluginConfig->skin),
            'VIDEOJS_CUSTOMCSS'   => $customCss,
            'volume'              => $pluginConfig->volumeFloat(),
            'videos'              => $videos,
            'subtitles'           => $primarySubtitle,
            'subtitle_track'      => $primarySubtitle,
            'subtitle_tracks'     => $subtitleTracks,
            'thumbnails'          => $thumbnails,
            'zoomrotate'          => $dims['zoomrotate'],
            'watermark'           => $watermark,
            'PLAYER_CONFIG_JSON'  => $playerConfigJson,
        ];
    }

    /**
     * @return array<string, int|float|string>
     */
    private function resolveWatermark(PluginConfig $pluginConfig, string $rootUrl): array
    {
        if (!$pluginConfig->hasPlugin('watermark') || !class_exists(\ImageStdParams::class)) {
            return [];
        }
        $wm = \ImageStdParams::get_watermark();
        if ($wm === null) {
            return [];
        }
        $vars = get_object_vars($wm);
        if (!isset($vars['file']) || !is_string($vars['file']) || $vars['file'] === '') {
            return [];
        }

        return [
            'file'    => self::embellishUrl($rootUrl . $vars['file']),
            'xpos'    => isset($vars['xpos']) && is_numeric($vars['xpos']) ? (int) $vars['xpos'] : 0,
            'ypos'    => isset($vars['ypos']) && is_numeric($vars['ypos']) ? (int) $vars['ypos'] : 0,
            'xrepeat' => isset($vars['xrepeat']) && is_numeric($vars['xrepeat']) ? (int) $vars['xrepeat'] : 0,
            'opacity' => isset($vars['opacity']) && is_numeric($vars['opacity'])
                ? max(0.0, min(1.0, ((float) $vars['opacity']) / 100.0))
                : 1.0,
        ];
    }

    private static function embellishUrl(string $url): string
    {
        return function_exists('embellish_url') ? \embellish_url($url) : $url;
    }
}
