<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Nano\AtomicFile;
use PHPUnit\Framework\TestCase;

/**
 * The Nano quote saved with a suspended sale is rewritten all at once: a
 * failed write keeps the last good copy, never a truncated one. Pure file
 * system, no database.
 */
final class NanoAtomicFileTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ospos-nano-atomic-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        @chmod($this->dir, 0700);
        foreach (scandir($this->dir) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                @unlink($this->dir . '/' . $name);
            }
        }
        @rmdir($this->dir);
    }

    public function testWritesANewFileAndCreatesItsDirectory(): void
    {
        $path = $this->dir . '/12.json';
        $this->assertTrue(AtomicFile::write($path, '{"order_ref":"a"}'));
        $this->assertSame('{"order_ref":"a"}', file_get_contents($path));
    }

    public function testReplacesTheOldContentsAndLeavesNoTemporaryFile(): void
    {
        $path = $this->dir . '/12.json';
        $this->assertTrue(AtomicFile::write($path, '{"order_ref":"a","price_raw":"1"}'));
        $this->assertTrue(AtomicFile::write($path, '{"order_ref":"b"}'));
        $this->assertSame('{"order_ref":"b"}', file_get_contents($path));
        $this->assertSame(['12.json'], array_values(array_diff(scandir($this->dir) ?: [], ['.', '..'])));
    }

    public function testAFailedWriteKeepsTheLastGoodCopy(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            // root writes through a read-only directory; use a path whose
            // parent is a file instead, which no user can write into.
            $path = $this->dir . '/12.json';
            $this->assertTrue(AtomicFile::write($path, 'good'));
            $this->assertFalse(AtomicFile::write($path . '/child.json', 'new'));
            $this->assertSame('good', file_get_contents($path));
            return;
        }

        $path = $this->dir . '/12.json';
        $this->assertTrue(AtomicFile::write($path, 'good'));
        chmod($this->dir, 0500);
        $this->assertFalse(AtomicFile::write($path, 'new contents'));
        chmod($this->dir, 0700);
        $this->assertSame('good', file_get_contents($path));
    }
}
