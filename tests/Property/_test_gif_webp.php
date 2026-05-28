<?php
$img = imagecreatetruecolor(1, 1);
$c = imagecolorallocate($img, 128, 128, 128);
imagefill($img, 0, 0, $c);
$tmp = tempnam(sys_get_temp_dir(), 'test_gif_');
imagegif($img, $tmp);
imagedestroy($img);
echo 'GIF size: ' . filesize($tmp) . PHP_EOL;

$gif = imagecreatefromgif($tmp);
echo 'GIF loaded: ' . ($gif ? 'yes' : 'no') . PHP_EOL;

if ($gif) {
    $dest = tempnam(sys_get_temp_dir(), 'test_webp_');
    $r = @imagewebp($gif, $dest, 85);
    echo 'imagewebp result: ' . ($r ? 'true' : 'false') . PHP_EOL;
    clearstatcache(true, $dest);
    echo 'WebP exists: ' . (file_exists($dest) ? 'yes' : 'no') . PHP_EOL;
    echo 'WebP size: ' . @filesize($dest) . PHP_EOL;
    if (filesize($dest) > 0) {
        $h = fread(fopen($dest, 'rb'), 12);
        echo 'Header hex: ' . bin2hex($h) . PHP_EOL;
    }
    imagedestroy($gif);
    unlink($dest);
}
unlink($tmp);
