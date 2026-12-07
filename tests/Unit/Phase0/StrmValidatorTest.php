<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase0;

use PHPUnit\Framework\TestCase;
use VjsStrmValidator;

final class StrmValidatorTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/vjs_strm_test_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            $files = scandir($this->tmpDir);
            if (is_array($files)) {
                foreach ($files as $f) {
                    if ($f !== '.' && $f !== '..') {
                        @unlink($this->tmpDir . DIRECTORY_SEPARATOR . $f);
                    }
                }
            }
            @rmdir($this->tmpDir);
        }
    }

    public function testValidateUrlAcceptsCleanHttpAndHttpsStreamUrls(): void
    {
        $https = 'https://stream.example.org/live/playlist.m3u8?token=abc123&hd=1';
        $http = 'http://media.example.com:8080/video/master.mpd';

        self::assertSame($https, VjsStrmValidator::validateUrl($https));
        self::assertSame($http, VjsStrmValidator::validateUrl($http));
    }

    public function testValidateUrlRejectsDangerousSchemesXssBreakoutAndControlChars(): void
    {
        $maliciousUrls = [
            'javascript:alert(document.domain)',
            'JAVASCRIPT:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            'file:///etc/passwd',
            'vbscript:msgbox(1)',
            'ftp://example.com/movie.mp4',
            'https://cdn.example/v.m3u8"><script>alert(1)</script>',
            "https://cdn.example/v.m3u8' onclick='alert(1)",
            "https://cdn.example/v.m3u8\r\nX-Injected: 1",
            "https://cdn.example/v.m3u8\nSet-Cookie: pwn=1",
            "https://cdn.example/v.m3u8\0.mp4",
            'https://cdn.example/v.m3u8`id`',
            'https://cdn.example/v.m3u8\\evil',
            'https://cdn.example/v.m3u8 <svg>',
            'https://cdn.example/' . str_repeat('a', 2100),
            '',
        ];

        foreach ($maliciousUrls as $url) {
            self::assertNull(VjsStrmValidator::validateUrl($url), "URL must be rejected: {$url}");
        }
    }

    public function testValidateUrlBlocksPrivateAndLoopbackIpsByDefault(): void
    {
        $privateUrls = [
            'http://127.0.0.1:8080/internal',
            'http://169.254.169.254/latest/meta-data/',
            'http://10.0.0.5/stream.m3u8',
            'http://192.168.1.10/stream.m3u8',
            'http://172.16.0.1/stream.m3u8',
            'http://localhost/stream.m3u8',
            'http://nas.local/stream.m3u8',
            'http://service.internal/stream.m3u8',
            'http://[::1]/stream.m3u8',
            'http://2130706433/stream.m3u8',
        ];

        foreach ($privateUrls as $url) {
            self::assertNull(VjsStrmValidator::validateUrl($url), "Private/loopback URL must be blocked: {$url}");
        }

        // Explicitly opting out of private IP blocking permits LAN streams
        self::assertSame(
            'http://192.168.1.10/stream.m3u8',
            VjsStrmValidator::validateUrl('http://192.168.1.10/stream.m3u8', false)
        );
    }

    public function testReadStrmFileReadsCaseInsensitiveStrmAndStripsTrailingLineEndings(): void
    {
        $lower = $this->tmpDir . '/channel.strm';
        file_put_contents($lower, "https://stream.example.org/hls/index.m3u8\r\n# ignored second line\n");

        $upper = $this->tmpDir . '/UPPER.STRM';
        file_put_contents($upper, "https://stream.example.org/dash/manifest.mpd\n");

        self::assertSame(
            'https://stream.example.org/hls/index.m3u8',
            VjsStrmValidator::readStrmFile($lower)
        );
        self::assertSame(
            'https://stream.example.org/dash/manifest.mpd',
            VjsStrmValidator::readStreamUrl($upper)
        );
    }

    public function testReadStrmFileRejectsMissingRemoteTraversalNonStrmAndMaliciousContentWithoutDie(): void
    {
        // Missing file returns null (never calls die())
        self::assertNull(VjsStrmValidator::readStrmFile($this->tmpDir . '/missing.strm'));

        // Remote URL path rejected (blocks server-side fopen SSRF)
        self::assertNull(VjsStrmValidator::readStrmFile('https://evil.example/a.strm'));
        self::assertNull(VjsStrmValidator::readStrmFile('http://127.0.0.1/a.strm'));

        // Path traversal rejected
        self::assertNull(VjsStrmValidator::readStrmFile($this->tmpDir . '/../escape.strm'));

        // Non-strm extension rejected
        $mp4 = $this->tmpDir . '/not_strm.mp4';
        file_put_contents($mp4, "https://stream.example.org/hls/index.m3u8\n");
        self::assertNull(VjsStrmValidator::readStrmFile($mp4));

        // Malicious content inside .strm rejected
        $xssStrm = $this->tmpDir . '/xss.strm';
        file_put_contents($xssStrm, "https://x.test/a.m3u8\"><script>alert(1)</script>\n");
        self::assertNull(VjsStrmValidator::readStrmFile($xssStrm));

        $jsStrm = $this->tmpDir . '/js.strm';
        file_put_contents($jsStrm, "javascript:alert(1)\n");
        self::assertNull(VjsStrmValidator::readStrmFile($jsStrm));

        // Oversized line (> 2048 bytes) rejected
        $longStrm = $this->tmpDir . '/long.strm';
        file_put_contents($longStrm, 'https://stream.example.org/' . str_repeat('x', 2050) . "\n");
        self::assertNull(VjsStrmValidator::readStrmFile($longStrm));

        // Allowed root enforcement when provided
        $validStrm = $this->tmpDir . '/ok.strm';
        file_put_contents($validStrm, "https://stream.example.org/ok.m3u8\n");
        self::assertSame('https://stream.example.org/ok.m3u8', VjsStrmValidator::readStrmFile($validStrm, true, $this->tmpDir));
        self::assertNull(VjsStrmValidator::readStrmFile($validStrm, true, '/var/empty'));
    }
}
