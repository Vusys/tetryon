<?php

declare(strict_types=1);

namespace Vusys\Tetryon\Core\Support;

use Composer\InstalledVersions;

/**
 * Which build of Tetryon is running, e.g. `v0.9.0`, `dev-master 86cd9da` or
 * `v0.9.0-3-g1a2b3c4-dirty`.
 */
final class Build
{
    private const string PACKAGE = 'vusys/tetryon';

    public static function describe(): string
    {
        // A checkout answers for itself. When one is symlinked into another
        // project's vendor/, Composer still reports the version it installed
        // there, not the code that is running.
        $root = dirname(__DIR__, 3);
        if (file_exists("{$root}/.git")) {
            exec('git -C '.escapeshellarg($root).' describe --tags --always --dirty 2>/dev/null', $output, $status);
            if ($status === 0 && ($output[0] ?? '') !== '') {
                return $output[0];
            }
        }

        if (! InstalledVersions::isInstalled(self::PACKAGE)) {
            return 'unknown build';
        }

        $version = InstalledVersions::getPrettyVersion(self::PACKAGE) ?? 'unknown build';
        $reference = InstalledVersions::getReference(self::PACKAGE);

        return str_contains($version, 'dev') && $reference !== null
            ? $version.' '.substr($reference, 0, 7)
            : $version;
    }
}
