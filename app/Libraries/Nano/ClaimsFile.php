<?php

declare(strict_types=1);

namespace App\Libraries\Nano;

/**
 * The durable claim ledger for Nano payments: one send block credits one sale,
 * once, and the record survives a restart.
 *
 * A confirmed Nano send stays valid forever and its hash is public, so replay
 * protection cannot live in memory: a process restart that forgot its claims
 * would let every old block be presented again. Each claim is appended and
 * fsynced to a file under a directory the operator configures, and every claim
 * re-reads that file, so the "block hash -> sale" record outlives the PHP
 * worker. The read, the check and the append happen under ONE exclusive lock,
 * so two workers presenting the same block at the same moment cannot both win.
 * Pure: no dependency and no network, so it unit-tests on its own.
 *
 * File format: one `HASH\tORDER\n` line per claim; the hash is upper-case so a
 * re-read in another case is the same block.
 */
final class ClaimsFile
{
    public function __construct(private readonly string $path)
    {
    }

    /**
     * Record that $blockHash settles $orderId.
     *
     * @return bool true when this is the first time the block is credited;
     *              false when the same block was already recorded for the same
     *              order (idempotent - a retried add is not a new claim)
     *
     * @throws NanoException when the block was already spent on another order,
     *                       or the order was already paid by another block -
     *                       neither is ever credited
     */
    public function claim(string $blockHash, string $orderId): bool
    {
        $hash = strtoupper(trim($blockHash));
        if (preg_match('/^[0-9A-F]{64}$/', $hash) !== 1) {
            throw new NanoException('A Nano block hash is 64 hex characters.');
        }
        if ($orderId === '' || preg_match('/[\x00-\x1F\x7F]/', $orderId) === 1) {
            // A tab or a newline in an order id could forge a second claim line.
            throw new NanoException('A Nano order id must be non-empty and free of control characters.');
        }

        $handle = $this->open();

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new NanoException('The Nano claims file is locked.');
            }

            [$byHash, $byOrder, $complete, $size] = $this->read($handle);

            if (isset($byHash[$hash])) {
                if ($byHash[$hash] === $orderId) {
                    // Make sure the directory entry of the ledger is durable
                    // too before an idempotent retry reports the claim settled.
                    $this->syncDirectory(dirname($this->path));

                    return false;
                }

                throw new NanoException('This Nano block was already used to pay another sale.');
            }

            if (isset($byOrder[$orderId]) && $byOrder[$orderId] !== $hash) {
                throw new NanoException('This sale was already paid by another Nano block.');
            }

            // A tail with no newline is an append that was cut short (a crash
            // or a failed write). It never returned success, so no sale was
            // credited by it; cut it off so the new line cannot be glued onto
            // it and form a different record. read() has proven, under this
            // same lock, that it saw every byte of the file and that the tail
            // after $complete holds no newline, so only that torn tail can go.
            if ($size > $complete && !ftruncate($handle, $complete)) {
                throw new NanoException('The Nano claims file has an incomplete last line that could not be repaired.');
            }

            $this->append($handle, $complete, $hash . "\t" . $orderId . "\n");

            // A newly created ledger is only durable once its directory entry
            // is on disk as well; sync the directory before the claim counts.
            $this->syncDirectory(dirname($this->path));

            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function isClaimed(string $blockHash): bool
    {
        if (!is_file($this->path)) {
            return false;
        }

        $handle = $this->open();

        try {
            flock($handle, LOCK_SH);
            [$byHash] = $this->read($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return isset($byHash[strtoupper(trim($blockHash))]);
    }

    /**
     * Append one claim line at $offset and make it durable: every byte written,
     * flushed, and fsynced before the claim is reported, so a sale is never
     * released on a record that is not on disk. Any failure throws, and the
     * partial bytes are cut off again where possible.
     *
     * @param resource $handle
     */
    private function append($handle, int $offset, string $line): void
    {
        if (fseek($handle, $offset) !== 0) {
            throw new NanoException('The Nano claims file could not be written.');
        }

        $length = strlen($line);
        $written = 0;
        while ($written < $length) {
            $bytes = fwrite($handle, substr($line, $written));
            if ($bytes === false || $bytes === 0) {
                ftruncate($handle, $offset);
                throw new NanoException('The Nano claim could not be written to the claims file.');
            }
            $written += $bytes;
        }

        if (!fflush($handle) || !fsync($handle)) {
            ftruncate($handle, $offset);
            throw new NanoException('The Nano claim could not be saved to disk.');
        }
    }

    /**
     * @return resource
     */
    private function open()
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            // Remember every directory mkdir is about to create, so each new
            // directory entry can be made durable in its own parent.
            $missing = [];
            for ($d = $dir; !is_dir($d) && dirname($d) !== $d; $d = dirname($d)) {
                $missing[] = $d;
            }
            if (!mkdir($dir, 0o700, true) && !is_dir($dir)) {
                throw new NanoException('The Nano claims directory could not be created.');
            }
            foreach (array_reverse($missing) as $created) {
                $this->syncDirectory(dirname($created));
            }
        }

        $existed = is_file($this->path);

        // c+: create when missing, never truncate, read and write.
        $handle = fopen($this->path, 'c+b');
        if ($handle === false) {
            throw new NanoException('The Nano claims file could not be opened.');
        }

        if (!$existed) {
            // A new, empty ledger: put its directory entry on disk now. claim()
            // syncs the directory again before any claim is reported, so a
            // crash between here and there still cannot lose a credited claim.
            try {
                $this->syncDirectory($dir);
            } catch (NanoException $e) {
                fclose($handle);

                throw $e;
            }
        }

        return $handle;
    }

    /**
     * fsync a directory so that a file or directory created in it survives a
     * crash: fsync on the file only makes its contents durable, not its name.
     *
     * PHP on Windows cannot open a directory as a stream, so there is nothing
     * to fsync; NTFS journals the metadata of a create, which is the best
     * available there. On every other platform a failure throws.
     */
    private function syncDirectory(string $dir): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }

        $handle = @fopen($dir, 'rb');
        if ($handle === false) {
            throw new NanoException('The Nano claims directory could not be opened to save it to disk.');
        }

        try {
            if (!fsync($handle)) {
                throw new NanoException('The Nano claims directory could not be saved to disk.');
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The whole file is read and the byte count is checked against the size
     * of the (locked) file. A short read - an I/O error, or anything else that
     * stops before the end - throws, so a caller never mistakes unread
     * accepted claims for a torn tail and cuts them off.
     *
     * @param resource $handle
     *
     * @return array{0: array<string, string>, 1: array<string, string>, 2: int, 3: int}
     *         claims by hash, claims by order, the byte length of the
     *         newline-terminated part of the file (an unterminated tail is an
     *         interrupted append and is never read as a claim), and the file
     *         size, which equals the number of bytes read
     *
     * @throws NanoException when the file could not be read in full
     */
    private function read($handle): array
    {
        $byHash = [];
        $byOrder = [];

        if (!rewind($handle)) {
            throw new NanoException('The Nano claims file could not be read.');
        }
        $data = stream_get_contents($handle);
        $stat = fstat($handle);
        if ($data === false || $stat === false || strlen($data) !== (int)$stat['size']) {
            throw new NanoException('The Nano claims file could not be read in full; nothing was changed.');
        }

        $size = strlen($data);
        $lastNewline = strrpos($data, "\n");
        $complete = $lastNewline === false ? 0 : $lastNewline + 1;

        foreach (explode("\n", substr($data, 0, $complete)) as $line) {
            $line = rtrim($line, "\r");
            if ($line === '') {
                continue;
            }
            $parts = explode("\t", $line, 2);
            if (count($parts) !== 2) {
                continue;
            }
            [$hash, $order] = $parts;
            $byHash[$hash] = $order;
            $byOrder[$order] = $hash;
        }

        return [$byHash, $byOrder, $complete, $size];
    }
}
