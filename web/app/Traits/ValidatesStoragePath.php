<?php

namespace App\Traits;

use App\Support\StoragePaths;

trait ValidatesStoragePath
{
    /**
     * Validate that a file path is within the allowed storage directory.
     *
     * @param  string  $path  The path to validate
     * @return string|null The validated real path, or null if invalid
     */
    private function validateStoragePath(string $path): ?string
    {
        return StoragePaths::within($path);
    }
}
