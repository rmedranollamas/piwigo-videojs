<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Metadata;

use PiwigoVideoJs\Security\ProcessRunner;
use RuntimeException;

/**
 * Secondary video metadata extractor backed by ExifTool (-struct -n -json) output.
 * Handles XMP rational Duration structs, IPTC LocationShown flattening, CW->CCW rotation
 * normalization, UTC dates, and GPS/altitude reference signs cleanly.
 */
final class ExiftoolExtractor implements MetadataExtractorInterface
{
    public function __construct(
        private readonly ?string $binaryPath = null,
        private readonly int $timeoutSeconds = 30,
    ) {}

    public function getName(): string
    {
        return 'exiftool';
    }

    public function getBinaryPath(): ?string
    {
        return $this->binaryPath;
    }

    public function isAvailable(): bool
    {
        if ($this->binaryPath === null || trim($this->binaryPath) === '') {
            return false;
        }
        if (!ProcessRunner::isProcOpenAvailable()) {
            return false;
        }
        return is_file($this->binaryPath) && (DIRECTORY_SEPARATOR === '\\' || is_executable($this->binaryPath));
    }

    public function extract(string $localVideoPath): VideoMetadata
    {
        if ($this->binaryPath === null || trim($this->binaryPath) === '') {
            throw new RuntimeException('ExifTool binary is not configured');
        }

        $res = ProcessRunner::probeWithExifTool($this->binaryPath, $localVideoPath, $this->timeoutSeconds);
        if (!$res->succeeded() || trim($res->stdout) === '') {
            $detail = $res->error !== null && $res->error !== '' ? ' (' . $res->error . ')' : '';
            throw new RuntimeException('ExifTool error reading file: ' . basename($localVideoPath) . $detail);
        }

        return self::parseJson($res->stdout, basename($localVideoPath));
    }

    /**
     * Pure, directly unit-testable ExifTool JSON parser returning a canonical VideoMetadata object.
     *
     * @throws RuntimeException on empty or malformed ExifTool JSON
     */
    public static function parseJson(string $json, string $filenameLabel = ''): VideoMetadata
    {
        $parsed = self::parseInternal($json, $filenameLabel);
        if ($parsed['errors'] !== []) {
            throw new RuntimeException(implode('; ', $parsed['errors']));
        }
        return $parsed['metadata'];
    }

    /**
     * Pure ExifTool JSON parser returning the legacy `['exif', 'warnings', 'errors']` array structure.
     *
     * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
     */
    public static function parseRawToArray(string $json, string $filenameLabel = ''): array
    {
        $parsed = self::parseInternal($json, $filenameLabel);
        return [
            'exif' => $parsed['errors'] !== [] ? [] : $parsed['metadata']->toLegacyExifArray(),
            'warnings' => $parsed['warnings'],
            'errors' => $parsed['errors'],
        ];
    }

    /**
     * Probes a local video file via ProcessRunner and returns the legacy `['exif', 'warnings', 'errors']` structure.
     *
     * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
     */
    public static function probeFileToArray(string $exiftoolBin, string $localVideoPath, int $timeoutSeconds = 30): array
    {
        $res = ProcessRunner::probeWithExifTool($exiftoolBin, $localVideoPath, $timeoutSeconds);
        if (!$res->succeeded() || trim($res->stdout) === '') {
            $detail = $res->error !== null && $res->error !== '' ? ' (' . $res->error . ')' : '';
            return [
                'exif' => [],
                'warnings' => [],
                'errors' => ['ExifTool error reading file: ' . basename($localVideoPath) . $detail],
            ];
        }

        return self::parseRawToArray($res->stdout, basename($localVideoPath));
    }

    /**
     * @return array{metadata: VideoMetadata, warnings: list<string>, errors: list<string>}
     */
    private static function parseInternal(string $json, string $filenameLabel = ''): array
    {
        $warnings = [];
        $errors = [];

        $labelSuffix = $filenameLabel !== '' ? ' for file: ' . $filenameLabel : '';
        if (trim($json) === '') {
            $errors[] = 'ExifTool returned empty JSON' . $labelSuffix;
            return ['metadata' => new VideoMetadata(), 'warnings' => $warnings, 'errors' => $errors];
        }

        $output = json_decode($json, true);
        if (!is_array($output) || !isset($output[0]) || !is_array($output[0])) {
            $errors[] = 'ExifTool error decoding JSON' . $labelSuffix;
            return ['metadata' => new VideoMetadata(), 'warnings' => $warnings, 'errors' => $errors];
        }

        /** @var array<string, mixed> $general */
        $general = $output[0];

        $filesizeKb = null;
        $width = null;
        $height = null;
        $rotationCodeCcw = null;
        $durationSeconds = null;
        $dateCreationUtc = null;
        $latitude = null;
        $longitude = null;
        $author = null;
        $title = null;
        $comment = null;
        $tags = [];
        /** @var array<string, string> $extended */
        $extended = [];

        if (isset($general['FileSize']) && is_numeric($general['FileSize'])) {
            $sizeBytes = (float) $general['FileSize'];
            $filesizeKb = max(0, (int) round($sizeBytes / 1024.0));
            $extended['FileSize'] = MetadataFormatter::formatBytes($sizeBytes);
        }
        if (isset($general['ImageWidth']) && is_numeric($general['ImageWidth'])) {
            $width = (int) $general['ImageWidth'];
        }
        if (isset($general['ImageHeight']) && is_numeric($general['ImageHeight'])) {
            $height = (int) $general['ImageHeight'];
        }
        if (isset($general['Rotation']) && is_numeric($general['Rotation'])) {
            // ExifTool reports CW degrees -> normalize to Piwigo's native CCW rotation code (0..3)
            $rotationCodeCcw = MetadataFormatter::normalizeRotationToPiwigoCcw((float) $general['Rotation'], true);
        }

        foreach (['CreationDate', 'MediaCreateDate', 'CreateDate', 'DateTimeOriginal'] as $dateTag) {
            if (isset($general[$dateTag]) && is_scalar($general[$dateTag]) && !is_bool($general[$dateTag])) {
                $parsedDate = MetadataFormatter::parseSafeDate((string) $general[$dateTag]);
                if ($parsedDate !== null) {
                    $dateCreationUtc = $parsedDate;
                    break;
                }
            }
        }

        if (
            isset($general['GPSLatitude'], $general['GPSLongitude'])
            && is_numeric($general['GPSLatitude'])
            && is_numeric($general['GPSLongitude'])
        ) {
            $lat = (float) $general['GPSLatitude'];
            $lon = (float) $general['GPSLongitude'];
            if (
                isset($general['GPSLatitudeRef'])
                && is_scalar($general['GPSLatitudeRef'])
                && stripos(trim((string) $general['GPSLatitudeRef']), 's') === 0
                && $lat > 0.0
            ) {
                $lat = -$lat;
            }
            if (
                isset($general['GPSLongitudeRef'])
                && is_scalar($general['GPSLongitudeRef'])
                && stripos(trim((string) $general['GPSLongitudeRef']), 'w') === 0
                && $lon > 0.0
            ) {
                $lon = -$lon;
            }
            if ($lat >= -90.0 && $lat <= 90.0 && $lon >= -180.0 && $lon <= 180.0) {
                $latitude = $lat == 0.0 ? 0.0 : $lat;
                $longitude = $lon == 0.0 ? 0.0 : $lon;
            }
        }

        // Author, name, comment, and tags
        if (($authorVal = MetadataFormatter::firstText($general, ['Author', 'Artist'])) !== '') {
            $author = $authorVal;
        }
        if (($titleVal = MetadataFormatter::firstText($general, ['Title'])) !== '') {
            $title = $titleVal;
        }
        if (($commentVal = MetadataFormatter::firstText($general, ['Description', 'Comment', 'Synopsis'])) !== '') {
            $comment = $commentVal;
        }
        $rawKeywords = MetadataFormatter::firstText($general, ['Keywords', 'Subject', 'Category']);
        if ($rawKeywords !== '') {
            $tags = MetadataFormatter::splitKeywords($rawKeywords);
        }

        // Place names (City, State, Country): shown as 'Location' (supports nested -struct LocationShown)
        $locationShownEntry = null;
        if (isset($general['LocationShown']) && is_array($general['LocationShown'])) {
            if (isset($general['LocationShown'][0]) && is_array($general['LocationShown'][0])) {
                $locationShownEntry = $general['LocationShown'][0];
            } else {
                $locationShownEntry = $general['LocationShown'];
            }
        }
        $places = [];
        foreach ([
            [['City', 'LocationShownCity'], ['City']],
            [['State', 'Province-State', 'LocationShownProvinceState'], ['ProvinceState', 'State']],
            [['Country', 'Country-PrimaryLocationName', 'LocationShownCountryName'], ['CountryName', 'Country']],
        ] as [$flatNames, $structNames]) {
            $val = MetadataFormatter::firstText($general, $flatNames);
            if ($val === '' && is_array($locationShownEntry)) {
                $val = MetadataFormatter::firstText($locationShownEntry, $structNames);
            }
            if ($val !== '') {
                $places[] = $val;
            }
        }
        if ($places !== []) {
            $extended['Location'] = implode(', ', $places);
        }

        // General VideoJS fields
        if (($fileType = MetadataFormatter::firstText($general, ['FileType'])) !== '') {
            $extended['FileType'] = $fileType;
        }
        if (($mimeType = MetadataFormatter::firstText($general, ['MIMEType'])) !== '') {
            $extended['MIMEtype'] = $mimeType;
        }
        if (isset($general['Duration'])) {
            $durationSeconds = MetadataFormatter::extractDurationSeconds($general['Duration']);
        }
        if ($durationSeconds === null && isset($general['TrackDuration'])) {
            $durationSeconds = MetadataFormatter::extractDurationSeconds($general['TrackDuration']);
        }
        if (isset($general['AvgBitrate']) && is_numeric($general['AvgBitrate'])) {
            $extended['AvgBitrate'] = MetadataFormatter::formatBitRate((float) $general['AvgBitrate']);
        }
        if (isset($general['GPSAltitude']) && is_numeric($general['GPSAltitude'])) {
            $altVal = (float) $general['GPSAltitude'];
            if (
                isset($general['GPSAltitudeRef'])
                && is_scalar($general['GPSAltitudeRef'])
                && ((string) $general['GPSAltitudeRef'] === '1' || stripos((string) $general['GPSAltitudeRef'], 'below') !== false)
            ) {
                $altVal = -abs($altVal);
            }
            $extended['GPSAltitude'] = ($altVal == 0.0 ? 0.0 : $altVal) . ' m';
        }

        // Video
        if (isset($general['VideoFrameRate']) && is_numeric($general['VideoFrameRate'])) {
            $fps = (float) $general['VideoFrameRate'];
            if ($fps > 0.0 && $fps <= 1000.0 && is_finite($fps)) {
                $extended['VideoFrameRate'] = round($fps, 2) . ' fps';
            }
        }
        if (($codecId = MetadataFormatter::firstText($general, ['CompressorID', 'VideoCodecID', 'VideoCodec', 'CodecID'])) !== '') {
            $extended['VideoCodecID'] = $codecId;
        }

        // Audio
        if (($audioCodec = MetadataFormatter::firstText($general, ['AudioFormat'])) !== '') {
            $extended['AudioCodecID'] = $audioCodec;
        }
        if (isset($general['AudioBitsPerSample']) && is_scalar($general['AudioBitsPerSample']) && !is_bool($general['AudioBitsPerSample'])) {
            $val = trim((string) $general['AudioBitsPerSample']);
            if ($val !== '') {
                $extended['AudioBitsPerSample'] = $val;
            }
        }
        if (isset($general['AudioChannels']) && is_scalar($general['AudioChannels']) && !is_bool($general['AudioChannels'])) {
            $val = trim((string) $general['AudioChannels']);
            if ($val !== '') {
                $extended['AudioChannels'] = $val;
            }
        }
        if (isset($general['AudioSampleRate']) && is_numeric($general['AudioSampleRate'])) {
            $extended['AudioSampleRate'] = round(((float) $general['AudioSampleRate']) / 1000.0, 2) . ' kHz';
        }

        // Display tags (flattened safely across -struct XMP arrays)
        foreach (['Title', 'Genre', 'Artist', 'Description', 'Copyright'] as $tag) {
            if (($val = MetadataFormatter::firstText($general, [$tag])) !== '') {
                $extended[$tag] = $val;
            }
        }

        // Color (QuickTime nclc/nclx ITU-T H.273 codes; skip code 2 Unspecified)
        $colorNames = [
            'ColorPrimaries' => [1 => 'BT.709', 5 => 'BT.601 PAL', 6 => 'BT.601 NTSC', 9 => 'BT.2020', 12 => 'Display P3'],
            'TransferCharacteristics' => [1 => 'BT.709', 13 => 'sRGB', 14 => 'BT.2020', 15 => 'BT.2020', 16 => 'SMPTE ST 2084 (PQ)', 18 => 'ARIB STD-B67 (HLG)'],
            'MatrixCoefficients' => [1 => 'BT.709', 5 => 'BT.601', 6 => 'BT.601', 9 => 'BT.2020 non-constant', 10 => 'BT.2020 constant'],
        ];
        foreach ($colorNames as $colorTag => $names) {
            if (isset($general[$colorTag]) && is_scalar($general[$colorTag]) && !is_bool($general[$colorTag])) {
                $rawStr = trim((string) $general[$colorTag]);
                $rawLc = strtolower($rawStr);
                if ($rawStr === '' || $rawStr === '2' || in_array($rawLc, ['unknown', 'unspecified', 'reserved'], true)) {
                    continue;
                }
                $extended[$colorTag] = ctype_digit($rawStr) && isset($names[(int) $rawStr])
                    ? $names[(int) $rawStr]
                    : $rawStr;
            }
        }
        if (isset($general['TransferCharacteristics']) && is_scalar($general['TransferCharacteristics']) && !is_bool($general['TransferCharacteristics'])) {
            if (($hdr = MetadataFormatter::hdrLabel((string) $general['TransferCharacteristics'])) !== '') {
                $extended['HDR'] = $hdr;
            }
        }

        // Camera & software
        foreach (['Make', 'Model', 'Software'] as $camKey) {
            if (($val = MetadataFormatter::firstText($general, [$camKey])) !== '') {
                $extended[$camKey] = $val;
            }
        }

        return [
            'metadata' => new VideoMetadata(
                filesizeKb: $filesizeKb,
                width: $width,
                height: $height,
                rotationCodeCcw: $rotationCodeCcw,
                durationSeconds: $durationSeconds,
                dateCreationUtc: $dateCreationUtc,
                latitude: $latitude,
                longitude: $longitude,
                author: $author,
                title: $title,
                comment: $comment,
                tags: $tags,
                extendedFields: $extended,
            ),
            'warnings' => $warnings,
            'errors' => $errors,
        ];
    }
}
