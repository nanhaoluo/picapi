<?php
// Test: GIF loaded as truecolor then converted to WebP
for ($dim = 1; $dim <= 50; $dim += 10) {
    $img = imagecreatetruecolor($dim, $dim);
    $c = imagecolorallocate($img, 128, 64, 200);
    imagefill($img, 0, 0, $c);
    $tmp = tempnam(sys_get_temp_dir(), 'src_');
    imagegif($img, $tmp);
    imagedestroy($img);

    $loaded = @imagecreatefromgif($tmp);
    if (!$loaded) {
        echo "GIF {$dim}x{$dim}: LOAD FAILED\n";
        unlink($tmp);
        continue;
    }

    // Check if palette
    echo "GIF {$dim}x{$dim}: truecolor=" . (imageistruecolor($loaded) ? 'yes' : 'no');

    // Convert palette to truecolor like the real code does for PNG
    imagepalettetotruecolor($loaded);
    imagealphablending($loaded, true);
    imagesavealpha($loaded, true);

    echo " -> after convert: truecolor=" . (imageistruecolor($loaded) ? 'yes' : 'no');

    $dest = tempnam(sys_get_temp_dir(), 'dst_');
    @imagewebp($loaded, $dest, 85);
    imagedestroy($loaded);
    clearstatcache(true, $dest);
    $sz = @filesize($dest);
    echo " webp_size=$sz\n";
    unlink($tmp);
    unlink($dest);
}
