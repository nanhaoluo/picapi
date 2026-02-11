<?php
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => '3306',
        'name' => 'imgapi',
        'user' => 'imgapi',
        'pass' => 'imgapi',
    ],
    'title' => 'PicAPI',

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
