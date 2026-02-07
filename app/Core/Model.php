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
     */
    public function __construct()
    {
        $this->db = Database::getInstance()->getConnection();
    }
}
