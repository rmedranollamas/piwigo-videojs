<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase1;

use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use VjsSyncOptions;

/**
 * Lightweight recording Smarty Template stand-in for Phase 1 Core & Admin tests.
 */
final class Phase1TemplateStub
{
    /** @var array<string, string> */
    public array $filenames = [];

    /** @var array<string, mixed> */
    public array $vars = [];

    /** @var array<string, list<mixed>> */
    public array $appended = [];

    /** @var array<string, string> */
    public array $handleVars = [];

    public function set_filename(string $handle, string $filename): void
    {
        $this->filenames[$handle] = $filename;
    }

    /**
     * @param array<string, string> $map
     */
    public function set_filenames(array $map): void
    {
        foreach ($map as $handle => $filename) {
            $this->filenames[$handle] = $filename;
        }
    }

    public function assign(string|array $key, mixed $value = null): void
    {
        if (is_array($key)) {
            foreach ($key as $k => $v) {
                $this->vars[(string) $k] = $v;
            }
            return;
        }
        $this->vars[$key] = $value;
    }

    public function append(string $key, mixed $value): void
    {
        $this->appended[$key][] = $value;
    }

    public function assign_var_from_handle(string $var, string $handle): void
    {
        $this->handleVars[$var] = $handle;
    }

    public function parse(string $handle, bool $return = false): string
    {
        return '<!-- rendered:' . ($this->filenames[$handle] ?? $handle) . ' -->';
    }

    public function delete_compiled_templates(): void
    {
    }
}

/**
 * TDD regression suite for Phase 1 Core Engine, Templates, Admin Workflows & PHP 8.3 Stability.
 * Covers: BUG-CORE-001..022, BUG-CORE-037, BUG-CORE-040, BUG-ADMIN-001, 004, 005, 007, 008, 009,
 *         011, 012, 014, BUG-MISSED-003, 004, 007, 008, PS-008, PS-009, PS-014.
 */
final class CoreAndAdminStabilityTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir() . '/vjs_p1_core_admin_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);

        PiwigoTestStubs::reset();

        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        $_SESSION = [];

        $GLOBALS['prefixeTable'] = 'piwigo_';
        $GLOBALS['page'] = ['infos' => [], 'errors' => [], 'warnings' => [], 'slideshow' => false];
        $GLOBALS['user'] = ['enabled_high' => 'false'];
        $GLOBALS['picture'] = [];
        $GLOBALS['conf'] = [
            'enable_synchronization'  => true,
            'enable_formats'          => false,
            'original_url_protection' => false,
            'show_exif'               => true,
            'show_exif_fields'        => ['Make', 'Model', 'DateTimeOriginal', 'COMPUTED;ApertureFNumber'],
            'file_ext'                => ['jpg', 'png'],
            'vjs_conf'                => [
                'skin'       => 'vjs-default-skin',
                'max_height' => '720',
                'preload'    => 'auto',
                'controls'   => true,
                'autoplay'   => false,
                'loop'       => false,
                'volume'     => '1',
                'language'   => 'en',
                'upscale'    => false,
                'plugins'    => [
                    'zoomrotate' => false,
                    'thumbnails' => false,
                    'watermark'  => false,
                    'resolution' => false,
                ],
                'player'     => 'vjs-7-player.tpl',
                'metadata'   => true,
            ],
            'vjs_sync'      => (new VjsSyncOptions())->toPersistedArray(),
            'vjs_customcss' => '',
        ];
        $GLOBALS['template'] = new Phase1TemplateStub();

        require_once $this->repoRoot . '/main.inc.php';
        require_once $this->repoRoot . '/admin/admin_boot.php';
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            $this->removeDirRecursive($this->tmpDir);
        }
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        $_SESSION = [];
        PiwigoTestStubs::reset();
    }

    private function removeDirRecursive(string $dir): void
    {
        $entries = scandir($dir);
        if (!is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function includeAdminFile(string $relativePath): void
    {
        global $template, $conf, $lang, $page, $prefixeTable, $user, $picture;
        $lang = [];
        include $this->repoRoot . '/' . ltrim($relativePath, '/');
    }

    public function testMainIncRegistersBeginDeleteElementsUnconditionallyAndDropsIntegerEventArgs(): void
    {
        // 1. Run main.inc.php in a clean PHP process WITHOUT IN_ADMIN (simulating ws.php)
        $script = sprintf(
            'require %s; require %s; echo json_encode(PiwigoTestStubs::$eventHandlers);',
            var_export($this->repoRoot . '/tests/bootstrap.php', true),
            var_export($this->repoRoot . '/main.inc.php', true)
        );
        $cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script);
        $output = [];
        $exitCode = 0;
        exec($cmd, $output, $exitCode);

        self::assertSame(0, $exitCode, 'Subprocess loading main.inc.php without IN_ADMIN must succeed');
        $handlers = json_decode(implode("\n", $output), true);
        self::assertIsArray($handlers);

        $deleteHandlers = array_values(array_filter(
            $handlers,
            static fn(array $h): bool => ($h['event'] ?? '') === 'begin_delete_elements'
                && ($h['callback'] ?? '') === 'vjs_begin_delete_elements'
        ));
        self::assertCount(
            1,
            $deleteHandlers,
            'main.inc.php must register begin_delete_elements unconditionally (even outside IN_ADMIN for ws.php)'
        );

        // No handler registered by main.inc.php may pass an integer 4th ($include_path) arg (BUG-CORE-037)
        foreach ($handlers as $h) {
            self::assertFalse(
                is_int($h['includePath'] ?? null),
                sprintf('Event %s -> %s must not pass integer $include_path', (string) ($h['event'] ?? ''), (string) ($h['callback'] ?? ''))
            );
        }

        // 2. admin_boot.php must NOT duplicate begin_delete_elements registration
        $bootCode = (string) file_get_contents($this->repoRoot . '/admin/admin_boot.php');
        self::assertStringNotContainsString(
            'begin_delete_elements',
            $bootCode,
            'admin/admin_boot.php should not duplicate begin_delete_elements now registered in main.inc.php'
        );

        // 3. Static audit: zero WordPress-style integer 4th args in add_event_handler across all owned PHP files (BUG-MISSED-008)
        foreach (['main.inc.php', 'admin/admin_boot.php', 'admin/admin_batchmanager.php'] as $relPath) {
            $code = (string) file_get_contents($this->repoRoot . '/' . $relPath);
            self::assertDoesNotMatchRegularExpression(
                '/add_event_handler\s*\(\s*[^,]+,\s*[^,]+,\s*[^,]+,\s*\d+\s*\)/',
                $code,
                "{$relPath} must not pass integer 4th argument to add_event_handler() (BUG-CORE-037 / BUG-MISSED-008)"
            );
        }
    }

    public function testComputePlayerDimensionsGuardsDivisionByZeroUpscaleMaxWidthAndDerivFallback(): void
    {
        self::assertTrue(
            function_exists('vjs_compute_player_dimensions'),
            'Pure helper vjs_compute_player_dimensions() must exist for PHPUnit sizing coverage'
        );

        // 1. user maxheight = '0', 0, '', negative, non-numeric must NEVER divide by zero (BUG-CORE-001)
        foreach (['0', 0, '', -100, 'invalid'] as $badMaxHeight) {
            $dims = vjs_compute_player_dimensions(1920, 1080, 720, $badMaxHeight, null, false);
            self::assertSame(1280, $dims['width']);
            self::assertSame(720, $dims['height']);
            self::assertSame(56.25, $dims['padding_top_percent']);
            self::assertSame(853, $dims['deriv_max_width'], '16:9 fallback deriv_max_width must be 853px, not 27000px');
        }

        // 2. user maxwidth = '0' / '' ignored; positive maxwidth clamps cleanly without dividing by zero
        $ignoredMaxW = vjs_compute_player_dimensions(1280, 720, 720, null, '0', false);
        self::assertSame(1280, $ignoredMaxW['width']);
        self::assertSame(720, $ignoredMaxW['height']);

        $clampedMaxW = vjs_compute_player_dimensions(1280, 720, 720, null, 640, false);
        self::assertSame(640, $clampedMaxW['width']);
        self::assertSame(360, $clampedMaxW['height']);

        // 3. Missing, zero, empty string, negative, or non-numeric width/height falls back to 853x480
        foreach ([[0, 0], ['', ''], [-10, 720], [null, null], ['abc', 'def']] as [$w, $h]) {
            $dims = vjs_compute_player_dimensions($w, $h, 720, null, null, false);
            self::assertSame(853, $dims['width']);
            self::assertSame(480, $dims['height']);
            self::assertGreaterThan(0.0, $dims['padding_top_percent']);
        }

        // 4. Extreme portrait ratio 1x4800 must floor width at >= 1 (no DivisionByZeroError)
        $extreme = vjs_compute_player_dimensions(1, 4800, 480, null, null, false);
        self::assertGreaterThanOrEqual(1, $extreme['width']);
        self::assertSame(480, $extreme['height']);

        // 5. Upscale true vs false
        $noUpscale = vjs_compute_player_dimensions(640, 360, 720, null, null, false);
        self::assertSame(640, $noUpscale['width']);
        self::assertSame(360, $noUpscale['height']);

        $withUpscale = vjs_compute_player_dimensions(640, 360, 720, null, null, true);
        self::assertSame(1280, $withUpscale['width']);
        self::assertSame(720, $withUpscale['height']);

        // 6. Portrait 9:16 video fallback deriv_max_width must be 270px (NOT 177.78 * 480 = 85334px!)
        $portrait = vjs_compute_player_dimensions(720, 1280, 720, null, null, false);
        self::assertSame(405, $portrait['width']);
        self::assertSame(720, $portrait['height']);
        self::assertSame(177.78, $portrait['padding_top_percent']);
        self::assertSame(270, $portrait['deriv_max_width']);

        // 7. End-to-end vjs_render_media with upscale=true emits ZERO stdout (BUG-CORE-004)
        $videoPath = $this->tmpDir . '/small.mp4';
        file_put_contents($videoPath, 'mp4');
        $GLOBALS['conf']['vjs_conf']['upscale'] = true;
        $GLOBALS['conf']['vjs_conf']['max_height'] = '720';
        $GLOBALS['user'] = ['enabled_high' => 'false', 'maxheight' => '0', 'maxwidth' => ''];
        $GLOBALS['template'] = new Phase1TemplateStub();

        ob_start();
        vjs_render_media('', [
            'id'     => 10,
            'path'   => $videoPath,
            'width'  => 640,
            'height' => 360,
        ]);
        $stdout = ob_get_clean();

        self::assertSame('', $stdout, 'vjs_render_media() must produce ZERO stdout (no print UPSCALE debug leak)');
        self::assertSame(1280, $GLOBALS['template']->vars['WIDTH']);
        self::assertSame(720, $GLOBALS['template']->vars['HEIGHT']);
        self::assertSame(853, $GLOBALS['template']->vars['DERIV_MAX_WIDTH']);

        // Static check: no print 'UPSCALE' in main.inc.php
        $mainCode = (string) file_get_contents($this->repoRoot . '/main.inc.php');
        self::assertStringNotContainsString('UPSCALE', $mainCode);
    }

    public function testZoomRotateOnlySwapsFor90And270AndConvertsPiwigoCcwToCssCw(): void
    {
        self::assertTrue(function_exists('vjs_piwigo_code_to_css_cw'));
        self::assertSame(0, vjs_piwigo_code_to_css_cw(0));
        self::assertSame(270, vjs_piwigo_code_to_css_cw(1)); // 90° CCW -> 270° CSS CW
        self::assertSame(180, vjs_piwigo_code_to_css_cw(2)); // 180° -> 180° CSS CW
        self::assertSame(90, vjs_piwigo_code_to_css_cw(3));  // 270° CCW -> 90° CSS CW

        $videoPath = $this->tmpDir . '/rot.mp4';
        file_put_contents($videoPath, 'mp4');
        $GLOBALS['conf']['vjs_conf']['plugins']['zoomrotate'] = true;
        $GLOBALS['conf']['vjs_conf']['max_height'] = '720';

        // 1. String '0' rotation (MySQL row value) must NOT trigger ZoomRotate or swap W/H! (BUG-CORE-016)
        $GLOBALS['template'] = new Phase1TemplateStub();
        vjs_render_media('', ['id' => 1, 'path' => $videoPath, 'width' => 1280, 'height' => 720, 'rotation' => '0']);
        self::assertSame([], $GLOBALS['template']->vars['zoomrotate']);
        self::assertSame(1280, $GLOBALS['template']->vars['WIDTH']);
        self::assertSame(720, $GLOBALS['template']->vars['HEIGHT']);

        // 2. Code '2' (180°) must NOT swap W/H and must use zoom = 1.0
        $GLOBALS['template'] = new Phase1TemplateStub();
        vjs_render_media('', ['id' => 2, 'path' => $videoPath, 'width' => 1280, 'height' => 720, 'rotation' => '2']);
        self::assertSame(['rotate' => 180, 'zoom' => 1.0], $GLOBALS['template']->vars['zoomrotate']);
        self::assertSame(1280, $GLOBALS['template']->vars['WIDTH']);
        self::assertSame(720, $GLOBALS['template']->vars['HEIGHT']);

        // 3. Code '1' (90° CCW -> CSS 270° CW) swaps W/H and re-clamps height <= max_height (720)
        $GLOBALS['template'] = new Phase1TemplateStub();
        vjs_render_media('', ['id' => 3, 'path' => $videoPath, 'width' => 1280, 'height' => 720, 'rotation' => '1']);
        self::assertSame(270, $GLOBALS['template']->vars['zoomrotate']['rotate']);
        self::assertSame(1.78, $GLOBALS['template']->vars['zoomrotate']['zoom']);
        self::assertSame(405, $GLOBALS['template']->vars['WIDTH']);
        self::assertSame(720, $GLOBALS['template']->vars['HEIGHT']);
        self::assertSame(270, $GLOBALS['template']->vars['DERIV_MAX_WIDTH']);

        // 4. Code '3' (270° CCW -> CSS 90° CW) swaps W/H and re-clamps height <= max_height (720)
        $GLOBALS['template'] = new Phase1TemplateStub();
        vjs_render_media('', ['id' => 4, 'path' => $videoPath, 'width' => 1280, 'height' => 720, 'rotation' => '3']);
        self::assertSame(90, $GLOBALS['template']->vars['zoomrotate']['rotate']);
        self::assertSame(1.78, $GLOBALS['template']->vars['zoomrotate']['zoom']);
        self::assertSame(405, $GLOBALS['template']->vars['WIDTH']);
        self::assertSame(720, $GLOBALS['template']->vars['HEIGHT']);
    }

    public function testThumbnailDiscoveryEscapesGlobBracketsHandlesThInPathAndAvoidsMultisortValueError(): void
    {
        self::assertTrue(function_exists('vjs_escape_glob_pattern'));
        self::assertSame('dir [[]2024[]]/clip [*][?]', vjs_escape_glob_pattern('dir [2024]/clip *?'));

        $subDir = $this->tmpDir . '/my-th_album [2024]';
        $repDir = $subDir . '/pwg_representative';
        mkdir($repDir, 0775, true);

        $base = 'holiday-th_2024 [1080p]';
        $videoPath = $subDir . '/' . $base . '.mp4';
        file_put_contents($videoPath, 'mp4');

        // Duplicate second (5.jpg + 5.png), float seconds (1.5, 1.8), out-of-order (10, 0), and noise files
        file_put_contents($repDir . '/' . $base . '-th_10.jpg', 'img');
        file_put_contents($repDir . '/' . $base . '-th_5.jpg', 'img');
        file_put_contents($repDir . '/' . $base . '-th_5.png', 'img');
        file_put_contents($repDir . '/' . $base . '-th_1.8.jpg', 'img');
        file_put_contents($repDir . '/' . $base . '-th_1.5.jpg', 'img');
        file_put_contents($repDir . '/' . $base . '-th_0.jpeg', 'img');
        file_put_contents($repDir . '/' . $base . '-th_bad.txt', 'ignore');
        file_put_contents($repDir . '/unrelated-th_2.jpg', 'ignore');

        $GLOBALS['conf']['vjs_conf']['plugins']['thumbnails'] = true;
        $GLOBALS['template'] = new Phase1TemplateStub();

        vjs_render_media('', [
            'id'       => 20,
            'path'     => $videoPath,
            'width'    => 1280,
            'height'   => 720,
            'rotation' => 0,
        ]);

        $thumbs = $GLOBALS['template']->vars['thumbnails'];
        self::assertCount(6, $thumbs, 'All 6 valid image thumbnails must be discovered despite [] and -th_ in path');
        $seconds = array_map(static fn(array $t): float => (float) $t['second'], $thumbs);
        self::assertSame([0.0, 1.5, 1.8, 5.0, 5.0, 10.0], $seconds);

        // Static check: no array_multisort in main.inc.php or admin_photo.php
        self::assertStringNotContainsString('array_multisort', (string) file_get_contents($this->repoRoot . '/main.inc.php'));
        self::assertStringNotContainsString('array_multisort', (string) file_get_contents($this->repoRoot . '/admin/admin_photo.php'));
    }

    public function testRenderMediaDoesNotShadowElementInfoWithGlobalPicture(): void
    {
        $videoA = $this->tmpDir . '/video_a.mp4';
        $videoB = $this->tmpDir . '/video_b.mp4';
        file_put_contents($videoA, 'a');
        file_put_contents($videoB, 'b');

        $GLOBALS['picture'] = [
            'current' => [
                'id'          => 101,
                'path'        => $videoA,
                'element_url' => '/galleries/video_a.mp4',
                'width'       => 1280,
                'height'      => 720,
            ],
        ];
        $GLOBALS['template'] = new Phase1TemplateStub();

        // Passing $videoB as $element_info must render Video B, NOT shadowed global Video A (BUG-CORE-005)
        vjs_render_media('', [
            'id'          => 202,
            'path'        => $videoB,
            'element_url' => '/galleries/video_b.mp4',
            'width'       => 1920,
            'height'      => 1080,
        ]);
        self::assertSame('/galleries/video_b.mp4', $GLOBALS['template']->vars['videos'][0]['src']);

        // Existing non-empty $content from higher-priority plugin must be preserved untouched
        self::assertSame('<existing-player/>', vjs_render_media('<existing-player/>', ['id' => 202, 'path' => $videoB]));

        // Calling with null $element_info and empty global $picture must not throw TypeError
        $GLOBALS['picture'] = [];
        self::assertSame('', vjs_render_media('', null));
    }

    public function testFormatExifDataMetadataAvailableAndPublicMetadataInjection(): void
    {
        $videoPath = $this->tmpDir . '/posterless.mp4';
        $photoPath = $this->tmpDir . '/photo.jpg';
        file_put_contents($videoPath, 'mp4');
        file_put_contents($photoPath, 'jpg');

        // 1. vjs_format_exif_data handles $exif === null (PNG/posterless video), normalizes Resolution, guards string rotation (BUG-CORE-006)
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([[
            'id'       => 50,
            'metadata' => json_encode([
                'width'        => 1920,
                'height'       => 1080,
                'Duration'     => '00:01:23.000',
                'VideoCodecID' => 'avc1',
                'rotation'     => 3,
                'resolution'   => '1920x1080',
            ]),
        ]]);
        $GLOBALS['picture'] = ['current' => ['id' => 50, 'path' => $videoPath]];
        $GLOBALS['conf']['vjs_conf']['metadata'] = true;

        $formatted = vjs_format_exif_data(null, $videoPath, []);
        self::assertIsArray($formatted, 'vjs_format_exif_data() must initialize array when $exif is null');
        self::assertSame('1920x1080', $formatted['Resolution'] ?? null);
        self::assertArrayNotHasKey('resolution', $formatted, 'Lowercase resolution must be normalized to Resolution');
        self::assertSame('270°', $formatted['rotation']);
        self::assertSame('00:01:23.000', $formatted['Duration']);

        // Already-formatted non-numeric rotation string must NOT throw PHP 8 TypeError
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([[
            'id'       => 50,
            'metadata' => json_encode(['rotation' => '90°', 'Title' => 'Clip']),
        ]]);
        $formattedStrRot = vjs_format_exif_data(null, $videoPath, []);
        self::assertSame('90°', $formattedStrRot['rotation']);

        // 2. $conf['vjs_conf']['metadata'] = false gates vjs_format_exif_data()
        PiwigoTestStubs::reset();
        $GLOBALS['conf']['vjs_conf']['metadata'] = false;
        self::assertNull(vjs_format_exif_data(null, $videoPath, []));
        self::assertSame([], PiwigoTestStubs::$queries, 'Disabled metadata setting must skip DB lookup');

        // 3. vjs_metadata_available() (BUG-CORE-007)
        $GLOBALS['conf']['vjs_conf']['metadata'] = true;
        $GLOBALS['conf']['show_exif'] = true;

        // Regular photo: preserves $show_metadata (must NOT return 1 when false!)
        self::assertFalse(vjs_metadata_available(false, ['id' => 1, 'path' => $photoPath]));
        self::assertTrue(vjs_metadata_available(true, ['id' => 1, 'path' => $photoPath]));

        // Video with metadata=false -> false
        $GLOBALS['conf']['vjs_conf']['metadata'] = false;
        self::assertFalse(vjs_metadata_available(false, ['id' => 50, 'path' => $videoPath]));

        // Video with metadata=true and DB row present -> true
        PiwigoTestStubs::reset();
        $GLOBALS['conf']['vjs_conf']['metadata'] = true;
        PiwigoTestStubs::enqueueQueryResult([['id' => 50]]);
        self::assertTrue(vjs_metadata_available(false, ['id' => 50, 'path' => $videoPath]));

        // Video with metadata=true and NO DB row -> false
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([]);
        self::assertFalse(vjs_metadata_available(false, ['id' => 51, 'path' => $videoPath]));

        // Explicit $conf['show_exif'] = false -> false for videos
        PiwigoTestStubs::reset();
        $GLOBALS['conf']['show_exif'] = false;
        self::assertFalse(vjs_metadata_available(false, ['id' => 50, 'path' => $videoPath]));

        // 4. Public video metadata injection via loc_end_picture (BUG-MISSED-004)
        self::assertTrue(function_exists('vjs_loc_end_picture'));
        PiwigoTestStubs::reset();
        $GLOBALS['conf']['show_exif'] = true;
        $GLOBALS['conf']['vjs_conf']['metadata'] = true;
        $GLOBALS['conf']['show_exif_fields'] = ['Make', 'Model']; // Default narrow EXIF list
        $GLOBALS['picture'] = ['current' => ['id' => 50, 'path' => $videoPath]];
        $GLOBALS['template'] = new Phase1TemplateStub();
        $_GET['metadata'] = '';
        PiwigoTestStubs::enqueueQueryResult([[
            'id'       => 50,
            'metadata' => json_encode([
                'width'        => 1920,
                'height'       => 1080,
                'Duration'     => '00:02:15.500',
                'VideoCodecID' => 'hev1',
                'HDR'          => 'HDR10 (PQ)',
            ]),
        ]]);

        vjs_loc_end_picture();

        self::assertNotEmpty($GLOBALS['template']->appended['metadata'] ?? [], 'VideoJS metadata block must be appended on ?metadata');
        $lines = $GLOBALS['template']->appended['metadata'][0]['LINES'];
        self::assertSame('00:02:15.500', $lines['Duration'] ?? null);
        self::assertSame('1920x1080', $lines['Resolution'] ?? null);
        self::assertSame('hev1', $lines['VideoCodecID'] ?? null);
        self::assertSame('HDR10 (PQ)', $lines['HDR'] ?? null);

        // Disabled metadata flag suppresses public injection
        $GLOBALS['conf']['vjs_conf']['metadata'] = false;
        $GLOBALS['template'] = new Phase1TemplateStub();
        vjs_loc_end_picture();
        self::assertArrayNotHasKey('metadata', $GLOBALS['template']->appended);
    }

    public function testCaseInsensitiveStrmMp4FirstOrderingSubtitlesAndIsoLanguage(): void
    {
        // 1. Uppercase .STRM works cleanly without die() (BUG-CORE-003)
        $upperStrm = $this->tmpDir . '/LIVE.STRM';
        file_put_contents($upperStrm, "https://cdn.example.org/stream/index.m3u8\n");
        $GLOBALS['template'] = new Phase1TemplateStub();
        vjs_render_media('', ['id' => 30, 'path' => $upperStrm, 'width' => 1280, 'height' => 720]);
        self::assertCount(1, $GLOBALS['template']->vars['videos']);
        self::assertSame('https://cdn.example.org/stream/index.m3u8', $GLOBALS['template']->vars['videos'][0]['src']);
        self::assertSame('application/x-mpegURL', $GLOBALS['template']->vars['videos'][0]['ext']);

        // Missing .STRM never calls die()
        self::assertFalse(vjs_read_strm($this->tmpDir . '/NONEXISTENT.STRM'));

        // 2. MP4-first iOS ordering preserved even when webm/ogg filenames sort alphabetically earlier (BUG-CORE-017)
        $repDir = $this->tmpDir . '/pwg_representative';
        mkdir($repDir, 0775, true);
        $mainOgg = $this->tmpDir . '/clip.ogv';
        file_put_contents($mainOgg, 'ogv');
        file_put_contents($repDir . '/clip.webm', 'webm');
        file_put_contents($repDir . '/clip.mp4', 'mp4');
        file_put_contents($repDir . '/clip.VTT', "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nHello\n");

        $GLOBALS['conf']['vjs_conf']['language'] = 'zh-CN';
        $GLOBALS['template'] = new Phase1TemplateStub();
        vjs_render_media('', [
            'id'          => 31,
            'path'        => $mainOgg,
            'element_url' => '/galleries/aaa_clip.ogv',
            'width'       => 1280,
            'height'      => 720,
        ]);

        $videos = $GLOBALS['template']->vars['videos'];
        self::assertCount(3, $videos);
        self::assertSame('video/mp4', $videos[0]['ext'], 'MP4 must come first for iOS compatibility');
        self::assertSame('video/webm', $videos[1]['ext']);
        self::assertSame('video/ogg', $videos[2]['ext']);

        // 3. Subtitles structured array (including uppercase .VTT) + ISO language template vars (BUG-CORE-010, BUG-CORE-011)
        $subtitles = $GLOBALS['template']->vars['subtitles'];
        self::assertIsArray($subtitles, '$subtitles must be structured array, not raw HTML');
        self::assertStringEndsWith('clip.VTT', $subtitles['src']);
        self::assertSame('zh-CN', $subtitles['srclang']);
        self::assertSame('ZH-CN', $subtitles['label']);
        self::assertSame('zh-CN', $GLOBALS['template']->vars['VIDEOJS_LANG']);
        self::assertTrue($GLOBALS['template']->vars['VIDEOJS_LANG_EXISTS']);

        // 4. Legacy numeric language index safely falls back to 'en'
        $GLOBALS['conf']['vjs_conf']['language'] = '7';
        $GLOBALS['template'] = new Phase1TemplateStub();
        vjs_render_media('', ['id' => 32, 'path' => $mainOgg, 'width' => 1280, 'height' => 720]);
        self::assertSame('en', $GLOBALS['template']->vars['VIDEOJS_LANG']);
        self::assertFalse($GLOBALS['template']->vars['VIDEOJS_LANG_EXISTS']);
    }

    public function testPlayerTemplatesFixFullscreenSubtitlesLanguageAndHtml5Volume(): void
    {
        $vjs7 = (string) file_get_contents($this->repoRoot . '/template/vjs-7-player.tpl');
        $html5 = (string) file_get_contents($this->repoRoot . '/template/html5-player.tpl');

        // 1. Video.js 7 fullscreen reset & scoped .vjs-fluid (BUG-CORE-013)
        self::assertMatchesRegularExpression('/\.video-js\.vjs-fullscreen\s*\{[^}]*max-width:\s*none\s*!important/s', $vjs7);
        self::assertMatchesRegularExpression('/\.video-js\.vjs-fullscreen\s*\{[^}]*max-height:\s*none\s*!important/s', $vjs7);
        self::assertMatchesRegularExpression('/\.video-js\.vjs-fullscreen\s*\{[^}]*height:\s*100%\s*!important/s', $vjs7);
        self::assertMatchesRegularExpression('/\.video-js\.vjs-fullscreen\s*\{[^}]*padding-top:\s*0\s*!important/s', $vjs7);
        self::assertStringContainsString('.video-js.vjs-fluid:not(.vjs-fullscreen)', $vjs7);
        self::assertStringNotContainsString('data-setup=', $vjs7, 'Avoid double initialization with videojs() JS call');

        // 2. Subtitles rendered when {$subtitles} is non-empty, with valid void <track> (no </track>) (BUG-CORE-010)
        foreach (['vjs-7-player.tpl' => $vjs7, 'html5-player.tpl' => $html5] as $name => $tpl) {
            self::assertStringContainsString('{if not empty($subtitles)}', $tpl, "{$name} must check \$subtitles");
            self::assertStringContainsString('<track kind="subtitles"', $tpl, "{$name} must render subtitle <track>");
            self::assertStringNotContainsString('</track>', $tpl, "{$name} must not emit invalid HTML5 </track>");
        }

        // 3. Video.js 7 loads ISO language pack & configures language option (BUG-CORE-011)
        self::assertStringContainsString('video-js-7/lang/{$VIDEOJS_LANG|escape:\'html\'}.js', $vjs7);
        self::assertStringContainsString('language:', $vjs7);

        // 4. html5-player.tpl removes invalid width="100%" height="auto" attributes and applies volume (BUG-CORE-022)
        self::assertStringNotContainsString('width="100%"', $html5);
        self::assertStringNotContainsString('height="auto"', $html5);
        self::assertMatchesRegularExpression('/\.video-js\s*\{[^}]*display:\s*block/s', $html5);
        self::assertMatchesRegularExpression('/\.video-js\s*\{[^}]*width:\s*100%/s', $html5);
        self::assertMatchesRegularExpression('/\.video-js\s*\{[^}]*height:\s*auto/s', $html5);
        self::assertStringContainsString('playsinline', $html5);
        self::assertStringContainsString('.volume', $html5);
        self::assertStringContainsString('{$volume|string_format:"%.2F"}', $html5);
    }

    public function testBatchManagerFiltersBySqlVideosRemovesRequiredGuardsEmptyAndMergesPageMessages(): void
    {
        // 1. Hidden Batch Manager form inputs must NOT carry HTML5 required attribute (BUG-ADMIN-007)
        $html = vjs_sync_options_html(['postersec' => 4, 'thumbsec' => 5, 'thumbsize' => '120x68']);
        self::assertDoesNotMatchRegularExpression('/\brequired\b/i', $html, 'Hidden Batch Manager inputs must not have required attribute');

        // 2. Empty collection returns early with ZERO SQL queries
        PiwigoTestStubs::reset();
        vjs_element_set_global_action('videojs', []);
        self::assertSame([], PiwigoTestStubs::$queries);

        // 3. Mixed collection query MUST include AND SQL_VIDEOS so photos are never processed (BUG-ADMIN-001)
        PiwigoTestStubs::reset();
        $GLOBALS['page'] = [
            'errors'   => ['existing-error'],
            'warnings' => ['existing-warning'],
            'infos'    => ['existing-info'],
        ];
        $missingVideo = $this->tmpDir . '/missing_clip.mp4';
        PiwigoTestStubs::enqueueQueryResult([[
            'id'                 => 10,
            'file'               => 'missing_clip.mp4',
            'path'               => $missingVideo,
            'representative_ext' => null,
        ]]);
        $_POST = [
            'submit'        => '1',
            'vjs_metadata'  => '1',
            'vjs_postersec' => '4',
            'vjs_output'    => 'jpg',
            'vjs_thumbsec'  => '5',
            'vjs_thumbsize' => '120x68',
        ];

        vjs_element_set_global_action('videojs', [10, 20, 20, -1, 0]);

        self::assertNotEmpty(PiwigoTestStubs::$queries);
        self::assertStringContainsString('WHERE id IN (10,20) AND ' . SQL_VIDEOS, PiwigoTestStubs::$queries[0]);

        // 4. Existing $page queues must be preserved (merged, not overwritten) (BUG-ADMIN-009)
        self::assertContains('existing-error', $GLOBALS['page']['errors']);
        self::assertContains('existing-warning', $GLOBALS['page']['warnings']);
        self::assertContains('existing-info', $GLOBALS['page']['infos']);
    }

    public function testAdminPhotoThumbnailsUppercasePosterPageMergeDedupAndCcwRotation(): void
    {
        $subDir = $this->tmpDir . '/album-th_dir [1]';
        $repDir = $subDir . '/pwg_representative';
        mkdir($repDir, 0775, true);

        $base = 'clip-th_final [1080p]';
        $videoPath = $subDir . '/' . $base . '.mp4';
        file_put_contents($videoPath, 'mp4');

        // Uppercase poster while representative_ext='jpg' (BUG-ADMIN-008)
        file_put_contents($repDir . '/' . $base . '.JPG', 'jpg');
        // Duplicate-second and float-second thumbnails (BUG-ADMIN-005)
        file_put_contents($repDir . '/' . $base . '-th_10.jpg', 't10');
        file_put_contents($repDir . '/' . $base . '-th_5.jpg', 't5j');
        file_put_contents($repDir . '/' . $base . '-th_5.png', 't5p');
        file_put_contents($repDir . '/' . $base . '-th_1.5.jpg', 't15');
        // Extra video source + symlink with uppercase extension simulating case-insensitive FS duplicate (BUG-MISSED-007)
        $extraWebm = $repDir . '/' . $base . '.webm';
        file_put_contents($extraWebm, 'webm');
        @symlink($extraWebm, $repDir . '/' . $base . '.WEBM');
        // Uppercase subtitle
        file_put_contents($repDir . '/' . $base . '.VTT', "WEBVTT\n");

        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        $GLOBALS['template'] = new Phase1TemplateStub();
        $GLOBALS['page'] = [
            'errors'   => ['pre-existing-err'],
            'warnings' => ['pre-existing-warn'],
            'infos'    => ['pre-existing-info'],
        ];
        $row = [
            'id'                 => 42,
            'file'               => $base . '.mp4',
            'path'               => $videoPath,
            'representative_ext' => 'jpg',
            'rotation'           => 3, // 270° CCW = 90° right
            'name'               => 'Final Clip',
        ];

        // POST vjs_sync triggers sync, preserves $page queues, does NOT overwrite global vjs_sync defaults (BUG-ADMIN-011),
        // and keeps INFOS free of numeric sync log entries (BUG-ADMIN-009)
        PiwigoTestStubs::enqueueQueryResult([$row]); // initial fetch
        PiwigoTestStubs::enqueueQueryResult([]);     // vjs_run_sync query
        PiwigoTestStubs::enqueueQueryResult([$row]); // reload after sync
        PiwigoTestStubs::enqueueQueryResult([]);     // image_videojs metadata

        $_GET = ['image_id' => '42'];
        $_POST = [
            'vjs_sync'      => '1',
            'pwg_token'     => PiwigoTestStubs::$pwgToken,
            'vjs_metadata'  => '1',
            'vjs_postersec' => '12',
            'vjs_output'    => 'jpg',
            'vjs_thumbsec'  => '5',
            'vjs_thumbsize' => '120x68',
        ];

        $this->includeAdminFile('admin/admin_photo.php');

        // Pre-existing $page messages preserved (BUG-ADMIN-009)
        self::assertContains('pre-existing-err', $GLOBALS['page']['errors']);
        self::assertContains('pre-existing-warn', $GLOBALS['page']['warnings']);
        self::assertContains('pre-existing-info', $GLOBALS['page']['infos']);

        // Single-photo sync must NOT overwrite global vjs_sync config defaults (BUG-ADMIN-011)
        self::assertSame([], PiwigoTestStubs::$confUpdates, 'Single-photo sync must not mutate global vjs_sync defaults');

        // INFOS must only have structured keys (no numeric log keys)
        $infos = $GLOBALS['template']->vars['INFOS'];
        foreach (array_keys($infos) as $k) {
            self::assertIsString($k, 'INFOS must never contain numeric sync log entries');
        }

        // Uppercase poster detected despite representative_ext='jpg' (BUG-ADMIN-008)
        self::assertStringEndsWith($base . '.JPG', $infos['poster']);

        // All 4 thumbnails sorted without ValueError (BUG-ADMIN-005)
        self::assertSame(4, $infos['thumbnailCount']);
        $thumbSecs = array_map(static fn(array $t): float => (float) $t['second'], $infos['thumbnails']);
        self::assertSame([1.5, 5.0, 5.0, 10.0], $thumbSecs);

        // Extra video sources deduplicated (primary mp4 + single webm, NOT duplicated .WEBM symlink) (BUG-MISSED-007)
        self::assertSame(2, $infos['videoCount']);
        self::assertCount(2, $infos['videos']);

        // Uppercase .VTT subtitle detected
        self::assertStringEndsWith($base . '.VTT', $infos['subtitle'] ?? '');

        // Unified Piwigo CCW rotation radio labels (BUG-MISSED-003): 90° right -> 270, 90° left -> 90
        $anglesByName = [];
        foreach ($GLOBALS['template']->vars['angles'] as $entry) {
            $anglesByName[$entry['name']] = $entry['value'];
        }
        self::assertSame(0, $anglesByName['0°']);
        self::assertSame(270, $anglesByName['90° right']);
        self::assertSame(90, $anglesByName['90° left']);
        self::assertSame(180, $anglesByName['180°']);

        // Arbitrary angle (e.g. 45°) rejected by videojs_rotate (BUG-ADMIN-014)
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        PiwigoTestStubs::enqueueQueryResult([$row]);
        $_GET = ['image_id' => '42'];
        $_POST = [
            'videojs_rotate' => '1',
            'angle'          => '45',
            'pwg_token'      => PiwigoTestStubs::$pwgToken,
        ];
        try {
            $this->includeAdminFile('admin/admin_photo.php');
            self::fail('Non-90-degree angle 45 must be rejected');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Access denied', $e->getMessage());
        }
    }

    public function testAdminSyncGuardsEmptyCatIdsCompliesWithOnlyFullGroupByAndResetsSimulate(): void
    {
        // 1. Valid cat_id with matching categories uses ONLY_FULL_GROUP_BY-safe SELECT DISTINCT and resets simulate=true on form re-render (BUG-ADMIN-004, BUG-ADMIN-012)
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        $GLOBALS['template'] = new Phase1TemplateStub();
        // Query 1: category lookup returns [5, 8]; Query 2: sync candidate query; Queries 3-5: stats; Query 6: cat select
        PiwigoTestStubs::enqueueQueryResult([['id' => 5], ['id' => 8]]);
        PiwigoTestStubs::enqueueQueryResult([]);
        PiwigoTestStubs::enqueueQueryResult([['2']]);
        PiwigoTestStubs::enqueueQueryResult([['1']]);
        PiwigoTestStubs::enqueueQueryResult([['0']]);
        PiwigoTestStubs::enqueueQueryResult([]);

        $_POST = [
            'submit'           => '1',
            'pwg_token'        => PiwigoTestStubs::$pwgToken,
            'metadata'         => '1',
            'postersec'        => '4',
            'output'           => 'jpg',
            'thumbsec'         => '5',
            'thumbsize'        => '120x68',
            'cat_id'           => '5',
            'subcats_included' => '1',
            // Note: simulate omitted (live run) -> form must re-render with simulate=true!
        ];

        $this->includeAdminFile('admin/admin_sync.php');

        self::assertStringContainsString('SELECT DISTINCT i.id, i.file, i.path, i.representative_ext', PiwigoTestStubs::$queries[1]);
        self::assertStringContainsString('ic.category_id IN (5,8)', PiwigoTestStubs::$queries[1]);
        self::assertStringNotContainsString('GROUP BY', PiwigoTestStubs::$queries[1]);
        self::assertTrue(
            $GLOBALS['template']->vars['simulate'],
            'After a live sync run, admin_sync must re-render with simulate=true safety guard (BUG-ADMIN-012)'
        );

        // 2. admin_sync.tpl offers selectable "All albums" option (value="0") so admin is never trapped
        $syncTpl = (string) file_get_contents($this->repoRoot . '/admin/admin_sync.tpl');
        self::assertStringContainsString('<option value="0"', $syncTpl);
        self::assertStringContainsString("{'All albums'|@translate", $syncTpl);
    }

    public function testAdminConfigIsoLanguageAndCaseInsensitiveMimetypeIcon(): void
    {
        // 1. admin_config.php builds sorted ISO code keys (no numeric indices, no index.php) and resets legacy numeric language
        PiwigoTestStubs::reset();
        $GLOBALS['template'] = new Phase1TemplateStub();
        $GLOBALS['conf']['vjs_conf']['language'] = '5'; // legacy numeric readdir() index
        PiwigoTestStubs::enqueueQueryResult([['1']]);
        PiwigoTestStubs::enqueueQueryResult([['1']]);
        PiwigoTestStubs::enqueueQueryResult([['0']]);

        $this->includeAdminFile('admin/admin_config.php');

        $langs = $GLOBALS['template']->vars['AVAILABLE_LANGUAGES'];
        self::assertArrayHasKey('en', $langs);
        self::assertArrayHasKey('fr', $langs);
        self::assertArrayHasKey('zh-CN', $langs);
        self::assertArrayNotHasKey('index', $langs);
        self::assertArrayNotHasKey('index.php', $langs);
        self::assertSame('zh-CN', $langs['zh-CN']);
        self::assertSame('en', $GLOBALS['template']->vars['language'], 'Legacy numeric language index must fall back to en');

        // 2. Saving a valid ISO language persists the ISO code (not an integer index)
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        $GLOBALS['template'] = new Phase1TemplateStub();
        PiwigoTestStubs::enqueueQueryResult([['1']]);
        PiwigoTestStubs::enqueueQueryResult([['1']]);
        PiwigoTestStubs::enqueueQueryResult([['0']]);
        $_POST = [
            'submit'         => '1',
            'pwg_token'      => PiwigoTestStubs::$pwgToken,
            'vjs_skin'       => 'vjs-default-skin',
            'vjs_max_height' => '720',
            'vjs_preload'    => 'auto',
            'vjs_volume'     => '0.5',
            'vjs_language'   => 'zh-CN',
            'vjs_player'     => 'vjs-7-player.tpl',
            'vjs_controls'   => 'true',
            'vjs_autoplay'   => 'false',
            'vjs_loop'       => 'false',
            'vjs_upscale'    => 'false',
            'vjs_zoomrotate' => 'false',
            'vjs_thumbnails' => 'false',
            'vjs_watermark'  => 'false',
            'vjs_resolution' => 'false',
            'vjs_metadata'   => 'true',
            'vjs_customcss'  => '',
        ];
        $this->includeAdminFile('admin/admin_config.php');
        self::assertSame('zh-CN', PiwigoTestStubs::$confUpdates[0]['value']['language']);

        // 3. vjs_get_mimetype_icon handles uppercase extensions case-insensitively
        self::assertStringEndsWith('/mimetypes/mp4.png', vjs_get_mimetype_icon('default.png', 'MP4'));
        self::assertStringEndsWith('/mimetypes/strm.png', vjs_get_mimetype_icon('default.png', 'STRM'));
        self::assertSame('default.png', vjs_get_mimetype_icon('default.png', 'jpg'));
    }

    public function testLocEndPictureEscapesPublicMetadataKeysValuesAndOmitsInternalKeys(): void
    {
        $videoPath = $this->tmpDir . '/public_xss.mp4';
        file_put_contents($videoPath, 'mp4');

        // 1. HTML/JS payloads in keys and values must be HTML-escaped; warning/error keys must be stripped
        PiwigoTestStubs::reset();
        $GLOBALS['conf']['show_exif'] = true;
        $GLOBALS['conf']['vjs_conf']['metadata'] = true;
        $GLOBALS['picture'] = ['current' => ['id' => 60, 'path' => $videoPath]];
        $GLOBALS['template'] = new Phase1TemplateStub();
        $_GET['metadata'] = '';
        PiwigoTestStubs::enqueueQueryResult([[
            'id'       => 60,
            'metadata' => json_encode([
                'Title'                            => '<script>alert(1)</script>',
                'Bad<img src=x onerror=alert(1)>K' => '<b>"quoted"</b>',
                'Duration'                         => '00:01:00.000',
                'warning'                          => 'Internal MediaInfo warning',
                'error'                            => 'Internal failure detail',
                'Warning'                          => 'Capitalized warning',
                'ERROR'                            => 'Uppercase error',
            ]),
        ]]);

        vjs_loc_end_picture();

        self::assertNotEmpty($GLOBALS['template']->appended['metadata'] ?? []);
        $lines = $GLOBALS['template']->appended['metadata'][0]['LINES'];

        // Internal warning/error keys must be omitted completely
        foreach (array_keys($lines) as $k) {
            self::assertNotContains(strtolower((string) $k), ['warning', 'error'], 'Internal warning/error keys must not leak publicly');
        }

        // Raw HTML tags must never appear in keys or values
        $joined = implode("\n", array_merge(array_keys($lines), array_values($lines)));
        self::assertStringNotContainsString('<script>', $joined);
        self::assertStringNotContainsString('<img', $joined);
        self::assertStringNotContainsString('<b>', $joined);

        // Escaped keys and values must be preserved accurately
        self::assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $lines['Title'] ?? null);
        self::assertSame('&lt;b&gt;&quot;quoted&quot;&lt;/b&gt;', $lines['Bad&lt;img src=x onerror=alert(1)&gt;K'] ?? null);
        self::assertSame('00:01:00.000', $lines['Duration'] ?? null);

        // 2. Metadata row containing ONLY warning/error keys must not append an empty metadata section
        PiwigoTestStubs::reset();
        $GLOBALS['template'] = new Phase1TemplateStub();
        PiwigoTestStubs::enqueueQueryResult([[
            'id'       => 60,
            'metadata' => json_encode(['warning' => 'only warning', 'error' => 'only error']),
        ]]);

        vjs_loc_end_picture();
        self::assertArrayNotHasKey('metadata', $GLOBALS['template']->appended);
    }

    public function testOutOfRangeLegacyRotationFormattingReturnsIntegerDegreesNeverNullOrBareDegree(): void
    {
        // Simulate real Piwigo admin/include/image.class.php where get_rotation_angle_from_code() returns NULL outside 0..3
        $videoPath = $this->tmpDir . '/legacy_rot.mp4';
        file_put_contents($videoPath, 'mp4');

        $script = <<<'PHP'
class pwg_image {
    public static function get_rotation_angle_from_code($code) {
        return match ((int) $code) {
            0 => 0,
            1 => 90,
            2 => 180,
            3 => 270,
            default => null,
        };
    }
    public static function get_rotation_code_from_angle($angle) {
        return match ((((int) $angle) % 360 + 360) % 360) {
            0 => 0,
            90 => 1,
            180 => 2,
            270 => 3,
            default => null,
        };
    }
}
PHP;
        $runner = $script
            . ' require ' . var_export($this->repoRoot . '/tests/bootstrap.php', true) . ';'
            . ' $GLOBALS["prefixeTable"] = "piwigo_";'
            . ' $GLOBALS["page"] = ["infos" => [], "errors" => [], "warnings" => []];'
            . ' $GLOBALS["conf"] = ["enable_synchronization" => true, "show_exif" => true, "vjs_conf" => ["metadata" => true], "vjs_sync" => []];'
            . ' $GLOBALS["template"] = new class {'
            . '     public array $vars = []; public array $filenames = []; public array $handleVars = [];'
            . '     public function set_filenames(array $m): void { $this->filenames = $m; }'
            . '     public function assign(string|array $k, mixed $v = null): void { if (is_array($k)) { $this->vars = array_merge($this->vars, $k); } else { $this->vars[$k] = $v; } }'
            . '     public function assign_var_from_handle(string $v, string $h): void { $this->handleVars[$v] = $h; }'
            . ' };'
            . ' require ' . var_export($this->repoRoot . '/main.inc.php', true) . ';'
            . ' $videoPath = ' . var_export($videoPath, true) . ';'
            . ' $GLOBALS["picture"] = ["current" => ["id" => 70, "path" => $videoPath]];'
            . ' PiwigoTestStubs::enqueueQueryResult([["id" => 70, "metadata" => json_encode(["rotation" => 90])]]);'
            . ' $exifOutOfRange = vjs_format_exif_data(null, $videoPath, []);'
            . ' PiwigoTestStubs::enqueueQueryResult([["id" => 70, "metadata" => json_encode(["width" => 1280, "height" => 720])]]);'
            . ' $exifExistingOutOfRange = vjs_format_exif_data(["rotation" => -90], $videoPath, []);'
            . ' PiwigoTestStubs::enqueueQueryResult([["id" => 70, "file" => "legacy_rot.mp4", "path" => $videoPath, "representative_ext" => null, "rotation" => 90, "name" => "Legacy"]]);'
            . ' PiwigoTestStubs::enqueueQueryResult([["id" => 70, "metadata" => json_encode(["rotation" => 90])]]);'
            . ' $_GET = ["image_id" => "70"]; $_POST = [];'
            . ' $template = $GLOBALS["template"]; $conf = $GLOBALS["conf"]; $page = $GLOBALS["page"]; $prefixeTable = $GLOBALS["prefixeTable"];'
            . ' include ' . var_export($this->repoRoot . '/admin/admin_photo.php', true) . ';'
            . ' echo json_encode(['
            . '     "format_exif_db_90" => $exifOutOfRange["rotation"] ?? null,'
            . '     "format_exif_existing_neg90" => $exifExistingOutOfRange["rotation"] ?? null,'
            . '     "admin_photo_exif_90" => $template->vars["EXIF"]["rotation"] ?? null,'
            . '     "admin_photo_angle_selected" => $template->vars["angle_selected"],'
            . ' ]);';

        $output = [];
        $exitCode = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($runner), $output, $exitCode);

        self::assertSame(0, $exitCode, 'Subprocess with null-returning pwg_image must succeed: ' . implode("\n", $output));
        $data = json_decode(implode("\n", $output), true);
        self::assertIsArray($data);
        self::assertSame('0°', $data['format_exif_db_90'], 'vjs_load_video_metadata must never emit bare degree sign on out-of-range rotation');
        self::assertSame('0°', $data['format_exif_existing_neg90'], 'vjs_format_exif_data must never emit bare degree sign on out-of-range rotation');
        self::assertSame('0°', $data['admin_photo_exif_90'], 'admin_photo.php EXIF rotation must never emit bare degree sign');
        self::assertSame(0, $data['admin_photo_angle_selected'], 'admin_photo.php angle_selected must be int 0, never null');
    }
}
