<?php

namespace App\Core;

use PDO;

/**
 * 数据库迁移类
 * 用于管理数据库结构变更
 */
class Migration
{
    private $db;
    
    public function __construct()
    {
        $this->db = Database::getInstance()->getConnection();
    }
    
    /**
     * 添加is_account字段到users表
     */
    public function addIsAccountField()
    {
        try {
            // 检查字段是否已存在
            $stmt = $this->db->query("SHOW COLUMNS FROM users LIKE 'is_account'");
            if ($stmt->rowCount() > 0) {
                Logger::info('is_account字段已存在，跳过迁移');
                return true;
            }
            
            // 添加字段
            $sql = "ALTER TABLE users ADD COLUMN is_account TINYINT(1) DEFAULT 1 COMMENT '是否为账号(1=账号,0=仅分类)' AFTER role";
            $this->db->exec($sql);
            
            Logger::info('成功添加is_account字段到users表');
            return true;
        } catch (\PDOException $e) {
            Logger::error('添加is_account字段失败: ' . $e->getMessage());
            return false;
        }
    }
    
    /**
     * 运行所有迁移
     */
    public function runAll()
    {
        $results = [];
        
        $results['is_account'] = $this->addIsAccountField();
        
        return $results;
    }
}
