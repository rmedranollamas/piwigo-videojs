<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase2;

use LogicException;
use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Config\SyncOptions;
use PiwigoVideoJs\Metadata\VideoMetadata;
use PiwigoVideoJs\Sync\ArtifactCleaner;
use PiwigoVideoJs\Sync\PosterExtractor;
use PiwigoVideoJs\Sync\ThumbnailExtractor;
use PiwigoVideoJs\Sync\VideoSyncCoordinator;
use PiwigoVideoJs\Sync\VideoSyncResult;
use PiwigoVideoJs\Sync\VideoSyncState;
use RuntimeException;

final class SyncStateMachineTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        PiwigoTestStubs::reset();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir() . '/vjs_p2_sync_' . bin2hex(random_bytes(6));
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
        unset($GLOBALS['logger']);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        @chmod($dir, 0775);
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
                @chmod($path, 0664);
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

    private function createJpeg(string $path, int $w, int $h): void
    {
        $im = imagecreatetruecolor($w, $h);
        self::assertNotFalse($im);
        $bg = imagecolorallocate($im, 40, 110, 210);
        self::assertNotFalse($bg);
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, $bg);
        self::assertTrue(imagejpeg($im, $path, 90));
        imagedestroy($im);
    }

    private function createTransparentPng(string $path, int $w, int $h): void
    {
        $im = imagecreatetruecolor($w, $h);
        self::assertNotFalse($im);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $transparent = imagecolorallocatealpha($im, 0, 0, 0, 127);
        $opaque = imagecolorallocatealpha($im, 20, 90, 200, 0);
        self::assertNotFalse($transparent);
        self::assertNotFalse($opaque);
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, $opaque);
        imagesetpixel($im, 0, 0, $transparent);
        self::assertTrue(imagepng($im, $path));
        imagedestroy($im);
    }

    private function buildSyntheticPngHeader(int $width, int $height): string
    {
        $sig = "\x89PNG\r\n\x1a\n";
        $ihdrData = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
        $ihdr = pack('N', 13) . 'IHDR' . $ihdrData . pack('N', crc32('IHDR' . $ihdrData));
        $iend = pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));
        return $sig . $ihdr . $iend;
    }

    public function testVideoSyncStateExhaustiveLegalAndIllegalTransitions(): void
    {
        $expectedAllowed = [
            VideoSyncState::Unsynced->value => [
                VideoSyncState::Probing,
                VideoSyncState::Failed,
            ],
            VideoSyncState::Probing->value => [
                VideoSyncState::ExtractingPoster,
                VideoSyncState::AdoptingPoster,
                VideoSyncState::GeneratingThumbs,
                VideoSyncState::Committing,
                VideoSyncState::Simulated,
                VideoSyncState::Failed,
            ],
            VideoSyncState::ExtractingPoster->value => [
                VideoSyncState::AdoptingPoster,
                VideoSyncState::GeneratingThumbs,
                VideoSyncState::Committing,
                VideoSyncState::Failed,
            ],
            VideoSyncState::AdoptingPoster->value => [
                VideoSyncState::GeneratingThumbs,
                VideoSyncState::Committing,
                VideoSyncState::Failed,
            ],
            VideoSyncState::GeneratingThumbs->value => [
                VideoSyncState::Committing,
                VideoSyncState::Failed,
            ],
            VideoSyncState::Committing->value => [
                VideoSyncState::Synced,
                VideoSyncState::Failed,
            ],
            VideoSyncState::Synced->value => [],
            VideoSyncState::Simulated->value => [],
            VideoSyncState::Failed->value => [],
        ];

        $allStates = VideoSyncState::cases();
        self::assertCount(9, $allStates);

        foreach ($allStates as $from) {
            $legalTargets = $expectedAllowed[$from->value];
            self::assertSame($legalTargets === [], $from->isTerminal(), "Terminal mismatch for {$from->value}");

            foreach ($allStates as $to) {
                $shouldAllow = in_array($to, $legalTargets, true);
                self::assertSame(
                    $shouldAllow,
                    $from->canTransitionTo($to),
                    "Transition {$from->value} -> {$to->value} expectation mismatch"
                );

                if ($shouldAllow) {
                    self::assertSame($to, $from->assertTransition($to));
                } else {
                    try {
                        $from->assertTransition($to);
                        self::fail("Expected LogicException for illegal transition {$from->value} -> {$to->value}");
                    } catch (LogicException $e) {
                        self::assertStringContainsString($from->value, $e->getMessage());
                        self::assertStringContainsString($to->value, $e->getMessage());
                    }
                }
            }
        }
    }

    public function testCoordinatorSyncedLifecycleWithMetadataPosterOverlayAndThumbnails(): void
    {
        $binDir = $this->tmpDir . '/full_bins';
        $seedJpg = $this->tmpDir . '/seed_frame.jpg';
        $this->createJpeg($seedJpg, 120, 80);

        $ffprobeJson = json_encode([
            'format' => [
                'size' => '20480',
                'duration' => '10.0',
                'tags' => [
                    'title' => '<b>Mountain</b> Ride',
                    'author' => 'Jane',
                    'description' => '<script>x</script>Alps trail',
                    'keywords' => "alps, ~~42~~, O'Neil' OR 1=1",
                    'location' => '+46.5197+006.6323/',
                ],
            ],
            'streams' => [
                ['codec_type' => 'video', 'width' => 1920, 'height' => 1080, 'avg_frame_rate' => '30/1'],
            ],
        ], JSON_THROW_ON_ERROR);

        $ffprobeBin = $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'cat <<\'EOF\'' . "\n" . $ffprobeJson . "\nEOF\n"
        );
        $ffmpegBin = $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'for last; do :; done' . "\n"
            . 'cp ' . escapeshellarg($seedJpg) . ' "$last"' . "\n"
            . 'exit 0'
        );

        $vidDir = $this->tmpDir . '/full_vid';
        mkdir($vidDir, 0775, true);
        $videoFile = $vidDir . '/ride.mp4';
        file_put_contents($videoFile, 'mp4-bytes');

        $coordinator = new VideoSyncCoordinator(tablePrefix: 'piwigo_');
        $opts = new SyncOptions(
            metadata: true,
            representative: true,
            poster: true,
            postersec: 2.0,
            output: 'jpg',
            posteroverlay: true,
            posteroverwrite: true,
            thumb: true,
            thumbsec: 5,
            thumboverwrite: true,
            simulate: false,
        );

        $result = $coordinator->syncVideo(
            ['id' => 701, 'file' => 'ride.mp4', 'path' => $videoFile, 'representative_ext' => null],
            $opts,
            ['ffprobe' => $ffprobeBin, 'ffmpeg' => $ffmpegBin, 'exiftool' => null, 'mediainfo' => null],
            ['allow_html_in_metadata' => false]
        );

        self::assertInstanceOf(VideoSyncResult::class, $result);
        self::assertSame(701, $result->imageId);
        self::assertSame(VideoSyncState::Synced, $result->state);
        self::assertTrue($result->succeeded());
        self::assertFalse($result->isFailed());
        self::assertSame([
            VideoSyncState::Unsynced,
            VideoSyncState::Probing,
            VideoSyncState::ExtractingPoster,
            VideoSyncState::GeneratingThumbs,
            VideoSyncState::Committing,
            VideoSyncState::Synced,
        ], $result->transitions);

        self::assertSame([], $result->errors);
        self::assertTrue($result->metadataUpdated);
        self::assertTrue($result->posterCreated);
        self::assertSame(2, $result->thumbsCreated);
        self::assertCount(2, $result->thumbs);
        self::assertSame('jpg', $result->representativeExt);
        self::assertInstanceOf(VideoMetadata::class, $result->metadata);
        self::assertSame(1920, $result->metadata->width);
        self::assertSame(1080, $result->metadata->height);

        $posterPath = $vidDir . '/pwg_representative/ride.jpg';
        self::assertSame($posterPath, $result->posterPath);
        self::assertFileExists($posterPath);
        $posterSize = getimagesize($posterPath);
        self::assertIsArray($posterSize);
        self::assertGreaterThan(120, $posterSize[0], 'GD film-frame overlay must enlarge poster width');
        self::assertGreaterThan(80, $posterSize[1], 'GD film-frame overlay must enlarge poster height');

        self::assertFileExists($vidDir . '/pwg_representative/ride-th_0.jpg');
        self::assertFileExists($vidDir . '/pwg_representative/ride-th_5.jpg');
        self::assertFileDoesNotExist($vidDir . '/pwg_representative/ride-th_10.jpg');

        // Verify SEC-MISSED-001 tag sanitization + DB commits + derivative invalidation
        self::assertCount(1, PiwigoTestStubs::$tagIdsCalls);
        self::assertDoesNotMatchRegularExpression('/~~\d+~~/', PiwigoTestStubs::$tagIdsCalls[0]['rawTags']);
        self::assertStringContainsString("O\\'Neil\\' OR 1=1", PiwigoTestStubs::$tagIdsCalls[0]['rawTags']);
        self::assertCount(1, PiwigoTestStubs::$addTagsCalls);
        self::assertSame([701], PiwigoTestStubs::$addTagsCalls[0]['imageIds']);
        self::assertCount(1, PiwigoTestStubs::$deletedDerivatives);

        $joinedSql = implode("\n", PiwigoTestStubs::$queries);
        self::assertStringContainsString('UPDATE piwigo_images SET ', $joinedSql);
        self::assertStringContainsString('INSERT INTO piwigo_image_videojs', $joinedSql);
        self::assertStringContainsString("SET `representative_ext`='jpg' WHERE `id`=701", $joinedSql);
        self::assertStringNotContainsString('<script>', $joinedSql);
        self::assertStringNotContainsString('<b>Mountain</b>', $joinedSql);
    }

    public function testCoordinatorSimulatedLifecyclePerformsZeroMutations(): void
    {
        $binDir = $this->tmpDir . '/sim_bins';
        $ffmpegTouched = $this->tmpDir . '/ffmpeg_touched';

        $ffprobeBin = $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'printf \'{"format":{"size":"8192","duration":"8.0","tags":{"title":"Dry Run"}},"streams":[{"codec_type":"video","width":640,"height":360}]}\''
        );
        $ffmpegBin = $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'touch ' . escapeshellarg($ffmpegTouched) . "\n"
            . 'exit 0'
        );

        $vidDir = $this->tmpDir . '/sim_vid';
        mkdir($vidDir, 0775, true);
        $videoFile = $vidDir . '/dry.mp4';
        file_put_contents($videoFile, 'mp4');

        $coordinator = new VideoSyncCoordinator(tablePrefix: 'piwigo_');
        $opts = new SyncOptions(
            metadata: true,
            representative: true,
            poster: true,
            postersec: 1.0,
            posteroverwrite: true,
            thumb: true,
            thumbsec: 4,
            thumboverwrite: true,
            simulate: true,
        );

        $result = $coordinator->syncVideo(
            ['id' => 702, 'file' => 'dry.mp4', 'path' => $videoFile, 'representative_ext' => null],
            $opts,
            ['ffprobe' => $ffprobeBin, 'ffmpeg' => $ffmpegBin, 'exiftool' => null, 'mediainfo' => null],
            []
        );

        self::assertSame(VideoSyncState::Simulated, $result->state);
        self::assertTrue($result->isSimulated());
        self::assertTrue($result->succeeded());
        self::assertSame([
            VideoSyncState::Unsynced,
            VideoSyncState::Probing,
            VideoSyncState::Simulated,
        ], $result->transitions);
        self::assertFalse($result->metadataUpdated);
        self::assertFalse($result->posterCreated);
        self::assertSame(0, $result->thumbsCreated);
        self::assertInstanceOf(VideoMetadata::class, $result->metadata);
        self::assertSame([], $result->errors);

        self::assertDirectoryDoesNotExist($vidDir . '/pwg_representative');
        self::assertFileDoesNotExist($ffmpegTouched);
        self::assertSame([], PiwigoTestStubs::$queries);
        self::assertSame([], PiwigoTestStubs::$deletedDerivatives);
        self::assertSame([], PiwigoTestStubs::$tagIdsCalls);
    }

    public function testCoordinatorFailedLifecycleRollsBackAllStagedTempFilesAcrossPhases(): void
    {
        $binDir = $this->tmpDir . '/rollback_bins';
        $counterFile = $this->tmpDir . '/ffmpeg_call_count';

        $ffprobeBin = $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'printf \'{"format":{"size":"8192","duration":"10.0"},"streams":[{"codec_type":"video","width":640,"height":360}]}\''
        );
        // Call 1 (poster) succeeds into tmp; Call 2 (thumb 0s) succeeds into tmp; Call 3 (thumb 5s) FAILS!
        $ffmpegBin = $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'c=0; if [ -f ' . escapeshellarg($counterFile) . ' ]; then c=$(cat ' . escapeshellarg($counterFile) . '); fi' . "\n"
            . 'c=$((c + 1)); echo "$c" > ' . escapeshellarg($counterFile) . "\n"
            . 'for last; do :; done' . "\n"
            . 'if [ "$c" -eq 3 ]; then exit 1; fi' . "\n"
            . 'printf "STAGED-BYTES-$c" > "$last"' . "\n"
            . 'exit 0'
        );

        $vidDir = $this->tmpDir . '/rb_vid';
        $repDir = $vidDir . '/pwg_representative';
        mkdir($repDir, 0775, true);
        $videoFile = $vidDir . '/atomic.mp4';
        file_put_contents($videoFile, 'mp4');
        file_put_contents($repDir . '/atomic.jpg', 'EXISTING-GOOD-POSTER');
        file_put_contents($repDir . '/atomic-th_0.jpg', 'EXISTING-GOOD-THUMB');

        $coordinator = new VideoSyncCoordinator(tablePrefix: 'piwigo_');
        $opts = new SyncOptions(
            metadata: true,
            representative: false,
            poster: true,
            postersec: 1.0,
            posteroverwrite: true,
            thumb: true,
            thumbsec: 5,
            thumboverwrite: true,
            simulate: false,
        );

        $result = $coordinator->syncVideo(
            ['id' => 703, 'file' => 'atomic.mp4', 'path' => $videoFile, 'representative_ext' => 'jpg'],
            $opts,
            ['ffprobe' => $ffprobeBin, 'ffmpeg' => $ffmpegBin, 'exiftool' => null, 'mediainfo' => null],
            []
        );

        self::assertSame(VideoSyncState::Failed, $result->state);
        self::assertTrue($result->isFailed());
        self::assertSame([
            VideoSyncState::Unsynced,
            VideoSyncState::Probing,
            VideoSyncState::ExtractingPoster,
            VideoSyncState::GeneratingThumbs,
            VideoSyncState::Failed,
        ], $result->transitions);
        self::assertNotEmpty($result->errors);
        self::assertFalse($result->posterCreated);
        self::assertSame(0, $result->thumbsCreated);
        self::assertFalse($result->metadataUpdated);

        // Existing artifacts untouched AND all staged temp files from BOTH poster & thumb #1 rolled back!
        self::assertSame('EXISTING-GOOD-POSTER', file_get_contents($repDir . '/atomic.jpg'));
        self::assertSame('EXISTING-GOOD-THUMB', file_get_contents($repDir . '/atomic-th_0.jpg'));
        self::assertSame([], PiwigoTestStubs::$queries, 'No DB writes must run when staging fails before Committing');
        foreach (scandir($repDir) ?: [] as $entry) {
            self::assertStringNotContainsString('.vjs.tmp.', $entry, 'All staged tmp files must be purged on rollback');
        }

        // Subcase B: Missing/remote file fails immediately from Unsynced -> Failed
        $missingRes = $coordinator->syncVideo(
            ['id' => 704, 'file' => 'gone.mp4', 'path' => $vidDir . '/does_not_exist.mp4', 'representative_ext' => null],
            $opts,
            ['ffprobe' => $ffprobeBin, 'ffmpeg' => $ffmpegBin],
            []
        );
        self::assertSame(VideoSyncState::Failed, $missingRes->state);
        self::assertSame([VideoSyncState::Unsynced, VideoSyncState::Failed], $missingRes->transitions);
        self::assertSame([], $missingRes->syncInfos);

        // Subcase C: DB failure during Committing rolls back staged poster tmp & transitions Committing -> Failed
        PiwigoTestStubs::reset();
        @unlink($counterFile);
        $okFfmpeg = $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'for last; do :; done' . "\n"
            . 'printf "NEW-POSTER" > "$last"' . "\n"
            . 'exit 0'
        );
        PiwigoTestStubs::$queryHandler = static function (string $sql): array {
            throw new RuntimeException('Simulated DB outage during commit');
        };
        $dbFailRes = $coordinator->syncVideo(
            ['id' => 705, 'file' => 'atomic.mp4', 'path' => $videoFile, 'representative_ext' => 'jpg'],
            new SyncOptions(metadata: true, representative: false, poster: true, posteroverwrite: true, thumb: false, simulate: false),
            ['ffprobe' => $ffprobeBin, 'ffmpeg' => $okFfmpeg],
            []
        );
        self::assertSame(VideoSyncState::Failed, $dbFailRes->state);
        self::assertSame([
            VideoSyncState::Unsynced,
            VideoSyncState::Probing,
            VideoSyncState::ExtractingPoster,
            VideoSyncState::Committing,
            VideoSyncState::Failed,
        ], $dbFailRes->transitions);
        self::assertSame('EXISTING-GOOD-POSTER', file_get_contents($repDir . '/atomic.jpg'), 'Existing poster untouched when DB commit throws before rename');
        foreach (scandir($repDir) ?: [] as $entry) {
            self::assertStringNotContainsString('.vjs.tmp.', $entry);
        }
    }

    public function testCoordinatorBatchSyncIsolatesFailuresAndEliminatesCarryover(): void
    {
        $binDir = $this->tmpDir . '/batch_bins';
        $ffprobeBin = $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'for last; do :; done' . "\n"
            . 'case "$last" in' . "\n"
            . '  *b1.mp4) printf \'{"format":{"size":"8192","duration":"10.0","tags":{"author":"FirstAuthor","location":"+40.7128-074.0060/"}},"streams":[{"codec_type":"video","width":1920,"height":1080},{"codec_type":"audio","codec_name":"aac","channels":2}]}\' ;;' . "\n"
            . '  *b2.mp4) printf \'{"format":{"size":"4096","duration":"8.0"},"streams":[{"codec_type":"video","width":640,"height":360}]}\' ;;' . "\n"
            . '  *b3.mp4) printf \'{"format":{"size":"4096"},"streams":[{"codec_type":"video","width":640,"height":360}]}\' ;;' . "\n"
            . '  *b4.mp4) printf \'{"format":{"size":"2048","duration":"5.0"},"streams":[{"codec_type":"video","width":320,"height":240}]}\' ;;' . "\n"
            . 'esac'
        );
        // Fail ONLY on b2.mp4!
        $ffmpegBin = $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'for a; do case "$a" in *b2.mp4) exit 1 ;; esac; last="$a"; done' . "\n"
            . 'printf "JPG" > "$last"' . "\n"
            . 'exit 0'
        );

        $dir = $this->tmpDir . '/batch_vids';
        $rep = $dir . '/pwg_representative';
        mkdir($rep, 0775, true);
        foreach (['b1.mp4', 'b2.mp4', 'b3.mp4', 'b4.mp4'] as $f) {
            file_put_contents($dir . '/' . $f, 'mp4');
        }
        file_put_contents($rep . '/b3.png', 'MANUAL-B3-POSTER');

        $coordinator = new VideoSyncCoordinator(tablePrefix: 'piwigo_');
        $opts = new SyncOptions(
            metadata: true,
            representative: true,
            poster: true,
            postersec: 1.0,
            posteroverwrite: false,
            thumb: false,
            simulate: false,
        );

        $batch = $coordinator->syncRows(
            [
                ['id' => 1, 'file' => 'b1.mp4', 'path' => $dir . '/b1.mp4', 'representative_ext' => null],
                ['id' => 2, 'file' => 'b2.mp4', 'path' => $dir . '/b2.mp4', 'representative_ext' => null],
                ['id' => 3, 'file' => 'b3.mp4', 'path' => $dir . '/b3.mp4', 'representative_ext' => null],
                ['id' => 4, 'file' => 'b4.mp4', 'path' => $dir . '/b4.mp4', 'representative_ext' => 'jpg'],
            ],
            $opts,
            ['ffprobe' => $ffprobeBin, 'ffmpeg' => $ffmpegBin, 'exiftool' => null, 'mediainfo' => null],
            [],
            ['initial-warning']
        );

        self::assertSame(4, $batch['videos']);
        self::assertSame(3, $batch['metadata'], 'v1, v3, v4 committed metadata; v2 rolled back cleanly on poster failure');
        self::assertSame(2, $batch['posters'], 'v1 created poster + v3 adopted manual b3.png');
        self::assertContains('initial-warning', $batch['warnings']);
        self::assertCount(4, $batch['results']);
        self::assertSame(VideoSyncState::Synced, $batch['results'][0]->state);
        self::assertSame(VideoSyncState::Failed, $batch['results'][1]->state);
        self::assertSame(VideoSyncState::Synced, $batch['results'][2]->state);
        self::assertSame(VideoSyncState::Synced, $batch['results'][3]->state);

        // Zero carryover into b4
        $b4Meta = $batch['results'][3]->metadata;
        self::assertInstanceOf(VideoMetadata::class, $b4Meta);
        self::assertNull($b4Meta->author);
        self::assertNull($b4Meta->latitude);
        self::assertArrayNotHasKey('AudioChannels', $b4Meta->extendedFields);
    }

    public function testPosterExtractorInodeSafeAdoptionAtomicExtractAndGdGuards(): void
    {
        $extractor = new PosterExtractor();

        // 1. Inode-safe adoption (hardlink simulates case-insensitive FS)
        $repDir = $this->tmpDir . '/pe_adopt/pwg_representative/';
        mkdir($repDir, 0775, true);
        $lc = $repDir . 'vid.jpg';
        $uc = $repDir . 'vid.JPG';
        file_put_contents($lc, 'KEEP-INODE');
        self::assertTrue(link($lc, $uc));
        self::assertTrue(PosterExtractor::isSameFile($lc, $uc));

        $adoptRes = $extractor->adoptExisting(
            ['id' => 801, 'path' => $this->tmpDir . '/pe_adopt/vid.mp4', 'representative_ext' => null],
            $repDir,
            'vid',
            false
        );
        self::assertTrue($adoptRes['adopted']);
        self::assertSame('jpg', $adoptRes['ext']);
        self::assertFileExists($lc);
        self::assertFileExists($uc);
        self::assertSame('KEEP-INODE', file_get_contents($lc));

        // 2. Atomic poster extraction with postersec=0.0 and EOF clamp
        $binDir = $this->tmpDir . '/pe_bins';
        $ssLog = $this->tmpDir . '/pe_ss.log';
        $ffmpegBin = $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'prev=""' . "\n"
            . 'for a; do if [ "$prev" = "-ss" ]; then echo "$a" >> ' . escapeshellarg($ssLog) . '; fi; prev="$a"; last="$a"; done' . "\n"
            . 'printf "POSTER-OK" > "$last"' . "\n"
            . 'exit 0'
        );
        $vidDir = $this->tmpDir . '/pe_vid';
        mkdir($vidDir, 0775, true);
        $vidFile = $vidDir . '/clip.mp4';
        file_put_contents($vidFile, 'mp4');
        $outDir = $vidDir . '/pwg_representative/';

        $resEof = $extractor->extractAtomic(
            $ffmpegBin,
            $vidFile,
            $outDir,
            'clip',
            6.0,
            new SyncOptions(poster: true, postersec: 6.0, output: 'jpg', simulate: false)
        );
        self::assertTrue($resEof['ok']);
        self::assertSame(3.0, $resEof['seekSeconds']);
        self::assertNotEmpty($resEof['warnings']);
        self::assertFileExists($outDir . 'clip.jpg');
        self::assertSame('3.000', trim((string) file_get_contents($ssLog)));

        // 3. GD memory-bomb guard & PNG alpha preservation
        $bombPng = $this->tmpDir . '/bomb.png';
        file_put_contents($bombPng, $this->buildSyntheticPngHeader(20000, 20000));
        self::assertFalse(PosterExtractor::applyFilmFrameOverlay($bombPng));

        $alphaIn = $this->tmpDir . '/alpha_in.png';
        $alphaOut = $this->tmpDir . '/alpha_out.png';
        $this->createTransparentPng($alphaIn, 80, 60);
        self::assertTrue(PosterExtractor::applyFilmFrameOverlay($alphaIn, $alphaOut));
        $framed = imagecreatefrompng($alphaOut);
        self::assertNotFalse($framed);
        $const = max(1, (int) round(min(80, 60) * 0.04));
        $rgba = imagecolorsforindex($framed, imagecolorat($framed, 3 * $const, (int) floor(1.5 * $const)));
        imagedestroy($framed);
        self::assertSame(127, $rgba['alpha']);
    }

    public function testThumbnailExtractorThumbOnlyMkdirSimulatePurityAndBracketSafeDiscovery(): void
    {
        $extractor = new ThumbnailExtractor();
        $binDir = $this->tmpDir . '/te_bins';
        $ffmpegBin = $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'for last; do :; done' . "\n"
            . 'printf "THUMB-OK" > "$last"' . "\n"
            . 'exit 0'
        );

        $vidDir = $this->tmpDir . '/te_vid';
        mkdir($vidDir, 0775, true);
        $vidFile = $vidDir . '/demo [4K].mp4';
        file_put_contents($vidFile, 'mp4');
        $repDir = $vidDir . '/pwg_representative/';

        // 1. simulate=true must NOT mkdir pwg_representative/
        $simRes = $extractor->generateAtomic(
            $ffmpegBin,
            $vidFile,
            $repDir,
            'demo [4K]',
            10.0,
            new SyncOptions(thumb: true, thumbsec: 5, simulate: true)
        );
        self::assertTrue($simRes['ok']);
        self::assertTrue($simRes['skipped']);
        self::assertDirectoryDoesNotExist($repDir);

        // 2. Real thumb-only run creates pwg_representative/ + index.php + 0s & 5s (NOT 10s EOF)
        $realRes = $extractor->generateAtomic(
            $ffmpegBin,
            $vidFile,
            $repDir,
            'demo [4K]',
            10.0,
            new SyncOptions(thumb: true, thumbsec: 5, thumboverwrite: true, simulate: false)
        );
        self::assertTrue($realRes['ok']);
        self::assertFalse($realRes['skipped']);
        self::assertCount(2, $realRes['paths']);
        self::assertDirectoryExists($repDir);
        self::assertFileExists($repDir . 'index.php');
        self::assertFileExists($repDir . 'demo [4K]-th_0.jpg');
        self::assertFileExists($repDir . 'demo [4K]-th_5.jpg');
        self::assertFileDoesNotExist($repDir . 'demo [4K]-th_10.jpg');

        // 3. Bracket-safe DirectoryIterator discovery ignores symlinks
        $outside = $this->tmpDir . '/outside.jpg';
        file_put_contents($outside, 'OUTSIDE');
        symlink($outside, $repDir . 'demo [4K]-th_99.jpg');

        $found = ThumbnailExtractor::findExisting($repDir, 'demo [4K]');
        sort($found);
        self::assertSame([
            rtrim($repDir, '/') . '/demo [4K]-th_0.jpg',
            rtrim($repDir, '/') . '/demo [4K]-th_5.jpg',
        ], $found);
    }

    public function testArtifactCleanerHonorsPolicySymlinksAndBracketedFiles(): void
    {
        $cleaner = new ArtifactCleaner();
        $dir = $this->tmpDir . '/ac_vid';
        $rep = $dir . '/pwg_representative';
        mkdir($rep, 0775, true);

        $videoPath = $dir . '/movie [HDR].mp4';
        file_put_contents($videoPath, 'video');
        $extraWebm = $rep . '/movie [HDR].webm';
        $subVtt = $rep . '/movie [HDR].vtt';
        $subLang = $rep . '/movie [HDR].en.vtt';
        $subSrt = $rep . '/movie [HDR].srt';
        $thumb0 = $rep . '/movie [HDR]-th_0.jpg';
        $poster = $rep . '/movie [HDR].jpg';
        $other = $rep . '/other.vtt';
        foreach ([$extraWebm, $subVtt, $subLang, $subSrt, $thumb0, $poster, $other] as $p) {
            file_put_contents($p, 'data');
        }

        $outside = $this->tmpDir . '/outside_secret.vtt';
        file_put_contents($outside, 'SECRET');
        symlink($outside, $rep . '/movie [HDR].ogg');

        // 1. never_delete_originals = true: deletes DB metadata row, preserves ALL disk files
        PiwigoTestStubs::reset();
        self::assertTrue($cleaner->deleteForElements([901], ['never_delete_originals' => true], 'piwigo_'));
        self::assertCount(1, PiwigoTestStubs::$queries);
        self::assertStringContainsString('DELETE FROM `piwigo_image_videojs` WHERE `id` IN (901)', PiwigoTestStubs::$queries[0]);
        self::assertFileExists($extraWebm);
        self::assertFileExists($subVtt);
        self::assertFileExists($thumb0);

        // 2. never_delete_originals = false: deletes DB row + derived files, keeps poster, unrelated & symlink target
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$queryHandler = static function (string $sql) use ($videoPath): array {
            if (str_starts_with(ltrim($sql), 'SELECT')) {
                return [['id' => 901, 'path' => $videoPath, 'representative_ext' => 'jpg']];
            }
            return [];
        };

        self::assertTrue($cleaner->deleteForElements([901], ['never_delete_originals' => false], 'piwigo_'));
        self::assertFileDoesNotExist($extraWebm);
        self::assertFileDoesNotExist($subVtt);
        self::assertFileDoesNotExist($subLang);
        self::assertFileDoesNotExist($subSrt);
        self::assertFileDoesNotExist($thumb0);
        self::assertFileExists($poster, 'Main representative poster belongs to Piwigo core');
        self::assertFileExists($other, 'Unrelated files must not be removed');
        self::assertSame('SECRET', file_get_contents($outside), 'Symlink target must remain untouched');

        // 3. Single unlink error emits E_USER_WARNING, returns false, and continues deleting remaining elements
        $lockedDir = $this->tmpDir . '/ac_locked';
        $lockedRep = $lockedDir . '/pwg_representative';
        $okDir = $this->tmpDir . '/ac_ok';
        $okRep = $okDir . '/pwg_representative';
        mkdir($lockedRep, 0775, true);
        mkdir($okRep, 0775, true);
        $lockedVid = $lockedDir . '/locked.mp4';
        $okVid = $okDir . '/ok.mp4';
        file_put_contents($lockedVid, 'v1');
        file_put_contents($okVid, 'v2');
        file_put_contents($lockedRep . '/locked.vtt', 'locked-sub');
        file_put_contents($okRep . '/ok.vtt', 'ok-sub');

        PiwigoTestStubs::reset();
        PiwigoTestStubs::$queryHandler = static function (string $sql) use ($lockedVid, $okVid): array {
            if (str_starts_with(ltrim($sql), 'SELECT')) {
                return [
                    ['id' => 902, 'path' => $lockedVid, 'representative_ext' => null],
                    ['id' => 903, 'path' => $okVid, 'representative_ext' => null],
                ];
            }
            return [];
        };

        $capturedWarnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$capturedWarnings): bool {
            if ($errno === E_USER_WARNING) {
                $capturedWarnings[] = $errstr;
                return true;
            }
            return false;
        });

        chmod($lockedRep, 0555);
        try {
            $cleanResult = $cleaner->deleteForElements([902, 903], ['never_delete_originals' => false], 'piwigo_');
        } finally {
            chmod($lockedRep, 0775);
            restore_error_handler();
        }

        self::assertFalse($cleanResult, 'Unlink failure must cause deleteForElements() to return false');
        self::assertNotEmpty($capturedWarnings, 'Unlink failure must trigger E_USER_WARNING');
        self::assertFileDoesNotExist($okRep . '/ok.vtt', 'Cleaner must continue deleting remaining files after an unlink error');
    }

    public function testCoordinatorMetadataOnlyAllExtractorsFailTransitionsProbingToFailed(): void
    {
        $binDir = $this->tmpDir . '/fail_probe_bins';
        $badFfprobe = $this->createFakeExecutable($binDir, 'ffprobe', 'echo "broken"; exit 1');
        $videoFile = $this->tmpDir . '/unreadable_meta.mp4';
        file_put_contents($videoFile, 'not-a-video');

        $coordinator = new VideoSyncCoordinator(tablePrefix: 'piwigo_');
        $res = $coordinator->syncVideo(
            ['id' => 706, 'file' => 'unreadable_meta.mp4', 'path' => $videoFile, 'representative_ext' => null],
            new SyncOptions(metadata: true, representative: false, poster: false, thumb: false, simulate: false),
            ['ffprobe' => $badFfprobe, 'exiftool' => null, 'mediainfo' => null, 'ffmpeg' => null],
            []
        );

        self::assertSame(VideoSyncState::Failed, $res->state);
        self::assertSame([
            VideoSyncState::Unsynced,
            VideoSyncState::Probing,
            VideoSyncState::Failed,
        ], $res->transitions);
        self::assertNotEmpty($res->errors);
        self::assertFalse($res->metadataUpdated);
        self::assertSame([], PiwigoTestStubs::$queries);
    }

    public function testCoordinatorNormalizesUppercasePosterWhenRepresentativeExtAlreadyAligned(): void
    {
        $vidDir = $this->tmpDir . '/uc_norm';
        $repDir = $vidDir . '/pwg_representative';
        mkdir($repDir, 0775, true);

        $videoFile = $vidDir . '/clip.mp4';
        file_put_contents($videoFile, 'mp4');
        $ucPoster = $repDir . '/clip.JPG';
        $lcPoster = $repDir . '/clip.jpg';
        file_put_contents($ucPoster, 'UPPER-POSTER-BYTES');

        $coordinator = new VideoSyncCoordinator(tablePrefix: 'piwigo_');
        $row = ['id' => 707, 'file' => 'clip.mp4', 'path' => $videoFile, 'representative_ext' => 'jpg'];

        // 1. simulate: true must leave clip.JPG untouched with 0 DB writes
        $simOpts = new SyncOptions(
            metadata: false,
            representative: true,
            poster: false,
            thumb: false,
            simulate: true,
        );
        $simRes = $coordinator->syncVideo($row, $simOpts, [], []);
        self::assertSame(VideoSyncState::Simulated, $simRes->state);
        self::assertFalse($simRes->posterCreated);
        self::assertFileExists($ucPoster, 'simulate=true must leave clip.JPG untouched');
        self::assertFileDoesNotExist($lcPoster);
        self::assertSame([], PiwigoTestStubs::$queries);

        // 2. simulate: false normalizes clip.JPG -> clip.jpg without DB UPDATE or posterCreated=true
        $realOpts = new SyncOptions(
            metadata: false,
            representative: true,
            poster: false,
            thumb: false,
            simulate: false,
        );
        $realRes = $coordinator->syncVideo($row, $realOpts, [], []);
        self::assertSame(VideoSyncState::Synced, $realRes->state);
        self::assertSame([
            VideoSyncState::Unsynced,
            VideoSyncState::Probing,
            VideoSyncState::AdoptingPoster,
            VideoSyncState::Committing,
            VideoSyncState::Synced,
        ], $realRes->transitions);
        self::assertFalse($realRes->posterCreated, 'Already-aligned representative_ext must keep posterCreated=false');
        self::assertFileExists($lcPoster, 'clip.JPG must be normalized to lowercase clip.jpg');
        self::assertFileDoesNotExist($ucPoster, 'Uppercase clip.JPG must be renamed to clip.jpg');
        self::assertSame('UPPER-POSTER-BYTES', file_get_contents($lcPoster));
        self::assertSame([], PiwigoTestStubs::$queries, 'Already-aligned representative_ext must execute 0 UPDATE queries');
        self::assertSame([], PiwigoTestStubs::$deletedDerivatives);

        // 3. Distinct POSIX uppercase duplicate alongside existing clip.jpg is also cleaned up
        file_put_contents($ucPoster, 'STALE-UPPER-DUP');
        $dupRes = $coordinator->syncVideo($row, $realOpts, [], []);
        self::assertSame(VideoSyncState::Synced, $dupRes->state);
        self::assertFalse($dupRes->posterCreated);
        self::assertFileExists($lcPoster);
        self::assertFileDoesNotExist($ucPoster, 'Distinct POSIX uppercase duplicate must be unlinked');
        self::assertSame('UPPER-POSTER-BYTES', file_get_contents($lcPoster));
        self::assertSame([], PiwigoTestStubs::$queries);
    }

    public function testThinAdaptersUseCanonicalSqlVideosAndMaintainDelegatesToPluginConfig(): void
    {
        require_once $this->repoRoot . '/include/function_common.php';
        self::assertSame(MediaTypeRegistry::sqlVideosClause(), SQL_VIDEOS);

        $maintainSrc = (string) file_get_contents($this->repoRoot . '/maintain.class.php');
        self::assertStringContainsString('PluginConfig', $maintainSrc);
        self::assertStringNotContainsString('vjs-4-player.tpl', $maintainSrc, 'maintain.class.php must delegate legacy player list to PluginConfig');
    }
}
