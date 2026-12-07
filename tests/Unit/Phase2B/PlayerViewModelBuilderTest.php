<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase2B;

use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use PiwigoVideoJs\Player\PlayerViewModelBuilder;
use PiwigoVideoJs\Player\PublicMetadataInjector;

final class PlayerViewModelBuilderTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir() . '/vjs_p2b_player_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
        PiwigoTestStubs::reset();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        PiwigoTestStubs::reset();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDir($path);
            }
        }
        @rmdir($dir);
    }

    public function testResolveEngineMapsLegacyAndCurrentConfigsDeterministically(): void
    {
        self::assertSame('videojs', PlayerViewModelBuilder::resolveEngine('vjs-7-player.tpl'));
        self::assertSame('videojs', PlayerViewModelBuilder::resolveEngine('vjs-6-player.tpl'));
        self::assertSame('videojs', PlayerViewModelBuilder::resolveEngine('vjs-5-player.tpl'));
        self::assertSame('videojs', PlayerViewModelBuilder::resolveEngine('vjs-4-player.tpl'));

        self::assertSame('html5', PlayerViewModelBuilder::resolveEngine('html5-player.tpl'));
        self::assertSame('html5', PlayerViewModelBuilder::resolveEngine('../../etc/passwd'));
        self::assertSame('html5', PlayerViewModelBuilder::resolveEngine(null));
        self::assertSame('html5', PlayerViewModelBuilder::resolveEngine(123));
        self::assertSame('vjs-player.tpl', PlayerViewModelBuilder::UNIFIED_TEMPLATE);
    }

    public function testResolveRenderTargetPrefersElementInfoAndFiltersNonVideos(): void
    {
        $globalPic = ['current' => ['id' => 1, 'path' => '/a/global.mp4']];
        $directInfo = ['id' => 2, 'path' => '/a/direct.MP4'];

        // Prefers explicit $elementInfo over global $picture
        self::assertSame($directInfo, PlayerViewModelBuilder::resolveRenderTarget($directInfo, $globalPic));

        // Supports wrapped ['current' => ...] elementInfo
        self::assertSame($directInfo, PlayerViewModelBuilder::resolveRenderTarget(['current' => $directInfo], $globalPic));

        // Falls back to global $picture['current'] only when $elementInfo is null
        self::assertSame($globalPic['current'], PlayerViewModelBuilder::resolveRenderTarget(null, $globalPic));
        self::assertNull(PlayerViewModelBuilder::resolveRenderTarget(null, []));

        // Skips regular photos (is_original() === true) and non-video extensions
        $origObj = new class {
            public function is_original(): bool
            {
                return true;
            }
        };
        self::assertNull(PlayerViewModelBuilder::resolveRenderTarget(['id' => 3, 'path' => '/a/clip.mp4', 'src_image' => $origObj], null));
        self::assertNull(PlayerViewModelBuilder::resolveRenderTarget(['id' => 4, 'path' => '/a/photo.jpg'], null));
    }

    public function testComputeDimensionsPreservesAllPhase1Guards(): void
    {
        // 1. Zero/invalid user maxheight must never divide by zero
        foreach (['0', 0, '', -50, 'invalid'] as $badMaxHeight) {
            $dims = PlayerViewModelBuilder::computeDimensions(1920, 1080, 720, $badMaxHeight, null, false);
            self::assertSame(1280, $dims['width']);
            self::assertSame(720, $dims['height']);
            self::assertSame(56.25, $dims['padding_top_percent']);
            self::assertSame(853, $dims['deriv_max_width']);
            self::assertSame(480, $dims['deriv_max_height']);
        }

        // 2. Non-positive or non-numeric width/height falls back to 853x480
        foreach ([[0, 0], [-10, 720], ['', ''], [null, null], ['abc', 'def']] as [$w, $h]) {
            $dims = PlayerViewModelBuilder::computeDimensions($w, $h, 720);
            self::assertSame(853, $dims['width']);
            self::assertSame(480, $dims['height']);
            self::assertGreaterThan(0.0, $dims['padding_top_percent']);
        }

        // 3. Upscale scales up cleanly with zero stdout
        ob_start();
        $upscaled = PlayerViewModelBuilder::computeDimensions(640, 360, 720, null, null, true);
        $stdout = ob_get_clean();
        self::assertSame('', $stdout);
        self::assertSame(1280, $upscaled['width']);
        self::assertSame(720, $upscaled['height']);

        // 4. Portrait aspect ratio vs padding_top_percent vs deriv_max_width separation
        $portrait = PlayerViewModelBuilder::computeDimensions(720, 1280, 720);
        self::assertSame(405, $portrait['width']);
        self::assertSame(720, $portrait['height']);
        self::assertSame(177.78, $portrait['padding_top_percent']);
        self::assertSame(270, $portrait['deriv_max_width']);

        // 5. User maxwidth clamping
        $clamped = PlayerViewModelBuilder::computeDimensions(1280, 720, 720, null, 640);
        self::assertSame(640, $clamped['width']);
        self::assertSame(360, $clamped['height']);

        // 6. ZoomRotate: 0 and 180 do NOT swap W/H; 90°/270° CCW->CW swap W/H and re-clamp
        $rot0 = PlayerViewModelBuilder::computeDimensions(1280, 720, 720, null, null, false, true, '0');
        self::assertSame([], $rot0['zoomrotate']);
        self::assertSame(1280, $rot0['width']);
        self::assertSame(720, $rot0['height']);

        $rot180 = PlayerViewModelBuilder::computeDimensions(1280, 720, 720, null, null, false, true, '2');
        self::assertSame(['rotate' => 180, 'zoom' => 1.0], $rot180['zoomrotate']);
        self::assertSame(1280, $rot180['width']);
        self::assertSame(720, $rot180['height']);

        $rot90Ccw = PlayerViewModelBuilder::computeDimensions(1280, 720, 720, null, null, false, true, '1');
        self::assertSame(['rotate' => 270, 'zoom' => 1.78], $rot90Ccw['zoomrotate']);
        self::assertSame(405, $rot90Ccw['width']);
        self::assertSame(720, $rot90Ccw['height']);

        $rot270Ccw = PlayerViewModelBuilder::computeDimensions(1280, 720, 720, null, null, false, true, '3');
        self::assertSame(['rotate' => 90, 'zoom' => 1.78], $rot270Ccw['zoomrotate']);
        self::assertSame(405, $rot270Ccw['width']);
        self::assertSame(720, $rot270Ccw['height']);
    }

    public function testFindThumbnailsIsBracketSafeAndSortsNumericallyWithoutMultisort(): void
    {
        self::assertSame('dir [[]2024[]]/clip [*][?]', PlayerViewModelBuilder::escapeGlobPattern('dir [2024]/clip *?'));

        $subDir = $this->tmpDir . '/trip-th_2025 [HDR]';
        $repDir = $subDir . '/pwg_representative';
        mkdir($repDir, 0775, true);

        $base = 'clip-th_1 [1080p]';
        file_put_contents($repDir . '/' . $base . '-th_12.jpg', 'img');
        file_put_contents($repDir . '/' . $base . '-th_5.jpg', 'img');
        file_put_contents($repDir . '/' . $base . '-th_5.png', 'img');
        file_put_contents($repDir . '/' . $base . '-th_1.5.jpg', 'img');
        file_put_contents($repDir . '/' . $base . '-th_0.jpeg', 'img');
        file_put_contents($repDir . '/' . $base . '-th_bad.txt', 'ignore');
        file_put_contents($repDir . '/other-th_1.jpg', 'ignore');

        $thumbs = PlayerViewModelBuilder::findThumbnails($repDir, $base, '/gallery/', 90);
        self::assertCount(5, $thumbs);
        self::assertSame([0.0, 1.5, 5.0, 5.0, 12.0], array_map(static fn(array $t): float => (float) $t['second'], $thumbs));
        self::assertSame(90, $thumbs[0]['rotate']);
        self::assertStringStartsWith('/gallery/', $thumbs[0]['source']);

        self::assertSame([], PlayerViewModelBuilder::findThumbnails($this->tmpDir . '/missing', $base));
        self::assertSame([], PlayerViewModelBuilder::findThumbnails($repDir, ''));
    }

    public function testFindSubtitlesDiscoversCaseInsensitiveAndMultiLanguageTracksAndRespectsProtection(): void
    {
        $subDir = $this->tmpDir . '/album [2025]';
        $repDir = $subDir . '/pwg_representative';
        mkdir($repDir, 0775, true);

        $videoPath = $subDir . '/movie [4k].mp4';
        file_put_contents($videoPath, 'mp4');
        file_put_contents($repDir . '/movie [4k].VTT', "WEBVTT\n");
        file_put_contents($repDir . '/movie [4k].fr.vtt', "WEBVTT\n");
        file_put_contents($repDir . '/movie [4k].zh-CN.VTT', "WEBVTT\n");
        file_put_contents($repDir . '/unrelated.vtt', "WEBVTT\n");

        $builder = new PlayerViewModelBuilder();
        $tracks = $builder->findSubtitles($videoPath, 'en', '/gallery/', false);

        self::assertCount(3, $tracks);
        self::assertSame('en', $tracks[0]['lang']);
        self::assertSame('en', $tracks[0]['srclang']);
        self::assertSame('EN', $tracks[0]['label']);
        self::assertStringEndsWith('/pwg_representative/movie [4k].VTT', $tracks[0]['src']);

        $langs = array_column($tracks, 'lang');
        self::assertSame(['en', 'fr', 'zh-CN'], $langs);
        self::assertSame(['EN', 'FR', 'ZH-CN'], array_column($tracks, 'label'));

        // original_url_protection hides direct pwg_representative subtitle URLs
        self::assertSame([], $builder->findSubtitles($videoPath, 'en', '/gallery/', true));
        // remote video path skips local filesystem probing
        self::assertSame([], $builder->findSubtitles('https://cdn.example.org/movie.mp4', 'en', '/gallery/', false));
    }

    public function testBuildSourcesOrdersMp4FirstValidatesStrmAndEnforcesProtectionAndEnabledHigh(): void
    {
        $repDir = $this->tmpDir . '/pwg_representative';
        mkdir($repDir, 0775, true);

        $ogvPath = $this->tmpDir . '/demo.ogv';
        file_put_contents($ogvPath, 'ogv');
        file_put_contents($repDir . '/demo.webm', 'webm');
        file_put_contents($repDir . '/demo.mp4', 'mp4');

        $builder = new PlayerViewModelBuilder();

        // 1. Unprotected: MP4-first iOS ordering
        $sources = $builder->buildSources(
            ['id' => 11, 'path' => $ogvPath, 'element_url' => '/gallery/demo.ogv'],
            ['original_url_protection' => false, 'enable_formats' => false],
            ['enabled_high' => 'false'],
            '/gallery/'
        );
        self::assertCount(3, $sources);
        self::assertSame(['video/mp4', 'video/webm', 'video/ogg'], array_column($sources, 'ext'));

        // 2. Protected + enabled_high=false: action.php stream only, no pwg_representative leak, no HD query
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$rootUrl = '/gallery/';
        $protectedSources = $builder->buildSources(
            ['id' => 12, 'path' => $ogvPath, 'element_url' => '/gallery/secret/demo.ogv'],
            ['original_url_protection' => true, 'enable_formats' => true],
            ['enabled_high' => 'false'],
            '/gallery/'
        );
        self::assertCount(1, $protectedSources);
        self::assertSame('/gallery/action.php?id=12&part=e', $protectedSources[0]['src']);
        self::assertSame([], PiwigoTestStubs::$queries);

        // 3. Protected + enabled_high=true: HD format routed via get_action_url($id, 'e', false, $formatId)
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$rootUrl = '/gallery/';
        PiwigoTestStubs::enqueueQueryResult([['format_id' => 777, 'ext' => 'hd.ogv']]);
        $hdSources = $builder->buildSources(
            ['id' => 12, 'path' => $ogvPath],
            ['original_url_protection' => true, 'enable_formats' => true],
            ['enabled_high' => 'true'],
            '/gallery/'
        );
        self::assertCount(2, $hdSources);
        self::assertSame(['SD', 'HD'], array_column($hdSources, 'resolution'));
        self::assertSame('/gallery/action.php?id=12&part=e&format=777', $hdSources[1]['src']);

        // 4. .strm validation: valid HTTPS accepted, malicious javascript:/private IP rejected
        $goodStrm = $this->tmpDir . '/channel.STRM';
        file_put_contents($goodStrm, "https://stream.example.org/live.m3u8\n");
        $strmSources = $builder->buildSources(['id' => 13, 'path' => $goodStrm], [], [], '/gallery/');
        self::assertCount(1, $strmSources);
        self::assertSame('https://stream.example.org/live.m3u8', $strmSources[0]['src']);
        self::assertSame('application/x-mpegURL', $strmSources[0]['ext']);

        $badStrm = $this->tmpDir . '/bad.strm';
        file_put_contents($badStrm, "http://169.254.169.254/latest/meta-data/\n");
        self::assertSame([], $builder->buildSources(['id' => 14, 'path' => $badStrm], [], [], '/gallery/'));
    }

    public function testBuildProducesCompleteViewModelAndXssSafePlayerConfigJson(): void
    {
        PiwigoTestStubs::$rootUrl = '/piwigo/';
        PiwigoTestStubs::$galleryHomeUrl = 'https://poisoned-host.invalid/';

        $repDir = $this->tmpDir . '/pwg_representative';
        mkdir($repDir, 0775, true);
        $videoPath = $this->tmpDir . '/sample.mp4';
        file_put_contents($videoPath, 'mp4');
        file_put_contents($repDir . '/sample.vtt', "WEBVTT\n");
        file_put_contents($repDir . '/sample-th_3.jpg', 'jpg');

        $builder = new PlayerViewModelBuilder();
        $vm = $builder->build(
            [
                'id'          => 42,
                'path'        => $videoPath,
                'element_url' => '/piwigo/galleries/sample.mp4',
                'width'       => 1920,
                'height'      => 1080,
                'rotation'    => 3,
            ],
            [
                'original_url_protection' => false,
                'vjs_conf'                => [
                    'player'     => 'vjs-5-player.tpl', // legacy maps to videojs
                    'max_height' => '720',
                    'preload'    => 'metadata',
                    'controls'   => true,
                    'autoplay'   => false,
                    'loop'       => true,
                    'volume'     => '0.6',
                    'language'   => 'zh-CN',
                    'upscale'    => false,
                    'plugins'    => [
                        'zoomrotate' => true,
                        'thumbnails' => true,
                        'watermark'  => false,
                        'resolution' => false,
                    ],
                    'metadata'   => true,
                ],
                'vjs_customcss' => '</style><svg onload=alert(1)>.vjs-player-shell{background:#111;}',
            ],
            ['enabled_high' => 'false'],
            ['slideshow' => true],
            $this->repoRoot,
            'plugins/piwigo-videojs/',
            ['max_height' => 600, 'max_width' => 800]
        );

        self::assertSame('videojs', $vm['PLAYER_ENGINE']);
        self::assertSame(42, $vm['IMAGE_ID']);
        self::assertSame(405, $vm['WIDTH']);
        self::assertSame(720, $vm['HEIGHT']);
        self::assertSame(177.78, $vm['RATIO']);
        self::assertSame(600, $vm['DERIV_MAX_HEIGHT']);
        self::assertSame(800, $vm['DERIV_MAX_WIDTH']);
        self::assertTrue($vm['CONTROLS']);
        self::assertTrue($vm['AUTOPLAY'], 'Slideshow mode must force autoplay=true');
        self::assertFalse($vm['LOOP'], 'Slideshow mode must force loop=false');
        self::assertSame('metadata', $vm['PRELOAD']);
        self::assertSame('/piwigo/plugins/piwigo-videojs/', $vm['VIDEOJS_PATH']);
        self::assertSame('plugins/piwigo-videojs/', $vm['VIDEOJS_REL_PATH']);
        self::assertStringNotContainsString('poisoned-host.invalid', $vm['VIDEOJS_PATH']);
        self::assertStringNotContainsString('poisoned-host.invalid', $vm['VIDEOJS_POSTER_URL']);
        self::assertSame('zh-CN', $vm['VIDEOJS_LANG']);
        self::assertTrue($vm['VIDEOJS_LANG_EXISTS']);
        self::assertStringNotContainsString('<svg', $vm['VIDEOJS_CUSTOMCSS']);
        self::assertStringNotContainsString('</style', $vm['VIDEOJS_CUSTOMCSS']);
        self::assertStringContainsString('.vjs-player-shell{background:#111;}', $vm['VIDEOJS_CUSTOMCSS']);
        self::assertCount(1, $vm['videos']);
        self::assertCount(1, $vm['subtitle_tracks']);
        self::assertIsArray($vm['subtitles']);
        self::assertCount(1, $vm['thumbnails']);

        // PLAYER_CONFIG_JSON must be valid JSON and contain hex-escaped HTML chars if any
        self::assertIsString($vm['PLAYER_CONFIG_JSON']);
        self::assertStringNotContainsString('<', $vm['PLAYER_CONFIG_JSON']);
        self::assertStringNotContainsString('>', $vm['PLAYER_CONFIG_JSON']);
        $cfg = json_decode($vm['PLAYER_CONFIG_JSON'], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('vjs-player-42', $cfg['domId']);
        self::assertSame('videojs', $cfg['engine']);
        self::assertTrue($cfg['controls']);
        self::assertTrue($cfg['autoplay']);
        self::assertFalse($cfg['loop']);
        self::assertSame('metadata', $cfg['preload']);
        self::assertSame(0.6, $cfg['volume']);
        self::assertSame('zh-CN', $cfg['language']);
        self::assertSame('405:720', $cfg['aspectRatio']);
        self::assertSame(90, $cfg['rotationCw']);
        self::assertSame([0.5, 1, 1.25, 1.5, 2], $cfg['playbackRates']);

        // Encoding helper must hex-escape script breakout characters (<, >, ', ", &)
        $encoded = PlayerViewModelBuilder::encodePlayerConfig(['test' => "</script><img src='x' alt=\"&\">"]);
        self::assertStringNotContainsString('</script>', $encoded);
        self::assertStringNotContainsString('<', $encoded);
        self::assertStringNotContainsString('>', $encoded);
        self::assertStringNotContainsString("'", $encoded);
        self::assertStringNotContainsString('&', $encoded);
        self::assertStringContainsString('\u003C\/script\u003E', $encoded);
    }

    public function testPublicMetadataInjectorHandlesExifAvailabilityEscapingAndOutOfRangeRotation(): void
    {
        $injector = new PublicMetadataInjector();
        $videoPath = $this->tmpDir . '/clip.mp4';
        $photoPath = $this->tmpDir . '/photo.jpg';
        file_put_contents($videoPath, 'mp4');
        file_put_contents($photoPath, 'jpg');

        $conf = ['show_exif' => true, 'vjs_conf' => ['metadata' => true]];

        // 1. Photos are never overridden
        self::assertFalse($injector->isMetadataAvailable(false, ['id' => 1, 'path' => $photoPath], $conf, [], 'piwigo_'));
        self::assertTrue($injector->isMetadataAvailable(true, ['id' => 1, 'path' => $photoPath], $conf, [], 'piwigo_'));

        // 2. Video with DB row -> true; without DB row -> false
        PiwigoTestStubs::enqueueQueryResult([['id' => 10]]);
        self::assertTrue($injector->isMetadataAvailable(false, ['id' => 10, 'path' => $videoPath], $conf, [], 'piwigo_'));
        PiwigoTestStubs::enqueueQueryResult([]);
        self::assertFalse($injector->isMetadataAvailable(false, ['id' => 10, 'path' => $videoPath], $conf, [], 'piwigo_'));

        // 3. loadVideoMetadata & formatExifData guard out-of-range rotation codes and PHP object injection
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([[
            'id'       => 10,
            'metadata' => 'a:4:{s:5:"width";i:1280;s:6:"height";i:720;s:8:"rotation";i:99;s:4:"evil";O:8:"stdClass":0:{}}',
        ]]);
        $formatted = $injector->formatExifData(null, ['current' => ['id' => 10, 'path' => $videoPath]], $conf, 'piwigo_');
        self::assertIsArray($formatted);
        self::assertSame('1280x720', $formatted['Resolution']);
        self::assertSame('0°', $formatted['rotation']);
        self::assertArrayNotHasKey('evil', $formatted);

        // 4. buildPublicMetadataSection filters warning/error and escapes BOTH keys and values
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([[
            'id'       => 10,
            'metadata' => json_encode([
                'Title'             => '<script>alert(1)</script>',
                'Key<img onerror=1>' => '"quoted" & <tag>',
                'warning'           => 'internal warning',
                'ERROR'             => 'internal error',
                'rotation'          => 3,
            ]),
        ]]);

        // Missing ?metadata query param returns null
        self::assertNull($injector->buildPublicMetadataSection([], $conf, ['current' => ['id' => 10, 'path' => $videoPath]], 'piwigo_'));

        $section = $injector->buildPublicMetadataSection(['metadata' => ''], $conf, ['current' => ['id' => 10, 'path' => $videoPath]], 'piwigo_');
        self::assertNotNull($section);
        self::assertSame('VideoJS Metadata', $section['TITLE']);
        self::assertArrayNotHasKey('warning', $section['LINES']);
        self::assertArrayNotHasKey('ERROR', $section['LINES']);
        self::assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $section['LINES']['Title']);
        self::assertSame('&quot;quoted&quot; &amp; &lt;tag&gt;', $section['LINES']['Key&lt;img onerror=1&gt;']);
        self::assertSame('270°', $section['LINES']['rotation']);
    }

    public function testStandaloneAutoloaderLoadsPlayerClassesWithoutComposer(): void
    {
        $script = sprintf(
            'define("PHPWG_ROOT_PATH", %s);'
            . ' require_once %s;'
            . ' $ok = class_exists(PiwigoVideoJs\Player\PlayerViewModelBuilder::class)'
            . '   && class_exists(PiwigoVideoJs\Player\PublicMetadataInjector::class);'
            . ' echo $ok ? "OK" : "FAIL";',
            var_export($this->repoRoot . '/', true),
            var_export($this->repoRoot . '/include/autoload.php', true)
        );
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-r', $script], $descriptors, $pipes, $this->repoRoot);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        self::assertSame(0, $exitCode, 'Standalone autoload failed: ' . $stderr);
        self::assertSame('', $stderr);
        self::assertSame('OK', $stdout);
    }
}
