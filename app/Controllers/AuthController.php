<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\User;

class AuthController extends Controller
{
    /**
     * 进行 Basic Auth 认证
     * @return array 用户信息
     */
    public function authenticate()
    {
        if (!isset($_SERVER['PHP_AUTH_USER'])) {
            header('WWW-Authenticate: Basic realm="PicAPI Realm"');
            $this->json(['status' => 'error', 'message' => '未授权'], 401);
        }

        $username = $_SERVER['PHP_AUTH_USER'];
        $password = $_SERVER['PHP_AUTH_PW'];

        $userModel = new User();
        $user = $userModel->findByUsername($username);

        if ($user) {
            // 检查是否为账号（is_account=1才能登录）
            if (!isset($user['is_account']) || $user['is_account'] != 1) {
                \App\Core\Logger::info("Non-account user attempted login: $username from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
                header('WWW-Authenticate: Basic realm="PicAPI Realm"');
                $this->json(['status' => 'error', 'message' => '此分类不支持登录'], 403);
            }
            
            if (password_verify($password, $user['password'])) {
                return $user;
            }
        }

        \App\Core\Logger::info("Basic Auth failed for user: $username from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        header('WWW-Authenticate: Basic realm="PicAPI Realm"');
        $this->json(['status' => 'error', 'message' => '无效的凭据'], 401);
    }
}
