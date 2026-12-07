<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase0;

use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use VjsMetadataCodec;
use VjsSyncOptions;

/**
 * Lightweight recording stand-in for Piwigo's Smarty Template wrapper.
 */
final class RecordingTemplateStub
{
    /** @var array<string, string> */
    public array $filenames = [];

    /** @var array<string, mixed> */
    public array $vars = [];

    /** @var array<string, list<mixed>> */
    public array $appended = [];

    /** @var array<string, string> */
    public array $handleVars = [];

    public int $deletedCompiledCount = 0;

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
        $this->deletedCompiledCount++;
    }
}

final class AdminAndTemplateSecurityTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir() . '/vjs_admin_web_test_' . bin2hex(random_bytes(6));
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
                'player'     => 'html5-player.tpl',
                'metadata'   => true,
            ],
            'vjs_sync'      => (new VjsSyncOptions())->toPersistedArray(),
            'vjs_customcss' => '',
        ];
        $GLOBALS['template'] = new RecordingTemplateStub();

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

    /**
     * Includes an admin PHP script in Piwigo's global variable scope.
     */
    private function includeAdminFile(string $relativePath): void
    {
        global $template, $conf, $lang, $page, $prefixeTable, $user, $picture;
        $lang = [];
        include $this->repoRoot . '/' . ltrim($relativePath, '/');
    }

    public function testAdminTabAllowlistBlocksLfiAndDisabledSync(): void
    {
        // Trigger loading of vjs_resolve_admin_tab() via safe config render
        PiwigoTestStubs::enqueueQueryResult([['1']]);
        PiwigoTestStubs::enqueueQueryResult([['1']]);
        PiwigoTestStubs::enqueueQueryResult([['0']]);
        $_GET['tab'] = '/../../etc/passwd';
        $GLOBALS['conf']['enable_synchronization'] = false;

        $this->includeAdminFile('admin/admin.php');

        self::assertTrue(function_exists('vjs_resolve_admin_tab'));
        self::assertSame('config', $GLOBALS['page']['tab']);
        self::assertStringEndsWith('/admin/admin_config.tpl', $GLOBALS['template']->filenames['tab_data']);

        // Direct allowlist tests for LFI payloads & sync policy gate
        foreach (['/../../etc/passwd', '..\\..\\windows\\win.ini', 'tech', '../main', 'config%00', '', ['sync'], 123] as $badTab) {
            self::assertSame('config', vjs_resolve_admin_tab($badTab, ['enable_synchronization' => true]));
        }

        self::assertSame('config', vjs_resolve_admin_tab('sync', ['enable_synchronization' => false]));
        self::assertSame('config', vjs_resolve_admin_tab('sync', []));
        self::assertSame('sync', vjs_resolve_admin_tab('sync', ['enable_synchronization' => true]));
        self::assertSame('config', vjs_resolve_admin_tab('config', ['enable_synchronization' => false]));
    }

    public function testAdminBootAddTabValidatesImageIdStrictlyAgainstPatternId(): void
    {
        $baseSheets = [
            'properties' => ['caption' => 'Properties', 'url' => 'admin.php?page=photo-1'],
            'coi'        => ['caption' => 'COI', 'url' => 'admin.php?page=coi'],
            'rotate'     => ['caption' => 'Rotate', 'url' => 'admin.php?page=rotate'],
        ];

        // SQLi and invalid payloads must be rejected with zero SQL queries
        foreach (['1 OR 1=1', '1; DROP TABLE piwigo_images', '../42', 'abc', ['42'], ''] as $badId) {
            PiwigoTestStubs::reset();
            $_GET['image_id'] = $badId;
            $result = vjs_add_tab($baseSheets, 'photo');
            self::assertSame($baseSheets, $result);
            self::assertSame([], PiwigoTestStubs::$queries, 'Invalid image_id must never hit SQL');
        }

        // Valid numeric image_id matching a video row adds videojs tab and removes coi/rotate
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([['id' => 42]]);
        $_GET['image_id'] = '42';
        $result = vjs_add_tab($baseSheets, 'photo');

        self::assertArrayHasKey('videojs', $result);
        self::assertArrayNotHasKey('coi', $result);
        self::assertArrayNotHasKey('rotate', $result);
        self::assertStringContainsString('&amp;image_id=42', $result['videojs']['url']);
        self::assertStringContainsString('AND id = 42;', PiwigoTestStubs::$queries[0]);
    }

    public function testAdminConfigEnforcesCsrfSanitizesCssRestrictsPlayersAndPersistsNativeArray(): void
    {
        // 1. Missing/invalid CSRF token must be rejected
        PiwigoTestStubs::$throwOnInvalidToken = true;
        $_POST = [
            'submit'         => '1',
            'vjs_skin'       => 'vjs-default-skin',
            'vjs_max_height' => '720',
            'vjs_preload'    => 'auto',
            'vjs_volume'     => '0.8',
            'vjs_language'   => 'en',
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
            'vjs_customcss'  => '.vjs{color:red;}',
        ];

        try {
            $this->includeAdminFile('admin/admin_config.php');
            self::fail('Expected admin_config.php to reject missing pwg_token');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Invalid security token', $e->getMessage());
            self::assertSame(1, PiwigoTestStubs::$pwgTokenChecks);
            self::assertSame([], PiwigoTestStubs::$confUpdates);
        }

        // 2. Removed redtube skin and purged vjs-4/5/6 players must be rejected
        foreach (['vjs-redtube-skin', 'vjs-bluebox-skin'] as $removedSkin) {
            PiwigoTestStubs::reset();
            PiwigoTestStubs::$throwOnInvalidToken = true;
            $_POST['pwg_token'] = PiwigoTestStubs::$pwgToken;
            $_POST['vjs_skin'] = $removedSkin;
            try {
                $this->includeAdminFile('admin/admin_config.php');
                self::fail("Removed skin {$removedSkin} must be rejected");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('vjs_skin', $e->getMessage());
            }
        }

        foreach (['vjs-4-player.tpl', 'vjs-5-player.tpl', 'vjs-6-player.tpl', 'vjs-7-player.tpl.evil'] as $badPlayer) {
            PiwigoTestStubs::reset();
            PiwigoTestStubs::$throwOnInvalidToken = true;
            $_POST['pwg_token'] = PiwigoTestStubs::$pwgToken;
            $_POST['vjs_skin'] = 'vjs-default-skin';
            $_POST['vjs_player'] = $badPlayer;
            try {
                $this->includeAdminFile('admin/admin_config.php');
                self::fail("Invalid/purged player {$badPlayer} must be rejected");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('vjs_player', $e->getMessage());
            }
        }

        // 3. Valid POST with malicious custom CSS sanitizes CSS, persists native array, and re-assigns fresh vars
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        PiwigoTestStubs::enqueueQueryResult([['5']]);
        PiwigoTestStubs::enqueueQueryResult([['4']]);
        PiwigoTestStubs::enqueueQueryResult([['2']]);
        $GLOBALS['template'] = new RecordingTemplateStub();
        $GLOBALS['page'] = ['infos' => []];

        $_POST['pwg_token'] = PiwigoTestStubs::$pwgToken;
        $_POST['vjs_skin'] = 'vjs-default-skin';
        $_POST['vjs_player'] = 'vjs-7-player.tpl';
        $_POST['vjs_customcss'] = addslashes('</style><script>alert(1)</script>@import url(https://evil.test/x.css); .video-js { color: #fff; }');

        $this->includeAdminFile('admin/admin_config.php');

        self::assertSame(1, PiwigoTestStubs::$pwgTokenChecks);
        self::assertCount(2, PiwigoTestStubs::$confUpdates);

        // vjs_conf must be persisted as native PHP array (NOT serialized string!)
        self::assertSame('vjs_conf', PiwigoTestStubs::$confUpdates[0]['param']);
        self::assertIsArray(PiwigoTestStubs::$confUpdates[0]['value']);
        self::assertSame('vjs-7-player.tpl', PiwigoTestStubs::$confUpdates[0]['value']['player']);
        self::assertTrue(PiwigoTestStubs::$confUpdates[0]['updateGlobal']);

        // vjs_customcss must be sanitized and fresh in-memory & template
        self::assertSame('vjs_customcss', PiwigoTestStubs::$confUpdates[1]['param']);
        $freshCss = (string) $GLOBALS['template']->vars['CUSTOM_CSS'];
        self::assertStringNotContainsString('<script', strtolower($freshCss));
        self::assertStringNotContainsString('</style', strtolower($freshCss));
        self::assertStringNotContainsString('@import', strtolower($freshCss));
        self::assertStringContainsString('.video-js { color: #fff; }', $freshCss);
        self::assertSame($freshCss, $GLOBALS['conf']['vjs_customcss']);

        // PWG_TOKEN and allowed players/skins assigned cleanly
        self::assertSame(PiwigoTestStubs::$pwgToken, $GLOBALS['template']->vars['PWG_TOKEN']);
        self::assertSame(['html5-player.tpl', 'vjs-7-player.tpl'], array_keys($GLOBALS['template']->vars['AVAILABLE_PLAYERS']));
        self::assertSame(['vjs-default-skin'], array_keys($GLOBALS['template']->vars['AVAILABLE_SKINS']));
    }

    public function testAdminSyncEnforcesPolicyGateCsrfAndPersistsNativeArray(): void
    {
        // 1. Disabled global synchronization must call access_denied()
        $GLOBALS['conf']['enable_synchronization'] = false;
        try {
            $this->includeAdminFile('admin/admin_sync.php');
            self::fail('Expected admin_sync.php to call access_denied() when enable_synchronization is false');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Access denied', $e->getMessage());
            self::assertSame(1, PiwigoTestStubs::$accessDeniedCalls);
            self::assertContains(ACCESS_ADMINISTRATOR, PiwigoTestStubs::$statusChecks);
        }

        // 2. Enabled sync with missing CSRF token must fail on POST submit
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        $GLOBALS['conf']['enable_synchronization'] = true;
        $_POST = [
            'submit'    => '1',
            'postersec' => '4',
            'output'    => 'jpg',
            'thumbsec'  => '5',
            'thumbsize' => '120x68',
        ];
        try {
            $this->includeAdminFile('admin/admin_sync.php');
            self::fail('Expected admin_sync.php to reject missing pwg_token');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Invalid security token', $e->getMessage());
            self::assertSame(1, PiwigoTestStubs::$pwgTokenChecks);
            self::assertSame([], PiwigoTestStubs::$confUpdates);
        }

        // 3. Valid CSRF token + malicious POST payloads + nonexistent cat_id -> sanitized native array persisted & no empty IN() SQL
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        $GLOBALS['conf']['enable_synchronization'] = true;
        $GLOBALS['template'] = new RecordingTemplateStub();
        // Query 1: category lookup returns empty; Queries 2-4: stats counts
        PiwigoTestStubs::enqueueQueryResult([]);
        PiwigoTestStubs::enqueueQueryResult([['3']]);
        PiwigoTestStubs::enqueueQueryResult([['2']]);
        PiwigoTestStubs::enqueueQueryResult([['1']]);

        $_POST = [
            'submit'    => '1',
            'pwg_token' => PiwigoTestStubs::$pwgToken,
            'poster'    => '1',
            'postersec' => addslashes('0; touch /tmp/pwned'),
            'output'    => addslashes('php'),
            'thumb'     => '1',
            'thumbsec'  => addslashes('-10'),
            'thumbsize' => addslashes("120'$(id)'x68"),
            'cat_id'    => '999',
        ];

        $this->includeAdminFile('admin/admin_sync.php');

        self::assertSame(1, PiwigoTestStubs::$pwgTokenChecks);
        self::assertCount(1, PiwigoTestStubs::$confUpdates);
        self::assertSame('vjs_sync', PiwigoTestStubs::$confUpdates[0]['param']);
        self::assertIsArray(PiwigoTestStubs::$confUpdates[0]['value']);
        self::assertTrue(PiwigoTestStubs::$confUpdates[0]['updateGlobal']);
        self::assertSame(4.0, PiwigoTestStubs::$confUpdates[0]['value']['postersec']);
        self::assertSame('jpg', PiwigoTestStubs::$confUpdates[0]['value']['output']);
        self::assertSame(5, PiwigoTestStubs::$confUpdates[0]['value']['thumbsec']);
        self::assertSame('120x68', PiwigoTestStubs::$confUpdates[0]['value']['thumbsize']);
        self::assertTrue(PiwigoTestStubs::$confUpdates[0]['value']['simulate']);

        // Verify no broken `IN ()` query was issued
        foreach (PiwigoTestStubs::$queries as $sql) {
            self::assertStringNotContainsString('IN ()', $sql);
        }
        self::assertSame(PiwigoTestStubs::$pwgToken, $GLOBALS['template']->vars['PWG_TOKEN']);

        // 4. cat_id=0 invokes vjs_run_sync() end-to-end and assigns summary + PWG_TOKEN cleanly
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        $GLOBALS['conf']['enable_synchronization'] = true;
        $GLOBALS['template'] = new RecordingTemplateStub();
        // Query 1: videos query inside vjs_run_sync() -> 0 rows; Queries 2-4: stats counts
        PiwigoTestStubs::enqueueQueryResult([]);
        PiwigoTestStubs::enqueueQueryResult([['0']]);
        PiwigoTestStubs::enqueueQueryResult([['0']]);
        PiwigoTestStubs::enqueueQueryResult([['0']]);

        $_POST = [
            'submit'    => '1',
            'pwg_token' => PiwigoTestStubs::$pwgToken,
            'metadata'  => '1',
            'postersec' => '4',
            'output'    => 'jpg',
            'thumbsec'  => '5',
            'thumbsize' => '120x68',
            'simulate'  => '1',
            'cat_id'    => '0',
        ];

        $this->includeAdminFile('admin/admin_sync.php');

        self::assertArrayHasKey('update_result', $GLOBALS['template']->vars);
        self::assertSame(0, $GLOBALS['template']->vars['update_result']['NB_ELEMENTS_CANDIDATES']);
        self::assertSame(PiwigoTestStubs::$pwgToken, $GLOBALS['template']->vars['PWG_TOKEN']);
    }

    public function testAdminPhotoValidatesImageIdMakesDeletePostOnlyAndDecodesMetadataSafely(): void
    {
        // 1. Missing or non-numeric image_id must be rejected by mandatory check_input_parameter()
        foreach ([null, '1 OR 1=1', 'abc'] as $badId) {
            PiwigoTestStubs::reset();
            $_GET = $badId === null ? [] : ['image_id' => $badId];
            try {
                $this->includeAdminFile('admin/admin_photo.php');
                self::fail('Expected admin_photo.php to reject invalid/missing image_id');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('image_id', $e->getMessage());
            }
        }

        // 2. GET delete_extra=1 must NOT trigger deletion or token check; object-injection metadata must be stripped
        PiwigoTestStubs::reset();
        $GLOBALS['template'] = new RecordingTemplateStub();
        $videoFile = $this->tmpDir . '/clip.mp4';
        file_put_contents($videoFile, 'dummy');
        PiwigoTestStubs::enqueueQueryResult([[
            'id'                 => 7,
            'file'               => 'clip.mp4',
            'path'               => $videoFile,
            'representative_ext' => 'jpg',
            'rotation'           => 0,
            'name'               => 'My Video',
        ]]);
        PiwigoTestStubs::enqueueQueryResult([[
            'id'       => 7,
            'metadata' => 'a:2:{s:5:"Title";s:9:"Safe Clip";s:4:"evil";O:8:"stdClass":1:{s:3:"cmd";s:2:"id";}}',
        ]]);

        $_GET = ['image_id' => '7', 'delete_extra' => '1'];
        $_POST = [];

        $this->includeAdminFile('admin/admin_photo.php');

        self::assertSame(0, PiwigoTestStubs::$pwgTokenChecks, 'GET delete_extra must be ignored completely');
        self::assertSame([], PiwigoTestStubs::$redirects);
        self::assertSame(7, $GLOBALS['template']->vars['IMAGE_ID']);
        self::assertSame(PiwigoTestStubs::$pwgToken, $GLOBALS['template']->vars['PWG_TOKEN']);
        self::assertArrayNotHasKey('DELETE_URL', $GLOBALS['template']->vars);
        self::assertSame(['Title' => 'Safe Clip'], $GLOBALS['template']->vars['EXIF']);

        // 3. POST vjs_delete_extra enforces check_pwg_token() and redirects cleanly
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        PiwigoTestStubs::enqueueQueryResult([[
            'id'                 => 7,
            'file'               => 'clip.mp4',
            'path'               => $videoFile,
            'representative_ext' => 'jpg',
            'rotation'           => 0,
        ]]);
        $_GET = ['image_id' => '7'];
        $_POST = ['vjs_delete_extra' => '1']; // missing pwg_token
        try {
            $this->includeAdminFile('admin/admin_photo.php');
            self::fail('POST vjs_delete_extra without pwg_token must fail');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Invalid security token', $e->getMessage());
            self::assertSame(1, PiwigoTestStubs::$pwgTokenChecks);
        }

        // Valid token executes deletion and issues PRG redirect
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        PiwigoTestStubs::enqueueQueryResult([[
            'id'                 => 7,
            'file'               => 'clip.mp4',
            'path'               => $videoFile,
            'representative_ext' => 'jpg',
            'rotation'           => 0,
        ]]);
        PiwigoTestStubs::enqueueQueryResult([]); // vjs_begin_delete_elements query
        $_GET = ['image_id' => '7'];
        $_POST = ['vjs_delete_extra' => '1', 'pwg_token' => PiwigoTestStubs::$pwgToken];

        $this->includeAdminFile('admin/admin_photo.php');

        self::assertSame(1, PiwigoTestStubs::$pwgTokenChecks);
        self::assertCount(1, PiwigoTestStubs::$redirects);
        self::assertStringContainsString('image_id=7', PiwigoTestStubs::$redirects[0]);
    }

    public function testBatchManagerValidatesPostPersistsNativeArrayAndEscapesInlineHtml(): void
    {
        // 1. vjs_sync_options_from_post() uses VjsSyncOptions::fromPost with vjs_ prefix & forceNoSimulate=true
        $_POST = [
            'vjs_metadata'  => '1',
            'vjs_poster'    => '1',
            'vjs_postersec' => addslashes('3.5'),
            'vjs_output'    => addslashes('PNG'),
            'vjs_thumb'     => '1',
            'vjs_thumbsec'  => addslashes('15'),
            'vjs_thumbsize' => addslashes('160x90'),
            'vjs_simulate'  => '1', // must be overridden to false in runtime result
        ];

        $warnings = [];
        $runtime = vjs_sync_options_from_post(new VjsSyncOptions(), $warnings);

        self::assertSame([], $warnings);
        self::assertFalse($runtime['simulate'], 'Batch manager runtime options must force simulate=false');
        self::assertSame(3.5, $runtime['postersec']);
        self::assertSame('png', $runtime['output']);
        self::assertSame('160x90', $runtime['thumbsize']);

        self::assertCount(1, PiwigoTestStubs::$confUpdates);
        self::assertSame('vjs_sync', PiwigoTestStubs::$confUpdates[0]['param']);
        self::assertIsArray(PiwigoTestStubs::$confUpdates[0]['value']);
        self::assertTrue(PiwigoTestStubs::$confUpdates[0]['value']['simulate']);
        self::assertTrue(PiwigoTestStubs::$confUpdates[0]['updateGlobal']);

        // 2. vjs_sync_options_html() escapes malicious attributes and tags in both options and translations
        PiwigoTestStubs::$lang['SYNC_POSTER_DESC'] = 'Desc " onmouseover="alert(1)';
        $html = vjs_sync_options_html([
            'postersec' => '4" onfocus="alert(1)',
            'thumbsec'  => '5"><script>alert(2)</script>',
            'thumbsize' => "120x68' onclick='alert(3)",
        ]);

        self::assertStringNotContainsString('<script>alert(2)</script>', $html);
        self::assertStringNotContainsString('" onfocus="alert(1)', $html);
        self::assertStringNotContainsString("' onclick='alert(3)", $html);
        self::assertStringNotContainsString('" onmouseover="alert(1)', $html);
        self::assertStringContainsString('&quot; onfocus=&quot;alert(1)', $html);
        self::assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $html);
        self::assertStringContainsString('&#039; onclick=&#039;alert(3)', $html);
    }

    public function testAdminPhotoAndBatchManagerEscapeSyncMessagesAssignedToPage(): void
    {
        $xssPathPhoto = $this->tmpDir . '/missing/clip<img src=x onerror=alert(1)>.mp4';
        $xssPathBatch = $this->tmpDir . '/missing/evil<script>alert(1)</script>.mp4';

        // 1. admin_photo.php POST vjs_sync must HTML-escape all $page['errors'], ['warnings'], ['infos']
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        $GLOBALS['template'] = new RecordingTemplateStub();
        $GLOBALS['page'] = ['errors' => [], 'warnings' => [], 'infos' => []];
        $photoRow = [
            'id'                 => 77,
            'file'               => 'clip<img src=x onerror=alert(1)>.mp4',
            'path'               => $xssPathPhoto,
            'representative_ext' => null,
            'rotation'           => 0,
            'name'               => 'XSS Clip',
        ];
        // Query 1: initial photo lookup; Query 2: vjs_run_sync video query; Query 3: reload photo; Query 4: image_videojs metadata
        PiwigoTestStubs::enqueueQueryResult([$photoRow]);
        PiwigoTestStubs::enqueueQueryResult([$photoRow]);
        PiwigoTestStubs::enqueueQueryResult([$photoRow]);
        PiwigoTestStubs::enqueueQueryResult([]);

        $_GET = ['image_id' => '77'];
        $_POST = [
            'vjs_sync'      => '1',
            'pwg_token'     => PiwigoTestStubs::$pwgToken,
            'vjs_metadata'  => '1',
            'vjs_postersec' => '4',
            'vjs_output'    => 'jpg',
            'vjs_thumbsec'  => '5',
            'vjs_thumbsize' => '120x68',
        ];

        $this->includeAdminFile('admin/admin_photo.php');

        $photoMessages = array_merge(
            $GLOBALS['page']['errors'],
            $GLOBALS['page']['warnings'],
            $GLOBALS['page']['infos']
        );
        self::assertNotEmpty($photoMessages, 'Sync on unreadable video path must record diagnostic messages');
        $joinedPhoto = implode("\n", $photoMessages);
        self::assertStringNotContainsString('<img', $joinedPhoto);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $joinedPhoto);

        // 2. admin_batchmanager.php vjs_element_set_global_action must HTML-escape all $page['errors'], ['warnings'], ['infos']
        PiwigoTestStubs::reset();
        $GLOBALS['page'] = ['errors' => [], 'warnings' => [], 'infos' => []];
        $batchRow = [
            'id'                 => 88,
            'file'               => 'evil<script>alert(1)</script>.mp4',
            'path'               => $xssPathBatch,
            'representative_ext' => null,
        ];
        PiwigoTestStubs::enqueueQueryResult([$batchRow]);
        $_POST = [
            'submit'        => '1',
            'vjs_metadata'  => '1',
            'vjs_postersec' => '4',
            'vjs_output'    => 'jpg',
            'vjs_thumbsec'  => '5',
            'vjs_thumbsize' => '120x68',
        ];

        vjs_element_set_global_action('videojs', [88]);

        $batchMessages = array_merge(
            $GLOBALS['page']['errors'],
            $GLOBALS['page']['warnings'],
            $GLOBALS['page']['infos']
        );
        self::assertNotEmpty($batchMessages, 'Batch sync on unreadable video path must record diagnostic messages');
        $joinedBatch = implode("\n", $batchMessages);
        self::assertStringNotContainsString('<script>', $joinedBatch);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $joinedBatch);
    }

    public function testMainIncLegacyPlayerMappingOriginalUrlProtectionAndStrmHandling(): void
    {
        // 1. Legacy v4/v5/v6 player mapping & traversal rejection
        self::assertSame('vjs-7-player.tpl', vjs_resolve_player_template('vjs-4-player.tpl'));
        self::assertSame('vjs-7-player.tpl', vjs_resolve_player_template('vjs-5-player.tpl'));
        self::assertSame('vjs-7-player.tpl', vjs_resolve_player_template('vjs-6-player.tpl'));
        self::assertSame('vjs-7-player.tpl', vjs_resolve_player_template('vjs-7-player.tpl'));
        self::assertSame('html5-player.tpl', vjs_resolve_player_template('html5-player.tpl'));
        self::assertSame('html5-player.tpl', vjs_resolve_player_template('../../etc/passwd'));
        self::assertSame('html5-player.tpl', vjs_resolve_player_template(null));

        // 2. Protected video with legacy vjs-5-player.tpl, enabled_high=false -> routes via action.php, skips HD, uses get_root_url()
        PiwigoTestStubs::$rootUrl = '/gallery/';
        PiwigoTestStubs::$galleryHomeUrl = 'https://evil-host-header.example/';
        $wm = new \stdClass();
        $wm->file = 'local/watermarks/logo.png';
        $wm->xpos = 10;
        $wm->ypos = 20;
        $wm->xrepeat = 0;
        $wm->opacity = 50;
        PiwigoTestStubs::$watermark = $wm;

        $videoPath = $this->tmpDir . '/movie.mp4';
        file_put_contents($videoPath, 'mp4data');
        mkdir($this->tmpDir . '/pwg_representative', 0775, true);
        file_put_contents($this->tmpDir . '/pwg_representative/movie.webm', 'webmdata');

        $GLOBALS['conf']['original_url_protection'] = true;
        $GLOBALS['conf']['enable_formats'] = true;
        $GLOBALS['conf']['vjs_conf']['player'] = 'vjs-5-player.tpl';
        $GLOBALS['conf']['vjs_conf']['plugins']['watermark'] = true;
        $GLOBALS['conf']['vjs_customcss'] = '</style><script>alert(1)</script>.video-js{opacity:0.9;}';
        $GLOBALS['user'] = ['enabled_high' => 'false'];
        $GLOBALS['picture'] = [
            'current' => [
                'id'          => 99,
                'path'        => $videoPath,
                'element_url' => 'https://gallery.example.test/galleries/secret/movie.mp4',
                'width'       => 1280,
                'height'      => 720,
            ],
        ];
        $GLOBALS['template'] = new RecordingTemplateStub();

        vjs_render_media('', $GLOBALS['picture']['current']);

        // Legacy vjs-5 maps to unified template/vjs-player.tpl with engine 'videojs'
        self::assertStringEndsWith('/template/vjs-player.tpl', $GLOBALS['template']->filenames['vjs_content']);
        self::assertSame('videojs', $GLOBALS['template']->vars['PLAYER_ENGINE']);
        // Never uses get_gallery_home_url()
        self::assertStringStartsWith('/gallery/', $GLOBALS['template']->vars['VIDEOJS_PATH']);
        self::assertStringNotContainsString('evil-host-header.example', $GLOBALS['template']->vars['VIDEOJS_PATH']);
        self::assertStringNotContainsString('evil-host-header.example', $GLOBALS['template']->vars['VIDEOJS_POSTER_URL']);
        // Protected primary stream routes via action.php?id=99&part=e (no &download, no direct representative leak, no HD because enabled_high=false)
        $videos = $GLOBALS['template']->vars['videos'];
        self::assertCount(1, $videos);
        self::assertSame('/gallery/action.php?id=99&part=e', $videos[0]['src']);
        self::assertStringNotContainsString('download', $videos[0]['src']);
        self::assertSame([], PiwigoTestStubs::$queries, 'HD format query must be skipped when user enabled_high is false');
        // Watermark loaded via ImageStdParams::get_watermark() with normalized opacity 0.5
        self::assertSame('/gallery/local/watermarks/logo.png', $GLOBALS['template']->vars['watermark']['file']);
        self::assertSame(0.5, $GLOBALS['template']->vars['watermark']['opacity']);
        // Custom CSS sanitized
        self::assertStringNotContainsString('<script', strtolower($GLOBALS['template']->vars['VIDEOJS_CUSTOMCSS']));
        self::assertStringContainsString('.video-js{opacity:0.9;}', $GLOBALS['template']->vars['VIDEOJS_CUSTOMCSS']);

        // 3. Protected video with enabled_high='true' -> HD format also routed through get_action_url()
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$rootUrl = '/gallery/';
        PiwigoTestStubs::enqueueQueryResult([['format_id' => 555, 'ext' => 'hd.mp4']]);
        $GLOBALS['user'] = ['enabled_high' => 'true'];
        $GLOBALS['template'] = new RecordingTemplateStub();

        vjs_render_media('', $GLOBALS['picture']['current']);

        $videosWithHd = $GLOBALS['template']->vars['videos'];
        self::assertCount(2, $videosWithHd);
        $srcs = array_column($videosWithHd, 'src');
        self::assertContains('/gallery/action.php?id=99&part=e', $srcs);
        self::assertContains('/gallery/action.php?id=99&part=e&format=555', $srcs);

        // 4. .strm validation: valid HTTPS stream accepted, malicious javascript:/XSS .strm rejected without die()
        $goodStrm = $this->tmpDir . '/live.strm';
        file_put_contents($goodStrm, "https://stream.example.org/hls/live.m3u8\r\n");
        $GLOBALS['picture']['current'] = [
            'id'     => 100,
            'path'   => $goodStrm,
            'width'  => 1280,
            'height' => 720,
        ];
        $GLOBALS['template'] = new RecordingTemplateStub();
        vjs_render_media('', $GLOBALS['picture']['current']);
        self::assertSame('https://stream.example.org/hls/live.m3u8', $GLOBALS['template']->vars['videos'][0]['src']);

        $xssStrm = $this->tmpDir . '/evil.strm';
        file_put_contents($xssStrm, "javascript:alert(1)\n");
        $GLOBALS['picture']['current']['path'] = $xssStrm;
        $GLOBALS['template'] = new RecordingTemplateStub();
        vjs_render_media('', $GLOBALS['picture']['current']);
        self::assertSame([], $GLOBALS['template']->vars['videos']);

        // 5. vjs_format_exif_data blocks PHP object injection via VjsMetadataCodec::decode()
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([[
            'id'       => 99,
            'metadata' => 'a:2:{s:5:"width";i:1920;s:4:"evil";O:8:"stdClass":1:{s:1:"x";s:2:"id";}}',
        ]]);
        $GLOBALS['picture'] = ['current' => ['id' => 99, 'path' => $videoPath]];
        $formatted = vjs_format_exif_data(['existing' => 'ok'], $videoPath, []);
        self::assertSame(['existing' => 'ok', 'width' => 1920], $formatted);
        self::assertArrayNotHasKey('evil', $formatted);
    }

    public function testStaticAuditZeroRawUnserializeZeroSerializedConfUpdateAndNoGalleryHomeUrl(): void
    {
        $ownedPhpFiles = [
            'admin/admin.php',
            'admin/admin_boot.php',
            'admin/admin_config.php',
            'admin/admin_sync.php',
            'admin/admin_photo.php',
            'admin/admin_batchmanager.php',
            'main.inc.php',
        ];

        foreach ($ownedPhpFiles as $relPath) {
            $code = (string) file_get_contents($this->repoRoot . '/' . $relPath);
            self::assertNotSame('', $code, "File must be readable: {$relPath}");

            self::assertDoesNotMatchRegularExpression(
                '/\b(?:shell_exec|exec|system|passthru|popen)\s*\(/i',
                $code,
                "{$relPath} must not contain shell execution sinks"
            );
            self::assertDoesNotMatchRegularExpression(
                '/\b(?:safe_)?unserialize\s*\(/i',
                $code,
                "{$relPath} must not contain raw unserialize() / safe_unserialize()"
            );
            self::assertDoesNotMatchRegularExpression(
                '/conf_update_param\s*\([^)]*serialize\s*\(/i',
                $code,
                "{$relPath} must pass native arrays to conf_update_param(), never serialize()"
            );
            self::assertDoesNotMatchRegularExpression(
                '/\bget_gallery_home_url\s*\(/i',
                $code,
                "{$relPath} must use get_root_url() instead of get_gallery_home_url()"
            );
        }

        // Verify check_pwg_token() exists in config, sync, and photo controllers
        foreach (['admin/admin_config.php', 'admin/admin_sync.php', 'admin/admin_photo.php'] as $csrfFile) {
            $code = (string) file_get_contents($this->repoRoot . '/' . $csrfFile);
            self::assertMatchesRegularExpression('/\bcheck_pwg_token\s*\(\s*\)/', $code, "{$csrfFile} must call check_pwg_token()");
            self::assertMatchesRegularExpression('/\bget_pwg_token\s*\(\s*\)/', $code, "{$csrfFile} must assign PWG_TOKEN via get_pwg_token()");
        }
    }

    public function testTemplatesEnforceCsrfTokensAndContextEscaping(): void
    {
        // 1. Admin templates must include hidden pwg_token input
        foreach (['admin/admin_config.tpl', 'admin/admin_sync.tpl', 'admin/admin_photo.tpl'] as $adminTpl) {
            $tpl = (string) file_get_contents($this->repoRoot . '/' . $adminTpl);
            self::assertMatchesRegularExpression(
                '/<input\s+type="hidden"\s+name="pwg_token"\s+value="\{\$PWG_TOKEN\|escape:\'html\'\}"\s*\/?>/',
                $tpl,
                "{$adminTpl} must include an escaped hidden pwg_token input"
            );
        }

        // admin_photo.tpl must use a POST form for vjs_delete_extra and have no GET delete_extra link
        $photoTpl = (string) file_get_contents($this->repoRoot . '/admin/admin_photo.tpl');
        self::assertStringContainsString('name="vjs_delete_extra"', $photoTpl);
        self::assertStringNotContainsString('DELETE_URL', $photoTpl);
        self::assertStringNotContainsString('delete_extra=', $photoTpl);

        // 2. Unified player template must have ZERO unescaped {$...} interpolations (except pre-sanitized VIDEOJS_CUSTOMCSS inside <style> and JSON-encoded PLAYER_CONFIG_JSON inside <script type="application/json">)
        foreach (['template/vjs-player.tpl'] as $playerTpl) {
            $tpl = (string) file_get_contents($this->repoRoot . '/' . $playerTpl);
            self::assertStringNotContainsString('{$OPTIONS}', $tpl, "{$playerTpl} must not emit raw {\$OPTIONS}");
            self::assertStringContainsString('<style>{$VIDEOJS_CUSTOMCSS}</style>', $tpl, "{$playerTpl} must wrap VIDEOJS_CUSTOMCSS strictly inside <style>");
            self::assertStringContainsString('<script type="application/json" id="vjs-config-{$IMAGE_ID|intval}">{$PLAYER_CONFIG_JSON}</script>', $tpl, "{$playerTpl} must wrap PLAYER_CONFIG_JSON strictly inside application/json script");

            preg_match_all('/\{\$[A-Za-z0-9_.\[\]\'"]+(?:\|[^}]+)?\}/', $tpl, $matches);
            self::assertNotEmpty($matches[0], "{$playerTpl} should contain Smarty interpolations");
            foreach ($matches[0] as $tag) {
                if ($tag === '{$VIDEOJS_CUSTOMCSS}' || $tag === '{$PLAYER_CONFIG_JSON}') {
                    continue; // Strictly wrapped inside <style> (CssSanitizer) or <script type="application/json"> (JSON_HEX_*)
                }
                self::assertMatchesRegularExpression(
                    '/\|(?:escape:\'html\'|intval|string_format:"%(?:d|\.2F)")\}$/',
                    $tag,
                    "Unescaped Smarty interpolation {$tag} found in {$playerTpl}"
                );
            }
        }

        // 3. Admin templates must escape all direct {$...} output interpolations (except pre-escaped $SYNC_OPTIONS HTML fragment)
        foreach (['admin/admin_config.tpl', 'admin/admin_sync.tpl', 'admin/admin_photo.tpl'] as $adminTpl) {
            $tpl = (string) file_get_contents($this->repoRoot . '/' . $adminTpl);
            preg_match_all('/\{\$[A-Za-z0-9_.\[\]\'"]+(?:\|[^}]+)?\}/', $tpl, $matches);
            foreach ($matches[0] as $tag) {
                if ($adminTpl === 'admin/admin_photo.tpl' && $tag === '{$SYNC_OPTIONS}') {
                    continue; // Built by vjs_sync_options_html() with htmlspecialchars() on all dynamic values
                }
                self::assertMatchesRegularExpression(
                    '/\|escape:\'html\'\}$/',
                    $tag,
                    "Unescaped Smarty interpolation {$tag} found in {$adminTpl}"
                );
            }
        }
    }
}
