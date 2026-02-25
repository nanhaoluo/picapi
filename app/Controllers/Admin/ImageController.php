<?php

namespace App\Controllers\Admin;

use App\Models\Image;
use App\Models\User;
use App\Core\Logger;
use App\Core\Queue;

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
            $allow = $this->loadLowResAllowList();
            for ($i = 0; $i < count($images); $i++) {
                $row = $images[$i];
                $thumb = $tempDir . '/' . $row['hash'] . '.webp';
                $base = __DIR__ . '/../../../public/uploads/' . $row['username'] . '/' . $row['type'];
                $isRedirect = ($row['mime_type'] ?? '') === 'application/x-url-redirect';
                if ($isRedirect) {
                    $urlFile = $base . '/' . $row['hash'] . '.url';
                    $redirectUrl = file_exists($urlFile) ? trim(@file_get_contents($urlFile)) : null;
                    $images[$i]['is_redirect'] = true;
                    $images[$i]['redirect_url'] = $redirectUrl;
                    $images[$i]['is_low_res'] = false;
                    $images[$i]['low_res_allowed'] = true;
                    continue;
                }
                $src = null;
                $cand = $base . '/' . $row['hash'] . '.webp';
                if (file_exists($cand)) $src = $cand;
                else {
                    $candJ = $base . '/' . $row['hash'] . '.jpg';
                    $candP = $base . '/' . $row['hash'] . '.png';
                    $candG = $base . '/' . $row['hash'] . '.gif';
                    if (file_exists($candJ)) $src = $candJ; else if (file_exists($candP)) $src = $candP; else if (file_exists($candG)) $src = $candG;
                }
                if (!file_exists($thumb) && $src) { 
                    try {
                        // 队列化生成缩略图，避免请求超时
                        // $q = new Queue('thumbs');
                        // $q->push(['hash' => $row['hash'], 'source' => $src, 'thumb' => $thumb]);
                        // 暂时保持同步生成，但加上 try-catch
                        $this->generateThumbWebP($src, $thumb, 320);
                    } catch (\Throwable $e) {
                        // Ignore thumb generation errors
                    }
                }
                
                // Check if image is low resolution (e.g. < 5KB) and not allowed
                // Only for real images, not redirects
                $filesize = isset($row['size']) ? (int)$row['size'] : 0;
                $isLowRes = $filesize < 5120; // 5KB
                $hashLower = strtolower($row['hash']);
                $isAllowed = in_array($hashLower, $allow);
                
                $images[$i]['is_low_res'] = $isLowRes;
                $images[$i]['low_res_allowed'] = $isAllowed;
            }

            $this->json([
                'images' => $images,
                'total' => $total,
                'page' => $page,
                'pages' => ceil($total / $limit)
            ]);
        } catch (\Throwable $e) {
            Logger::error('获取图片列表失败: ' . $e->getMessage());
            $this->json(['error' => '获取图片列表失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function uploadImage()
    {
        try {
            $userId = $_SESSION['user_id'];
            $username = $_SESSION['username'];
            
            // If admin uploads for another user (future feature), handle here
            // Currently uploads to admin's account
            
            if (!isset($_FILES['file'])) {
                $this->json(['error' => '没有文件上传'], 400);
                return;
            }

            $file = $_FILES['file'];
            $manualType = $_POST['type'] ?? null;
            $categoryId = isset($_POST['category_id']) ? (int)$_POST['category_id'] : null;
            
            // 使用 ImageUploader 服务
            $uploader = new \App\Services\ImageUploader();
            $clientCompressed = ($_POST['client_compressed'] ?? '0') === '1';
            
            $result = $uploader->uploadSingleFile($_FILES['file'], $userId, $manualType, $clientCompressed, $categoryId);
            
            if ($result['success']) {
                $this->json($result);
            } else {
                $code = $result['code'] ?? 400;
                if ($code === 409) {
                    $this->json(['error' => $result['error'], 'hash' => $result['hash'] ?? null], 409);
                } else {
                    $this->json(['error' => $result['error'], 'details' => $result['details'] ?? null], $code);
                }
            }

        } catch (\Throwable $e) {
            Logger::error('上传失败: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            $this->json(['error' => '上传失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function moveImage()
    {
        // 移动图片分类（PC <-> Mobile）
        // 这是一个旧功能，现在分类（pc/mobile）由客户端检测决定，
        // 但管理端可能需要手动调整。
        
        $data = json_decode(file_get_contents('php://input'), true);
        $hash = $data['hash'] ?? '';
        $targetType = $data['type'] ?? '';
        
        if (!$hash || !in_array($targetType, ['pc', 'mobile'])) {
            $this->json(['error' => '参数错误'], 400);
            return;
        }
        
        $imageModel = new Image();
        $image = $imageModel->findByHash($hash);
        
        if (!$image) {
            $this->json(['error' => '图片不存在'], 404);
            return;
        }
        
        // Access control
        if (!User::isSessionAdmin()) {
            if ($image['user_id'] != $_SESSION['user_id']) {
                $this->json(['error' => '无权操作'], 403);
                return;
            }
        }
        
        if ($image['type'] === $targetType) {
            $this->json(['success' => true]); // Already there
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
            $this->json(['success' => true]);
        } else {
            $this->json(['error' => '移动文件失败'], 500);
        }
    }

    public function softDeleteImage()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $hash = $data['hash'] ?? '';
        $imageModel = new Image();
        
        // Access control
        if (!User::isSessionAdmin()) {
            $image = $imageModel->findByHash($hash);
            if ($image && $image['user_id'] != $_SESSION['user_id']) {
                $this->json(['error' => '无权操作'], 403);
                return;
            }
        }

        if ($imageModel->softDelete($hash)) {
            $this->json(['success' => true]);
        } else {
            $this->json(['error' => '删除失败'], 500);
        }
    }

    public function restoreImage()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $hash = $data['hash'] ?? '';
        $imageModel = new Image();
        
        // Access control
        if (!User::isSessionAdmin()) {
            $image = $imageModel->findByHash($hash);
            if ($image && $image['user_id'] != $_SESSION['user_id']) {
                $this->json(['error' => '无权操作'], 403);
                return;
            }
        }

        if ($imageModel->restore($hash)) {
            $this->json(['success' => true]);
        } else {
            $this->json(['error' => '恢复失败'], 500);
        }
    }

    public function deleteImagePermanent()
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $hash = $data['hash'] ?? '';
        
        $imageModel = new Image();
        $image = $imageModel->findByHash($hash);
        
        if (!$image) {
            $this->json(['error' => '图片不存在'], 404);
            return;
        }

        // Access control
        if (!User::isSessionAdmin()) {
            if ($image['user_id'] != $_SESSION['user_id']) {
                $this->json(['error' => '无权操作'], 403);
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
            $this->json(['success' => true]);
        } else {
            $this->json(['error' => '数据库删除失败'], 500);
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
        
        $this->json(['success' => true, 'count' => $count]);
    }

    public function refreshImageCache()
    {
        try {
            @set_time_limit(10);
            $data = json_decode(file_get_contents('php://input'), true);
            if (!$data || !isset($data['hash'])) {
                $this->json(['error' => '缺少 Hash 参数'], 400);
                return;
            }
            
            $hash = $data['hash'];
            $imageModel = new Image();
            $img = $imageModel->findByHash($hash);
            
            if (!$img) {
                $this->json(['error' => '图片不存在'], 404);
                return;
            }
            
            $userModel = new User();
            $u = $userModel->findById($img['user_id']);
            if (!$u) { $this->json(['error' => '用户数据缺失'], 500); return; }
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
                    $this->json(['error' => '源文件不存在', 'path' => $sourceWebp], 404);
                    return;
                }
            }
            
            $thumbDir = __DIR__ . '/../../../public/temp';
            if (!is_dir($thumbDir)) mkdir($thumbDir, 0755, true);
            [$okPerm, $errPerm] = $this->ensureUploadDirWritable($thumbDir);
            if (!$okPerm) { Logger::error('缩略图目录不可写: ' . json_encode($errPerm)); $this->json(['error' => '缩略图目录不可写', 'details' => $errPerm], 500); return; }
            $lockPath = $thumbDir . '/' . $hash . '.lock';
            if (file_exists($lockPath) && (time() - @filemtime($lockPath)) < 20) { $this->json(['error' => '正在生成'], 429); return; }
            @file_put_contents($lockPath, (string)time());
            $thumbPath = $thumbDir . '/' . $hash . '.webp';
            
            if (file_exists($thumbPath)) { @unlink($thumbPath); }
            
            $ok = $this->generateThumbWebP($sourceWebp, $thumbPath, 320);
            
            if ($ok && file_exists($thumbPath)) { @unlink($lockPath); $this->json(['success' => true, 'message' => '缓存已刷新', 'url' => '/temp/' . $hash . '.webp?t=' . time()]); }
            else { @unlink($lockPath); $this->json(['error' => '缩略图生成失败'], 500); }
        } catch (\Throwable $e) {
            Logger::error('刷新缓存失败: ' . $e->getMessage());
            $this->json(['error' => '刷新缓存失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function enqueueThumb()
    {
        try {
            @set_time_limit(5);
            $data = json_decode(file_get_contents('php://input'), true);
            $hash = $data['hash'] ?? null;
            if (!$hash) { $this->json(['error' => '缺少 Hash 参数'], 400); return; }
            $imageModel = new Image();
            $img = $imageModel->findByHash($hash);
            if (!$img) { $this->json(['error' => '图片不存在'], 404); return; }
            $userModel = new User();
            $u = $userModel->findById($img['user_id']);
            if (!$u) { $this->json(['error' => '用户数据缺失'], 500); return; }
            $username = $u['username'];
            $sourcePath = __DIR__ . '/../../../public/uploads/' . $username . '/' . $img['type'] . '/' . $hash . '.webp';
            if (!file_exists($sourcePath)) {
                $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'];
                $ext = $extMap[$img['mime_type']] ?? 'webp';
                $legacy = __DIR__ . '/../../../public/uploads/' . $username . '/' . $img['type'] . '/' . $hash . '.' . $ext;
                if (file_exists($legacy)) { $sourcePath = $legacy; } else { $this->json(['error' => '源文件不存在'], 404); return; }
            }
            $thumbDir = __DIR__ . '/../../../public/temp';
            if (!is_dir($thumbDir)) @mkdir($thumbDir, 0755, true);
            [$okPerm, $errPerm] = $this->ensureUploadDirWritable($thumbDir);
            if (!$okPerm) { Logger::error('缩略图目录不可写: ' . json_encode($errPerm)); $this->json(['error' => '缩略图目录不可写', 'details' => $errPerm], 500); return; }
            $thumbPath = $thumbDir . '/' . $hash . '.webp';
            $q = new Queue('thumbs');
            $jobId = $q->push(['hash' => $hash, 'source' => $sourcePath, 'thumb' => $thumbPath, 'max_w' => 320]);
            $this->json(['success' => true, 'job_id' => $jobId]);
        } catch (\Throwable $e) {
            Logger::error('入队失败: ' . $e->getMessage());
            $this->json(['error' => '入队失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function thumbStatus()
    {
        try {
            $jobId = $_GET['job_id'] ?? '';
            if (!$jobId) { $this->json(['error' => '缺少 job_id'], 400); return; }
            $q = new Queue('thumbs');
            $job = $q->get($jobId);
            if (!$job) { $this->json(['error' => '任务不存在'], 404); return; }
            $this->json(['success' => true, 'status' => $job['status'], 'job' => $job]);
        } catch (\Throwable $e) {
            $this->json(['error' => '查询失败', 'details' => $e->getMessage()], 500);
        }
    }

    public function processThumbQueue()
    {
        try {
            @set_time_limit(30);
            $max = isset($_POST['max']) ? max(1, min(5, (int)$_POST['max'])) : 1;
            
            $processed = 0;
            $errors = [];
            
            // 1. 处理缩略图队列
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
            
            // 2. 处理通用任务队列（压缩等高计算量任务）
            $taskQueue = \App\Services\TaskQueue::getInstance();
            $taskResult = $taskQueue->processTasks(max(1, $max - $thumbProcessed));
            $processed += $taskResult['processed'] ?? 0;
            
            // 3. 定期清理已完成的任务
            if (rand(1, 10) === 1) {
                $taskQueue->cleanup();
            }
            
            $this->json([
                'success' => true, 
                'processed' => $processed, 
                'thumbs' => $thumbProcessed,
                'tasks' => $taskResult['processed'] ?? 0,
                'errors' => $errors
            ]);
        } catch (\Throwable $e) {
            Logger::error('队列处理失败: ' . $e->getMessage());
            $this->json(['error' => '队列处理失败', 'details' => $e->getMessage()], 500);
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
        $data = json_decode(file_get_contents('php://input'), true);
        $hash = isset($data['hash']) ? trim($data['hash']) : '';
        if (!$hash) { $this->json(['error' => '缺少Hash'], 400); return; }
        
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
        $this->json(['success' => true, 'allowed' => $allow]);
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
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (!is_writable($dir)) {
            return [false, ['reason' => 'dir_not_writable', 'dir' => $dir]];
        }
        return [true, null];
    }

    private function generateThumbWebP($sourceWebp, $thumbWebp, $maxW)
    {
        // 1. 尝试 Imagick
        if (extension_loaded('imagick') && class_exists('Imagick')) {
            try {
                $im = new \Imagick($sourceWebp);
                $w = $im->getImageWidth();
                $h = $im->getImageHeight();
                if ($w > $maxW) {
                    $im->thumbnailImage($maxW, 0);
                }
                $im->setImageFormat('webp');
                $im->setOption('webp:method', '6');
                $im->setOption('webp:quality', '60');
                $im->stripImage();
                $im->writeImage($thumbWebp);
                $im->clear();
                $im->destroy();
                return true;
            } catch (\Throwable $e) {
                Logger::info('Imagick 缩略图尝试失败: ' . $e->getMessage());
            }
        }

        // 2. 尝试 GD
        if (function_exists('imagecreatefromwebp')) {
            try {
                $img = @imagecreatefromwebp($sourceWebp);
                if ($img) {
                    $w = imagesx($img);
                    $h = imagesy($img);
                    $nw = min($maxW, $w);
                    $nh = (int) round($h * ($nw / $w));
                    $res = imagescale($img, $nw, $nh);
                    imagewebp($res, $thumbWebp, 60);
                    return true;
                }
            } catch (\Throwable $e) {
                Logger::info('GD 缩略图尝试失败: ' . $e->getMessage());
            }
        }
        
        return false;
    }
}
