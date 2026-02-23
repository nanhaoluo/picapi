<?php

namespace App\Services\Storage;

/**
 * Interface for storage backends
 * Supports Local, S3, OSS, etc.
 */
interface StorageInterface
{
    /**
     * Store content to a file
     * @param string $path Relative path in storage
     * @param string $content File content
     * @return string Public URL or Path
     */
    public function put(string $path, string $content): string;

    /**
     * Delete a file
     * @param string $path Relative path in storage
     * @return bool
     */
    public function delete(string $path): bool;

    /**
     * Get publicly accessible URL
     * @param string $path Relative path in storage
     * @return string
     */
    public function url(string $path): string;
}
