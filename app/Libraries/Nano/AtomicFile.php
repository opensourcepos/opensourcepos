<?php

declare(strict_types=1);

namespace App\Libraries\Nano;

/**
 * Replace a small file all at once, or not at all.
 *
 * The Nano quote saved with a suspended sale may be all that lets a payer's
 * block be verified later, so a failed rewrite must leave the last good copy
 * in place: never a truncated or half-written one. The new contents go to a
 * temporary file in the same directory, are flushed to disk, and only then
 * renamed over the old file (rename within one directory is atomic).
 */
final class AtomicFile
{
    /**
     * @return bool true when $path now holds exactly $contents; false leaves
     *              any earlier file at $path unchanged
     */
    public static function write(string $path, string $contents): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }

        $tmp = @tempnam($dir, '.' . basename($path) . '.');
        if ($tmp === false || dirname($tmp) !== $dir) {
            // tempnam() falls back to the system temp dir when $dir is not
            // writable; a rename from there would not be atomic.
            if (is_string($tmp)) {
                @unlink($tmp);
            }
            return false;
        }

        $ok = false;
        $handle = @fopen($tmp, 'wb');
        if ($handle !== false) {
            $written = @fwrite($handle, $contents);
            $ok = $written === strlen($contents) && @fflush($handle);
            if ($ok && function_exists('fsync')) {
                $ok = @fsync($handle);
            }
            $ok = @fclose($handle) && $ok;
        }

        if ($ok) {
            @chmod($tmp, 0600);
            $ok = @rename($tmp, $path);
        }

        if (!$ok) {
            @unlink($tmp);
        }

        return $ok;
    }
}
