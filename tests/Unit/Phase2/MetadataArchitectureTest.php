<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase2;

use PHPUnit\Framework\TestCase;
use PiwigoVideoJs\Metadata\CompositeMetadataExtractor;
use PiwigoVideoJs\Metadata\ExiftoolExtractor;
use PiwigoVideoJs\Metadata\FfprobeExtractor;
use PiwigoVideoJs\Metadata\MediainfoExtractor;
use PiwigoVideoJs\Metadata\MetadataExtractorInterface;
use PiwigoVideoJs\Metadata\MetadataFormatter;
use PiwigoVideoJs\Metadata\VideoMetadata;
use RuntimeException;
use SimpleXMLElement;

final class MetadataArchitectureTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir() . '/vjs_p2_meta_' . bin2hex(random_bytes(6));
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

    public function testThreeWayExtractorParityProducesIdenticalCanonicalVideoMetadata(): void
    {
        $ffprobeJson = json_encode([
            'format' => [
                'size' => '20480',
                'duration' => '15.000',
                'bit_rate' => '1200000',
                'tags' => [
                    'creation_time' => '2022-05-01T14:23:10.000000Z',
                    'location' => '+00.0000+000.0000+012.5CRSWGS_84/',
                    'author' => 'Jane Doe',
                    'title' => 'Equator Clip',
                    'description' => 'Sunny panorama',
                    'keywords' => 'ocean; sunset, Ocean',
                ],
            ],
            'streams' => [
                [
                    'codec_type' => 'video',
                    'codec_name' => 'h264',
                    'codec_tag_string' => 'avc1',
                    'width' => 1920,
                    'height' => 1080,
                    'avg_frame_rate' => '30000/1001',
                    'color_transfer' => 'smpte2084',
                    'side_data_list' => [
                        ['side_data_type' => 'Display Matrix', 'rotation' => -90],
                    ],
                ],
                [
                    'codec_type' => 'audio',
                    'codec_name' => 'aac',
                    'codec_tag_string' => 'mp4a',
                    'channels' => 2,
                    'sample_rate' => '48000',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $exiftoolJson = json_encode([[
            'FileSize' => 20480,
            'ImageWidth' => 1920,
            'ImageHeight' => 1080,
            'Rotation' => 90,
            'MediaCreateDate' => '2022:05:01 14:23:10',
            'GPSLatitude' => 0.0,
            'GPSLongitude' => 0.0,
            'GPSAltitude' => 12.5,
            'Duration' => ['Scale' => '1/600', 'Value' => 9000],
            'AvgBitrate' => 1200000,
            'Author' => 'Jane Doe',
            'Title' => 'Equator Clip',
            'Description' => 'Sunny panorama',
            'Keywords' => ['ocean', 'sunset', 'Ocean'],
            'VideoFrameRate' => 29.97,
            'CompressorID' => 'avc1',
            'AudioFormat' => 'mp4a',
            'AudioChannels' => 2,
            'AudioSampleRate' => 48000,
            'TransferCharacteristics' => 16,
        ]], JSON_THROW_ON_ERROR);

        $mediainfoXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<MediaInfo version="2.0">
  <media>
    <track type="General">
      <FileSize>20480</FileSize>
      <Duration>15.000</Duration>
      <OverallBitRate>1200000</OverallBitRate>
      <Recorded_Date>UTC 2022-05-01 14:23:10</Recorded_Date>
      <Author>Jane Doe</Author>
      <Title>Equator Clip</Title>
      <Description>Sunny panorama</Description>
      <Keywords>ocean; sunset, Ocean</Keywords>
      <extra>
        <xyz>+00.0000+000.0000+012.5/</xyz>
      </extra>
    </track>
    <track type="Video">
      <Width>1920</Width>
      <Height>1080</Height>
      <Rotation>90.000</Rotation>
      <FrameRate>29.970</FrameRate>
      <CodecID>avc1</CodecID>
      <transfer_characteristics>PQ</transfer_characteristics>
    </track>
    <track type="Audio">
      <CodecID>mp4a</CodecID>
      <Channels>2</Channels>
      <SamplingRate>48000</SamplingRate>
    </track>
  </media>
</MediaInfo>
XML;

        $results = [
            'ffprobe' => FfprobeExtractor::parseJson($ffprobeJson),
            'exiftool' => ExiftoolExtractor::parseJson($exiftoolJson),
            'mediainfo' => MediainfoExtractor::parseXml($mediainfoXml),
        ];

        foreach ($results as $tool => $meta) {
            self::assertFalse($meta->isEmpty(), "{$tool} metadata must not be empty");
            self::assertSame(20, $meta->filesizeKb, "{$tool} filesizeKb parity");
            self::assertSame(1920, $meta->width, "{$tool} width parity");
            self::assertSame(1080, $meta->height, "{$tool} height parity");
            self::assertSame(3, $meta->rotationCodeCcw, "{$tool} rotation CCW code parity");
            self::assertSame(15.0, $meta->durationSeconds, "{$tool} durationSeconds parity");
            self::assertSame('2022-05-01 14:23:10', $meta->dateCreationUtc, "{$tool} dateCreationUtc parity");
            self::assertSame(0.0, $meta->latitude, "{$tool} 0.0 latitude parity");
            self::assertSame(0.0, $meta->longitude, "{$tool} 0.0 longitude parity");
            self::assertSame('Jane Doe', $meta->author, "{$tool} author parity");
            self::assertSame('Equator Clip', $meta->title, "{$tool} title parity");
            self::assertSame('Sunny panorama', $meta->comment, "{$tool} comment parity");
            self::assertSame(['ocean', 'sunset'], $meta->tags, "{$tool} tags parity");
            self::assertSame('20.5 KB', $meta->extendedFields['FileSize'] ?? null, "{$tool} FileSize parity");
            self::assertSame('1.2 Mbit/s', $meta->extendedFields['AvgBitrate'] ?? null, "{$tool} AvgBitrate parity");
            self::assertSame('12.5 m', $meta->extendedFields['GPSAltitude'] ?? null, "{$tool} GPSAltitude parity");
            self::assertSame('29.97 fps', $meta->extendedFields['VideoFrameRate'] ?? null, "{$tool} VideoFrameRate parity");
            self::assertSame('avc1', $meta->extendedFields['VideoCodecID'] ?? null, "{$tool} VideoCodecID parity");
            self::assertSame('mp4a', $meta->extendedFields['AudioCodecID'] ?? null, "{$tool} AudioCodecID parity");
            self::assertSame('2', $meta->extendedFields['AudioChannels'] ?? null, "{$tool} AudioChannels parity");
            self::assertSame('48 kHz', $meta->extendedFields['AudioSampleRate'] ?? null, "{$tool} AudioSampleRate parity");
            self::assertSame('HDR10 (PQ)', $meta->extendedFields['HDR'] ?? null, "{$tool} HDR parity");

            $payload = $meta->toJsonPayload();
            self::assertSame('1920x1080', $payload['Resolution']);
            self::assertSame(15.0, $payload['DurationSeconds']);
            self::assertSame('00:00:15.000', $payload['Duration']);
            self::assertSame(3, $payload['rotation']);
            foreach ($payload as $k => $v) {
                self::assertTrue(is_scalar($v), "{$tool} JSON payload['{$k}'] must be strictly scalar");
            }
        }
    }

    public function testVideoMetadataMergeMissingFillsGapsWithoutClobberingPrimaryOrZeroValues(): void
    {
        $primary = new VideoMetadata(
            filesizeKb: 0,
            width: 1920,
            height: 1080,
            rotationCodeCcw: 0,
            durationSeconds: null,
            dateCreationUtc: null,
            latitude: 0.0,
            longitude: 0.0,
            author: '',
            title: 'Primary Title',
            comment: null,
            tags: ['Nature', 'HDR'],
            extendedFields: [
                'HDR' => 'HDR10 (PQ) + Dolby Vision',
                'VideoCodecID' => 'hvc1',
                'EmptyField' => '',
            ],
        );

        $fallback = new VideoMetadata(
            filesizeKb: 512,
            width: 640,
            height: 360,
            rotationCodeCcw: 2,
            durationSeconds: 42.5,
            dateCreationUtc: '2023-07-01 12:00:00',
            latitude: 48.8566,
            longitude: 2.3522,
            author: 'Fallback Author',
            title: 'Fallback Title',
            comment: 'Fallback Comment',
            tags: ['nature', 'Alps'],
            extendedFields: [
                'HDR' => 'HDR10 (PQ)',
                'VideoCodecID' => 'mp42',
                'Location' => 'Chamonix, France',
                'EmptyField' => 'FilledValue',
            ],
        );

        $merged = $primary->mergeMissing($fallback);

        // Primary 0 / 0.0 and non-empty fields MUST NOT be clobbered
        self::assertSame(0, $merged->filesizeKb, '0 filesizeKb must be preserved');
        self::assertSame(1920, $merged->width);
        self::assertSame(1080, $merged->height);
        self::assertSame(0, $merged->rotationCodeCcw, '0 rotation must be preserved');
        self::assertSame(0.0, $merged->latitude, '0.0 latitude must be preserved');
        self::assertSame(0.0, $merged->longitude, '0.0 longitude must be preserved');
        self::assertSame('Primary Title', $merged->title);
        self::assertSame('HDR10 (PQ) + Dolby Vision', $merged->extendedFields['HDR']);
        self::assertSame('hvc1', $merged->extendedFields['VideoCodecID']);

        // Missing or empty fields MUST be filled from fallback
        self::assertSame(42.5, $merged->durationSeconds);
        self::assertSame('2023-07-01 12:00:00', $merged->dateCreationUtc);
        self::assertSame('Fallback Author', $merged->author);
        self::assertSame('Fallback Comment', $merged->comment);
        self::assertSame('Chamonix, France', $merged->extendedFields['Location']);
        self::assertSame('FilledValue', $merged->extendedFields['EmptyField']);
        self::assertSame(['Nature', 'HDR', 'Alps'], $merged->tags);

        // Immutability: original value objects unchanged
        self::assertNull($primary->durationSeconds);
        self::assertArrayNotHasKey('Location', $primary->extendedFields);
    }

    public function testVideoMetadataIsEmptyAndLegacyRoundTripPreserveZeroAndScalars(): void
    {
        self::assertTrue((new VideoMetadata())->isEmpty());
        self::assertFalse((new VideoMetadata(rotationCodeCcw: 0))->isEmpty());
        self::assertFalse((new VideoMetadata(latitude: 0.0, longitude: 0.0))->isEmpty());
        self::assertFalse((new VideoMetadata(filesizeKb: 0))->isEmpty());
        self::assertFalse((new VideoMetadata(tags: ['clip']))->isEmpty());

        $original = new VideoMetadata(
            filesizeKb: 256,
            width: 3840,
            height: 2160,
            rotationCodeCcw: 0,
            durationSeconds: 12.345,
            dateCreationUtc: '2024-06-15 09:00:00',
            latitude: 0.0,
            longitude: 0.0,
            author: 'Alex',
            title: '4K Demo',
            comment: 'Zero GPS test',
            tags: ['demo', '4k'],
            extendedFields: [
                'VideoCodecID' => 'hvc1',
                'GPSAltitude' => '0 m',
            ],
        );

        $legacy = $original->toLegacyExifArray();
        self::assertSame(256, $legacy['filesize']);
        self::assertSame('3840', $legacy['width']);
        self::assertSame('2160', $legacy['height']);
        self::assertSame(0, $legacy['rotation']);
        self::assertSame(0.0, $legacy['latitude']);
        self::assertSame(0.0, $legacy['longitude']);
        self::assertSame(12.345, $legacy['DurationSeconds']);
        self::assertSame('00:00:12.345', $legacy['Duration']);
        self::assertSame('demo, 4k', $legacy['tags']);
        self::assertSame('hvc1', $legacy['VideoCodecID']);

        $rehydrated = VideoMetadata::fromLegacyExifArray($legacy);
        self::assertSame($original->filesizeKb, $rehydrated->filesizeKb);
        self::assertSame($original->width, $rehydrated->width);
        self::assertSame($original->height, $rehydrated->height);
        self::assertSame($original->rotationCodeCcw, $rehydrated->rotationCodeCcw);
        self::assertSame($original->durationSeconds, $rehydrated->durationSeconds);
        self::assertSame($original->dateCreationUtc, $rehydrated->dateCreationUtc);
        self::assertSame($original->latitude, $rehydrated->latitude);
        self::assertSame($original->longitude, $rehydrated->longitude);
        self::assertSame($original->author, $rehydrated->author);
        self::assertSame($original->title, $rehydrated->title);
        self::assertSame($original->comment, $rehydrated->comment);
        self::assertSame($original->tags, $rehydrated->tags);
        self::assertSame($original->extendedFields, $rehydrated->extendedFields);

        // Round-trip from JSON payload also strips derived Resolution from extendedFields cleanly
        $fromJson = VideoMetadata::fromLegacyExifArray($original->toJsonPayload());
        self::assertSame(3840, $fromJson->width);
        self::assertSame(2160, $fromJson->height);
        self::assertArrayNotHasKey('Resolution', $fromJson->extendedFields);
    }

    public function testToPiwigoColumnsEnforcesStrictModeTruncationXssStrippingAndZeroPreservation(): void
    {
        $meta = new VideoMetadata(
            filesizeKb: 10,
            width: 1920,
            height: 1080,
            rotationCodeCcw: 0,
            durationSeconds: 5.0,
            dateCreationUtc: '2024-01-15 08:30:00',
            latitude: -0.0,
            longitude: 0.0,
            author: '<script>alert(1)</script>' . str_repeat('é', 300),
            title: '<b>' . str_repeat('日', 300) . '</b>',
            comment: '<img src=x onerror=alert(1)>Clean comment',
            extendedFields: [
                'Artist' => '<b>Tagged Artist</b>',
                'error' => 'must never leak into JSON payload',
                'warning' => 'must never leak into JSON payload',
            ],
        );

        // Default strict mode ($allowHtml = false)
        $cols = $meta->toPiwigoColumns(false);
        self::assertSame(10, $cols['filesize']);
        self::assertSame(1920, $cols['width']);
        self::assertSame(1080, $cols['height']);
        self::assertSame(0, $cols['rotation']);
        self::assertSame(0.0, $cols['latitude']);
        self::assertSame(0.0, $cols['longitude']);
        self::assertSame('2024-01-15 08:30:00', $cols['date_creation']);
        self::assertStringNotContainsString('<script>', (string) $cols['author']);
        self::assertStringNotContainsString('<b>', (string) $cols['name']);
        self::assertSame('Clean comment', $cols['comment']);
        self::assertSame(255, mb_strlen((string) $cols['author'], 'UTF-8'));
        self::assertSame(255, mb_strlen((string) $cols['name'], 'UTF-8'));
        self::assertSame(str_repeat('日', 255), $cols['name']);

        // Allow HTML mode still enforces 255-char UTF-8 truncation
        $htmlCols = $meta->toPiwigoColumns(true);
        self::assertStringStartsWith('<script>', (string) $htmlCols['author']);
        self::assertStringStartsWith('<b>', (string) $htmlCols['name']);
        self::assertSame(255, mb_strlen((string) $htmlCols['author'], 'UTF-8'));
        self::assertSame(255, mb_strlen((string) $htmlCols['name'], 'UTF-8'));
        self::assertSame('<img src=x onerror=alert(1)>Clean comment', $htmlCols['comment']);

        // JSON payload sanitizes HTML when allowHtml=false and filters internal error/warning keys
        $jsonPayload = $meta->toJsonPayload(false);
        self::assertSame('Tagged Artist', $jsonPayload['Artist']);
        self::assertArrayNotHasKey('error', $jsonPayload);
        self::assertArrayNotHasKey('warning', $jsonPayload);
        self::assertSame('1920x1080', $jsonPayload['Resolution']);

        // Non-positive dimensions & empty-after-strip HTML tags are omitted
        $edge = new VideoMetadata(width: 0, height: -5, author: '<b>   </b>');
        $edgeCols = $edge->toPiwigoColumns(false);
        self::assertArrayNotHasKey('width', $edgeCols);
        self::assertArrayNotHasKey('height', $edgeCols);
        self::assertArrayNotHasKey('author', $edgeCols);
    }

    public function testCompositeMetadataExtractorPriorityOrderAndFaultIsolation(): void
    {
        $primary = new class implements MetadataExtractorInterface {
            public function getName(): string { return 'ffprobe'; }
            public function isAvailable(): bool { return true; }
            public function extract(string $localVideoPath): VideoMetadata
            {
                return new VideoMetadata(
                    width: 1920,
                    height: 1080,
                    rotationCodeCcw: 3,
                    durationSeconds: 10.0,
                    extendedFields: [
                        'VideoCodecID' => 'hvc1',
                        'HDR' => 'HDR10 (PQ) + Dolby Vision',
                    ],
                );
            }
        };

        $failingMiddle = new class implements MetadataExtractorInterface {
            public function getName(): string { return 'exiftool'; }
            public function isAvailable(): bool { return true; }
            public function extract(string $localVideoPath): VideoMetadata
            {
                throw new RuntimeException('ExifTool process exited with code 1');
            }
        };

        $unavailable = new class implements MetadataExtractorInterface {
            public function getName(): string { return 'disabled'; }
            public function isAvailable(): bool { return false; }
            public function extract(string $localVideoPath): VideoMetadata
            {
                throw new RuntimeException('Must never be invoked when unavailable');
            }
        };

        $tertiary = new class implements MetadataExtractorInterface {
            public function getName(): string { return 'mediainfo'; }
            public function isAvailable(): bool { return true; }
            public function extract(string $localVideoPath): VideoMetadata
            {
                return new VideoMetadata(
                    width: 1280,
                    rotationCodeCcw: 0,
                    extendedFields: [
                        'VideoCodecID' => 'avc1',
                        'HDR' => 'HDR10 (PQ)',
                        'Chapters' => '4',
                    ],
                );
            }
        };

        $composite = new CompositeMetadataExtractor([$primary, $failingMiddle, $unavailable, $tertiary]);
        self::assertSame('composite', $composite->getName());
        self::assertTrue($composite->isAvailable());

        // 1. Fault isolation: failing middle tool does NOT discard primary or prevent tertiary gap-filling
        $diag = $composite->extractWithDiagnostics('/tmp/video.mp4');
        self::assertSame(['ffprobe', 'mediainfo'], $diag['usedTools']);
        self::assertCount(1, $diag['errors']);
        self::assertStringContainsString('exiftool', $diag['errors'][0]);
        self::assertCount(1, $diag['warnings']);
        self::assertStringContainsString('exiftool', $diag['warnings'][0]);

        $meta = $diag['metadata'];
        self::assertSame(1920, $meta->width);
        self::assertSame(3, $meta->rotationCodeCcw, 'Primary rotation must not be overwritten by tertiary');
        self::assertSame('hvc1', $meta->extendedFields['VideoCodecID'], 'Primary VideoCodecID must win');
        self::assertSame('HDR10 (PQ) + Dolby Vision', $meta->extendedFields['HDR'], 'Primary HDR must win');
        self::assertSame('4', $meta->extendedFields['Chapters'], 'Tertiary must fill missing Chapters');

        // extract() succeeds without throwing when partial valid metadata exists
        $direct = $composite->extract('/tmp/video.mp4');
        self::assertSame('hvc1', $direct->extendedFields['VideoCodecID']);
        self::assertSame('4', $direct->extendedFields['Chapters']);

        // 2. All available extractors fail -> extractWithDiagnostics returns empty + errors; extract() throws RuntimeException
        $allFail = new CompositeMetadataExtractor([$failingMiddle]);
        $failDiag = $allFail->extractWithDiagnostics('/tmp/video.mp4');
        self::assertTrue($failDiag['metadata']->isEmpty());
        self::assertSame([], $failDiag['usedTools']);
        self::assertCount(1, $failDiag['errors']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exiftool');
        $allFail->extract('/tmp/video.mp4');
    }

    public function testCompositeFromBinariesEndToEndEnforcesFfprobeExiftoolMediainfoOrder(): void
    {
        $binDir = $this->tmpDir . '/bins';
        $videoFile = $this->tmpDir . '/sample.mp4';
        file_put_contents($videoFile, 'dummy-video-bytes');

        $ffprobeJson = json_encode([
            'format' => ['size' => '10240', 'duration' => '20.0'],
            'streams' => [[
                'codec_type' => 'video',
                'codec_name' => 'hevc',
                'codec_tag_string' => 'hvc1',
                'width' => 1920,
                'height' => 1080,
                'color_transfer' => 'smpte2084',
                'side_data_list' => [
                    ['side_data_type' => 'DOVI configuration record'],
                    ['side_data_type' => 'Display Matrix', 'rotation' => -90],
                ],
            ]],
        ], JSON_THROW_ON_ERROR);

        $exiftoolJson = json_encode([[
            'ImageWidth' => 640,
            'Rotation' => 0,
            'CompressorID' => 'avc1',
            'LocationShown' => [['City' => 'Tokyo', 'CountryName' => 'Japan']],
            'FileType' => 'MP4',
        ]], JSON_THROW_ON_ERROR);

        $ffBin = $this->createFakeExecutable($binDir, 'ffprobe', "printf '%s' " . escapeshellarg($ffprobeJson));
        $exBin = $this->createFakeExecutable($binDir, 'exiftool', "printf '%s' " . escapeshellarg($exiftoolJson));
        $miBin = $this->createFakeExecutable($binDir, 'mediainfo', 'echo "broken"; exit 1');

        $composite = CompositeMetadataExtractor::fromBinaries([
            'ffprobe' => $ffBin,
            'exiftool' => $exBin,
            'mediainfo' => $miBin,
        ]);

        self::assertSame(
            ['ffprobe', 'exiftool', 'mediainfo'],
            array_map(static fn(MetadataExtractorInterface $e): string => $e->getName(), $composite->getExtractors())
        );

        $diag = $composite->extractWithDiagnostics($videoFile);
        self::assertSame(['ffprobe', 'exiftool'], $diag['usedTools']);
        self::assertCount(1, $diag['warnings']);
        self::assertStringContainsString('mediainfo', $diag['warnings'][0]);
        self::assertCount(1, $diag['errors']);
        self::assertStringContainsString('mediainfo', $diag['errors'][0]);

        $meta = $diag['metadata'];
        // Primary ffprobe wins on overlapping fields
        self::assertSame(1920, $meta->width);
        self::assertSame(3, $meta->rotationCodeCcw);
        self::assertSame('hvc1', $meta->extendedFields['VideoCodecID']);
        self::assertSame('HDR10 (PQ) + Dolby Vision', $meta->extendedFields['HDR']);
        // Secondary exiftool fills missing fields
        self::assertSame('Tokyo, Japan', $meta->extendedFields['Location']);
        self::assertSame('MP4', $meta->extendedFields['FileType']);

        // MediaInfo v0.1 non-fatal warning propagates through CompositeMetadataExtractor
        $miV01Bin = $this->createFakeExecutable(
            $binDir,
            'mediainfo',
            "printf '%s' '<Mediainfo version=\"0.1\"><File><track type=\"General\"><Format>MP4</Format></track></File></Mediainfo>'"
        );
        $miOnly = CompositeMetadataExtractor::fromBinaries(['mediainfo' => $miV01Bin]);
        $miDiag = $miOnly->extractWithDiagnostics($videoFile);
        self::assertSame(['mediainfo'], $miDiag['usedTools']);
        self::assertSame([], $miDiag['errors']);
        self::assertNotEmpty($miDiag['warnings']);
        self::assertSame('MP4', $miDiag['metadata']->extendedFields['FileType']);

        // Empty composite with no available binaries returns empty metadata cleanly
        $emptyComposite = CompositeMetadataExtractor::fromBinaries([]);
        self::assertFalse($emptyComposite->isAvailable());
        self::assertTrue($emptyComposite->extract($videoFile)->isEmpty());
    }

    public function testMetadataFormatterPureStaticMethodsCoverAllEdgeCases(): void
    {
        self::assertSame('00:00:00.000', MetadataFormatter::formatDuration(0));
        self::assertSame('00:00:00.000', MetadataFormatter::formatDuration(-5));
        self::assertSame('01:02:03.500', MetadataFormatter::formatDuration(3723.5));
        self::assertSame('1 MB', MetadataFormatter::formatBytes(999950));
        self::assertSame('1 Mbit/s', MetadataFormatter::formatBitRate(999950));
        self::assertSame('2.5 km', MetadataFormatter::formatScaledUnit(2500.0, ['m', 'km'], 1));

        self::assertEqualsWithDelta(29.97, MetadataFormatter::parseRational('30000/1001'), 0.001);
        self::assertNull(MetadataFormatter::parseRational('30/0'));
        self::assertSame(15.0, MetadataFormatter::extractDurationSeconds(['Scale' => '1/600', 'Value' => 9000]));
        self::assertSame(150.0, MetadataFormatter::extractDurationSeconds('02:30'));
        self::assertNull(MetadataFormatter::extractDurationSeconds(['Scale' => '1/0', 'Value' => 9000]));

        self::assertSame(3, MetadataFormatter::rotationCwToPiwigoCode(90));
        self::assertSame(3, MetadataFormatter::rotationCcwToPiwigoCode(-90));
        self::assertSame(1, MetadataFormatter::rotationCwToPiwigoCode(270));
        self::assertSame(1, MetadataFormatter::rotationCcwToPiwigoCode(90));
        self::assertSame(90, MetadataFormatter::piwigoCodeToCssCw(3));
        self::assertSame(270, MetadataFormatter::piwigoCodeToCssCw(1));
        self::assertSame(0, MetadataFormatter::piwigoCodeToCssCw(99));

        self::assertSame('2024-05-01 12:00:00', MetadataFormatter::parseSafeDate('2024-05-01T14:00:00+02:00'));
        self::assertNull(MetadataFormatter::parseSafeDate('1904-01-01T00:00:00Z'));

        $gps = MetadataFormatter::parseIso6709('+00.0000+000.0000+000.0CRSWGS_84/');
        self::assertSame(['lat' => 0.0, 'lon' => 0.0, 'alt' => '0 m'], $gps);
        self::assertSame('0 m', MetadataFormatter::iso6709Altitude('+00.0000+000.0000+000.0/'));

        self::assertSame('alpha, Beta', MetadataFormatter::cleanKeywords('alpha; Beta, ALPHA'));
        self::assertSame('a, b', MetadataFormatter::firstText(new SimpleXMLElement('<t><K>a</K><K>b</K></t>'), ['K']));
        self::assertSame(['zero' => 0, 'lat' => 0.0], MetadataFormatter::filterEmptyPreserveZero([
            'zero' => 0,
            'lat' => 0.0,
            'empty' => '   ',
            'null' => null,
            'false' => false,
        ]));
    }

    public function testThinAdaptersHaveZeroDuplicatedParsingAndAutoloadWithoutComposer(): void
    {
        // 1. Legacy adapters must be thin wrappers with zero duplicated parser/process logic
        foreach (['include/ffprobe.php', 'include/exiftool.php', 'include/mediainfo.php', 'include/function_metadata.php'] as $relPath) {
            $src = (string) file_get_contents($this->repoRoot . '/' . $relPath);
            self::assertStringContainsString("require_once __DIR__ . '/autoload.php'", $src, "{$relPath} must bootstrap include/autoload.php");
            self::assertStringNotContainsString('json_decode(', $src, "{$relPath} must not duplicate JSON parsing");
            self::assertStringNotContainsString('simplexml_load_string(', $src, "{$relPath} must not duplicate XML parsing");
            self::assertStringNotContainsString('proc_open(', $src, "{$relPath} must not call proc_open()");
        }

        // 2. Standalone zero-Composer autoload proof in a fresh PHP process
        $script = sprintf(
            'define("PHPWG_ROOT_PATH", %s); require %s; '
            . '$classes = ['
            . '  PiwigoVideoJs\Metadata\MetadataExtractorInterface::class,'
            . '  PiwigoVideoJs\Metadata\MetadataFormatter::class,'
            . '  PiwigoVideoJs\Metadata\VideoMetadata::class,'
            . '  PiwigoVideoJs\Metadata\FfprobeExtractor::class,'
            . '  PiwigoVideoJs\Metadata\ExiftoolExtractor::class,'
            . '  PiwigoVideoJs\Metadata\MediainfoExtractor::class,'
            . '  PiwigoVideoJs\Metadata\CompositeMetadataExtractor::class,'
            . ']; '
            . 'foreach ($classes as $c) { if (!class_exists($c) && !interface_exists($c)) { fwrite(STDERR, "MISSING:$c"); exit(1); } } '
            . 'echo "AUTOLOAD_OK";',
            var_export($this->repoRoot . '/', true),
            var_export($this->repoRoot . '/include/autoload.php', true),
        );

        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-r', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        self::assertSame(0, $exit, 'Standalone autoloader failed: ' . $stderr);
        self::assertSame('AUTOLOAD_OK', $stdout);
    }
}
