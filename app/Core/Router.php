<?php

namespace App\Core;

/**
 * 路由分发器
 * 
 * 性能优化：
 * - 按 HTTP 方法分组存储路由，dispatch 时只遍历当前方法的路由
 * - 静态路由使用哈希表直接匹配（O(1)），动态路由才走正则
 */
class Router
{
	// Static routes: method -> path -> callback (O(1) lookup)
	private array $staticRoutes = [];

	// Dynamic routes: method -> [{pattern, callback}, ...]
	private array $dynamicRoutes = [];

	public function get(string $path, $callback): void
	{
		$this->addRoute('GET', $path, $callback);
	}

	public function post(string $path, $callback): void
	{
		$this->addRoute('POST', $path, $callback);
	}

	public function delete(string $path, $callback): void
	{
		$this->addRoute('DELETE', $path, $callback);
	}

	private function addRoute(string $method, string $path, $callback): void
	{
		// Detect if route has dynamic segments
		if (strpos($path, '{') === false) {
			// Static route — hash table lookup
			$this->staticRoutes[$method][$path] = $callback;
			return;
		}

		// Dynamic route — compile regex
		$pattern = preg_replace('/\{[a-zA-Z0-9_]+\}/', '([^/]+)', $path);
		$pattern = '#^' . $pattern . '$#';

		if (!isset($this->dynamicRoutes[$method])) {
			$this->dynamicRoutes[$method] = [];
		}

		$this->dynamicRoutes[$method][] = [
			'pattern' => $pattern,
			'callback' => $callback
		];
	}

	public function dispatch(): void
	{
		$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
		$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

		if ($uri === false || $uri === null) {
			$uri = '/';
		}

		// 1. Try static route first (O(1))
		$callback = $this->staticRoutes[$method][$uri] ?? null;
		if ($callback !== null) {
			$this->invoke($callback, []);
			return;
		}

		// 2. Try dynamic routes (only for current method)
		$routes = $this->dynamicRoutes[$method] ?? [];
		foreach ($routes as $route) {
			if (preg_match($route['pattern'], $uri, $matches)) {
				array_shift($matches);
				$this->invoke($route['callback'], $matches);
				return;
			}
		}

		Logger::info('404 Not Found: ' . $method . ' ' . $uri);
		http_response_code(404);

		if ($this->isJsonRequest()) {
			header('Content-Type: application/json');
			echo json_encode(['status' => 'error', 'message' => '未找到页面']);
		} else {
			$this->renderError(404, '未找到页面');
		}
	}

	private function isJsonRequest(): bool
	{
		$accept = $_SERVER['HTTP_ACCEPT'] ?? '';
		return strpos($accept, 'application/json') !== false || 
			   strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') === 0;
	}

	private function renderError(int $code, string $message): void
	{
		$viewPath = __DIR__ . '/../../app/Views/errors/html/error_general.php';
		if (file_exists($viewPath)) {
			// Variables $code and $message are already available in the scope
			// extract(['code' => $code, 'message' => $message]); 
			include $viewPath;
		} else {
			echo "Error $code: $message";
		}
	}

	/**
	 * Invoke route callback
	 *
	 * @param mixed $callback Controller array or callable
	 * @param array $params Matched route parameters
	 */
	private function invoke($callback, array $params): void
	{
		if (is_array($callback)) {
			$controller = new $callback[0]();
			$action = $callback[1] ?? null;
			if ($action === null) {
				Logger::error('Route callback missing action method');
				http_response_code(500);
				return;
			}
			call_user_func_array([$controller, $action], $params);
		} else {
			call_user_func_array($callback, $params);
		}
	}
}
