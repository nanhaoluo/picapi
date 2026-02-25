<?php
$profileUser = $profileUser ?? [];
$categories = $categories ?? [];
$imageCount = $imageCount ?? 0;
$username = htmlspecialchars($profileUser['username'] ?? '');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $username ?> - PicAPI</title>
    <style nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
        :root {
            --primary: #6750A4;
            --bg-gradient-1: #EADDFF;
            --bg-gradient-2: #F3EDF7;
            --surface: rgba(255,255,255,0.85);
            --text: #1C1B1F;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: linear-gradient(135deg, var(--bg-gradient-1), var(--bg-gradient-2));
            min-height: 100vh;
            color: var(--text);
            padding: 40px 20px;
        }
        .container { max-width: 800px; margin: 0 auto; }
        .profile-header {
            background: var(--surface);
            backdrop-filter: blur(20px);
            border-radius: 28px;
            padding: 40px;
            text-align: center;
            box-shadow: 0 8px 32px rgba(31,38,135,0.1);
            margin-bottom: 24px;
        }
        .avatar {
            width: 80px; height: 80px;
            background: var(--primary);
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 36px;
            font-weight: 500;
            margin-bottom: 16px;
        }
        .profile-header h1 { font-size: 28px; font-weight: 500; margin-bottom: 8px; }
        .stat { font-size: 14px; color: #49454F; }
        .categories-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
            gap: 16px;
        }
        .cat-card {
            background: var(--surface);
            backdrop-filter: blur(20px);
            border-radius: 16px;
            padding: 24px;
            box-shadow: 0 4px 16px rgba(31,38,135,0.08);
            transition: transform 0.2s, box-shadow 0.2s;
            text-decoration: none;
            color: var(--text);
            display: block;
        }
        .cat-card:hover { transform: translateY(-4px); box-shadow: 0 8px 24px rgba(31,38,135,0.15); }
        .cat-card h3 { font-size: 18px; font-weight: 500; margin-bottom: 8px; }
        .cat-card .desc { font-size: 13px; color: #49454F; margin-bottom: 12px; }
        .cat-card .count { font-size: 12px; color: var(--primary); }
        .empty { text-align: center; padding: 60px; color: #79747E; }
        .back-link { display: inline-block; margin-bottom: 20px; color: var(--primary); text-decoration: none; font-size: 14px; }
    </style>
</head>
<body>
    <div class="container">
        <a href="/" class="back-link">&larr; 返回首页</a>
        <div class="profile-header">
            <div class="avatar"><?= mb_strtoupper(mb_substr($username, 0, 1)) ?></div>
            <h1><?= $username ?></h1>
            <div class="stat"><?= (int)$imageCount ?> 张图片 · <?= count($categories) ?> 个分类</div>
        </div>

        <?php if (empty($categories)): ?>
            <div class="empty">暂无公开分类</div>
        <?php else: ?>
            <div class="categories-grid">
                <?php foreach ($categories as $cat): ?>
                    <a class="cat-card" href="/u/<?= htmlspecialchars($profileUser['username']) ?>/<?= htmlspecialchars($cat['slug']) ?>/list">
                        <h3><?= htmlspecialchars($cat['name']) ?></h3>
                        <?php if (!empty($cat['description'])): ?>
                            <div class="desc"><?= htmlspecialchars($cat['description']) ?></div>
                        <?php endif; ?>
                        <div class="count"><?= (int)($cat['image_count'] ?? 0) ?> 张图片</div>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>
