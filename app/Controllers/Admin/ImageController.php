<?php

namespace App\Controllers\Admin;

use App\Models\Image;
use App\Models\User;
use App\Core\Logger;
use App\Core\Queue;
use App\Services\ImageUploader;
use App\Services\RemoteUrlGuard;

class ImageController extends BaseController
{
    // --- 图片管理 ---

    public function getImagesList()
    {
        // Prevent HTML errors from breaking JSON
        @ini_set('display_errors', 0);
        @set_time_limit(120);
        if (function_exists('gc_enable')) gc_enable();

        try {
            $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
            $offset = ($page - 1) * $limit;
            $type = isset($_GET['type']) ? $_GET['type'] : 'all';
            $search = isset($_GET['search']) ? $_GET['search'] : '';
            $username = isset($_GET['username']) ? $_GET['username'] : null;

            // Access control: Non-admin users can only see their own images
            if (!User::isSessionAdmin()) {
                $username = User::sessionUsername();
            }

            $isTrash = isset($_GET['trash']) && $_GET['trash'] === 'true';

            $imageModel = new Image();

            if ($isTrash) {
                $filterUserId = !User::isSessionAdmin() ? User::sessionUserId() : null;
                $images = $imageModel->getTrash($limit, $offset, $filterUserId);
                $total = $imageModel->countTrash($filterUserId);
            } else {
                $images = $imageModel->getList($limit, $offset, $type, $search, $username);
                $total = $imageModel->countList($type, $search, $username);
            }

            $tempDir = __DIR__ . '/../../../public/temp';
            $this->ensureUploadDirWritable($tempDir);
            $allowSet = array_flip(array_map('strtolower', $this->loadLowResAllowList()));
            $imageCount = count($images);
            for ($i = 0; $i < $imageCount; $i++) {
                $row = $images[$i];
                $thumb = $tempDir . '/' . $row['hash'] . '.webp';
                $base = __DIR__ . '/../../../public/uploads/' . $row['username'] . '/' . $row['type'];
                $isRedirect = ($row['mime_type'] ?? '') === 'application/x-url-redirect';
                if ($isRedirect) {
                    $redirectUrl = trim((string)($row['description'] ?? ''));
                    if ($redirectUrl === '') {
                        $urlFile = $base . '/' . $row['hash'] . '.url';
                        $redirectUrl = file_exists($urlFile) ? trim((string)@file_get_contents($urlFile)) : null;
                    }
                    $images[$i]['is_redirect'] = true;
                    $images[$i]['redirect_url'] = $redirectUrl;
                    $images[$i]['is_low_res'] = false;
                    $images[$i]['low_res_allowed'] = true;
                    continue;
                }
                $images[$i]['thumbnail_ready'] = file_exists($thumb);

                $width = (int)($row['width'] ?? 0);
                $height = (int)($row['height'] ?? 0);
                $minSide = ($width > 0 && $height > 0) ? min($width, $height) : null;
                $hashLower = strtolower((string)$row['hash']);
                $isAllowed = isset($allowSet[$hashLower]);
                $isLowRes = ($minSide !== null)
                    ? ($minSide < 480)
                    : ((int)($row['size'] ?? 0) > 0 && (int)$row['size'] < 5120);

                $images[$i]['is_low_res'] = $isAllowed ? false : $isLowRes;
                $images[$i]['low_res_allowed'] = $isAllowed;
            }

            return $this->json([
                'images' => $images,
                'total' => $total,
                'page' => $page,
                'pages' => ceil($total / $limit)
            ]);
        } catch (\Throwable $e) {
            Logger::error('获取图片列表失败: ' . $e->getMessage());
            return $this->json(['error' => '获取图片列表失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function uploadImage()
    {
        try {
            $input = json_decode(\App\Core\Request::getRawBody(), true);
            if (!is_array($input)) {
                $input = $_POST;
            }

            $method = (string)($input['upload_method'] ?? $_POST['upload_method'] ?? 'file');
            $userId = $this->resolveUploadUserId($input);
            $manualType = $this->normalizeUploadType($input['manual_type'] ?? $input['type'] ?? $_POST['manual_type'] ?? $_POST['type'] ?? null);
            $categoryId = $this->resolveUploadCategoryId($input, $userId);
            $clientCompressed = $this->truthy($input['client_compressed'] ?? $_POST['client_compressed'] ?? false);

            $uploader = new ImageUploader();
            switch ($method) {
                case 'url':
                    $url = trim((string)($input['url'] ?? ''));
                    if ($url === '') {
                        return $this->json(['error' => 'Missing URL'], 400);
                    }
                    return $this->uploadResultJson($uploader->uploadFromUrl($url, $userId, $manualType, null, $categoryId));

                case '301':
                case 'redirect':
                    $url = trim((string)($input['url'] ?? ''));
                    if ($url === '') {
                        return $this->json(['error' => 'Missing URL'], 400);
                    }
                    return $this->uploadResultJson($uploader->create301Redirect($url, $userId, $manualType));

                case 'zip':
                    if (!isset($_FILES['file'])) {
                        return $this->json(['error' => 'Missing ZIP file'], 400);
                    }
                    return $this->uploadResultJson($uploader->uploadFromZip($_FILES['file'], $userId, $manualType, $categoryId));

                case 'file':
                default:
                    if (!isset($_FILES['file'])) {
                        return $this->json(['error' => 'Missing file'], 400);
                    }
                    return $this->uploadResultJson($uploader->uploadSingleFile($_FILES['file'], $userId, $manualType, $clientCompressed, $categoryId));
            }

        } catch (\Throwable $e) {
            Logger::error('上传失败: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            return $this->json(['error' => '上传失败', 'details' => $e->getMessage()], 500);
        }
    }

    private function uploadResultJson(array $result)
    {
        if (!empty($result['success'])) {
            return $this->json($result);
        }

        $code = (int)($result['code'] ?? 400);
        $payload = [
            'error' => $result['error'] ?? 'Upload failed',
        ];

        if (isset($result['details'])) {
            $payload['details'] = $result['details'];
        }
        if (isset($result['hash'])) {
            $payload['hash'] = $result['hash'];
        }

        return $this->json($payload, $code);
    }

    private function resolveUploadUserId(array $input): int
    {
        $userId = isset($input['user_id']) && $input['user_id'] !== ''
            ? (int)$input['user_id']
            : (int)($_SESSION['user_id'] ?? 0);

        if ($userId <= 0) {
            throw new \RuntimeException('Invalid upload user');
        }

        $user = (new User())->findById($userId);
        if (!$user) {
            throw new \RuntimeException('Upload user not found');
        }

        return $userId;
    }

    private function resolveUploadCategoryId(array $input, int $userId): ?int
    {
        $categoryId = isset($input['category_id']) && $input['category_id'] !== ''
            ? (int)$input['category_id']
            : null;

        if (!$categoryId) {
            return null;
        }

        $category = (new \App\Models\Category())->findById($categoryId);
        if (!$category || (int)$category['user_id'] !== $userId) {
            return null;
        }

        return $categoryId;
    }

    private function normalizeUploadType($type): ?string
    {
        $type = is_string($type) ? trim($type) : '';
        return in_array($type, ['pc', 'mobile'], true) ? $type : null;
    }

    private function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower((string)$value), ['1', 'true', 'yes', 'on'], true);
    }

    public function moveImage()
    {
        // 移动图片分类（PC <-> Mobile）
        // 这是一个旧功能，现在分类（pc/mobile）由客户端检测决定，
        // 但管理端可能需要手动调整。
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $hash = $data['hash'] ?? '';
        $targetType = $data['type'] ?? ($data['new_type'] ?? '');

        if (!$hash || !in_array($targetType, ['pc', 'mobile'])) {
            return $this->json(['error' => '参数错误'], 400);
            return;
        }

        $imageModel = new Image();
        $image = $imageModel->findByHash($hash);

        if (!$image) {
            return $this->json(['error' => 'Operation failed'], 404);
            return;
        }

        // Access control
        if (!User::isSessionAdmin()) {
            if ($image['user_id'] != $_SESSION['user_id']) {
                return $this->json(['error' => '无权操作'], 403);
                return;
            }
        }

        if ($image['type'] === $targetType) {
            return $this->json(['success' => true]); // Already there
            return;
        }

        $userModel = new User();
        $user = $userModel->findById($image['user_id']);
        $username = $user['username'];

        $oldDir = __DIR__ . '/../../../public/uploads/' . $username . '/' . $image['type'];
        $newDir = __DIR__ . '/../../../public/uploads/' . $username . '/' . $targetType;

        if (!is_dir($newDir)) mkdir($newDir, 0755, true);

        // Move files
        $files = glob($oldDir . '/' . $hash . '.*');
        $success = true;
        foreach ($files as $file) {
            $basename = basename($file);
            if (!rename($file, $newDir . '/' . $basename)) {
                $success = false;
            }
        }

        if ($success) {
            $imageModel->updateType($hash, $targetType);
            return $this->json(['success' => true]);
        } else {
            return $this->json(['error' => 'Move file failed'], 500);
        }
    }

    public function softDeleteImage()
    {
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $hash = $data['hash'] ?? '';
        $imageModel = new Image();

        // Access control
        if (!User::isSessionAdmin()) {
            $image = $imageModel->findByHash($hash);
            if ($image && $image['user_id'] != $_SESSION['user_id']) {
                return $this->json(['error' => '无权操作'], 403);
                return;
            }
        }

        if ($imageModel->softDelete($hash)) {
            return $this->json(['success' => true]);
        } else {
            return $this->json(['error' => '删除失败'], 500);
        }
    }

    public function restoreImage()
    {
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $hash = $data['hash'] ?? '';
        $imageModel = new Image();

        // Access control
        if (!User::isSessionAdmin()) {
            $image = $imageModel->findByHash($hash);
            if ($image && $image['user_id'] != $_SESSION['user_id']) {
                return $this->json(['error' => '无权操作'], 403);
                return;
            }
        }

        if ($imageModel->restore($hash)) {
            return $this->json(['success' => true]);
        } else {
            return $this->json(['error' => '恢复失败'], 500);
        }
    }

    public function deleteImagePermanent()
    {
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $hash = $data['hash'] ?? '';

        $imageModel = new Image();
        $image = $imageModel->findByHash($hash);

        if (!$image) {
            return $this->json(['error' => 'Operation failed'], 404);
            return;
        }

        // Access control
        if (!User::isSessionAdmin()) {
            if ($image['user_id'] != $_SESSION['user_id']) {
                return $this->json(['error' => '无权操作'], 403);
                return;
            }
        }

        // 物理删除
        $userModel = new User();
        $user = $userModel->findById($image['user_id']);
        $username = $user['username'];
        $dir = __DIR__ . '/../../../public/uploads/' . $username . '/' . $image['type'];

        $files = glob($dir . '/' . $hash . '.*');
        foreach ($files as $file) { @unlink($file); }
        $thumb = __DIR__ . '/../../../public/temp/' . $hash . '.webp';
        if (file_exists($thumb)) { @unlink($thumb); }

        if ($imageModel->delete($hash)) {
            return $this->json(['success' => true]);
        } else {
            return $this->json(['error' => 'Operation failed'], 500);
        }
    }

    public function clearTrash()
    {
        $imageModel = new Image();
        $userId = !User::isSessionAdmin() ? User::sessionUserId() : null;

        // Get all trash images
        // This could be slow if many images, should ideally process in chunks or background
        // For now, limit to 100 per call to avoid timeout
        $images = $imageModel->getTrash(100, 0, $userId);
        $count = 0;

        foreach ($images as $img) {
            $userModel = new User();
            $user = $userModel->findById($img['user_id']);
            if ($user) {
                $username = $user['username'];
                $dir = __DIR__ . '/../../../public/uploads/' . $username . '/' . $img['type'];
                $hash = $img['hash'];

                $files = glob($dir . '/' . $hash . '.*');
                foreach ($files as $file) { @unlink($file); }
                $thumb = __DIR__ . '/../../../public/temp/' . $hash . '.webp';
                if (file_exists($thumb)) { @unlink($thumb); }

                if ($imageModel->delete($hash)) {
                    $count++;
                }
            } else {
                // Orphaned image record? delete it
                $imageModel->delete($img['hash']);
            }
        }

        return $this->json(['success' => true, 'count' => $count]);
    }

    public function refreshImageCache()
    {
        try {
            @set_time_limit(10);
            $data = json_decode(\App\Core\Request::getRawBody(), true);
            if (!$data || !isset($data['hash'])) {
                return $this->json(['error' => 'Missing hash'], 400);
                return;
            }

            $hash = $data['hash'];
            $imageModel = new Image();
            $img = $imageModel->findByHash($hash);

            if (!$img) {
                return $this->json(['error' => 'Operation failed'], 404);
                return;
            }

            $userModel = new User();
            $u = $userModel->findById($img['user_id']);
            if (!$u) { return $this->json(['error' => 'User data missing'], 500); return; }
            $username = $u['username'];

            $sourceWebp = __DIR__ . '/../../../public/uploads/' . $username . '/' . $img['type'] . '/' . $hash . '.webp';

            // 尝试兼容旧扩展名
            if (!file_exists($sourceWebp)) {
                $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'];
                $ext = $extMap[$img['mime_type']] ?? 'webp';
                $sourceLegacy = __DIR__ . '/../../../public/uploads/' . $username . '/' . $img['type'] . '/' . $hash . '.' . $ext;
                if (file_exists($sourceLegacy)) {
                    $sourceWebp = $sourceLegacy;
                } else {
                    return $this->json(['error' => 'Source file not found', 'path' => $sourceWebp], 404);
                    return;
                }
            }

            $thumbDir = __DIR__ . '/../../../public/temp';
            if (!is_dir($thumbDir)) mkdir($thumbDir, 0755, true);
            [$okPerm, $errPerm] = $this->ensureUploadDirWritable($thumbDir);
            if (!$okPerm) { Logger::error('缩略图目录不可写: ' . json_encode($errPerm)); return $this->json(['error' => '缩略图目录不可写', 'details' => $errPerm], 500); return; }
            $lockPath = $thumbDir . '/' . $hash . '.lock';
            if (file_exists($lockPath) && (time() - @filemtime($lockPath)) < 20) { return $this->json(['error' => '正在生成'], 429); return; }
            @file_put_contents($lockPath, (string)time());
            $thumbPath = $thumbDir . '/' . $hash . '.webp';

            if (file_exists($thumbPath)) { @unlink($thumbPath); }

            $ok = $this->generateThumbWebP($sourceWebp, $thumbPath, 320);

            if ($ok && file_exists($thumbPath)) { @unlink($lockPath); return $this->json(['success' => true, 'message' => 'Cache refreshed', 'url' => '/temp/' . $hash . '.webp?t=' . time()]); }
            else { @unlink($lockPath); return $this->json(['error' => 'Thumbnail generation failed'], 500); }
        } catch (\Throwable $e) {
            Logger::error('刷新缓存失败: ' . $e->getMessage());
            return $this->json(['error' => 'Refresh cache failed', 'details' => $e->getMessage()], 500);
        }
    }

    public function enqueueThumb()
    {
        try {
            @set_time_limit(5);
            $data = json_decode(\App\Core\Request::getRawBody(), true);
            $hash = $data['hash'] ?? null;
            if (!$hash) { return $this->json(['error' => 'Missing hash'], 400); return; }
            $imageModel = new Image();
            $img = $imageModel->findByHash($hash);
            if (!$img) { return $this->json(['error' => 'Operation failed'], 500); return; }
            $userModel = new User();
            $u = $userModel->findById($img['user_id']);
            if (!$u) { return $this->json(['error' => 'User data missing'], 500); return; }
            $username = $u['username'];
            $sourcePath = __DIR__ . '/../../../public/uploads/' . $username . '/' . $img['type'] . '/' . $hash . '.webp';
            if (!file_exists($sourcePath)) {
                $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'];
                $ext = $extMap[$img['mime_type']] ?? 'webp';
                $legacy = __DIR__ . '/../../../public/uploads/' . $username . '/' . $img['type'] . '/' . $hash . '.' . $ext;
                if (file_exists($legacy)) { $sourcePath = $legacy; } else { return $this->json(['error' => 'Source file not found'], 404); return; }
            }
            $thumbDir = __DIR__ . '/../../../public/temp';
            if (!is_dir($thumbDir)) @mkdir($thumbDir, 0755, true);
            [$okPerm, $errPerm] = $this->ensureUploadDirWritable($thumbDir);
            if (!$okPerm) { Logger::error('缩略图目录不可写: ' . json_encode($errPerm)); return $this->json(['error' => '缩略图目录不可写', 'details' => $errPerm], 500); return; }
            $thumbPath = $thumbDir . '/' . $hash . '.webp';
            $q = new Queue('thumbs');
            $jobId = $q->push(['hash' => $hash, 'source' => $sourcePath, 'thumb' => $thumbPath, 'max_w' => 320]);
            return $this->json(['success' => true, 'job_id' => $jobId]);
        } catch (\Throwable $e) {
            Logger::error('入队失败: ' . $e->getMessage());
            return $this->json(['error' => '入队失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function thumbStatus()
    {
        try {
            $jobId = $_GET['job_id'] ?? '';
            if (!$jobId) { return $this->json(['error' => '缺少 job_id'], 400); return; }
            $q = new Queue('thumbs');
            $job = $q->get($jobId);
            if (!$job) { return $this->json(['error' => 'Operation failed'], 500); return; }
            return $this->json(['success' => true, 'status' => $job['status'], 'job' => $job]);
        } catch (\Throwable $e) {
            return $this->json(['error' => '查询失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function processThumbQueue()
    {
        try {
            @set_time_limit(30);
            $max = isset($_POST['max']) ? max(1, min(5, (int)$_POST['max'])) : 1;

            $processed = 0;
            $errors = [];

            $q = new Queue('thumbs');
            $thumbProcessed = 0;
            while ($thumbProcessed < $max) {
                $job = $q->claim('worker');
                if (!$job) break;
                $id = $job['id'];
                $src = $job['payload']['source'];
                $dst = $job['payload']['thumb'];
                $mw = $job['payload']['max_w'] ?? 320;
                $ok = false; $err = null;
                try {
                    $ok = $this->generateThumbWebP($src, $dst, $mw);
                } catch (\Throwable $e) {
                    $err = $e->getMessage();
                    Logger::error('缩略图任务失败: ' . $err);
                }
                if ($ok && file_exists($dst)) { $q->complete($id, ['thumb' => $dst]); $thumbProcessed++; }
                else { $q->fail($id, $err ?: '生成失败'); $errors[] = ['id' => $id, 'error' => $err ?: '生成失败']; }
            }
            $processed += $thumbProcessed;

            $taskQueue = \App\Services\TaskQueue::getInstance();
            $taskResult = $taskQueue->processTasks(max(1, $max - $thumbProcessed));
            $processed += $taskResult['processed'] ?? 0;

            // 3. 定期清理已完成的任务
            if (rand(1, 10) === 1) {
                $taskQueue->cleanup();
            }

            return $this->json([
                'success' => true,
                'processed' => $processed,
                'thumbs' => $thumbProcessed,
                'tasks' => $taskResult['processed'] ?? 0,
                'errors' => $errors
            ]);
        } catch (\Throwable $e) {
            Logger::error('队列处理失败: ' . $e->getMessage());
            return $this->json(['error' => 'Process queue failed', 'details' => $e->getMessage()], 500);
        }
    }

    public function allowLowRes()
    {
        $this->updateLowRes(true);
    }

    public function disallowLowRes()
    {
        $this->updateLowRes(false);
    }

    private function updateLowRes($allow)
    {
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $hash = isset($data['hash']) ? trim($data['hash']) : '';
        if (!$hash) { return $this->json(['error' => '缺少Hash'], 400); return; }

        $hash = strtolower($hash);
        $list = $this->loadLowResAllowList();

        if ($allow) {
            if (!in_array($hash, $list)) {
                $list[] = $hash;
            }
        } else {
            $list = array_values(array_filter($list, function($h) use ($hash) { return $h !== $hash; }));
        }

        $path = $this->lowResAllowListPath();
        @file_put_contents($path, json_encode(array_values($list)));
        return $this->json(['success' => true, 'allowed' => $allow]);
    }

    // Helper methods... (copied from AdminApiController)
    // In a real refactor, these should be in a Service or Trait
    // For now, I will duplicate them to make the controller standalone
    // Or better, I will put them in a Trait in Admin namespace if reused

    // Actually, let's put helper methods in the controller for now.

    private function lowResAllowListPath()
    {
        return __DIR__ . '/../../../public/temp/allow_low_res.json';
    }

    private function loadLowResAllowList()
    {
        $p = $this->lowResAllowListPath();
        if (!file_exists($p)) return [];
        $j = @file_get_contents($p);
        $arr = $j ? json_decode($j, true) : [];
        return is_array($arr) ? array_values(array_unique(array_map('strval', $arr))) : [];
    }

    private function ensureUploadDirWritable($dir)
    {
        $basedir = ini_get('open_basedir');
        if ($basedir) {
            $paths = array_filter(array_map(function($p){ return rtrim($p); }, explode(PATH_SEPARATOR, $basedir)));
            $ok = false;
            $check = $dir;
            $real = @realpath($check) ?: @realpath(dirname($check)) ?: $check;
            foreach ($paths as $p) {
                $rp = @realpath($p) ?: $p;
                if ($rp && strpos($real, rtrim($rp,'/')) === 0) { $ok = true; break; }
            }
            if (!$ok) {
                Logger::error('open_basedir 限制: ' . $basedir . ' dir=' . $dir);
                return [false, ['reason' => 'open_basedir_blocked', 'basedir' => $basedir, 'dir' => $dir]];
            }
        }
        $parent = dirname($dir);
        if (!is_dir($parent)) {
            @mkdir($parent, 0775, true);
            @chmod($parent, 0775);
            if (!is_dir($parent)) {
                Logger::error('父目录创建失败: ' . $parent);
                return [false, ['reason' => 'parent_create_failed', 'parent' => $parent]];
            }
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @chmod($dir, 0775);
        if (!is_dir($dir)) {
            Logger::error('目录创建失败: ' . $dir);
            return [false, ['reason' => 'dir_create_failed', 'dir' => $dir]];
        }
        if (!is_writable($dir)) {
            Logger::error('目录不可写: ' . $dir);
            return [false, ['reason' => 'dir_not_writable', 'dir' => $dir]];
        }
        $test = $dir . DIRECTORY_SEPARATOR . '.permcheck';
        $ok = @file_put_contents($test, 'ok');
        if ($ok === false) {
            Logger::error('目录写入失败: ' . $dir);
            return [false, ['reason' => 'write_failed', 'dir' => $dir]];
        }
        @unlink($test);
        return [true, null];
    }

    private function generateThumbWebP($sourceWebp, $thumbWebp, $maxW = 300)
    {
        $info = @getimagesize($sourceWebp);
        $w_orig = $info ? $info[0] : 0;
        $h_orig = $info ? $info[1] : 0;
        $srcMime = $info['mime'] ?? '';

        // 1. 尝试 Imagick (首选)
        if (class_exists('\\Imagick')) {
            try {
                /** @var mixed $im */
                $im = new \Imagick($sourceWebp);
                $wI = method_exists($im, 'getImageWidth') ? $im->getImageWidth() : 0;
                $hI = method_exists($im, 'getImageHeight') ? $im->getImageHeight() : 0;
                if ($wI > 0 && $hI > 0) {
                    $nw = min($maxW, $wI);
                    $nh = (int) round($hI * ($nw / $wI));
                    if (method_exists($im, 'setImageFormat')) $im->setImageFormat('webp');
                    $resized = false;
                    if (method_exists($im, 'scaleImage')) {
                        try { $im->scaleImage($nw, $nh > 0 ? $nh : $nw); $resized = true; } catch (\Throwable $e) {}
                    }
                    if (!$resized && method_exists($im, 'resizeImage')) {
                        try {
                            $filter = defined('\Imagick::FILTER_LANCZOS') ? constant('\Imagick::FILTER_LANCZOS') : 22;
                            $im->resizeImage($nw, $nh > 0 ? $nh : $nw, $filter, 1);
                            $resized = true;
                        } catch (\Throwable $e) {}
                    }
                    if (!$resized && method_exists($im, 'thumbnailImage')) {
                        try { $im->thumbnailImage($nw, $nh > 0 ? $nh : 0); $resized = true; } catch (\Throwable $e) {}
                    }
                    if ($resized) {
                        if (method_exists($im, 'setImageCompressionQuality')) $im->setImageCompressionQuality(60);
                        if (method_exists($im, 'stripImage')) $im->stripImage();
                        $okI = method_exists($im, 'writeImage') ? $im->writeImage($thumbWebp) : false;
                        $im->clear(); $im->destroy();
                        if ($okI && file_exists($thumbWebp)) return true;
                    } else {
                        $im->clear(); $im->destroy();
                    }
                } else {
                    $im->clear(); $im->destroy();
                }
            } catch (\Throwable $e) {
                Logger::info('Imagick 缩略图尝试失败: ' . $e->getMessage());
                if (isset($im) && is_object($im)) {
                    if (method_exists($im, 'clear')) $im->clear();
                    if (method_exists($im, 'destroy')) $im->destroy();
                }
            }
        }

        // 2. 尝试 GD (普通模式)
        $memLimit = $this->parseMemoryLimit(ini_get('memory_limit'));
        $needed = $w_orig * $h_orig * 8;
        if (function_exists('memory_get_usage') && ($needed + memory_get_usage()) < $memLimit * 0.8) {
            if ($this->generateThumbGD($sourceWebp, $thumbWebp, $maxW, $srcMime, false)) {
                return true;
            }
        }

        // 3. 尝试 CLI (cwebp/dwebp)
        $execAvailable = function_exists('exec') && !in_array('exec', array_map('trim', explode(',', ini_get('disable_functions'))));
        if ($execAvailable) {
            if ($this->generateThumbCLI($sourceWebp, $thumbWebp, $maxW, $srcMime)) {
                return true;
            }
        }

        // 4. GD 强制模式 (临时提高内存限制)
        Logger::info("尝试 GD Fallback (High Memory) 生成缩略图: " . basename($sourceWebp));
        if ($this->generateThumbGD($sourceWebp, $thumbWebp, $maxW, $srcMime, true)) {
            return true;
        }

        Logger::error("所有缩略图生成策略均失败: " . basename($sourceWebp));
        return false;
    }

    private function parseMemoryLimit($memLimit)
    {
        if (preg_match('/^(\d+)(.)$/', $memLimit, $matches)) {
            if ($matches[2] == 'M') { return $matches[1] * 1024 * 1024; }
            else if ($matches[2] == 'K') { return $matches[1] * 1024; }
            else if ($matches[2] == 'G') { return $matches[1] * 1024 * 1024 * 1024; }
        }
        return 128 * 1024 * 1024;
    }

    private function generateThumbGD($source, $dest, $maxW, $mime, $forceMemory = false)
    {
        $currentMem = ini_get('memory_limit');
        $memoryLimit = \App\Config\Security::getMemoryLimit('admin');
        if ($forceMemory && $memoryLimit) { @ini_set('memory_limit', $memoryLimit); }
        $img = null;
        try {
            if ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
                $img = @imagecreatefromjpeg($source);
            } elseif ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
                $img = @imagecreatefrompng($source);
            } elseif ($mime === 'image/gif' && function_exists('imagecreatefromgif')) {
                $img = @imagecreatefromgif($source);
            } elseif (function_exists('imagecreatefromwebp')) {
                $img = @imagecreatefromwebp($source);
            }
            if (!$img && function_exists('imagecreatefromstring')) {
                $bin = @file_get_contents($source);
                if ($bin) $img = @imagecreatefromstring($bin);
            }
            if ($img) {
                $w = imagesx($img); $h = imagesy($img);
                $nw = min($maxW, $w);
                $nh = (int) round($h * ($nw / $w));
                if (function_exists('imagescale')) {
                    $res = @imagescale($img, $nw, $nh, IMG_BILINEAR_FIXED);
                } else {
                    $res = imagecreatetruecolor($nw, $nh);
                    imagealphablending($res, true);
                    imagesavealpha($res, true);
                    imagecopyresampled($res, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
                }
                unset($img);
                if ($res) {
                    $ok = @imagewebp($res, $dest, 60);
                    unset($res);
                    if ($forceMemory) { @ini_set('memory_limit', $currentMem); }
                    return ($ok && file_exists($dest));
                }
            }
        } catch (\Throwable $e) {
            Logger::error('GD缩略图生成失败: ' . $e->getMessage());
        }
        if ($forceMemory) { @ini_set('memory_limit', $currentMem); }
        return false;
    }

    private function generateThumbCLI($source, $dest, $maxW, $mime)
    {
        $cwebp = $this->getBinPath('cwebp');
        $dwebp = $this->getBinPath('dwebp');
        if (!is_writable(dirname($dest))) return false;
        if ($mime !== 'image/webp') {
            $cmd = $cwebp . ' -q 55 -m 6 -mt -resize ' . (int)$maxW . ' 0 ' . escapeshellarg($source) . ' -o ' . escapeshellarg($dest);
            $o = []; $c = 0; $this->safeExec($cmd, $o, $c);
            if ($c === 0 && file_exists($dest)) return true;
            if (strpos($cwebp, '/') !== false || strpos($cwebp, '\\') !== false) {
                $cmd = 'cwebp -q 55 -m 6 -mt -resize ' . (int)$maxW . ' 0 ' . escapeshellarg($source) . ' -o ' . escapeshellarg($dest);
                $this->safeExec($cmd, $o, $c);
                if ($c === 0 && file_exists($dest)) return true;
            }
            return false;
        } else {
            $tmpPng = $dest . '.png.tmp';
            $cmd1 = $dwebp . ' ' . escapeshellarg($source) . ' -o ' . escapeshellarg($tmpPng);
            $o1 = []; $c1 = 0; $this->safeExec($cmd1, $o1, $c1);
            if (($c1 !== 0 || !file_exists($tmpPng)) && (strpos($dwebp, '/') !== false || strpos($dwebp, '\\') !== false)) {
                $cmd1 = 'dwebp ' . escapeshellarg($source) . ' -o ' . escapeshellarg($tmpPng);
                $this->safeExec($cmd1, $o1, $c1);
            }
            if ($c1 !== 0 || !file_exists($tmpPng)) { @unlink($tmpPng); return false; }
            $cmd2 = $cwebp . ' -q 50 -m 6 -mt -resize ' . (int)$maxW . ' 0 ' . escapeshellarg($tmpPng) . ' -o ' . escapeshellarg($dest);
            $o2 = []; $c2 = 0; $this->safeExec($cmd2, $o2, $c2);
            if ($c2 !== 0 && (strpos($cwebp, '/') !== false || strpos($cwebp, '\\') !== false)) {
                $cmd2 = 'cwebp -q 50 -m 6 -mt -resize ' . (int)$maxW . ' 0 ' . escapeshellarg($tmpPng) . ' -o ' . escapeshellarg($dest);
                $this->safeExec($cmd2, $o2, $c2);
            }
            @unlink($tmpPng);
            return ($c2 === 0 && file_exists($dest));
        }
    }

    private function getBinPath($bin)
    {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $local = __DIR__ . '/../../../bin/' . $bin . '.exe';
            if (file_exists($local)) return '"' . $local . '"';
        } else {
            $local = __DIR__ . '/../../../bin/' . $bin;
            if (file_exists($local)) {
                if (!is_executable($local)) { @chmod($local, 0755); }
                return '"' . $local . '"';
            }
        }
        return $bin;
    }

    private function safeExec($cmd, &$out, &$code)
    {
        $out = []; $code = 0;
        Logger::info("管理命令执行: $cmd");
        if (function_exists('exec')) {
            @exec($cmd . ' 2>&1', $out, $code);
            if ($code !== 0) {
                Logger::error("管理命令执行失败. 代码: $code, 输出: " . json_encode($out));
            }
        } else {
            $code = 127;
            Logger::error('exec() 不可用: ' . $cmd);
        }
    }

    private function defaultUserId()
    {
        $u = new User();
        $admin = $u->findByUsername('admin');
        if ($admin && isset($admin['id'])) return $admin['id'];
        $list = $u->getAll(50, 0);
        foreach ($list as $row) { if (User::isAdmin($row)) return $row['id']; }
        return $list[0]['id'] ?? null;
    }

    private function defaultUsername()
    {
        $u = new User();
        $admin = $u->findByUsername('admin');
        if ($admin && isset($admin['username'])) return $admin['username'];
        $list = $u->getAll(50, 0);
        foreach ($list as $row) { if (User::isAdmin($row)) return $row['username']; }
        return $list[0]['username'] ?? 'default';
    }

    private function detectImageTypeFromDimensions(int $width, int $height): string
    {
        return ($width > $height) ? 'pc' : 'mobile';
    }

    private function safeMoveFile(string $source, string $target): bool
    {
        if ($source === $target) {
            return true;
        }

        if (file_exists($target)) {
            return file_exists($source) ? @unlink($source) : true;
        }

        $dir = dirname($target);
        [$ok] = $this->ensureUploadDirWritable($dir);
        if (!$ok) {
            return false;
        }

        if (@rename($source, $target)) {
            return true;
        }

        if (@copy($source, $target)) {
            @unlink($source);
            return true;
        }

        return false;
    }

    private function convertToWebP($source, $destination, $mime)
    {
        $uploader = new ImageUploader();
        return $uploader->convertToWebP($source, $destination, $mime);
    }

    private function convertToPNG($source, $destination, $mime)
    {
        $image = null;
        switch ($mime) {
            case 'image/webp':
                if (function_exists('imagecreatefromwebp')) $image = @imagecreatefromwebp($source);
                break;
            case 'image/gif':
                if (function_exists('imagecreatefromgif')) $image = @imagecreatefromgif($source);
                break;
            default:
                if (function_exists('imagecreatefromstring')) $image = @imagecreatefromstring(@file_get_contents($source));
        }
        if ($image && function_exists('imagepng')) {
            $ok = @imagepng($image, $destination, 6);
            unset($image);
            if (!$ok) Logger::error("convertToPNG: imagepng failed for $source");
            return (bool) $ok;
        }
        if (!$image) Logger::error("convertToPNG: Failed to create image resource from $source ($mime)");
        $ok = @copy($source, $destination);
        if (!$ok) Logger::error("convertToPNG: Fallback copy failed for $source");
        return (bool) $ok;
    }

    private function progressFilePath($taskId)
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'picapi_progress_' . preg_replace('/[^a-zA-Z0-9_\-]/', '', $taskId) . '.json';
    }

    private function writeProgress($taskId, $data)
    {
        $path = $this->progressFilePath($taskId);
        @file_put_contents($path, json_encode($data));
    }

    private function chunkDir($id)
    {
        $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '', $id);
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'picapi_chunks_' . $safe;
    }

    private function servedPath($username, $type, $hash, $mime)
    {
        $dir = "/uploads/$username/$type";
        $webp = $dir . "/$hash.webp";
        $extMap = ['image/jpeg' => 'jpg','image/png' => 'png','image/gif' => 'gif','image/webp' => 'webp'];
        $ext = $extMap[$mime] ?? 'bin';
        $orig = $dir . "/$hash.$ext";
        $fsDir = __DIR__ . '/../../../public' . $dir;
        if (file_exists($fsDir . "/$hash.webp")) return $webp;
        if (file_exists($fsDir . "/$hash.$ext")) return $orig;
        return $webp;
    }

    private function apiImagePath($username, $type, $hash, $mime)
    {
        $ext = ($mime === 'image/jpeg') ? 'jpg' : 'png';
        return '/' . $username . '/' . $type . '/' . $hash . '.' . $ext . '@webp';
    }

    private function rrmdir($dir)
    {
        if (!is_dir($dir)) return true;
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) { if (!$this->rrmdir($path)) return false; }
            else { @unlink($path); }
        }
        return @rmdir($dir);
    }

    // ==================== 图片扫描与处理 ====================

    public function scanUploads()
    {
        try {
            @set_time_limit(120);
            $payload = json_decode(\App\Core\Request::getRawBody(), true);
            $username = isset($payload['username']) ? preg_replace('/[^a-zA-Z0-9_\-]/', '', $payload['username']) : null;
            $type = isset($payload['type']) ? $payload['type'] : null;
            $forceType = $type && in_array($type, ['pc','mobile']) ? $type : null;
            $base = __DIR__ . '/../../../public/uploads';
            if (!is_dir($base)) { return $this->json(['error' => 'Operation failed'], 500); return; }
            $genHash = function() {
                if (function_exists('random_bytes')) { return bin2hex(random_bytes(32)); }
                if (function_exists('openssl_random_pseudo_bytes')) { return bin2hex(openssl_random_pseudo_bytes(32)); }
                return substr(hash('sha256', microtime(true) . mt_rand()), 0, 64);
            };
            $compressed = []; $created = []; $errors = []; $invalids = [];
            $walk = function($d) use (&$walk) {
                $res = [];
                $items = @scandir($d) ?: [];
                foreach ($items as $it) {
                    if ($it === '.' || $it === '..') continue;
                    $p = $d . DIRECTORY_SEPARATOR . $it;
                    if (is_dir($p)) { $res = array_merge($res, $walk($p)); }
                    else { $res[] = $p; }
                }
                return $res;
            };
            $filesAll = $walk($base);
            $stat = ['jpg'=>0,'jpeg'=>0,'png'=>0,'gif'=>0,'webp'=>0,'other'=>0];
            foreach ($filesAll as $fp) {
                $f = basename($fp);
                $ext = strtolower(pathinfo($fp, PATHINFO_EXTENSION));
                if (isset($stat[$ext])) { $stat[$ext]++; } else { $stat['other']++; }
                if ($ext === 'url') continue;
                $rel = substr($fp, strlen($base) + 1);
                $parts = preg_split('~[\\/]+~', $rel);
                $u = null; $t = null;
                if ($username) { $u = $username; }
                else {
                    if (count($parts) >= 2 && in_array(strtolower($parts[1]), ['pc','mobile'])) { $u = $parts[0]; $t = strtolower($parts[1]); }
                    else if (count($parts) >= 1 && in_array(strtolower($parts[0]), ['pc','mobile'])) { $u = $this->defaultUsername(); $t = strtolower($parts[0]); }
                    else if (count($parts) >= 1) { $u = $parts[0]; }
                }
                $info = @getimagesize($fp);
                $w = $info[0] ?? 0; $h = $info[1] ?? 0;
                $t = $forceType ?: ($t ?: (($w > $h) ? 'pc' : 'mobile'));
                $userModel = new User();
                $userRow = $u ? $userModel->findByUsername($u) : null;
                $userId = $userRow['id'] ?? $this->defaultUserId();
                if ($ext === 'webp') {
                    $name = pathinfo($f, PATHINFO_FILENAME);
                    $hash = preg_match('/^[a-f0-9]{64}$/i', $name) ? strtolower($name) : (@hash_file('sha256', $fp) ?: (is_readable($fp) ? hash('sha256', @file_get_contents($fp)) : $genHash()));
                    $hash = strtolower($hash);
                    $outDir = $base . DIRECTORY_SEPARATOR . ($u ?: $this->defaultUsername()) . DIRECTORY_SEPARATOR . $t;
                    [$okOut, $errOut] = $this->ensureUploadDirWritable($outDir);
                    if (!$okOut) { Logger::error('Upload directory not writable: ' . json_encode($errOut)); $errors[] = ['username' => ($u ?: $this->defaultUsername()), 'type' => $t, 'file' => $f, 'reason' => 'Upload directory not writable']; continue; }
                    $targetWebp = $outDir . DIRECTORY_SEPARATOR . $hash . '.webp';
                    if (strtolower($name) !== $hash || dirname($fp) !== $outDir) {
                        if (!@rename($fp, $targetWebp)) { @copy($fp, $targetWebp); if (file_exists($targetWebp)) { @unlink($fp); } }
                        $fp = $targetWebp;
                    }
                    $size = @filesize($fp) ?: 0;
                    $thumbDir = __DIR__ . '/../../../public/temp';
                    $this->ensureUploadDirWritable($thumbDir);
                    $thumbPath = $thumbDir . '/' . $hash . '.webp';
                    if (!file_exists($thumbPath) && file_exists($fp)) { $this->generateThumbWebP($fp, $thumbPath, 320); }
                    if ($userId) {
                        $imgModel = new Image();
                        $exists = $imgModel->findByHash($hash);
                        if (!$exists) { $imgModel->create($userId, $t, $hash, $hash . '.webp', 'image/webp', $size); $created[] = ['username' => ($u ?: $this->defaultUsername()), 'type' => $t, 'hash' => $hash]; }
                    }
                    continue;
                }
                if (in_array($ext, ['jpg','jpeg','png','gif'])) {
                    $mime = ($ext === 'jpg' || $ext === 'jpeg') ? 'image/jpeg' : ($ext === 'png' ? 'image/png' : 'image/gif');
                    $origSize = @filesize($fp) ?: 0;
                    $hash = @hash_file('sha256', $fp) ?: (is_readable($fp) ? hash('sha256', @file_get_contents($fp)) : $genHash());
                    $hash = strtolower($hash);
                    $outDir = $base . DIRECTORY_SEPARATOR . ($u ?: $this->defaultUsername()) . DIRECTORY_SEPARATOR . $t;
                    [$okOut2, $errOut2] = $this->ensureUploadDirWritable($outDir);
                    if (!$okOut2) { Logger::error('Upload directory not writable: ' . json_encode($errOut2)); $errors[] = ['username' => ($u ?: $this->defaultUsername()), 'type' => $t, 'file' => $f, 'reason' => 'Upload directory not writable']; continue; }
                    $targetWebp = $outDir . DIRECTORY_SEPARATOR . $hash . '.webp';
                    $ok = $this->convertToWebP($fp, $targetWebp, $mime);
                    if ($ok && file_exists($targetWebp)) {
                        @unlink($fp);
                        $newSize = @filesize($targetWebp) ?: 0;
                        $thumbDir = __DIR__ . '/../../../public/temp';
                        $this->ensureUploadDirWritable($thumbDir);
                        $thumbPath = $thumbDir . '/' . $hash . '.webp';
                        if (!file_exists($thumbPath) && file_exists($targetWebp)) { $this->generateThumbWebP($targetWebp, $thumbPath, 320); }
                        $compressed[] = ['username' => ($u ?: $this->defaultUsername()), 'type' => $t, 'file' => $f, 'hash' => $hash, 'webp' => basename($targetWebp), 'orig_bytes' => $origSize, 'webp_bytes' => $newSize];
                        if ($userId) {
                            $imgModel = new Image();
                            $exists = $imgModel->findByHash($hash);
                            if (!$exists) { $imgModel->create($userId, $t, $hash, $hash . '.webp', $mime, $newSize); $created[] = ['username' => ($u ?: $this->defaultUsername()), 'type' => $t, 'hash' => $hash]; }
                        }
                    } else {
                        $errors[] = ['username' => ($u ?: $this->defaultUsername()), 'type' => $t, 'file' => $f, 'reason' => '转换失败'];
                        Logger::error('转换失败: ' . $fp . ' -> ' . $targetWebp);
                    }
                } else {
                    if ($ext !== 'webp' && $ext !== 'url') {
                        $invalids[] = ['username' => ($u ?: $this->defaultUsername()), 'relpath' => $rel, 'bytes' => (int) @filesize($fp)];
                    }
                }
            }
            Logger::info('扫描完成: total=' . count($filesAll) . ' compressed=' . count($compressed) . ' created=' . count($created) . ' errors=' . count($errors) . ' invalids=' . count($invalids));
            $resp = ['compressed_count' => count($compressed), 'created_count' => count($created), 'errors_count' => count($errors), 'invalids_count' => count($invalids), 'compressed' => $compressed, 'created' => $created, 'errors' => $errors, 'invalids' => $invalids];
            if (count($errors) > 0) { return $this->json($resp, 400); } else { return $this->json($resp); }
        } catch (\Throwable $e) {
            Logger::error('扫描失败: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            return $this->json(['error' => '扫描失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function enhanceImage()
    {
        try {
            $data = json_decode(\App\Core\Request::getRawBody(), true);
            $hash = $data['hash'] ?? '';
            $denoise = isset($data['denoise']) ? (int)$data['denoise'] : 1;
            $sharpen = isset($data['sharpen']) ? (int)$data['sharpen'] : 5;
            if (!$hash) { return $this->json(['error' => 'Operation failed'], 500); return; }
            $denoise = max(0, min(2, $denoise));
            $sharpen = max(0, min(10, $sharpen));
            $imageModel = new Image();
            $row = $imageModel->findByHash($hash);
            if (!$row) { return $this->json(['error' => 'Operation failed'], 500); return; }
            $userModel = new User();
            $user = $userModel->findById($row['user_id']);
            $username = $user['username'];
            $filePath = __DIR__ . '/../../../public/uploads/' . $username . '/' . $row['type'] . '/' . $hash . '.webp';
            if (!file_exists($filePath)) { return $this->json(['error' => 'Operation failed'], 500); return; }
            if (!extension_loaded('imagick') || !class_exists('\\Imagick')) {
                return $this->json(['error' => 'Operation failed'], 500);
            }
            try {
                $im = new \Imagick($filePath);
                if ($denoise > 0) {
                    if ($denoise == 1 && method_exists($im, 'despeckleImage')) { $im->{'despeckleImage'}(); }
                    else if ($denoise == 2) {
                        if (method_exists($im, 'despeckleImage')) $im->{'despeckleImage'}();
                        if (method_exists($im, 'enhanceImage')) $im->{'enhanceImage'}();
                    }
                }
                if ($sharpen > 0) {
                    $amount = $sharpen / 10.0;
                    if (method_exists($im, 'unsharpMaskImage')) $im->{'unsharpMaskImage'}(0, 0.5, $amount, 0.03);
                }
                $im->writeImage($filePath);
                $im->clear(); $im->destroy();
                clearstatcache(true, $filePath);
                $newSize = filesize($filePath);
                $imageModel->updateSize($hash, $newSize);
                $thumbPath = __DIR__ . '/../../../public/temp/' . $hash . '.webp';
                if (file_exists($thumbPath)) @unlink($thumbPath);
                Logger::info("图片增强成功: $hash, denoise=$denoise, sharpen=$sharpen");
                return $this->json(['success' => true, 'message' => 'Image enhanced', 'new_size' => round($newSize / 1024, 2)]);
            } catch (\Throwable $e) {
                Logger::error('图片增强失败: ' . $e->getMessage());
                return $this->json(['error' => 'Enhance image failed', 'details' => $e->getMessage()], 500);
            }
        } catch (\Throwable $e) {
            Logger::error('图片增强API异常: ' . $e->getMessage());
            return $this->json(['error' => 'Operation failed', 'details' => $e->getMessage()], 500);
        }
    }

    public function replaceImage()
    {
        try {
            $hash = $_POST['hash'] ?? '';
            $username = $_POST['username'] ?? '';
            $type = $_POST['type'] ?? '';
            if (!$hash || !$username || !$type) { return $this->json(['error' => 'Operation failed'], 500); return; }
            if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
                return $this->json(['error' => 'Image upload failed'], 400); return;
            }
            $imageModel = new Image();
            $row = $imageModel->findByHash($hash);
            if (!$row) { return $this->json(['error' => 'Operation failed'], 500); return; }
            $uploadDir = __DIR__ . '/../../../public/uploads/' . $username . '/' . $type;
            $filePath = $uploadDir . '/' . $hash . '.webp';
            if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
            $tmpFile = $_FILES['image']['tmp_name'];
            $newHash = hash_file('sha256', $tmpFile);
            $newFilePath = $uploadDir . '/' . $newHash . '.webp';
            if (!move_uploaded_file($tmpFile, $newFilePath)) { return $this->json(['error' => 'Move uploaded file failed'], 500); return; }
            if ($newHash !== $hash) {
                if (file_exists($filePath)) @unlink($filePath);
                clearstatcache(true, $newFilePath);
                $newSize = filesize($newFilePath);
                $imageModel->updateHash($hash, $newHash, $newSize);
            } else {
                clearstatcache(true, $newFilePath);
                $newSize = filesize($newFilePath);
                $imageModel->updateSize($newHash, $newSize);
            }
            $thumbPath = __DIR__ . '/../../../public/temp/' . $hash . '.webp';
            if (file_exists($thumbPath)) @unlink($thumbPath);
            Logger::info("图片替换成功: $hash -> $newHash, size=" . round($newSize/1024, 2) . "KB");
            return $this->json(['success' => true, 'message' => 'Image replaced', 'new_hash' => $newHash, 'new_size' => round($newSize / 1024, 2)]);
        } catch (\Throwable $e) {
            Logger::error('图片替换失败: ' . $e->getMessage());
            return $this->json(['error' => 'Operation failed', 'details' => $e->getMessage()], 500);
        }
    }

    public function updateImageSize()
    {
        try {
            $data = json_decode(\App\Core\Request::getRawBody(), true);
            $hash = $data['hash'] ?? '';
            $size = isset($data['size']) ? (int)$data['size'] : 0;
            if (!$hash || $size <= 0) { return $this->json(['error' => '参数错误'], 400); return; }
            $imageModel = new Image();
            $row = $imageModel->findByHash($hash);
            if (!$row) { return $this->json(['error' => 'Operation failed'], 500); return; }
            $imageModel->updateSize($hash, $size);
            return $this->json(['success' => true, 'message' => 'Size updated', 'size' => $size]);
        } catch (\Throwable $e) {
            Logger::error('更新文件大小失败: ' . $e->getMessage());
            return $this->json(['error' => '更新失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function listInvalids()
    {
        try {
            $base = __DIR__ . '/../../../public/uploads';
            if (!is_dir($base)) { return $this->json(['invalids' => [], 'invalids_count' => 0]); return; }
            $walk = function($d) use (&$walk) {
                $res = [];
                foreach (@scandir($d) ?: [] as $it) {
                    if ($it === '.' || $it === '..') continue;
                    $p = $d . DIRECTORY_SEPARATOR . $it;
                    if (is_dir($p)) { $res = array_merge($res, $walk($p)); }
                    else { $res[] = $p; }
                }
                return $res;
            };
            $invalids = [];
            $files = $walk($base);
            foreach ($files as $fp) {
                $ext = strtolower(pathinfo($fp, PATHINFO_EXTENSION));
                if ($ext === 'url') continue;
                if (!in_array($ext, ['jpg','jpeg','png','gif','webp'])) {
                    $rel = substr($fp, strlen($base) + 1);
                    $invalids[] = ['relpath' => $rel, 'bytes' => (int) @filesize($fp)];
                }
            }
            return $this->json(['invalids' => $invalids, 'invalids_count' => count($invalids)]);
        } catch (\Throwable $e) {
            Logger::error('列举失败: ' . $e->getMessage());
            return $this->json(['error' => '列举失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function deleteInvalids()
    {
        try {
            $payload = json_decode(\App\Core\Request::getRawBody(), true);
            $paths = is_array($payload['paths'] ?? null) ? $payload['paths'] : [];
            $base = __DIR__ . '/../../../public/uploads';
            $deleted = 0; $errors = [];
            foreach ($paths as $rel) {
                $safe = preg_replace('/^\\/+|\\\\+/', '', $rel);
                $full = $base . DIRECTORY_SEPARATOR . $safe;
                $real = @realpath($full);
                $baseReal = @realpath($base);
                if (!$real || !$baseReal || strpos($real, $baseReal) !== 0) { $errors[] = ['path' => $rel, 'reason' => '非法路径']; continue; }
                if (is_file($real)) { if (@unlink($real)) { $deleted++; } else { $errors[] = ['path' => $rel, 'reason' => '删除失败']; } }
            }
            return $this->json(['deleted_count' => $deleted, 'errors' => $errors]);
        } catch (\Throwable $e) {
            Logger::error('删除失败: ' . $e->getMessage());
            return $this->json(['error' => '删除失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function archiveInvalids()
    {
        try {
            $payload = json_decode(\App\Core\Request::getRawBody(), true);
            $paths = is_array($payload['paths'] ?? null) ? $payload['paths'] : [];
            $deleteAfter = (bool) ($payload['delete_after'] ?? false);
            $base = __DIR__ . '/../../../public/uploads';
            $tempDir = __DIR__ . '/../../../public/temp';
            $this->ensureUploadDirWritable($tempDir);
            $zipName = 'invalids_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(6)),0,12) . '.zip';
            $zipPath = $tempDir . DIRECTORY_SEPARATOR . $zipName;
            if (!class_exists('ZipArchive')) { Logger::error('ZipArchive unavailable'); return $this->json(['error' => 'ZipArchive unavailable'], 500); return; }
            $zip = new \ZipArchive();
            if ($zip->open($zipPath, \ZipArchive::CREATE) !== true) { return $this->json(['error' => 'Operation failed'], 500); return; }
            $added = 0; $errors = [];
            foreach ($paths as $rel) {
                $safe = preg_replace('/^\\/+|\\\\+/', '', $rel);
                $full = $base . DIRECTORY_SEPARATOR . $safe;
                $real = @realpath($full);
                $baseReal = @realpath($base);
                if (!$real || !$baseReal || strpos($real, $baseReal) !== 0 || !is_file($real)) { $errors[] = ['path' => $rel, 'reason' => '非法路径']; continue; }
                $zip->addFile($real, $safe);
                $added++;
            }
            $zip->close();
            if ($deleteAfter && $added > 0) {
                foreach ($paths as $rel) {
                    $safe = preg_replace('/^\\/+|\\\\+/', '', $rel);
                    $full = $base . DIRECTORY_SEPARATOR . $safe;
                    $real = @realpath($full);
                    $baseReal = @realpath($base);
                    if ($real && $baseReal && strpos($real, $baseReal) === 0 && is_file($real)) { @unlink($real); }
                }
            }
            $url = '/temp/' . $zipName;
            return $this->json(['zip_url' => $url, 'added_count' => $added, 'errors' => $errors]);
        } catch (\Throwable $e) {
            Logger::error('打包失败: ' . $e->getMessage());
            return $this->json(['error' => '打包失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function getDownloadProgress()
    {
        $taskId = $_GET['task_id'] ?? '';
        if (!$taskId) { return $this->json(['error' => '缺少任务ID'], 400); return; }
        $path = $this->progressFilePath($taskId);
        if (!file_exists($path)) { return $this->json(['status' => 'unknown']); return; }
        $json = @file_get_contents($path);
        $data = $json ? json_decode($json, true) : null;
        if (!$data) { return $this->json(['status' => 'unknown']); return; }
        return $this->json($data);
    }

    public function downloadImage($hash)
    {
        $hash = preg_replace('/[^a-f0-9]/i', '', $hash);
        if (!$hash) { Logger::error('downloadImage missing hash'); http_response_code(400); echo 'Bad Request'; return; }
        $imageModel = new Image();
        $row = $imageModel->findByHash($hash);
        if (!$row) { Logger::error("下载图片失败: 未找到图片, hash=$hash"); http_response_code(404); echo 'Not Found'; return; }
        $userModel = new User();
        $user = $userModel->findById($row['user_id']);
        $username = $user['username'];
        $dir = __DIR__ . '/../../../public/uploads/' . $username . '/' . $row['type'];
        $mime = $row['mime_type'] ?? 'application/octet-stream';
        $filename = $row['original_name'] ?: ($hash . '.webp');

        if ($mime === 'application/x-url-redirect') {
            $urlFile = $dir . '/' . $hash . '.url';
            if (!file_exists($urlFile)) { Logger::error("下载图片失败: URL文件不存在, hash=$hash"); http_response_code(404); echo 'Not Found'; return; }
            $url = trim(@file_get_contents($urlFile));
            if (!$url) { Logger::error("下载图片失败: URL文件内容为空, hash=$hash"); http_response_code(404); echo 'Not Found'; return; }
            $resolvedIp = null;
            if (!RemoteUrlGuard::validate($url, $resolvedIp)) { Logger::error("下载图片失败: 不安全的URL, hash=$hash"); http_response_code(400); echo 'Bad Request'; return; }
            if (!function_exists('curl_init')) { Logger::error("下载图片失败: 缺少 curl 扩展，无法安全锁定远程URL解析, hash=$hash"); http_response_code(503); echo 'Service Unavailable'; return; }
            $ctype = null;
            $nameFromUrl = basename(parse_url($url, PHP_URL_PATH) ?: $filename);
            $ch = \curl_init($url);
            if ($resolvedIp) {
                $urlParts = parse_url($url);
                $port = $urlParts['port'] ?? (($urlParts['scheme'] ?? 'https') === 'https' ? 443 : 80);
                \curl_setopt($ch, CURLOPT_RESOLVE, [$urlParts['host'] . ':' . $port . ':' . $resolvedIp]);
            }
            \curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            \curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
            \curl_setopt($ch, CURLOPT_HEADER, false);
            \curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            \curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            \curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
            \curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            \curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            \curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $data) { echo $data; return strlen($data); });
            \curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($ch, $header) use (&$ctype) {
                $len = strlen($header);
                if (stripos($header, 'Content-Type:') === 0) { $ctype = trim(substr($header, 13)); }
                return $len;
            });
            header('Content-Type: ' . ($ctype ?: 'application/octet-stream'));
            header('Content-Disposition: attachment; filename="' . $nameFromUrl . '"');
            header('X-Accel-Buffering: no');
            $ok = \curl_exec($ch);
            if (!$ok) Logger::error("下载图片失败: Curl 请求失败, hash=$hash - " . \curl_error($ch));
            unset($ch);
            exit;
        } else {
            $cand = $dir . '/' . $hash . '.webp';
            if (!file_exists($cand)) {
                $candJ = $dir . '/' . $hash . '.jpg';
                $candP = $dir . '/' . $hash . '.png';
                $candG = $dir . '/' . $hash . '.gif';
                if (file_exists($candJ)) { $cand = $candJ; $mime = 'image/jpeg'; $filename = $filename ?: ($hash . '.jpg'); }
                else if (file_exists($candP)) { $cand = $candP; $mime = 'image/png'; $filename = $filename ?: ($hash . '.png'); }
                else if (file_exists($candG)) { $cand = $candG; $mime = 'image/gif'; $filename = $filename ?: ($hash . '.gif'); }
            } else { $mime = 'image/webp'; $filename = $filename ?: ($hash . '.webp'); }
            if (!file_exists($cand)) { Logger::error("下载图片失败: 物理文件不存在, hash=$hash"); http_response_code(404); echo 'Not Found'; return; }
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . filesize($cand));
            header('Content-Disposition: attachment; filename="' . basename($filename) . '"');
            header('X-Accel-Buffering: no');
            $fp = fopen($cand, 'rb');
            fpassthru($fp);
            fclose($fp);
            exit;
        }
    }

    public function initResumableUpload()
    {
        $data = json_decode(\App\Core\Request::getRawBody(), true);
        $original = $data['original_name'] ?? '';
        $total = isset($data['total_size']) ? (int)$data['total_size'] : 0;
        $userId = $data['user_id'] ?? $_SESSION['user_id'];
        $chunkSize = isset($data['chunk_size']) ? (int)$data['chunk_size'] : 5 * 1024 * 1024;
        if (!$original || $total <= 0) { return $this->json(['error' => '无效参数'], 400); return; }
        $uploadId = bin2hex(random_bytes(16));
        $dir = $this->chunkDir($uploadId);
        @mkdir($dir, 0755, true);
        $totalChunks = (int) ceil($total / $chunkSize);
        $meta = [
            'original_name' => $original,
            'total_size' => $total,
            'chunk_size' => $chunkSize,
            'total_chunks' => $totalChunks,
            'user_id' => $userId,
            'manual_type' => $data['manual_type'] ?? null,
            'client_compressed' => (int)($data['client_compressed'] ?? 0),
            'category_id' => !empty($data['category_id']) ? (int)$data['category_id'] : null,
            'received_bytes' => 0,
            'chunks_received' => []
        ];
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'meta.json', json_encode($meta));
        return $this->json(['upload_id' => $uploadId, 'chunk_size' => $chunkSize, 'total_chunks' => $totalChunks]);
    }

    public function uploadChunk()
    {
        $uploadId = $_POST['upload_id'] ?? ($_GET['upload_id'] ?? '');
        $index = isset($_POST['chunk_index']) ? (int)$_POST['chunk_index'] : (isset($_GET['chunk_index']) ? (int)$_GET['chunk_index'] : -1);
        if (!$uploadId || $index < 0) { return $this->json(['error' => '无效参数'], 400); return; }
        $dir = $this->chunkDir($uploadId);
        $metaPath = $dir . DIRECTORY_SEPARATOR . 'meta.json';
        if (!file_exists($metaPath)) { return $this->json(['error' => 'Operation failed'], 500); return; }
        $meta = json_decode(file_get_contents($metaPath), true);
        if (!$meta) { return $this->json(['error' => 'Operation failed'], 500); return; }
        $totalChunks = (int)($meta['total_chunks'] ?? 0);
        if ($totalChunks <= 0 || $index >= $totalChunks) { return $this->json(['error' => 'Invalid chunk index'], 400); return; }
        $chunkSizeLimit = (int)($meta['chunk_size'] ?? 0);
        $chunkPath = $dir . DIRECTORY_SEPARATOR . 'chunk_' . $index . '.part';
        if (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
            move_uploaded_file($_FILES['file']['tmp_name'], $chunkPath);
            $size = $_FILES['file']['size'];
        } else {
            $bin = \App\Core\Request::getRawBody();
            if ($bin === false) { return $this->json(['error' => 'Read chunk failed'], 400); return; }
            file_put_contents($chunkPath, $bin);
            $size = strlen($bin);
        }
        if ($size <= 0) { @unlink($chunkPath); return $this->json(['error' => '分片为空'], 400); return; }
        if ($chunkSizeLimit > 0 && $index < $totalChunks - 1 && $size > $chunkSizeLimit) {
            @unlink($chunkPath);
            return $this->json(['error' => '分片大小超限'], 400);
            return;
        }
        $meta['received_bytes'] = (int)$meta['received_bytes'] + (int)$size;
        if (!in_array($index, $meta['chunks_received'])) $meta['chunks_received'][] = $index;
        file_put_contents($metaPath, json_encode($meta));
        return $this->json(['success' => true]);
    }

    public function getUploadStatus()
    {
        $uploadId = $_GET['upload_id'] ?? '';
        if (!$uploadId) { return $this->json(['error' => '无效参数'], 400); return; }
        $dir = $this->chunkDir($uploadId);
        $metaPath = $dir . DIRECTORY_SEPARATOR . 'meta.json';
        if (!file_exists($metaPath)) { return $this->json(['error' => 'Operation failed'], 500); return; }
        $meta = json_decode(file_get_contents($metaPath), true);
        return $this->json([
            'received_bytes' => $meta['received_bytes'],
            'total_size' => $meta['total_size'],
            'chunks_received' => $meta['chunks_received'],
            'total_chunks' => $meta['total_chunks']
        ]);
    }

    public function completeUpload()
    {
        $uploadId = $_POST['upload_id'] ?? ($_GET['upload_id'] ?? '');
        if (!$uploadId) { return $this->json(['error' => '无效参数'], 400); return; }
        $dir = $this->chunkDir($uploadId);
        $metaPath = $dir . DIRECTORY_SEPARATOR . 'meta.json';
        if (!file_exists($metaPath)) { return $this->json(['error' => 'Operation failed'], 500); return; }
        $meta = json_decode(file_get_contents($metaPath), true);
        $totalChunks = (int)$meta['total_chunks'];
        for ($i = 0; $i < $totalChunks; $i++) {
            if (!file_exists($dir . DIRECTORY_SEPARATOR . 'chunk_' . $i . '.part')) {
                return $this->json(['error' => '缺少分片'], 400); return;
            }
        }
        $assembled = $dir . DIRECTORY_SEPARATOR . 'assembled.bin';
        $out = fopen($assembled, 'wb');
        for ($i = 0; $i < $totalChunks; $i++) {
            $in = fopen($dir . DIRECTORY_SEPARATOR . 'chunk_' . $i . '.part', 'rb');
            stream_copy_to_stream($in, $out);
            fclose($in);
        }
        fclose($out);
        $assembledSize = @filesize($assembled);
        if (!$assembledSize || $assembledSize <= 0) { @unlink($assembled); return $this->json(['error' => '合并失败'], 500); return; }
        $expectedSize = (int)($meta['total_size'] ?? 0);
        if ($expectedSize > 0 && $assembledSize !== $expectedSize) { @unlink($assembled); return $this->json(['error' => 'File size mismatch'], 400); return; }
        $mime = \App\Services\MimeDetector::detect($assembled, $meta['filename'] ?? null);
        $allowedMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        if (!in_array($mime, $allowedMimes)) { @unlink($assembled); return $this->json(['error' => '不支持的文件类型: ' . $mime], 400); return; }
        $imageInfo = getimagesize($assembled);
        if (!$imageInfo) { @unlink($assembled); return $this->json(['error' => '图片无效'], 400); return; }
        $width = $imageInfo[0]; $height = $imageInfo[1];
        $type = ($width > $height) ? 'pc' : 'mobile';
        if ($meta['manual_type'] && in_array($meta['manual_type'], ['pc','mobile'])) $type = $meta['manual_type'];
        $hash = hash_file('sha256', $assembled);
        $userModel = new User();
        $targetUser = $userModel->findById($meta['user_id']);
        if (!$targetUser) { return $this->json(['error' => 'Operation failed'], 500); return; }
        $username = $targetUser['username'];
        $uploadDir = __DIR__ . '/../../../public/uploads/' . $username . '/' . $type;
        [$okDirC, $errDirC] = $this->ensureUploadDirWritable($uploadDir);
        if (!$okDirC) { return $this->json(['error' => 'Operation failed'], 500); return; }
        $clientCompressed = (int)($meta['client_compressed'] ?? 0);
        $webpPath = $uploadDir . '/' . $hash . '.webp';
        if ($clientCompressed && $mime === 'image/webp') {
            if (!@rename($assembled, $webpPath)) { return $this->json(['error' => 'Save file failed'], 500); return; }
        } else {
            $ext = ($mime === 'image/jpeg') ? 'jpg' : 'png';
            $targetPath = $uploadDir . '/' . $hash . '.' . $ext;
            if ($mime !== 'image/jpeg' && $mime !== 'image/png') {
                $tmpOrig = $uploadDir . '/' . $hash . '.orig';
                if (!@rename($assembled, $tmpOrig)) { return $this->json(['error' => 'Save file failed'], 500); return; }
                if (!$this->convertToPNG($tmpOrig, $targetPath, $mime)) { @unlink($tmpOrig); return $this->json(['error' => 'Source conversion failed'], 500); return; }
                @unlink($tmpOrig);
                $mime = 'image/png';
            } else {
                if (!@rename($assembled, $targetPath)) { return $this->json(['error' => 'Save file failed'], 500); return; }
            }
            $this->convertToWebP($targetPath, $webpPath, $mime);
            if (file_exists($targetPath)) { @unlink($targetPath); }
        }
        $imageModel = new Image();
        $size = file_exists($webpPath) ? filesize($webpPath) : 0;
        $thumbDir = __DIR__ . '/../../../public/temp';
        $this->ensureUploadDirWritable($thumbDir);
        $thumbPath = $thumbDir . '/' . $hash . '.webp';
        if (!file_exists($thumbPath) && file_exists($webpPath)) { $this->generateThumbWebP($webpPath, $thumbPath, 360); }
        $imageModel->create($meta['user_id'], $type, $hash, $hash . '.webp', $mime, $size, $width, $height, $meta['category_id'] ?? null);
        foreach (glob($dir . DIRECTORY_SEPARATOR . 'chunk_*.part') as $p) { @unlink($p); }
        @unlink($metaPath);
        @rmdir($dir);
        return $this->json([
            'success' => true,
            'image' => $this->apiImagePath($username, $type, $hash, $mime),
            'data' => ['hash' => $hash, 'url' => $this->servedPath($username, $type, $hash, $mime), 'type' => $type]
        ]);
    }

    private function downloadUrlToTemp($url, $taskId, ?string $resolvedIp = null)
    {
        if (!RemoteUrlGuard::validate($url, $resolvedIp)) {
            return ['success' => false, 'error' => 'Unsafe remote URL'];
        }

        $originalName = basename(parse_url($url, PHP_URL_PATH) ?: '') ?: 'downloaded_image';
        $mime = null;
        $maxAttempts = 3;
        $lastError = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $tmpFile = tempnam(sys_get_temp_dir(), 'img_');
            $startTime = microtime(true);
            $this->writeProgress($taskId, ['status' => 'downloading', 'attempt' => $attempt, 'percent' => 0]);
            $ok = false;

            if (function_exists('curl_init')) {
                $fp = fopen($tmpFile, 'wb');
                $ch = curl_init($url);
                if ($resolvedIp) {
                    $urlParts = parse_url($url);
                    $port = $urlParts['port'] ?? (($urlParts['scheme'] ?? 'https') === 'https' ? 443 : 80);
                    curl_setopt($ch, CURLOPT_RESOLVE, [$urlParts['host'] . ':' . $port . ':' . $resolvedIp]);
                }
                curl_setopt($ch, CURLOPT_FILE, $fp);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
                curl_setopt($ch, CURLOPT_TIMEOUT, 120);
                curl_setopt($ch, CURLOPT_USERAGENT, 'PicAPI/1.0');
                curl_setopt($ch, CURLOPT_NOPROGRESS, false);
                $lastUpdate = 0;
                curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function ($resource, $dlTotal, $dlNow) use ($taskId, $attempt, $startTime, &$lastUpdate) {
                    $now = microtime(true);
                    if (($now - $lastUpdate) >= 0.5) {
                        $percent = $dlTotal > 0 ? (int) floor($dlNow / $dlTotal * 100) : null;
                        $elapsed = max($now - $startTime, 0.0001);
                        $speed = $dlNow > 0 ? ($dlNow / $elapsed) : 0;
                        $eta = ($dlTotal > 0 && $speed > 0) ? (int) floor(($dlTotal - $dlNow) / $speed) : null;
                        $this->writeProgress($taskId, [
                            'status' => 'downloading',
                            'attempt' => $attempt,
                            'received' => (int) $dlNow,
                            'total' => (int) $dlTotal,
                            'percent' => $percent,
                            'eta_seconds' => $eta
                        ]);
                        $lastUpdate = $now;
                    }
                });
                $ok = (bool) curl_exec($ch);
                $mime = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: null;
                if (!$ok) {
                    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $err = curl_error($ch);
                    $lastError = ($code ? ("HTTP " . $code . " ") : '') . ($err ?: 'Curl 请求失败');
                }
                fclose($fp);
                unset($ch);
            } else {
                if ($resolvedIp !== null) {
                    $lastError = 'cURL extension is required for safe remote URL downloads';
                    @unlink($tmpFile);
                    break;
                }
                $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 60, 'header' => "User-Agent: PicAPI/1.0\r\n"]]);
                $in = @fopen($url, 'rb', false, $context);
                if ($in) {
                    $meta = stream_get_meta_data($in);
                    $headers = $meta['wrapper_data'] ?? [];
                    $total = null;
                    foreach ($headers as $h) {
                        if (stripos($h, 'Content-Length:') === 0) { $total = (int) trim(substr($h, 15)); }
                        if (stripos($h, 'Content-Type:') === 0) { $mime = trim(substr($h, 13)); }
                    }
                    $out = fopen($tmpFile, 'wb');
                    $received = 0;
                    $lastUpdate = microtime(true);
                    while (!feof($in)) {
                        $chunk = fread($in, 8192);
                        if ($chunk === false) break;
                        $received += strlen($chunk);
                        fwrite($out, $chunk);
                        $now = microtime(true);
                        if (($now - $lastUpdate) >= 0.5) {
                            $percent = $total ? (int) floor($received / $total * 100) : null;
                            $elapsed = max($now - $startTime, 0.0001);
                            $speed = $received > 0 ? ($received / $elapsed) : 0;
                            $eta = ($total && $speed > 0) ? (int) floor(($total - $received) / $speed) : null;
                            $this->writeProgress($taskId, [
                                'status' => 'downloading',
                                'attempt' => $attempt,
                                'received' => (int) $received,
                                'total' => $total ? (int) $total : null,
                                'percent' => $percent,
                                'eta_seconds' => $eta
                            ]);
                            $lastUpdate = $now;
                        }
                    }
                    fclose($in);
                    fclose($out);
                    $ok = $total ? ($received >= $total) : ($received > 0);
                    if (!$ok) { $lastError = 'Download failed'; }
                } else { $lastError = 'Open remote URL failed'; }
            }

            if ($ok) {
                $this->writeProgress($taskId, ['status' => 'done', 'percent' => 100, 'attempt' => $attempt]);
                return [$tmpFile, $originalName, $mime];
            }

            @unlink($tmpFile);
            if ($attempt < $maxAttempts) {
                $this->writeProgress($taskId, ['status' => 'retrying', 'attempt' => $attempt]);
                usleep(300000);
                continue;
            }

            $this->writeProgress($taskId, ['status' => 'failed', 'attempt' => $attempt, 'error' => $lastError]);
            return [null, null, null, $lastError];
        }
    }

    public function refreshImages()
    {
        try {
            @set_time_limit(300);
            $base = __DIR__ . '/../../../public/uploads';
            $base = realpath($base) ?: $base;
            if (!is_dir($base)) { return $this->json(['error' => 'Operation failed'], 500); return; }

            $deletedDb = 0; $renamed = 0; $moved = 0; $typeFixed = 0; $metadataFixed = 0; $compressed = []; $created = []; $errors = []; $invalids = [];
            $imageModel = new Image();

            // Phase 1: Database Cleanup and type verification
            $offset = 0; $limit = 500;
            while (true) {
                $batch = $imageModel->getAll($limit, $offset, false);
                if (!is_array($batch) || count($batch) === 0) break;

                foreach ($batch as $row) {
                    if (($row['mime_type'] ?? '') === 'application/x-url-redirect') {
                        continue;
                    }

                    $hash = (string)($row['hash'] ?? '');
                    $username = (string)($row['username'] ?? '');
                    $dbType = in_array(($row['type'] ?? ''), ['pc', 'mobile'], true) ? (string)$row['type'] : null;
                    $foundFile = null;
                    $foundType = null;
                    $extensions = ['webp', 'jpg', 'jpeg', 'png', 'gif'];
                    $candidateTypes = array_values(array_unique(array_filter([$dbType, 'pc', 'mobile'])));

                    foreach ($candidateTypes as $candidateType) {
                        $dirFs = $base . DIRECTORY_SEPARATOR . $username . DIRECTORY_SEPARATOR . $candidateType;
                        foreach ($extensions as $candidateExt) {
                            $candidate = $dirFs . DIRECTORY_SEPARATOR . $hash . '.' . $candidateExt;
                            if (file_exists($candidate)) {
                                $foundFile = $candidate;
                                $foundType = $candidateType;
                                break 2;
                            }
                        }
                    }

                    if (!$foundFile) {
                        $imageModel->delete($row['hash']);
                        $thumb = __DIR__ . '/../../../public/temp/' . $row['hash'] . '.webp';
                        if (file_exists($thumb)) { @unlink($thumb); }
                        $deletedDb++;
                        continue;
                    }

                    $info = @getimagesize($foundFile);
                    if (!$info) {
                        continue;
                    }

                    $width = (int)$info[0];
                    $height = (int)$info[1];
                    $realType = $this->detectImageTypeFromDimensions($width, $height);
                    $targetDir = $base . DIRECTORY_SEPARATOR . $username . DIRECTORY_SEPARATOR . $realType;
                    $targetFile = $targetDir . DIRECTORY_SEPARATOR . basename($foundFile);

                    if ($foundType !== $realType || dirname($foundFile) !== $targetDir) {
                        if ($this->safeMoveFile($foundFile, $targetFile)) {
                            $foundFile = $targetFile;
                            $moved++;
                        } else {
                            $errors[] = [
                                'username' => $username,
                                'type' => $realType,
                                'file' => basename($foundFile),
                                'reason' => 'Move to detected type failed'
                            ];
                            continue;
                        }
                    }

                    if ($dbType !== $realType || (int)($row['width'] ?? 0) !== $width || (int)($row['height'] ?? 0) !== $height) {
                        if ($imageModel->updateTypeAndDimensions($hash, $realType, $width, $height)) {
                            if ($dbType !== $realType) {
                                $typeFixed++;
                            } else {
                                $metadataFixed++;
                            }
                        }
                    }
                }
                $offset += $limit;
            }

            // Phase 2: Filesystem Scan
            $walk = function($d) use (&$walk) {
                $res = [];
                foreach (@scandir($d) ?: [] as $it) {
                    if ($it === '.' || $it === '..') continue;
                    $p = $d . DIRECTORY_SEPARATOR . $it;
                    if (is_dir($p)) { $res = array_merge($res, $walk($p)); }
                    else { $res[] = $p; }
                }
                return $res;
            };

            $filesAll = $walk($base);
            $genHash = function() { return bin2hex(random_bytes(32)); };

            foreach ($filesAll as $fp) {
                $fp = realpath($fp) ?: $fp;
                $f = basename($fp);
                $ext = strtolower(pathinfo($fp, PATHINFO_EXTENSION));

                if (!in_array($ext, ['webp', 'jpg', 'jpeg', 'png', 'gif'])) { continue; }

                $baseNorm = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $base);
                $fpNorm = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $fp);
                $rel = substr($fpNorm, strlen($baseNorm) + 1);
                $parts = preg_split('~[\\/]+~', $rel);
                $u = null; $t = null;

                if (count($parts) >= 2 && in_array(strtolower($parts[1]), ['pc','mobile'])) {
                    $u = $parts[0]; $t = strtolower($parts[1]);
                } else if (count($parts) >= 1 && in_array(strtolower($parts[0]), ['pc','mobile'])) {
                    $u = $this->defaultUsername(); $t = strtolower($parts[0]);
                } else if (count($parts) >= 1) {
                    $u = $parts[0];
                }

                $info = @getimagesize($fp);
                if (!$info) {
                    $invalids[] = ['username' => ($u ?: $this->defaultUsername()), 'relpath' => $rel, 'bytes' => (int) @filesize($fp)];
                    continue;
                }
                $w = (int)$info[0];
                $h = (int)$info[1];
                $t = $this->detectImageTypeFromDimensions($w, $h);
                $currentSize = filesize($fp) ?: 0;

                $userModel = new User();
                $userRow = $u ? $userModel->findByUsername($u) : null;
                $userId = $userRow['id'] ?? $this->defaultUserId();
                $finalUsername = $u ?: $this->defaultUsername();

                $fileContent = @file_get_contents($fp);
                if ($fileContent === false) continue;

                $isWebP = ($ext === 'webp');
                $isImage = in_array($ext, ['jpg','jpeg','png','gif']);

                $hash = '';
                $finalPath = '';
                $isTemp = false;

                if ($isWebP) {
                    $fileName = pathinfo($fp, PATHINFO_FILENAME);
                    if (strlen($fileName) === 64 && ctype_xdigit($fileName)) {
                        $hash = strtolower($fileName);
                    } else {
                        $hash = hash('sha256', $fileContent);
                        $hash = strtolower($hash);
                    }
                    $finalPath = $fp;
                } elseif ($isImage) {
                    $tempWebP = tempnam(sys_get_temp_dir(), 'webp_refresh_');
                    $mime = ($ext === 'jpg' || $ext === 'jpeg') ? 'image/jpeg' : ($ext === 'png' ? 'image/png' : 'image/gif');

                    if ($this->convertToWebP($fp, $tempWebP, $mime)) {
                        $hash = hash_file('sha256', $tempWebP);
                        $finalPath = $tempWebP;
                        $isTemp = true;
                    } else {
                        $errors[] = ['username' => $finalUsername, 'type' => $t, 'file' => $f, 'reason' => '转换失败'];
                        @unlink($tempWebP);
                        continue;
                    }
                } else {
                    $invalids[] = ['username' => $finalUsername, 'relpath' => $rel, 'bytes' => $currentSize];
                    continue;
                }

                $outDir = $base . DIRECTORY_SEPARATOR . $finalUsername . DIRECTORY_SEPARATOR . $t;
                $this->ensureUploadDirWritable($outDir);
                $targetWebp = $outDir . DIRECTORY_SEPARATOR . $hash . '.webp';

                $processed = false;
                $currentSize = 0;

                if ($isWebP) {
                    if ($fp !== $targetWebp) {
                        if (!$this->safeMoveFile($fp, $targetWebp)) {
                            $errors[] = ['username' => $finalUsername, 'type' => $t, 'file' => $f, 'reason' => 'Move to detected type failed'];
                            continue;
                        }
                        if (dirname($fp) !== $outDir) $moved++; else $renamed++;
                        $fp = $targetWebp;
                    }

                    clearstatcache(true, $fp);
                    $fileSize = filesize($fp);
                    $targetSize = 200 * 1024;
                    $maxSize = 250 * 1024;

                    if ($fileSize > $maxSize) {
                        $taskQueue = \App\Services\TaskQueue::getInstance();
                        $taskQueue->addCompressTask($fp, $hash, ['source' => 'refresh']);
                        $compressed[] = [
                            'username' => $finalUsername, 'type' => $t, 'file' => $f, 'hash' => $hash,
                            'note' => "已加入压缩队列(" . round($fileSize/1024, 2) . "KB)"
                        ];
                    }
                    clearstatcache(true, $fp);
                    $currentSize = file_exists($fp) ? filesize($fp) : 0;
                    $processed = true;

                } elseif ($isTemp) {
                    if (file_exists($targetWebp)) {
                        @unlink($fp);
                        @unlink($finalPath);
                        $renamed++;
                    } else {
                        if (!@rename($finalPath, $targetWebp)) {
                            @copy($finalPath, $targetWebp);
                            @unlink($finalPath);
                        }
                        @unlink($fp);
                        $renamed++;
                    }
                    $fp = $targetWebp;
                    $currentSize = filesize($fp);
                    $processed = true;
                }

                if ($processed && $userId) {
                    $exists = $imageModel->findByHash($hash);
                    if (!$exists) {
                        $imageModel->create($userId, $t, $hash, $hash . '.webp', 'image/webp', $currentSize, $w, $h);
                        $created[] = ['username' => $finalUsername, 'type' => $t, 'hash' => $hash];
                    } else {
                        $existingType = in_array(($exists['type'] ?? ''), ['pc', 'mobile'], true) ? (string)$exists['type'] : null;
                        if ($existingType !== $t || (int)($exists['width'] ?? 0) !== $w || (int)($exists['height'] ?? 0) !== $h) {
                            if ($imageModel->updateTypeAndDimensions($hash, $t, $w, $h)) {
                                if ($existingType !== $t) {
                                    $typeFixed++;
                                } else {
                                    $metadataFixed++;
                                }
                            }
                        }
                    }

                    $thumbDir = __DIR__ . '/../../../public/temp';
                    $this->ensureUploadDirWritable($thumbDir);
                    $thumbPath = $thumbDir . '/' . $hash . '.webp';
                    if (!file_exists($thumbPath) && file_exists($fp)) {
                        $this->generateThumbWebP($fp, $thumbPath, 320);
                    }
                }
            }

            // Phase 3: Thumbnail Cleanup
            $thumbDeleted = 0;
            $tempDir = __DIR__ . '/../../../public/temp';
            if (is_dir($tempDir)) {
                $list = glob($tempDir . DIRECTORY_SEPARATOR . '*.webp') ?: [];
                foreach ($list as $tp) {
                    $name = pathinfo($tp, PATHINFO_FILENAME);
                    if (!preg_match('/^[a-f0-9]{64}$/i', $name)) { continue; }
                    $row = $imageModel->findByHash(strtolower($name));
                    if (!$row) { @unlink($tp); $thumbDeleted++; }
                }
            }

            return $this->json([
                'db_deleted' => $deletedDb,
                'renamed' => $renamed,
                'moved' => $moved,
                'type_fixed' => $typeFixed,
                'metadata_fixed' => $metadataFixed,
                'compressed_count' => count($compressed),
                'created_count' => count($created),
                'errors_count' => count($errors),
                'invalids_count' => count($invalids),
                'thumb_deleted_count' => $thumbDeleted,
                'compressed' => $compressed,
                'created' => $created,
                'errors' => $errors,
                'invalids' => $invalids
            ]);
        } catch (\Throwable $e) {
            \App\Core\Logger::error('刷新失败: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            return $this->json(['error' => '刷新失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function scanOversizedImages()
    {
        try {
            $queue = new \App\Core\Queue('compression');
            $uploadsDir = __DIR__ . '/../../../public/uploads';
            $maxSize = 200 * 1024;

            $oversizedFiles = [];
            $enqueuedCount = 0;

            $this->scanDirectoryForOversized($uploadsDir, $maxSize, $oversizedFiles, $enqueuedCount, $queue);

            Logger::info('Oversized scan: found ' . count($oversizedFiles) . ' files, enqueued=' . $enqueuedCount);

            return $this->json([
                'success' => true,
                'oversized_count' => count($oversizedFiles),
                'enqueued_count' => $enqueuedCount,
                'files' => array_slice($oversizedFiles, 0, 20)
            ]);
        } catch (\Throwable $e) {
            Logger::error('扫描超大文件失败: ' . $e->getMessage());
            return $this->json(['error' => '扫描失败', 'details' => $e->getMessage()], 500);
        }
    }

    private function scanDirectoryForOversized($dir, $maxSize, &$oversizedFiles, &$enqueuedCount, $queue)
    {
        if (!is_dir($dir)) { return; }
        $items = @scandir($dir);
        if (!$items) return;

        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || $item === 'temp') { continue; }
            $path = $dir . DIRECTORY_SEPARATOR . $item;

            if (is_dir($path)) {
                $this->scanDirectoryForOversized($path, $maxSize, $oversizedFiles, $enqueuedCount, $queue);
            } elseif (is_file($path) && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'webp') {
                $size = filesize($path);
                if ($size > $maxSize) {
                    $pathParts = explode(DIRECTORY_SEPARATOR, $path);
                    $filename = array_pop($pathParts);
                    $type = array_pop($pathParts);
                    $username = array_pop($pathParts);
                    $hash = pathinfo($filename, PATHINFO_FILENAME);

                    $oversizedFiles[] = [
                        'path' => str_replace(__DIR__ . '/../../../public', '', $path),
                        'size' => $size,
                        'size_kb' => round($size / 1024, 2),
                        'hash' => $hash
                    ];

                    if (!$this->isInQueue($queue, $hash)) {
                        $queue->push([
                            'action' => 'compress',
                            'file' => $path,
                            'hash' => $hash,
                            'username' => $username,
                            'type' => $type,
                            'target_size' => $maxSize
                        ]);
                        $enqueuedCount++;
                    }
                }
            }
        }
    }

    private function isInQueue($queue, $hash)
    {
        $queueDir = __DIR__ . '/../../../storage/queue/compression';
        if (!is_dir($queueDir)) { return false; }

        $queueFiles = glob($queueDir . '/*.json');
        foreach ($queueFiles as $qf) {
            $jobData = @json_decode(file_get_contents($qf), true);
            if (isset($jobData['payload']['hash']) && $jobData['payload']['hash'] === $hash) {
                if ($jobData['status'] === 'queued' || $jobData['status'] === 'processing') {
                    return true;
                }
            }
        }
        return false;
    }

    public function processCompressionQueue()
    {
        try {
            $maxJobs = isset($_POST['max_jobs']) ? (int)$_POST['max_jobs'] : 10;

            $queue = new \App\Core\Queue('compression');
            $imageModel = new Image();
            $workerId = 'admin_worker_' . time();

            $processed = 0;
            $results = [];

            while ($processed < $maxJobs) {
                $job = $queue->claim($workerId);
                if (!$job) { break; }

                $jobId = $job['id'];
                $payload = $job['payload'];

                try {
                    if ($payload['action'] === 'compress') {
                        $result = (new \App\Services\ImageCompressor())->compressWebP(
                            $payload['file'], $payload['target_size']
                        );

                        if ($result['success']) {
                            $newSize = filesize($payload['file']);
                            $imageModel->updateSize($payload['hash'], $newSize);
                            $queue->complete($jobId, $result);
                            $results[] = [
                                'hash' => $payload['hash'],
                                'status' => 'success',
                                'original_size' => $result['original_size'],
                                'new_size' => $result['new_size']
                            ];
                        } else {
                            $queue->fail($jobId, $result['error']);
                            $results[] = [
                                'hash' => $payload['hash'],
                                'status' => 'failed',
                                'error' => $result['error']
                            ];
                        }
                    }
                    $processed++;
                } catch (\Exception $e) {
                    $queue->fail($jobId, $e->getMessage());
                    $results[] = [
                        'hash' => $payload['hash'] ?? 'unknown',
                        'status' => 'error',
                        'error' => $e->getMessage()
                    ];
                }
            }

            return $this->json([
                'success' => true,
                'processed' => $processed,
                'results' => $results
            ]);
        } catch (\Throwable $e) {
            Logger::error('处理压缩队列失败: ' . $e->getMessage());
            return $this->json(['error' => '处理失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function getCompressionQueueStatus()
    {
        try {
            $queueDir = __DIR__ . '/../../../storage/queue/compression';

            if (!is_dir($queueDir)) {
                return $this->json(['queued' => 0, 'processing' => 0, 'done' => 0, 'failed' => 0, 'total' => 0]);
                return;
            }

            $queueFiles = glob($queueDir . '/*.json');
            $stats = ['queued' => 0, 'processing' => 0, 'done' => 0, 'failed' => 0, 'total' => count($queueFiles)];

            foreach ($queueFiles as $qf) {
                $jobData = @json_decode(file_get_contents($qf), true);
                if (isset($jobData['status']) && isset($stats[$jobData['status']])) {
                    $stats[$jobData['status']]++;
                }
            }

            return $this->json($stats);
        } catch (\Throwable $e) {
            Logger::error('获取队列状态失败: ' . $e->getMessage());
            return $this->json(['error' => 'Operation failed'], 500);
        }
    }
}
