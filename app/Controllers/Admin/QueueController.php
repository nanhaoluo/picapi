<?php

namespace App\Controllers\Admin;

use App\Core\Logger;

class QueueController extends BaseController
{
    /**
     * 获取队列任务列表
     * GET /api/admin/queue/tasks
     */
    public function getTasks()
    {
        $dir = __DIR__ . '/../../../storage/queue/tasks';
        $items = [];
        if (is_dir($dir)) {
            $files = glob($dir . '/*.json') ?: [];
            foreach ($files as $file) {
                $raw = @file_get_contents($file);
                $data = @json_decode($raw, true);
                if (!is_array($data)) continue;
                $payload = $data['payload'] ?? [];
                $items[] = [
                    'id' => $data['id'] ?? basename($file, '.json'),
                    'status' => $data['status'] ?? 'unknown',
                    'type' => $payload['type'] ?? ($data['type'] ?? null),
                    'payload' => $payload,
                    'attempts' => (int)($data['attempts'] ?? 0),
                    'created_at' => (int)($data['created_at'] ?? filemtime($file)),
                    'updated_at' => (int)($data['updated_at'] ?? filemtime($file)),
                    'error' => $data['error'] ?? null,
                    'result' => $data['result'] ?? null
                ];
            }
        }
        $status = isset($_GET['status']) ? trim((string)$_GET['status']) : '';
        if ($status !== '') {
            $items = array_values(array_filter($items, function($item) use ($status) {
                return ($item['status'] ?? '') === $status;
            }));
        }
        usort($items, function($a, $b) {
            return ($b['created_at'] ?? 0) <=> ($a['created_at'] ?? 0);
        });
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
        if ($limit <= 0) $limit = 50;
        if ($limit > 200) $limit = 200;
        
        $this->json(['items' => array_slice($items, 0, $limit)]);
    }
}
