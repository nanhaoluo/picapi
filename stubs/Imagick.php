<?php

if (!class_exists('Imagick')) {
    class Imagick {
        const RESOURCETYPE_MEMORY = 1;
        const RESOURCETYPE_MAP = 2;

        public function __construct($files = null) {}
        public static function setResourceLimit($type, $limit) {}
        public function setImageFormat($format) {}
        public function setImageCompressionQuality($quality) {}
        public function writeImage($filename = null) { return true; }
        public function clear() {}
        public function destroy() {}
    }
}
