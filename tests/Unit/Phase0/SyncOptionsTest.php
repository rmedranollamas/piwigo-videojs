<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase0;

use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use VjsSyncOptions;

final class SyncOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        PiwigoTestStubs::reset();
    }

    public function testDefaultValuesAreSafeDryRunDefaults(): void
    {
        $opts = new VjsSyncOptions();

        self::assertTrue($opts->metadata);
        self::assertTrue($opts->representative);
        self::assertTrue($opts->poster);
        self::assertSame(4.0, $opts->postersec);
        self::assertSame('jpg', $opts->output);
        self::assertFalse($opts->posteroverlay);
        self::assertFalse($opts->posteroverwrite);
        self::assertFalse($opts->thumb);
        self::assertSame(5, $opts->thumbsec);
        self::assertSame('120x68', $opts->thumbsize);
        self::assertSame(120, $opts->thumbWidth);
        self::assertSame(68, $opts->thumbHeight);
        self::assertFalse($opts->thumboverwrite);
        self::assertTrue($opts->simulate);
        self::assertSame(0, $opts->catId);
        self::assertTrue($opts->subcatsIncluded);
    }

    public function testFromPostRejectsCommandInjectionAndDosPayloadsWithAddslashes(): void
    {
        $base = new VjsSyncOptions();
        $maliciousPost = [
            // Simulate Piwigo include/common.inc.php recursive addslashes()
            'postersec' => addslashes('0; touch /tmp/pwned'),
            'output'    => addslashes('jpg" $(id) "'),
            'thumbsec'  => addslashes('-5'),
            'thumbsize' => addslashes("120'$(id)'x68"),
            'cat_id'    => addslashes('1 OR 1=1'),
            'poster'    => '1',
            'thumb'     => '1',
        ];

        $res = VjsSyncOptions::fromPost($maliciousPost, $base);
        $opts = $res['options'];

        self::assertSame(4.0, $opts->postersec);
        self::assertSame('jpg', $opts->output);
        self::assertSame(5, $opts->thumbsec);
        self::assertSame('120x68', $opts->thumbsize);
        self::assertSame(120, $opts->thumbWidth);
        self::assertSame(68, $opts->thumbHeight);
        self::assertSame(0, $opts->catId);
        self::assertNotEmpty($res['warnings']);
    }

    public function testFromPostRejectsOutOfRangePostersecAndInvalidExtensions(): void
    {
        $base = new VjsSyncOptions();

        foreach (['0$(touch /tmp/pwn)', '.1; id', '-1', '86401', '999999'] as $badSec) {
            $res = VjsSyncOptions::fromPost(['postersec' => addslashes($badSec)], $base);
            self::assertSame(4.0, $res['options']->postersec, "Payload {$badSec} must fall back to 4.0");
            self::assertNotEmpty($res['warnings']);
        }

        foreach (['php', '../shell.php', 'gif', 'jpg;id'] as $badOut) {
            $res = VjsSyncOptions::fromPost(['output' => addslashes($badOut)], $base);
            self::assertSame('jpg', $res['options']->output, "Output {$badOut} must fall back to jpg");
            self::assertNotEmpty($res['warnings']);
        }

        // Fractional/zero/huge thumbsec payloads
        $frac = VjsSyncOptions::fromPost(['thumbsec' => '0.001'], $base);
        self::assertSame(5, $frac['options']->thumbsec);
        self::assertNotEmpty($frac['warnings']);

        $zero = VjsSyncOptions::fromPost(['thumbsec' => '0'], $base);
        self::assertSame(1, $zero['options']->thumbsec);

        $huge = VjsSyncOptions::fromPost(['thumbsec' => '9999'], $base);
        self::assertSame(600, $huge['options']->thumbsec);

        // Out-of-bounds thumbsize
        $tiny = VjsSyncOptions::fromPost(['thumbsize' => '16x16'], $base);
        self::assertSame('120x68', $tiny['options']->thumbsize);
        self::assertContains('SYNC_THUMBSIZE_ERROR', $tiny['warnings']);
    }

    public function testFromPostAcceptsValidZeroPostersecAndNormalizesCase(): void
    {
        $base = new VjsSyncOptions();
        $res = VjsSyncOptions::fromPost([
            'metadata'         => '1',
            'representative'   => '1',
            'poster'           => '1',
            'postersec'        => '0',
            'output'           => 'PNG',
            'thumb'            => '1',
            'thumbsec'         => '10',
            'thumbsize'        => '160X90',
            'cat_id'           => '42',
            'subcats_included' => '1',
        ], $base);

        $opts = $res['options'];
        self::assertSame(0.0, $opts->postersec, 'Zero postersec must be accepted (ARCH-MISSED-003)');
        self::assertSame('png', $opts->output);
        self::assertSame(10, $opts->thumbsec);
        self::assertSame('160x90', $opts->thumbsize);
        self::assertSame(160, $opts->thumbWidth);
        self::assertSame(90, $opts->thumbHeight);
        self::assertSame(42, $opts->catId);
        self::assertTrue($opts->subcatsIncluded);
        self::assertFalse($opts->simulate);
        self::assertSame([], $res['warnings']);
    }

    public function testFromPostSupportsPrefixAndForceNoSimulate(): void
    {
        $base = new VjsSyncOptions();
        $res = VjsSyncOptions::fromPost([
            'vjs_metadata'  => '1',
            'vjs_poster'    => '1',
            'vjs_postersec' => '2.5',
            'vjs_output'    => 'png',
            'vjs_thumb'     => '1',
            'vjs_thumbsec'  => '15',
            'vjs_thumbsize' => '320x180',
            'vjs_simulate'  => '1',
        ], $base, 'vjs_', true);

        $opts = $res['options'];
        self::assertFalse($opts->simulate, 'forceNoSimulate must override posted simulate flag');
        self::assertFalse($opts->subcatsIncluded);
        self::assertSame(2.5, $opts->postersec);
        self::assertSame('png', $opts->output);
        self::assertTrue($opts->thumb);
        self::assertSame(15, $opts->thumbsec);
        self::assertSame('320x180', $opts->thumbsize);
        self::assertSame(320, $opts->thumbWidth);
        self::assertSame(180, $opts->thumbHeight);
    }

    public function testFromConfigHydratesArrayLegacySerializedAndSanitizesBadValues(): void
    {
        $fromArray = VjsSyncOptions::fromConfig([
            'ffmpeg'          => '/bin/sh',
            'postersec'       => -5,
            'output'          => 'php',
            'thumbsec'        => -10,
            'thumbsize'       => 'evil',
            'simulate'        => false,
            'cat_id'          => 7,
            'posteroverwrite' => true,
        ]);
        self::assertSame(0.0, $fromArray->postersec);
        self::assertSame('jpg', $fromArray->output);
        self::assertSame(1, $fromArray->thumbsec);
        self::assertSame('120x68', $fromArray->thumbsize);
        self::assertFalse($fromArray->simulate);
        self::assertSame(7, $fromArray->catId);
        self::assertTrue($fromArray->posteroverwrite);

        $legacyString = serialize(['postersec' => 12.5, 'output' => 'png', 'thumbsec' => 8, 'thumbsize' => '200x100']);
        $fromLegacy = VjsSyncOptions::fromConfig($legacyString);
        self::assertSame(12.5, $fromLegacy->postersec);
        self::assertSame('png', $fromLegacy->output);
        self::assertSame(8, $fromLegacy->thumbsec);
        self::assertSame('200x100', $fromLegacy->thumbsize);

        $fromInvalid = VjsSyncOptions::fromConfig('O:8:"stdClass":0:{}');
        self::assertSame(4.0, $fromInvalid->postersec);
        self::assertSame('jpg', $fromInvalid->output);
    }

    public function testToPersistedArrayForcesSimulateTrueAndToRuntimeArrayPreservesSimulate(): void
    {
        $opts = new VjsSyncOptions(
            postersec: 3.5,
            output: 'png',
            thumb: true,
            thumbsec: 12,
            thumbsize: '240x135',
            thumbWidth: 240,
            thumbHeight: 135,
            simulate: false,
            catId: 9,
            subcatsIncluded: false,
        );

        $persisted = $opts->toPersistedArray();
        self::assertTrue($persisted['simulate'], 'Persisted sync config must always default to dry-run');
        self::assertSame(3.5, $persisted['postersec']);
        self::assertSame('png', $persisted['output']);
        self::assertSame(9, $persisted['cat_id']);
        self::assertFalse($persisted['subcats_included']);
        self::assertArrayNotHasKey('ffmpeg', $persisted);
        self::assertArrayNotHasKey('ffprobe', $persisted);
        self::assertArrayNotHasKey('mediainfo', $persisted);
        self::assertArrayNotHasKey('exiftool', $persisted);

        $runtime = $opts->toRuntimeArray();
        self::assertFalse($runtime['simulate'], 'Runtime array must preserve live simulate=false');
        self::assertSame($persisted['postersec'], $runtime['postersec']);
        self::assertSame($persisted['thumbsize'], $runtime['thumbsize']);
    }
}
