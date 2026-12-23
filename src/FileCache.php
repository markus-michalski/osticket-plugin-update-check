<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck;

use Closure;

/**
 * Simple file-based cache for GitHub API responses.
 *
 * Stores cached data as JSON files with TTL expiry.
 * Gracefully handles unwritable directories.
 */
class FileCache
{
    private string $cacheDir;

    public function __construct(string $cacheDir)
    {
        $this->cacheDir = rtrim($cacheDir, '/');
    }

    /**
     * Get a cached value by key.
     *
     * @return mixed|null Cached data or null if expired/missing
     */
    public function get(string $key): mixed
    {
        $file = $this->getFilePath($key);

        if (!$this->isPrivateDirectory() || !is_file($file)) {
            return null;
        }

        $content = @file_get_contents($file);
        if ($content === false) {
            return null;
        }

        $entry = json_decode($content, true);
        if (!is_array($entry) || !is_int($entry['expires_at'] ?? null) || !isset($entry['data'])) {
            @unlink($file);
            return null;
        }

        // Check TTL
        if (time() > $entry['expires_at']) {
            @unlink($file);
            return null;
        }

        return $entry['data'];
    }

    /**
     * Store a value in cache with TTL.
     */
    public function set(string $key, mixed $value, int $ttl): void
    {
        if (!$this->ensureDirectory()) {
            return;
        }

        $entry = [
            'expires_at' => time() + $ttl,
            'data' => $value,
        ];

        // Write and rename, so an existing entry is replaced and never written through
        $temp = tempnam($this->cacheDir, 'tmp');
        if ($temp === false) {
            return;
        }

        $json = json_encode($entry);
        if ($json === false || @file_put_contents($temp, $json) === false || !@rename($temp, $this->getFilePath($key))) {
            @unlink($temp);
        }
    }

    /**
     * Whether entries can be read and written.
     *
     * @param bool $create Create a missing directory, owned by the current user
     */
    public function isUsable(bool $create): bool
    {
        if ($create && !is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0700, true);
        }

        return $this->isPrivateDirectory();
    }

    /**
     * Runs the task unless another process holds the lock. Does not wait.
     *
     * @param Closure(): void $task
     */
    public function withLock(Closure $task): void
    {
        $lock = $this->isPrivateDirectory() ? @fopen($this->cacheDir . '/refresh.lock', 'c') : false;
        if ($lock === false) {
            return;
        }

        try {
            if (flock($lock, LOCK_EX | LOCK_NB)) {
                $task();
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * Remove all cache entries.
     */
    public function clear(): void
    {
        if (!is_dir($this->cacheDir)) {
            return;
        }

        $files = glob($this->cacheDir . '/*.json');
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            @unlink($file);
        }
    }

    private function getFilePath(string $key): string
    {
        // Sanitize key to safe filename. Dots stay, so that repositories "a.b" and "a_b"
        // do not share an entry. The ".json" suffix keeps "." and ".." harmless.
        $safe = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $key);
        return $this->cacheDir . '/' . $safe . '.json';
    }

    private function ensureDirectory(): bool
    {
        if ($this->isUsable(true)) {
            return true;
        }

        error_log('[UpdateCheck] Cache disabled, directory is not private: ' . $this->cacheDir);
        return false;
    }

    /** The system temp directory is shared, so only use a directory nobody else can access. */
    private function isPrivateDirectory(): bool
    {
        clearstatcache();

        if (is_link($this->cacheDir) || !is_dir($this->cacheDir) || !is_writable($this->cacheDir)) {
            return false;
        }

        // Windows has no POSIX permission bits
        if (DIRECTORY_SEPARATOR === '\\') {
            return true;
        }

        if ((fileperms($this->cacheDir) & 0077) !== 0) {
            return false;
        }

        return !function_exists('posix_geteuid') || fileowner($this->cacheDir) === posix_geteuid();
    }
}
