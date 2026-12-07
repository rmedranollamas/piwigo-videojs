<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Metadata;

use PiwigoVideoJs\Security\ProcessRunner;
use RuntimeException;
use SimpleXMLElement;

/**
 * Tertiary video metadata extractor backed by MediaInfo XML output.
 * Supports both modern MediaInfo 18+ (<media>, duration in seconds) and legacy MediaInfo < 18
 * (<File>, duration in ms), strictly reads XML child nodes (never XML attributes), and guarantees
 * scalar-only output with zero SimpleXMLElement leaks.
 */
final class MediainfoExtractor implements MetadataExtractorInterface
{
    public function __construct(
        private readonly ?string $binaryPath = null,
        private readonly int $timeoutSeconds = 30,
    ) {}

    public function getName(): string
    {
        return 'mediainfo';
    }

    public function getBinaryPath(): ?string
    {
        return $this->binaryPath;
    }

    public function isAvailable(): bool
    {
        if (!class_exists(SimpleXMLElement::class)) {
            return false;
        }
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
        return $this->extractWithWarnings($localVideoPath)['metadata'];
    }

    /**
     * Extracts metadata along with any non-fatal MediaInfo XML version warnings.
     *
     * @return array{metadata: VideoMetadata, warnings: list<string>}
     * @throws RuntimeException on unrecoverable MediaInfo execution or XML parse failure
     */
    public function extractWithWarnings(string $localVideoPath): array
    {
        if (!class_exists(SimpleXMLElement::class)) {
            throw new RuntimeException(
                function_exists('l10n') ? \l10n('SYNC_MEDIAINFO_ERROR') : 'PHP SimpleXMLElement extension is not available'
            );
        }
        if ($this->binaryPath === null || trim($this->binaryPath) === '') {
            throw new RuntimeException('MediaInfo binary is not configured');
        }

        $res = ProcessRunner::probeWithMediaInfo($this->binaryPath, $localVideoPath, $this->timeoutSeconds);
        if (!$res->succeeded() || trim($res->stdout) === '') {
            $detail = $res->error !== null && $res->error !== '' ? ' (' . $res->error . ')' : '';
            throw new RuntimeException('MediaInfo error reading file: ' . basename($localVideoPath) . $detail);
        }

        return self::parseXmlWithWarnings($res->stdout, basename($localVideoPath));
    }

    /**
     * Safely reads a SimpleXMLElement child element (or MediaInfo 2.0 <extra> child element)
     * as a trimmed UTF-8 string. Never reads XML attributes and never leaks SimpleXMLElement objects.
     */
    public static function readField(?SimpleXMLElement $node, string $name): ?string
    {
        if ($node === null) {
            return null;
        }
        if (isset($node->{$name})) {
            $val = trim((string) $node->{$name});
            if ($val !== '') {
                return $val;
            }
        }
        if (isset($node->extra) && isset($node->extra->{$name})) {
            $val = trim((string) $node->extra->{$name});
            if ($val !== '') {
                return $val;
            }
        }
        return null;
    }

    /**
     * Pure, directly unit-testable MediaInfo XML parser returning a canonical VideoMetadata object.
     *
     * @throws RuntimeException on empty, malformed, or unsupported MediaInfo XML
     */
    public static function parseXml(string $xml, string $filenameLabel = ''): VideoMetadata
    {
        return self::parseXmlWithWarnings($xml, $filenameLabel)['metadata'];
    }

    /**
     * Pure MediaInfo XML parser returning VideoMetadata plus any non-fatal XML version warnings.
     *
     * @return array{metadata: VideoMetadata, warnings: list<string>}
     * @throws RuntimeException on empty, malformed, or unsupported MediaInfo XML
     */
    public static function parseXmlWithWarnings(string $xml, string $filenameLabel = ''): array
    {
        $parsed = self::parseInternal($xml, $filenameLabel);
        if ($parsed['errors'] !== []) {
            throw new RuntimeException(implode('; ', $parsed['errors']));
        }
        return [
            'metadata' => $parsed['metadata'],
            'warnings' => $parsed['warnings'],
        ];
    }

    /**
     * Pure MediaInfo XML parser returning the legacy `['exif', 'warnings', 'errors']` array structure.
     *
     * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
     */
    public static function parseRawToArray(string $xml, string $filenameLabel = ''): array
    {
        $parsed = self::parseInternal($xml, $filenameLabel);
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
    public static function probeFileToArray(string $mediainfoBin, string $localVideoPath, int $timeoutSeconds = 30): array
    {
        if (!class_exists(SimpleXMLElement::class)) {
            $warning = function_exists('l10n') ? \l10n('SYNC_MEDIAINFO_ERROR') : 'SYNC_MEDIAINFO_ERROR';
            return ['exif' => [], 'warnings' => [$warning], 'errors' => []];
        }

        $res = ProcessRunner::probeWithMediaInfo($mediainfoBin, $localVideoPath, $timeoutSeconds);
        if (!$res->succeeded() || trim($res->stdout) === '') {
            $detail = $res->error !== null && $res->error !== '' ? ' (' . $res->error . ')' : '';
            return [
                'exif' => [],
                'warnings' => [],
                'errors' => ['MediaInfo error reading file: ' . basename($localVideoPath) . $detail],
            ];
        }

        return self::parseRawToArray($res->stdout, basename($localVideoPath));
    }

    /**
     * @return array{metadata: VideoMetadata, warnings: list<string>, errors: list<string>}
     */
    private static function parseInternal(string $xml, string $filenameLabel = ''): array
    {
        $warnings = [];
        $errors = [];

        if (!class_exists(SimpleXMLElement::class)) {
            $warnings[] = function_exists('l10n') ? \l10n('SYNC_MEDIAINFO_ERROR') : 'SYNC_MEDIAINFO_ERROR';
            return ['metadata' => new VideoMetadata(), 'warnings' => $warnings, 'errors' => $errors];
        }

        $labelSuffix = $filenameLabel !== '' ? ' for file: ' . $filenameLabel : '';
        if (trim($xml) === '') {
            $errors[] = 'MediaInfo returned empty XML' . $labelSuffix;
            return ['metadata' => new VideoMetadata(), 'warnings' => $warnings, 'errors' => $errors];
        }

        $prevErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);

        if (!($doc instanceof SimpleXMLElement) || (!isset($doc->media) && !isset($doc->File))) {
            $errors[] = 'MediaInfo error reading XML' . $labelSuffix;
            return ['metadata' => new VideoMetadata(), 'warnings' => $warnings, 'errors' => $errors];
        }

        if (isset($doc['version'])) {
            $xmlVersion = trim((string) $doc['version']);
            if ($xmlVersion === '0.1') {
                $warnings[] = 'Please use at least MediaInfo version 0.7.87 or higher due to known XML version bug (#1002).';
            } elseif ($xmlVersion === '0.7.72') {
                $errors[] = 'Please DO NOT use MediaInfo version 0.7.72 due to known broken XML output (#886).';
                return ['metadata' => new VideoMetadata(), 'warnings' => $warnings, 'errors' => $errors];
            } elseif (
                $xmlVersion !== ''
                && !in_array($xmlVersion, ['0.1', '0.2', '2.0'], true)
                && version_compare($xmlVersion, '0.7.64', '<')
            ) {
                $errors[] = 'Please use at least MediaInfo version 0.7.64 or higher, not ' . $xmlVersion . '.';
                return ['metadata' => new VideoMetadata(), 'warnings' => $warnings, 'errors' => $errors];
            }
        }

        $isLegacySchema = !isset($doc->media);
        $tracks = $isLegacySchema ? $doc->File->track : $doc->media->track;
        $general = null;
        $video = null;
        $audio = null;
        $audioLanguages = [];
        $subtitleLanguages = [];
        $totalChapters = 0;

        if ($tracks instanceof SimpleXMLElement) {
            foreach ($tracks as $track) {
                $type = isset($track['type']) ? (string) $track['type'] : '';
                if ($type === 'General' && $general === null) {
                    $general = $track;
                } elseif ($type === 'Video' && $video === null) {
                    $video = $track;
                } elseif ($type === 'Audio') {
                    if ($audio === null) {
                        $audio = $track;
                    }
                    $audioLanguages[] = MetadataFormatter::firstText($track, ['Language']);
                } elseif ($type === 'Text') {
                    $subtitleLanguages[] = MetadataFormatter::firstText($track, ['Language']);
                } elseif ($type === 'Menu') {
                    $children = $track->children();
                    if ($children instanceof SimpleXMLElement) {
                        foreach ($children as $name => $child) {
                            if (preg_match('/^_\d\d_\d\d_\d\d_\d+$/', (string) $name) === 1) {
                                $totalChapters++;
                            }
                        }
                    }
                    if (isset($track->extra)) {
                        $extraChildren = $track->extra->children();
                        if ($extraChildren instanceof SimpleXMLElement) {
                            foreach ($extraChildren as $name => $child) {
                                if (preg_match('/^_\d\d_\d\d_\d\d_\d+$/', (string) $name) === 1) {
                                    $totalChapters++;
                                }
                            }
                        }
                    }
                }
            }
        }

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

        if ($totalChapters > 0) {
            $extended['Chapters'] = (string) $totalChapters;
        }

        if (($fileSize = self::readField($general, 'FileSize')) !== null && is_numeric($fileSize)) {
            $sizeBytes = (float) $fileSize;
            $filesizeKb = max(0, (int) round($sizeBytes / 1024.0));
            $extended['FileSize'] = MetadataFormatter::formatBytes($sizeBytes);
        }
        if (($widthStr = self::readField($video, 'Width')) !== null && is_numeric($widthStr)) {
            $width = (int) $widthStr;
        }
        if (($heightStr = self::readField($video, 'Height')) !== null && is_numeric($heightStr)) {
            $height = (int) $heightStr;
        }
        if (($rotationStr = self::readField($video, 'Rotation')) !== null && is_numeric($rotationStr)) {
            // MediaInfo reports CW degrees -> normalize to Piwigo's native CCW rotation code (0..3)
            $rotationCodeCcw = MetadataFormatter::normalizeRotationToPiwigoCcw((float) $rotationStr, true);
        }

        $parsedDate = MetadataFormatter::parseSafeDate(self::readField($general, 'Recorded_Date'));
        if ($parsedDate === null) {
            $parsedDate = MetadataFormatter::parseSafeDate(self::readField($general, 'Encoded_Date'));
        }
        if ($parsedDate !== null) {
            $dateCreationUtc = $parsedDate;
        }

        $gps = self::readField($general, 'xyz') ?? self::readField($general, 'comapplequicktimelocationISO6709');
        if ($gps !== null) {
            $parsedGps = MetadataFormatter::parseIso6709($gps);
            if ($parsedGps !== null) {
                $latitude = $parsedGps['lat'];
                $longitude = $parsedGps['lon'];
                if ($parsedGps['alt'] !== null) {
                    $extended['GPSAltitude'] = $parsedGps['alt'];
                }
            }
        }

        // Author, name, comment, and tags
        foreach (['Author', 'Artist', 'Performer', 'comapplequicktimeauthor'] as $authorTag) {
            $authorVal = self::readField($general, $authorTag);
            if ($authorVal !== null) {
                $author = $authorVal;
                break;
            }
        }
        if ($general !== null) {
            if (($titleVal = MetadataFormatter::firstText($general, ['Title', 'Movie'])) !== '') {
                $title = $titleVal;
            }
            if (($commentVal = MetadataFormatter::firstText($general, ['Description', 'Comment'])) !== '') {
                $comment = $commentVal;
            }
            $rawKeywords = MetadataFormatter::firstText($general, ['Keywords']);
            if ($rawKeywords !== '') {
                $tags = MetadataFormatter::splitKeywords($rawKeywords);
            }
        }

        // General VideoJS fields
        if (($format = self::readField($general, 'Format')) !== null) {
            $extended['FileType'] = $format;
        }
        if (($mime = self::readField($general, 'InternetMediaType')) !== null) {
            $extended['MIMEtype'] = $mime;
        }
        if (($durationStr = self::readField($general, 'Duration')) !== null && is_numeric($durationStr)) {
            // Legacy MediaInfo < 18 (<File>) outputs milliseconds; modern <media> outputs seconds
            $durSec = $isLegacySchema ? ((float) $durationStr) / 1000.0 : (float) $durationStr;
            if ($durSec > 0.0 && is_finite($durSec)) {
                $durationSeconds = round($durSec, 3);
            }
        }
        if (($overallBitrate = self::readField($general, 'OverallBitRate')) !== null && is_numeric($overallBitrate)) {
            $extended['AvgBitrate'] = MetadataFormatter::formatBitRate((float) $overallBitrate);
        }
        if (($darStr = self::readField($video, 'DisplayAspectRatio_String')) !== null) {
            $extended['AspectRatio'] = $darStr;
        } elseif (($dar = self::readField($video, 'DisplayAspectRatio')) !== null) {
            $extended['AspectRatio'] = $dar;
        }

        // Video
        if (($videoBitrate = self::readField($video, 'BitRate')) !== null) {
            $extended['VideoBitrate'] = $videoBitrate;
        }
        if (($frameRate = self::readField($video, 'FrameRate')) !== null) {
            $fps = MetadataFormatter::parseRational($frameRate);
            if ($fps !== null && $fps > 0.0 && $fps <= 1000.0) {
                $extended['VideoFrameRate'] = round($fps, 2) . ' fps';
            }
        }
        if (($videoCodecId = self::readField($video, 'CodecID')) !== null) {
            $extended['VideoCodecID'] = $videoCodecId;
        }
        if (($videoCodecInfo = self::readField($video, 'CodecID_Info')) !== null) {
            $extended['VideoCodecInfo'] = $videoCodecInfo;
        }

        // Audio
        if (($audioCodecId = self::readField($audio, 'CodecID')) !== null) {
            $extended['AudioCodecID'] = $audioCodecId;
        }
        if (($audioCodecInfo = self::readField($audio, 'Format_Info')) !== null) {
            $extended['AudioCodecInfo'] = $audioCodecInfo;
        }
        if (($channels = self::readField($audio, 'Channel_s_') ?? self::readField($audio, 'Channels')) !== null) {
            $extended['AudioChannels'] = $channels;
        }
        if (($samplingRate = self::readField($audio, 'SamplingRate')) !== null && is_numeric($samplingRate)) {
            $extended['AudioSampleRate'] = round(((float) $samplingRate) / 1000.0, 2) . ' kHz';
        }

        // Display tags
        foreach (['Title', 'Genre', 'Artist', 'Description', 'Copyright'] as $tag) {
            if (($val = self::readField($general, $tag)) !== null) {
                $extended[$tag] = $val;
            }
        }

        // Video details
        if ($video !== null) {
            if (($profile = MetadataFormatter::firstText($video, ['Format_Profile'])) !== '') {
                $extended['VideoProfile'] = $profile;
                if (($level = MetadataFormatter::firstText($video, ['Format_Level'])) !== '' && !str_contains($profile, '@')) {
                    $extended['VideoProfile'] .= ' @ L' . $level;
                }
            }
            if (($val = MetadataFormatter::firstText($video, ['ChromaSubsampling'])) !== '') {
                $extended['ChromaSubsampling'] = $val;
            }
            if (($val = MetadataFormatter::firstText($video, ['BitDepth'])) !== '') {
                $extended['VideoBitDepth'] = $val;
            }
            if (($val = MetadataFormatter::firstText($video, ['ScanType'])) !== '') {
                $extended['ScanType'] = $val;
            }
            if (($val = MetadataFormatter::firstText($video, ['colour_primaries'])) !== '') {
                $extended['ColorPrimaries'] = $val;
            }
            if (($val = MetadataFormatter::firstText($video, ['transfer_characteristics'])) !== '') {
                $extended['TransferCharacteristics'] = $val;
            }
            if (($val = MetadataFormatter::firstText($video, ['matrix_coefficients'])) !== '') {
                $extended['MatrixCoefficients'] = $val;
            }
            $hdrFormat = MetadataFormatter::firstText($video, ['HDR_Format']);
            if ($hdrFormat !== '') {
                $extended['HDR'] = $hdrFormat;
            } elseif (($hdr = MetadataFormatter::hdrLabel($extended['TransferCharacteristics'] ?? '')) !== '') {
                $extended['HDR'] = $hdr;
            }
        }

        if ($audioLanguages !== []) {
            $extended['AudioTracks'] = MetadataFormatter::trackSummary($audioLanguages);
        }
        if ($subtitleLanguages !== []) {
            $extended['SubtitleTracks'] = MetadataFormatter::trackSummary($subtitleLanguages);
        }

        // Camera & software
        if (($make = self::readField($general, 'Make') ?? self::readField($general, 'comapplequicktimemake')) !== null) {
            $extended['Make'] = $make;
        }
        if (($model = self::readField($general, 'Model') ?? self::readField($general, 'comapplequicktimemodel')) !== null) {
            $extended['Model'] = $model;
        }
        if (($software = self::readField($general, 'comapplequicktimesoftware')) !== null && isset($extended['Model'])) {
            $extended['Model'] .= ' ' . $software;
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
