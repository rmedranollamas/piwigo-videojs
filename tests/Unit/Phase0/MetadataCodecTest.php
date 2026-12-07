<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase0;

use PHPUnit\Framework\TestCase;
use SimpleXMLElement;
use stdClass;
use VjsMetadataCodec;

final class MetadataCodecTest extends TestCase
{
    public function testEncodeAndDecodeJsonRoundTripWithUtf8EmojiAndSlashes(): void
    {
        $payload = [
            'Title'           => 'Vacation 🎬🔥',
            'Path'            => 'galleries/2026/clip.mp4',
            'DurationSeconds' => 12.5,
            'width'           => 1920,
            'height'          => 1080,
            'Nested'          => ['codec' => 'h264', 'hdr' => true],
        ];

        $encoded = VjsMetadataCodec::encode($payload);

        self::assertStringContainsString('Vacation 🎬🔥', $encoded);
        self::assertStringContainsString('galleries/2026/clip.mp4', $encoded);
        self::assertSame($payload, VjsMetadataCodec::decode($encoded));
    }

    public function testEncodeConvertsSimpleXmlElementCleanlyAndStripsArbitraryObjects(): void
    {
        $xml = new SimpleXMLElement(
            '<track><Title>Sunset 🌅</Title><Codec>avc1</Codec><Nested><BitRate>5000</BitRate></Nested></track>'
        );
        $gadget = new stdClass();
        $gadget->cmd = 'id';

        $encoded = VjsMetadataCodec::encode([
            'Title'  => $xml->Title,
            'Codec'  => $xml->Codec,
            'Nested' => $xml->Nested,
            'Unsafe' => $gadget,
            'BadNum' => NAN,
        ]);

        $decoded = VjsMetadataCodec::decode($encoded);
        self::assertSame('Sunset 🌅', $decoded['Title']);
        self::assertSame('avc1', $decoded['Codec']);
        self::assertSame(['BitRate' => '5000'], $decoded['Nested']);
        self::assertArrayNotHasKey('Unsafe', $decoded);
        self::assertNull($decoded['BadNum']);
    }

    public function testDecodeSupportsLegacySerializedArraysDuringMigration(): void
    {
        $legacy = serialize([
            'width'      => 1280,
            'height'     => 720,
            'VideoCodec' => 'h264',
            'plugins'    => ['watermark' => true],
        ]);

        self::assertSame(
            [
                'width'      => 1280,
                'height'     => 720,
                'VideoCodec' => 'h264',
                'plugins'    => ['watermark' => true],
            ],
            VjsMetadataCodec::decode($legacy)
        );
    }

    public function testDecodeBlocksPhpObjectInjectionAndIncompleteClass(): void
    {
        // Top-level stdClass and arbitrary gadget class payloads
        self::assertSame([], VjsMetadataCodec::decode('O:8:"stdClass":1:{s:3:"cmd";s:2:"id";}'));
        self::assertSame([], VjsMetadataCodec::decode('O:18:"NonExistentGadgetX":1:{s:1:"a";s:2:"id";}'));

        // Nested PHP object inside serialized array must be stripped completely
        $nestedOnlyObj = 'a:1:{s:4:"evil";O:8:"stdClass":1:{s:3:"cmd";s:2:"id";}}';
        self::assertSame([], VjsMetadataCodec::decode($nestedOnlyObj));

        $mixed = 'a:2:{s:5:"Title";s:4:"Safe";s:4:"evil";O:8:"stdClass":1:{s:3:"cmd";s:2:"id";}}';
        $decoded = VjsMetadataCodec::decode($mixed);
        self::assertSame(['Title' => 'Safe'], $decoded);
        self::assertArrayNotHasKey('evil', $decoded);
    }

    public function testDecodeHandlesTruncatedMalformedAndNonStringInputsWithoutTypeError(): void
    {
        self::assertSame([], VjsMetadataCodec::decode('a:2:{s:5:"Title";s:100:"Truncated at 64KB'));
        self::assertSame([], VjsMetadataCodec::decode('{invalid json'));
        self::assertSame([], VjsMetadataCodec::decode('[1, 2, '));
        self::assertSame([], VjsMetadataCodec::decode(null));
        self::assertSame([], VjsMetadataCodec::decode(false));
        self::assertSame([], VjsMetadataCodec::decode(12345));
        self::assertSame([], VjsMetadataCodec::decode(''));
        self::assertSame([], VjsMetadataCodec::decode('   '));
    }

    public function testDecodeSanitizesInMemoryArrays(): void
    {
        $obj = new stdClass();
        $xml = new SimpleXMLElement('<root><Val>hello</Val></root>');
        $decoded = VjsMetadataCodec::decode([
            'ok'   => 'yes',
            'xml'  => $xml->Val,
            'evil' => $obj,
        ]);

        self::assertSame(['ok' => 'yes', 'xml' => 'hello'], $decoded);
    }

    public function testDecodeConfigMergesDefaultsAndNestedArraysSafely(): void
    {
        $defaults = [
            'skin'     => 'vjs-default-skin',
            'player'   => 'html5-player.tpl',
            'controls' => true,
            'plugins'  => [
                'zoomrotate' => false,
                'thumbnails' => false,
                'watermark'  => false,
            ],
        ];

        // Null / corrupt falls back to defaults
        self::assertSame($defaults, VjsMetadataCodec::decodeConfig(null, $defaults));
        self::assertSame($defaults, VjsMetadataCodec::decodeConfig('O:8:"stdClass":0:{}', $defaults));

        // Legacy serialized partial config merges cleanly with nested defaults
        $stored = serialize([
            'player'  => 'vjs-7-player.tpl',
            'plugins' => ['watermark' => true],
        ]);
        $merged = VjsMetadataCodec::decodeConfig($stored, $defaults);

        self::assertSame('vjs-default-skin', $merged['skin']);
        self::assertSame('vjs-7-player.tpl', $merged['player']);
        self::assertTrue($merged['controls']);
        self::assertSame(
            ['zoomrotate' => false, 'thumbnails' => false, 'watermark' => true],
            $merged['plugins']
        );

        // One-argument call without defaults
        $json = VjsMetadataCodec::encode(['player' => 'vjs-7-player.tpl']);
        self::assertSame(['player' => 'vjs-7-player.tpl'], VjsMetadataCodec::decodeConfig($json));
    }
}
