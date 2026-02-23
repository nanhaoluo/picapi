<?php

namespace App\Core;

/**
 * Request Helper
 * Provides safe access to request data, solving stream read-once issues.
 */
class Request
{
    private static ?string $rawBody = null;

    /**
     * Get raw request body (safe for multiple reads)
     * 
     * Handles the issue where php://input can only be read once in some environments.
     * Caches the content for subsequent calls.
     * 
     * @return string
     */
    public static function getRawBody(): string
    {
        if (self::$rawBody === null) {
            $input = file_get_contents('php://input');
            self::$rawBody = $input !== false ? $input : '';
        }
        return self::$rawBody;
    }
}
