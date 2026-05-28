<?php

namespace App\Core;

class Controller
{
    /**
     * 渲染视图（带网关过滤）
     * @param string $view 视图文件名
     * @param array $data 传递给视图的数据
     */
    protected function view($view, $data = [])
    {
        // 确保安全头部已应用
        if (!headers_sent()) {
            SecurityMiddleware::applySecurityHeaders();
        }
        
        // Use EXTR_SKIP to prevent overwriting existing variables (like $_SESSION, $view, etc.)
        extract($data, EXTR_SKIP);
        $viewPath = __DIR__ . '/../Views/' . $view . '.php';
        if (!file_exists($viewPath)) {
            Logger::error("视图未找到: $view");
            echo '错误: 视图文件不存在。';
            return;
        }

        ob_start();
        require $viewPath;
        $output = ob_get_clean();

        if ($output === false) {
            Logger::error("视图输出缓冲失败: $view");
            return;
        }

        echo $this->filterGatewayOutput($output);
    }

    /**
     * 网关输出过滤
     * 移除 HTML 注释、服务器信息等敏感内容
     *
     * @param string $html 原始 HTML
     * @return string 过滤后的 HTML
     */
    protected function filterGatewayOutput(string $html): string
    {
        // 移除 HTML 注释（保留 IE 条件注释）
        $filtered = preg_replace('/<!--(?!\[if\s).*?-->/s', '', $html);
        if ($filtered === null) {
            Logger::warning('网关过滤正则执行失败，返回原始内容');
            return $html;
        }

        // 移除多余空行（连续3个以上换行合并为2个）
        $filtered = preg_replace('/\n{3,}/', "\n\n", $filtered);
        if ($filtered === null) {
            Logger::warning('网关过滤空行清理失败');
            return $html;
        }

        return $filtered;
    }

    /**
     * 发送 JSON 响应
     * @param mixed $data 数据
     * @param int $status HTTP 状态码
     */
    protected function json($data, $status = 200)
    {
        // 确保安全头部已应用
        if (!headers_sent()) {
            SecurityMiddleware::applySecurityHeaders();
        }
        
        http_response_code($status);
        header('Content-Type: application/json');
        $payload = json_encode($data);
        if ($status >= 400) {
            Logger::error('API错误 ' . ($status) . ' ' . ($_SERVER['REQUEST_URI'] ?? '') . ' ' . (is_array($data) && isset($data['error']) ? $data['error'] : ''));
        }
        echo $payload;
        return;
    }

    /**
     * 发送成功的 JSON 响应
     * @param mixed $data 附加数据
     * @param string $message 成功信息
     * @param int $status HTTP 状态码
     */
    protected function success($data = [], $message = 'success', $status = 200)
    {
        $response = ['status' => 'success', 'message' => $message];
        if (!empty($data) || is_array($data)) {
            if (is_array($data) && isset($data['data'])) {
                $response = array_merge($response, $data);
            } else {
                $response['data'] = $data;
            }
        }
        return $this->json($response, $status);
    }

    /**
     * 发送失败的 JSON 响应
     * @param string $message 错误信息
     * @param int $status HTTP 状态码
     * @param array $details 附加错误信息
     */
    protected function error($message = 'error', $status = 400, $details = [])
    {
        $response = ['status' => 'error', 'message' => $message];
        if (!empty($details)) {
            $response['details'] = $details;
        }
        return $this->json($response, $status);
    }
    
    /**
     * 重定向
     * @param string $url 目标 URL
     */
    protected function redirect($url)
    {
        $url = is_string($url) ? trim($url) : trim((string)$url);
        if ($url === '' || preg_match('/[\r\n]/', $url)) {
            http_response_code(400);
            echo 'Bad Request';
            return;
        }

        if (preg_match('#^https?://#i', $url)) {
            $validated = filter_var($url, FILTER_VALIDATE_URL);
            $scheme = $validated ? (string)parse_url($validated, PHP_URL_SCHEME) : '';
            if (!$validated || !in_array(strtolower($scheme), ['http', 'https'], true)) {
                http_response_code(400);
                echo 'Bad Request';
                return;
            }
            header('Location: ' . $validated);
            exit;
        }

        if ($url[0] !== '/') {
            http_response_code(400);
            echo 'Bad Request';
            return;
        }

        header('Location: ' . $url);
        exit;
    }

    /**
     * Generate CSRF Token
     */
    protected function generateCsrfToken()
    {
        return \App\Core\SecurityMiddleware::generateCsrfToken();
    }

    /**
     * Verify CSRF Token
     */
    protected function verifyCsrfToken()
    {
        if (!\App\Core\SecurityMiddleware::validateCsrfToken()) {
            if ($this->isJsonRequest()) {
                $this->json(['status' => 'error', 'message' => 'CSRF token validation failed'], 403);
            } else {
                die('CSRF validation failed');
            }
        }
    }

    private function isJsonRequest()
    {
        return isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false;
    }
}
