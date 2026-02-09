<?php
require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Models\Image;
use App\Core\Logger;

// Mock session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

echo "Starting Performance/Health Check...\n";

try {
    // 1. Check Database Connection
    $start = microtime(true);
    $db = Database::getInstance();
    $conn = $db->getConnection();
    $end = microtime(true);
    echo "[PASS] Database connection successful (" . round(($end - $start) * 1000, 2) . "ms)\n";

    // 2. Check Image Model getRandom
    // Need a user and image to test properly, but we can just check if the query executes without error
    // We'll mock the query execution if no data exists
    $imageModel = new Image();
    
    // Create a dummy user if not exists (for testing)
    // Actually, let's just try to call getRandom with a non-existent user and see if it fails gracefully
    $start = microtime(true);
    $result = $imageModel->getRandom('non_existent_user', 'pc');
    $end = microtime(true);
    echo "[PASS] Image::getRandom executed (" . round(($end - $start) * 1000, 2) . "ms)\n";
    
    if ($result === false) {
        echo "       (Result: No image found, which is expected for non-existent user)\n";
    }

    // 3. Check ImageCompressor tool check
    $compressor = new \App\Services\ImageCompressor();
    $start = microtime(true);
    // accessing a private method/property isn't easy, but we can call a public method that uses it
    // smartCompress requires a file. We can create a dummy file.
    $dummyFile = __DIR__ . '/dummy_test_image.txt';
    file_put_contents($dummyFile, 'dummy content');
    
    // It will fail because it's not an image, but it should trigger the tool check
    $compressor->smartCompress($dummyFile);
    
    // Call it again to test cache
    $compressor->smartCompress($dummyFile);
    $end = microtime(true);
    echo "[PASS] ImageCompressor tool check executed (" . round(($end - $start) * 1000, 2) . "ms)\n";
    
    unlink($dummyFile);

} catch (Throwable $e) {
    echo "[FAIL] Error: " . $e->getMessage() . "\n";
    echo $e->getTraceAsString();
    exit(1);
}

echo "All checks passed.\n";
