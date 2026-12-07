<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase0;

use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use VjsMetadataCodec;
use VjsSyncOptions;
use piwigo_videojs_maintain;

final class BackendSecurityWiringTest extends TestCase
{
    private const OWNED_BACKEND_FILES = [
        'include/function_caller.php',
        'include/function_dependencies.php',
        'include/mediainfo.php',
        'include/ffprobe.php',
        'include/exiftool.php',
        'include/function_sync.php',
        'include/function_upload.php',
        'include/function_metadata.php',
        'include/function_frame.php',
        'maintain.class.php',
    ];

    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        PiwigoTestStubs::reset();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir() . '/vjs_backend_test_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);

        $GLOBALS['conf'] = [];
        $GLOBALS['prefixeTable'] = 'piwigo_';
        $GLOBALS['logger'] = new class {
            /** @var list<string> */
            public array $messages = [];
            public function debug(string $msg): void { $this->messages[] = 'DEBUG: ' . $msg; }
            public function warn(string $msg): void { $this->messages[] = 'WARN: ' . $msg; }
            public function error(string $msg): void { $this->messages[] = 'ERROR: ' . $msg; }
        };
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        $GLOBALS['conf'] = [];
        $GLOBALS['prefixeTable'] = 'piwigo_';
        $_POST = [];
        unset($GLOBALS['logger']);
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

    private function createFakeExecutable(string $dir, string $name, string $body): string
    {
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, "#!/bin/sh\n" . $body . "\n");
        chmod($path, 0755);
        return $path;
    }

    public function testOwnedBackendFilesHaveZeroDangerousSinksAndMandatoryGuards(): void
    {
        foreach (self::OWNED_BACKEND_FILES as $relPath) {
            $absPath = $this->repoRoot . '/' . $relPath;
            self::assertFileExists($absPath);
            $source = (string) file_get_contents($absPath);

            // Mandatory Piwigo direct-access guard
            self::assertMatchesRegularExpression(
                "/defined\s*\(\s*'PHPWG_ROOT_PATH'\s*\)/",
                $source,
                "{$relPath} must guard against direct execution with PHPWG_ROOT_PATH"
            );

            // Zero dangerous shell execution sinks
            self::assertSame(
                0,
                preg_match('/\b(shell_exec|exec|system|passthru|popen)\s*\(/i', $source),
                "{$relPath} must not contain shell execution functions"
            );

            // Zero PHP backtick shell execution operators (token-level check ignores SQL backticks inside strings)
            $tokens = token_get_all($source);
            $backtickTokens = 0;
            foreach ($tokens as $token) {
                if ($token === '`') {
                    $backtickTokens++;
                }
            }
            self::assertSame(0, $backtickTokens, "{$relPath} must not use PHP backtick execution operator");

            // Zero raw unserialize() / safe_unserialize() calls
            self::assertSame(
                0,
                preg_match('/\b(?:safe_)?unserialize\s*\(/i', $source),
                "{$relPath} must not call raw unserialize() or safe_unserialize()"
            );

            // Zero process-global putenv() mutations
            self::assertSame(
                0,
                preg_match('/\bputenv\s*\(/i', $source),
                "{$relPath} must not call putenv()"
            );

            // Zero conf_update_param(..., serialize(...))
            self::assertSame(
                0,
                preg_match('/conf_update_param\s*\([^)]*serialize\s*\(/i', $source),
                "{$relPath} must pass native arrays (never serialize()) to conf_update_param()"
            );

            // Zero runtime die() calls outside the single PHPWG_ROOT_PATH guard
            preg_match_all('/\bdie\s*\(/i', $source, $dieMatches);
            self::assertCount(
                1,
                $dieMatches[0],
                "{$relPath} must only use die() in its PHPWG_ROOT_PATH guard"
            );
        }
    }

    public function testFunctionCallerRefusesShellStringsAndDelegatesArgvSafely(): void
    {
        require_once $this->repoRoot . '/include/function_caller.php';

        self::assertTrue(isAvailable('proc_open'));

        // Raw shell string invocation must be refused cleanly
        $marker = $this->tmpDir . '/caller_pwn';
        self::assertSame(-1, execCMD('touch ' . $marker));
        self::assertFileDoesNotExist($marker);

        // Argv delegation passes shell metacharacters literally without executing them
        $fakeFfmpeg = $this->createFakeExecutable($this->tmpDir, 'ffmpeg', 'exit 0');
        $exit = execCMD('ffmpeg', $fakeFfmpeg, ['-i', 'clip"$(touch ' . $marker . ')`id`;.mp4']);
        self::assertSame(0, $exit);
        self::assertFileDoesNotExist($marker);
    }

    public function testFunctionDependenciesDelegatesToVjsProcessRunnerWithoutShell(): void
    {
        require_once $this->repoRoot . '/include/function_dependencies.php';

        $binDir = $this->tmpDir . '/bins';
        mkdir($binDir, 0775, true);
        $fakeFfmpeg = $this->createFakeExecutable($binDir, 'ffmpeg', 'echo "ffmpeg 6.1"; exit 0');
        $fakeFfprobe = $this->createFakeExecutable($binDir, 'ffprobe', 'echo "ffprobe 6.1"; exit 0');
        $this->createFakeExecutable($binDir, 'mediainfo', 'exit 1');

        self::assertTrue(check($fakeFfmpeg));
        self::assertFalse(check('/bin/sh'));
        self::assertFalse(check('ffmpeg; id'));

        $conf = [
            'ffmpeg_dir'        => $binDir,
            'vjs_mediainfo_dir' => $binDir,
            'vjs_exiftool_dir'  => $binDir,
        ];
        $GLOBALS['conf'] = $conf;
        $sync_options = (new VjsSyncOptions())->toRuntimeArray();
        $warnings = [];

        include $this->repoRoot . '/include/function_dependencies.php';

        self::assertSame(realpath($fakeFfmpeg), $sync_options['ffmpeg']);
        self::assertSame(realpath($fakeFfprobe), $sync_options['ffprobe']);
        self::assertFalse($sync_options['mediainfo']);
        self::assertFalse($sync_options['exiftool']);
        self::assertTrue($sync_options['metadata']);
        self::assertTrue($sync_options['poster']);
        self::assertSame([], $warnings);
    }

    public function testMetadataProbesNeverDieAndParseValidPayloadsCleanly(): void
    {
        require_once $this->repoRoot . '/include/mediainfo.php';
        require_once $this->repoRoot . '/include/ffprobe.php';
        require_once $this->repoRoot . '/include/exiftool.php';

        $videoFile = $this->tmpDir . '/clip.mp4';
        file_put_contents($videoFile, 'dummy-mp4');

        // Broken probes must record errors without calling die() or mutating LANG
        $origLang = getenv('LANG');
        $badMi = $this->createFakeExecutable($this->tmpDir, 'mediainfo', 'echo "not-xml"; exit 0');
        $badFf = $this->createFakeExecutable($this->tmpDir, 'ffprobe', 'echo "not-json"; exit 1');
        $badEx = $this->createFakeExecutable($this->tmpDir, 'exiftool', 'echo ""; exit 1');

        $miFail = vjs_probe_mediainfo($badMi, $videoFile);
        self::assertSame([], $miFail['exif']);
        self::assertNotEmpty($miFail['errors']);

        $ffFail = vjs_probe_ffprobe($badFf, $videoFile);
        self::assertSame([], $ffFail['exif']);
        self::assertNotEmpty($ffFail['errors']);

        $exFail = vjs_probe_exiftool($badEx, $videoFile);
        self::assertSame([], $exFail['exif']);
        self::assertNotEmpty($exFail['errors']);
        self::assertSame($origLang, getenv('LANG'));

        // Valid ExifTool rational Duration struct (Scale 1/600, Value 9000 -> 15.0s)
        $okDir = $this->tmpDir . '/ok_bins';
        mkdir($okDir, 0775, true);
        $okExiftool = $this->createFakeExecutable(
            $okDir,
            'exiftool',
            'printf \'[{"FileSize":2048,"ImageWidth":1920,"ImageHeight":1080,"Duration":{"Scale":"1/600","Value":9000},"Title":"Clip"}]\''
        );
        $exOk = vjs_probe_exiftool($okExiftool, $videoFile);
        self::assertSame([], $exOk['errors']);
        self::assertSame(15.0, $exOk['exif']['DurationSeconds']);
        self::assertSame('00:00:15.000', $exOk['exif']['Duration']);
        self::assertSame('1920', $exOk['exif']['width']);

        // Valid MediaInfo XML with child elements (must cast to scalar strings, no SimpleXMLElement)
        $okMi = $this->createFakeExecutable(
            $okDir,
            'mediainfo',
            'printf \'<MediaInfo version="2.0"><media><track type="General"><FileSize>4096</FileSize><Duration>12.5</Duration><Title>Sunset</Title></track><track type="Video"><Width>1280</Width><Height>720</Height></track></media></MediaInfo>\''
        );
        $miOk = vjs_probe_mediainfo($okMi, $videoFile);
        self::assertSame([], $miOk['errors']);
        self::assertSame('Sunset', $miOk['exif']['Title']);
        self::assertIsString($miOk['exif']['Title']);
        self::assertSame('1280', $miOk['exif']['width']);
        self::assertSame(12.5, $miOk['exif']['DurationSeconds']);
    }

    public function testMetadataTagsNeutralizeSqliTagIdSpoofingAndEnforceBounds(): void
    {
        require_once $this->repoRoot . '/include/function_sync.php';

        $longTag = str_repeat('x', 300);
        $extraTags = [];
        for ($i = 1; $i <= 60; $i++) {
            $extraTags[] = 'tag_' . $i;
        }
        $maliciousRaw = implode(',', array_merge([
            'nature',
            "O'Brien' OR 1=1 --",
            '~~42~~',
            ' ~~99~~ ',
            'sneaky~~7~~tag',
            '<script>alert(1)</script>holiday',
            $longTag,
        ], $extraTags));

        $sanitized = vjs_sanitize_metadata_tags($maliciousRaw);

        self::assertCount(50, $sanitized, 'Tags must be capped at <= 50');
        self::assertNotContains('~~42~~', $sanitized);
        self::assertNotContains('~~99~~', $sanitized);
        foreach ($sanitized as $tag) {
            self::assertDoesNotMatchRegularExpression('/~~\d+~~/', $tag, 'Piwigo ~~id~~ tag spoofing must be stripped/rejected');
            self::assertLessThanOrEqual(255, strlen($tag), 'Each tag must be capped at <= 255 chars');
            self::assertStringNotContainsString('<script>', $tag);
        }
        self::assertContains("O'Brien' OR 1=1 --", $sanitized);
        self::assertContains('alert(1)holiday', $sanitized);

        // Execute full sync tag bridge and verify pwg_db_real_escape_string() before get_tag_ids()
        $ids = vjs_sync_metadata_tags($maliciousRaw, 77);
        self::assertNotEmpty($ids);
        self::assertCount(1, PiwigoTestStubs::$tagIdsCalls);
        $passedCsv = PiwigoTestStubs::$tagIdsCalls[0]['rawTags'];
        self::assertStringContainsString("O\\'Brien\\' OR 1=1 --", $passedCsv);
        self::assertDoesNotMatchRegularExpression('/~~\d+~~/', $passedCsv);
        self::assertCount(1, PiwigoTestStubs::$addTagsCalls);
        self::assertSame([77], PiwigoTestStubs::$addTagsCalls[0]['imageIds']);
    }

    public function testFunctionSyncDualContractTextSanitizationJsonCodecAndSymlinkRefusal(): void
    {
        require_once $this->repoRoot . '/include/function_sync.php';

        $binDir = $this->tmpDir . '/sync_bins';
        mkdir($binDir, 0775, true);

        // Fake ffprobe returns XSS in title/description/author + SQLi & ~~13~~ in keywords
        $ffprobeJson = json_encode([
            'format' => [
                'size'     => '10240',
                'duration' => '12.0',
                'tags'     => [
                    'title'       => '<script>alert(1)</script>Vacation',
                    'description' => '<img src=x onerror=alert(2)>Beach clip',
                    'author'      => '<b>Alice</b>',
                    'keywords'    => "sunny, ~~13~~, O'Reilly' UNION SELECT 1--",
                ],
            ],
            'streams' => [
                ['codec_type' => 'video', 'width' => 1280, 'height' => 720, 'avg_frame_rate' => '30/1'],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'cat <<\'EOF\'' . "\n" . $ffprobeJson . "\nEOF\n"
        );

        // Fake ffmpeg writes dummy image bytes to its last argument (output path)
        $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'for last; do :; done' . "\n"
            . 'printf "FAKEJPEGDATA" > "$last"' . "\n"
            . 'exit 0'
        );

        $videoDir = $this->tmpDir . '/videos';
        mkdir($videoDir, 0775, true);
        $videoFile = $videoDir . '/holiday.mp4';
        file_put_contents($videoFile, 'fake-mp4-content');

        $GLOBALS['conf'] = [
            'ffmpeg_dir'             => $binDir,
            'vjs_mediainfo_dir'      => $binDir,
            'vjs_exiftool_dir'       => $binDir,
            'allow_html_in_metadata' => false,
        ];

        // 1. Test callable vjs_run_sync() contract
        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 10, 'file' => 'holiday.mp4', 'path' => $videoFile, 'representative_ext' => null],
        ]);

        $opts = new VjsSyncOptions(
            metadata: true,
            representative: true,
            poster: true,
            postersec: 2.0,
            output: 'jpg',
            posteroverwrite: true,
            thumb: false,
            simulate: false,
        );
        $res = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images', $opts, ['pre-warn']);

        self::assertSame([], $res['errors']);
        self::assertContains('pre-warn', $res['warnings']);
        self::assertSame(1, $res['videos']);
        self::assertSame(1, $res['metadata']);
        self::assertSame(1, $res['posters']);
        self::assertSame(1, $res['summary']['NB_ELEMENTS_POSTER']);
        self::assertSame(1, $res['summary']['NB_ELEMENTS_EXIF']);
        self::assertSame(1, $res['summary']['NB_ELEMENTS_CANDIDATES']);
        self::assertSame(0, $res['summary']['NB_ERRORS']);
        self::assertFileExists($videoDir . '/pwg_representative/holiday.jpg');
        self::assertFileExists($videoDir . '/pwg_representative/index.php');

        // Verify strip_tags() on author/name/comment and JSON encoding for image_videojs.metadata
        $joinedQueries = implode("\n", PiwigoTestStubs::$queries);
        self::assertStringNotContainsString('<script>', $joinedQueries);
        self::assertStringNotContainsString('<img ', $joinedQueries);
        self::assertStringNotContainsString('<b>Alice</b>', $joinedQueries);
        self::assertStringContainsString('alert(1)Vacation', $joinedQueries);
        self::assertStringContainsString('Beach clip', $joinedQueries);
        self::assertStringContainsString('Alice', $joinedQueries);
        self::assertStringContainsString("SET `representative_ext`='jpg' WHERE `id`=10", $joinedQueries);

        $metaInsert = null;
        foreach (PiwigoTestStubs::$queries as $q) {
            if (str_contains($q, 'INSERT INTO piwigo_image_videojs')) {
                $metaInsert = $q;
                break;
            }
        }
        self::assertNotNull($metaInsert);
        self::assertMatchesRegularExpression('/VALUES \(\'(\{.*?\})\', CURDATE\(\), 10\)/', $metaInsert);
        preg_match('/VALUES \(\'(\{.*?\})\', CURDATE\(\), 10\)/', $metaInsert, $m);
        self::assertArrayHasKey(1, $m);
        $decodedPersisted = json_decode(stripslashes($m[1]), true);
        self::assertIsArray($decodedPersisted, 'Metadata must be persisted as valid JSON');
        self::assertSame(12, $decodedPersisted['DurationSeconds']);
        self::assertSame('Alice', $decodedPersisted['author']);
        self::assertSame('alert(1)Vacation', $decodedPersisted['Title']);
        self::assertSame('Beach clip', $decodedPersisted['Description']);
        self::assertStringNotContainsString('a:', $metaInsert, 'Metadata must not use PHP serialize()');

        // Verify SEC-MISSED-001 tags escaping during sync
        self::assertCount(1, PiwigoTestStubs::$tagIdsCalls);
        self::assertStringContainsString("O\\'Reilly\\' UNION SELECT 1--", PiwigoTestStubs::$tagIdsCalls[0]['rawTags']);
        self::assertDoesNotMatchRegularExpression('/~~\d+~~/', PiwigoTestStubs::$tagIdsCalls[0]['rawTags']);

        // 2. Test backward-compatible procedural include contract (board #51)
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 11, 'file' => 'holiday.mp4', 'path' => $videoFile, 'representative_ext' => null],
        ]);
        $query = 'SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=11';
        $sync_options = [
            'metadata'        => true,
            'representative'  => false,
            'poster'          => true,
            'postersec'       => 1.0,
            'output'          => 'php; id', // Malicious output must be sanitized to 'jpg'
            'posteroverwrite' => true,
            'thumb'           => false,
            'simulate'        => false,
        ];
        $warnings = ['existing-warning'];
        $errors = [];
        $infos = [];

        include $this->repoRoot . '/include/function_sync.php';

        self::assertSame([], $errors);
        self::assertContains('existing-warning', $warnings);
        self::assertSame(1, $videos);
        self::assertSame(1, $metadata);
        self::assertSame(1, $posters);
        self::assertNotEmpty($sync_infos);
        self::assertStringContainsString(
            "SET `representative_ext`='jpg' WHERE `id`=11",
            implode("\n", PiwigoTestStubs::$queries)
        );

        // 3. Test symlink output refusal (SEC-EXEC-010)
        PiwigoTestStubs::reset();
        $victimFile = $this->tmpDir . '/victim.txt';
        file_put_contents($victimFile, 'DO-NOT-OVERWRITE');
        $posterPath = $videoDir . '/pwg_representative/holiday.jpg';
        @unlink($posterPath);
        symlink($victimFile, $posterPath);

        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 12, 'file' => 'holiday.mp4', 'path' => $videoFile, 'representative_ext' => null],
        ]);
        $symRes = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=12', $opts);
        self::assertNotEmpty($symRes['errors'], 'Symlinked poster target must be refused');
        self::assertSame('DO-NOT-OVERWRITE', file_get_contents($victimFile));

        // 4. Test malicious serialized metadata in image_videojs is safely rejected by VjsMetadataCodec::decode()
        PiwigoTestStubs::reset();
        @unlink($posterPath);
        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 13, 'file' => 'holiday.mp4', 'path' => $videoFile, 'representative_ext' => null],
        ]);
        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 13, 'metadata' => 'O:8:"stdClass":1:{s:3:"cmd";s:2:"id";}'],
        ]);
        $posterOnlyOpts = new VjsSyncOptions(metadata: false, representative: false, poster: true, simulate: false);
        $gadgetRes = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=13', $posterOnlyOpts);
        self::assertNotEmpty($gadgetRes['warnings']);
        self::assertSame(0, $gadgetRes['posters']);
    }

    public function testFunctionUploadBlocksWhenSyncDisabledAndValidatesConfigWhenEnabled(): void
    {
        require_once $this->repoRoot . '/include/function_upload.php';

        // 1. SEC-MISSED-004: enable_synchronization = false MUST block immediately before any DB query or sync
        $GLOBALS['conf'] = [
            'enable_synchronization' => false,
            'vjs_sync'               => ['output' => 'jpg', 'simulate' => true],
        ];
        vjs_end_add_uploaded_file(['id' => 42]);
        self::assertSame([], PiwigoTestStubs::$queries, 'Upload sync must execute 0 queries when enable_synchronization is false');

        // 2. When enabled, stored $conf['vjs_sync'] must be validated via VjsSyncOptions::fromConfig() with simulate=false
        PiwigoTestStubs::reset();
        $binDir = $this->tmpDir . '/upload_bins';
        mkdir($binDir, 0775, true);
        $pwnMarker = $this->tmpDir . '/upload_pwn';

        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'printf \'{"format":{"size":"4096","duration":"8.0"},"streams":[{"codec_type":"video","width":640,"height":360}]}\''
        );
        $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'for last; do :; done' . "\n"
            . 'printf "JPGDATA" > "$last"' . "\n"
            . 'exit 0'
        );

        $videoDir = $this->tmpDir . '/up_video';
        mkdir($videoDir, 0775, true);
        $videoFile = $videoDir . '/upload.mp4';
        file_put_contents($videoFile, 'mp4-bytes');

        $GLOBALS['conf'] = [
            'enable_synchronization' => true,
            'ffmpeg_dir'             => $binDir,
            'vjs_mediainfo_dir'      => $binDir,
            'vjs_exiftool_dir'       => $binDir,
            'never_delete_originals' => true,
            'vjs_sync'               => [
                'ffmpeg'    => '/bin/sh',
                'output'    => 'php; touch ' . $pwnMarker,
                'postersec' => -10,
                'thumb'     => false,
                'simulate'  => true, // Upload hook must force simulate=false on validated options
            ],
        ];

        $videoRow = [['id' => 42, 'file' => 'upload.mp4', 'path' => $videoFile, 'representative_ext' => null]];
        PiwigoTestStubs::$queryHandler = static function (string $sql) use ($videoRow): array {
            if (str_starts_with(trim($sql), 'SELECT')) {
                return $videoRow;
            }
            return [];
        };

        vjs_end_add_uploaded_file(['id' => 42]);

        self::assertFileDoesNotExist($pwnMarker);
        self::assertFileExists($videoDir . '/pwg_representative/upload.jpg');
        $joined = implode("\n", PiwigoTestStubs::$queries);
        self::assertStringContainsString("SET `representative_ext`='jpg' WHERE `id`=42", $joined);
        self::assertStringNotContainsString('php;', $joined);
    }

    public function testMaintainClassMigratesLegacyPlayersSchemaAndPassesNativeArrays(): void
    {
        require_once $this->repoRoot . '/maintain.class.php';

        $maintain = new piwigo_videojs_maintain('piwigo-videojs');

        // 1. Fresh install creates InnoDB/utf8mb4/MEDIUMTEXT table and stores native arrays without binary paths
        $GLOBALS['conf'] = [];
        $errors = [];
        $maintain->install('2.9.0', $errors);

        self::assertSame([], $errors);
        $confUpdatesByParam = [];
        foreach (PiwigoTestStubs::$confUpdates as $upd) {
            $confUpdatesByParam[$upd['param']] = $upd;
        }
        self::assertArrayHasKey('vjs_conf', $confUpdatesByParam);
        self::assertIsArray($confUpdatesByParam['vjs_conf']['value']);
        self::assertTrue($confUpdatesByParam['vjs_conf']['updateGlobal']);
        self::assertSame('html5-player.tpl', $confUpdatesByParam['vjs_conf']['value']['player']);

        self::assertArrayHasKey('vjs_sync', $confUpdatesByParam);
        self::assertIsArray($confUpdatesByParam['vjs_sync']['value']);
        self::assertTrue($confUpdatesByParam['vjs_sync']['updateGlobal']);
        self::assertArrayNotHasKey('ffmpeg', $confUpdatesByParam['vjs_sync']['value']);
        self::assertArrayNotHasKey('ffprobe', $confUpdatesByParam['vjs_sync']['value']);
        self::assertArrayNotHasKey('mediainfo', $confUpdatesByParam['vjs_sync']['value']);
        self::assertArrayNotHasKey('exiftool', $confUpdatesByParam['vjs_sync']['value']);

        self::assertArrayHasKey('vjs_customcss', $confUpdatesByParam);
        self::assertTrue($confUpdatesByParam['vjs_customcss']['updateGlobal']);

        $allQueries = implode("\n", PiwigoTestStubs::$queries);
        self::assertStringContainsString('MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $allQueries);
        self::assertStringContainsString('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', $allQueries);
        self::assertStringNotContainsString('ENGINE=MyISAM', $allQueries);

        // 2. activate() migrates all legacy vjs-{4,5,6}-player.tpl -> vjs-7-player.tpl and legacy serialized strings
        foreach (['vjs-4-player.tpl', 'vjs-5-player.tpl', 'vjs-6-player.tpl'] as $legacyPlayer) {
            PiwigoTestStubs::reset();
            $GLOBALS['conf'] = [
                'vjs_conf' => serialize([
                    'skin'   => 'vjs-redtube-skin',
                    'player' => $legacyPlayer,
                ]),
            ];
            $maintain->activate('2.9.0', $errors);

            self::assertCount(1, PiwigoTestStubs::$confUpdates, "activate() must migrate {$legacyPlayer}");
            $upd = PiwigoTestStubs::$confUpdates[0];
            self::assertSame('vjs_conf', $upd['param']);
            self::assertIsArray($upd['value'], 'conf_update_param() must receive native PHP array');
            self::assertTrue($upd['updateGlobal']);
            self::assertSame('vjs-7-player.tpl', $upd['value']['player']);
            self::assertSame('vjs-default-skin', $upd['value']['skin']);
        }

        // 3. update() migrates legacy player + strips legacy binary keys + runs ALTER TABLE to InnoDB/utf8mb4/MEDIUMTEXT
        PiwigoTestStubs::reset();
        $GLOBALS['conf'] = [
            'vjs_conf' => VjsMetadataCodec::encode(['player' => 'vjs-6-player.tpl', 'controls' => false]),
            'vjs_sync' => serialize(['ffmpeg' => '/usr/bin/ffmpeg', 'output' => 'png', 'postersec' => 6]),
            'vjs_customcss' => '',
        ];
        $maintain->update('2.8.0', '2.9.0', $errors);

        $updateMap = [];
        foreach (PiwigoTestStubs::$confUpdates as $upd) {
            $updateMap[$upd['param']] = $upd;
        }
        self::assertIsArray($updateMap['vjs_conf']['value']);
        self::assertSame('vjs-7-player.tpl', $updateMap['vjs_conf']['value']['player']);
        self::assertFalse($updateMap['vjs_conf']['value']['controls']);
        self::assertIsArray($updateMap['vjs_sync']['value']);
        self::assertSame('png', $updateMap['vjs_sync']['value']['output']);
        self::assertArrayNotHasKey('ffmpeg', $updateMap['vjs_sync']['value']);

        $alterQueries = implode("\n", PiwigoTestStubs::$queries);
        self::assertStringContainsString('ALTER TABLE `piwigo_image_videojs`', $alterQueries);
        self::assertStringContainsString('ENGINE=InnoDB', $alterQueries);
        self::assertStringContainsString('CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $alterQueries);
        self::assertStringContainsString('MODIFY `metadata` MEDIUMTEXT', $alterQueries);

        // 4. uninstall() uses DROP TABLE IF EXISTS and deletes all 3 params
        PiwigoTestStubs::reset();
        $maintain->uninstall();
        self::assertSame(['vjs_conf', 'vjs_sync', 'vjs_customcss'], PiwigoTestStubs::$confDeletes);
        self::assertStringContainsString('DROP TABLE IF EXISTS `piwigo_image_videojs`;', implode("\n", PiwigoTestStubs::$queries));
    }

    public function testEmptyDbFieldsNeverFallBackToSuperglobalPostInVjsDbSet(): void
    {
        require_once $this->repoRoot . '/include/function_sync.php';

        $binDir = $this->tmpDir . '/post_fallback_bins';
        mkdir($binDir, 0775, true);

        // Probe returns ONLY title (none of filesize/width/height/latitude/longitude/date_creation/rotation)
        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'printf \'{"format":{"tags":{"title":"Title Only"}},"streams":[]}\''
        );

        $videoFile = $this->tmpDir . '/title_only.mp4';
        file_put_contents($videoFile, 'mp4-bytes');

        $GLOBALS['conf'] = [
            'ffmpeg_dir'        => $binDir,
            'vjs_mediainfo_dir' => $binDir,
            'vjs_exiftool_dir'  => $binDir,
        ];

        // Poison $_POST with Piwigo image DB column names that vjs_dbSet() would read if $dbData is []
        $_POST = [
            'width'    => '9999',
            'height'   => '8888',
            'latitude' => '12.345',
            'rotation' => '2',
        ];

        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 55, 'file' => 'title_only.mp4', 'path' => $videoFile, 'representative_ext' => null],
        ]);

        $opts = new VjsSyncOptions(
            metadata: true,
            representative: false,
            poster: false,
            thumb: false,
            simulate: false,
        );
        $res = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=55', $opts);

        self::assertSame([], $res['errors']);
        self::assertSame(1, $res['metadata']);

        $updateSql = null;
        foreach (PiwigoTestStubs::$queries as $q) {
            if (str_starts_with($q, 'UPDATE piwigo_images SET ')) {
                $updateSql = $q;
                break;
            }
        }
        self::assertNotNull($updateSql);
        self::assertStringNotContainsString('`width`', $updateSql, 'Empty $dbData must never fall back to $_POST[width]');
        self::assertStringNotContainsString('`height`', $updateSql, 'Empty $dbData must never fall back to $_POST[height]');
        self::assertStringNotContainsString('`latitude`', $updateSql, 'Empty $dbData must never fall back to $_POST[latitude]');
        self::assertStringNotContainsString('9999', $updateSql);
        self::assertStringContainsString("`name`=IF(`name` IS NULL OR `name`='', 'Title Only', `name`)", $updateSql);
    }

    public function testSyncInfosAndMetadataSummariesEmitPlainTextWithoutHtmlEntities(): void
    {
        require_once $this->repoRoot . '/include/function_sync.php';

        $binDir = $this->tmpDir . '/plaintext_bins';
        mkdir($binDir, 0775, true);

        // Emit >6 metadata fields so vjs_pprint_r() crosses its 6-key chunk boundary
        $ffprobeJson = json_encode([
            'format' => [
                'size'     => '20480',
                'duration' => '10.0',
                'bit_rate' => '128000',
                'tags'     => [
                    'title'       => 'Plain Text Video',
                    'description' => 'Testing plain text output',
                    'author'      => 'Bob',
                    'genre'       => 'Documentary',
                ],
            ],
            'streams' => [
                ['codec_type' => 'video', 'width' => 1920, 'height' => 1080, 'avg_frame_rate' => '25/1'],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'cat <<\'EOF\'' . "\n" . $ffprobeJson . "\nEOF\n"
        );
        $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'for last; do :; done' . "\n"
            . 'printf "THUMBDATA" > "$last"' . "\n"
            . 'exit 0'
        );

        $videoDir = $this->tmpDir . '/plain_vid';
        mkdir($videoDir, 0775, true);
        $videoFile = $videoDir . '/sample.mp4';
        file_put_contents($videoFile, 'mp4-bytes');

        $GLOBALS['conf'] = [
            'ffmpeg_dir'        => $binDir,
            'vjs_mediainfo_dir' => $binDir,
            'vjs_exiftool_dir'  => $binDir,
        ];

        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 66, 'file' => 'sample.mp4', 'path' => $videoFile, 'representative_ext' => null],
        ]);

        $opts = new VjsSyncOptions(
            metadata: true,
            representative: false,
            poster: false,
            thumb: true,
            thumbsec: 5,
            thumboverwrite: true,
            simulate: false,
        );
        $res = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=66', $opts);

        self::assertSame([], $res['errors']);
        self::assertSame(1, $res['metadata']);
        self::assertGreaterThanOrEqual(2, $res['thumbs']);
        self::assertNotEmpty($res['infos']);
        self::assertNotEmpty($res['sync_infos'][0]['metadata']);

        foreach ($res['infos'] as $line) {
            self::assertStringNotContainsString('<br', strtolower($line), 'Sync infos must not embed raw <br> HTML');
            self::assertStringNotContainsString('&nbsp;', $line, 'Sync infos must not embed raw &nbsp; entities');
        }
        $metaSummary = (string) $res['sync_infos'][0]['metadata'];
        self::assertStringNotContainsString('<br', strtolower($metaSummary));
        self::assertStringNotContainsString('&nbsp;', $metaSummary);
        self::assertFalse(str_ends_with($metaSummary, ','), 'Metadata summary must not end with trailing comma');
    }
}
