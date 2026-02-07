<?php

namespace App\Core;

class Controller
{
    /**
     * 渲染视图
     * @param string $view 视图文件名
     * @param array $data 传递给视图的数据
     */
    protected function view($view, $data = [])
    {
        extract($data);
        $viewPath = __DIR__ . '/../Views/' . $view . '.php';
        if (file_exists($viewPath)) {
            require $viewPath;
        } else {
            Logger::error("视图未找到: $view");
            echo "错误: 视图文件不存在。";
        }
    }

    /**
     * 发送 JSON 响应
     * @param mixed $data 数据
     * @param int $status HTTP 状态码
     */
    protected function json($data, $status = 200)
    {
        http_response_code($status);
        header('Content-Type: application/json');
        $payload = json_encode($data);
        if ($status >= 400) { Logger::error('API错误 ' . ($status) . ' ' . ($_SERVER['REQUEST_URI'] ?? '') . ' ' . (is_array($data) && isset($data['error']) ? $data['error'] : '')); }
        echo $payload;
        exit;
    }
    
    /**
     * 重定向
     * @param string $url 目标 URL
     */
    protected function redirect($url)
    {
        header("Location: $url");
        exit;
    }
}
