<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase1;

use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use SimpleXMLElement;
use pwg_image;

final class MetadataParsersTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        PiwigoTestStubs::reset();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir() . '/vjs_p1_parsers_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);

        require_once $this->repoRoot . '/include/function_metadata.php';
        require_once $this->repoRoot . '/include/mediainfo.php';
        require_once $this->repoRoot . '/include/ffprobe.php';
        require_once $this->repoRoot . '/include/exiftool.php';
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
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, "#!/bin/sh\n" . $body . "\n");
        chmod($path, 0755);
        return $path;
    }

    // -------------------------------------------------------------------------
    // Shared Helpers in include/function_metadata.php
    // -------------------------------------------------------------------------

    public function testParseRationalHandlesFractionsScalarsAndZeroDenominatorSafely(): void
    {
        self::assertTrue(function_exists('vjs_parse_rational'), 'vjs_parse_rational() must exist');

        self::assertEqualsWithDelta(29.97002997, vjs_parse_rational('30000/1001'), 0.0001);
        self::assertEqualsWithDelta(1.0 / 600.0, vjs_parse_rational('1/600'), 0.000001);
        self::assertSame(60.0, vjs_parse_rational('60/1'));
        self::assertEqualsWithDelta(16.0 / 9.0, vjs_parse_rational(' 16 / 9 '), 0.0001);
        self::assertSame(-0.5, vjs_parse_rational('-1/2'));
        self::assertSame(0.0, vjs_parse_rational('0/1'));
        self::assertSame(30.0, vjs_parse_rational(30));
        self::assertSame(29.97, vjs_parse_rational(29.97));
        self::assertSame(12.5, vjs_parse_rational('12.5'));

        // Zero denominators & invalid inputs must return null without DivisionByZeroError
        self::assertNull(vjs_parse_rational('0/0'));
        self::assertNull(vjs_parse_rational('30/0'));
        self::assertNull(vjs_parse_rational('1/0.0'));
        self::assertNull(vjs_parse_rational('30/N/A'));
        self::assertNull(vjs_parse_rational('N/A'));
        self::assertNull(vjs_parse_rational(''));
        self::assertNull(vjs_parse_rational('1/2/3'));
        self::assertNull(vjs_parse_rational(INF));
        self::assertNull(vjs_parse_rational(NAN));
    }

    public function testNormalizeRotationToPiwigoCcwMatchesTruthTable(): void
    {
        self::assertTrue(
            function_exists('vjs_normalize_rotation_to_piwigo_ccw'),
            'vjs_normalize_rotation_to_piwigo_ccw() must exist'
        );

        // Upright (0°)
        self::assertSame(0, vjs_normalize_rotation_to_piwigo_ccw(0.0, true));
        self::assertSame(0, vjs_normalize_rotation_to_piwigo_ccw(0.0, false));
        self::assertSame(0, vjs_normalize_rotation_to_piwigo_ccw(360.0, true));
        self::assertSame(0, vjs_normalize_rotation_to_piwigo_ccw(-360.0, false));
        self::assertSame(0, pwg_image::get_rotation_angle_from_code(vjs_normalize_rotation_to_piwigo_ccw(0.0, true)));

        // Portrait shot needing 90° CW right -> Piwigo CCW 270° -> code 3
        self::assertSame(3, vjs_normalize_rotation_to_piwigo_ccw(90.0, true));
        self::assertSame(3, vjs_normalize_rotation_to_piwigo_ccw(-90.0, false));
        self::assertSame(3, vjs_normalize_rotation_to_piwigo_ccw(-450.0, false));
        self::assertSame(270, pwg_image::get_rotation_angle_from_code(vjs_normalize_rotation_to_piwigo_ccw(90.0, true)));
        self::assertSame(270, pwg_image::get_rotation_angle_from_code(vjs_normalize_rotation_to_piwigo_ccw(-90.0, false)));

        // Upside-down 180° -> Piwigo CCW 180° -> code 2
        self::assertSame(2, vjs_normalize_rotation_to_piwigo_ccw(180.0, true));
        self::assertSame(2, vjs_normalize_rotation_to_piwigo_ccw(-180.0, false));
        self::assertSame(2, vjs_normalize_rotation_to_piwigo_ccw(180.0, false));
        self::assertSame(180, pwg_image::get_rotation_angle_from_code(vjs_normalize_rotation_to_piwigo_ccw(180.0, true)));

        // Portrait shot needing 90° CCW left (270° CW) -> Piwigo CCW 90° -> code 1
        self::assertSame(1, vjs_normalize_rotation_to_piwigo_ccw(270.0, true));
        self::assertSame(1, vjs_normalize_rotation_to_piwigo_ccw(-90.0, true));
        self::assertSame(1, vjs_normalize_rotation_to_piwigo_ccw(90.0, false));
        self::assertSame(1, vjs_normalize_rotation_to_piwigo_ccw(-270.0, false));
        self::assertSame(90, pwg_image::get_rotation_angle_from_code(vjs_normalize_rotation_to_piwigo_ccw(270.0, true)));
        self::assertSame(90, pwg_image::get_rotation_angle_from_code(vjs_normalize_rotation_to_piwigo_ccw(90.0, false)));

        // Non-right-angle and non-finite fallback to 0
        self::assertSame(0, vjs_normalize_rotation_to_piwigo_ccw(45.0, true));
        self::assertSame(0, vjs_normalize_rotation_to_piwigo_ccw(NAN, true));
        self::assertSame(0, vjs_normalize_rotation_to_piwigo_ccw(INF, false));
    }

    public function testParseSafeDateNormalizesUtcAndRejectsSentinelsAcrossTimezones(): void
    {
        self::assertTrue(function_exists('vjs_parse_safe_date'), 'vjs_parse_safe_date() must exist');

        $origTz = date_default_timezone_get();
        try {
            foreach (['UTC', 'America/New_York', 'Europe/Paris', 'Asia/Tokyo'] as $tz) {
                date_default_timezone_set($tz);

                self::assertSame('2020-05-01 14:23:10', vjs_parse_safe_date('2020:05:01 14:23:10'));
                self::assertSame('2020-05-01 14:23:10', vjs_parse_safe_date('2020-05-01T14:23:10.000000Z'));
                self::assertSame('2020-05-01 14:23:10', vjs_parse_safe_date('UTC 2020-05-01 14:23:10'));
                self::assertSame('2020-05-01 14:23:10', vjs_parse_safe_date('2020-05-01T16:23:10+02:00'));
                self::assertSame('2020-05-01 00:00:00', vjs_parse_safe_date('2020-05-01'));
                self::assertSame('2020-05-01 14:23:10', vjs_parse_safe_date('1588342990'));

                // Invalid and sentinel dates must all return null
                self::assertNull(vjs_parse_safe_date(''));
                self::assertNull(vjs_parse_safe_date('   '));
                self::assertNull(vjs_parse_safe_date('0000:00:00 00:00:00'));
                self::assertNull(vjs_parse_safe_date('0000:00:00 00:00:00Z'));
                self::assertNull(vjs_parse_safe_date('0000:00:00 00:00:00+00:00'));
                self::assertNull(vjs_parse_safe_date('0000-00-00T00:00:00.000000Z'));
                self::assertNull(vjs_parse_safe_date('1904-01-01T00:00:00.000000Z'));
                self::assertNull(vjs_parse_safe_date('1904:01:01 00:00:00'));
                self::assertNull(vjs_parse_safe_date('1970-01-01T00:00:00Z'));
                self::assertNull(vjs_parse_safe_date('unknown'));
                self::assertNull(vjs_parse_safe_date('2020'));
                self::assertNull(vjs_parse_safe_date('2020-02-30 12:00:00'));
            }
        } finally {
            date_default_timezone_set($origTz);
        }
    }

    public function testFilterEmptyPreserveZeroKeepsValidZeroesAndStripsEmpties(): void
    {
        self::assertTrue(
            function_exists('vjs_filter_empty_preserve_zero'),
            'vjs_filter_empty_preserve_zero() must exist'
        );

        $input = [
            'latitude'    => 0.0,
            'longitude'   => 0.0,
            'rotation'    => 0,
            'zeroStr'     => '0',
            'zeroFloat'   => '0.0',
            'title'       => 'Clip',
            'emptyStr'    => '',
            'spaces'      => '   ',
            'nullVal'     => null,
            'falseVal'    => false,
            'emptyArr'    => [],
        ];

        $filtered = vjs_filter_empty_preserve_zero($input);

        self::assertSame([
            'latitude'  => 0.0,
            'longitude' => 0.0,
            'rotation'  => 0,
            'zeroStr'   => '0',
            'zeroFloat' => '0.0',
            'title'     => 'Clip',
        ], $filtered);
    }

    public function testIso6709FirstTextAndFormatHelpersHandleEdgeCasesCleanly(): void
    {
        self::assertTrue(function_exists('vjs_parse_iso6709'), 'vjs_parse_iso6709() must exist');

        // Valid ISO-6709 with CRS suffix (BUG-MEDIA-018 / BUG-MEDIA-043)
        $tokyo = vjs_parse_iso6709('+35.6445-139.7455+029.201CRSWGS_84/');
        self::assertNotNull($tokyo);
        self::assertSame(35.6445, $tokyo['lat']);
        self::assertSame(-139.7455, $tokyo['lon']);
        self::assertSame('29.201 m', $tokyo['alt']);
        self::assertSame('29.201 m', vjs_iso6709_altitude('+35.6445-139.7455+029.201CRSWGS_84/'));

        // Valid zero coordinates at Equator / Prime Meridian / sea level
        $zero = vjs_parse_iso6709('+00.0000+000.0000+000.0/');
        self::assertNotNull($zero);
        self::assertSame(0.0, $zero['lat']);
        self::assertSame(0.0, $zero['lon']);
        self::assertSame('0 m', $zero['alt']);

        // Human strings and out-of-range values rejected cleanly without warnings
        self::assertNull(vjs_parse_iso6709('Saint-Denis'));
        self::assertNull(vjs_parse_iso6709('Paris'));
        self::assertNull(vjs_parse_iso6709('+95.0000+190.0000/'));
        self::assertSame('', vjs_iso6709_altitude('foo-bar-baz-123'));
        self::assertSame('', vjs_iso6709_altitude('2024-05-01-100'));

        // Nested arrays flattened cleanly in vjs_first_text() (BUG-MEDIA-044)
        self::assertSame(
            'Alice, Bob',
            vjs_first_text(['Author' => [['Name' => 'Alice'], ['Name' => 'Bob']]], ['Author'])
        );

        // Repeated XML child elements joined in vjs_first_text()
        $xmlNode = new SimpleXMLElement('<track><Keywords>beach</Keywords><Keywords>sunset</Keywords></track>');
        self::assertSame('beach, sunset', vjs_first_text($xmlNode, ['Keywords']));

        // formatBytes / formatBitRate handle sub-unit values and 1000-unit rounding promotion
        self::assertSame('0.5 B', formatBytes(0.5));
        self::assertSame('0.5 bit/s', formatBitRate(0.5));
        self::assertSame('1 MB', formatBytes(999950));
        self::assertSame('1 Mbit/s', formatBitRate(999950));
    }

    // -------------------------------------------------------------------------
    // include/mediainfo.php (BUG-MEDIA-001, 016, 017, 018, 034, 035, 036, MISSED-003, PS-004)
    // -------------------------------------------------------------------------

    public function testMediainfoModernXmlReadsChildElementsCastsScalarsAndNormalizesRotation(): void
    {
        self::assertTrue(function_exists('vjs_parse_mediainfo_xml'), 'vjs_parse_mediainfo_xml() must exist');

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<MediaInfo version="2.0">
  <media ref="portrait.mp4">
    <track type="General" Duration="999999" Format="ATTR_MUST_NOT_WIN">
      <FileSize>20480</FileSize>
      <Duration>15.000</Duration>
      <OverallBitRate>1200000</OverallBitRate>
      <Format>MPEG-4</Format>
      <InternetMediaType>video/mp4</InternetMediaType>
      <Recorded_Date>UTC 2020-05-01 14:23:10</Recorded_Date>
      <Title>Mountain Hike</Title>
      <Genre>Nature</Genre>
      <Artist>Jane Doe</Artist>
      <Description>Sunny trail</Description>
      <Copyright>2020 Jane</Copyright>
      <Keywords>hiking; mountains</Keywords>
      <extra>
        <comapplequicktimemake>Apple</comapplequicktimemake>
        <comapplequicktimemodel>iPhone 15</comapplequicktimemodel>
        <comapplequicktimesoftware>17.4</comapplequicktimesoftware>
        <xyz>+00.0000+000.0000+012.5/</xyz>
      </extra>
    </track>
    <track type="Video" Width="9999" Height="8888">
      <Width>1920</Width>
      <Height>1080</Height>
      <Rotation>90.000</Rotation>
      <FrameRate>29.970</FrameRate>
      <BitRate>1000000</BitRate>
      <CodecID>avc1</CodecID>
      <CodecID_Info>Advanced Video Coding</CodecID_Info>
      <DisplayAspectRatio_String>16:9</DisplayAspectRatio_String>
      <Format_Profile>High</Format_Profile>
      <Format_Level>4.1</Format_Level>
      <ChromaSubsampling>4:2:0</ChromaSubsampling>
      <BitDepth>8</BitDepth>
      <ScanType>Progressive</ScanType>
      <transfer_characteristics>PQ</transfer_characteristics>
    </track>
    <track type="Audio">
      <CodecID>mp4a-40-2</CodecID>
      <Format_Info>AAC LC</Format_Info>
      <Channels>2</Channels>
      <SamplingRate>48000</SamplingRate>
      <Language>eng</Language>
    </track>
    <track type="Text">
      <Language>fra</Language>
    </track>
    <track type="Menu">
      <extra>
        <_00_00_00_000>Intro</_00_00_00_000>
        <_00_00_05_000>Summit</_00_00_05_000>
      </extra>
    </track>
  </media>
</MediaInfo>
XML;

        $res = vjs_parse_mediainfo_xml($xml);

        self::assertSame([], $res['errors']);
        self::assertSame([], $res['warnings']);

        $exif = $res['exif'];
        self::assertSame(20, $exif['filesize']);
        self::assertSame('20.5 KB', $exif['FileSize']);
        self::assertSame('1920', $exif['width']);
        self::assertSame('1080', $exif['height']);
        // 90° CW -> Piwigo CCW 270° -> code 3 (BUG-MISSED-003)
        self::assertSame(3, $exif['rotation']);
        self::assertSame('2020-05-01 14:23:10', $exif['date_creation']);
        // 0.0 GPS preserved!
        self::assertSame(0.0, $exif['latitude']);
        self::assertSame(0.0, $exif['longitude']);
        self::assertSame('12.5 m', $exif['GPSAltitude']);
        self::assertSame('MPEG-4', $exif['FileType']);
        self::assertSame('video/mp4', $exif['MIMEtype']);
        self::assertSame(15.0, $exif['DurationSeconds']);
        self::assertSame('00:00:15.000', $exif['Duration']);
        self::assertSame('1.2 Mbit/s', $exif['AvgBitrate']);
        self::assertSame('16:9', $exif['AspectRatio']);
        self::assertSame('29.97 fps', $exif['VideoFrameRate']);
        self::assertSame('avc1', $exif['VideoCodecID']);
        self::assertSame('mp4a-40-2', $exif['AudioCodecID']);
        self::assertSame('AAC LC', $exif['AudioCodecInfo']);
        self::assertSame('2', $exif['AudioChannels']);
        self::assertSame('48 kHz', $exif['AudioSampleRate']);
        self::assertSame('Mountain Hike', $exif['Title']);
        self::assertSame('Nature', $exif['Genre']);
        self::assertSame('Jane Doe', $exif['Artist']);
        self::assertSame('Sunny trail', $exif['Description']);
        self::assertSame('2020 Jane', $exif['Copyright']);
        self::assertSame('High @ L4.1', $exif['VideoProfile']);
        self::assertSame('HDR10 (PQ)', $exif['HDR']);
        self::assertSame('1 (eng)', $exif['AudioTracks']);
        self::assertSame('1 (fra)', $exif['SubtitleTracks']);
        self::assertSame('2', $exif['Chapters']);
        self::assertSame('Apple', $exif['Make']);
        self::assertSame('iPhone 15 17.4', $exif['Model']);

        // Every value MUST be scalar — zero SimpleXMLElement leaks (BUG-MEDIA-016)
        foreach ($exif as $key => $val) {
            self::assertTrue(
                is_scalar($val),
                "MediaInfo exif['{$key}'] must be scalar, got " . get_debug_type($val)
            );
        }
        self::assertIsString(serialize($exif));
        self::assertIsString(json_encode($exif, JSON_THROW_ON_ERROR));
    }

    public function testMediainfoAttributeOnlyTrackDoesNotFabricateChildElements(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<MediaInfo version="2.0">
  <media>
    <track type="General" Duration="42" Format="FAKE_ATTR" FileSize="9999"></track>
    <track type="Video" Width="1920" Height="1080" Rotation="90"></track>
  </media>
</MediaInfo>
XML;

        $res = vjs_parse_mediainfo_xml($xml);
        self::assertSame([], $res['errors']);
        self::assertArrayNotHasKey('Duration', $res['exif']);
        self::assertArrayNotHasKey('FileType', $res['exif']);
        self::assertArrayNotHasKey('width', $res['exif']);
        self::assertArrayNotHasKey('rotation', $res['exif']);
    }

    public function testMediainfoLegacyFileSchemaConvertsMsDurationAndHandlesReorderedTracksAndVersions(): void
    {
        // Legacy <File> with Audio BEFORE Video, Duration in ms (12500 ms -> 12.5 s)
        $legacyXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Mediainfo version="0.7.99">
  <File>
    <track type="General">
      <FileSize>4096</FileSize>
      <Duration>12500</Duration>
      <Recorded_Date>0000-00-00 00:00:00</Recorded_Date>
      <Encoded_Date>UTC 2021-08-10 09:15:00</Encoded_Date>
      <xyz>Saint-Denis</xyz>
    </track>
    <track type="Audio">
      <CodecID>mp4a</CodecID>
      <Channel_s_>2</Channel_s_>
      <SamplingRate>44100</SamplingRate>
    </track>
    <track type="Video">
      <Width>1280</Width>
      <Height>720</Height>
      <Rotation>270.000</Rotation>
    </track>
  </File>
</Mediainfo>
XML;

        $res = vjs_parse_mediainfo_xml($legacyXml);
        self::assertSame([], $res['errors']);
        self::assertSame(12.5, $res['exif']['DurationSeconds']);
        self::assertSame('00:00:12.500', $res['exif']['Duration']);
        self::assertSame('1280', $res['exif']['width']);
        self::assertSame('720', $res['exif']['height']);
        // 270° CW -> Piwigo CCW 90° -> code 1
        self::assertSame(1, $res['exif']['rotation']);
        self::assertSame('2021-08-10 09:15:00', $res['exif']['date_creation']);
        self::assertSame('44.1 kHz', $res['exif']['AudioSampleRate']);
        self::assertArrayNotHasKey('latitude', $res['exif']);
        self::assertArrayNotHasKey('longitude', $res['exif']);

        // Version 0.1 -> warning in $res['warnings'], NEVER $res['exif']['warning']
        $v01 = vjs_parse_mediainfo_xml('<Mediainfo version="0.1"><File><track type="General"><Format>MP4</Format></track></File></Mediainfo>');
        self::assertNotEmpty($v01['warnings']);
        self::assertArrayNotHasKey('warning', $v01['exif']);

        // Version 0.7.72 -> error & empty exif
        $v0772 = vjs_parse_mediainfo_xml('<Mediainfo version="0.7.72"><File><track type="General"><Format>MP4</Format></track></File></Mediainfo>');
        self::assertNotEmpty($v0772['errors']);
        self::assertSame([], $v0772['exif']);

        // Version 0.7.58 (< 0.7.64) -> error & empty exif
        $v0758 = vjs_parse_mediainfo_xml('<Mediainfo version="0.7.58"><File><track type="General"><Format>MP4</Format></track></File></Mediainfo>');
        self::assertNotEmpty($v0758['errors']);
        self::assertSame([], $v0758['exif']);

        // Invalid XML -> error, no fatal
        $bad = vjs_parse_mediainfo_xml('not-xml-at-all');
        self::assertNotEmpty($bad['errors']);
        self::assertSame([], $bad['exif']);
    }

    // -------------------------------------------------------------------------
    // include/exiftool.php (BUG-MEDIA-004, 014, 019, 033, MISSED-003, PS-003)
    // -------------------------------------------------------------------------

    public function testExiftoolFixesXmpDurationStructRationalScaleDatesGpsRotationAndStructs(): void
    {
        self::assertTrue(function_exists('vjs_parse_exiftool_json'), 'vjs_parse_exiftool_json() must exist');

        // 1. XMP rational Scale "1/600" * 9000 = 15.0s (NEVER * 1000!), 0.0 GPS, CW rotation 90 -> code 3,
        //    -struct Author/LocationShown arrays, ColorPrimaries array safety, CompressorID vs MajorBrand, below-sea-level alt
        $payload1 = json_encode([[
            'FileSize'              => 20480,
            'ImageWidth'            => 1920,
            'ImageHeight'           => 1080,
            'Rotation'              => 90,
            'MediaCreateDate'       => '2020:05:01 14:23:10',
            'GPSLatitude'           => 0,
            'GPSLongitude'          => 0,
            'GPSAltitude'           => 42.5,
            'GPSAltitudeRef'        => 1,
            'Duration'              => ['Scale' => '1/600', 'Value' => 9000],
            'Author'                => ['Alice', 'Bob'],
            'Title'                 => ['Main Title'],
            'LocationShown'         => [['City' => 'Paris', 'ProvinceState' => 'IDF', 'CountryName' => 'France']],
            'CompressorID'          => 'avc1',
            'MajorBrand'            => 'mp42',
            'VideoFrameRate'        => '29.97',
            'AudioSampleRate'       => 48000,
            'ColorPrimaries'        => ['1', '9'],
            'TransferCharacteristics' => 2,
            'MatrixCoefficients'    => 1,
        ]], JSON_THROW_ON_ERROR);

        $res1 = vjs_parse_exiftool_json($payload1);
        self::assertSame([], $res1['errors']);
        $exif1 = $res1['exif'];

        self::assertSame(15.0, $exif1['DurationSeconds']);
        self::assertSame('00:00:15.000', $exif1['Duration']);
        self::assertSame(3, $exif1['rotation']); // 90° CW -> Piwigo CCW 270° -> code 3
        self::assertSame('2020-05-01 14:23:10', $exif1['date_creation']);
        self::assertSame(0.0, $exif1['latitude']);
        self::assertSame(0.0, $exif1['longitude']);
        self::assertSame('-42.5 m', $exif1['GPSAltitude']);
        self::assertSame('Alice, Bob', $exif1['author']);
        self::assertSame('Main Title', $exif1['Title']);
        self::assertSame('Paris, IDF, France', $exif1['Location']);
        self::assertSame('avc1', $exif1['VideoCodecID']);
        self::assertSame('29.97 fps', $exif1['VideoFrameRate']);
        self::assertSame('48 kHz', $exif1['AudioSampleRate']);
        self::assertArrayNotHasKey('ColorPrimaries', $exif1); // array color tag safely ignored without TypeError
        self::assertArrayNotHasKey('TransferCharacteristics', $exif1); // ITU-T H.273 code 2 (Unspecified) skipped
        self::assertSame('BT.709', $exif1['MatrixCoefficients']);

        // 2. XMP decimal Scale 0.001 * 15000 = 15.0s (NOT 15000s!), MajorBrand NOT used as VideoCodecID
        $payload2 = json_encode([[
            'Duration'       => ['Scale' => 0.001, 'Value' => 15000],
            'MajorBrand'     => 'mp42',
            'MediaCreateDate' => '0000:00:00 00:00:00',
            'VideoFrameRate' => '29.97 fps',
            'Rotation'       => 0,
        ]], JSON_THROW_ON_ERROR);
        $res2 = vjs_parse_exiftool_json($payload2);
        self::assertSame([], $res2['errors']);
        self::assertSame(15.0, $res2['exif']['DurationSeconds']);
        self::assertSame('00:00:15.000', $res2['exif']['Duration']);
        self::assertArrayNotHasKey('VideoCodecID', $res2['exif']);
        self::assertArrayNotHasKey('date_creation', $res2['exif']);
        self::assertArrayNotHasKey('VideoFrameRate', $res2['exif']);
        self::assertSame(0, $res2['exif']['rotation']);

        // 3. Zero-denominator XMP Scale {"Scale": "1/0", "Value": 9000} -> no DivisionByZeroError, falls back to MM:SS TrackDuration
        //    Non-colon MediaCreateDate "2020-05-01" -> no PHP 8 TypeError!
        $payload3 = json_encode([[
            'Duration'        => ['Scale' => '1/0', 'Value' => 9000],
            'TrackDuration'   => '02:30',
            'MediaCreateDate' => '2020-05-01',
        ]], JSON_THROW_ON_ERROR);
        $res3 = vjs_parse_exiftool_json($payload3);
        self::assertSame([], $res3['errors']);
        self::assertSame(150.0, $res3['exif']['DurationSeconds']);
        self::assertSame('00:02:30.000', $res3['exif']['Duration']);
        self::assertSame('2020-05-01 00:00:00', $res3['exif']['date_creation']);

        // 4. Unparseable non-colon MediaCreateDate "unknown" -> no TypeError, no 1970-01-01
        $payload4 = json_encode([[
            'MediaCreateDate' => 'unknown',
            'Duration'        => ['bad' => 'struct'],
        ]], JSON_THROW_ON_ERROR);
        $res4 = vjs_parse_exiftool_json($payload4);
        self::assertSame([], $res4['errors']);
        self::assertArrayNotHasKey('date_creation', $res4['exif']);
        self::assertArrayNotHasKey('Duration', $res4['exif']);
    }

    // -------------------------------------------------------------------------
    // include/ffprobe.php (BUG-MEDIA-005, 013, 015, 018, 036, 037, MISSED-003, PS-003)
    // -------------------------------------------------------------------------

    public function testFfprobeFixesDisplayMatrixSignDolbyVisionSideDataAttachedPicAndRationalDivZero(): void
    {
        self::assertTrue(function_exists('vjs_parse_ffprobe_json'), 'vjs_parse_ffprobe_json() must exist');

        // 1. iPhone HDR / Dolby Vision: side_data_list[0] = DOVI, side_data_list[1] = Display Matrix (-90 CCW -> code 3)
        //    AND stream[2] is attached_pic cover art that MUST be skipped!
        $hdrJson = json_encode([
            'format' => [
                'size'     => '20480',
                'duration' => '15.000',
                'bit_rate' => '1200000',
                'tags'     => [
                    'CREATION_TIME' => '2020-05-01T14:23:10.000000Z',
                    'LOCATION'      => '+00.0000+000.0000+012.5CRSWGS_84/',
                    'TITLE'         => 'HDR Portrait',
                    'ARTIST'        => 'Jane Doe',
                ],
            ],
            'streams' => [
                [
                    'codec_type'           => 'video',
                    'codec_name'           => 'hevc',
                    'codec_tag_string'     => 'hvc1',
                    'codec_long_name'      => 'H.265 / HEVC',
                    'width'                => 1920,
                    'height'               => 1080,
                    'avg_frame_rate'       => '30000/1001',
                    'display_aspect_ratio' => '16:9',
                    'profile'              => 'Main 10',
                    'level'                => 120,
                    'pix_fmt'              => 'yuv420p10le',
                    'color_primaries'      => 'bt2020',
                    'color_transfer'       => 'smpte2084',
                    'color_space'          => 'bt2020nc',
                    'disposition'          => ['attached_pic' => 0],
                    'side_data_list'       => [
                        ['side_data_type' => 'DOVI configuration record'],
                        ['side_data_type' => 'Display Matrix', 'rotation' => -90],
                    ],
                ],
                [
                    'codec_type'       => 'audio',
                    'codec_name'       => 'aac',
                    'codec_tag_string' => 'mp4a',
                    'channels'         => 2,
                    'sample_rate'      => '48000',
                    'tags'             => ['language' => 'eng'],
                ],
                [
                    'codec_type'       => 'video',
                    'codec_name'       => 'mjpeg',
                    'codec_tag_string' => '[0][0][0][0]',
                    'width'            => 320,
                    'height'           => 180,
                    'avg_frame_rate'   => '90000/1',
                    'disposition'      => ['attached_pic' => 1],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $res = vjs_parse_ffprobe_json($hdrJson);
        self::assertSame([], $res['errors']);
        $exif = $res['exif'];

        self::assertSame('1920', $exif['width'], 'attached_pic must not overwrite real video width');
        self::assertSame('1080', $exif['height'], 'attached_pic must not overwrite real video height');
        self::assertSame('hvc1', $exif['VideoCodecID']);
        self::assertSame(3, $exif['rotation'], 'Display Matrix -90 CCW must map to Piwigo CCW code 3');
        self::assertSame('HDR10 (PQ) + Dolby Vision', $exif['HDR']);
        self::assertSame('Main 10 @ L4', $exif['VideoProfile']);
        self::assertSame('10', $exif['VideoBitDepth']);
        self::assertSame('29.97 fps', $exif['VideoFrameRate']);
        self::assertSame('2020-05-01 14:23:10', $exif['date_creation']);
        self::assertSame(0.0, $exif['latitude']);
        self::assertSame(0.0, $exif['longitude']);
        self::assertSame('12.5 m', $exif['GPSAltitude']);
        self::assertSame('HDR Portrait', $exif['Title']);
        self::assertSame('Jane Doe', $exif['Artist']);
        self::assertSame('Jane Doe', $exif['author']);

        // 2. tags.rotate = "90" (CW) MUST ALSO produce Piwigo CCW code 3 (matching Display Matrix -90!)
        $tagsRotateJson = json_encode([
            'format'  => ['size' => '1024'],
            'streams' => [[
                'codec_type' => 'video',
                'width'      => 1080,
                'height'     => 1920,
                'tags'       => ['rotate' => '90'],
            ]],
        ], JSON_THROW_ON_ERROR);
        $tagsRes = vjs_parse_ffprobe_json($tagsRotateJson);
        self::assertSame(3, $tagsRes['exif']['rotation'], 'tags.rotate 90 CW must match Display Matrix -90 CCW (code 3)');

        // 3. Display Matrix +90 (CCW) and tags.rotate 270 (CW) MUST both produce code 1
        $dmPos90 = vjs_parse_ffprobe_json(json_encode([
            'streams' => [[
                'codec_type'     => 'video',
                'side_data_list' => [['side_data_type' => 'Display Matrix', 'rotation' => 90]],
            ]],
        ], JSON_THROW_ON_ERROR));
        $tag270 = vjs_parse_ffprobe_json(json_encode([
            'streams' => [[
                'codec_type' => 'video',
                'tags'       => ['rotate' => '270'],
            ]],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(1, $dmPos90['exif']['rotation']);
        self::assertSame(1, $tag270['exif']['rotation']);

        // 4. Zero-denominator rationals (0/0, N/0, 30/N/A, 0:0, 16:0, duration="N/A") -> ZERO DivisionByZeroError!
        $divZeroJson = json_encode([
            'format' => [
                'duration' => 'N/A',
                'tags'     => [
                    'creation_time' => '0000-00-00T00:00:00.000000Z',
                    'location'      => 'Saint-Denis',
                ],
            ],
            'streams' => [[
                'codec_type'           => 'video',
                'codec_name'           => 'vp9',
                'codec_tag_string'     => '[0][0][0][0]',
                'profile'              => 'Profile 0',
                'level'                => 41,
                'avg_frame_rate'       => '0/0',
                'r_frame_rate'         => '30/0',
                'sample_aspect_ratio'  => '0/0',
                'display_aspect_ratio' => '16/0',
                'nb_frames'            => '150',
                'color_primaries'      => 'unknown',
                'color_transfer'       => 'unknown',
                'color_space'          => 'reserved',
                'field_order'          => '',
            ]],
        ], JSON_THROW_ON_ERROR);
        $divZeroRes = vjs_parse_ffprobe_json($divZeroJson);
        self::assertSame([], $divZeroRes['errors']);
        self::assertArrayNotHasKey('VideoFrameRate', $divZeroRes['exif']);
        self::assertArrayNotHasKey('AspectRatio', $divZeroRes['exif']);
        self::assertArrayNotHasKey('date_creation', $divZeroRes['exif']);
        self::assertArrayNotHasKey('latitude', $divZeroRes['exif']);
        self::assertArrayNotHasKey('ColorPrimaries', $divZeroRes['exif']);
        self::assertArrayNotHasKey('ScanType', $divZeroRes['exif']);
        self::assertSame('vp9', $divZeroRes['exif']['VideoCodecID']);
        self::assertSame('Profile 0 @ L4.1', $divZeroRes['exif']['VideoProfile']);

        // 5. avg_frame_rate = "30/N/A" falls back cleanly to r_frame_rate = "30000/1001"
        $fallbackFpsJson = json_encode([
            'streams' => [[
                'codec_type'     => 'video',
                'avg_frame_rate' => '30/N/A',
                'r_frame_rate'   => '30000/1001',
            ]],
        ], JSON_THROW_ON_ERROR);
        $fallbackFpsRes = vjs_parse_ffprobe_json($fallbackFpsJson);
        self::assertSame('29.97 fps', $fallbackFpsRes['exif']['VideoFrameRate']);
    }

    // -------------------------------------------------------------------------
    // Cross-Parser Parity & Procedural Include Isolation (PS-003, PS-004)
    // -------------------------------------------------------------------------

    public function testAllThreeParsersAgreeOnCanonicalRotationDateGpsAndDuration(): void
    {
        $mi = vjs_parse_mediainfo_xml(<<<'XML'
<MediaInfo version="2.0"><media>
  <track type="General">
    <Duration>15.0</Duration>
    <Recorded_Date>UTC 2020-05-01 14:23:10</Recorded_Date>
    <xyz>+00.0000+000.0000/</xyz>
  </track>
  <track type="Video">
    <Width>1920</Width><Height>1080</Height><Rotation>90.000</Rotation>
  </track>
</media></MediaInfo>
XML);

        $ff = vjs_parse_ffprobe_json(json_encode([
            'format' => [
                'duration' => '15.0',
                'tags'     => [
                    'creation_time' => '2020-05-01T14:23:10.000000Z',
                    'location'      => '+00.0000+000.0000/',
                ],
            ],
            'streams' => [[
                'codec_type'     => 'video',
                'width'          => 1920,
                'height'         => 1080,
                'side_data_list' => [['side_data_type' => 'Display Matrix', 'rotation' => -90]],
            ]],
        ], JSON_THROW_ON_ERROR));

        $ex = vjs_parse_exiftool_json(json_encode([[
            'ImageWidth'      => 1920,
            'ImageHeight'     => 1080,
            'Rotation'        => 90,
            'MediaCreateDate' => '2020:05:01 14:23:10',
            'GPSLatitude'     => 0.0,
            'GPSLongitude'    => 0.0,
            'Duration'        => ['Scale' => '1/600', 'Value' => 9000],
        ]], JSON_THROW_ON_ERROR));

        foreach (['mediainfo' => $mi, 'ffprobe' => $ff, 'exiftool' => $ex] as $name => $res) {
            self::assertSame([], $res['errors'], "{$name} must produce no errors");
            self::assertSame(3, $res['exif']['rotation'], "{$name} rotation parity");
            self::assertSame('2020-05-01 14:23:10', $res['exif']['date_creation'], "{$name} date parity");
            self::assertSame(0.0, $res['exif']['latitude'], "{$name} zero lat parity");
            self::assertSame(0.0, $res['exif']['longitude'], "{$name} zero lon parity");
            self::assertSame(15.0, $res['exif']['DurationSeconds'], "{$name} duration parity");
            self::assertSame('1920', $res['exif']['width'], "{$name} width parity");
            self::assertSame('1080', $res['exif']['height'], "{$name} height parity");
        }
    }

    public function testProceduralIncludeContractLeavesNoStaleVariablesAcrossInvocations(): void
    {
        $binDir = $this->tmpDir . '/bins';
        mkdir($binDir, 0775, true);

        $vid1 = $this->tmpDir . '/with_audio.mp4';
        $vid2 = $this->tmpDir . '/silent.mp4';
        file_put_contents($vid1, 'video1');
        file_put_contents($vid2, 'video2');

        $ff1 = json_encode([
            'format'  => ['size' => '4096', 'duration' => '10.0'],
            'streams' => [
                ['codec_type' => 'video', 'width' => 1920, 'height' => 1080],
                ['codec_type' => 'audio', 'codec_tag_string' => 'mp4a', 'channels' => 2, 'sample_rate' => '48000'],
            ],
        ], JSON_THROW_ON_ERROR);
        $ff2 = json_encode([
            'format'  => ['size' => '2048', 'duration' => '5.0'],
            'streams' => [
                ['codec_type' => 'video', 'width' => 640, 'height' => 360],
            ],
        ], JSON_THROW_ON_ERROR);

        $fakeFfprobe = $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'case "$*" in *with_audio.mp4*) printf \'%s\' \'' . $ff1 . '\';; *) printf \'%s\' \'' . $ff2 . '\';; esac'
        );

        // Pre-seed caller scope with stale $general/$video/$audio to verify include does not leak or keep them
        $general = ['stale' => true];
        $video = ['stale' => true];
        $audio = ['stale' => true];

        $sync_options = ['ffprobe' => $fakeFfprobe];
        $filename = $vid1;
        $exif = [];
        $warnings = [];
        $errors = [];
        include $this->repoRoot . '/include/ffprobe.php';

        self::assertSame('1920', $exif['width']);
        self::assertSame('mp4a', $exif['AudioCodecID']);
        self::assertFalse(isset($general), 'Procedural include must not leave stale $general');
        self::assertFalse(isset($video), 'Procedural include must not leave stale $video');
        self::assertFalse(isset($audio), 'Procedural include must not leave stale $audio');

        // Second video (silent) must NOT inherit AudioCodecID from video 1
        $filename = $vid2;
        $exif = [];
        $warnings = [];
        $errors = [];
        include $this->repoRoot . '/include/ffprobe.php';

        self::assertSame('640', $exif['width']);
        self::assertArrayNotHasKey('AudioCodecID', $exif, 'Silent video 2 must not inherit audio metadata from video 1');
        self::assertArrayNotHasKey('AudioChannels', $exif);

        // Also verify procedural include isolation for mediainfo.php (PS-004)
        $miXml1 = '<MediaInfo version="2.0"><media><track type="General"><Duration>10.0</Duration><xyz>+48.8566+002.3522/</xyz></track><track type="Video"><Width>1920</Width><Height>1080</Height></track><track type="Audio"><CodecID>mp4a</CodecID></track></media></MediaInfo>';
        $miXml2 = '<MediaInfo version="2.0"><media><track type="General"><Duration>5.0</Duration></track><track type="Video"><Width>640</Width><Height>360</Height></track></media></MediaInfo>';
        $fakeMi = $this->createFakeExecutable(
            $binDir,
            'mediainfo',
            'case "$*" in *with_audio.mp4*) printf \'%s\' \'' . $miXml1 . '\';; *) printf \'%s\' \'' . $miXml2 . '\';; esac'
        );

        $general = 'stale';
        $video = 'stale';
        $audio = 'stale';
        $sync_options = ['mediainfo' => $fakeMi];
        $filename = $vid1;
        $exif = [];
        $warnings = [];
        $errors = [];
        include $this->repoRoot . '/include/mediainfo.php';
        self::assertSame('mp4a', $exif['AudioCodecID']);
        self::assertSame(48.8566, $exif['latitude']);
        self::assertFalse(isset($general));
        self::assertFalse(isset($video));
        self::assertFalse(isset($audio));

        $filename = $vid2;
        $exif = [];
        $warnings = [];
        $errors = [];
        include $this->repoRoot . '/include/mediainfo.php';
        self::assertSame('640', $exif['width']);
        self::assertArrayNotHasKey('AudioCodecID', $exif);
        self::assertArrayNotHasKey('latitude', $exif);

        // Also verify procedural include isolation for exiftool.php (PS-003)
        $exJson1 = json_encode([['ImageWidth' => 1920, 'ImageHeight' => 1080, 'AudioFormat' => 'mp4a', 'GPSLatitude' => 0, 'GPSLongitude' => 0]], JSON_THROW_ON_ERROR);
        $exJson2 = json_encode([['ImageWidth' => 640, 'ImageHeight' => 360]], JSON_THROW_ON_ERROR);
        $fakeEx = $this->createFakeExecutable(
            $binDir,
            'exiftool',
            'case "$*" in *with_audio.mp4*) printf \'%s\' \'' . $exJson1 . '\';; *) printf \'%s\' \'' . $exJson2 . '\';; esac'
        );

        $general = 'stale';
        $video = 'stale';
        $audio = 'stale';
        $sync_options = ['exiftool' => $fakeEx];
        $filename = $vid1;
        $exif = [];
        $warnings = [];
        $errors = [];
        include $this->repoRoot . '/include/exiftool.php';
        self::assertSame('mp4a', $exif['AudioCodecID']);
        self::assertSame(0.0, $exif['latitude']);
        self::assertFalse(isset($general));
        self::assertFalse(isset($video));
        self::assertFalse(isset($audio));

        $filename = $vid2;
        $exif = [];
        $warnings = [];
        $errors = [];
        include $this->repoRoot . '/include/exiftool.php';
        self::assertSame('640', $exif['width']);
        self::assertArrayNotHasKey('AudioCodecID', $exif);
        self::assertArrayNotHasKey('latitude', $exif);
    }

    public function testAdditionalEdgeCasesAcrossAllParsersAndHelpers(): void
    {
        // CSS CW conversion round-trip matches Piwigo CCW truth table
        self::assertSame(0, vjs_piwigo_code_to_css_cw(0));
        self::assertSame(270, vjs_piwigo_code_to_css_cw(1));
        self::assertSame(180, vjs_piwigo_code_to_css_cw(2));
        self::assertSame(90, vjs_piwigo_code_to_css_cw(3));

        // FFprobe: tags.rotate="0" falls through to non-zero Display Matrix -90 -> code 3,
        // nb_frames/duration fallback computes 30 fps, QuickTime ISO6709 GPS, audio-only & error payloads
        $ffEdge = vjs_parse_ffprobe_json(json_encode([
            'format' => [
                'duration' => '10.0',
                'tags'     => [
                    'com.apple.quicktime.location.ISO6709' => '+48.8566+002.3522+035.0/',
                    'com.apple.quicktime.creationdate'     => '2022-07-04T12:00:00+02:00',
                ],
            ],
            'streams' => [
                ['tags' => ['note' => 'stream without codec_type']],
                [
                    'codec_type'     => 'video',
                    'avg_frame_rate' => '0/0',
                    'r_frame_rate'   => '0/0',
                    'nb_frames'      => '300',
                    'tags'           => ['rotate' => '0'],
                    'side_data_list' => [
                        ['side_data_type' => 'Mastering display metadata'],
                        ['side_data_type' => 'Display Matrix', 'rotation' => -90],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        self::assertSame([], $ffEdge['errors']);
        self::assertSame(3, $ffEdge['exif']['rotation']);
        self::assertSame('30 fps', $ffEdge['exif']['VideoFrameRate']);
        self::assertSame('2022-07-04 10:00:00', $ffEdge['exif']['date_creation']);
        self::assertSame(48.8566, $ffEdge['exif']['latitude']);
        self::assertSame(2.3522, $ffEdge['exif']['longitude']);
        self::assertSame('35 m', $ffEdge['exif']['GPSAltitude']);

        // FFprobe: explicit 0 Display Matrix, audio-only, error json, invalid json
        $ffZeroRot = vjs_parse_ffprobe_json(json_encode([
            'streams' => [[
                'codec_type'     => 'video',
                'side_data_list' => [['side_data_type' => 'Display Matrix', 'rotation' => 0]],
            ]],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(0, $ffZeroRot['exif']['rotation']);

        $ffAudioOnly = vjs_parse_ffprobe_json(json_encode([
            'format'  => ['duration' => '4.0'],
            'streams' => [['codec_type' => 'audio', 'codec_name' => 'opus', 'codec_tag_string' => '[0][0][0][0]', 'channels' => 2]],
        ], JSON_THROW_ON_ERROR));
        self::assertSame([], $ffAudioOnly['errors']);
        self::assertArrayNotHasKey('width', $ffAudioOnly['exif']);
        self::assertSame('opus', $ffAudioOnly['exif']['AudioCodecID']);

        self::assertNotEmpty(vjs_parse_ffprobe_json('')['errors']);
        self::assertNotEmpty(vjs_parse_ffprobe_json('{invalid')['errors']);
        self::assertNotEmpty(vjs_parse_ffprobe_json('{"error":{"string":"Invalid data"}}')['errors']);
        self::assertNotEmpty(vjs_parse_ffprobe_json('{}')['errors']);

        // ExifTool: CreationDate precedence, GPSLatitudeRef/GPSLongitudeRef S/W, HH:MM:SS.sss, zero alt, invalid JSON
        $exEdge = vjs_parse_exiftool_json(json_encode([[
            'CreationDate'    => '2023:03:15 10:00:00+02:00',
            'MediaCreateDate' => '2020:01:01 00:00:00',
            'GPSLatitude'     => 33.8688,
            'GPSLatitudeRef'  => 'South',
            'GPSLongitude'    => 70.6693,
            'GPSLongitudeRef' => 'W',
            'GPSAltitude'     => 0,
            'Duration'        => '01:02:03.5',
            'Rotation'        => 180,
        ]], JSON_THROW_ON_ERROR));
        self::assertSame([], $exEdge['errors']);
        self::assertSame('2023-03-15 08:00:00', $exEdge['exif']['date_creation']);
        self::assertSame(-33.8688, $exEdge['exif']['latitude']);
        self::assertSame(-70.6693, $exEdge['exif']['longitude']);
        self::assertSame('0 m', $exEdge['exif']['GPSAltitude']);
        self::assertSame(3723.5, $exEdge['exif']['DurationSeconds']);
        self::assertSame('01:02:03.500', $exEdge['exif']['Duration']);
        self::assertSame(2, $exEdge['exif']['rotation']);

        self::assertNotEmpty(vjs_parse_exiftool_json('')['errors']);
        self::assertNotEmpty(vjs_parse_exiftool_json('[]')['errors']);
        self::assertNotEmpty(vjs_parse_exiftool_json('{bad')['errors']);

        // MediaInfo: multiple Menu tracks accumulate chapters, version="0.2" allowed, Rotation 0 & 180, empty XML error
        $miMultiMenu = vjs_parse_mediainfo_xml(<<<'XML'
<MediaInfo version="0.2"><media>
  <track type="Video"><Rotation>0.000</Rotation></track>
  <track type="Menu"><_00_00_00_000>A</_00_00_00_000></track>
  <track type="Menu"><extra><_00_01_00_000>B</_00_01_00_000><_00_02_00_000>C</_00_02_00_000></extra></track>
</media></MediaInfo>
XML);
        self::assertSame([], $miMultiMenu['errors']);
        self::assertSame('3', $miMultiMenu['exif']['Chapters']);
        self::assertSame(0, $miMultiMenu['exif']['rotation']);
        self::assertNotEmpty(vjs_parse_mediainfo_xml('')['errors']);
    }
}
