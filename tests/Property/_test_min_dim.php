<?php
foreach (['image/jpeg', 'image/png', 'image/gif'] as $mime) {
    for ($dim = 1; $dim <= 10; $dim++) {
        $img = imagecreatetruecolor($dim, $dim);
        $c = imagecolorallocate($img, 128, 64, 200);
        imagefill($img, 0, 0, $c);
        $tmp = tempnam(sys_get_temp_dir(), 'src_');
        match ($mime) {
            'image/jpeg' => imagejpeg($img, $tmp, 90),
            'image/png' => imagepng($img, $tmp, 6),
            'image/gif' => imagegif($img, $tmp),
        };
        imagedestroy($img);

        $loaded = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($tmp),
            'image/png' => @imagecreatefrompng($tmp),
            'image/gif' => @imagecreatefromgif($tmp),
        };
        if (!$loaded) {
            echo "$mime {$dim}x{$dim}: LOAD FAILED\n";
            unlink($tmp);
            continue;
        }

        $dest = tempnam(sys_get_temp_dir(), 'dst_');
        @imagewebp($loaded, $dest, 85);
        imagedestroy($loaded);
        clearstatcache(true, $dest);
        $sz = @filesize($dest);
        echo "$mime {$dim}x{$dim}: size=$sz\n";
        unlink($tmp);
        unlink($dest);
    }
}
