<?php

declare(strict_types=1);

namespace Companion\Infrastructure;

use Easy\Container\Attributes\Inject;

/**
 * The versions of the Portia app that this Portia hands out, as built and signed for a release.
 *
 * A release is an installer and its signature dropped in the private storage, never in the web root:
 * `var/private/companion/windows/Portia_0.5.1_x64-setup.exe` and `Portia_0.5.1_x64-setup.exe.sig`. The newest
 * version with both files is the one offered. The app checks the signature against the public key it ships with:
 * this side only serves files (docs/developer/COMPANION-RELEASES.md).
 */
final class CompanionReleases
{
    /** Platform => architecture the installers are built for, and how they are named. */
    private const PLATFORMS = [
        'windows' => ['arch' => 'x86_64', 'pattern' => '/^Portia_(\d+\.\d+\.\d+)_x64-setup\.exe$/'],
    ];

    public function __construct(
        #[Inject('config.dirs.private')]
        private string $privateDir,
    ) {
    }

    public function knows(string $platform): bool
    {
        return isset(self::PLATFORMS[$platform]);
    }

    /**
     * The installer to hand out: `$version` when given, the newest otherwise.
     *
     * @return null|array{version:string,name:string,path:string,signature:string}
     */
    public function installer(string $platform, ?string $version = null): ?array
    {
        $releases = $this->releases($platform);
        if ($version === null) {
            return $releases === [] ? null : $releases[array_key_last($releases)];
        }

        return $releases[$version] ?? null;
    }

    /**
     * What the app's updater expects when a newer version exists; null when the app is up to date (or no release
     * was dropped, or the app runs on another architecture).
     *
     * @return null|array{version:string,signature:string}
     */
    public function updateFor(string $platform, string $arch, string $currentVersion): ?array
    {
        $latest = $this->installer($platform);
        if ($latest === null || $arch !== self::PLATFORMS[$platform]['arch'] || $this->isCurrent($platform, $currentVersion)) {
            return null;
        }

        return ['version' => $latest['version'], 'signature' => $latest['signature']];
    }

    /** Whether an app at $version has the newest version handed out here; true when none is. */
    public function isCurrent(string $platform, string $version): bool
    {
        $latest = $this->installer($platform);

        return $latest === null || version_compare(ltrim($version, 'v'), $latest['version'], '>=');
    }

    /**
     * Signed installers of $platform, oldest version first.
     *
     * @return array<string,array{version:string,name:string,path:string,signature:string}>
     */
    private function releases(string $platform): array
    {
        if (!$this->knows($platform)) {
            return [];
        }
        $dir = rtrim($this->privateDir, '/\\') . '/companion/' . $platform;
        $names = is_dir($dir) ? scandir($dir) : false;

        $releases = [];
        foreach ($names === false ? [] : $names as $name) {
            if (preg_match(self::PLATFORMS[$platform]['pattern'], $name, $match) !== 1) {
                continue;
            }
            $path = $dir . '/' . $name;
            $signature = is_file($path . '.sig') ? trim((string) file_get_contents($path . '.sig')) : '';
            if (!is_file($path) || $signature === '') {
                continue;
            }
            $releases[$match[1]] = ['version' => $match[1], 'name' => $name, 'path' => $path, 'signature' => $signature];
        }
        uksort($releases, 'version_compare');

        return $releases;
    }
}
