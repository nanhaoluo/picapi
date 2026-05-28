<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\User;
use App\Models\Image;

class HomeController extends Controller
{
    /**
     * 首页
     */
    public function index()
    {
        $userModel = new User();
        $users = array_values(array_filter($userModel->getAll(1000, 0), function($u){
            return !User::isAdmin($u) && ($u['show_in_home'] ?? 1);
        }));
        if (isset($_GET['api']) && $_GET['api'] === 'true') {
            $list = array_map(function ($u) {
                return [
                    'username' => $u['username'],
                    'endpoint' => '/' . $u['username'],
                    'random_pc' => '/' . $u['username'] . '/pc',
                    'random_mobile' => '/' . $u['username'] . '/mobile'
                ];
            }, $users);
            return $this->json(['categories' => $list]);
            return;
        }
        if (isset($_GET['api']) && $_GET['api'] !== '') {
            $username = preg_replace('/[^a-zA-Z0-9_\-]/', '', $_GET['api']);
            if (!$username) { return $this->json(['error' => '无效分类'], 400); return; }
            $u = $userModel->findByUsername($username);
            if (!$u || User::isAdmin($u)) { return $this->json(['error' => '分类不存在'], 404); return; }
            $imgModel = new Image();
            $image = $imgModel->getRandom($username, 'pc');
            if (!$image) { $image = $imgModel->getRandom($username, 'mobile'); }
            if (!$image) { return $this->json(['error' => '无图片'], 404); return; }
            return $this->json(['image' => '/uploads/' . $username . '/' . $image['type'] . '/' . $image['hash'] . '.webp']);
            return;
        }

        // 为每个分类生成内部预览签名 URL
        $previewUrls = [];
        foreach ($users as $u) {
            $name = $u['username'] ?? '';
            if ($name === '') {
                continue;
            }
            $sign = ImageController::generatePreviewSign($name);
            $previewUrls[$name] = '/api/internal/preview/' . urlencode($name) . '?' . $sign;
        }

        // Read title from config
        $siteTitle = 'PicAPI';
        $configFile = __DIR__ . '/../../storage/config.php';
        if (file_exists($configFile)) {
            $config = require $configFile;
            if (is_array($config) && isset($config['title']) && is_string($config['title'])) {
                $siteTitle = $config['title'];
            }
        }

        $this->view('home', [
            'users' => $users,
            'title' => $siteTitle,
            'previewUrls' => $previewUrls,
        ]);
    }
}
