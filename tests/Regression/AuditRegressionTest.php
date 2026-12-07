<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Regression;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use PiwigoVideoJs\Admin\AdminRouter;
use PiwigoVideoJs\Admin\BatchManagerController;
use PiwigoVideoJs\Admin\ConfigController;
use PiwigoVideoJs\Admin\PhotoEditController;
use PiwigoVideoJs\Admin\SyncController;
use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Config\PluginConfig;
use PiwigoVideoJs\Config\SyncOptions;
use PiwigoVideoJs\Metadata\ExiftoolExtractor;
use PiwigoVideoJs\Metadata\FfprobeExtractor;
use PiwigoVideoJs\Metadata\MediainfoExtractor;
use PiwigoVideoJs\Metadata\MetadataFormatter;
use PiwigoVideoJs\Metadata\VideoMetadata;
use PiwigoVideoJs\Player\PlayerViewModelBuilder;
use PiwigoVideoJs\Player\PublicMetadataInjector;
use PiwigoVideoJs\Security\CssSanitizer;
use PiwigoVideoJs\Security\MetadataCodec;
use PiwigoVideoJs\Security\ProcessRunner;
use PiwigoVideoJs\Security\StrmUrlValidator;
use PiwigoVideoJs\Sync\ArtifactCleaner;
use PiwigoVideoJs\Sync\PosterExtractor;
use PiwigoVideoJs\Sync\VideoSyncCoordinator;
use PiwigoVideoJs\Sync\VideoSyncState;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Recording Smarty template stand-in for real admin/player controller execution in regression tests.
 */
final class RegressionTemplateStub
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

    /**
     * @param string|array<string, mixed> $key
     */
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
 * 30-Case Audit Regression Test Suite (TC-01 through TC-30) mapped 1:1 to Volume IX §9.4.1.
 * Exercises real production classes, admin controllers, templates, i18n catalogs, and repository gates.
 */
final class AuditRegressionTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;

    /** @var array<string, mixed> */
    private array $savedServer = [];

    protected function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 2);
        $this->tmpDir = sys_get_temp_dir() . '/vjs_audit_reg_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);

        $this->savedServer = $_SERVER;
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
            'never_delete_originals'  => false,
            'allow_html_in_metadata'  => false,
            'show_exif'               => true,
            'show_exif_fields'        => ['Make', 'Model', 'DateTimeOriginal', 'COMPUTED;ApertureFNumber'],
            'file_ext'                => ['jpg', 'png'],
            'vjs_conf'                => PluginConfig::defaults(),
            'vjs_sync'                => SyncOptions::defaults(),
            'vjs_customcss'           => '',
        ];
        $GLOBALS['template'] = new RegressionTemplateStub();
        $GLOBALS['logger'] = new class {
            /** @var list<string> */
            public array $messages = [];
            public function debug(string $msg): void
            {
                $this->messages[] = 'DEBUG: ' . $msg;
            }
            public function warn(string $msg): void
            {
                $this->messages[] = 'WARN: ' . $msg;
            }
            public function error(string $msg): void
            {
                $this->messages[] = 'ERROR: ' . $msg;
            }
        };

        require_once $this->repoRoot . '/main.inc.php';
        require_once $this->repoRoot . '/admin/admin_boot.php';
    }

    protected function tearDown(): void
    {
        $this->removeDirRecursive($this->tmpDir);
        $_SERVER = $this->savedServer;
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        $_SESSION = [];
        PiwigoTestStubs::reset();
        unset($GLOBALS['logger']);
    }

    private function removeDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        @chmod($dir, 0775);
        $entries = scandir($dir);
        if (!is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($path) || is_file($path)) {
                @chmod($path, 0664);
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDirRecursive($path);
            }
        }
        @rmdir($dir);
    }

    private function createFakeExecutable(string $dir, string $name, string $body): string
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, "#!/bin/sh\n" . $body . "\n");
        chmod($path, 0755);
        return $path;
    }

    private function includeAdminScript(string $relativePath): void
    {
        global $template, $conf, $lang, $page, $prefixeTable, $user, $picture;
        $lang = [];
        include $this->repoRoot . '/' . ltrim($relativePath, '/');
    }

    /**
     * @param list<string> $argv
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runSubprocess(array $argv): array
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

    private function assertContainsNoObjects(mixed $value, string $path = 'root'): void
    {
        self::assertFalse(
            is_object($value),
            sprintf('Unexpected object of class %s leaked at %s', is_object($value) ? get_class($value) : '', $path)
        );
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $this->assertContainsNoObjects($v, $path . '.' . (string) $k);
            }
        }
    }

    // -------------------------------------------------------------------------
    // TC-01: SyncOptions rejects postersec shell injection & accepts valid 0
    // -------------------------------------------------------------------------
    public function testTc01SyncOptionsRejectsPostersecShellInjectionAndAcceptsZero(): void
    {
        $base = new SyncOptions();
        $sentinelFile = $this->tmpDir . '/tc01_pwned';

        $maliciousPayloads = [
            '0; id',
            '0$(touch ' . $sentinelFile . ')',
            '.1; id',
            '4`touch ' . $sentinelFile . '`',
            '-2',
            '999999',
        ];

        foreach ($maliciousPayloads as $payload) {
            $res = SyncOptions::fromPost(['postersec' => addslashes($payload), 'poster' => '1'], $base);
            self::assertSame(4.0, $res['options']->postersec, "Rejected payload '{$payload}' must fall back to 4.0");
            self::assertNotEmpty($res['warnings'], "Rejected payload '{$payload}' must emit a validation warning");
            self::assertFileDoesNotExist($sentinelFile, 'Validation must never trigger shell execution');
        }

        // Valid zero and fractional seconds MUST be accepted cleanly
        foreach ([['0', 0.0], ['0.0', 0.0], ['4.25', 4.25], ['120', 120.0]] as [$validInput, $expected]) {
            $res = SyncOptions::fromPost(['postersec' => $validInput, 'poster' => '1'], $base);
            self::assertSame($expected, $res['options']->postersec);
            self::assertSame([], $res['warnings']);
        }
    }

    // -------------------------------------------------------------------------
    // TC-02: SyncOptions rejects output command/SQL/path-traversal payloads
    // -------------------------------------------------------------------------
    public function testTc02SyncOptionsRejectsOutputInjectionAndPathTraversal(): void
    {
        $base = new SyncOptions();

        foreach (['jpg" $(id) "', 'php', '../shell.php', "jpg' OR 1=1--", 'webp', "png\0.php"] as $payload) {
            $res = SyncOptions::fromPost(['output' => addslashes($payload), 'poster' => '1'], $base);
            self::assertSame('jpg', $res['options']->output, "Disallowed output '{$payload}' must normalize to jpg");
            self::assertNotEmpty($res['warnings'], "Disallowed output '{$payload}' must emit warning");
        }

        foreach ([['jpg', 'jpg'], ['JPG', 'jpg'], ['png', 'png'], ['PNG', 'png']] as [$valid, $expected]) {
            $res = SyncOptions::fromPost(['output' => $valid, 'poster' => '1'], $base);
            self::assertSame($expected, $res['options']->output);
            self::assertSame([], $res['warnings']);
        }
    }

    // -------------------------------------------------------------------------
    // TC-03: SyncOptions rejects thumbsize injection & clamps thumbsec
    // -------------------------------------------------------------------------
    public function testTc03SyncOptionsRejectsThumbsizeInjectionAndClampsThumbsec(): void
    {
        $base = new SyncOptions();

        foreach (["120'$(id)'x68", '120x68;id', '10x10', '9999x9999', '0x0', 'abc'] as $badSize) {
            $res = SyncOptions::fromPost(['thumbsize' => addslashes($badSize), 'thumb' => '1'], $base);
            self::assertSame('120x68', $res['options']->thumbsize, "Bad thumbsize '{$badSize}' must reset to 120x68");
            self::assertSame(120, $res['options']->thumbWidth);
            self::assertSame(68, $res['options']->thumbHeight);
            self::assertNotEmpty($res['warnings']);
        }

        // Negative and non-integer fractional thumbsec rejected cleanly to safe default 5
        foreach (['-5', '0.001', '-0.5', '5;id'] as $badThumbsec) {
            $res = SyncOptions::fromPost(['thumbsec' => addslashes($badThumbsec), 'thumb' => '1'], $base);
            self::assertSame(5, $res['options']->thumbsec, "Invalid thumbsec '{$badThumbsec}' must default to 5");
            self::assertNotEmpty($res['warnings']);
        }

        // Integer boundary clamping [1..600]
        $zeroRes = SyncOptions::fromPost(['thumbsec' => '0', 'thumbsize' => '160X90'], $base);
        self::assertSame(1, $zeroRes['options']->thumbsec);
        self::assertSame('160x90', $zeroRes['options']->thumbsize);
        self::assertSame(160, $zeroRes['options']->thumbWidth);
        self::assertSame(90, $zeroRes['options']->thumbHeight);

        $hugeRes = SyncOptions::fromPost(['thumbsec' => '9999'], $base);
        self::assertSame(600, $hugeRes['options']->thumbsec);

        // Persisted/config negative and zero thumbsec clamped strictly to [1..600]
        $fromCfg = SyncOptions::fromConfig(['thumbsec' => -10, 'thumbsize' => 'bad']);
        self::assertSame(1, $fromCfg->thumbsec);
        self::assertSame('120x68', $fromCfg->thumbsize);
    }

    // -------------------------------------------------------------------------
    // TC-04: ProcessRunner rejects tainted binaries & executes argv-only
    // -------------------------------------------------------------------------
    public function testTc04ProcessRunnerRejectsTaintedBinariesAndPassesMetacharactersViaArgvOnly(): void
    {
        // 1. Tainted binary paths and disallowed tools strictly rejected
        self::assertNull(ProcessRunner::resolveBinary('ffmpeg', '/usr/bin/ffmpeg; id'));
        self::assertNull(ProcessRunner::resolveBinary('ffmpeg', '/usr/bin', 'ffmpeg; id'));
        self::assertNull(ProcessRunner::resolveBinary('ffmpeg', '/usr/bin', '../ffmpeg'));
        self::assertNull(ProcessRunner::resolveBinary('ffmpeg', '/usr/bin', "ffmpeg\0"));
        self::assertNull(ProcessRunner::resolveBinary('sh', '/bin', 'sh'));

        $badRun = ProcessRunner::run('ffmpeg', '/bin/sh', ['-c', 'id']);
        self::assertFalse($badRun->succeeded());
        self::assertSame(-1, $badRun->exitCode);

        // 2. Real argv-only execution on filename containing shell metacharacters
        $binDir = $this->tmpDir . '/tc04_bin';
        $argvLog = $this->tmpDir . '/tc04_argv.log';
        $sentinelRel = 'vjs_tc04_pwned_' . bin2hex(random_bytes(4));
        $sentinelCwd = getcwd() . DIRECTORY_SEPARATOR . $sentinelRel;
        $sentinelTmp = $this->tmpDir . DIRECTORY_SEPARATOR . $sentinelRel;

        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'printf "%s\n" "$@" > ' . escapeshellarg($argvLog) . "\n" . 'echo "{}"'
        );
        $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'for last; do :; done' . "\n" . 'printf "%s\n" "$@" > ' . escapeshellarg($argvLog) . "\n" . 'printf "JPEG" > "$last"'
        );

        $ffprobeBin = ProcessRunner::resolveBinary('ffprobe', $binDir);
        $ffmpegBin = ProcessRunner::resolveBinary('ffmpeg', $binDir);
        self::assertNotNull($ffprobeBin);
        self::assertNotNull($ffmpegBin);

        $metacharName = 'a"$(touch ' . $sentinelRel . ')`id`;.mp4';
        $videoPath = $this->tmpDir . '/' . $metacharName;
        self::assertNotFalse(file_put_contents($videoPath, 'fake-mp4'));
        $realVideoPath = (string) realpath($videoPath);

        $probeRes = ProcessRunner::probeWithFfprobe($ffprobeBin, $videoPath);
        self::assertTrue($probeRes->succeeded());
        self::assertFileDoesNotExist($sentinelCwd, 'Shell command substitution in filename MUST NOT execute');
        self::assertFileDoesNotExist($sentinelTmp, 'Shell command substitution in filename MUST NOT execute');
        $probeLines = file($argvLog, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($probeLines);
        self::assertContains($realVideoPath, $probeLines, 'Literal metacharacter path must arrive intact in argv');

        $outImg = $this->tmpDir . '/poster.jpg';
        $frameRes = ProcessRunner::extractFrameWithFfmpeg($ffmpegBin, $videoPath, $outImg, 1.0, 'jpg');
        self::assertTrue($frameRes->succeeded());
        self::assertFileExists($outImg);
        self::assertFileDoesNotExist($sentinelCwd);
        self::assertFileDoesNotExist($sentinelTmp);
        $ffmpegLines = file($argvLog, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($ffmpegLines);
        self::assertContains($realVideoPath, $ffmpegLines);
    }

    // -------------------------------------------------------------------------
    // TC-05: ProcessRunner enforces -protocol_whitelist file (anti-SSRF)
    // -------------------------------------------------------------------------
    public function testTc05ProcessRunnerEnforcesFileOnlyProtocolWhitelist(): void
    {
        $m3u8 = $this->tmpDir . '/ssrf_playlist.m3u8';
        file_put_contents($m3u8, "#EXTM3U\n#EXTINF:1.0,\nhttp://127.0.0.1:9999/ssrf\n");
        $realM3u8 = (string) realpath($m3u8);

        $ffprobeArgs = ProcessRunner::buildFfprobeArgs($realM3u8);
        $pwIdx = array_search('-protocol_whitelist', $ffprobeArgs, true);
        $iIdx = array_search('-i', $ffprobeArgs, true);
        self::assertIsInt($pwIdx, 'ffprobe args must contain -protocol_whitelist');
        self::assertIsInt($iIdx);
        self::assertSame('file', $ffprobeArgs[$pwIdx + 1] ?? null, 'ffprobe protocol_whitelist must strictly equal "file"');
        self::assertLessThan($iIdx, $pwIdx, '-protocol_whitelist must precede -i');

        $ffmpegArgs = ProcessRunner::buildFfmpegArgs($realM3u8, $this->tmpDir . '/out.jpg', 0.0, 'jpg');
        $fpwIdx = array_search('-protocol_whitelist', $ffmpegArgs, true);
        $fiIdx = array_search('-i', $ffmpegArgs, true);
        self::assertIsInt($fpwIdx, 'ffmpeg args must contain -protocol_whitelist');
        self::assertIsInt($fiIdx);
        self::assertSame('file', $ffmpegArgs[$fpwIdx + 1] ?? null, 'ffmpeg protocol_whitelist must strictly equal "file"');
        self::assertLessThan($fiIdx, $fpwIdx, '-protocol_whitelist must precede -i');

        // Remote URLs and stream wrappers are rejected before process launch
        self::assertNull(ProcessRunner::validateLocalInputFile('http://127.0.0.1:9999/ssrf'));
        self::assertNull(ProcessRunner::validateLocalInputFile('https://evil.test/video.mp4'));
        self::assertNull(ProcessRunner::validateLocalInputFile('php://filter/resource=/etc/passwd'));

        // Live execution through ProcessRunner passes -protocol_whitelist file verbatim
        $binDir = $this->tmpDir . '/tc05_bin';
        $argvLog = $this->tmpDir . '/tc05_argv.log';
        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'printf "%s\n" "$@" > ' . escapeshellarg($argvLog) . "\n" . 'exit 1'
        );
        $ffprobeBin = ProcessRunner::resolveBinary('ffprobe', $binDir);
        self::assertNotNull($ffprobeBin);
        ProcessRunner::probeWithFfprobe($ffprobeBin, $m3u8);
        $captured = file($argvLog, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($captured);
        $capIdx = array_search('-protocol_whitelist', $captured, true);
        self::assertIsInt($capIdx);
        self::assertSame('file', $captured[$capIdx + 1] ?? null);
    }

    // -------------------------------------------------------------------------
    // TC-06: Metadata tags sanitizer neutralizes SQLi, ~~id~~ spoofing & caps <= 50
    // -------------------------------------------------------------------------
    public function testTc06MetadataTagsSanitizerNeutralizesSqliSpoofingAndCapsCount(): void
    {
        require_once $this->repoRoot . '/include/function_sync.php';

        $spam = [];
        for ($i = 1; $i <= 200; $i++) {
            $spam[] = 'spam_tag_' . $i;
        }
        $raw = "New Year's Eve, x' OR 1=1-- , ~~42~~, <b>Bold</b>, new year's eve, " . implode(', ', $spam);

        $sanitizedViaClass = VideoSyncCoordinator::sanitizeMetadataTags($raw);
        $sanitizedViaAdapter = \vjs_sanitize_metadata_tags($raw);
        self::assertSame($sanitizedViaClass, $sanitizedViaAdapter);

        self::assertLessThanOrEqual(50, count($sanitizedViaClass), 'Sanitized tags must be strictly capped at 50');
        self::assertCount(50, $sanitizedViaClass);
        self::assertSame("New Year's Eve", $sanitizedViaClass[0], "Legitimate apostrophe tag must be preserved verbatim");
        self::assertContains('Bold', $sanitizedViaClass, 'HTML tags inside keywords must be stripped');
        foreach ($sanitizedViaClass as $tag) {
            self::assertDoesNotMatchRegularExpression('/~~\d+~~/', $tag, 'Piwigo internal ~~id~~ syntax must be stripped');
        }

        // Verify SQL escaping before get_tag_ids() AND admin vs non-admin allowCreate enforcement
        PiwigoTestStubs::$isAdmin = true;
        $adminIds = VideoSyncCoordinator::syncMetadataTags("New Year's Eve, x' OR 1=1-- , ~~42~~", 77);
        self::assertCount(2, $adminIds);
        self::assertCount(1, PiwigoTestStubs::$tagIdsCalls);
        self::assertTrue(PiwigoTestStubs::$tagIdsCalls[0]['allowCreate']);
        self::assertStringContainsString("New Year\\'s Eve", PiwigoTestStubs::$tagIdsCalls[0]['rawTags']);
        self::assertStringContainsString("x\\' OR 1=1--", PiwigoTestStubs::$tagIdsCalls[0]['rawTags']);
        self::assertStringNotContainsString('~~42~~', PiwigoTestStubs::$tagIdsCalls[0]['rawTags']);
        self::assertCount(1, PiwigoTestStubs::$addTagsCalls);
        self::assertSame([77], PiwigoTestStubs::$addTagsCalls[0]['imageIds']);

        // Non-admin caller MUST pass allowCreate=false to get_tag_ids()
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$isAdmin = false;
        VideoSyncCoordinator::syncMetadataTags("New Year's Eve", 78);
        self::assertCount(1, PiwigoTestStubs::$tagIdsCalls);
        self::assertFalse(PiwigoTestStubs::$tagIdsCalls[0]['allowCreate'], 'Non-admin must not create new global tags');
    }

    // -------------------------------------------------------------------------
    // TC-07: SyncController & BatchManagerController persist native arrays under addslashes()
    // -------------------------------------------------------------------------
    public function testTc07SyncAndBatchControllersPersistNativeArraysUnderPiwigoAddslashes(): void
    {
        // 1. SyncController::handlePost with Piwigo-style addslashes() POST values
        $syncPost = [
            'submit'     => '1',
            'metadata'   => '1',
            'poster'     => '1',
            'postersec'  => addslashes('2.5'),
            'output'     => addslashes('png'),
            'thumb'      => '1',
            'thumbsec'   => addslashes('15'),
            'thumbsize'  => addslashes('160x90'),
            'cat_id'     => addslashes('0'),
        ];

        $syncRes = SyncController::handlePost(
            $syncPost,
            $GLOBALS['conf'],
            'piwigo_',
            static fn(string $q, SyncOptions $opts, array $w): array => [
                'errors' => [], 'warnings' => $w, 'infos' => [], 'sync_infos' => [], 'summary' => [],
            ]
        );

        self::assertCount(1, PiwigoTestStubs::$confUpdates);
        $storedSync = PiwigoTestStubs::$confUpdates[0]['value'];
        self::assertSame('vjs_sync', PiwigoTestStubs::$confUpdates[0]['param']);
        self::assertIsArray($storedSync, 'conf_update_param(vjs_sync) must persist a native PHP array, not a serialized string');
        self::assertTrue($storedSync['simulate'], 'Persisted vjs_sync must always force simulate=true safety guard');
        self::assertSame(2.5, $storedSync['postersec']);
        self::assertSame('png', $storedSync['output']);
        self::assertSame(15, $storedSync['thumbsec']);
        self::assertSame('160x90', $storedSync['thumbsize']);
        self::assertArrayNotHasKey('ffmpeg', $storedSync);
        self::assertArrayNotHasKey('ffprobe', $storedSync);

        // Next request hydrates cleanly without TypeError
        $reloaded = SyncOptions::fromConfig($storedSync);
        self::assertSame(2.5, $reloaded->postersec);
        self::assertSame('png', $reloaded->output);
        self::assertSame('160x90', $reloaded->thumbsize);
        self::assertSame($storedSync, $syncRes['persisted']);

        // 2. BatchManagerController::handleGlobalAction with vjs_-prefixed slashed POST
        PiwigoTestStubs::reset();
        $batchPost = [
            'submit'        => '1',
            'vjs_metadata'  => '1',
            'vjs_poster'    => '1',
            'vjs_postersec' => addslashes('0'),
            'vjs_output'    => addslashes('jpg'),
            'vjs_thumbsec'  => addslashes('10'),
            'vjs_thumbsize' => addslashes('200x112'),
        ];
        $batchRes = BatchManagerController::handleGlobalAction(
            'videojs',
            [11],
            $batchPost,
            $GLOBALS['conf'],
            'piwigo_',
            static fn(string $q, array $opts, array $w): array => [
                'errors' => [], 'warnings' => $w, 'infos' => [],
            ]
        );
        self::assertCount(1, PiwigoTestStubs::$confUpdates);
        $storedBatch = PiwigoTestStubs::$confUpdates[0]['value'];
        self::assertIsArray($storedBatch, 'BatchManager must persist native PHP array');
        self::assertTrue($storedBatch['simulate']);
        self::assertSame(0.0, $storedBatch['postersec']);
        self::assertSame('200x112', $storedBatch['thumbsize']);
        self::assertSame($storedBatch, $batchRes['persisted']);
        self::assertSame(0.0, SyncOptions::fromConfig($storedBatch)->postersec);
    }

    // -------------------------------------------------------------------------
    // TC-08: admin_config, admin_sync, admin_photo enforce pwg_token CSRF protection
    // -------------------------------------------------------------------------
    public function testTc08AdminTemplatesAndControllersEnforcePwgTokenCsrfProtection(): void
    {
        // 1. Templates must embed escaped pwg_token hidden inputs in EVERY POST form
        $configTpl = (string) file_get_contents($this->repoRoot . '/admin/admin_config.tpl');
        $syncTpl = (string) file_get_contents($this->repoRoot . '/admin/admin_sync.tpl');
        $photoTpl = (string) file_get_contents($this->repoRoot . '/admin/admin_photo.tpl');

        self::assertStringContainsString('name="pwg_token" value="{$PWG_TOKEN|escape:\'html\'}"', $configTpl);
        self::assertStringContainsString('name="pwg_token" value="{$PWG_TOKEN|escape:\'html\'}"', $syncTpl);
        self::assertSame(
            3,
            substr_count($photoTpl, 'name="pwg_token" value="{$PWG_TOKEN|escape:\'html\'}"'),
            'admin_photo.tpl must include pwg_token in all 3 POST forms (sync, delete_extra, rotate)'
        );

        // 2. admin_config.php rejects missing / wrong pwg_token with 0 DB mutations
        PiwigoTestStubs::$throwOnInvalidToken = true;
        $_POST = [
            'submit' => '1',
            'vjs_skin' => 'vjs-default-skin',
            'pwg_token' => 'forged-token',
        ];
        try {
            $this->includeAdminScript('admin/admin_config.php');
            self::fail('admin_config.php must abort on invalid pwg_token');
        } catch (RuntimeException $e) {
            self::assertSame('Invalid security token', $e->getMessage());
        }
        self::assertSame([], PiwigoTestStubs::$confUpdates, 'Failed CSRF must not mutate config');

        // 3. admin_sync.php rejects missing pwg_token with 0 DB mutations
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        $_POST = ['submit' => '1', 'metadata' => '1'];
        try {
            $this->includeAdminScript('admin/admin_sync.php');
            self::fail('admin_sync.php must abort on missing pwg_token');
        } catch (RuntimeException $e) {
            self::assertSame('Invalid security token', $e->getMessage());
        }
        self::assertSame([], PiwigoTestStubs::$confUpdates);
        self::assertSame([], PiwigoTestStubs::$queries);

        // 4. admin_photo.php rejects invalid pwg_token across ALL 3 POST actions (delete_extra, rotate, sync)
        $videoRow = ['id' => 5, 'file' => 'demo.mp4', 'path' => $this->tmpDir . '/demo.mp4', 'rotation' => 0];
        foreach ([
            ['vjs_delete_extra' => '1'],
            ['videojs_rotate' => '1', 'angle' => '90'],
            ['vjs_sync' => '1', 'vjs_metadata' => '1'],
        ] as $postAction) {
            PiwigoTestStubs::reset();
            PiwigoTestStubs::$throwOnInvalidToken = true;
            PiwigoTestStubs::enqueueQueryResult([$videoRow]);
            $_GET = ['image_id' => '5'];
            $_POST = array_merge($postAction, ['pwg_token' => 'bad-csrf']);
            try {
                $this->includeAdminScript('admin/admin_photo.php');
                self::fail('admin_photo.php must reject invalid pwg_token for ' . implode(',', array_keys($postAction)));
            } catch (RuntimeException $e) {
                self::assertSame('Invalid security token', $e->getMessage());
            }
            foreach (PiwigoTestStubs::$queries as $q) {
                self::assertStringNotContainsString('UPDATE ', $q, 'Failed CSRF must never execute UPDATE');
                self::assertStringNotContainsString('DELETE ', $q, 'Failed CSRF must never execute DELETE');
            }
        }
    }

    // -------------------------------------------------------------------------
    // TC-09: AdminRouter blocks path traversal, ?tab=tech, and ?tab=sync when disabled
    // -------------------------------------------------------------------------
    public function testTc09AdminRouterBlocksPathTraversalLegacyTechAndDisabledSyncTab(): void
    {
        $confEnabled = ['enable_synchronization' => true];
        $confDisabled = ['enable_synchronization' => false];

        self::assertSame('config', AdminRouter::resolveTab('/../../include/function_caller', $confEnabled));
        self::assertSame('config', AdminRouter::resolveTab('tech', $confEnabled));
        self::assertSame('config', AdminRouter::resolveTab('sync', $confDisabled));
        self::assertSame(['config'], AdminRouter::allowedTabs($confDisabled));
        self::assertSame('sync', AdminRouter::resolveTab('sync', $confEnabled));

        $files = AdminRouter::tabFiles('/../../include/function_caller', $this->repoRoot . '/admin');
        self::assertSame($this->repoRoot . '/admin/admin_config.php', $files['php']);
        self::assertSame($this->repoRoot . '/admin/admin_config.tpl', $files['tpl']);

        // End-to-end admin.php route check with traversal ?tab=...
        $GLOBALS['conf']['enable_synchronization'] = false;
        $_GET = ['tab' => '/../../include/function_caller'];
        PiwigoTestStubs::enqueueQueryResult([['0']]);
        PiwigoTestStubs::enqueueQueryResult([['0']]);
        PiwigoTestStubs::enqueueQueryResult([['0']]);
        $this->includeAdminScript('admin/admin.php');
        self::assertSame('config', $GLOBALS['page']['tab']);

        // Direct include of admin_sync.php when enable_synchronization=false MUST call access_denied()
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnAccessDenied = true;
        $GLOBALS['conf']['enable_synchronization'] = false;
        try {
            $this->includeAdminScript('admin/admin_sync.php');
            self::fail('Direct include of admin_sync.php with enable_synchronization=false must call access_denied()');
        } catch (RuntimeException $e) {
            self::assertSame('Access denied', $e->getMessage());
        }
        self::assertSame(1, PiwigoTestStubs::$accessDeniedCalls);
        self::assertSame([], PiwigoTestStubs::$queries);
    }

    // -------------------------------------------------------------------------
    // TC-10: StrmUrlValidator rejects XSS, javascript:, private IPs, missing/remote paths
    // -------------------------------------------------------------------------
    public function testTc10StrmUrlValidatorRejectsXssPrivateIpsMissingAndRemoteFiles(): void
    {
        // URL validation payloads
        self::assertNull(StrmUrlValidator::validateUrl('https://x.test/a.m3u8"><script>alert(1)</script>'));
        self::assertNull(StrmUrlValidator::validateUrl('javascript:alert(1)'));
        self::assertNull(StrmUrlValidator::validateUrl('http://169.254.169.254/latest/meta-data/'));
        self::assertNull(StrmUrlValidator::validateUrl('http://127.0.0.1:8080/internal'));
        self::assertNull(StrmUrlValidator::validateUrl('http://[::ffff:127.0.0.1]/secret'));
        self::assertNull(StrmUrlValidator::validateUrl('http://2130706433/secret'));
        self::assertNull(StrmUrlValidator::validateUrl('http://localhost/stream.m3u8'));

        // Missing file, remote path, stream wrapper, and path traversal return null cleanly (never die())
        self::assertNull(StrmUrlValidator::readStrmFile($this->tmpDir . '/missing.strm'));
        self::assertNull(StrmUrlValidator::readStrmFile('http://evil.test/remote.strm'));
        self::assertNull(StrmUrlValidator::readStrmFile('php://filter/resource=/etc/passwd.strm'));
        self::assertNull(StrmUrlValidator::readStrmFile($this->tmpDir . '/../escape.strm'));

        // Malicious payload inside an actual local .strm file returns null
        $badStrm = $this->tmpDir . '/bad.strm';
        file_put_contents($badStrm, "http://169.254.169.254/latest/meta-data/\n");
        self::assertNull(StrmUrlValidator::readStrmFile($badStrm));

        // Valid uppercase .STRM local file succeeds cleanly
        $goodStrm = $this->tmpDir . '/LIVE_STREAM.STRM';
        $expectedUrl = 'https://stream.example.org/live/playlist.m3u8?token=abc123';
        file_put_contents($goodStrm, $expectedUrl . "\r\n");
        self::assertSame($expectedUrl, StrmUrlValidator::readStrmFile($goodStrm, true, $this->tmpDir));
        self::assertSame($expectedUrl, \vjs_read_strm($goodStrm, true, $this->tmpDir));
    }

    // -------------------------------------------------------------------------
    // TC-11: CssSanitizer neutralizes </style><svg>, @import, expression(), behavior:
    // -------------------------------------------------------------------------
    public function testTc11CssSanitizerNeutralizesBreakoutAndDangerousDirectives(): void
    {
        $payload = "/* bypass */</style><svg onload=alert(1)>@import url(//evil.test/x.css);"
            . "body{behavior:url(x.htc); width:e\\xpression(alert(1)); height:\\65 xpression(2);"
            . "background:url(javascript:alert(1)); color:red;}";

        $clean = CssSanitizer::sanitize($payload);

        self::assertStringNotContainsString('<', $clean);
        self::assertStringNotContainsString('>', $clean);
        self::assertStringNotContainsString('@import', strtolower($clean));
        self::assertStringNotContainsString('expression(', strtolower($clean));
        self::assertStringNotContainsString('behavior:', strtolower($clean));
        self::assertStringNotContainsString('javascript:', strtolower($clean));
        self::assertStringContainsString('color:red', $clean);

        // Template wraps VIDEOJS_CUSTOMCSS strictly inside <style>...</style>
        $playerTpl = (string) file_get_contents($this->repoRoot . '/template/vjs-player.tpl');
        self::assertStringContainsString('<style>{$VIDEOJS_CUSTOMCSS}</style>', $playerTpl);

        // Double-save via ConfigController preserves clean CSS without corruption
        $current = ConfigController::loadCurrentConfig([], $this->repoRoot);
        $validPost = [
            'vjs_skin'       => 'vjs-default-skin',
            'vjs_max_height' => '720',
            'vjs_preload'    => 'auto',
            'vjs_volume'     => '1',
            'vjs_language'   => 'en',
            'vjs_player'     => 'vjs-7-player.tpl',
            'vjs_controls'   => 'true',
            'vjs_autoplay'   => 'false',
            'vjs_loop'       => 'false',
            'vjs_upscale'    => 'false',
            'vjs_zoomrotate' => 'false',
            'vjs_metadata'   => 'true',
            'vjs_customcss'  => addslashes(".video-js { border: 1px solid #333; }\n" . $payload),
        ];
        $first = ConfigController::handlePost($validPost, $current, $this->repoRoot);
        self::assertSame([], $first['errors']);
        $validPost['vjs_customcss'] = addslashes($first['customcss']);
        $second = ConfigController::handlePost($validPost, $first['conf'], $this->repoRoot);
        self::assertSame($first['customcss'], $second['customcss'], 'Second save must preserve sanitized CSS idempotently');
    }

    // -------------------------------------------------------------------------
    // TC-12: Untrusted Description HTML stripped & admin_photo.tpl escapes metadata
    // -------------------------------------------------------------------------
    public function testTc12UntrustedDescriptionHtmlStrippedAndAdminPhotoEscapesMetadata(): void
    {
        $xssDesc = '<img src=x onerror=alert(1)>Scenic coastline';
        $xssTitle = '<script>alert(1)</script>Sunset Clip';

        $meta = new VideoMetadata(
            width: 1920,
            height: 1080,
            title: $xssTitle,
            comment: $xssDesc,
            extendedFields: ['Description' => $xssDesc],
        );

        $colsSafe = $meta->toPiwigoColumns(false);
        self::assertSame('Scenic coastline', $colsSafe['comment']);
        self::assertSame('alert(1)Sunset Clip', $colsSafe['name']);
        self::assertStringNotContainsString('<img', $colsSafe['comment']);
        self::assertStringNotContainsString('<', $colsSafe['comment']);
        self::assertStringNotContainsString('<script', $colsSafe['name']);
        self::assertStringNotContainsString('<', $colsSafe['name']);

        $jsonPayload = $meta->toJsonPayload(false);
        self::assertStringNotContainsString('<img', (string) $jsonPayload['Description']);
        self::assertStringNotContainsString('onerror', (string) $jsonPayload['Description']);

        // admin_photo.tpl strictly escapes BOTH metadata keys and values via |escape:'html'
        $photoTpl = (string) file_get_contents($this->repoRoot . '/admin/admin_photo.tpl');
        self::assertStringContainsString('<li>{$name|escape:\'html\'}: {$value|escape:\'html\'}</li>', $photoTpl);

        // Even if allow_html_in_metadata=true stored raw HTML, PhotoEditController decodes cleanly for escaped template rendering
        $rows = PhotoEditController::buildMetadataRows(MetadataCodec::encode(['Description' => $xssDesc]));
        self::assertSame($xssDesc, $rows['Description']);
    }

    // -------------------------------------------------------------------------
    // TC-13: PLAYER_CONFIG_JSON escapes < > ' " & and templates escape all interpolations
    // -------------------------------------------------------------------------
    public function testTc13PlayerConfigJsonAndTemplatesEscapeAllInterpolations(): void
    {
        $encoded = PlayerViewModelBuilder::encodePlayerConfig([
            'domId'    => 'vjs-player-1',
            'language' => '</script><svg/onload=alert(1)>&\'"',
            'note'     => "a<b>c'd\"e&f",
        ]);

        self::assertStringNotContainsString('<', $encoded);
        self::assertStringNotContainsString('>', $encoded);
        self::assertStringNotContainsString('&', $encoded);
        self::assertStringNotContainsString("'", $encoded);
        self::assertStringContainsString('\u003C\/script\u003E', $encoded);
        self::assertStringContainsString('\u0026', $encoded);
        self::assertStringContainsString('\u0027', $encoded);
        self::assertStringContainsString('\u0022', $encoded);
        $decoded = json_decode($encoded, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('</script><svg/onload=alert(1)>&\'"', $decoded['language']);

        // BatchManagerController form escapes quote-free XSS & tooltip quotes
        PiwigoTestStubs::$lang['SYNC_THUMBSEC_DESC'] = 'Interval "seconds" <svg/onload=alert(1)>';
        $html = BatchManagerController::renderRawOptionsHtml([
            'thumbsec'  => '<svg/onload=alert(1)>',
            'postersec' => '\'alert(1)//',
            'thumbsize' => '120x68"><img src=x>',
        ]);
        self::assertStringNotContainsString('<svg/onload', $html);
        self::assertStringNotContainsString('"><img', $html);
        self::assertStringContainsString('&lt;svg/onload=alert(1)&gt;', $html);
        self::assertStringContainsString('Interval &quot;seconds&quot; &lt;svg/onload=alert(1)&gt;', $html);

        // Audit all active templates for zero inline executable <script>, zero {footer_script}, zero on*=, and strict escaping
        $templates = [
            'template/vjs-player.tpl',
            'admin/admin_config.tpl',
            'admin/admin_sync.tpl',
            'admin/admin_photo.tpl',
            'admin/partials/sync_options_fields.tpl',
        ];
        foreach ($templates as $relPath) {
            $tpl = (string) file_get_contents($this->repoRoot . '/' . $relPath);
            self::assertStringNotContainsString('{footer_script', $tpl, "{$relPath} must not contain {footer_script}");
            self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $tpl, "{$relPath} must not contain inline on*= handlers");

            preg_match_all('/<script\b[^>]*>/i', $tpl, $scripts);
            foreach ($scripts[0] as $scriptOpen) {
                self::assertStringContainsString(
                    'type="application/json"',
                    $scriptOpen,
                    "{$relPath} contains executable inline <script>: {$scriptOpen}"
                );
            }

            preg_match_all('/\{\$[A-Za-z0-9_.\[\]\'"]+(?:\|[^}]+)?\}/', $tpl, $vars);
            foreach ($vars[0] as $tag) {
                if ($tag === '{$VIDEOJS_CUSTOMCSS}' || $tag === '{$PLAYER_CONFIG_JSON}') {
                    continue;
                }
                self::assertMatchesRegularExpression(
                    '/\|(?:escape:\'html\'|intval)\}$/',
                    $tag,
                    "Unescaped Smarty interpolation {$tag} in {$relPath}"
                );
            }
        }
    }

    // -------------------------------------------------------------------------
    // TC-14: MetadataCodec blocks PHP object injection, handles corrupt blobs, round-trips UTF-8 emoji
    // -------------------------------------------------------------------------
    public function testTc14MetadataCodecBlocksObjectInjectionHandlesCorruptionAndUtf8Emoji(): void
    {
        // 1. Direct & nested PHP object injection payloads
        self::assertSame([], MetadataCodec::decode('O:8:"stdClass":0:{}'));
        self::assertSame([], MetadataCodec::decode('O:8:"stdClass":1:{s:3:"cmd";s:2:"id";}'));
        $nestedPoi = 'a:2:{s:5:"Title";s:4:"Safe";s:6:"gadget";O:8:"stdClass":1:{s:1:"x";i:1;}}';
        self::assertSame(['Title' => 'Safe'], MetadataCodec::decode($nestedPoi));

        // 2. Corrupt / truncated 64 KiB serialized & JSON blobs return [] without TypeError
        $truncated64k = 'a:2:{s:5:"Title";s:70000:"' . str_repeat('A', 65500);
        self::assertSame([], MetadataCodec::decode($truncated64k));
        self::assertSame([], MetadataCodec::decode('{"Title":"Truncated'));
        self::assertSame([], MetadataCodec::decode(null));
        self::assertSame([], MetadataCodec::decode(false));
        self::assertSame([], MetadataCodec::decode(''));

        // 3. 4-byte UTF-8 emoji round-trip via JSON
        $payload = ['Title' => 'Cinema 🎬🔥 Night', 'DurationSeconds' => 42.5];
        $encoded = MetadataCodec::encode($payload);
        self::assertStringContainsString('🎬🔥', $encoded);
        self::assertSame($payload, MetadataCodec::decode($encoded));
    }

    // -------------------------------------------------------------------------
    // TC-15: PlayerViewModelBuilder enforces original_url_protection, enabled_high, no Host leak
    // -------------------------------------------------------------------------
    public function testTc15PlayerViewModelBuilderEnforcesAccessControlAndNoHostLeak(): void
    {
        $_SERVER['HTTP_X_FORWARDED_HOST'] = 'evil.test';
        $_SERVER['HTTP_HOST'] = 'evil.test';
        PiwigoTestStubs::$rootUrl = '/gallery/';
        PiwigoTestStubs::$galleryHomeUrl = 'https://evil.test/';

        $repDir = $this->tmpDir . '/pwg_representative';
        mkdir($repDir, 0775, true);
        $videoPath = $this->tmpDir . '/private_clip.mp4';
        file_put_contents($videoPath, 'mp4');
        file_put_contents($repDir . '/private_clip.webm', 'webm');
        file_put_contents($repDir . '/private_clip.vtt', "WEBVTT\n");
        file_put_contents($repDir . '/private_clip-th_0.jpg', 'jpg');

        $conf = [
            'original_url_protection' => true,
            'enable_formats'          => true,
            'gallery_url'             => 'https://gallery.internal.example/',
            'vjs_conf'                => array_merge(PluginConfig::defaults(), [
                'player'  => 'vjs-7-player.tpl',
                'plugins' => ['zoomrotate' => false, 'thumbnails' => true, 'watermark' => false, 'resolution' => false],
            ]),
        ];

        $builder = new PlayerViewModelBuilder();
        $vm = $builder->build(
            ['id' => 42, 'path' => $videoPath, 'element_url' => '/gallery/secret/private_clip.mp4', 'width' => 1280, 'height' => 720],
            $conf,
            ['enabled_high' => 'false'],
            [],
            $this->repoRoot,
            'plugins/piwigo-videojs/'
        );

        self::assertCount(1, $vm['videos'], 'Protected non-high user must receive only primary action.php stream');
        self::assertSame('/gallery/action.php?id=42&part=e', $vm['videos'][0]['src']);
        self::assertStringNotContainsString('download', $vm['videos'][0]['src']);
        self::assertSame([], $vm['subtitle_tracks'], 'Protected mode must not leak pwg_representative/ subtitles');
        self::assertSame([], $vm['thumbnails'], 'Protected mode must not leak pwg_representative/ thumbnails');
        self::assertSame([], PiwigoTestStubs::$queries, 'enabled_high=false must not query HD formats');

        $serializedVm = json_encode($vm, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('pwg_representative/', $serializedVm);
        self::assertStringNotContainsString('evil.test', $serializedVm);

        // Authorized enabled_high='true' receives protected HD format URL via action.php
        PiwigoTestStubs::enqueueQueryResult([['format_id' => 9, 'ext' => 'hd.mp4']]);
        $hdSources = $builder->buildSources(
            ['id' => 42, 'path' => $videoPath],
            $conf,
            ['enabled_high' => 'true'],
            '/gallery/'
        );
        self::assertCount(2, $hdSources);
        $hdEntries = array_values(array_filter($hdSources, static fn(array $s): bool => $s['resolution'] === 'HD'));
        self::assertCount(1, $hdEntries);
        self::assertSame('/gallery/action.php?id=42&part=e&format=9', $hdEntries[0]['src']);
    }

    // -------------------------------------------------------------------------
    // TC-16: PhotoEditController / admin_photo / admin_boot input & GET-delete security
    // -------------------------------------------------------------------------
    public function testTc16PhotoEditSecurityRejectsEmptyImageIdGetDeleteAndSqli(): void
    {
        // 1. Empty image_id rejected cleanly with zero SQL queries
        self::assertNull(PhotoEditController::parseImageId(['image_id' => '']));
        self::assertNull(PhotoEditController::parseImageId(['image_id' => '1 OR 1=1']));

        $_GET = ['image_id' => ''];
        try {
            $this->includeAdminScript('admin/admin_photo.php');
            self::fail('Empty image_id= must be rejected before querying DB');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('image_id', $e->getMessage());
        }
        self::assertSame([], PiwigoTestStubs::$queries);

        // 2. GET ?image_id=1&delete_extra=1 MUST NOT delete files or DB rows
        $repDir = $this->tmpDir . '/pwg_representative';
        mkdir($repDir, 0775, true);
        $vidPath = $this->tmpDir . '/sample.mp4';
        $vttPath = $repDir . '/sample.vtt';
        file_put_contents($vidPath, 'mp4');
        file_put_contents($vttPath, "WEBVTT\n");

        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([['id' => 1, 'file' => 'sample.mp4', 'path' => $vidPath, 'rotation' => 0]]);
        PiwigoTestStubs::enqueueQueryResult([]);
        $_GET = ['image_id' => '1', 'delete_extra' => '1'];
        $_POST = [];
        $this->includeAdminScript('admin/admin_photo.php');
        self::assertFileExists($vttPath, 'GET delete_extra must NEVER delete artifacts');
        foreach (PiwigoTestStubs::$queries as $q) {
            self::assertStringNotContainsString('DELETE ', $q);
        }

        // 3. POST vjs_delete_extra with valid pwg_token deletes artifacts & PRG-redirects
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$throwOnInvalidToken = true;
        PiwigoTestStubs::enqueueQueryResult([['id' => 1, 'file' => 'sample.mp4', 'path' => $vidPath, 'rotation' => 0]]);
        PiwigoTestStubs::enqueueQueryResult([]); // DELETE FROM image_videojs
        PiwigoTestStubs::enqueueQueryResult([['id' => 1, 'path' => $vidPath, 'representative_ext' => 'jpg']]); // SELECT in ArtifactCleaner
        $_GET = ['image_id' => '1'];
        $_POST = ['vjs_delete_extra' => '1', 'pwg_token' => PiwigoTestStubs::$pwgToken];
        $this->includeAdminScript('admin/admin_photo.php');
        self::assertFileDoesNotExist($vttPath, 'Authenticated POST vjs_delete_extra must delete subtitle artifact');
        self::assertCount(1, PiwigoTestStubs::$redirects, 'POST vjs_delete_extra must PRG-redirect');

        // 4. admin_boot vjs_add_tab() rejects SQLi image_id=1 OR 1=1 with 0 SQL queries
        PiwigoTestStubs::reset();
        $_GET = ['image_id' => '1 OR 1=1'];
        $sheets = ['properties' => ['caption' => 'Properties', 'url' => '#']];
        $after = \vjs_add_tab($sheets, 'photo');
        self::assertSame($sheets, $after);
        self::assertSame([], PiwigoTestStubs::$queries);
    }

    // -------------------------------------------------------------------------
    // TC-17: function_upload.php respects enable_synchronization & isolates errors without die()
    // -------------------------------------------------------------------------
    public function testTc17UploadHookRespectsSyncToggleAndIsolatesErrorsWithoutDie(): void
    {
        require_once $this->repoRoot . '/include/function_upload.php';

        // 1. enable_synchronization=false skips cleanly with 0 DB queries
        $GLOBALS['conf']['enable_synchronization'] = false;
        \vjs_end_add_uploaded_file(['id' => 99]);
        self::assertSame([], PiwigoTestStubs::$queries, 'Upload hook must skip when enable_synchronization=false');

        // 2. enable_synchronization=true with corrupt video & failing tools isolates errors without die()
        $binDir = $this->tmpDir . '/tc17_bin';
        $this->createFakeExecutable($binDir, 'ffprobe', 'if [ "$1" = "-version" ]; then echo ok; exit 0; fi; exit 1');
        $this->createFakeExecutable($binDir, 'ffmpeg', 'if [ "$1" = "-version" ]; then echo ok; exit 0; fi; exit 1');

        $corruptVideo = $this->tmpDir . '/corrupt.mp4';
        file_put_contents($corruptVideo, 'NOT-A-VALID-MP4');

        $GLOBALS['conf']['enable_synchronization'] = true;
        $GLOBALS['conf']['ffmpeg_dir'] = $binDir;
        $GLOBALS['conf']['vjs_mediainfo_dir'] = $this->tmpDir . '/no_mi';
        $GLOBALS['conf']['vjs_exiftool_dir'] = $this->tmpDir . '/no_et';

        PiwigoTestStubs::reset();
        $row = ['id' => 100, 'file' => 'corrupt.mp4', 'path' => $corruptVideo, 'representative_ext' => ''];
        PiwigoTestStubs::enqueueQueryResult([$row]); // initial SELECT in syncUploadedElement
        PiwigoTestStubs::enqueueQueryResult([]);     // DELETE image_videojs in ArtifactCleaner
        PiwigoTestStubs::enqueueQueryResult([$row]); // SELECT in ArtifactCleaner
        PiwigoTestStubs::enqueueQueryResult([]);     // UPDATE reset stale metadata
        PiwigoTestStubs::enqueueQueryResult([$row]); // SELECT in runQuery

        \vjs_end_add_uploaded_file(['id' => 100]);

        self::assertNotEmpty(PiwigoTestStubs::$queries);
        $warnLogs = array_values(array_filter(
            $GLOBALS['logger']->messages,
            static fn(string $m): bool => str_starts_with($m, 'WARN: [vjs_end_add_uploaded_file] #100')
        ));
        self::assertNotEmpty($warnLogs, 'Corrupt video upload failure must log warning cleanly without calling die()');
    }

    // -------------------------------------------------------------------------
    // TC-18: PosterExtractor::adoptExisting() inode safety, simulate purity, deterministic multi-ext
    // -------------------------------------------------------------------------
    public function testTc18PosterExtractorAdoptionInodeSafetySimulatePurityAndDeterministicMultiExt(): void
    {
        $extractor = new PosterExtractor();

        // 1. Same-inode protection (hard link models case-insensitive FS where clip.jpg === clip.JPG)
        $repInode = $this->tmpDir . '/inode/pwg_representative';
        mkdir($repInode, 0775, true);
        $lc = $repInode . '/clip.jpg';
        $uc = $repInode . '/clip.JPG';
        file_put_contents($lc, 'ORIGINAL-POSTER-DATA');
        self::assertTrue(link($lc, $uc), 'Hard link simulates case-insensitive same-inode alias');
        self::assertTrue(PosterExtractor::isSameFile($lc, $uc));

        $rowInode = ['id' => 10, 'path' => $this->tmpDir . '/inode/clip.mp4', 'representative_ext' => ''];
        $resInode = $extractor->adoptExisting($rowInode, $repInode, 'clip', false);
        self::assertTrue($resInode['adopted']);
        self::assertSame('jpg', $resInode['ext']);
        self::assertFileExists($lc, 'Same-inode poster MUST NEVER be unlinked');
        self::assertSame('ORIGINAL-POSTER-DATA', file_get_contents($lc));
        self::assertNotEmpty(PiwigoTestStubs::$deletedDerivatives, 'Adoption must invalidate derivatives');

        // 2. simulate=true performs ZERO FS/DB/derivative mutations
        PiwigoTestStubs::reset();
        $repSim = $this->tmpDir . '/sim/pwg_representative';
        mkdir($repSim, 0775, true);
        $ucOnly = $repSim . '/clip.JPG';
        file_put_contents($ucOnly, 'UPPER-ONLY');
        $rowSim = ['id' => 11, 'path' => $this->tmpDir . '/sim/clip.mp4', 'representative_ext' => ''];
        $resSim = $extractor->adoptExisting($rowSim, $repSim, 'clip', true);
        self::assertTrue($resSim['adopted']);
        self::assertFileExists($ucOnly, 'simulate=true must not rename or unlink clip.JPG');
        self::assertFileDoesNotExist($repSim . '/clip.jpg', 'simulate=true must not create clip.jpg');
        self::assertSame([], PiwigoTestStubs::$queries, 'simulate=true must execute 0 SQL queries');
        self::assertSame([], PiwigoTestStubs::$deletedDerivatives, 'simulate=true must not delete derivatives');

        // 3. Deterministic multi-extension resolution (clip.jpg + clip.png -> always settles on jpg, no ping-pong)
        PiwigoTestStubs::reset();
        $repMulti = $this->tmpDir . '/multi/pwg_representative';
        mkdir($repMulti, 0775, true);
        file_put_contents($repMulti . '/clip.jpg', 'JPG');
        file_put_contents($repMulti . '/clip.png', 'PNG');
        $rowMulti = ['id' => 12, 'path' => $this->tmpDir . '/multi/clip.mp4', 'representative_ext' => ''];

        $firstRun = $extractor->adoptExisting($rowMulti, $repMulti, 'clip', false);
        self::assertTrue($firstRun['adopted']);
        self::assertSame('jpg', $firstRun['ext']);
        self::assertNotEmpty(PiwigoTestStubs::$deletedDerivatives);

        PiwigoTestStubs::reset();
        $rowMulti['representative_ext'] = 'jpg';
        $secondRun = $extractor->adoptExisting($rowMulti, $repMulti, 'clip', false);
        self::assertFalse($secondRun['adopted'], 'Second run must stay aligned on jpg without ping-ponging to png');
        self::assertSame('jpg', $secondRun['ext']);
        self::assertSame([], PiwigoTestStubs::$queries);
    }

    // -------------------------------------------------------------------------
    // TC-19: MediainfoExtractor v2.0 <media> & legacy <File> ms duration with zero SimpleXMLElement leak
    // -------------------------------------------------------------------------
    public function testTc19MediainfoExtractorParsesV2AndLegacyXmlWithZeroSimpleXmlLeakage(): void
    {
        $v2Xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Mediainfo version="2.0">
  <media ref="sample.mp4">
    <track type="General">
      <Format>MPEG-4</Format>
      <InternetMediaType>video/mp4</InternetMediaType>
      <FileSize>204800</FileSize>
      <Duration>45.500</Duration>
      <OverallBitRate>1200000</OverallBitRate>
      <Recorded_Date>UTC 2025-07-04 14:30:00</Recorded_Date>
      <Title>Alpine Descent</Title>
      <Author>Alex</Author>
      <Description>Summer ride</Description>
      <Keywords>alps, summer</Keywords>
    </track>
    <track type="Video">
      <Width>1920</Width>
      <Height>1080</Height>
      <FrameRate>29.970</FrameRate>
      <CodecID>avc1</CodecID>
      <Rotation>90.000</Rotation>
    </track>
    <track type="Audio">
      <CodecID>mp4a-40-2</CodecID>
      <Channels>2</Channels>
      <SamplingRate>48000</SamplingRate>
      <Language>eng</Language>
    </track>
  </media>
</Mediainfo>
XML;

        $v2Parsed = MediainfoExtractor::parseRawToArray($v2Xml, 'sample.mp4');
        self::assertSame([], $v2Parsed['errors']);
        self::assertSame([], $v2Parsed['warnings']);
        $exif = $v2Parsed['exif'];
        self::assertSame('1920', $exif['width']);
        self::assertSame('1080', $exif['height']);
        self::assertSame(45.5, $exif['DurationSeconds']);
        self::assertSame('00:00:45.500', $exif['Duration']);
        self::assertSame('Alpine Descent', $exif['Title']);
        self::assertSame('mp4a-40-2', $exif['AudioCodecID']);
        self::assertSame('48 kHz', $exif['AudioSampleRate']);
        self::assertSame(3, $exif['rotation']);
        $this->assertContainsNoObjects($exif, 'mediainfo_v2_exif');

        // Legacy MediaInfo < 18 (<File>, duration in milliseconds) + version 0.1 warning routing
        $legacyXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Mediainfo version="0.1">
  <File>
    <track type="General">
      <FileSize>102400</FileSize>
      <Duration>12500</Duration>
      <Title>Legacy Clip</Title>
    </track>
    <track type="Video">
      <Width>1280</Width>
      <Height>720</Height>
    </track>
    <track type="Audio">
      <CodecID>mp4a</CodecID>
    </track>
  </File>
</Mediainfo>
XML;

        $legacyParsed = MediainfoExtractor::parseRawToArray($legacyXml, 'legacy.mp4');
        self::assertSame([], $legacyParsed['errors']);
        self::assertNotEmpty($legacyParsed['warnings'], 'Version 0.1 warning must route to warnings[]');
        self::assertArrayNotHasKey('warning', $legacyParsed['exif'], 'Warnings must never be stored in $exif');
        self::assertSame(12.5, $legacyParsed['exif']['DurationSeconds'], 'Legacy <File> ms duration must be divided by 1000');
        self::assertSame('Legacy Clip', $legacyParsed['exif']['Title']);
        self::assertSame('mp4a', $legacyParsed['exif']['AudioCodecID']);
        $this->assertContainsNoObjects($legacyParsed['exif'], 'mediainfo_legacy_exif');
    }

    // -------------------------------------------------------------------------
    // TC-20: ExiftoolExtractor XMP rational Duration, zero date, GPSAltitudeRef=1, nested -struct
    // -------------------------------------------------------------------------
    public function testTc20ExiftoolExtractorParsesXmpRationalDurationZeroDateAltitudeRefAndStructs(): void
    {
        $json = json_encode([[
            'FileSize'        => 512000,
            'ImageWidth'      => 1920,
            'ImageHeight'     => 1080,
            'Duration'        => ['Scale' => '1/600', 'Value' => 9000],
            'MediaCreateDate' => '0000:00:00 00:00:00',
            'GPSLatitude'     => 31.8667,
            'GPSLatitudeRef'  => 'N',
            'GPSLongitude'    => 35.4500,
            'GPSLongitudeRef' => 'E',
            'GPSAltitude'     => 258.5,
            'GPSAltitudeRef'  => 1,
            'Title'           => ['Dead Sea', 'Panorama'],
            'LocationShown'   => [[
                'City'          => 'Jericho',
                'ProvinceState' => 'Jordan Valley',
                'CountryName'   => 'Jordan',
            ]],
        ]], JSON_THROW_ON_ERROR);

        $meta = ExiftoolExtractor::parseJson($json, 'deadsea.mp4');
        self::assertSame(15.0, $meta->durationSeconds, 'XMP rational Duration 9000 * 1/600 MUST equal 15.0s, not 9000000');
        self::assertNull($meta->dateCreationUtc, 'Sentinel zero date 0000:00:00 00:00:00 must be omitted');
        self::assertSame('-258.5 m', $meta->extendedFields['GPSAltitude'], 'GPSAltitudeRef=1 must negate altitude');
        self::assertSame('Jericho, Jordan Valley, Jordan', $meta->extendedFields['Location']);
        self::assertSame('Dead Sea, Panorama', $meta->title);

        foreach ($meta->toLegacyExifArray() as $k => $v) {
            self::assertNotSame('Array', (string) $v, "Nested -struct field {$k} must never degrade to literal 'Array'");
        }

        // Additional duration formats
        self::assertSame(135.0, MetadataFormatter::extractDurationSeconds('02:15'));
        self::assertSame(3661.25, MetadataFormatter::extractDurationSeconds('01:01:01.25'));
    }

    // -------------------------------------------------------------------------
    // TC-21: Rotation & stream selection parity across FFprobe, ExifTool, MediaInfo, and CSS
    // -------------------------------------------------------------------------
    public function testTc21RotationAndStreamSelectionConsistencyAcrossAllThreeExtractors(): void
    {
        // iPhone Dolby Vision HDR portrait JSON with attached_pic cover art + side_data_list[1] Display Matrix -90
        $ffprobeJson = json_encode([
            'format' => ['size' => '1048576', 'duration' => '8.0'],
            'streams' => [
                [
                    'index'       => 0,
                    'codec_type'  => 'video',
                    'codec_name'  => 'mjpeg',
                    'width'       => 320,
                    'height'      => 320,
                    'disposition' => ['attached_pic' => 1],
                ],
                [
                    'index'          => 1,
                    'codec_type'     => 'video',
                    'codec_name'     => 'hevc',
                    'width'          => 3840,
                    'height'         => 2160,
                    'color_transfer' => 'arib-std-b67',
                    'side_data_list' => [
                        ['side_data_type' => 'DOVI configuration record'],
                        ['side_data_type' => 'Display Matrix', 'rotation' => -90],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $ffMeta = FfprobeExtractor::parseJson($ffprobeJson, 'iphone_dovi.mov');
        self::assertSame(3840, $ffMeta->width, 'Must skip attached_pic cover art and read real video stream');
        self::assertSame(2160, $ffMeta->height);
        self::assertSame(3, $ffMeta->rotationCodeCcw, 'FFprobe -90 CCW Display Matrix must produce Piwigo code 3');
        self::assertStringContainsString('Dolby Vision', $ffMeta->extendedFields['HDR'] ?? '');

        $etMeta = ExiftoolExtractor::parseJson(json_encode([['Rotation' => 90, 'ImageWidth' => 3840, 'ImageHeight' => 2160]], JSON_THROW_ON_ERROR));
        self::assertSame(3, $etMeta->rotationCodeCcw, 'ExifTool 90 CW must produce Piwigo code 3');

        $miXml = '<?xml version="1.0"?><Mediainfo version="2.0"><media><track type="Video"><Width>3840</Width><Height>2160</Height><Rotation>90.000</Rotation></track></media></Mediainfo>';
        $miMeta = MediainfoExtractor::parseXml($miXml);
        self::assertSame(3, $miMeta->rotationCodeCcw, 'MediaInfo 90 CW must produce Piwigo code 3');

        self::assertSame(90, MetadataFormatter::piwigoCodeToCssCw(3), 'Piwigo code 3 (270 CCW) must render as CSS 90deg CW');
    }

    // -------------------------------------------------------------------------
    // TC-22: FfprobeExtractor guards N/A / 0/0 frame rate, non-GPS string, CRS suffix, Equator 0.0/0.0
    // -------------------------------------------------------------------------
    public function testTc22FfprobeExtractorGuardsFrameRateZeroDivNonGpsCrsAndEquator(): void
    {
        // 1. N/A & 0/0 frame rate + non-GPS "Saint-Denis"
        $edgeJson = json_encode([
            'format' => [
                'duration' => 'N/A',
                'tags'     => ['location' => 'Saint-Denis'],
            ],
            'streams' => [[
                'codec_type'           => 'video',
                'width'                => 1280,
                'height'               => 720,
                'avg_frame_rate'       => 'N/A',
                'r_frame_rate'         => '0/0',
                'display_aspect_ratio' => '0:0',
            ]],
        ], JSON_THROW_ON_ERROR);

        $edgeMeta = FfprobeExtractor::parseJson($edgeJson, 'edge.mp4');
        self::assertNull($edgeMeta->durationSeconds);
        self::assertArrayNotHasKey('VideoFrameRate', $edgeMeta->extendedFields);
        self::assertArrayNotHasKey('AspectRatio', $edgeMeta->extendedFields);
        self::assertNull($edgeMeta->latitude, 'Non-GPS place name "Saint-Denis" must be ignored');
        self::assertNull($edgeMeta->longitude);

        // 2. CRS-suffixed ISO-6709 GPS
        $crsJson = json_encode([
            'format' => ['tags' => ['location' => '+35.6445-139.7455+29.2CRSWGS_84/']],
            'streams' => [['codec_type' => 'video', 'width' => 640, 'height' => 360]],
        ], JSON_THROW_ON_ERROR);
        $crsMeta = FfprobeExtractor::parseJson($crsJson, 'tokyo.mp4');
        self::assertSame(35.6445, $crsMeta->latitude);
        self::assertSame(-139.7455, $crsMeta->longitude);
        self::assertSame('29.2 m', $crsMeta->extendedFields['GPSAltitude']);

        // 3. Equator / Prime Meridian 0.0 / 0.0 preserved end-to-end
        $eqJson = json_encode([
            'format' => ['tags' => ['location' => '+0.0+0.0/']],
            'streams' => [['codec_type' => 'video', 'width' => 640, 'height' => 360]],
        ], JSON_THROW_ON_ERROR);
        $eqMeta = FfprobeExtractor::parseJson($eqJson, 'equator.mp4');
        self::assertSame(0.0, $eqMeta->latitude);
        self::assertSame(0.0, $eqMeta->longitude);
        $cols = $eqMeta->toPiwigoColumns();
        self::assertSame(0.0, $cols['latitude']);
        self::assertSame(0.0, $cols['longitude']);
        $legacy = $eqMeta->toLegacyExifArray();
        self::assertSame(0.0, $legacy['latitude']);
        self::assertSame(0.0, $legacy['longitude']);
    }

    // -------------------------------------------------------------------------
    // TC-23: VideoSyncCoordinator isolates 3-video batch, preserves poster on fail, postersec=0, thumb-only dir
    // -------------------------------------------------------------------------
    public function testTc23VideoSyncCoordinatorIsolatesBatchStatePosterFailureZeroSeekAndThumbDir(): void
    {
        $binDir = $this->tmpDir . '/tc23_bin';
        $ffmpegSeekLog = $this->tmpDir . '/tc23_ffmpeg_seeks.log';

        // Fake ffprobe returns audio for v1.mp4, SILENT for v2.mp4, and basic metadata for v3.mp4
        $this->createFakeExecutable($binDir, 'ffprobe', <<<'SH'
if [ "$1" = "-version" ]; then echo "ffprobe 6"; exit 0; fi
for last; do :; done
case "$last" in
  *v1.mp4)
    echo '{"format":{"size":"10240","duration":"12.0"},"streams":[{"codec_type":"video","width":1280,"height":720},{"codec_type":"audio","codec_name":"aac","channels":2,"sample_rate":"48000"}]}'
    ;;
  *v2.mp4)
    echo '{"format":{"size":"8192","duration":"8.0"},"streams":[{"codec_type":"video","width":1280,"height":720}]}'
    ;;
  *v3.mp4)
    echo '{"format":{"size":"4096","duration":"6.0"},"streams":[{"codec_type":"video","width":640,"height":360}]}'
    ;;
  *)
    echo '{"format":{"size":"4096","duration":"10.0"},"streams":[{"codec_type":"video","width":640,"height":360}]}'
    ;;
esac
SH
        );

        // Fake ffmpeg logs -ss seek times, fails intentionally for v3.mp4, succeeds for all others
        $this->createFakeExecutable($binDir, 'ffmpeg', <<<SH
if [ "\$1" = "-version" ]; then echo "ffmpeg 6"; exit 0; fi
prev=""
seek=""
input=""
for arg in "\$@"; do
  if [ "\$prev" = "-ss" ]; then seek="\$arg"; fi
  if [ "\$prev" = "-i" ]; then input="\$arg"; fi
  prev="\$arg"
  last="\$arg"
done
echo "\$(basename "\$input")|\$seek" >> {$ffmpegSeekLog}
case "\$input" in
  *v3.mp4)
    exit 1
    ;;
esac
printf "VALID-FRAME-DATA" > "\$last"
exit 0
SH
        );

        $ffprobeBin = ProcessRunner::resolveBinary('ffprobe', $binDir);
        $ffmpegBin = ProcessRunner::resolveBinary('ffmpeg', $binDir);
        self::assertNotNull($ffprobeBin);
        self::assertNotNull($ffmpegBin);
        $binaries = ['ffprobe' => $ffprobeBin, 'ffmpeg' => $ffmpegBin, 'exiftool' => null, 'mediainfo' => null];

        // Prepare 3-video batch directories
        $batchDir = $this->tmpDir . '/batch';
        mkdir($batchDir . '/pwg_representative', 0775, true);
        $v1 = $batchDir . '/v1.mp4';
        $v2 = $batchDir . '/v2.mp4';
        $v3 = $batchDir . '/v3.mp4';
        file_put_contents($v1, 'mp4-1');
        file_put_contents($v2, 'mp4-2');
        file_put_contents($v3, 'mp4-3');

        // Video #3 already has a valid poster that MUST survive FFmpeg failure!
        $v3Poster = $batchDir . '/pwg_representative/v3.jpg';
        file_put_contents($v3Poster, 'EXISTING-V3-POSTER');

        $coordinator = new VideoSyncCoordinator(tablePrefix: 'piwigo_');
        $batchOpts = new SyncOptions(
            metadata: true,
            representative: true,
            poster: true,
            postersec: 0.0,
            output: 'jpg',
            posteroverwrite: true,
            thumb: false,
            simulate: false,
        );

        $rows = [
            ['id' => 1, 'file' => 'v1.mp4', 'path' => $v1, 'representative_ext' => ''],
            ['id' => 2, 'file' => 'v2.mp4', 'path' => $v2, 'representative_ext' => ''],
            ['id' => 3, 'file' => 'v3.mp4', 'path' => $v3, 'representative_ext' => 'jpg'],
        ];

        $batch = $coordinator->syncRows($rows, $batchOpts, $binaries, $GLOBALS['conf']);
        self::assertCount(3, $batch['results']);

        // Video #1 succeeded with audio and poster at t=0.000
        self::assertSame(VideoSyncState::Synced, $batch['results'][0]->state);
        self::assertTrue($batch['results'][0]->posterCreated);
        self::assertSame('aac', $batch['results'][0]->metadata?->extendedFields['AudioCodecID'] ?? null);

        // Video #2 succeeded with ZERO audio bleed from Video #1
        self::assertSame(VideoSyncState::Synced, $batch['results'][1]->state);
        self::assertArrayNotHasKey('AudioCodecID', $batch['results'][1]->metadata?->extendedFields ?? []);

        // Video #3 failed cleanly AND its pre-existing poster survived intact
        self::assertSame(VideoSyncState::Failed, $batch['results'][2]->state);
        self::assertFileExists($v3Poster);
        self::assertSame('EXISTING-V3-POSTER', file_get_contents($v3Poster));

        // Verify postersec=0.0 invoked ffmpeg with -ss 0.000
        $seekLines = file($ffmpegSeekLog, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($seekLines);
        self::assertContains('v1.mp4|0.000', $seekLines, 'postersec=0 must extract frame at t=0.000');

        // Verify manual poster adoption in isolation (silent video with manual poster, poster=false)
        $adoptDir = $this->tmpDir . '/adopt_only';
        mkdir($adoptDir . '/pwg_representative', 0775, true);
        $vManual = $adoptDir . '/v2.mp4';
        file_put_contents($vManual, 'mp4-manual');
        file_put_contents($adoptDir . '/pwg_representative/v2.png', 'MANUAL-PNG');
        $adoptRes = $coordinator->syncVideo(
            ['id' => 4, 'file' => 'v2.mp4', 'path' => $vManual, 'representative_ext' => ''],
            new SyncOptions(metadata: false, representative: true, poster: false, thumb: false, simulate: false),
            $binaries,
            $GLOBALS['conf']
        );
        self::assertSame(VideoSyncState::Synced, $adoptRes->state);
        self::assertTrue($adoptRes->posterCreated);
        self::assertSame('png', $adoptRes->representativeExt);

        // Verify thumb-only mode creates missing pwg_representative/ directory + index.php guard
        $thumbOnlyDir = $this->tmpDir . '/thumb_only';
        mkdir($thumbOnlyDir, 0775, true);
        $vThumb = $thumbOnlyDir . '/clip.mp4';
        file_put_contents($vThumb, 'mp4-thumb');
        self::assertDirectoryDoesNotExist($thumbOnlyDir . '/pwg_representative');

        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([['id' => 5, 'metadata' => MetadataCodec::encode(['DurationSeconds' => 10.0])]]);
        $thumbRes = $coordinator->syncVideo(
            ['id' => 5, 'file' => 'clip.mp4', 'path' => $vThumb, 'representative_ext' => 'jpg'],
            new SyncOptions(metadata: false, representative: false, poster: false, thumb: true, thumbsec: 5, simulate: false),
            $binaries,
            $GLOBALS['conf']
        );
        self::assertSame(VideoSyncState::Synced, $thumbRes->state);
        self::assertDirectoryExists($thumbOnlyDir . '/pwg_representative');
        self::assertFileExists($thumbOnlyDir . '/pwg_representative/index.php');
        self::assertSame(2, $thumbRes->thumbsCreated);
        self::assertFileExists($thumbOnlyDir . '/pwg_representative/clip-th_0.jpg');
        self::assertFileExists($thumbOnlyDir . '/pwg_representative/clip-th_5.jpg');
    }

    // -------------------------------------------------------------------------
    // TC-24: ArtifactCleaner bracketed filenames, never_delete_originals, IN_WS hook
    // -------------------------------------------------------------------------
    public function testTc24ArtifactCleanerHandlesBracketedFilenamesNeverDeleteOriginalsAndWsHook(): void
    {
        $repDir = $this->tmpDir . '/pwg_representative';
        mkdir($repDir, 0775, true);
        $video = $this->tmpDir . '/clip[2026].mp4';
        $poster = $repDir . '/clip[2026].jpg';
        $vtt = $repDir . '/clip[2026].vtt';
        $webm = $repDir . '/clip[2026].webm';
        $thumb0 = $repDir . '/clip[2026]-th_0.jpg';
        $unrelated = $repDir . '/other.webm';

        foreach ([$video, $poster, $vtt, $webm, $thumb0, $unrelated] as $f) {
            file_put_contents($f, 'data');
        }

        $cleaner = new ArtifactCleaner();

        // 1. never_delete_originals=true deletes DB row ONLY and preserves ALL files
        $okTrue = $cleaner->deleteForElements([42], ['never_delete_originals' => true], 'piwigo_');
        self::assertTrue($okTrue);
        self::assertCount(1, PiwigoTestStubs::$queries);
        self::assertStringContainsString('DELETE FROM `piwigo_image_videojs` WHERE `id` IN (42)', PiwigoTestStubs::$queries[0]);
        self::assertFileExists($vtt);
        self::assertFileExists($webm);
        self::assertFileExists($thumb0);

        // 2. never_delete_originals=false deletes .vtt, .webm, and [2026]-th_0.jpg, keeping original & poster & unrelated
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([]); // DELETE query
        PiwigoTestStubs::enqueueQueryResult([['id' => 42, 'path' => $video, 'representative_ext' => 'jpg']]); // SELECT
        $okFalse = $cleaner->deleteForElements([42], ['never_delete_originals' => false], 'piwigo_');
        self::assertTrue($okFalse);
        self::assertFileDoesNotExist($vtt);
        self::assertFileDoesNotExist($webm);
        self::assertFileDoesNotExist($thumb0);
        self::assertFileExists($video);
        self::assertFileExists($poster);
        self::assertFileExists($unrelated);

        // 3. Hook active under IN_WS (without IN_ADMIN)
        $wsScript = sprintf(
            'define("IN_WS", true); require %s; require %s; echo json_encode(PiwigoTestStubs::$eventHandlers);',
            var_export($this->repoRoot . '/tests/bootstrap.php', true),
            var_export($this->repoRoot . '/main.inc.php', true)
        );
        $wsRes = $this->runSubprocess([PHP_BINARY, '-r', $wsScript]);
        self::assertSame(0, $wsRes['exitCode'], $wsRes['stderr']);
        $handlers = json_decode($wsRes['stdout'], true, 16, JSON_THROW_ON_ERROR);
        $deleteHandlers = array_values(array_filter(
            $handlers,
            static fn(array $h): bool => ($h['event'] ?? '') === 'begin_delete_elements'
                && ($h['callback'] ?? '') === 'vjs_begin_delete_elements'
        ));
        self::assertCount(1, $deleteHandlers, 'begin_delete_elements hook must be active under IN_WS');
    }

    // -------------------------------------------------------------------------
    // TC-25: PlayerViewModelBuilder::computeDimensions() edge cases & zero stdout
    // -------------------------------------------------------------------------
    public function testTc25PlayerDimensionsGuardsZeroMaxheightUpscaleStdoutFallbackWidthAndRotation(): void
    {
        // 1. maxheight='0' never divides by zero
        $d0 = PlayerViewModelBuilder::computeDimensions(1920, 1080, 720, '0', null, false);
        self::assertSame(1280, $d0['width']);
        self::assertSame(720, $d0['height']);

        // 2. width=0, height=0 fallback is 853x480 (NOT 27000px!)
        $fallback = PlayerViewModelBuilder::computeDimensions(0, 0, 720);
        self::assertSame(853, $fallback['width']);
        self::assertSame(480, $fallback['height']);
        self::assertSame(853, $fallback['deriv_max_width']);
        self::assertSame(480, $fallback['deriv_max_height']);

        // 3. upscale=true emits ZERO stdout (no stray `print 'UPSCALE'`)
        ob_start();
        $upscaled = PlayerViewModelBuilder::computeDimensions(640, 360, 720, null, null, true);
        $stdout = (string) ob_get_clean();
        self::assertSame('', $stdout, 'upscale=true must emit zero stdout');
        self::assertSame(1280, $upscaled['width']);
        self::assertSame(720, $upscaled['height']);

        // 4. Rotation '0' (0°) and '2' (180°) do NOT swap width/height; '3' (270° CCW = 90° CW) DOES swap
        $rot0 = PlayerViewModelBuilder::computeDimensions(1280, 720, 720, null, null, false, true, '0');
        self::assertSame(1280, $rot0['width']);
        self::assertSame(720, $rot0['height']);
        self::assertSame([], $rot0['zoomrotate']);

        $rot180 = PlayerViewModelBuilder::computeDimensions(1280, 720, 720, null, null, false, true, '2');
        self::assertSame(1280, $rot180['width']);
        self::assertSame(720, $rot180['height']);
        self::assertSame(['rotate' => 180, 'zoom' => 1.0], $rot180['zoomrotate']);

        $rot270Ccw = PlayerViewModelBuilder::computeDimensions(1280, 720, 720, null, null, false, true, '3');
        self::assertSame(405, $rot270Ccw['width']);
        self::assertSame(720, $rot270Ccw['height']);
        self::assertSame(90, $rot270Ccw['zoomrotate']['rotate']);
    }

    // -------------------------------------------------------------------------
    // TC-26: PlayerViewModelBuilder::findThumbnails() parent -th_, [1] brackets, duplicate secs, numeric sort
    // -------------------------------------------------------------------------
    public function testTc26FindThumbnailsHandlesParentDirThBracketsDuplicatesAndNumericSorting(): void
    {
        $repDir = $this->tmpDir . '/galleries/my-th_trip/pwg_representative';
        mkdir($repDir, 0775, true);

        file_put_contents($repDir . '/clip[1]-th_10.jpg', 'img');
        file_put_contents($repDir . '/clip[1]-th_5.png', 'img');
        file_put_contents($repDir . '/clip[1]-th_5.jpg', 'img');
        file_put_contents($repDir . '/clip[1]-th_0.jpg', 'img');
        file_put_contents($repDir . '/other-th_2.jpg', 'ignore');

        $thumbs = PlayerViewModelBuilder::findThumbnails($repDir, 'clip[1]', '/gallery/');
        self::assertCount(4, $thumbs, 'Must match bracketed clip[1] thumbnails without ValueError');

        $seconds = array_column($thumbs, 'second');
        self::assertSame([0, 5, 5, 10], $seconds, 'Must sort seconds numerically [0, 5, 5, 10]');
        self::assertSame([0, 5, 10], array_values(array_unique($seconds)));
        // Deterministic tie-break between clip[1]-th_5.jpg and clip[1]-th_5.png
        self::assertStringEndsWith('clip[1]-th_5.jpg', $thumbs[1]['source']);
        self::assertStringEndsWith('clip[1]-th_5.png', $thumbs[2]['source']);

        // PhotoEditController::findThumbnails() also handles the exact same fixture cleanly
        $adminThumbs = PhotoEditController::findThumbnails($this->tmpDir . '/galleries/my-th_trip/clip[1].mp4');
        self::assertSame([0, 5, 5, 10], array_column($adminThumbs, 'second'));
    }

    // -------------------------------------------------------------------------
    // TC-27: BatchManagerController SQL_VIDEOS, empty collection, deleted cat, no required, append infos
    // -------------------------------------------------------------------------
    public function testTc27BatchManagerEnforcesSqlVideosHandlesEmptyCollectionNoHiddenRequiredAndAppendsInfos(): void
    {
        // 1. Batch query strictly appends AND SQL_VIDEOS so JPEGs in mixed selections are untouched
        $batchSql = BatchManagerController::buildBatchQuery([10, 11, 12]);
        self::assertNotNull($batchSql);
        self::assertStringContainsString('WHERE id IN (10,11,12) AND ' . MediaTypeRegistry::sqlVideosClause(), $batchSql);

        // 2. Empty collection returns cleanly with zero queries
        self::assertNull(BatchManagerController::buildBatchQuery([]));
        $emptyRes = BatchManagerController::handleGlobalAction('videojs', [], ['submit' => '1'], $GLOBALS['conf']);
        self::assertSame([], $emptyRes['errors']);
        self::assertSame([], PiwigoTestStubs::$queries);

        // 3. Deleted cat_id=999 in SyncController returns cleanly without malformed IN () SQL
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([]); // category lookup returns 0 rows
        $deletedCat = SyncController::handlePost(['cat_id' => '999', 'metadata' => '1'], $GLOBALS['conf']);
        self::assertNull($deletedCat['query']);
        self::assertNotEmpty($deletedCat['sync_warnings']);
        foreach (PiwigoTestStubs::$queries as $q) {
            self::assertStringNotContainsString('IN ()', $q);
        }

        // 4. Zero HTML5 `required` attributes on hidden batch form inputs
        $formHtml = BatchManagerController::renderBatchFormHtml(new SyncOptions());
        self::assertDoesNotMatchRegularExpression('/\brequired\b/i', $formHtml);

        // 5. $page['infos'] appends escaped messages without clobbering prior messages
        $page = ['errors' => [], 'warnings' => [], 'infos' => ['Existing notice']];
        $actionRes = BatchManagerController::handleGlobalAction(
            'videojs',
            [20],
            ['submit' => '1', 'vjs_metadata' => '1'],
            $GLOBALS['conf'],
            'piwigo_',
            static fn(): array => ['errors' => [], 'warnings' => [], 'infos' => ['Synced <script>x</script>']]
        );
        BatchManagerController::mergePageMessages($page, $actionRes);
        self::assertSame(['Existing notice', 'Synced &lt;script&gt;x&lt;/script&gt;'], $page['infos']);
    }

    // -------------------------------------------------------------------------
    // TC-28: PublicMetadataInjector + VideoMetadata 255-char UTF-8 truncation & escaped render without php-exif
    // -------------------------------------------------------------------------
    public function testTc28PublicMetadataTruncatesLongTitleAndRendersEscapedWithoutPhpExif(): void
    {
        $longTitle = str_repeat('é', 400);
        $meta = new VideoMetadata(title: $longTitle, width: 1920, height: 1080);
        $cols = $meta->toPiwigoColumns(false);
        self::assertSame(255, mb_strlen((string) $cols['name'], 'UTF-8'), '400-char UTF-8 Title must truncate cleanly to 255 chars');

        $storedJson = MetadataCodec::encode([
            'Title'       => '<b>Escaped & Safe</b>',
            'VideoCodec'  => 'avc1',
            'width'       => 1920,
            'height'      => 1080,
            'warning'     => 'internal warning must be filtered',
            'error'       => 'internal error must be filtered',
        ]);

        $injector = new PublicMetadataInjector();
        $videoPicture = ['current' => ['id' => 55, 'path' => './galleries/clip.mp4', 'representative_ext' => 'png']];
        $photoPicture = ['current' => ['id' => 56, 'path' => './galleries/photo.jpg']];

        // Video with PNG poster (no EXIF) is detected as having VideoJS metadata; photo is unaffected
        PiwigoTestStubs::enqueueQueryResult([['id' => 55]]);
        self::assertTrue($injector->isMetadataAvailable(false, $videoPicture['current'], $GLOBALS['conf'], $videoPicture, 'piwigo_'));
        self::assertFalse($injector->isMetadataAvailable(false, $photoPicture['current'], $GLOBALS['conf'], $photoPicture, 'piwigo_'));

        // formatExifData handles false/null $exif (PNG poster / missing PHP exif ext) without TypeError
        PiwigoTestStubs::enqueueQueryResult([['id' => 55, 'metadata' => $storedJson]]);
        $merged = $injector->formatExifData(false, $videoPicture, $GLOBALS['conf'], 'piwigo_');
        self::assertIsArray($merged);
        self::assertSame('1920x1080', $merged['Resolution']);

        // loc_end_picture public ?metadata section renders HTML-escaped values and filters internal warning/error
        PiwigoTestStubs::enqueueQueryResult([['id' => 55, 'metadata' => $storedJson]]);
        $section = $injector->buildPublicMetadataSection(['metadata' => ''], $GLOBALS['conf'], $videoPicture, 'piwigo_');
        self::assertNotNull($section);
        self::assertSame('&lt;b&gt;Escaped &amp; Safe&lt;/b&gt;', $section['LINES']['Title']);
        self::assertSame('1920x1080', $section['LINES']['Resolution']);
        self::assertArrayNotHasKey('warning', $section['LINES']);
        self::assertArrayNotHasKey('error', $section['LINES']);

        // Regular photos return null from public metadata section builder
        self::assertNull($injector->buildPublicMetadataSection(['metadata' => ''], $GLOBALS['conf'], $photoPicture, 'piwigo_'));
    }

    // -------------------------------------------------------------------------
    // TC-29: All 31 language/*/plugin.lang.php files pass i18n integrity & security checks
    // -------------------------------------------------------------------------
    public function testTc29All31LocalesPassI18nIntegrityAndSecurityValidation(): void
    {
        $langFiles = glob($this->repoRoot . '/language/*/plugin.lang.php');
        self::assertIsArray($langFiles);
        sort($langFiles);
        self::assertCount(31, $langFiles, 'Expected exactly 31 locale plugin.lang.php catalogs');

        // Stale/removed legacy keys forbidden across all 31 locales (BUG-I18N-005)
        $forbiddenStaleKeys = ['SYNC_DATABASE', 'WIDTH', 'WIDTH_DESC'];

        // *_DESC keys rendered in HTML body (<small>/<p>) rather than HTML title="..." attributes
        $htmlBodyDescKeys = ['SKIN_DESC', 'CUSTOMCSS_DESC', 'SYNC_DELETE_DESC'];

        $violations = [];

        foreach ($langFiles as $file) {
            $locale = basename(dirname($file));
            $source = (string) file_get_contents($file);

            if (str_starts_with($source, "\xEF\xBB\xBF")) {
                $violations[] = "{$locale}: UTF-8 BOM present";
            }
            if (!mb_check_encoding($source, 'UTF-8')) {
                $violations[] = "{$locale}: invalid UTF-8 bytes";
            }
            if (str_contains($source, "\r")) {
                $violations[] = "{$locale}: CRLF or CR line endings found (LF required)";
            }

            // Detect duplicate $lang['KEY'] = ... assignments and forbidden PHP close tags via tokenizer
            $tokens = token_get_all($source);
            $seenKeys = [];
            $tokCount = count($tokens);
            for ($i = 0; $i < $tokCount; $i++) {
                if (is_array($tokens[$i]) && $tokens[$i][0] === T_CLOSE_TAG) {
                    $violations[] = "{$locale}:{$tokens[$i][2]}: trailing closing PHP tag found";
                    continue;
                }
                if (is_array($tokens[$i]) && $tokens[$i][0] === T_VARIABLE && $tokens[$i][1] === '$lang') {
                    $j = $i + 1;
                    while ($j < $tokCount && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                        $j++;
                    }
                    if ($j < $tokCount && $tokens[$j] === '[') {
                        $k = $j + 1;
                        while ($k < $tokCount && is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE) {
                            $k++;
                        }
                        if ($k < $tokCount && is_array($tokens[$k]) && $tokens[$k][0] === T_CONSTANT_ENCAPSED_STRING) {
                            $rawKey = substr($tokens[$k][1], 1, -1);
                            if (isset($seenKeys[$rawKey])) {
                                $violations[] = "{$locale}: duplicate \$lang['{$rawKey}'] key";
                            }
                            $seenKeys[$rawKey] = true;
                        }
                    }
                }
            }

            // Load catalog in isolated scope
            $lang = (static function (string $path): array {
                $lang = [];
                include $path;
                return is_array($lang) ? $lang : [];
            })($file);

            if ($lang === []) {
                $violations[] = "{$locale}: empty \$lang catalog";
                continue;
            }

            // 0 forbidden stale keys
            foreach ($forbiddenStaleKeys as $staleKey) {
                if (array_key_exists($staleKey, $lang)) {
                    $violations[] = "{$locale}: forbidden stale key '{$staleKey}' still present";
                }
            }

            // pt_PT specific regressions (BUG-I18N-001)
            if ($locale === 'pt_PT') {
                $wo = (string) ($lang['VIDEOS_WO_POSTER'] ?? '');
                $w = (string) ($lang['VIDEOS_W_POSTER'] ?? '');
                if ($wo === '' || stripos($wo, 'Alterar idioma') !== false) {
                    $violations[] = "pt_PT: VIDEOS_WO_POSTER contains corrupted Lexiglot UI string: '{$wo}'";
                }
                if ($w === '' || stripos($w, 'sem poster') !== false || $w === $wo) {
                    $violations[] = "pt_PT: VIDEOS_W_POSTER is inverted or invalid: '{$w}'";
                }
            }

            foreach ($lang as $key => $val) {
                $keyStr = (string) $key;
                if (!is_string($val)) {
                    $violations[] = "{$locale}[{$keyStr}]: non-string translation value";
                    continue;
                }

                // 0 embedded newlines in translation values
                if (str_contains($val, "\n") || str_contains($val, "\r")) {
                    $violations[] = "{$locale}[{$keyStr}]: embedded newline in translation value";
                }

                // 0 raw ASCII double quotes in ALL *_DESC tooltip keys (excl. HTML-body keys)
                if (
                    str_ends_with($keyStr, '_DESC')
                    && !in_array($keyStr, $htmlBodyDescKeys, true)
                    && str_contains($val, '"')
                ) {
                    $violations[] = "{$locale}[{$keyStr}]: raw double-quote in tooltip value breaks HTML title attribute";
                }

                // 0 http:// links inside $lang values
                if (stripos($val, 'http://') !== false) {
                    $violations[] = "{$locale}[{$keyStr}]: insecure http:// link remains in translation";
                }

                // 0 broken <a href> smart quotes or spaces inside URL scheme
                if (preg_match('/href\s*=\s*[„“”]/u', $val) === 1) {
                    $violations[] = "{$locale}[{$keyStr}]: smart quotes inside <a href> attribute";
                }
                if (preg_match('/https?:(?:\s+\/\s*\/|\/\s+\/)/i', $val) === 1) {
                    $violations[] = "{$locale}[{$keyStr}]: space-corrupted URL scheme in translation";
                }
                $openA = preg_match_all('/<a\b/i', $val);
                $closeA = preg_match_all('/<\/a>/i', $val);
                if ($openA !== $closeA) {
                    $violations[] = "{$locale}[{$keyStr}]: mismatched <a>/</a> tags ({$openA} vs {$closeA})";
                }
            }
        }

        // Verify all language/*/description.txt files are valid UTF-8, non-empty, and zh_TW differs from zh_CN
        $descFiles = glob($this->repoRoot . '/language/*/description.txt');
        self::assertIsArray($descFiles);
        self::assertNotEmpty($descFiles);
        foreach ($descFiles as $descFile) {
            $desc = (string) file_get_contents($descFile);
            if (trim($desc) === '' || !mb_check_encoding($desc, 'UTF-8')) {
                $violations[] = basename(dirname($descFile)) . '/description.txt is empty or invalid UTF-8';
            }
        }

        $zhTwDesc = trim((string) file_get_contents($this->repoRoot . '/language/zh_TW/description.txt'));
        $zhCnDesc = trim((string) file_get_contents($this->repoRoot . '/language/zh_CN/description.txt'));
        self::assertNotSame('', $zhTwDesc);
        self::assertNotSame('', $zhCnDesc);
        self::assertNotSame($zhCnDesc, $zhTwDesc, 'zh_TW/description.txt must use Traditional Chinese distinct from zh_CN/description.txt');

        self::assertSame([], $violations, "i18n regression violations found:\n" . implode("\n", $violations));
    }

    // -------------------------------------------------------------------------
    // TC-30: Repository hygiene, bloat caps (< 1 MiB vendor, < 2 MiB prod), and AST sink gate
    // -------------------------------------------------------------------------
    public function testTc30RepositoryHygieneAndSecuritySinkGate(): void
    {
        // 1. Deleted bloat & legacy paths must not exist
        foreach ([
            'video-js-4',
            'video-js-5',
            'video-js-6',
            'video-js-7/font',
            'video-js-7/alt',
            'video-js-7/examples',
            'admin/admin_tech.php',
            'admin/admin_tech.tpl',
            'template/vjs-7-player.tpl',
            'template/html5-player.tpl',
        ] as $forbiddenPath) {
            self::assertFileDoesNotExist($this->repoRoot . '/' . $forbiddenPath, "Forbidden legacy artifact exists: {$forbiddenPath}");
        }

        // 2. Filesystem scan: 0 .swf, 0 demo.html, 0 examples/, vendored < 1 MiB, production tree < 2 MiB
        $excludeDirs = ['.git', 'vendor', 'tests', 'scripts', '.github', '.phpunit.cache'];
        $excludeFiles = ['composer.lock', '.phpunit.result.cache'];

        $prodBytes = 0;
        $vendorVjs7Bytes = 0;
        $fsViolations = [];

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->repoRoot, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        /** @var SplFileInfo $entry */
        foreach ($it as $entry) {
            $rel = ltrim(str_replace('\\', '/', substr($entry->getPathname(), strlen($this->repoRoot))), '/');
            $topDir = explode('/', $rel)[0];

            // Skip .git and vendor completely for artifact scan
            if ($topDir === '.git' || $topDir === 'vendor') {
                continue;
            }

            if ($entry->isDir()) {
                if (strtolower($entry->getFilename()) === 'examples') {
                    $fsViolations[] = "Forbidden examples/ directory found: {$rel}";
                }
                continue;
            }

            $extLc = strtolower($entry->getExtension());
            $nameLc = strtolower($entry->getFilename());
            if ($extLc === 'swf') {
                $fsViolations[] = "Forbidden Flash .swf artifact found: {$rel}";
            }
            if (str_contains($nameLc, 'demo') && $extLc === 'html') {
                $fsViolations[] = "Forbidden demo HTML file found: {$rel}";
            }

            if (!in_array($topDir, $excludeDirs, true) && !in_array($rel, $excludeFiles, true) && !$entry->isLink()) {
                $size = $entry->getSize();
                $prodBytes += $size;
                if ($topDir === 'video-js-7') {
                    $vendorVjs7Bytes += $size;
                }
            }
        }

        self::assertSame([], $fsViolations, "Repository artifact violations:\n" . implode("\n", $fsViolations));
        self::assertLessThan(1_048_576, $vendorVjs7Bytes, "Vendored video-js-7/ must be < 1.0 MiB (actual: {$vendorVjs7Bytes} bytes)");
        self::assertLessThan(2_097_152, $prodBytes, "Total production plugin tree must be < 2.0 MiB (actual: {$prodBytes} bytes)");

        // 3. PHP AST sink scan across all production PHP files (excl. vendor/, tests/, scripts/)
        $forbiddenFuncs = [
            'shell_exec',
            'exec',
            'system',
            'passthru',
            'popen',
            'pcntl_exec',
            'safe_unserialize',
            'putenv',
            'create_function',
            'extract',
        ];
        $sinkViolations = [];
        $unserializeSites = [];
        $procOpenSites = [];

        $phpIt = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->repoRoot, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        /** @var SplFileInfo $phpFile */
        foreach ($phpIt as $phpFile) {
            if (!$phpFile->isFile() || strtolower($phpFile->getExtension()) !== 'php') {
                continue;
            }
            $rel = ltrim(str_replace('\\', '/', substr($phpFile->getPathname(), strlen($this->repoRoot))), '/');
            $top = explode('/', $rel)[0];
            if (in_array($top, ['.git', 'vendor', 'tests', 'scripts', '.github'], true)) {
                continue;
            }

            $source = (string) file_get_contents($phpFile->getPathname());
            $tokens = token_get_all($source);
            $n = count($tokens);

            for ($i = 0; $i < $n; $i++) {
                $tok = $tokens[$i];

                // Reject PHP backtick execution operator
                if ($tok === '`') {
                    $sinkViolations[] = "{$rel}: backtick shell execution operator found";
                    continue;
                }

                if (!is_array($tok)) {
                    continue;
                }

                if ($tok[0] === T_EVAL) {
                    $sinkViolations[] = "{$rel}:{$tok[2]}: forbidden eval()";
                    continue;
                }

                if ($tok[0] !== T_STRING && $tok[0] !== T_NAME_FULLY_QUALIFIED) {
                    continue;
                }

                $nameLc = strtolower(ltrim($tok[1], '\\'));

                // Confirm token is an actual function call (followed by '(' and not preceded by ->, ::, or function)
                $next = $i + 1;
                while ($next < $n && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
                    $next++;
                }
                if ($next >= $n || $tokens[$next] !== '(') {
                    continue;
                }

                $prev = $i - 1;
                while ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_WHITESPACE) {
                    $prev--;
                }
                if (
                    $prev >= 0
                    && is_array($tokens[$prev])
                    && in_array($tokens[$prev][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)
                ) {
                    continue;
                }

                if (in_array($nameLc, $forbiddenFuncs, true)) {
                    $sinkViolations[] = "{$rel}:{$tok[2]}: forbidden sink {$nameLc}()";
                } elseif ($nameLc === 'proc_open') {
                    $procOpenSites[] = $rel;
                } elseif ($nameLc === 'unserialize') {
                    // Collect call expression slice to verify strict ['allowed_classes' => false]
                    $depth = 0;
                    $callText = '';
                    for ($k = $next; $k < $n; $k++) {
                        $tStr = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                        $callText .= $tStr;
                        if ($tStr === '(') {
                            $depth++;
                        } elseif ($tStr === ')') {
                            $depth--;
                            if ($depth === 0) {
                                break;
                            }
                        }
                    }
                    $unserializeSites[] = ['file' => $rel, 'line' => $tok[2], 'call' => $callText];
                }
            }
        }

        self::assertSame([], $sinkViolations, "Forbidden PHP sinks detected:\n" . implode("\n", $sinkViolations));
        self::assertSame(
            ['src/Security/ProcessRunner.php'],
            array_values(array_unique($procOpenSites)),
            'proc_open() must appear ONLY in src/Security/ProcessRunner.php'
        );
        self::assertCount(1, $unserializeSites, 'Exactly ONE unserialize() call is permitted across production code');
        self::assertSame('src/Security/MetadataCodec.php', $unserializeSites[0]['file']);
        self::assertMatchesRegularExpression(
            '/[\'"]allowed_classes[\'"]\s*=>\s*false/i',
            $unserializeSites[0]['call'],
            'Single unserialize() call MUST strictly specify allowed_classes => false'
        );
    }
}
