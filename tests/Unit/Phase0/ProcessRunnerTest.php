<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase0;

use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use VjsProcessResult;
use VjsProcessRunner;

final class ProcessRunnerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        PiwigoTestStubs::reset();
        $this->tmpDir = sys_get_temp_dir() . '/vjs_pr_test_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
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

    private function createFakeExecutable(string $name, string $shellBody): string
    {
        $path = $this->tmpDir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, "#!/bin/sh\n" . $shellBody . "\n");
        chmod($path, 0755);
        return $path;
    }

    public function testIsProcOpenAvailableReturnsTrueInCli(): void
    {
        self::assertTrue(VjsProcessRunner::isProcOpenAvailable());
    }

    public function testResolveBinaryRejectsDisallowedToolsAndShellInjection(): void
    {
        self::assertNull(VjsProcessRunner::resolveBinary('sh'));
        self::assertNull(VjsProcessRunner::resolveBinary('bash'));
        self::assertNull(VjsProcessRunner::resolveBinary('php'));
        self::assertNull(VjsProcessRunner::resolveBinary('ffmpeg; id'));
        self::assertNull(VjsProcessRunner::resolveBinary('ffmpeg', '/usr/bin; id'));
        self::assertNull(VjsProcessRunner::resolveBinary('ffmpeg', $this->tmpDir, 'sh'));
        self::assertNull(VjsProcessRunner::resolveBinary('ffmpeg', $this->tmpDir, '../sh'));
    }

    public function testResolveBinaryFindsExecutableInConfiguredDirectory(): void
    {
        $fakeFfmpeg = $this->createFakeExecutable('ffmpeg', 'exit 0');
        $resolved = VjsProcessRunner::resolveBinary('ffmpeg', $this->tmpDir);

        self::assertSame(realpath($fakeFfmpeg), $resolved);

        // Non-executable file must be rejected on POSIX
        $nonExec = $this->tmpDir . DIRECTORY_SEPARATOR . 'ffprobe';
        file_put_contents($nonExec, "#!/bin/sh\nexit 0\n");
        chmod($nonExec, 0644);
        self::assertNull(VjsProcessRunner::resolveBinary('ffprobe', $this->tmpDir));
    }

    public function testRunExecutesArgvDirectlyWithoutShellInterpretation(): void
    {
        $fakeFfmpeg = $this->createFakeExecutable(
            'ffmpeg',
            'echo "STDOUT_ARGS:$*"' . "\n" . 'echo "STDERR_DIAG" >&2'
        );
        $pwnMarker = $this->tmpDir . '/pwned_marker';
        $maliciousArg = 'a"$(touch ' . $pwnMarker . ')`id`;.mp4';

        $result = VjsProcessRunner::run('ffmpeg', $fakeFfmpeg, ['-i', $maliciousArg], 10);

        self::assertInstanceOf(VjsProcessResult::class, $result);
        self::assertTrue($result->succeeded());
        self::assertSame(0, $result->exitCode);
        self::assertFalse($result->timedOut);
        self::assertNull($result->error);
        self::assertFileDoesNotExist($pwnMarker, 'Shell metacharacters must never execute commands');
        self::assertStringContainsString($maliciousArg, $result->stdout);
        self::assertStringNotContainsString('STDERR_DIAG', $result->stdout, 'stderr must stay separated from stdout');
        self::assertStringContainsString('STDERR_DIAG', $result->stderr);
    }

    public function testRunRejectsDisallowedBinaryAndNulBytes(): void
    {
        $disallowed = VjsProcessRunner::run('ffmpeg', '/bin/sh', ['-c', 'echo pwn'], 5);
        self::assertFalse($disallowed->succeeded());
        self::assertSame(-1, $disallowed->exitCode);
        self::assertNotNull($disallowed->error);

        $fakeFfmpeg = $this->createFakeExecutable('ffmpeg', 'exit 0');
        $nulResult = VjsProcessRunner::run('ffmpeg', $fakeFfmpeg, ["bad\0arg"], 5);
        self::assertFalse($nulResult->succeeded());
        self::assertSame(-1, $nulResult->exitCode);
        self::assertStringContainsString('NUL', (string) $nulResult->error);
    }

    public function testRunPassesScopedUtf8EnvWithoutMutatingParentProcess(): void
    {
        $originalLcAll = getenv('LC_ALL');
        $fakeFfmpeg = $this->createFakeExecutable('ffmpeg', 'printf "%s|%s" "$LANG" "$LC_ALL"');

        $result = VjsProcessRunner::run('ffmpeg', $fakeFfmpeg, [], 5);

        self::assertTrue($result->succeeded());
        self::assertSame('en_US.UTF-8|C.UTF-8', $result->stdout);
        self::assertSame($originalLcAll, getenv('LC_ALL'), 'Parent process environment must not be mutated');
    }

    public function testRunEnforcesWallClockTimeout(): void
    {
        $slowFfmpeg = $this->createFakeExecutable('ffmpeg', 'exec sleep 5');

        $result = VjsProcessRunner::run('ffmpeg', $slowFfmpeg, [], 1);

        self::assertFalse($result->succeeded());
        self::assertTrue($result->timedOut);
        self::assertSame(-1, $result->exitCode);
        self::assertStringContainsString('timed out', (string) $result->error);
    }

    public function testValidateLocalInputFileRejectsRemoteMissingAndNulInputs(): void
    {
        self::assertNull(VjsProcessRunner::validateLocalInputFile(''));
        self::assertNull(VjsProcessRunner::validateLocalInputFile("video\0.mp4"));
        self::assertNull(VjsProcessRunner::validateLocalInputFile('http://127.0.0.1:9999/ssrf.m3u8'));
        self::assertNull(VjsProcessRunner::validateLocalInputFile('https://evil.example/video.mp4'));
        self::assertNull(VjsProcessRunner::validateLocalInputFile('php://filter/resource=/etc/passwd'));
        self::assertNull(VjsProcessRunner::validateLocalInputFile($this->tmpDir . '/does_not_exist.mp4'));
        self::assertNull(VjsProcessRunner::validateLocalInputFile($this->tmpDir));

        $validFile = $this->tmpDir . '/clip.mp4';
        file_put_contents($validFile, 'fake-mp4-bytes');
        self::assertSame(realpath($validFile), VjsProcessRunner::validateLocalInputFile($validFile));
    }

    public function testBuildArgvHelpersEnforceProtocolWhitelistAndOptionTerminators(): void
    {
        $ffprobeArgs = VjsProcessRunner::buildFfprobeArgs('/tmp/video.mp4');
        self::assertContains('-protocol_whitelist', $ffprobeArgs);
        self::assertSame('file', $ffprobeArgs[array_search('-protocol_whitelist', $ffprobeArgs, true) + 1]);
        self::assertContains('-print_format', $ffprobeArgs);
        self::assertContains('json', $ffprobeArgs);
        self::assertSame('/tmp/video.mp4', end($ffprobeArgs));

        $miArgs = VjsProcessRunner::buildMediaInfoArgs('/tmp/-evil.mp4');
        self::assertContains('--Output=XML', $miArgs);
        self::assertContains('--', $miArgs);
        self::assertSame('/tmp/-evil.mp4', end($miArgs));

        $exifArgs = VjsProcessRunner::buildExifToolArgs('/tmp/-evil.mp4');
        self::assertContains('-json', $exifArgs);
        self::assertContains('--', $exifArgs);
        self::assertSame('/tmp/-evil.mp4', end($exifArgs));

        $ffmpegJpg = VjsProcessRunner::buildFfmpegArgs('/tmp/in.mp4', '/tmp/out.jpg', 4.5, 'jpg', 120, true);
        self::assertContains('-nostdin', $ffmpegJpg);
        self::assertContains('-protocol_whitelist', $ffmpegJpg);
        self::assertSame('file', $ffmpegJpg[array_search('-protocol_whitelist', $ffmpegJpg, true) + 1]);
        self::assertContains('-noautorotate', $ffmpegJpg);
        self::assertContains('4.500', $ffmpegJpg);
        self::assertContains('scale=120:trunc(ow/a/2)*2,format=yuvj420p', $ffmpegJpg);
        self::assertContains('mjpeg', $ffmpegJpg);

        $ffmpegPng = VjsProcessRunner::buildFfmpegArgs('/tmp/in.mp4', '/tmp/out.png', 0.0, 'png', null, false);
        self::assertNotContains('-noautorotate', $ffmpegPng);
        self::assertContains('format=rgb24', $ffmpegPng);
        self::assertContains('png', $ffmpegPng);
    }

    public function testProbeAndExtractWrappersValidateInputsAndBlockSymlinkOverwrite(): void
    {
        $fakeFfprobe = $this->createFakeExecutable('ffprobe', 'printf "{\"streams\":[]}"');
        $fakeMi = $this->createFakeExecutable('mediainfo', 'printf "<MediaInfo/>"; echo "warn" >&2');
        $fakeExif = $this->createFakeExecutable('exiftool', 'printf "[{\"Duration\":10}]"');
        $fakeFfmpeg = $this->createFakeExecutable('ffmpeg', 'printf "%s" "$*"');

        $videoFile = $this->tmpDir . '/sample.mp4';
        file_put_contents($videoFile, 'mp4');

        // Remote URL rejected before invoking ffprobe
        $ssrfRes = VjsProcessRunner::probeWithFfprobe($fakeFfprobe, 'http://127.0.0.1:9999/ssrf.m3u8');
        self::assertFalse($ssrfRes->succeeded());
        self::assertSame('Input file not readable', $ssrfRes->error);

        $ffprobeRes = VjsProcessRunner::probeWithFfprobe($fakeFfprobe, $videoFile);
        self::assertTrue($ffprobeRes->succeeded());
        self::assertSame('{"streams":[]}', $ffprobeRes->stdout);

        $miRes = VjsProcessRunner::probeWithMediaInfo($fakeMi, $videoFile);
        self::assertTrue($miRes->succeeded());
        self::assertSame('<MediaInfo/>', $miRes->stdout);
        self::assertStringContainsString('warn', $miRes->stderr);

        $exifRes = VjsProcessRunner::probeWithExifTool($fakeExif, $videoFile);
        self::assertTrue($exifRes->succeeded());
        self::assertSame('[{"Duration":10}]', $exifRes->stdout);

        // Disallowed output format rejected
        $badFmt = VjsProcessRunner::extractFrameWithFfmpeg($fakeFfmpeg, $videoFile, $this->tmpDir . '/p.php', 1.0, 'php');
        self::assertFalse($badFmt->succeeded());
        self::assertStringContainsString('Disallowed', (string) $badFmt->error);

        // Symlink overwrite refused (SEC-EXEC-010)
        $target = $this->tmpDir . '/victim.txt';
        file_put_contents($target, 'keep');
        $symlinkOut = $this->tmpDir . '/poster.jpg';
        symlink($target, $symlinkOut);
        $symRes = VjsProcessRunner::extractFrameWithFfmpeg($fakeFfmpeg, $videoFile, $symlinkOut, 1.0, 'jpg');
        self::assertFalse($symRes->succeeded());
        self::assertStringContainsString('symlink', strtolower((string) $symRes->error));

        // Valid extract invokes ffmpeg with -protocol_whitelist file
        $okOut = $this->tmpDir . '/ok.jpg';
        $okRes = VjsProcessRunner::extractFrameWithFfmpeg($fakeFfmpeg, $videoFile, $okOut, 2.5, 'jpg', 160);
        self::assertTrue($okRes->succeeded());
        self::assertStringContainsString('-protocol_whitelist file', $okRes->stdout);
        self::assertStringContainsString($okOut, $okRes->stdout);
    }

    public function testDiscoverToolsReportsWorkingBinariesAndNullsBrokenOnes(): void
    {
        $okFfmpeg = $this->createFakeExecutable('ffmpeg', 'echo "ffmpeg 6.1"; exit 0');
        $okFfprobe = $this->createFakeExecutable('ffprobe', 'echo "ffprobe 6.1"; exit 0');
        $this->createFakeExecutable('mediainfo', 'exit 1');

        $discovery = VjsProcessRunner::discoverTools([
            'ffmpeg_dir'        => $this->tmpDir,
            'vjs_mediainfo_dir' => $this->tmpDir,
            'vjs_exiftool_dir'  => $this->tmpDir,
        ]);

        self::assertSame(realpath($okFfmpeg), $discovery['binaries']['ffmpeg']);
        self::assertSame(realpath($okFfprobe), $discovery['binaries']['ffprobe']);
        self::assertNull($discovery['binaries']['mediainfo']);
        self::assertNull($discovery['binaries']['exiftool']);
        self::assertSame([], $discovery['warnings']);
    }
}
