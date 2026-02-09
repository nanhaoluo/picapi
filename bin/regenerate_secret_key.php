<?php
/**
 * 重新生成512位主密钥
 * 运行此脚本将生成新的主密钥并使所有现有令牌失效
 */

$keyFile = __DIR__ . '/../storage/.secret_key';
$backupFile = __DIR__ . '/../storage/.secret_key.backup.' . date('YmdHis');

// 备份旧密钥
if (file_exists($keyFile)) {
	$oldKey = @file_get_contents($keyFile);
	if ($oldKey !== false) {
		@file_put_contents($backupFile, $oldKey);
		echo "旧密钥已备份到: $backupFile\n";
		echo "旧密钥长度: " . strlen(trim($oldKey)) . " 字符\n";
	}
}

// 生成新的512位密钥（64字节 = 128个十六进制字符）
$newKey = bin2hex(random_bytes(64));
$result = @file_put_contents($keyFile, $newKey);

if ($result === false) {
	die("错误: 无法写入密钥文件\n");
}

@chmod($keyFile, 0600);

echo "成功生成新的512位主密钥\n";
echo "新密钥长度: " . strlen($newKey) . " 字符\n";
echo "密钥文件: $keyFile\n";
echo "\n警告: 所有现有的安全令牌将失效，用户需要重新登录\n";
