<?php
$profileUser = $profileUser ?? [];
$category = $category ?? [];
$images = $images ?? [];
$total = $total ?? 0;
$pages = $pages ?? 1;
$page = $page ?? 1;
$username = htmlspecialchars($profileUser['username'] ?? '');
$catName = htmlspecialchars($category['name'] ?? '');
$catSlug = htmlspecialchars($category['slug'] ?? '');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $catName ?> - <?= $username ?> - PicAPI</title>
    <style nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
        :root { --primary: #6750A4; --bg1: #EADDFF; --bg2: #F3EDF7; --surface: rgba(255,255,255,0.85); --text: #1C1B1F; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: linear-gradient(135deg, var(--bg1), var(--bg2)); min-height: 100vh; color: var(--text); padding: 40px 20px; }
        .container { max-width: 1000px; margin: 0 auto; }
        .header { background: var(--surface); backdrop-filter: blur(20px); border-radius: 28px; padding: 32px; box-shadow: 0 8px 32px rgba(31,38,135,0.1); margin-bottom: 24px; }
        .header h1 { font-size: 24px; font-weight: 500; margin-bottom: 4px; }
        .header .meta { font-size: 13px; color: #49454F; }
        .back-link { display: inline-block; margin-bottom: 20px; color: var(--primary); text-decoration: none; font-size: 14px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 12px; }
        .img-card { background: var(--surface); border-radius: 12px; overflow: hidden; box-shadow: 0 2px 8px rgba(0,0,0,0.06); transition: transform 0.2s; }
        .img-card:hover { transform: translateY(-2px); }
        .img-card img { width: 100%; aspect-ratio: 4/3; object-fit: cover; display: block; }
        .img-card .info { padding: 8px 12px; font-size: 12px; color: #49454F; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .pagination { margin-top: 24px; text-align: center; }
        .pagination a, .pagination span { display: inline-block; padding: 8px 14px; margin: 0 4px; border-radius: 8px; text-decoration: none; font-size: 14px; }
        .pagination a { background: var(--surface); color: var(--primary); }
        .pagination a:hover { background: var(--primary); color: #fff; }
        .pagination .current { background: var(--primary); color: #fff; }
        .empty { text-align: center; padding: 60px; color: #79747E; }
        .random-link { display: inline-block; margin-left: 12px; font-size: 13px; color: var(--primary); text-decoration: none; background: #F3EDF7; padding: 4px 12px; border-radius: 8px; }
    </style>
</head>
<body>
    <div class="container">
        <a href="/u/<?= $username ?>" class="back-link">&larr; 返回 <?= $username ?> 主页</a>
        <div class="header">
            <h1><?= $catName ?>
                <a class="random-link" href="/u/<?= $username ?>/<?= $catSlug ?>">随机一张</a>
            </h1>
            <div class="meta"><?= $total ?> 张图片<?php if (!empty($category['description'])): ?> · <?= htmlspecialchars($category['description']) ?><?php endif; ?></div>
        </div>

        <?php if (empty($images)): ?>
            <div class="empty">暂无图片</div>
        <?php else: ?>
            <div class="grid">
                <?php foreach ($images as $img):
                    $imgPath = '/uploads/' . $username . '/' . $img['type'] . '/' . $img['hash'] . '.webp';
                    $thumbPath = '/temp/' . $img['hash'] . '.webp';
                ?>
                    <a class="img-card" href="/i/<?= htmlspecialchars($img['hash']) ?>" target="_blank">
                        <img src="<?= htmlspecialchars($thumbPath) ?>" data-fallback-src="<?= htmlspecialchars($imgPath) ?>" alt="" loading="lazy">
                        <div class="info"><?= htmlspecialchars($img['type']) ?> · <?= date('Y-m-d', strtotime($img['created_at'])) ?></div>
                    </a>
                <?php endforeach; ?>
            </div>

            <?php if ($pages > 1): ?>
                <div class="pagination">
                    <?php if ($page > 1): ?><a href="?page=<?= $page - 1 ?>">&laquo; 上一页</a><?php endif; ?>
                    <?php for ($i = max(1, $page - 2); $i <= min($pages, $page + 2); $i++): ?>
                        <?php if ($i === $page): ?><span class="current"><?= $i ?></span>
                        <?php else: ?><a href="?page=<?= $i ?>"><?= $i ?></a><?php endif; ?>
                    <?php endfor; ?>
                    <?php if ($page < $pages): ?><a href="?page=<?= $page + 1 ?>">下一页 &raquo;</a><?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <script nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
        document.querySelectorAll('img[data-fallback-src]').forEach(function(img) {
            img.addEventListener('error', function() {
                const fallback = img.dataset.fallbackSrc;
                if (fallback && img.src !== fallback) {
                    img.removeAttribute('data-fallback-src');
                    img.src = fallback;
                }
            }, { once: true });
        });
    </script>
</body>
</html>
