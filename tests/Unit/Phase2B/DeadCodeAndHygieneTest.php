<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase2B;

use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Config\PluginConfig;
use PiwigoVideoJs\Metadata\MediainfoExtractor;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * Phase 2B dead-code, commented-out debug, mimetype icon, and PHP file hygiene regression suite.
 */
final class DeadCodeAndHygieneTest extends TestCase
{
    private string $repoRoot;

    protected function setUp(): void
    {
        PiwigoTestStubs::reset();
        $this->repoRoot = dirname(__DIR__, 3);
    }

    /**
     * @return list<string> Relative paths from repository root
     */
    private function collectFiles(array $roots, array $extensions): array
    {
        $files = [];
        foreach ($roots as $root) {
            $abs = $this->repoRoot . '/' . $root;
            if (is_file($abs)) {
                $files[] = $root;
                continue;
            }
            if (!is_dir($abs)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($abs, RecursiveDirectoryIterator::SKIP_DOTS)
            );
            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                if (!in_array(strtolower($file->getExtension()), $extensions, true)) {
                    continue;
                }
                $rel = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($this->repoRoot))), '/');
                $files[] = $rel;
            }
        }
        sort($files);
        return array_values(array_unique($files));
    }

    /**
     * @return list<string>
     */
    private function ownedBackendPhpFiles(): array
    {
        return $this->collectFiles(
            [
                'admin.php',
                'maintain.class.php',
                'include',
                'src/Config',
                'src/Security',
                'src/Metadata',
                'src/Sync',
            ],
            ['php']
        );
    }

    public function testAllSevenSupportedExtensionsMapToExistingValidPngIconsUnderMimetypes(): void
    {
        $extensions = MediaTypeRegistry::supportedExtensions();
        self::assertSame(['ogg', 'ogv', 'mp4', 'm4v', 'webm', 'webmv', 'strm'], $extensions);
        self::assertCount(7, $extensions);

        foreach ($extensions as $ext) {
            $iconFilename = MediaTypeRegistry::mimetypeIconFilename($ext);
            self::assertSame($ext . '.png', $iconFilename, "Unexpected icon mapping for .{$ext}");
            self::assertSame(
                $iconFilename,
                MediaTypeRegistry::mimetypeIconFilename(strtoupper($ext)),
                "Icon mapping must be case-insensitive for .{$ext}"
            );

            $iconPath = $this->repoRoot . '/mimetypes/' . $iconFilename;
            self::assertFileExists($iconPath, "Missing mimetype PNG icon for .{$ext}: {$iconPath}");
            self::assertFileIsReadable($iconPath);

            $bytes = file_get_contents($iconPath);
            self::assertIsString($bytes);
            self::assertGreaterThan(0, strlen($bytes), "Mimetype icon is empty: {$iconFilename}");
            self::assertTrue(
                str_starts_with($bytes, "\x89PNG\r\n\x1a\n"),
                "Mimetype icon does not have a valid PNG signature: {$iconFilename}"
            );

            $imageInfo = @getimagesize($iconPath);
            self::assertIsArray($imageInfo, "getimagesize() failed for {$iconFilename}");
            self::assertSame(IMAGETYPE_PNG, $imageInfo[2], "Mimetype icon is not IMAGETYPE_PNG: {$iconFilename}");
        }

        foreach (['', ' ', 'jpg', 'jpeg', 'png', 'avi', 'php', '../mp4'] as $unsupported) {
            self::assertNull(
                MediaTypeRegistry::mimetypeIconFilename($unsupported),
                "Unsupported extension '{$unsupported}' must return null icon filename"
            );
        }
    }

    public function testZeroReferencesToDeletedArtifactsAcrossActiveRuntimeCode(): void
    {
        // Deleted vendor versions and orphaned admin_tech tab must not exist on disk
        foreach (['video-js-4', 'video-js-5', 'video-js-6', 'admin/admin_tech.php', 'admin/admin_tech.tpl'] as $deletedPath) {
            self::assertFileDoesNotExist(
                $this->repoRoot . '/' . $deletedPath,
                "Deleted legacy artifact still exists on disk: {$deletedPath}"
            );
        }

        $runtimeFiles = $this->collectFiles(
            ['admin.php', 'maintain.class.php', 'main.inc.php', 'include', 'src', 'admin', 'template', 'assets'],
            ['php', 'tpl', 'js', 'css']
        );
        self::assertNotEmpty($runtimeFiles);

        $strictlyForbidden = [
            'video-js-4',
            'video-js-5',
            'video-js-6',
            'admin_tech',
            'redtube-skin.css',
            'bluebox-skin.css',
        ];

        $violations = [];
        foreach ($runtimeFiles as $relPath) {
            $source = (string) file_get_contents($this->repoRoot . '/' . $relPath);
            foreach ($strictlyForbidden as $needle) {
                if (stripos($source, $needle) !== false) {
                    $violations[] = "{$relPath} references deleted artifact '{$needle}'";
                }
            }

            // vjs-redtube-skin is ONLY permitted inside PluginConfig's explicit legacy migration mapping
            if ($relPath !== 'src/Config/PluginConfig.php') {
                if (str_ends_with($relPath, '.php')) {
                    $tokens = token_get_all($source);
                    foreach ($tokens as $tok) {
                        if (is_array($tok) && ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT)) {
                            continue;
                        }
                        $text = is_array($tok) ? $tok[1] : $tok;
                        if (stripos($text, 'vjs-redtube-skin') !== false) {
                            $line = is_array($tok) ? $tok[2] : 0;
                            $violations[] = "{$relPath}:{$line} references 'vjs-redtube-skin' outside legacy migration table";
                        }
                    }
                } elseif (stripos($source, 'vjs-redtube-skin') !== false) {
                    $violations[] = "{$relPath} references 'vjs-redtube-skin' outside legacy migration table";
                }
            }
        }

        self::assertSame([], $violations, "Found references to deleted artifacts:\n" . implode("\n", $violations));

        // Verify PluginConfig exposes ONLY skins backed by real files under video-js-7/
        $skins = PluginConfig::availableSkins();
        self::assertArrayNotHasKey('vjs-redtube-skin', $skins);
        self::assertArrayNotHasKey('vjs-bluebox-skin', $skins);
        self::assertArrayHasKey(PluginConfig::DEFAULT_SKIN, $skins);
        foreach (array_keys($skins) as $skinKey) {
            $cssFile = PluginConfig::skinCssFile($skinKey);
            self::assertFileExists(
                $this->repoRoot . '/video-js-7/' . $cssFile,
                "Skin '{$skinKey}' references missing Video.js 7 CSS asset: {$cssFile}"
            );
        }
        self::assertSame('video-js.min.css', PluginConfig::skinCssFile('vjs-redtube-skin'));
    }

    public function testZeroCommentedOutDebugLinesInIncludeAndSrc(): void
    {
        $phpFiles = $this->collectFiles(['admin.php', 'maintain.class.php', 'include', 'src'], ['php']);
        self::assertNotEmpty($phpFiles);

        $debugCommentPatterns = [
            '/^(?:print_r|var_dump|var_export|printf|shell_exec|exec|system|passthru|popen|logMetadata)\s*\(/i',
            '/^print\s+(?:[\'"\$]|\()/i',
            '/^\$[a-zA-Z0-9_>\[\]\'"]+\s*=\s*(?:shell_exec|exec|system|passthru|popen)\s*\(/i',
            '/^die\s*\(/i',
        ];

        $violations = [];
        foreach ($phpFiles as $relPath) {
            $source = (string) file_get_contents($this->repoRoot . '/' . $relPath);
            $tokens = token_get_all($source);
            foreach ($tokens as $tok) {
                if (!is_array($tok) || $tok[0] !== T_COMMENT) {
                    continue;
                }
                $startLine = $tok[2];
                $lines = preg_split('/\r\n|\r|\n/', $tok[1]);
                if (!is_array($lines)) {
                    continue;
                }
                foreach ($lines as $offset => $rawLine) {
                    $clean = preg_replace('#^\s*(?://|\#|/\*+|\*+/?)#', '', $rawLine);
                    $clean = trim((string) preg_replace('#\*/\s*$#', '', (string) $clean));
                    if ($clean === '') {
                        continue;
                    }
                    foreach ($debugCommentPatterns as $pattern) {
                        if (preg_match($pattern, $clean) === 1) {
                            $lineNum = $startLine + $offset;
                            $violations[] = "{$relPath}:{$lineNum} => {$clean}";
                            break;
                        }
                    }
                }
            }
        }

        self::assertSame([], $violations, "Found commented-out debug statements:\n" . implode("\n", $violations));
    }

    public function testZeroWriteOnlyExifWarningAssignmentsOrDeadLegacySymbols(): void
    {
        $phpFiles = $this->collectFiles(['admin.php', 'maintain.class.php', 'include', 'src'], ['php']);
        $violations = [];
        foreach ($phpFiles as $relPath) {
            $source = (string) file_get_contents($this->repoRoot . '/' . $relPath);
            if (preg_match('/\$exif\s*\[\s*[\'"]warning[\'"]\s*\]\s*=/i', $source) === 1) {
                $violations[] = "{$relPath} assigns write-only \$exif['warning'] (ARCH-MISSED-006)";
            }
        }
        self::assertSame([], $violations, implode("\n", $violations));

        // Verify MediainfoExtractor routes MediaInfo version 0.1 diagnostics into warnings[], never exif['warning']
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Mediainfo version="0.1">
  <File>
    <track type="General">
      <Duration>5000</Duration>
      <FileSize>10240</FileSize>
    </track>
    <track type="Video">
      <Width>640</Width>
      <Height>360</Height>
    </track>
  </File>
</Mediainfo>
XML;
        $parsed = MediainfoExtractor::parseRawToArray($xml, 'clip.mp4');
        self::assertSame([], $parsed['errors']);
        self::assertNotEmpty($parsed['warnings']);
        self::assertArrayNotHasKey('warning', $parsed['exif']);

        // DEAD-002: dead uncalled logMetadata() debug helper must be removed from include/function_metadata.php
        require_once $this->repoRoot . '/include/function_metadata.php';
        self::assertFalse(function_exists('logMetadata'), 'Dead debug function logMetadata() must be removed (DEAD-002)');

        // DEAD-003: maintain.class.php must not declare a redundant empty deactivate() override
        require_once $this->repoRoot . '/maintain.class.php';
        $maintainRef = new ReflectionClass(\piwigo_videojs_maintain::class);
        $declaresOwnDeactivate = $maintainRef->hasMethod('deactivate')
            && $maintainRef->getMethod('deactivate')->getDeclaringClass()->getName() === \piwigo_videojs_maintain::class;
        self::assertFalse(
            $declaresOwnDeactivate,
            'maintain.class.php must not declare a redundant empty deactivate() override (DEAD-003)'
        );

        // Dead no-op sample_aspect_ratio discard call must not exist in FfprobeExtractor
        $ffprobeSrc = (string) file_get_contents($this->repoRoot . '/src/Metadata/FfprobeExtractor.php');
        self::assertStringNotContainsString(
            'sample_aspect_ratio',
            $ffprobeSrc,
            'Dead no-op sample_aspect_ratio parse call must be removed from FfprobeExtractor'
        );
    }

    public function testCoreBackendPhpFilesHaveCleanHeadersNoClosingTagsNoUnusedImportsOrDeadPrivates(): void
    {
        $ownedFiles = $this->ownedBackendPhpFiles();
        self::assertNotEmpty($ownedFiles);

        $violations = [];
        foreach ($ownedFiles as $relPath) {
            $source = (string) file_get_contents($this->repoRoot . '/' . $relPath);

            if (str_starts_with($source, "\xEF\xBB\xBF")) {
                $violations[] = "{$relPath} has a UTF-8 BOM";
            }
            if (!str_starts_with($source, "<?php\n")) {
                $violations[] = "{$relPath} does not start cleanly with <?php\\n";
            }
            if (!str_ends_with($source, "\n")) {
                $violations[] = "{$relPath} is missing a trailing newline";
            }

            $tokens = token_get_all($source);
            foreach ($tokens as $tok) {
                if (is_array($tok) && $tok[0] === T_CLOSE_TAG) {
                    $violations[] = "{$relPath}:{$tok[2]} contains a closing ?> tag (whitespace hazard)";
                }
            }

            // Every non-index class file under src/{Config,Security,Metadata,Sync} must enforce strict_types=1
            if (str_starts_with($relPath, 'src/') && !str_ends_with($relPath, '/index.php')) {
                if (preg_match('/^<\?php\ndeclare\(strict_types=1\);/m', $source) !== 1) {
                    $violations[] = "{$relPath} must declare strict_types=1";
                }
            }

            // Check unused top-level `use` imports
            if (preg_match_all('/^use\s+([^;]+);/m', $source, $matches)) {
                $withoutUseLines = (string) preg_replace('/^use\s+[^;]+;/m', '', $source);
                foreach ($matches[1] as $imported) {
                    $trimmedImport = trim($imported);
                    if (preg_match('/\bas\s+(\w+)$/i', $trimmedImport, $aliasMatch) === 1) {
                        $symbol = $aliasMatch[1];
                    } else {
                        $parts = explode('\\', $trimmedImport);
                        $symbol = end($parts);
                    }
                    if ($symbol !== false && $symbol !== '' && preg_match('/\b' . preg_quote($symbol, '/') . '\b/', $withoutUseLines) !== 1) {
                        $violations[] = "{$relPath} has unused use import: {$trimmedImport}";
                    }
                }
            }

            // Check dead private methods and private constants
            if (preg_match_all('/private\s+(?:static\s+)?function\s+(\w+)\s*\(/', $source, $privMethods)) {
                foreach ($privMethods[1] as $method) {
                    if (preg_match_all('/\b' . preg_quote($method, '/') . '\b/', $source) < 2) {
                        $violations[] = "{$relPath} has dead private method: {$method}()";
                    }
                }
            }
            if (preg_match_all('/private\s+const\s+(\w+)\s*=/', $source, $privConsts)) {
                foreach ($privConsts[1] as $constName) {
                    if (preg_match_all('/\b' . preg_quote($constName, '/') . '\b/', $source) < 2) {
                        $violations[] = "{$relPath} has dead private constant: {$constName}";
                    }
                }
            }
        }

        // Root admin.php must guard against direct execution
        $rootAdminSrc = (string) file_get_contents($this->repoRoot . '/admin.php');
        if (!str_contains($rootAdminSrc, 'PHPWG_ROOT_PATH')) {
            $violations[] = 'admin.php is missing PHPWG_ROOT_PATH direct-access guard';
        }

        // Internal swarm board references must not remain in production comments
        $syncAdapterSrc = (string) file_get_contents($this->repoRoot . '/include/function_sync.php');
        if (str_contains($syncAdapterSrc, 'board #')) {
            $violations[] = 'include/function_sync.php contains stale internal board # comment';
        }

        self::assertSame([], $violations, "PHP file hygiene violations found:\n" . implode("\n", $violations));
    }

    public function testProceduralAdaptersDoNotLeakInternalTemporaryVariables(): void
    {
        $repoRoot = $this->repoRoot;

        // 1. include/function_dependencies.php procedural include mode must unset $vjsConfForDeps
        $leakedFromDeps = (static function () use ($repoRoot): array {
            $conf = ['ffmpeg_dir' => '/nonexistent_vjs_test_dir'];
            $sync_options = ['metadata' => true, 'poster' => false, 'thumb' => false, 'posteroverlay' => false];
            $warnings = [];
            include $repoRoot . '/include/function_dependencies.php';
            return array_values(array_intersect(array_keys(get_defined_vars()), ['vjsConfForDeps']));
        })();
        self::assertSame([], $leakedFromDeps, 'function_dependencies.php leaked internal variable into caller scope');

        // 2. include/function_sync.php procedural include mode must unset $vjsResult and $vjsPrev*
        $leakedFromSync = (static function () use ($repoRoot): array {
            $query = 'SELECT id, file, path, representative_ext FROM piwigo_images WHERE 1=0';
            $sync_options = [
                'metadata' => false,
                'representative' => false,
                'poster' => false,
                'thumb' => false,
                'simulate' => true,
            ];
            $errors = [];
            $warnings = [];
            $infos = [];
            include $repoRoot . '/include/function_sync.php';
            return array_values(array_intersect(
                array_keys(get_defined_vars()),
                ['vjsPrevErrors', 'vjsPrevWarnings', 'vjsPrevInfos', 'vjsResult']
            ));
        })();
        self::assertSame([], $leakedFromSync, 'function_sync.php leaked internal temporary variables into caller scope');
    }
}
