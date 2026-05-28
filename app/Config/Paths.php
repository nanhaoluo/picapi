<?php

namespace App\Config;

class Paths
{
    public const ROOT = __DIR__ . '/../../';
    public const APP = self::ROOT . 'app/';
    public const STORAGE = self::ROOT . 'storage/';
    public const CONFIG = self::STORAGE . 'config.php';
    public const FIREWALL_CONFIG = self::STORAGE . 'firewall_config.json';
    public const UPLOADS = self::ROOT . 'public/uploads/';
    public const TEMP = self::ROOT . 'public/temp/';
    public const LOG = self::ROOT . 'log/';
    public const PUBLIC_DIR = self::ROOT . 'public/';
}
