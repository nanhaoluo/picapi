<?php
/**
 * 用户管理功能测试
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\User;
use App\Config\Security;
use App\Core\Logger;

Logger::init();

echo "=== 用户管理功能测试 ===\n\n";

// 测试1: 密码验证（允许空密码）
echo "测试1: 密码验证（图片分类允许空密码）\n";
$result1 = Security::validatePassword('', true);
echo "空密码（允许）: " . ($result1['valid'] ? '通过' : '失败') . "\n";

$result2 = Security::validatePassword('', false);
echo "空密码（不允许）: " . ($result2['valid'] ? '通过' : '失败') . "\n";

$result3 = Security::validatePassword('short', false);
echo "短密码: " . ($result3['valid'] ? '通过' : '失败') . "\n";
if (!$result3['valid']) {
    echo "  错误: " . implode(', ', $result3['errors']) . "\n";
}

$result4 = Security::validatePassword('validpass123', false);
echo "有效密码: " . ($result4['valid'] ? '通过' : '失败') . "\n";

echo "\n";

// 测试2: 随机密码生成
echo "测试2: 随机密码生成\n";
$randomPass = Security::generateRandomPassword(8);
echo "生成的随机密码: {$randomPass}\n";
echo "长度: " . strlen($randomPass) . "\n";
$validation = Security::validatePassword($randomPass, false);
echo "密码有效性: " . ($validation['valid'] ? '有效' : '无效') . "\n";

echo "\n";

// 测试3: 创建用户（需要数据库连接）
echo "测试3: 用户创建测试\n";
try {
    $userModel = new User();
    
    // 测试创建图片分类（非账号）
    $testUsername = 'test_category_' . time();
    $testPassword = Security::generateRandomPassword(8);
    
    echo "创建测试分类: {$testUsername}\n";
    $created = $userModel->create($testUsername, $testPassword, 'user', false);
    
    if ($created) {
        echo "✓ 创建成功\n";
        
        // 验证创建的用户
        $user = $userModel->findByUsername($testUsername);
        if ($user) {
            echo "✓ 用户信息:\n";
            echo "  - ID: {$user['id']}\n";
            echo "  - 用户名: {$user['username']}\n";
            echo "  - 角色: {$user['role']}\n";
            echo "  - is_account: " . ($user['is_account'] ?? 'N/A') . "\n";
            
            // 清理测试数据
            $userModel->delete($user['id']);
            echo "✓ 测试数据已清理\n";
        } else {
            echo "✗ 无法找到创建的用户\n";
        }
    } else {
        echo "✗ 创建失败\n";
    }
    
} catch (\Throwable $e) {
    echo "✗ 测试失败: " . $e->getMessage() . "\n";
    echo "  提示: 可能需要先运行数据库迁移 (php public/migrate.php)\n";
}

echo "\n=== 测试完成 ===\n";
