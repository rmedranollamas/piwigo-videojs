<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase2B;

use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use PiwigoVideoJs\Admin\AdminRouter;
use PiwigoVideoJs\Admin\BatchManagerController;
use PiwigoVideoJs\Admin\ConfigController;
use PiwigoVideoJs\Admin\PhotoEditController;
use PiwigoVideoJs\Admin\SyncController;
use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Config\SyncOptions;

/**
 * TDD unit & security suite for Phase 2B Admin Controllers (src/Admin/*),
 * shared sync options Smarty partial, CSP-safe assets/vjs-admin.js, and admin template hygiene.
 */
final class AdminControllersTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir() . '/vjs_p2b_admin_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);

        PiwigoTestStubs::reset();
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $this->removeDirRecursive($this->tmpDir);
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        $_SESSION = [];
        PiwigoTestStubs::reset();
    }

    private function removeDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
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
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runProcess(array $argv): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($argv, $descriptors, $pipes, $this->repoRoot);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        return ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    public function testStandaloneAutoloaderLoadsAllAdminControllersAndDirectoryGuardsExist(): void
    {
        foreach (['src/Admin/index.php', 'admin/partials/index.php'] as $guard) {
            $full = $this->repoRoot . '/' . $guard;
            self::assertFileExists($full, "Directory guard missing: {$guard}");
            $contents = (string) file_get_contents($full);
            self::assertStringContainsString('Location:', $contents);
        }

        $script = sprintf(
            'define("PHPWG_ROOT_PATH", %s);'
            . ' require %s;'
            . ' $classes = ['
            . '   PiwigoVideoJs\Admin\AdminRouter::class,'
            . '   PiwigoVideoJs\Admin\ConfigController::class,'
            . '   PiwigoVideoJs\Admin\SyncController::class,'
            . '   PiwigoVideoJs\Admin\BatchManagerController::class,'
            . '   PiwigoVideoJs\Admin\PhotoEditController::class,'
            . ' ];'
            . ' $results = [];'
            . ' foreach ($classes as $c) { $results[$c] = class_exists($c); }'
            . ' echo json_encode($results);',
            var_export($this->repoRoot . '/', true),
            var_export($this->repoRoot . '/include/autoload.php', true)
        );

        $res = $this->runProcess([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-r', $script]);
        self::assertSame(0, $res['exitCode'], 'Standalone autoloader failed: ' . $res['stderr']);
        self::assertSame('', $res['stderr']);
        $decoded = json_decode($res['stdout'], true, 16, JSON_THROW_ON_ERROR);
        self::assertCount(5, $decoded);
        foreach ($decoded as $className => $loaded) {
            self::assertTrue($loaded, "Failed to autoload {$className} without Composer");
        }
    }

    public function testAdminRouterEnforcesTabAllowlistAndSafeTabFileResolution(): void
    {
        self::assertSame(['config'], AdminRouter::allowedTabs([]));
        self::assertSame(['config'], AdminRouter::allowedTabs(['enable_synchronization' => false]));
        self::assertSame(['config'], AdminRouter::allowedTabs(['enable_synchronization' => 0]));
        self::assertSame(['config', 'sync'], AdminRouter::allowedTabs(['enable_synchronization' => true]));
        self::assertSame(['config', 'sync'], AdminRouter::allowedTabs(['enable_synchronization' => 1]));

        foreach (['/../../etc/passwd', '..\\..\\win.ini', 'tech', 'config%00', '', ['sync'], 42, null] as $badTab) {
            self::assertSame('config', AdminRouter::resolveTab($badTab, ['enable_synchronization' => true]));
        }

        self::assertSame('config', AdminRouter::resolveTab('sync', ['enable_synchronization' => false]));
        self::assertSame('sync', AdminRouter::resolveTab('sync', ['enable_synchronization' => true]));
        self::assertSame('config', AdminRouter::resolveTab('config', ['enable_synchronization' => false]));

        $configFiles = AdminRouter::tabFiles('config', '/srv/piwigo/plugins/piwigo-videojs/admin/');
        self::assertSame([
            'tpl' => '/srv/piwigo/plugins/piwigo-videojs/admin/admin_config.tpl',
            'php' => '/srv/piwigo/plugins/piwigo-videojs/admin/admin_config.php',
        ], $configFiles);

        $syncFiles = AdminRouter::tabFiles('sync', '/srv/piwigo/plugins/piwigo-videojs/admin');
        self::assertSame([
            'tpl' => '/srv/piwigo/plugins/piwigo-videojs/admin/admin_sync.tpl',
            'php' => '/srv/piwigo/plugins/piwigo-videojs/admin/admin_sync.php',
        ], $syncFiles);

        // Even an unvalidated traversal string passed directly to tabFiles() falls back strictly to config
        $fallback = AdminRouter::tabFiles('../../etc/passwd', '/srv/admin');
        self::assertSame([
            'tpl' => '/srv/admin/admin_config.tpl',
            'php' => '/srv/admin/admin_config.php',
        ], $fallback);
    }

    public function testConfigControllerOptionsMigrationPostValidationAndCssSanitization(): void
    {
        $options = ConfigController::availableOptions($this->repoRoot);

        self::assertSame(['html5-player.tpl', 'vjs-7-player.tpl'], array_keys($options['players']));
        self::assertSame(['vjs-default-skin'], array_keys($options['skins']));
        self::assertArrayNotHasKey('vjs-redtube-skin', $options['skins']);
        self::assertArrayHasKey('auto', $options['preload']);
        self::assertArrayHasKey('none', $options['preload']);
        self::assertArrayHasKey('en', $options['languages']);
        self::assertArrayHasKey('zh-CN', $options['languages']);
        self::assertArrayNotHasKey('index', $options['languages']);
        self::assertArrayHasKey('720', $options['height']);

        // Legacy migration via loadCurrentConfig()
        $migrated = ConfigController::loadCurrentConfig([
            'player'   => 'vjs-5-player.tpl',
            'skin'     => 'vjs-redtube-skin',
            'language' => '7',
            'metadata' => '0',
        ], $this->repoRoot);
        self::assertSame('vjs-7-player.tpl', $migrated['player']);
        self::assertSame('vjs-default-skin', $migrated['skin']);
        self::assertSame('en', $migrated['language']);
        self::assertFalse($migrated['metadata']);

        // Valid POST WITHOUT dead v7 plugin fields (vjs_thumbnails, vjs_watermark, vjs_resolution omitted!)
        $current = ConfigController::loadCurrentConfig([], $this->repoRoot);
        $post = [
            'submit'         => '1',
            'vjs_skin'       => 'vjs-default-skin',
            'vjs_max_height' => '1080',
            'vjs_preload'    => 'metadata',
            'vjs_volume'     => '0.6',
            'vjs_language'   => 'fr',
            'vjs_player'     => 'vjs-7-player.tpl',
            'vjs_controls'   => 'true',
            'vjs_autoplay'   => 'false',
            'vjs_loop'       => 'true',
            'vjs_upscale'    => 'true',
            'vjs_zoomrotate' => 'true',
            'vjs_metadata'   => 'true',
            'vjs_customcss'  => addslashes('</style><script>alert(1)</script>@import url(https://evil.test/a.css); .vjs { opacity: 0.9; }'),
        ];

        $result = ConfigController::handlePost($post, $current, $this->repoRoot);
        self::assertSame([], $result['errors']);
        self::assertCount(1, $result['infos']);
        self::assertSame('1080', $result['conf']['max_height']);
        self::assertSame('metadata', $result['conf']['preload']);
        self::assertSame('0.6', $result['conf']['volume']);
        self::assertSame('fr', $result['conf']['language']);
        self::assertSame('vjs-7-player.tpl', $result['conf']['player']);
        self::assertTrue($result['conf']['loop']);
        self::assertTrue($result['conf']['upscale']);
        self::assertTrue($result['conf']['plugins']['zoomrotate']);
        self::assertFalse($result['conf']['plugins']['thumbnails']);
        self::assertFalse($result['conf']['plugins']['watermark']);
        self::assertFalse($result['conf']['plugins']['resolution']);
        self::assertTrue($result['conf']['metadata']);
        self::assertStringNotContainsString('<script', strtolower($result['customcss']));
        self::assertStringNotContainsString('</style', strtolower($result['customcss']));
        self::assertStringNotContainsString('@import', strtolower($result['customcss']));
        self::assertStringContainsString('.vjs { opacity: 0.9; }', $result['customcss']);

        // When check_input_parameter does not throw, invalid POST returns errors without clobbering $current
        PiwigoTestStubs::$throwOnInvalidInput = false;
        $badPost = $post;
        $badPost['vjs_skin'] = 'vjs-redtube-skin';
        $badPost['vjs_player'] = 'vjs-4-player.tpl';
        $badResult = ConfigController::handlePost($badPost, $current, $this->repoRoot);
        self::assertNotEmpty($badResult['errors']);
        self::assertSame([], $badResult['infos']);
        self::assertSame($current, $badResult['conf']);

        // Gallery statistics helper
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([['12']]);
        PiwigoTestStubs::enqueueQueryResult([['9']]);
        PiwigoTestStubs::enqueueQueryResult([['3']]);
        self::assertSame([
            'nb_videos'           => 12,
            'nb_videos_thumb'     => 9,
            'nb_videos_geotagged' => 3,
        ], ConfigController::fetchGalleryStats());
    }

    public function testSyncControllerBuildsAlbumQueriesAndHandlesPostExecution(): void
    {
        $sqlVideos = MediaTypeRegistry::sqlVideosClause();

        // 1. cat_id = 0 -> all videos query
        $allQuery = SyncController::buildAlbumQuery(0, true, []);
        self::assertNotNull($allQuery);
        self::assertStringContainsString('FROM ' . IMAGES_TABLE, $allQuery);
        self::assertStringContainsString($sqlVideos, $allQuery);
        self::assertStringNotContainsString('IN (', $allQuery);

        // 2. Positive cat_id with subcats included -> deduplicated positive IDs, SELECT DISTINCT, no GROUP BY
        $subQuery = SyncController::buildAlbumQuery(5, true, [5, '8', 8, -2, 0, 'bad']);
        self::assertNotNull($subQuery);
        self::assertStringContainsString('SELECT DISTINCT i.id, i.file, i.path, i.representative_ext', $subQuery);
        self::assertStringContainsString('ic.category_id IN (5,8)', $subQuery);
        self::assertStringNotContainsString('GROUP BY', $subQuery);

        // 3. Positive cat_id with subcats excluded restricts to cat_id itself
        $singleCatQuery = SyncController::buildAlbumQuery(5, false, [5, 8]);
        self::assertNotNull($singleCatQuery);
        self::assertStringContainsString('ic.category_id IN (5)', $singleCatQuery);

        // 4. Empty resolved category IDs or missing cat_id -> null (no broken IN () SQL)
        self::assertNull(SyncController::buildAlbumQuery(99, true, []));
        self::assertNull(SyncController::buildAlbumQuery(99, true, [0, -1, 'invalid']));
        self::assertNull(SyncController::buildAlbumQuery(99, false, [5, 8]));

        // 5. handlePost persists native array with simulate=true and delegates execution
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([['id' => 5], ['id' => 9]]);
        $captured = [];
        $runner = static function (string $query, SyncOptions $opts, array $warnings) use (&$captured): array {
            $captured = ['query' => $query, 'opts' => $opts, 'warnings' => $warnings];
            return [
                'errors'     => [],
                'warnings'   => $warnings,
                'infos'      => ['Synced 1 video'],
                'sync_infos' => [['file' => 'a.mp4']],
                'summary'    => [
                    'NB_ELEMENTS_POSTER'     => 1,
                    'NB_ELEMENTS_THUMB'      => 0,
                    'NB_ELEMENTS_EXIF'       => 1,
                    'NB_ELEMENTS_CANDIDATES' => 1,
                    'NB_ERRORS'              => 0,
                    'NB_WARNINGS'            => count($warnings),
                ],
            ];
        };

        $res = SyncController::handlePost([
            'metadata'         => '1',
            'poster'           => '1',
            'postersec'        => '2.5',
            'output'           => 'png',
            'thumbsec'         => '10',
            'thumbsize'        => '160x90',
            'cat_id'           => '5',
            'subcats_included' => '1',
        ], ['vjs_sync' => []], 'piwigo_', $runner);

        self::assertCount(1, PiwigoTestStubs::$confUpdates);
        self::assertSame('vjs_sync', PiwigoTestStubs::$confUpdates[0]['param']);
        self::assertIsArray(PiwigoTestStubs::$confUpdates[0]['value']);
        self::assertTrue(PiwigoTestStubs::$confUpdates[0]['updateGlobal']);
        self::assertTrue($res['persisted']['simulate'], 'Persisted sync options must always reset simulate=true');
        self::assertFalse($captured['opts']->simulate, 'Live run without simulate checkbox must pass simulate=false to runner');
        self::assertStringContainsString('ic.category_id IN (5,9)', $captured['query']);
        self::assertSame(1, $res['update_result']['NB_ELEMENTS_CANDIDATES']);

        // 6. handlePost with nonexistent album skips runner and reports warning
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([]);
        $runnerCalled = false;
        $emptyRes = SyncController::handlePost([
            'postersec' => '4',
            'cat_id'    => '404',
        ], ['vjs_sync' => []], 'piwigo_', static function () use (&$runnerCalled): array {
            $runnerCalled = true;
            return [];
        });

        self::assertFalse($runnerCalled);
        self::assertNull($emptyRes['query']);
        self::assertNotEmpty($emptyRes['sync_warnings']);
        self::assertSame(0, $emptyRes['update_result']['NB_ELEMENTS_CANDIDATES']);
    }

    public function testBatchManagerControllerFormHtmlQueryAndGlobalAction(): void
    {
        // 1. Prefilters registration & query building
        $filters = BatchManagerController::registerPrefilters([]);
        self::assertSame(['videojs0', 'videojs1', 'videojs2'], array_column($filters, 'ID'));
        self::assertStringContainsString(MediaTypeRegistry::sqlVideosClause(), (string) BatchManagerController::buildPrefilterQuery('videojs0'));
        self::assertStringContainsString('`representative_ext` IS NOT NULL', (string) BatchManagerController::buildPrefilterQuery('videojs1'));
        self::assertStringContainsString('`representative_ext` IS NULL', (string) BatchManagerController::buildPrefilterQuery('videojs2'));
        self::assertNull(BatchManagerController::buildPrefilterQuery('unknown'));

        // 2. renderBatchFormHtml has ZERO required attributes and escapes all dynamic & translated text
        PiwigoTestStubs::$lang['SYNC_POSTER_DESC'] = 'Tip " onmouseover="alert(1)';
        PiwigoTestStubs::$lang['SYNC_POSTER_ERROR'] = 'Missing <script>ffmpeg</script>';
        $opts = new SyncOptions(
            metadata: true,
            representative: true,
            poster: true,
            postersec: 3.5,
            output: 'png',
            posteroverlay: true,
            posteroverwrite: true,
            thumb: true,
            thumbsec: 12,
            thumbsize: '160x90',
            thumbWidth: 160,
            thumbHeight: 90,
            thumboverwrite: true,
            simulate: true,
        );
        $html = BatchManagerController::renderBatchFormHtml($opts, ['ffmpeg' => false, 'metadata' => true]);

        self::assertDoesNotMatchRegularExpression('/\brequired\b/i', $html);
        self::assertStringNotContainsString('<script>ffmpeg</script>', $html);
        self::assertStringContainsString('&lt;script&gt;ffmpeg&lt;/script&gt;', $html);
        self::assertStringNotContainsString('" onmouseover="alert(1)', $html);
        self::assertStringContainsString('&quot; onmouseover=&quot;alert(1)', $html);
        self::assertStringContainsString('value="3.5"', $html);
        self::assertStringContainsString('value="160x90"', $html);
        self::assertStringContainsString('value="png" checked="checked"', $html);

        // 3. buildBatchQuery requires positive ints and mandatory AND SQL_VIDEOS
        self::assertNull(BatchManagerController::buildBatchQuery([]));
        self::assertNull(BatchManagerController::buildBatchQuery([0, -5, 'abc']));
        $batchQuery = BatchManagerController::buildBatchQuery([10, '20', 20, -1, 0]);
        self::assertNotNull($batchQuery);
        self::assertStringContainsString('WHERE id IN (10,20) AND ' . MediaTypeRegistry::sqlVideosClause(), $batchQuery);

        // 4. handleGlobalAction ignores unrelated actions and empty collections
        $noop = BatchManagerController::handleGlobalAction('other', [10], ['submit' => '1'], []);
        self::assertSame(['errors' => [], 'warnings' => [], 'infos' => [], 'persisted' => null], $noop);
        self::assertSame([], PiwigoTestStubs::$confUpdates);

        // 5. handleGlobalAction with submit persists native array and HTML-escapes all output messages
        PiwigoTestStubs::reset();
        $result = BatchManagerController::handleGlobalAction(
            'videojs',
            [10, 20],
            [
                'submit'        => '1',
                'vjs_metadata'  => '1',
                'vjs_postersec' => '6',
                'vjs_output'    => 'png',
                'vjs_thumbsec'  => '8',
                'vjs_thumbsize' => '160x90',
            ],
            ['vjs_sync' => []],
            'piwigo_',
            static fn(): array => [
                'errors'   => ['Bad <script>err()</script>'],
                'warnings' => ['Warn "quoted"'],
                'infos'    => ['Info <img src=x onerror=alert(1)>'],
            ]
        );

        self::assertNotNull($result['persisted']);
        self::assertTrue($result['persisted']['simulate']);
        self::assertSame(6.0, $result['persisted']['postersec']);
        self::assertSame('png', $result['persisted']['output']);
        self::assertSame(['Bad &lt;script&gt;err()&lt;/script&gt;'], $result['errors']);
        self::assertSame(['Warn &quot;quoted&quot;'], $result['warnings']);
        self::assertSame(['Info &lt;img src=x onerror=alert(1)&gt;'], $result['infos']);

        // 6. mergePageMessages preserves existing entries without overwriting
        $page = ['errors' => ['prev-err'], 'warnings' => ['prev-warn'], 'infos' => ['prev-info']];
        BatchManagerController::mergePageMessages($page, $result);
        self::assertSame(['prev-err', 'Bad &lt;script&gt;err()&lt;/script&gt;'], $page['errors']);
        self::assertSame(['prev-warn', 'Warn &quot;quoted&quot;'], $page['warnings']);
        self::assertSame(['prev-info', 'Info &lt;img src=x onerror=alert(1)&gt;'], $page['infos']);
    }

    public function testPhotoEditControllerParsingExtraSourcesRotationMetadataAndEscaping(): void
    {
        // 1. parseImageId strictly validates positive numeric IDs
        self::assertSame(42, PhotoEditController::parseImageId(['image_id' => '42']));
        self::assertSame(7, PhotoEditController::parseImageId(['image_id' => 7]));
        foreach ([
            [],
            ['image_id' => ''],
            ['image_id' => '0'],
            ['image_id' => '-5'],
            ['image_id' => '1 OR 1=1'],
            ['image_id' => '42abc'],
            ['image_id' => ['42']],
            ['image_id' => 42.5],
        ] as $badGet) {
            self::assertNull(PhotoEditController::parseImageId($badGet));
        }

        // 2. normalizeRotationChoice strictly enforces [0, 90, 180, 270]
        foreach ([0 => 0, 90 => 90, 180 => 180, 270 => 270, '0' => 0, '90' => 90, '180' => 180, '270' => 270] as $in => $expected) {
            self::assertSame($expected, PhotoEditController::normalizeRotationChoice($in));
        }
        foreach ([45, -90, 360, '45', '-90', '360', '90deg', '', null, true, false, 90.5, ['90']] as $badAngle) {
            self::assertNull(PhotoEditController::normalizeRotationChoice($badAngle));
        }

        // 3. findExtraSources, findPoster, findThumbnails, findSubtitle with symlink dedup & brackets
        $albumDir = $this->tmpDir . '/album-th_01 [2026]';
        $repDir = $albumDir . '/pwg_representative';
        mkdir($repDir, 0775, true);

        $base = 'movie-th_cut [4k]';
        $videoPath = $albumDir . '/' . $base . '.mp4';
        file_put_contents($videoPath, 'mp4');
        $extraWebm = $repDir . '/' . $base . '.webm';
        file_put_contents($extraWebm, 'webm');
        @symlink($extraWebm, $repDir . '/' . $base . '.WEBM');
        file_put_contents($repDir . '/' . $base . '.ogv', 'ogv');
        file_put_contents($repDir . '/' . $base . '.JPG', 'poster');
        file_put_contents($repDir . '/' . $base . '.VTT', "WEBVTT\n");
        file_put_contents($repDir . '/' . $base . '-th_10.jpg', 't10');
        file_put_contents($repDir . '/' . $base . '-th_2.5.png', 't25');
        file_put_contents($repDir . '/' . $base . '-th_2.5.jpg', 't25j');
        file_put_contents($repDir . '/' . $base . '.txt', 'ignore');

        $sources = PhotoEditController::findExtraSources($videoPath);
        self::assertCount(3, $sources, 'Primary mp4 + ogv + deduplicated webm (no duplicate WEBM symlink)');
        self::assertSame($videoPath, $sources[0]);
        self::assertStringEndsWith('.ogv', $sources[1]);
        self::assertStringEndsWith('.webm', $sources[2]);

        self::assertStringEndsWith($base . '.JPG', PhotoEditController::findPoster($videoPath));
        self::assertStringEndsWith($base . '.VTT', (string) PhotoEditController::findSubtitle($videoPath));

        $thumbs = PhotoEditController::findThumbnails($videoPath);
        self::assertCount(3, $thumbs);
        self::assertSame([2.5, 2.5, 10.0], array_map(static fn(array $t): float => (float) $t['second'], $thumbs));

        // 4. buildMetadataRows decodes safely, strips object injection, formats Resolution & CCW rotation 0..3 safely
        $legacyPayload = 'a:5:{s:5:"width";i:1920;s:6:"height";i:1080;s:8:"rotation";i:3;s:5:"Title";s:4:"Demo";s:4:"evil";O:8:"stdClass":1:{s:1:"a";i:1;}}';
        $rows = PhotoEditController::buildMetadataRows($legacyPayload);
        self::assertSame('1920x1080', $rows['Resolution'] ?? null);
        self::assertSame('270°', $rows['rotation'] ?? null);
        self::assertSame('Demo', $rows['Title'] ?? null);
        self::assertArrayNotHasKey('evil', $rows);

        // Out-of-range rotation code (e.g. legacy 90 or -1) displays safe '0°' (never bare '°')
        $outOfRange = PhotoEditController::buildMetadataRows(json_encode(['rotation' => 90, 'resolution' => '640x360']));
        self::assertSame('0°', $outOfRange['rotation']);
        self::assertSame('640x360', $outOfRange['Resolution']);
        self::assertArrayNotHasKey('resolution', $outOfRange);

        // 5. escapePageMessages escapes HTML entities
        $escaped = PhotoEditController::escapePageMessages([
            'ok',
            '<img src=x onerror=alert(1)>',
            "quote'and\"double",
        ]);
        self::assertSame([
            'ok',
            '&lt;img src=x onerror=alert(1)&gt;',
            'quote&#039;and&quot;double',
        ], $escaped);
    }

    public function testSharedSyncPartialTemplatesCspSafetyDeadCodeRemovalAndAdminJsSyntax(): void
    {
        $partialPath = $this->repoRoot . '/admin/partials/sync_options_fields.tpl';
        self::assertFileExists($partialPath);
        $partial = (string) file_get_contents($partialPath);

        // Partial must contain all shared sync controls
        foreach ([
            'metadata',
            'representative',
            'poster',
            'postersec',
            'output',
            'posteroverlay',
            'posteroverwrite',
            'thumb',
            'thumbsec',
            'thumbsize',
            'thumboverwrite',
        ] as $field) {
            self::assertStringContainsString($field, $partial, "Shared partial must render field {$field}");
        }
        self::assertDoesNotMatchRegularExpression('/\brequired\b/i', $partial, 'Shared toggleable sync partial must not emit hidden required attributes');

        // Both admin_sync.tpl and admin_photo.tpl must include the shared partial
        $syncTpl = (string) file_get_contents($this->repoRoot . '/admin/admin_sync.tpl');
        $photoTpl = (string) file_get_contents($this->repoRoot . '/admin/admin_photo.tpl');
        $configTpl = (string) file_get_contents($this->repoRoot . '/admin/admin_config.tpl');

        self::assertStringContainsString('{include file=$VJS_SYNC_FIELDS_TPL', $syncTpl);
        self::assertStringContainsString('{include file=$VJS_SYNC_FIELDS_TPL', $photoTpl);

        // admin_config.tpl removes dead v7 plugin UI clutter while keeping metadata & zoomrotate
        foreach (['vjs_thumbnails', 'vjs_watermark', 'vjs_resolution', 'redtube'] as $deadControl) {
            self::assertStringNotContainsString($deadControl, $configTpl, "Dead control {$deadControl} must be removed from admin_config.tpl");
        }
        self::assertStringContainsString('name="vjs_metadata"', $configTpl);
        self::assertStringContainsString('name="vjs_zoomrotate"', $configTpl);

        // CSP safety, zero inline JS/event handlers, zero HTML-commented dead markup, and 100% escaping across ALL admin templates
        $allAdminTemplates = [
            'admin/admin_config.tpl'               => $configTpl,
            'admin/admin_sync.tpl'                 => $syncTpl,
            'admin/admin_photo.tpl'                => $photoTpl,
            'admin/partials/sync_options_fields.tpl' => $partial,
        ];

        foreach ($allAdminTemplates as $relPath => $tpl) {
            self::assertDoesNotMatchRegularExpression('/<script\b/i', $tpl, "{$relPath} must contain ZERO inline <script> blocks");
            self::assertDoesNotMatchRegularExpression('/\{footer_script\b/i', $tpl, "{$relPath} must contain ZERO inline {footer_script} blocks");
            self::assertDoesNotMatchRegularExpression('/\bon(?:input|change|click|submit|load)\s*=/i', $tpl, "{$relPath} must contain ZERO inline DOM event handlers");
            self::assertDoesNotMatchRegularExpression('/<!--\s*<[^>]+>/', $tpl, "{$relPath} must contain ZERO commented-out HTML dead code");

            preg_match_all('/\{\$[A-Za-z0-9_.\[\]\'"]+(?:\|[^}]+)?\}/', $tpl, $matches);
            foreach ($matches[0] as $tag) {
                self::assertMatchesRegularExpression(
                    '/\|escape:\'html\'\}$/',
                    $tag,
                    "Unescaped Smarty interpolation {$tag} found in {$relPath}"
                );
            }
        }

        // All 3 main admin templates load external assets/vjs-admin.js
        foreach (['admin/admin_config.tpl' => $configTpl, 'admin/admin_sync.tpl' => $syncTpl, 'admin/admin_photo.tpl' => $photoTpl] as $relPath => $tpl) {
            self::assertStringContainsString('assets/vjs-admin.js', $tpl, "{$relPath} must load external assets/vjs-admin.js");
        }

        // assets/vjs-admin.js exists and passes `node --check`
        $adminJsPath = $this->repoRoot . '/assets/vjs-admin.js';
        self::assertFileExists($adminJsPath);
        $adminJs = (string) file_get_contents($adminJsPath);
        self::assertStringContainsString("'use strict'", $adminJs);
        self::assertStringContainsString('vjs-delete-extra-form', $adminJs);
        self::assertStringContainsString('data-vjs-toggle-target', $adminJs);

        $nodeCheck = $this->runProcess(['node', '--check', $adminJsPath]);
        self::assertSame(0, $nodeCheck['exitCode'], 'node --check assets/vjs-admin.js failed: ' . $nodeCheck['stderr']);

        // Thin admin PHP entrypoints omit closing PHP tags to prevent trailing whitespace hazards
        foreach ([
            'admin/admin.php',
            'admin/admin_boot.php',
            'admin/admin_config.php',
            'admin/admin_sync.php',
            'admin/admin_photo.php',
            'admin/admin_batchmanager.php',
        ] as $phpRel) {
            $phpCode = (string) file_get_contents($this->repoRoot . '/' . $phpRel);
            self::assertDoesNotMatchRegularExpression('/\?>\s*$/', $phpCode, "{$phpRel} should omit closing PHP tag");
        }
    }

    public function testAdminJsRuntimeHandlersBehavior(): void
    {
        $jsPath = $this->repoRoot . '/assets/vjs-admin.js';
        $harness = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const code = fs.readFileSync(process.argv[1], 'utf8');

function makeEl(attrs = {}) {
  const listeners = {};
  const attrMap = Object.assign({}, attrs);
  return {
    value: attrs.value || '',
    checked: Boolean(attrs.checked),
    hidden: false,
    textContent: '',
    style: {},
    form: null,
    getAttribute(k) { return Object.prototype.hasOwnProperty.call(attrMap, k) ? attrMap[k] : null; },
    setAttribute(k, v) { attrMap[k] = String(v); },
    addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
    dispatch(type, evt = {}) { (listeners[type] || []).forEach((fn) => fn(evt)); },
    querySelectorAll() { return []; },
  };
}

const select = makeEl({ id: 'vjs_player', value: 'html5-player.tpl' });
const panel = makeEl({ id: 'player' });
const range = makeEl({ id: 'vjs_volume', value: '0.7' });
const output = makeEl({ for: 'vjs_volume' });
const checkbox = makeEl({ 'data-vjs-toggle-target': 'poster', checked: false });
const groupEl = makeEl({ 'data-vjs-toggle-group': 'poster' });
const deleteForm = makeEl({ 'data-confirm': 'Delete extras?' });

const document = {
  readyState: 'complete',
  getElementById(id) {
    if (id === 'vjs_player') return select;
    if (id === 'player') return panel;
    return null;
  },
  querySelectorAll(sel) {
    if (sel === 'input[type="range"][id]') return [range];
    if (sel === 'output[for="vjs_volume"]') return [output];
    if (sel === 'input[type="checkbox"][data-vjs-toggle-target]') return [checkbox];
    if (sel === '[data-vjs-toggle-group="poster"]') return [groupEl];
    if (sel === '.vjs-delete-extra-form') return [deleteForm];
    return [];
  },
  addEventListener() {},
};

let confirmReturn = false;
const windowObj = { confirm: () => confirmReturn };
vm.runInNewContext(code, { document, window: windowObj });

const results = {
  initialPanelHidden: panel.hidden,
  initialRangeOut: output.value,
  initialGroupHidden: groupEl.hidden,
};

select.value = 'vjs-7-player.tpl';
select.dispatch('change');
results.vjs7PanelHidden = panel.hidden;

range.value = '0.3';
range.dispatch('input');
results.updatedRangeOut = output.value;

checkbox.checked = true;
checkbox.dispatch('change');
results.checkedGroupHidden = groupEl.hidden;

let preventedOnCancel = false;
confirmReturn = false;
deleteForm.dispatch('submit', { preventDefault() { preventedOnCancel = true; } });
results.preventedOnCancel = preventedOnCancel;

let preventedOnConfirm = false;
confirmReturn = true;
deleteForm.dispatch('submit', { preventDefault() { preventedOnConfirm = true; } });
results.preventedOnConfirm = preventedOnConfirm;

console.log(JSON.stringify(results));
JS;

        $res = $this->runProcess(['node', '-e', $harness, $jsPath]);
        self::assertSame(0, $res['exitCode'], 'Node harness failed: ' . $res['stderr']);
        $data = json_decode($res['stdout'], true, 16, JSON_THROW_ON_ERROR);

        self::assertTrue($data['initialPanelHidden']);
        self::assertFalse($data['vjs7PanelHidden']);
        self::assertSame('0.7', $data['initialRangeOut']);
        self::assertSame('0.3', $data['updatedRangeOut']);
        self::assertTrue($data['initialGroupHidden']);
        self::assertFalse($data['checkedGroupHidden']);
        self::assertTrue($data['preventedOnCancel']);
        self::assertFalse($data['preventedOnConfirm']);
    }

    public function testIsolatedFunctionSyncIncludePreventsAutoRunAndPreservesToolWarnings(): void
    {
        $emptyBinDir = $this->tmpDir . '/empty_bins';
        mkdir($emptyBinDir, 0775, true);
        $videoFile = $this->tmpDir . '/clip.mp4';
        file_put_contents($videoFile, 'mp4data');

        $templateClassCode = <<<'PHP'
$template = new class {
    public array $vars = [];
    public array $filenames = [];
    public array $handleVars = [];
    public function set_filename(string $h, string $f): void { $this->filenames[$h] = $f; }
    public function set_filenames(array $m): void { $this->filenames = array_merge($this->filenames, $m); }
    public function assign(string|array $k, mixed $v = null): void {
        if (is_array($k)) { $this->vars = array_merge($this->vars, $k); } else { $this->vars[$k] = $v; }
    }
    public function assign_var_from_handle(string $v, string $h): void { $this->handleVars[$v] = $h; }
};
PHP;

        // 1. Fresh subprocess for admin/admin_sync.php with pre-existing global $query and missing binaries
        $syncScript = sprintf(
            'require %s;'
            . ' $prefixeTable = "piwigo_";'
            . ' $page = ["errors" => [], "warnings" => [], "infos" => []];'
            . ' $conf = ['
            . '   "enable_synchronization" => true,'
            . '   "ffmpeg_dir" => %s,'
            . '   "vjs_mediainfo_dir" => %s,'
            . '   "vjs_exiftool_dir" => %s,'
            . '   "vjs_sync" => [],'
            . ' ];'
            . ' %s'
            . ' PiwigoTestStubs::$throwOnInvalidToken = true;'
            . ' PiwigoTestStubs::enqueueQueryResult([["id" => 11, "file" => "clip.mp4", "path" => %s, "representative_ext" => null]]);'
            . ' PiwigoTestStubs::enqueueQueryResult([["1"]]);'
            . ' PiwigoTestStubs::enqueueQueryResult([["0"]]);'
            . ' PiwigoTestStubs::enqueueQueryResult([["0"]]);'
            . ' $_POST = ['
            . '   "submit" => "1",'
            . '   "pwg_token" => PiwigoTestStubs::$pwgToken,'
            . '   "metadata" => "1",'
            . '   "poster" => "1",'
            . '   "postersec" => "4",'
            . '   "output" => "jpg",'
            . '   "thumbsec" => "5",'
            . '   "thumbsize" => "120x68",'
            . '   "simulate" => "1",'
            . '   "cat_id" => "0",'
            . ' ];'
            . ' $query = "SELECT * FROM unrelated_piwigo_table;";'
            . ' include %s;'
            . ' echo json_encode(['
            . '   "queries" => PiwigoTestStubs::$queries,'
            . '   "sync_warnings" => $template->vars["sync_warnings"] ?? [],'
            . '   "leaked_warnings" => isset($warnings) ? $warnings : null,'
            . ' ]);',
            var_export($this->repoRoot . '/tests/bootstrap.php', true),
            var_export($emptyBinDir, true),
            var_export($emptyBinDir, true),
            var_export($emptyBinDir, true),
            $templateClassCode,
            var_export($videoFile, true),
            var_export($this->repoRoot . '/admin/admin_sync.php', true)
        );

        $syncRes = $this->runProcess([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-r', $syncScript]);
        self::assertSame(0, $syncRes['exitCode'], 'admin_sync subprocess failed: ' . $syncRes['stderr']);
        $syncData = json_decode($syncRes['stdout'], true, 16, JSON_THROW_ON_ERROR);

        self::assertNotContains(
            'SELECT * FROM unrelated_piwigo_table;',
            $syncData['queries'],
            'Pre-existing global $query must never be executed by procedural auto-run when loading function_sync.php'
        );
        self::assertContains('SYNC_METADATA_ERROR', $syncData['sync_warnings']);
        self::assertContains('SYNC_POSTER_ERROR', $syncData['sync_warnings']);
        self::assertNull($syncData['leaked_warnings'], 'function_dependencies.php must not leak local $warnings into admin_sync.php');

        // 2. Fresh subprocess for admin/admin_photo.php with pre-existing global $query and missing binaries
        $photoScript = sprintf(
            'require %s;'
            . ' $prefixeTable = "piwigo_";'
            . ' $page = ["errors" => [], "warnings" => [], "infos" => []];'
            . ' $conf = ['
            . '   "enable_synchronization" => true,'
            . '   "ffmpeg_dir" => %s,'
            . '   "vjs_mediainfo_dir" => %s,'
            . '   "vjs_exiftool_dir" => %s,'
            . '   "vjs_sync" => [],'
            . ' ];'
            . ' %s'
            . ' PiwigoTestStubs::$throwOnInvalidToken = true;'
            . ' $row = ["id" => 11, "file" => "clip.mp4", "path" => %s, "representative_ext" => null, "rotation" => 0, "name" => "Clip"];'
            . ' PiwigoTestStubs::enqueueQueryResult([$row]);'
            . ' PiwigoTestStubs::enqueueQueryResult([$row]);'
            . ' PiwigoTestStubs::enqueueQueryResult([$row]);'
            . ' PiwigoTestStubs::enqueueQueryResult([]);'
            . ' $_GET = ["image_id" => "11"];'
            . ' $_POST = ['
            . '   "vjs_sync" => "1",'
            . '   "pwg_token" => PiwigoTestStubs::$pwgToken,'
            . '   "vjs_metadata" => "1",'
            . '   "vjs_poster" => "1",'
            . '   "vjs_postersec" => "4",'
            . '   "vjs_output" => "jpg",'
            . '   "vjs_thumbsec" => "5",'
            . '   "vjs_thumbsize" => "120x68",'
            . ' ];'
            . ' $query = "SELECT * FROM unrelated_piwigo_table;";'
            . ' include %s;'
            . ' echo json_encode(['
            . '   "queries" => PiwigoTestStubs::$queries,'
            . '   "page_warnings" => $page["warnings"] ?? [],'
            . '   "sync_options_poster" => $sync_options["poster"] ?? null,'
            . '   "sync_options_metadata" => $sync_options["metadata"] ?? null,'
            . '   "leaked_warnings" => isset($warnings) ? $warnings : null,'
            . ' ]);',
            var_export($this->repoRoot . '/tests/bootstrap.php', true),
            var_export($emptyBinDir, true),
            var_export($emptyBinDir, true),
            var_export($emptyBinDir, true),
            $templateClassCode,
            var_export($videoFile, true),
            var_export($this->repoRoot . '/admin/admin_photo.php', true)
        );

        $photoRes = $this->runProcess([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-r', $photoScript]);
        self::assertSame(0, $photoRes['exitCode'], 'admin_photo subprocess failed: ' . $photoRes['stderr']);
        $photoData = json_decode($photoRes['stdout'], true, 16, JSON_THROW_ON_ERROR);

        self::assertNotContains(
            'SELECT * FROM unrelated_piwigo_table;',
            $photoData['queries'],
            'Pre-existing global $query must never be executed by procedural auto-run in admin_photo.php'
        );
        self::assertContains('SYNC_METADATA_ERROR', $photoData['page_warnings']);
        self::assertContains('SYNC_POSTER_ERROR', $photoData['page_warnings']);
        self::assertTrue($photoData['sync_options_poster'], '$sync_options[poster] must not be mutated before vjs_run_sync()');
        self::assertTrue($photoData['sync_options_metadata'], '$sync_options[metadata] must not be mutated before vjs_run_sync()');
        self::assertNull($photoData['leaked_warnings'], 'function_dependencies.php must not leak local $warnings into admin_photo.php');
    }
}

