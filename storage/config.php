<?php
return [
    'db' => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '3306',
        'name' => getenv('DB_NAME') ?: 'imgapi',
        'user' => getenv('DB_USER') ?: 'imgapi',
        'pass' => getenv('DB_PASS') ?: 'imgapi',
    ],
    'title' => 'PicAPI',
    'memory_limit' => '256M',
    'admin_memory_limit' => '512M',

    // 站点级强制安全模式
    // 开启后所有图片请求都走 token + 流式输出，防止 CDN 缓存文件直链
    'force_secure' => false,

    // 负载均衡配置
    // enabled: 是否启用负载均衡
    // strategy: weighted-round-robin | random | ip-hash
    // nodes: 后端节点列表，url 为图片源服务器地址，weight 为权重
    'load_balancer' => [
        'enabled' => false,
        'strategy' => 'weighted-round-robin',
        'nodes' => [
            // Example:
            // ['name' => 'node-1', 'url' => 'https://img-node1.example.com', 'weight' => 3],
            // ['name' => 'node-2', 'url' => 'https://img-node2.example.com', 'weight' => 2],
        ],
    ],
];
