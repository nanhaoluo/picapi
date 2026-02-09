<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $title ?? 'PicAPI' ?></title>
    <style>
        :root {
            --md-primary: #6750A4;
            --md-on-primary: #FFFFFF;
            --md-primary-container: #EADDFF;
            --md-secondary: #625B71;
            --md-surface: #FFFBFE;
            --md-surface-variant: #E7E0EC;
            --md-outline: #79747E;
            --md-shadow: 0 1px 3px 1px rgba(0,0,0,0.15), 0 1px 2px rgba(0,0,0,0.3);
            --md-shadow-2: 0 2px 6px 2px rgba(0,0,0,0.15), 0 1px 2px rgba(0,0,0,0.3);
            --card-bg: rgba(255, 255, 255, 0.72);
            --card-width: 380px;
            --card-ratio: 0.66;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        html, body { overflow-x: hidden; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background: linear-gradient(135deg, hsl(270, 60%, 92%), hsl(210, 60%, 92%));
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        .container { width: 100%; max-width: 1400px; margin: 32px auto; padding: 0 16px; }
        .header { text-align: center; margin-bottom: 32px; }
        .header h1 { font-size: 2rem; font-weight: 500; color: var(--md-primary); letter-spacing: -0.5px; }
        .carousel { position: relative; width: 100%; display: flex; justify-content: center; padding: 16px 0; }
        .track { 
            display: flex; gap: 16px; align-items: stretch; justify-content: center; 
            overflow-x: auto; scroll-behavior: smooth; -webkit-overflow-scrolling: touch; 
            scroll-snap-type: x mandatory; padding: 8px 4px 24px; scrollbar-width: none;
        }
        .track::-webkit-scrollbar { display: none; }
        .nav-btn { 
            position: absolute; top: 50%; transform: translateY(-50%); 
            width: 40px; height: 40px; border: none; border-radius: 50%; 
            background: var(--md-surface); color: var(--md-primary); 
            box-shadow: var(--md-shadow); cursor: pointer; 
            display: flex; align-items: center; justify-content: center; 
            z-index: 2; font-size: 20px; transition: all 0.2s;
        }
        .nav-btn:hover { background: var(--md-primary-container); }
        .nav-btn:active { transform: translateY(-50%) scale(0.95); }
        .nav-btn.prev { left: 4px; }
        .nav-btn.next { right: 4px; }
        .card {
            scroll-snap-align: center;
            background: var(--card-bg);
            backdrop-filter: blur(20px); -webkit-backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.5);
            border-radius: 16px; padding: 16px;
            box-shadow: var(--md-shadow);
            transition: all 0.2s cubic-bezier(0.2, 0, 0, 1);
            display: flex; flex-direction: column; align-items: center;
            width: var(--card-width); flex: 0 0 var(--card-width);
        }
        .card:hover { box-shadow: var(--md-shadow-2); transform: translateY(-2px); }
        .card h2 { font-size: 1.1rem; font-weight: 500; margin-bottom: 12px; color: var(--md-primary); }
        .tag {
            display: inline-block; padding: 4px 12px; border-radius: 8px;
            font-size: 11px; font-weight: 500; margin-bottom: 8px;
            background: var(--md-primary-container); color: var(--md-primary);
        }
        .card-image-container {
            width: 100%; border-radius: 12px; overflow: hidden;
            position: relative; cursor: pointer;
            background: var(--md-surface-variant); transition: all 0.2s;
        }
        .card-image-container img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .api-block {
            width: 100%; margin-top: 12px;
            background: var(--md-surface-variant);
            padding: 12px; border-radius: 12px;
            font-family: "SF Mono", "Menlo", monospace;
            font-size: 11px; color: var(--md-secondary); word-break: break-all;
        }
        .api-block a { color: var(--md-secondary); text-decoration: none; display: block; margin-bottom: 8px; line-height: 1.5; }
        .api-block a:last-child { margin-bottom: 0; }
        .api-block a:hover { color: var(--md-primary); }
        .api-block strong { color: var(--md-primary); font-weight: 500; }
        .spinner { width: 20px; height: 20px; border: 2px solid var(--md-surface-variant); border-top-color: var(--md-primary); border-radius: 50%; animation: spin 0.8s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }
        .empty-placeholder { display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 48px 20px; color: var(--md-outline); text-align: center; }
        .empty-placeholder svg { width: 48px; height: 48px; margin-bottom: 12px; opacity: 0.5; }
        .loading { position: absolute; inset: 0; display: none; align-items: center; justify-content: center; gap: 8px; background: rgba(255,255,255,0.85); backdrop-filter: blur(4px); font-size: 12px; color: var(--md-secondary); }
        @media (max-width: 480px) {
            .track { gap: 12px; padding: 4px 8px 20px; }
            .container { margin: 24px auto; }
            .header { margin-bottom: 20px; }
            .header h1 { font-size: 1.5rem; }
            .nav-btn { width: 36px; height: 36px; font-size: 18px; }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1><?= htmlspecialchars($title ?? '图片 API') ?></h1>
        </div>
        <div class="carousel" id="api-carousel">
            <button class="nav-btn prev" id="navPrev">‹</button>
            <div class="track" id="api-grid">
            <?php if (empty($users)): ?>
            <div class="empty-placeholder">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                <p>暂无分类</p>
            </div>
            <?php else: ?>
            <?php foreach (($users ?? []) as $u): ?>
            <?php $adaptiveOn = !isset($u['adaptive_enabled']) || (int)$u['adaptive_enabled'] === 1; ?>
            <div class="card">
                <span class="tag"><?= $adaptiveOn ? '自适应' : '不区分' ?></span>
                <h2><?= htmlspecialchars($u['username']) ?></h2>
                <div class="card-image-container" onclick="refreshPreview('<?= htmlspecialchars($u['username']) ?>', this)" data-ratio="0.66" style="height:calc(var(--card-width) * var(--card-ratio));">
                    <img src="/<?= htmlspecialchars($u['username']) ?>" alt="<?= htmlspecialchars($u['username']) ?>">
                    <div class="loading"><div class="spinner"></div><span>加载中</span></div>
                </div>
                <div class="api-block">
                    <a target="_blank" href="/?api=<?= htmlspecialchars($u['username']) ?>"><strong>JSON</strong> /?api=<?= htmlspecialchars($u['username']) ?></a>
                    <a target="_blank" href="/<?= htmlspecialchars($u['username']) ?>"><strong>GET</strong> /<?= htmlspecialchars($u['username']) ?></a>
                </div>
            </div>
            <?php endforeach; ?>
            <?php endif; ?>
            </div>
            <button class="nav-btn next" id="navNext">›</button>
        </div>
    </div>
    <script>
        const track = document.getElementById('api-grid');
        const carousel = document.getElementById('api-carousel');
        const prevBtn = document.getElementById('navPrev');
        const nextBtn = document.getElementById('navNext');
        function updateCarousel() {
            if (!track || !carousel) return;
            const cards = track.querySelectorAll('.card');
            const containerWidth = carousel.clientWidth;
            const gap = 16;
            let maxW = Math.min(400, Math.floor(window.innerWidth * 0.9));
            let minW = 260;
            let visible = Math.max(1, Math.min(4, Math.floor(containerWidth / (maxW + gap))));
            if (cards.length < visible) visible = Math.max(1, cards.length);
            const cardW = Math.max(minW, Math.min(maxW, Math.floor((containerWidth - gap * (visible - 1)) / visible)));
            document.documentElement.style.setProperty('--card-width', cardW + 'px');
            const ratio = window.innerWidth <= 480 ? 0.72 : 0.66;
            document.documentElement.style.setProperty('--card-ratio', String(ratio));
            const overflow = track.scrollWidth > track.clientWidth + 1;
            if (prevBtn) prevBtn.style.display = overflow ? 'flex' : 'none';
            if (nextBtn) nextBtn.style.display = overflow ? 'flex' : 'none';
            track.style.justifyContent = overflow ? 'flex-start' : 'center';
            track.querySelectorAll('.card-image-container').forEach(box => {
                const r = parseFloat(box.dataset.ratio || '0.66');
                box.style.height = Math.round(cardW * r) + 'px';
            });
        }
        updateCarousel();
        window.addEventListener('resize', updateCarousel);
        prevBtn?.addEventListener('click', () => {
            const w = parseInt(getComputedStyle(document.documentElement).getPropertyValue('--card-width')) || 380;
            track.scrollBy({ left: -(w + 16), behavior: 'smooth' });
        });
        nextBtn?.addEventListener('click', () => {
            const w = parseInt(getComputedStyle(document.documentElement).getPropertyValue('--card-width')) || 380;
            track.scrollBy({ left: w + 16, behavior: 'smooth' });
        });
        const RETRY_DELAY = 1200;
        const MAX_RETRIES = 3;
        const lastClickMap = {};

        // 用 fetch 预检，避免 img 直接加载非图片响应
        function loadImageSafe(url, retries) {
            if (typeof retries === 'undefined') retries = 0;
            return fetch(url, { redirect: 'follow' }).then(function(res) {
                if (res.status === 429) {
                    if (retries < MAX_RETRIES) {
                        return new Promise(function(resolve) {
                            setTimeout(function() {
                                resolve(loadImageSafe(url, retries + 1));
                            }, RETRY_DELAY);
                        });
                    }
                    return { ok: false, status: 429, blob: null };
                }
                if (!res.ok) {
                    return { ok: false, status: res.status, blob: null };
                }
                return res.blob().then(function(b) {
                    return { ok: true, status: res.status, blob: b };
                });
            }).catch(function(err) {
                console.error('loadImageSafe failed:', err);
                return { ok: false, status: 0, blob: null };
            });
        }

        function refreshPreview(username, container) {
            const now = Date.now();
            if ((lastClickMap[username] || 0) + 800 > now) return;
            lastClickMap[username] = now;
            const img = container.querySelector('img');
            const overlay = container.querySelector('.loading');
            if (!img || !overlay) return;
            overlay.style.display = 'flex';
            const url = '/' + username + '?t=' + now;
            loadImageSafe(url, 0).then(function(result) {
                if (!result.ok || !result.blob) {
                    overlay.style.display = 'none';
                    return;
                }
                const objUrl = URL.createObjectURL(result.blob);
                const n = new Image();
                n.onload = function() {
                    img.src = objUrl;
                    overlay.style.display = 'none';
                    const w = container.clientWidth;
                    const raw = n.naturalHeight / n.naturalWidth || 0.66;
                    const r = Math.max(0.5, Math.min(0.85, raw));
                    container.dataset.ratio = String(r);
                    container.style.height = Math.round(w * r) + 'px';
                };
                n.onerror = function() {
                    URL.revokeObjectURL(objUrl);
                    overlay.style.display = 'none';
                };
                n.src = objUrl;
            });
        }

        // 初始加载：错开请求，429 时自动重试而非显示暂无图片
        const STAGGER_DELAY = 150;
        const emptyPlaceholder = '<div style="display:flex;flex-direction:column;align-items:center;justify-content:center;height:100%;color:var(--md-outline);"><svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg><span style="margin-top:8px;font-size:12px;">暂无图片</span></div>';

        document.querySelectorAll('.card-image-container').forEach(function(container, index) {
            const img = container.querySelector('img');
            if (!img) return;
            const originalSrc = img.getAttribute('src');
            if (!originalSrc) return;
            // 先清空 src 防止并发请求
            img.removeAttribute('src');
            setTimeout(function() {
                loadImageSafe(originalSrc + '?t=' + Date.now(), 0).then(function(result) {
                    if (!result.ok || !result.blob) {
                        // 只有非 429 才显示暂无图片（429 已重试过）
                        if (result.status !== 429) {
                            container.innerHTML = emptyPlaceholder;
                        }
                        return;
                    }
                    const objUrl = URL.createObjectURL(result.blob);
                    img.onload = function() {
                        // 成功加载后不再需要 revokeObjectURL，img 持有引用
                    };
                    img.onerror = function() {
                        URL.revokeObjectURL(objUrl);
                        container.innerHTML = emptyPlaceholder;
                    };
                    img.src = objUrl;
                });
            }, index * STAGGER_DELAY);
        });
    </script>
</body>
</html>
