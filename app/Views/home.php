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
            background: #f0edf5;
            aspect-ratio: 3 / 2;
            display: flex; align-items: center; justify-content: center;
        }
        .card-image-container img {
            max-width: 100%; max-height: 100%; object-fit: contain;
            display: none; position: relative; z-index: 1;
        }
        .card-image-container img[src] { display: block; }
        .card-image-container .img-bg {
            position: absolute; inset: 0;
            background-size: cover; background-position: center;
            filter: blur(20px) saturate(1.2); opacity: 0.4;
            transform: scale(1.2);
        }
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
        .loading { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 8px; background: rgba(255,255,255,0.85); backdrop-filter: blur(4px); font-size: 12px; color: var(--md-secondary); }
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
            <?php
                $adaptiveOn = !isset($u['adaptive_enabled']) || (int)$u['adaptive_enabled'] === 1;
                $uname = htmlspecialchars($u['username']);
                $previewUrl = $previewUrls[$u['username']] ?? '';
            ?>
            <div class="card">
                <span class="tag"><?= $adaptiveOn ? '自适应' : '不区分' ?></span>
                <h2><?= $uname ?></h2>
                <div class="card-image-container" data-username="<?= $uname ?>" data-preview="<?= htmlspecialchars($previewUrl) ?>">
                    <div class="img-bg"></div>
                    <img alt="<?= $uname ?>">
                    <div class="loading"><div class="spinner"></div><span>加载中</span></div>
                </div>
                <div class="api-block">
                    <a target="_blank" href="/?api=<?= $uname ?>"><strong>JSON</strong> /?api=<?= $uname ?></a>
                    <a target="_blank" href="/<?= $uname ?>"><strong>GET</strong> /<?= $uname ?></a>
                </div>
            </div>
            <?php endforeach; ?>
            <?php endif; ?>
            </div>
            <button class="nav-btn next" id="navNext">›</button>
        </div>
    </div>
    <script nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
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
            const overflow = track.scrollWidth > track.clientWidth + 1;
            if (prevBtn) prevBtn.style.display = overflow ? 'flex' : 'none';
            if (nextBtn) nextBtn.style.display = overflow ? 'flex' : 'none';
            track.style.justifyContent = overflow ? 'flex-start' : 'center';
        }
        updateCarousel();
        let resizeFrame = 0;
        window.addEventListener('resize', function() {
            if (resizeFrame) return;
            resizeFrame = requestAnimationFrame(function() {
                resizeFrame = 0;
                updateCarousel();
            });
        });
        prevBtn?.addEventListener('click', () => {
            const w = parseInt(getComputedStyle(document.documentElement).getPropertyValue('--card-width')) || 380;
            track.scrollBy({ left: -(w + 16), behavior: 'smooth' });
        });
        nextBtn?.addEventListener('click', () => {
            const w = parseInt(getComputedStyle(document.documentElement).getPropertyValue('--card-width')) || 380;
            track.scrollBy({ left: w + 16, behavior: 'smooth' });
        });
        const RETRY_DELAY = 800;
        const MAX_RETRIES = 2;
        const CLICK_DEBOUNCE = 600;
        const lastClickMap = {};
        const emptyPlaceholder = '<div style="display:flex;flex-direction:column;align-items:center;justify-content:center;height:100%;color:var(--md-outline);"><svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg><span style="margin-top:8px;font-size:12px;">暂无图片</span></div>';

        /**
         * 通过 fetch 加载图片，429 时自动重试
         * @param {string} url
         * @param {number} retries
         * @returns {Promise<{ok:boolean, status:number, blob:Blob|null}>}
         */
        function fetchImage(url, retries) {
            if (typeof retries === 'undefined') retries = 0;
            return fetch(url, { redirect: 'follow' }).then(function(res) {
                if (res.status === 429 && retries < MAX_RETRIES) {
                    return new Promise(function(resolve) {
                        setTimeout(function() {
                            resolve(fetchImage(url, retries + 1));
                        }, RETRY_DELAY);
                    });
                }
                if (!res.ok) {
                    return { ok: false, status: res.status, blob: null };
                }
                return res.blob().then(function(b) {
                    return { ok: true, status: res.status, blob: b };
                });
            }).catch(function(err) {
                console.error('fetchImage failed:', err);
                return { ok: false, status: 0, blob: null };
            });
        }

        /**
         * 将 blob 设置到 img 元素，处理加载/错误
         */
        function clearObjectUrl(container) {
            const oldUrl = container.dataset.objectUrl;
            if (oldUrl) {
                URL.revokeObjectURL(oldUrl);
                delete container.dataset.objectUrl;
            }
        }

        function showEmpty(container, overlay) {
            clearObjectUrl(container);
            if (overlay) overlay.style.display = 'none';
            container.innerHTML = emptyPlaceholder;
        }

        function applyBlob(img, container, blob, overlay) {
            if (!img || !blob) return;
            const objUrl = URL.createObjectURL(blob);
            const probe = new Image();
            probe.onload = function() {
                clearObjectUrl(container);
                container.dataset.objectUrl = objUrl;
                img.src = objUrl;
                const bg = container.querySelector('.img-bg');
                if (bg) {
                    bg.style.backgroundImage = 'url(' + objUrl + ')';
                }
                if (overlay) overlay.style.display = 'none';
            };
            probe.onerror = function() {
                URL.revokeObjectURL(objUrl);
                if (overlay) overlay.style.display = 'none';
            };
            probe.src = objUrl;
        }

        /**
         * 点击刷新预览（走内部通道）
         */
        function refreshPreview(username, container) {
            const now = Date.now();
            if ((lastClickMap[username] || 0) + CLICK_DEBOUNCE > now) return;
            lastClickMap[username] = now;
            const img = container.querySelector('img');
            const overlay = container.querySelector('.loading');
            if (!img || !overlay) return;
            overlay.style.display = 'flex';
            const baseUrl = container.dataset.preview || '';
            if (!baseUrl) {
                overlay.style.display = 'none';
                return;
            }
            // 追加随机参数避免缓存
            const sep = baseUrl.indexOf('?') !== -1 ? '&' : '?';
            const url = baseUrl + sep + '_r=' + now;
            fetchImage(url, 0).then(function(result) {
                if (!result.ok || !result.blob) {
                    overlay.style.display = 'none';
                    return;
                }
                applyBlob(img, container, result.blob, overlay);
            });
        }

        const previewQueue = [];
        let activePreviewLoads = 0;
        const MAX_PREVIEW_CONCURRENCY = 4;

        function finishPreviewLoad(container) {
            delete container.dataset.loading;
            activePreviewLoads--;
            drainPreviewQueue();
        }

        function loadPreview(container) {
            if (container.dataset.loaded === '1' || container.dataset.loading === '1') {
                finishPreviewLoad(container);
                return;
            }
            container.dataset.loading = '1';
            const img = container.querySelector('img');
            const overlay = container.querySelector('.loading');
            if (!img) {
                finishPreviewLoad(container);
                return;
            }
            const baseUrl = container.dataset.preview || '';
            if (!baseUrl) {
                showEmpty(container, overlay);
                finishPreviewLoad(container);
                return;
            }
            fetchImage(baseUrl, 0).then(function(result) {
                if (!result.ok || !result.blob) {
                    showEmpty(container, overlay);
                    return;
                }
                container.dataset.loaded = '1';
                applyBlob(img, container, result.blob, overlay);
            }).finally(function() {
                finishPreviewLoad(container);
            });
        }

        function drainPreviewQueue() {
            while (activePreviewLoads < MAX_PREVIEW_CONCURRENCY && previewQueue.length > 0) {
                activePreviewLoads++;
                loadPreview(previewQueue.shift());
            }
        }

        function enqueuePreview(container) {
            if (container.dataset.queued === '1' || container.dataset.loaded === '1') return;
            container.dataset.queued = '1';
            previewQueue.push(container);
            drainPreviewQueue();
        }

        const previewContainers = document.querySelectorAll('.card-image-container');
        if ('IntersectionObserver' in window) {
            const observer = new IntersectionObserver(function(entries) {
                entries.forEach(function(entry) {
                    if (!entry.isIntersecting) return;
                    observer.unobserve(entry.target);
                    enqueuePreview(entry.target);
                });
            }, { rootMargin: '160px' });

            previewContainers.forEach(function(container) {
                observer.observe(container);
            });
        } else {
            previewContainers.forEach(enqueuePreview);
        }

        // 点击刷新预览（事件委托，替代 inline onclick）
        document.addEventListener('click', function(e) {
            const container = e.target.closest('.card-image-container');
            if (!container) return;
            const username = container.dataset.username;
            if (username) refreshPreview(username, container);
        });
    </script>
</body>
</html>
