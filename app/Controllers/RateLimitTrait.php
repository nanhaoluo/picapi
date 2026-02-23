<?php

namespace App\Controllers;

use App\Core\Logger;
use App\Core\SecurityMiddleware;

trait RateLimitTrait
{
    /**
     * IP Rate Limit Check
     * Uses rate_limits table (ip, count, start_time)
     * 
     * @param string $key Unique key (e.g. "preview_1.2.3.4")
     * @param int $limit Max requests per window
     * @param int $window Window size in seconds
     * @return bool True if allowed, False if limited
     */
    protected function checkIpRateLimit(string $key, int $limit = 60, int $window = 60): bool
    {
        try {
            return SecurityMiddleware::checkRateLimit($key, $limit, $window);
        } catch (\Throwable $e) {
            Logger::error("RateLimit Error: " . $e->getMessage());
            return false;
        }
    }
}
