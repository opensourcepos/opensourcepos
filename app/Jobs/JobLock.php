<?php

namespace App\Jobs;

/**
 * Non-blocking, file-based exclusive locks under writable/jobs/, shared by
 * every code path that must not run concurrently (web-mode runner, async
 * endpoint). The handle stays open for as long as the lock is wanted.
 */
class JobLock
{
    /**
     * @return resource|null Null when another process holds the lock or the file cannot be opened.
     */
    public static function acquire(string $key)
    {
        $lockFile = WRITEPATH . 'jobs/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $key) . '.lock';

        if (!is_dir(dirname($lockFile))) {
            mkdir(dirname($lockFile), 0755, true);
        }

        $handle = fopen($lockFile, 'c');

        if ($handle === false) {
            return null;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        self::pruneStale(dirname($lockFile));

        return $handle;
    }

    /**
     * @param resource $handle
     */
    public static function release($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Removes lock files older than 1 hour so writable/jobs/ doesn't
     * accumulate one file per minute forever.
     */
    private static function pruneStale(string $dir): void
    {
        foreach (glob($dir . '/*.lock') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - 3600) {
                @unlink($file);
            }
        }
    }
}
