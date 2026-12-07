<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase1;

use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use VjsSyncOptions;

final class SyncAndDeleteStabilityTest extends TestCase
{
    private const OWNED_FILES = [
        'include/function_sync.php',
        'include/function_frame.php',
        'include/function_common.php',
        'include/function_upload.php',
    ];

    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        PiwigoTestStubs::reset();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir() . '/vjs_p1_sync_del_' . bin2hex(random_bytes(6));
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

        require_once $this->repoRoot . '/include/function_common.php';
        require_once $this->repoRoot . '/include/function_frame.php';
        require_once $this->repoRoot . '/include/function_metadata.php';
        require_once $this->repoRoot . '/include/function_sync.php';
        require_once $this->repoRoot . '/include/function_upload.php';
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        $GLOBALS['conf'] = [];
        $GLOBALS['prefixeTable'] = 'piwigo_';
        $_POST = [];
        unset($GLOBALS['logger']);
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

    /**
     * Builds a minimal valid PNG header with arbitrary declared dimensions (for memory-bomb tests).
     */
    private function buildSyntheticPngHeader(int $width, int $height): string
    {
        $sig = "\x89PNG\r\n\x1a\n";
        $ihdrData = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
        $ihdr = pack('N', 13) . 'IHDR' . $ihdrData . pack('N', crc32('IHDR' . $ihdrData));
        $iend = pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));
        return $sig . $ihdr . $iend;
    }

    /**
     * Creates a minimal valid JPEG using GD.
     */
    private function createJpeg(string $path, int $w, int $h): void
    {
        $im = imagecreatetruecolor($w, $h);
        self::assertNotFalse($im);
        $bg = imagecolorallocate($im, 30, 120, 200);
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, $bg);
        self::assertTrue(imagejpeg($im, $path, 90));
        imagedestroy($im);
    }

    /**
     * Creates a valid PNG with explicit alpha transparency at (0, 0).
     */
    private function createTransparentPng(string $path, int $w, int $h): void
    {
        $im = imagecreatetruecolor($w, $h);
        self::assertNotFalse($im);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $transparent = imagecolorallocatealpha($im, 0, 0, 0, 127);
        $opaqueBlue = imagecolorallocatealpha($im, 10, 80, 220, 0);
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, $opaqueBlue);
        imagesetpixel($im, 0, 0, $transparent);
        self::assertTrue(imagepng($im, $path));
        imagedestroy($im);
    }

    public function testAdoptExistingPosterProtectsSameInodeCaseInsensitiveFsAndPreventsPingPong(): void
    {
        self::assertTrue(
            function_exists('vjs_adopt_existing_poster'),
            'vjs_adopt_existing_poster() must be defined in include/function_sync.php'
        );

        // Subcase A: Hardlinked clip.jpg + clip.JPG (same dev+ino, simulating case-insensitive FS BUG-MEDIA-002)
        $repDirA = $this->tmpDir . '/adopt_a/pwg_representative/';
        mkdir($repDirA, 0775, true);
        $lcA = $repDirA . 'clip.jpg';
        $ucA = $repDirA . 'clip.JPG';
        file_put_contents($lcA, 'ORIGINAL-POSTER-BYTES');
        self::assertTrue(link($lcA, $ucA), 'Hardlink setup for same-inode test must succeed');
        self::assertTrue(vjs_sync_is_same_file($lcA, $ucA), 'Hardlinked pair must be recognized as same inode');

        $rowA = ['id' => 10, 'path' => $this->tmpDir . '/adopt_a/clip.mp4', 'representative_ext' => null];
        $resA = vjs_adopt_existing_poster($rowA, $repDirA, 'clip', false);

        self::assertTrue($resA['adopted']);
        self::assertSame('jpg', $resA['ext']);
        self::assertSame($lcA, $resA['path']);
        self::assertFileExists($lcA, 'Same-inode poster must NEVER be deleted on case-insensitive FS');
        self::assertFileExists($ucA, 'Same-inode hardlink entry must NEVER be unlinked');
        self::assertSame('ORIGINAL-POSTER-BYTES', file_get_contents($lcA));
        self::assertCount(1, PiwigoTestStubs::$deletedDerivatives, 'Poster adoption must invalidate derivatives');
        self::assertSame('jpg', PiwigoTestStubs::$deletedDerivatives[0]['infos']['representative_ext']);

        // Subcase B: Distinct files clip.jpg & clip.JPG on POSIX — simulate=true must NOT unlink; simulate=false unlinks duplicate
        PiwigoTestStubs::reset();
        $repDirB = $this->tmpDir . '/adopt_b/pwg_representative/';
        mkdir($repDirB, 0775, true);
        $lcB = $repDirB . 'clip.jpg';
        $ucB = $repDirB . 'clip.JPG';
        file_put_contents($lcB, 'LOWERCASE-DATA');
        file_put_contents($ucB, 'UPPERCASE-DUP');
        self::assertFalse(vjs_sync_is_same_file($lcB, $ucB), 'Distinct files must have different inodes');

        $rowB = ['id' => 11, 'path' => $this->tmpDir . '/adopt_b/clip.mp4', 'representative_ext' => null];
        $simRes = vjs_adopt_existing_poster($rowB, $repDirB, 'clip', true);
        self::assertTrue($simRes['adopted']);
        self::assertFileExists($lcB);
        self::assertFileExists($ucB, 'simulate=true must NOT unlink duplicate uppercase poster');
        self::assertSame([], PiwigoTestStubs::$queries, 'simulate=true must execute 0 DB queries');
        self::assertSame([], PiwigoTestStubs::$deletedDerivatives, 'simulate=true must not purge derivatives');

        $realRes = vjs_adopt_existing_poster($rowB, $repDirB, 'clip', false);
        self::assertTrue($realRes['adopted']);
        self::assertFileExists($lcB);
        self::assertFileDoesNotExist($ucB, 'Distinct uppercase duplicate must be removed on real sync');
        self::assertSame('LOWERCASE-DATA', file_get_contents($lcB));

        // Subcase C: Uppercase-only clip.JPG renamed to lowercase clip.jpg and reported with lowercase path (ARCH-MISSED-001)
        PiwigoTestStubs::reset();
        $repDirC = $this->tmpDir . '/adopt_c/pwg_representative/';
        mkdir($repDirC, 0775, true);
        $ucC = $repDirC . 'clip.JPG';
        $lcC = $repDirC . 'clip.jpg';
        file_put_contents($ucC, 'UPPER-ONLY-DATA');

        $rowC = ['id' => 12, 'path' => $this->tmpDir . '/adopt_c/clip.mp4', 'representative_ext' => null];
        $resC = vjs_adopt_existing_poster($rowC, $repDirC, 'clip', false);
        self::assertTrue($resC['adopted']);
        self::assertSame($lcC, $resC['path'], 'Reported path must be the renamed lowercase path');
        self::assertFileExists($lcC);
        self::assertFileDoesNotExist($ucC);

        // Subcase D: Multi-extension clip.jpg + clip.png — deterministic first-match, NO ping-pong (ARCH-MISSED-001 / BUG-MEDIA-031)
        PiwigoTestStubs::reset();
        $repDirD = $this->tmpDir . '/adopt_d/pwg_representative/';
        mkdir($repDirD, 0775, true);
        file_put_contents($repDirD . 'clip.jpg', 'JPG-POSTER');
        file_put_contents($repDirD . 'clip.png', 'PNG-POSTER');

        $rowD1 = ['id' => 13, 'path' => $this->tmpDir . '/adopt_d/clip.mp4', 'representative_ext' => null];
        $resD1 = vjs_adopt_existing_poster($rowD1, $repDirD, 'clip', false);
        self::assertTrue($resD1['adopted']);
        self::assertSame('jpg', $resD1['ext']);
        self::assertCount(1, PiwigoTestStubs::$queries);

        PiwigoTestStubs::reset();
        $rowD2 = ['id' => 13, 'path' => $this->tmpDir . '/adopt_d/clip.mp4', 'representative_ext' => 'jpg'];
        $resD2 = vjs_adopt_existing_poster($rowD2, $repDirD, 'clip', false);
        self::assertFalse($resD2['adopted'], 'Already-aligned representative_ext must not re-adopt or ping-pong to png');
        self::assertSame('jpg', $resD2['ext']);
        self::assertSame([], PiwigoTestStubs::$queries);
        self::assertSame([], PiwigoTestStubs::$deletedDerivatives);
    }

    public function testSimulateTruePerformsZeroFilesystemAndZeroDatabaseMutations(): void
    {
        $binDir = $this->tmpDir . '/sim_bins';
        $ffmpegSentinel = $this->tmpDir . '/ffmpeg_was_invoked';

        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'printf \'{"format":{"size":"8192","duration":"12.0","tags":{"title":"Sim Title","author":"Alice","keywords":"tag1,tag2"}},"streams":[{"codec_type":"video","width":1280,"height":720}]}\''
        );
        $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'touch ' . escapeshellarg($ffmpegSentinel) . "\n"
            . 'exit 0'
        );

        $dir1 = $this->tmpDir . '/sim_v1';
        $dir2 = $this->tmpDir . '/sim_v2';
        mkdir($dir1, 0775, true);
        mkdir($dir2 . '/pwg_representative', 0775, true);
        $vid1 = $dir1 . '/new.mp4';
        $vid2 = $dir2 . '/existing.mp4';
        file_put_contents($vid1, 'v1');
        file_put_contents($vid2, 'v2');
        file_put_contents($dir2 . '/pwg_representative/existing.JPG', 'UPPER-POSTER');
        file_put_contents($dir2 . '/pwg_representative/existing-th_0.jpg', 'EXISTING-THUMB');

        $GLOBALS['conf'] = [
            'ffmpeg_dir'        => $binDir,
            'vjs_mediainfo_dir' => $binDir,
            'vjs_exiftool_dir'  => $binDir,
        ];

        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 21, 'file' => 'new.mp4', 'path' => $vid1, 'representative_ext' => null],
            ['id' => 22, 'file' => 'existing.mp4', 'path' => $vid2, 'representative_ext' => null],
        ]);

        $opts = new VjsSyncOptions(
            metadata: true,
            representative: true,
            poster: true,
            postersec: 2.0,
            output: 'jpg',
            posteroverwrite: true,
            thumb: true,
            thumbsec: 5,
            thumboverwrite: true,
            simulate: true,
        );

        $res = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images', $opts);

        self::assertSame([], $res['errors']);
        self::assertSame(2, $res['videos']);
        self::assertSame(2, $res['metadata']);

        // ZERO filesystem mutations
        self::assertDirectoryDoesNotExist($dir1 . '/pwg_representative', 'simulate=true must NOT mkdir pwg_representative');
        self::assertFileExists($dir2 . '/pwg_representative/existing.JPG', 'simulate=true must NOT rename or unlink uppercase poster');
        self::assertFileDoesNotExist($dir2 . '/pwg_representative/existing.jpg');
        self::assertFileExists($dir2 . '/pwg_representative/existing-th_0.jpg', 'simulate=true must NOT unlink existing thumbnails');
        self::assertFileDoesNotExist($ffmpegSentinel, 'simulate=true must NEVER invoke ffmpeg writes');

        // ZERO DB mutations
        foreach (PiwigoTestStubs::$queries as $q) {
            self::assertDoesNotMatchRegularExpression(
                '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i',
                $q,
                'simulate=true must execute ZERO write queries; saw: ' . $q
            );
        }
        self::assertSame([], PiwigoTestStubs::$tagIdsCalls, 'simulate=true must not call get_tag_ids()');
        self::assertSame([], PiwigoTestStubs::$addTagsCalls, 'simulate=true must not call add_tags()');
        self::assertSame([], PiwigoTestStubs::$setTagsCalls, 'simulate=true must not call set_tags()');
        self::assertSame([], PiwigoTestStubs::$deletedDerivatives, 'simulate=true must not call delete_element_derivatives()');
    }

    public function testAtomicPosterAndThumbnailWritesPreserveExistingFilesOnFailureAndUseSiblingTempFiles(): void
    {
        $binDir = $this->tmpDir . '/atomic_bins';
        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'printf \'{"format":{"size":"4096","duration":"10.0"},"streams":[{"codec_type":"video","width":640,"height":360}]}\''
        );
        // Failing ffmpeg (exits 1 without writing valid image)
        $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'exit 1'
        );

        $vidDir = $this->tmpDir . '/atomic_vid';
        $repDir = $vidDir . '/pwg_representative';
        mkdir($repDir, 0775, true);
        $videoFile = $vidDir . '/movie.mp4';
        file_put_contents($videoFile, 'mp4');
        file_put_contents($repDir . '/movie.jpg', 'GOOD-EXISTING-POSTER');
        file_put_contents($repDir . '/movie-th_0.jpg', 'GOOD-THUMB-0');
        file_put_contents($repDir . '/movie-th_5.jpg', 'GOOD-THUMB-5');

        $GLOBALS['conf'] = [
            'ffmpeg_dir'        => $binDir,
            'vjs_mediainfo_dir' => $binDir,
            'vjs_exiftool_dir'  => $binDir,
        ];

        // 1. Failing FFmpeg must keep BOTH existing poster AND existing thumbnails 100% intact and counters at 0!
        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 30, 'file' => 'movie.mp4', 'path' => $videoFile, 'representative_ext' => 'jpg'],
        ]);
        $opts = new VjsSyncOptions(
            metadata: true,
            representative: false,
            poster: true,
            postersec: 2.0,
            output: 'jpg',
            posteroverwrite: true,
            thumb: true,
            thumbsec: 5,
            thumboverwrite: true,
            simulate: false,
        );
        $failRes = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=30', $opts);

        self::assertSame(0, $failRes['posters'], 'Failed poster FFmpeg must NOT increment posters counter');
        self::assertSame(0, $failRes['thumbs'], 'Failed thumb FFmpeg must NOT increment thumbs counter');
        self::assertNotEmpty($failRes['errors']);
        self::assertSame('GOOD-EXISTING-POSTER', file_get_contents($repDir . '/movie.jpg'), 'Existing poster must survive failed FFmpeg');
        self::assertSame('GOOD-THUMB-0', file_get_contents($repDir . '/movie-th_0.jpg'), 'Existing thumb 0 must survive failed FFmpeg');
        self::assertSame('GOOD-THUMB-5', file_get_contents($repDir . '/movie-th_5.jpg'), 'Existing thumb 5 must survive failed FFmpeg');
        self::assertArrayNotHasKey('thumbnails', $failRes['sync_infos'][0], 'Failed thumbnails must not be reported in sync_infos');
        foreach (scandir($repDir) ?: [] as $f) {
            self::assertStringNotContainsString('.vjs.tmp.', $f, 'No leftover temp files allowed');
            self::assertStringNotContainsString('.vjs_tmp_', $f, 'No leftover temp files allowed');
        }

        // 2. Poster overlay failure (corrupt image from ffmpeg) must NOT overwrite existing poster!
        PiwigoTestStubs::reset();
        $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'for last; do :; done' . "\n"
            . 'printf "NOT-A-VALID-JPEG" > "$last"' . "\n"
            . 'exit 0'
        );
        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 30, 'file' => 'movie.mp4', 'path' => $videoFile, 'representative_ext' => 'jpg'],
        ]);
        $overlayOpts = new VjsSyncOptions(
            metadata: true,
            representative: false,
            poster: true,
            postersec: 2.0,
            output: 'jpg',
            posteroverlay: true,
            posteroverwrite: true,
            thumb: false,
            simulate: false,
        );
        $ovRes = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=30', $overlayOpts);
        self::assertSame(0, $ovRes['posters'], 'Failed GD overlay must NOT increment posters counter');
        self::assertNotEmpty($ovRes['errors']);
        self::assertSame('GOOD-EXISTING-POSTER', file_get_contents($repDir . '/movie.jpg'), 'Existing poster must remain intact when GD overlay fails');

        // 3. Successful atomic thumbnail write: verifies ffmpeg targets sibling temp file, skips EOF second=10, cleans stale thumb-15
        PiwigoTestStubs::reset();
        $argLog = $this->tmpDir . '/ffmpeg_args.log';
        file_put_contents($repDir . '/movie-th_15.jpg', 'STALE-OLD-THUMB');
        $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'for last; do :; done' . "\n"
            . 'echo "$last" >> ' . escapeshellarg($argLog) . "\n"
            . 'printf "FRESH-THUMB-BYTES" > "$last"' . "\n"
            . 'exit 0'
        );
        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 30, 'file' => 'movie.mp4', 'path' => $videoFile, 'representative_ext' => 'jpg'],
        ]);
        $thumbOpts = new VjsSyncOptions(
            metadata: true,
            representative: false,
            poster: false,
            thumb: true,
            thumbsec: 5,
            thumboverwrite: true,
            simulate: false,
        );
        $okRes = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=30', $thumbOpts);

        self::assertSame([], $okRes['errors']);
        self::assertSame(2, $okRes['thumbs'], '10.0s video at 5s interval must create exactly 2 thumbs (0s and 5s, NOT EOF 10s)');
        self::assertSame('FRESH-THUMB-BYTES', file_get_contents($repDir . '/movie-th_0.jpg'));
        self::assertSame('FRESH-THUMB-BYTES', file_get_contents($repDir . '/movie-th_5.jpg'));
        self::assertFileDoesNotExist($repDir . '/movie-th_10.jpg', 'EOF seek at 10s must not be attempted');
        self::assertFileDoesNotExist($repDir . '/movie-th_15.jpg', 'Stale old thumbnail must be cleaned after atomic commit');

        $loggedTargets = array_filter(explode("\n", trim((string) file_get_contents($argLog))));
        self::assertCount(2, $loggedTargets);
        foreach ($loggedTargets as $target) {
            self::assertStringContainsString('.vjs.tmp.', basename($target), 'FFmpeg must write thumbnails to sibling temp file before atomic rename');
        }
    }

    public function testPosterSecZeroIsValidAndEofBoundaryHalvesDurationAndThumbOnlyCreatesDir(): void
    {
        $binDir = $this->tmpDir . '/edge_bins';
        $ssLog = $this->tmpDir . '/ss_args.log';

        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'printf \'{"format":{"size":"4096","duration":"4.0"},"streams":[{"codec_type":"video","width":640,"height":360}]}\''
        );
        $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'prev=""' . "\n"
            . 'for a; do if [ "$prev" = "-ss" ]; then echo "$a" >> ' . escapeshellarg($ssLog) . '; fi; prev="$a"; last="$a"; done' . "\n"
            . 'printf "JPGOK" > "$last"' . "\n"
            . 'exit 0'
        );

        $GLOBALS['conf'] = [
            'ffmpeg_dir'        => $binDir,
            'vjs_mediainfo_dir' => $binDir,
            'vjs_exiftool_dir'  => $binDir,
        ];

        // 1. postersec = 0.0 extracts frame 0 cleanly (ARCH-MISSED-003)
        $dir0 = $this->tmpDir . '/sec0';
        mkdir($dir0, 0775, true);
        $vid0 = $dir0 . '/zero.mp4';
        file_put_contents($vid0, 'mp4');
        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 40, 'file' => 'zero.mp4', 'path' => $vid0, 'representative_ext' => null],
        ]);
        $res0 = vjs_run_sync(
            'SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=40',
            new VjsSyncOptions(metadata: true, representative: false, poster: true, postersec: 0.0, posteroverwrite: true, thumb: false, simulate: false)
        );
        self::assertSame([], $res0['errors']);
        self::assertSame(1, $res0['posters'], 'postersec=0.0 must create poster at frame 0');
        self::assertFileExists($dir0 . '/pwg_representative/zero.jpg');
        self::assertCount(1, PiwigoTestStubs::$deletedDerivatives);
        self::assertSame('0.000', trim((string) file_get_contents($ssLog)));

        // 2. postersec == DurationSeconds (4.0 == 4.0) triggers SYNC_DURATION_SHORT and seeks to half (2.000) (BUG-MEDIA-040)
        PiwigoTestStubs::reset();
        @unlink($ssLog);
        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 41, 'file' => 'zero.mp4', 'path' => $vid0, 'representative_ext' => null],
        ]);
        $resEof = vjs_run_sync(
            'SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=41',
            new VjsSyncOptions(metadata: true, representative: false, poster: true, postersec: 4.0, posteroverwrite: true, thumb: false, simulate: false)
        );
        self::assertSame([], $resEof['errors']);
        self::assertSame(1, $resEof['posters']);
        self::assertNotEmpty($resEof['warnings'], 'postersec >= duration must emit SYNC_DURATION_SHORT warning');
        self::assertSame('2.000', trim((string) file_get_contents($ssLog)));

        // 3. Thumb-only mode (poster=false, thumb=true) creates pwg_representative/ directory (ARCH-MISSED-002)
        PiwigoTestStubs::reset();
        $dirThumbOnly = $this->tmpDir . '/thumb_only';
        mkdir($dirThumbOnly, 0775, true);
        $vidThumb = $dirThumbOnly . '/only.mp4';
        file_put_contents($vidThumb, 'mp4');
        self::assertDirectoryDoesNotExist($dirThumbOnly . '/pwg_representative');

        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 42, 'file' => 'only.mp4', 'path' => $vidThumb, 'representative_ext' => null],
        ]);
        $resThumb = vjs_run_sync(
            'SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=42',
            new VjsSyncOptions(metadata: true, representative: false, poster: false, thumb: true, thumbsec: 2, simulate: false)
        );
        self::assertSame([], $resThumb['errors']);
        self::assertDirectoryExists($dirThumbOnly . '/pwg_representative');
        self::assertFileExists($dirThumbOnly . '/pwg_representative/index.php');
        self::assertSame(2, $resThumb['thumbs']);
        self::assertFileExists($dirThumbOnly . '/pwg_representative/only-th_0.jpg');
        self::assertFileExists($dirThumbOnly . '/pwg_representative/only-th_2.jpg');
    }

    public function testLoopCarryoverEliminatedAcrossMultiVideoSync(): void
    {
        $binDir = $this->tmpDir . '/loop_bins';

        // Fake ffprobe returns different metadata per filename
        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'for last; do :; done' . "\n"
            . 'case "$last" in' . "\n"
            . '  *v1.mp4)' . "\n"
            . '    printf \'{"format":{"size":"8192","duration":"10.0","tags":{"author":"AuthorOne","location":"+48.8566+002.3522/"}},"streams":[{"codec_type":"video","width":1920,"height":1080},{"codec_type":"audio","codec_name":"aac","channels":2,"sample_rate":"48000"}]}\'' . "\n"
            . '    ;;' . "\n"
            . '  *v2.mp4)' . "\n"
            . '    printf \'{"format":{"size":"4096"},"streams":[{"codec_type":"video","width":640,"height":360}]}\'' . "\n"
            . '    ;;' . "\n"
            . '  *v3.mp4)' . "\n"
            . '    printf \'{"format":{"size":"4096","duration":"8.0"},"streams":[{"codec_type":"video","width":640,"height":360}]}\'' . "\n"
            . '    ;;' . "\n"
            . '  *v4.mp4)' . "\n"
            . '    printf \'{"format":{"size":"2048","duration":"6.0"},"streams":[{"codec_type":"video","width":320,"height":240}]}\'' . "\n"
            . '    ;;' . "\n"
            . 'esac'
        );
        $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'for last; do :; done' . "\n"
            . 'printf "POSTER" > "$last"' . "\n"
            . 'exit 0'
        );

        $dir = $this->tmpDir . '/loop_vids';
        $rep = $dir . '/pwg_representative';
        mkdir($rep, 0775, true);
        foreach (['v1.mp4', 'v2.mp4', 'v3.mp4', 'v4.mp4'] as $f) {
            file_put_contents($dir . '/' . $f, 'mp4');
        }
        // v2 has manual poster on disk (and no DurationSeconds, so FFmpeg poster is skipped -> must adopt!)
        file_put_contents($rep . '/v2.png', 'MANUAL-V2-POSTER');
        // v3 already has adopted poster v3.jpg matching DB representative_ext='jpg'
        file_put_contents($rep . '/v3.jpg', 'EXISTING-V3-POSTER');

        $GLOBALS['conf'] = [
            'ffmpeg_dir'        => $binDir,
            'vjs_mediainfo_dir' => $binDir,
            'vjs_exiftool_dir'  => $binDir,
        ];

        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 1, 'file' => 'v1.mp4', 'path' => $dir . '/v1.mp4', 'representative_ext' => null],
            ['id' => 2, 'file' => 'v2.mp4', 'path' => $dir . '/v2.mp4', 'representative_ext' => null],
            ['id' => 3, 'file' => 'v3.mp4', 'path' => $dir . '/v3.mp4', 'representative_ext' => 'jpg'],
            ['id' => 4, 'file' => 'v4.mp4', 'path' => $dir . '/v4.mp4', 'representative_ext' => 'jpg'],
        ]);

        $opts = new VjsSyncOptions(
            metadata: true,
            representative: true,
            poster: true,
            postersec: 1.0,
            output: 'jpg',
            posteroverwrite: false,
            thumb: false,
            simulate: false,
        );
        $res = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images', $opts);

        self::assertSame(4, $res['videos']);
        self::assertSame(4, $res['metadata']);
        // v1 created poster (1) + v2 adopted manual v2.png (1); v3 kept existing jpg (0); v4 has no file to adopt and kept poster (0)
        self::assertSame(2, $res['posters'], 'PS-001/PS-002: v1 created + v2 adopted (not blocked by v1 latch), v3 not spuriously re-adopted');

        $joined = implode("\n", PiwigoTestStubs::$queries);
        self::assertStringContainsString("SET `representative_ext`='jpg' WHERE `id`=1", $joined);
        self::assertStringContainsString("SET `representative_ext`='png' WHERE `id`=2", $joined, 'PS-001: v2 must adopt manual v2.png after v1 created a poster');
        self::assertStringNotContainsString("SET `representative_ext`='jpg' WHERE `id`=3", $joined, 'BUG-MEDIA-031/PS-002: v3 already aligned must not re-adopt');

        // PS-003: v4 (silent, no GPS, no author) must NOT inherit v1's audio/GPS/author!
        $v4Insert = null;
        foreach (PiwigoTestStubs::$queries as $q) {
            if (str_contains($q, 'INSERT INTO piwigo_image_videojs') && str_contains($q, ', 4)')) {
                $v4Insert = $q;
                break;
            }
        }
        self::assertNotNull($v4Insert);
        self::assertStringNotContainsString('AuthorOne', $v4Insert);
        self::assertStringNotContainsString('48.8566', $v4Insert);
        self::assertStringNotContainsString('AudioChannels', $v4Insert);
        self::assertStringNotContainsString('aac', $v4Insert);
    }

    public function testPartialMetadataPreservedWhenSecondaryToolFails(): void
    {
        $binDir = $this->tmpDir . '/partial_bins';
        // Tool 1 (ffprobe) succeeds with valid metadata
        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'printf \'{"format":{"size":"16384","duration":"9.5","tags":{"title":"Kept Title"}},"streams":[{"codec_type":"video","width":1920,"height":1080}]}\''
        );
        // Tool 2 (exiftool) passes version check but fails when probing file!
        $this->createFakeExecutable(
            $binDir,
            'exiftool',
            'if [ "$1" = "-ver" ]; then echo "12.70"; exit 0; fi' . "\n"
            . 'printf \'[{"Error":"File format error"}]\'' . "\n"
            . 'exit 1'
        );

        $videoFile = $this->tmpDir . '/partial.mp4';
        file_put_contents($videoFile, 'mp4');

        $GLOBALS['conf'] = [
            'ffmpeg_dir'        => $binDir,
            'vjs_mediainfo_dir' => $binDir,
            'vjs_exiftool_dir'  => $binDir,
        ];

        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 50, 'file' => 'partial.mp4', 'path' => $videoFile, 'representative_ext' => null],
        ]);

        $opts = new VjsSyncOptions(metadata: true, representative: false, poster: false, thumb: false, simulate: false);
        $res = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=50', $opts);

        self::assertSame(1, $res['metadata'], 'Valid metadata from tool 1 must be counted even when tool 2 fails');
        self::assertNotEmpty($res['errors'], 'Secondary tool failure should still be logged in errors');

        $joined = implode("\n", PiwigoTestStubs::$queries);
        self::assertStringContainsString('UPDATE piwigo_images SET ', $joined);
        self::assertStringContainsString("`width`='1920'", $joined);
        self::assertStringContainsString("`height`='1080'", $joined);
        self::assertStringContainsString('Kept Title', $joined);
        self::assertStringContainsString('INSERT INTO piwigo_image_videojs', $joined);
    }

    public function testZeroGpsRotationPreservedFloatFilesizeCastToIntAndMultibyteTextTruncated(): void
    {
        $binDir = $this->tmpDir . '/strict_sql_bins';

        $longAuthor = str_repeat('é', 300); // 300 multibyte UTF-8 chars (600 bytes)
        $longTitle = str_repeat('日', 300);  // 300 multibyte UTF-8 chars (900 bytes)
        $ffprobeJson = json_encode([
            'format' => [
                'size'     => '10500', // 10500 / 1024 = 10.25390625 KiB -> must cast to int 10!
                'duration' => '5.0',
                'tags'     => [
                    'location' => '+0.0000+0.0000/',
                    'author'   => $longAuthor,
                    'title'    => $longTitle,
                ],
            ],
            'streams' => [
                [
                    'codec_type' => 'video',
                    'width'      => 1280,
                    'height'     => 720,
                    'tags'       => ['rotate' => '0'],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'cat <<\'EOF\'' . "\n" . $ffprobeJson . "\nEOF\n"
        );

        $videoFile = $this->tmpDir . '/equator.mp4';
        file_put_contents($videoFile, 'mp4');

        $GLOBALS['conf'] = [
            'ffmpeg_dir'        => $binDir,
            'vjs_mediainfo_dir' => $binDir,
            'vjs_exiftool_dir'  => $binDir,
        ];

        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 60, 'file' => 'equator.mp4', 'path' => $videoFile, 'representative_ext' => null],
        ]);

        $opts = new VjsSyncOptions(metadata: true, representative: false, poster: false, thumb: false, simulate: false);
        $res = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images WHERE id=60', $opts);

        self::assertSame([], $res['errors']);
        self::assertSame(1, $res['metadata']);

        $updateSql = null;
        foreach (PiwigoTestStubs::$queries as $q) {
            if (str_starts_with($q, 'UPDATE piwigo_images SET ')) {
                $updateSql = $q;
                break;
            }
        }
        self::assertNotNull($updateSql);
        // BUG-MEDIA-025: filesize MUST be integer KiB (10), NEVER float 10.25390625!
        self::assertStringContainsString("`filesize`='10'", $updateSql, 'filesize must be cast to integer KiB for MySQL strict mode');
        self::assertStringNotContainsString('10.25', $updateSql);

        // BUG-MEDIA-012: 0.0 GPS coordinates and rotation=0 must NOT be dropped!
        self::assertStringContainsString("`latitude`='0'", $updateSql, 'Equator latitude=0 must be preserved');
        self::assertStringContainsString("`longitude`='0'", $updateSql, 'Prime meridian longitude=0 must be preserved');
        if (str_contains($updateSql, '`rotation`=')) {
            self::assertStringContainsString("`rotation`='0'", $updateSql);
        }

        // BUG-MISSED-006: author and name must be truncated safely to <= 255 UTF-8 characters
        $expectedAuthor = str_repeat('é', 255);
        $expectedTitle = str_repeat('日', 255);
        self::assertStringContainsString("'" . $expectedAuthor . "'", $updateSql);
        self::assertStringNotContainsString(str_repeat('é', 256), $updateSql);
        self::assertStringContainsString("'" . $expectedTitle . "'", $updateSql);
        self::assertStringNotContainsString(str_repeat('日', 256), $updateSql);
    }

    public function testSyncNoneShortCircuitsWithoutExecutingQuery(): void
    {
        $opts = new VjsSyncOptions(
            metadata: false,
            representative: false,
            poster: false,
            thumb: false,
            simulate: false,
        );
        $res = vjs_run_sync('SELECT id, file, path, representative_ext FROM piwigo_images', $opts);

        self::assertContains('SYNC_NONE', $res['errors']);
        self::assertSame(0, $res['videos']);
        self::assertSame([], PiwigoTestStubs::$queries, 'SYNC_NONE must short-circuit before running pwg_query()');
    }

    public function testDeleteHookRespectsNeverDeleteOriginalsDeletesMetadataRowsSubtitlesAndBracketedThumbs(): void
    {
        // SQL_VIDEOS must include .strm (BUG-MEDIA-041 / PS-012)
        self::assertStringContainsString('%.strm', SQL_VIDEOS);

        $dir = $this->tmpDir . '/del_test';
        $rep = $dir . '/pwg_representative';
        mkdir($rep, 0775, true);

        $videoPath = $dir . '/clip [1080p].mp4';
        file_put_contents($videoPath, 'main-video');
        $extraWebm = $rep . '/clip [1080p].webm';
        $subVtt = $rep . '/clip [1080p].vtt';
        $subSrt = $rep . '/clip [1080p].srt';
        $thumb0 = $rep . '/clip [1080p]-th_0.jpg';
        $thumb5 = $rep . '/clip [1080p]-th_5.jpg';
        $poster = $rep . '/clip [1080p].jpg';
        $unrelatedWebm = $rep . '/other.webm';
        $unrelatedThumb = $rep . '/other-th_0.jpg';

        foreach ([$extraWebm, $subVtt, $subSrt, $thumb0, $thumb5, $poster, $unrelatedWebm, $unrelatedThumb] as $p) {
            file_put_contents($p, 'data');
        }

        // Subcase A: $conf['never_delete_originals'] = true -> deletes image_videojs row, keeps ALL disk files!
        $GLOBALS['conf'] = ['never_delete_originals' => true];
        PiwigoTestStubs::reset();
        PiwigoTestStubs::enqueueQueryResult([]); // DELETE image_videojs
        PiwigoTestStubs::enqueueQueryResult([
            ['id' => 101, 'path' => $videoPath, 'representative_ext' => 'jpg'],
        ]);

        vjs_begin_delete_elements([101]);

        $joinedA = implode("\n", PiwigoTestStubs::$queries);
        self::assertMatchesRegularExpression('/DELETE\s+FROM\s+`?piwigo_image_videojs`?\s+WHERE\s+`?id`?\s+IN\s*\(101\)/i', $joinedA);
        self::assertFileExists($extraWebm, 'never_delete_originals=true must preserve extra video sources');
        self::assertFileExists($subVtt, 'never_delete_originals=true must preserve .vtt subtitles');
        self::assertFileExists($subSrt, 'never_delete_originals=true must preserve .srt subtitles');
        self::assertFileExists($thumb0, 'never_delete_originals=true must preserve thumbnails');
        self::assertFileExists($thumb5);

        // Subcase B: $conf['never_delete_originals'] = false -> deletes image_videojs row + extras + .vtt/.srt + bracketed thumbs!
        $GLOBALS['conf'] = ['never_delete_originals' => false];
        PiwigoTestStubs::reset();
        PiwigoTestStubs::$queryHandler = static function (string $sql) use ($videoPath): array {
            if (str_starts_with(ltrim($sql), 'SELECT')) {
                return [['id' => 101, 'path' => $videoPath, 'representative_ext' => 'jpg']];
            }
            return [];
        };

        // Also add a symlinked subtitle pointing outside rep dir — must NOT delete symlink target!
        $outsideVictim = $this->tmpDir . '/outside_sub.vtt';
        file_put_contents($outsideVictim, 'OUTSIDE-KEEP');
        $symlinkExtra = $rep . '/clip [1080p].ogg';
        symlink($outsideVictim, $symlinkExtra);

        $ok = vjs_begin_delete_elements([101]);
        self::assertTrue($ok);

        $joinedB = implode("\n", PiwigoTestStubs::$queries);
        self::assertMatchesRegularExpression('/DELETE\s+FROM\s+`?piwigo_image_videojs`?\s+WHERE\s+`?id`?\s+IN\s*\(101\)/i', $joinedB);
        self::assertFileDoesNotExist($extraWebm, 'Extra .webm source must be deleted');
        self::assertFileDoesNotExist($subVtt, '.vtt subtitle must be deleted');
        self::assertFileDoesNotExist($subSrt, '.srt subtitle must be deleted');
        self::assertFileDoesNotExist($thumb0, 'Bracketed [1080p] thumb 0 must be deleted');
        self::assertFileDoesNotExist($thumb5, 'Bracketed [1080p] thumb 5 must be deleted');
        self::assertFileExists($poster, 'Main representative poster belongs to Piwigo core delete flow');
        self::assertFileExists($unrelatedWebm, 'Unrelated video files must not be touched');
        self::assertFileExists($unrelatedThumb, 'Unrelated thumbnails must not be touched');
        self::assertSame('OUTSIDE-KEEP', file_get_contents($outsideVictim), 'Symlink targets must never be deleted');

        // Subcase C: Empty / invalid IDs execute 0 queries cleanly
        PiwigoTestStubs::reset();
        vjs_begin_delete_elements([]);
        vjs_begin_delete_elements(['bad', 0, -5]);
        self::assertSame([], PiwigoTestStubs::$queries);
    }

    public function testVjsDbSetNeverFallsBackToPostAndHandlesZeroNullBoolArrayCleanly(): void
    {
        $_POST = ['width' => '9999', 'height' => '8888', 'latitude' => '45.0'];

        self::assertSame('', vjs_dbSet(['width', 'height'], []), 'Empty source must return "" and NEVER read $_POST');
        self::assertSame('', vjs_dbSet(['width', 'height']), 'Omitted source must return "" and NEVER read $_POST');

        $sql = vjs_dbSet(
            ['latitude', 'longitude', 'rotation', 'width', 'height', 'author', 'empty_str', 'bad;col'],
            [
                'latitude'  => 0.0,
                'longitude' => '0',
                'rotation'  => 0,
                'width'     => false,
                'height'    => null,
                'author'    => ['array-must-not-throw'],
                'empty_str' => '',
                'bad;col'   => '1',
            ]
        );
        self::assertSame("`latitude`='0', `longitude`='0', `rotation`='0'", $sql);

        // vjs_pprint_r must not throw ValueError on $size <= 0 or empty array
        self::assertSame('', vjs_pprint_r([], '', 0));
        self::assertSame('a', vjs_pprint_r(['a' => 1], '', 0));
    }

    public function testFormatDurationZeroPadsSecondsAndCarriesMilliseconds(): void
    {
        self::assertSame('00:00:05.123', formatDuration(5.123));
        self::assertSame('00:01:00.000', formatDuration(59.9999));
        self::assertSame('01:00:00.000', formatDuration(3599.9999));
        self::assertSame('00:00:00.000', formatDuration(0));
        self::assertSame('00:00:00.000', formatDuration(-3.5));
    }

    public function testFunctionFrameGuardsCorruptAndExtremeImagesPreservesPngAlphaAndReturnsBool(): void
    {
        self::assertTrue(function_exists('vjs_add_movie_frame'), 'vjs_add_movie_frame() must be defined');

        // 1. Corrupt JPEG returns strict false (no TypeError / no warning)
        $corruptJpg = $this->tmpDir . '/corrupt.jpg';
        file_put_contents($corruptJpg, 'definitely-not-a-jpeg');
        self::assertFalse(vjs_add_movie_frame($corruptJpg));
        self::assertFalse(add_movie_frame($corruptJpg));

        // 2. Non-existent file returns false
        self::assertFalse(vjs_add_movie_frame($this->tmpDir . '/missing.jpg'));

        // 3. Symlink source/dest refused and target untouched
        $realJpg = $this->tmpDir . '/real.jpg';
        $this->createJpeg($realJpg, 160, 90);
        $symSrc = $this->tmpDir . '/sym_src.jpg';
        symlink($realJpg, $symSrc);
        self::assertFalse(vjs_add_movie_frame($symSrc));

        $victimDest = $this->tmpDir . '/victim.jpg';
        file_put_contents($victimDest, 'KEEP-ME');
        $symDest = $this->tmpDir . '/sym_dest.jpg';
        symlink($victimDest, $symDest);
        self::assertFalse(vjs_add_movie_frame($realJpg, $symDest));
        self::assertSame('KEEP-ME', file_get_contents($victimDest));

        // 4. Extreme dimension memory-bomb PNG (20000x20000 header) rejected before decoding!
        $bombPng = $this->tmpDir . '/bomb.png';
        file_put_contents($bombPng, $this->buildSyntheticPngHeader(20000, 20000));
        self::assertFalse(vjs_add_movie_frame($bombPng), 'Extreme dimensions (20000x20000) must be rejected before GD allocation');

        // 5. Valid standard JPEG succeeds and returns true
        $outJpg = $this->tmpDir . '/framed.jpg';
        self::assertTrue(vjs_add_movie_frame($realJpg, $outJpg));
        $framedSize = getimagesize($outJpg);
        self::assertIsArray($framedSize);
        self::assertGreaterThan(160, $framedSize[0]);
        self::assertGreaterThan(90, $framedSize[1]);

        // 6. Tiny JPEG (16x16) and ultra-wide JPEG (800x100) succeed cleanly without sprocket overlap (BUG-MEDIA-045)
        $tinyJpg = $this->tmpDir . '/tiny.jpg';
        $this->createJpeg($tinyJpg, 16, 16);
        self::assertTrue(vjs_add_movie_frame($tinyJpg));

        $wideJpg = $this->tmpDir . '/wide.jpg';
        $this->createJpeg($wideJpg, 800, 100);
        self::assertTrue(vjs_add_movie_frame($wideJpg));
        // Inspect left sprocket column of framed ultra-wide image: must contain dark pixels between sprocket holes (not solid white bar!)
        $wideImg = imagecreatefromjpeg($wideJpg);
        self::assertNotFalse($wideImg);
        $const = max(1, (int) round(min(800, 100) * 0.04));
        $sampleX = (int) round(1.5 * $const);
        $darkPixels = 0;
        $brightPixels = 0;
        for ($y = 0; $y < imagesy($wideImg); $y++) {
            $rgb = imagecolorat($wideImg, $sampleX, $y);
            $r = ($rgb >> 16) & 0xFF;
            if ($r < 40) {
                $darkPixels++;
            } elseif ($r > 200) {
                $brightPixels++;
            }
        }
        imagedestroy($wideImg);
        self::assertGreaterThan(0, $brightPixels, 'Sprocket holes should be visible');
        self::assertGreaterThan(0, $darkPixels, 'Ultra-wide sprocket holes must have dark gaps between them');

        // 7. Transparent PNG preserves alpha channel!
        $alphaPng = $this->tmpDir . '/alpha.png';
        $outPng = $this->tmpDir . '/alpha_framed.png';
        $this->createTransparentPng($alphaPng, 100, 80);
        self::assertTrue(vjs_add_movie_frame($alphaPng, $outPng));

        $framedPng = imagecreatefrompng($outPng);
        self::assertNotFalse($framedPng);
        $constAlpha = max(1, (int) round(min(100, 80) * 0.04));
        $originX = 3 * $constAlpha;
        $originY = (int) floor(1.5 * $constAlpha);
        $rgba = imagecolorsforindex($framedPng, imagecolorat($framedPng, $originX, $originY));
        imagedestroy($framedPng);
        self::assertSame(127, $rgba['alpha'], 'PNG alpha transparency must be preserved inside movie frame');
    }

    public function testFunctionUploadIsolatesExceptionsClearsStaleMetadataAndPreservesWorkingPosterOnFfmpegFailure(): void
    {
        // 1. Exception isolation in both vjs_upload_file() and vjs_end_add_uploaded_file() (never breaks upload JSON!)
        $GLOBALS['conf'] = ['enable_synchronization' => true];
        PiwigoTestStubs::$queryHandler = static function (string $sql): array {
            throw new \RuntimeException('Simulated DB failure');
        };

        self::assertSame('jpg', vjs_upload_file('jpg', '/tmp/test.mp4'));
        vjs_end_add_uploaded_file(['id' => 99]);
        self::assertNotEmpty($GLOBALS['logger']->messages);

        // 2. Replacement clears stale GPS & date_creation AND preserves existing on-disk poster if FFmpeg fails (BUG-MEDIA-029)
        PiwigoTestStubs::reset();
        $GLOBALS['logger']->messages = [];

        $binDir = $this->tmpDir . '/up_fail_bins';
        $this->createFakeExecutable(
            $binDir,
            'ffprobe',
            'if [ "$1" = "-version" ]; then echo "ffprobe 6.1"; exit 0; fi' . "\n"
            . 'printf \'{"format":{"size":"4096","duration":"8.0"},"streams":[{"codec_type":"video","width":640,"height":360}]}\''
        );
        $this->createFakeExecutable(
            $binDir,
            'ffmpeg',
            'if [ "$1" = "-version" ]; then echo "ffmpeg 6.1"; exit 0; fi' . "\n"
            . 'exit 1'
        );

        $vidDir = $this->tmpDir . '/up_rep';
        $repDir = $vidDir . '/pwg_representative';
        mkdir($repDir, 0775, true);
        $vidFile = $vidDir . '/replaced.mp4';
        file_put_contents($vidFile, 'mp4');
        file_put_contents($repDir . '/replaced.jpg', 'PIWIGO-CREATED-POSTER');

        $GLOBALS['conf'] = [
            'enable_synchronization' => true,
            'ffmpeg_dir'             => $binDir,
            'vjs_mediainfo_dir'      => $binDir,
            'vjs_exiftool_dir'       => $binDir,
            'never_delete_originals' => false,
            'vjs_sync'               => 'corrupt-non-array-payload', // Must be safely normalized by VjsSyncOptions::fromConfig()
        ];

        $row = [['id' => 88, 'file' => 'replaced.mp4', 'path' => $vidFile, 'representative_ext' => 'jpg']];
        PiwigoTestStubs::$queryHandler = static function (string $sql) use ($row): array {
            if (str_starts_with(ltrim($sql), 'SELECT')) {
                return $row;
            }
            return [];
        };

        vjs_end_add_uploaded_file(['id' => 88]);

        $joined = implode("\n", PiwigoTestStubs::$queries);
        self::assertMatchesRegularExpression(
            '/UPDATE\s+piwigo_images\s+SET[^;]*`?latitude`?\s*=\s*NULL[^;]*`?longitude`?\s*=\s*NULL[^;]*`?date_creation`?\s*=\s*NULL/i',
            $joined,
            'Replacement must reset stale latitude, longitude, and date_creation to NULL'
        );
        self::assertSame('PIWIGO-CREATED-POSTER', file_get_contents($repDir . '/replaced.jpg'), 'Working poster must survive FFmpeg failure');
        self::assertDoesNotMatchRegularExpression(
            '/`?representative_ext`?\s*=\s*NULL/i',
            $joined,
            'representative_ext must NOT be wiped to NULL when the poster file already exists on disk'
        );

        // 3. When Piwigo deleted the old poster on replacement (file absent on disk), representative_ext IS cleared to NULL
        PiwigoTestStubs::reset();
        @unlink($repDir . '/replaced.jpg');
        PiwigoTestStubs::$queryHandler = static function (string $sql) use ($row): array {
            if (str_starts_with(ltrim($sql), 'SELECT')) {
                return $row;
            }
            return [];
        };
        vjs_end_add_uploaded_file(['id' => 88]);
        $joinedMissing = implode("\n", PiwigoTestStubs::$queries);
        self::assertMatchesRegularExpression(
            '/`?representative_ext`?\s*=\s*NULL/i',
            $joinedMissing,
            'representative_ext must be cleared to NULL when the referenced poster file is absent on disk'
        );
    }

    public function testOwnedFilesPreserveAllPhase0SecurityInvariants(): void
    {
        foreach (self::OWNED_FILES as $relPath) {
            $absPath = $this->repoRoot . '/' . $relPath;
            $source = (string) file_get_contents($absPath);

            self::assertMatchesRegularExpression("/defined\s*\(\s*'PHPWG_ROOT_PATH'\s*\)/", $source, $relPath);
            self::assertSame(0, preg_match('/\b(shell_exec|exec|system|passthru|popen)\s*\(/i', $source), $relPath);
            self::assertSame(0, preg_match('/\b(?:safe_)?unserialize\s*\(/i', $source), $relPath);
            self::assertSame(0, preg_match('/conf_update_param\s*\([^)]*serialize\s*\(/i', $source), $relPath);

            preg_match_all('/\bdie\s*\(/i', $source, $dies);
            self::assertCount(1, $dies[0], "{$relPath} must only use die() in PHPWG_ROOT_PATH guard");
        }

        $commonSource = (string) file_get_contents($this->repoRoot . '/include/function_common.php');
        self::assertStringNotContainsString('$_POST', $commonSource, 'function_common.php must never reference $_POST');
    }
}
