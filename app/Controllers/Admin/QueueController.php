<?php

namespace App\Controllers\Admin;

use App\Services\QueueInspector;

class QueueController extends BaseController
{
    /**
     * 获取队列任务列表
     * GET /api/admin/queue/tasks
     */
    public function getTasks()
    {
        $status = isset($_GET['status']) ? trim((string)$_GET['status']) : '';
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
        $queue = isset($_GET['queue']) ? trim((string)$_GET['queue']) : '';
        $queues = $queue !== '' ? [$queue] : [];

        $inspector = new QueueInspector();
        return $this->json([
            'items' => $inspector->listTasks($limit, $status !== '' ? $status : null, $queues),
            'stats' => $inspector->getStats($queues),
        ]);
    }
}
