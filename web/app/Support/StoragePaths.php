<?php

namespace App\Support;

/**
 * Checks that a file path stays inside the storage folder of the projects
 * (storage/app/projects). Used wherever a path comes from the database or
 * from a collaborator, before a file is read, served, written or deleted.
 */
final class StoragePaths
{
    public static function projectsRoot(): ?string
    {
        $root = realpath(storage_path('app/projects'));

        return $root === false ? null : $root;
    }

    /**
     * The real path of an existing file inside storage/app/projects, or null.
     */
    public static function within(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }
        $root = self::projectsRoot();
        $real = realpath($path);
        if ($root === null || $real === false) {
            return null;
        }

        // the trailing separator prevents prefix matches such as /projects2
        return str_starts_with($real, $root.DIRECTORY_SEPARATOR) ? $real : null;
    }

    /**
     * Whether $file is a plain file name directly inside the existing folder
     * $dir (it need not exist yet). Rejects separators and dot segments.
     */
    public static function isDirectChild(string $dir, string $file): bool
    {
        if ($file === '' || $file === '.' || $file === '..' || strpbrk($file, "/\\\0:") !== false) {
            return false;
        }
        $realDir = realpath($dir);
        $root = self::projectsRoot();

        return $realDir !== false && $root !== null && str_starts_with($realDir, $root.DIRECTORY_SEPARATOR);
    }
}
