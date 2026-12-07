<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Admin;

/**
 * Strict allowlist router for the VideoJS administration tabs (config | sync).
 * Prevents local file inclusion (SEC-EXEC-006) and enforces Piwigo's enable_synchronization gate.
 */
final class AdminRouter
{
    public const TAB_CONFIG = 'config';
    public const TAB_SYNC = 'sync';

    /**
     * Returns the list of admin tabs permitted under the current Piwigo configuration.
     *
     * @param array<string, mixed> $conf
     * @return list<string>
     */
    public static function allowedTabs(array $conf): array
    {
        $tabs = [self::TAB_CONFIG];
        if (!empty($conf['enable_synchronization'])) {
            $tabs[] = self::TAB_SYNC;
        }

        return $tabs;
    }

    /**
     * Resolves a requested admin tab against the strict allowlist, falling back to 'config'.
     *
     * @param array<string, mixed> $conf
     */
    public static function resolveTab(mixed $requestedTab, array $conf): string
    {
        if (!is_string($requestedTab)) {
            return self::TAB_CONFIG;
        }

        $allowed = self::allowedTabs($conf);
        if (!in_array($requestedTab, $allowed, true)) {
            return self::TAB_CONFIG;
        }

        return $requestedTab;
    }

    /**
     * Maps a validated tab identifier to fixed absolute template and controller file paths.
     * Never interpolates untrusted input into filesystem paths.
     *
     * @return array{tpl: string, php: string}
     */
    public static function tabFiles(string $tab, string $adminDir): array
    {
        $dir = rtrim($adminDir, "/\\");

        return match ($tab) {
            self::TAB_SYNC => [
                'tpl' => $dir . '/admin_sync.tpl',
                'php' => $dir . '/admin_sync.php',
            ],
            default => [
                'tpl' => $dir . '/admin_config.tpl',
                'php' => $dir . '/admin_config.php',
            ],
        };
    }
}
