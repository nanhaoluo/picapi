<?php

namespace App\Controllers\Admin;

use App\Core\DatabaseErrorHandler;

class MigrationController extends BaseController
{
    public function getMigrationStatus()
    {
        try {
            $migration = new \App\Core\Migration();
            $status = $migration->status();
            return $this->json(['success' => true, 'migrations' => $status]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '获取迁移状态', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function runMigrations()
    {
        try {
            $migration = new \App\Core\Migration();
            $results = $migration->repair();

            $totalChanges = count($results['created'] ?? [])
                + count($results['columns_added'] ?? [])
                + count($results['indexes_added'] ?? [])
                + count($results['data_migrated'] ?? []);

            return $this->json([
                'success' => true,
                'results' => $results,
                'summary' => [
                    'applied' => $totalChanges,
                    'skipped' => 0,
                    'failed' => count($results['errors'] ?? []),
                    'failed_names' => $results['errors'] ?? [],
                ],
            ]);
        } catch (\Throwable $e) {
            $result = DatabaseErrorHandler::handleException($e, '执行迁移', true);
            return $this->json(['error' => $result['message']], $result['statusCode']);
        }
    }

    public function rollbackMigration()
    {
        return $this->json([
            'success' => false,
            'error' => '声明式架构不支持回滚操作，请通过数据库管理工具手动处理',
        ]);
    }
}
