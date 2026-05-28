<?php

namespace App\Core;

abstract class Model
{
    /**
     * @var \PDO 数据库连接实例
     */
    protected $db;

    /**
     * 构造函数，初始化数据库连接
     * @param \PDO|null $pdo 可选的 PDO 实例注入，便于测试
     */
    public function __construct(?\PDO $pdo = null)
    {
        $this->db = $pdo ?? Database::getInstance()->getConnection();
    }
}
