/**
 * PicAPI Admin - 图片管理模块
 */

'use strict';

(function() {
    if (!window.PicAPI) {
        console.error('PicAPI core not loaded');
        return;
    }

window.PicAPI.Images = {
    currentImages: [],
    selectedImages: new Set(),
    isSelectMode: false,
    isTrashMode: false,
    lastApiCall: 0,
    contextMenuData: { hash: '', username: '', type: '', isRedirect: false },
    currentPreviewId: 0,
    currentPreviewResolution: '',
    previewState: { scale: 1, pX: 0, pY: 0, isDragging: false, startX: 0, startY: 0 },
    PREVIEW_MIN_ZOOM: 0.5,
    PREVIEW_MAX_ZOOM: 10,
    BLUR_THRESHOLD: 100,
    BLUR_MAX_DIM: 200,
    // Enhance zoom/pan state
    enhanceZoom: 1,
    enhanceMinZoom: 1,
    enhanceViewOffset: { x: 0, y: 0 },
    enhanceDragging: false,
    enhanceDragStart: { x: 0, y: 0 },
    enhanceDragOffsetStart: { x: 0, y: 0 },
    currentEnhanceImage: null,

    async loadImages(page) {
        try {
            const ts = Date.now();
            this.lastApiCall = ts;
            const typeEl = document.getElementById('image-type-filter');
            const usernameEl = document.getElementById('image-user-filter');
            const type = typeEl ? typeEl.value : '';
            const username = usernameEl ? usernameEl.value : '';
            const trashQuery = this.isTrashMode ? '&trash=true' : '';
            const grid = document.getElementById('images-grid');
            const pagination = document.getElementById('images-pagination');

            if (!grid || !pagination) return;

            if (!username && !this.isTrashMode) {
                grid.innerHTML = '<div class="empty-state"><svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg><p>请选择分类</p></div>';
                pagination.innerHTML = '';
                return;
            }
            const userQuery = username ? `&username=${encodeURIComponent(username)}` : '';
            const pageSizeSel = document.getElementById('image-page-size');
            const pageSize = parseInt((pageSizeSel && pageSizeSel.value) || localStorage.getItem('imagePageSize') || '20', 10);
            localStorage.setItem('imageUser', username);
            localStorage.setItem('imageType', type);
            localStorage.setItem('imagePageSize', String(pageSize));

            // Show skeleton loading
            this._showGridSkeleton(grid, pageSize);
            
            const res = await fetch(`/api/admin/images?page=${page}&limit=${pageSize}&type=${type}${trashQuery}${userQuery}`);
            if (this.lastApiCall !== ts) return;
            const data = await res.json();
            
            grid.innerHTML = '';
            
            if (!data.images || data.images.length === 0) {
                const emptyMsg = this.isTrashMode ? '回收站为空' : '暂无图片';
                const emptyIcon = this.isTrashMode
                    ? '<svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>'
                    : '<svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>';
                grid.innerHTML = '<div class="empty-state">' + emptyIcon + '<p>' + emptyMsg + '</p></div>';
                pagination.innerHTML = '';
                return;
            }

            this.currentImages = data.images;
            window.currentImages = data.images;

            const fragment = document.createDocumentFragment();
            data.images.forEach(img => {
                const el = this._createImageItem(img);
                fragment.appendChild(el);
            });
            grid.appendChild(fragment);
            
            this.renderPagination('images-pagination', data.page, data.pages);
            this.enableSwipe();

            // Apply V2 animations
            if (PicAPI.Animations) {
                PicAPI.Animations.observeScrollFadeIn(grid);
                const items = grid.querySelectorAll('.image-item');
                for (let i = 0; i < items.length; i++) {
                    PicAPI.Animations.applyTiltEffect(items[i]);
                }
            }
        } catch (e) {
            console.error('加载图片失败:', e);
            PicAPI.UI.showToast('加载图片失败', 'error', e.message);
        }
    },

    /**
     * Show skeleton placeholders while loading
     * @private
     */
    _showGridSkeleton(grid, count) {
        const SKELETON_COUNT = Math.min(count || 20, 24);
        let html = '';
        for (let i = 0; i < SKELETON_COUNT; i++) {
            html += '<div class="image-skeleton"></div>';
        }
        grid.innerHTML = html;
    },

    /**
     * Create a single image item DOM element
     * @private
     */
    _createImageItem(img) {
        const isRedirect = (img.mime_type === 'application/x-url-redirect') || img.is_redirect;
        const hashShort = (img.hash || '').substring(0, 8);
        const div = document.createElement('div');
        div.className = 'image-item scroll-fade-item';
        div.dataset.hash = img.hash || '';
        div.dataset.username = img.username || '';
        div.dataset.type = img.type || '';
        div.dataset.isRedirect = String(!!isRedirect);

        // Context menu
        if (this.isTrashMode) {
            div.oncontextmenu = (e) => this.showTrashContextMenu(e, img.hash);
        } else {
            div.oncontextmenu = (e) => this.showContextMenu(e, img.hash, img.username, img.type, isRedirect);
        }

        // Low-res badge
        if (!isRedirect && img.is_low_res) {
            const badge = document.createElement('div');
            badge.className = 'image-badge image-badge-lowres';
            badge.textContent = '低分辨率';
            div.appendChild(badge);
        }

        // Select checkbox
        if (this.isSelectMode) {
            const chk = document.createElement('input');
            chk.type = 'checkbox';
            chk.className = 'image-select-checkbox';
            chk.checked = this.selectedImages.has(img.hash);
            chk.onclick = (e) => this.toggleImageSelection(img.hash, e);
            div.appendChild(chk);
        }

        // Content
        if (isRedirect) {
            const placeholder = document.createElement('div');
            placeholder.className = 'image-redirect-placeholder';
            placeholder.innerHTML = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg><span>301</span>';
            placeholder.onclick = () => this.openImagePreviewByHash(img.hash);
            div.appendChild(placeholder);
        } else {
            const imgEl = document.createElement('img');
            imgEl.src = '/temp/' + img.hash + '.webp';
            imgEl.loading = 'lazy';
            imgEl.onclick = () => this.openImagePreviewByHash(img.hash);
            imgEl.onerror = () => this.onThumbError(imgEl, img.hash);
            imgEl.onload = () => {
                imgEl.classList.add('loaded');
                this.onThumbLoad(imgEl, img.hash);
            };
            div.appendChild(imgEl);
        }

        // Info bar
        const infoBar = document.createElement('div');
        infoBar.className = 'image-info-bar';
        infoBar.textContent = hashShort;
        div.appendChild(infoBar);

        return div;
    },

    async refreshImages() {
        const btn = document.getElementById('refresh-btn');
        
        btn.disabled = true;
        btn.innerHTML = '<span class="btn-spinner"></span>正在刷新';
        
        try {
            const res = await fetch('/api/admin/images/refresh', { method: 'POST' });
            const text = await res.text();
            let data = {};
            try { data = JSON.parse(text); } catch (parseErr) { data = { error: text }; }
            
            if (res.ok) {
                const msg = `同步完成，清理记录 ${data.db_deleted || 0} 条，压缩 ${data.compressed_count || 0} 项，新增 ${data.created_count || 0} 条，重命名 ${data.renamed || 0} 项，移动 ${data.moved || 0} 项，删除预览 ${data.thumb_deleted_count || 0} 项`;
                PicAPI.UI.showToast(msg);
                if (data.invalids_count > 0) { this.openInvalidsModal(data.invalids); }
                this.loadImages(1);
                if (PicAPI.Stats && PicAPI.Stats.loadStats) PicAPI.Stats.loadStats();
            } else {
                PicAPI.UI.showToast(data.error || '刷新失败', 'error', data.details || text);
            }
        } catch (e) {
            PicAPI.UI.showToast('网络错误', 'error', e && (e.stack || e.message));
        } finally {
            btn.disabled = false;
            btn.innerHTML = '刷新';
        }
    },

    _filtersReady: false,

    async ensureFiltersReady() {
        if (this._filtersReady) return;

        const userSel = document.getElementById('image-user-filter');
        if (!userSel) return;

        // If select only has the default placeholder, fetch categories
        if (userSel.options.length <= 1) {
            try {
                const res = await fetch('/api/admin/users?page=1&limit=999');
                if (!res.ok) {
                    console.error('Failed to load categories:', res.status);
                    return;
                }
                const data = await res.json();
                const users = (data.users || []).filter(function(u) {
                    return u.role !== 'admin';
                });
                const savedUser = localStorage.getItem('imageUser') || '';
                userSel.innerHTML = '<option value="">选择分类</option>' +
                    users.map(function(u) {
                        const sel = u.username === savedUser ? ' selected' : '';
                        return '<option value="' + u.username + '"' + sel + '>' + u.username + '</option>';
                    }).join('');
            } catch (e) {
                console.error('ensureFiltersReady failed:', e);
                return;
            }
        }

        this.initImageControls();
        this._filtersReady = true;
    },

    initImageControls() {
        const sizeSel = document.getElementById('image-page-size');
        const savedSize = localStorage.getItem('imagePageSize');
        if (sizeSel && savedSize) sizeSel.value = savedSize;
        const typeSel = document.getElementById('image-type-filter');
        const savedType = localStorage.getItem('imageType');
        if (typeSel && savedType) typeSel.value = savedType;
        const userSel = document.getElementById('image-user-filter');
        const savedUser = localStorage.getItem('imageUser');
        if (userSel && savedUser) userSel.value = savedUser;

        // Restore view mode
        const viewMode = PicAPI.Settings.get('viewMode') || 'grid';
        const grid = document.getElementById('images-grid');
        const btn = document.getElementById('view-mode-btn');
        if (grid && btn) {
            grid.classList.remove('large-view');
            if (viewMode === 'large') {
                grid.classList.add('large-view');
                btn.innerText = '大图';
            } else {
                btn.innerText = '网格';
            }
        }
    },

    onPageSizeChange() {
        const sel = document.getElementById('image-page-size');
        if (!sel) return;
        localStorage.setItem('imagePageSize', sel.value);
        this.loadImages(1);
    },

    toggleViewMode() {
        const grid = document.getElementById('images-grid');
        const btn = document.getElementById('view-mode-btn');
        if (!grid || !btn) return;

        // Toggle: grid <-> large (masonry)
        if (grid.classList.contains('large-view')) {
            grid.classList.remove('large-view');
            btn.innerText = '网格';
            PicAPI.Settings.set('viewMode', 'grid');
        } else {
            grid.classList.add('large-view');
            btn.innerText = '大图';
            PicAPI.Settings.set('viewMode', 'large');
        }
    },

    enableSwipe() {
        const items = document.querySelectorAll('#images-grid .image-item');
        items.forEach(item => {
            let startX = 0, endX = 0;
            item.addEventListener('touchstart', e => { startX = e.changedTouches[0].clientX; });
            item.addEventListener('touchend', e => {
                endX = e.changedTouches[0].clientX;
                if (!this.isTrashMode && startX - endX > 80) {
                    const imgEl = item.querySelector('img');
                    const src = imgEl ? imgEl.getAttribute('src') : '';
                    const hashFromImg = src ? src.split('/').pop().replace('.webp','') : '';
                    const hash = item.dataset.hash || hashFromImg;
                    if (!hash) return;
                    this.softDeleteImage(hash);
                }
            });
        });
    },

    async softDeleteImage(hash) {
        if (!confirm('确定要将图片移入回收站吗？')) return;
        try {
            const res = await fetch('/api/admin/images/delete', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ hash })
            });
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('已移入回收站');
                this.loadImages(1);
                if (PicAPI.Stats && PicAPI.Stats.loadStats) PicAPI.Stats.loadStats();
            } else {
                PicAPI.UI.showToast(data.error || '删除失败', 'error');
            }
        } catch (e) {
            console.error('softDeleteImage failed:', e);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    showContextMenu(event, hash, username, type, isRedirect) {
        event.preventDefault();
        const menu = document.getElementById('imageContextMenu');

        // Find image data to get low-res info
        const imgData = this.currentImages.find(i => i.hash === hash);
        const isLowRes = imgData ? !!imgData.is_low_res : false;
        const lowResAllowed = imgData ? !!imgData.low_res_allowed : false;

        this.contextMenuData = { hash, username, type, isRedirect, isLowRes, lowResAllowed };

        // Build dynamic menu items for low-res
        const lowResItems = menu.querySelectorAll('.context-menu-lowres');
        for (let i = 0; i < lowResItems.length; i++) {
            lowResItems[i].remove();
        }

        if (isLowRes) {
            const divider = document.createElement('div');
            divider.className = 'context-menu-divider context-menu-lowres';

            const item = document.createElement('div');
            item.className = 'context-menu-item context-menu-lowres';

            if (lowResAllowed) {
                item.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg><span>取消允许展示</span>';
                item.onclick = () => { this.disallowLowRes(hash); this.closeContextMenu(); };
            } else {
                item.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg><span>允许展示</span>';
                item.onclick = () => { this.allowLowRes(hash); this.closeContextMenu(); };
            }

            // Insert before the last divider (before delete)
            const lastDivider = menu.querySelectorAll('.context-menu-divider');
            const insertBefore = lastDivider.length > 0 ? lastDivider[lastDivider.length - 1] : null;
            if (insertBefore) {
                menu.insertBefore(divider, insertBefore);
                menu.insertBefore(item, insertBefore);
            } else {
                menu.appendChild(divider);
                menu.appendChild(item);
            }
        }

        menu.style.left = event.pageX + 'px';
        menu.style.top = event.pageY + 'px';
        menu.classList.add('active');

        setTimeout(() => {
            document.addEventListener('click', () => this.closeContextMenu());
        }, 0);
    },

    showTrashContextMenu(event, hash) {
        event.preventDefault();
        const menu = document.getElementById('imageContextMenu');
        this.contextMenuData = { hash, username: '', type: '', isRedirect: false };
        
        const originalHTML = menu.innerHTML;
        menu.innerHTML = `
            <div class="context-menu-item" onclick="PicAPI.Images.restoreImage('${hash}'); PicAPI.Images.closeContextMenu();">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>
                <span>恢复</span>
            </div>
            <div class="context-menu-item context-menu-item-danger" onclick="PicAPI.Images.destroyImage('${hash}'); PicAPI.Images.closeContextMenu();">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                <span>彻底删除</span>
            </div>
        `;
        
        menu.style.left = event.pageX + 'px';
        menu.style.top = event.pageY + 'px';
        menu.classList.add('active');
        
        setTimeout(() => {
            const closeHandler = () => {
                menu.classList.remove('active');
                setTimeout(() => { menu.innerHTML = originalHTML; }, 300);
                document.removeEventListener('click', closeHandler);
            };
            document.addEventListener('click', closeHandler);
        }, 0);
    },

    closeContextMenu() {
        const menu = document.getElementById('imageContextMenu');
        menu.classList.remove('active');
        document.removeEventListener('click', () => this.closeContextMenu());
    },

    contextMenuAction(action) {
        const { hash, username, type, isRedirect } = this.contextMenuData;
        this.closeContextMenu();
        
        switch(action) {
            case 'view':
                this.openImagePreviewByHash(hash);
                break;
            case 'download':
                this.downloadImageByHash(hash);
                break;
            case 'enhance':
                this.openEnhanceModal(hash);
                break;
            case 'changeType':
                this.changeImageType(hash, type);
                break;
            case 'delete':
                this.softDeleteImage(hash);
                break;
        }
    },

    async restoreImage(hash) {
        if (!hash) {
            console.error('restoreImage: invalid hash');
            return;
        }

        try {
            const res = await fetch('/api/admin/images/restore', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ hash })
            });

            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }

            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('已恢复', 'success');
                this.loadImages(1);
                if (PicAPI.Stats && PicAPI.Stats.loadStats) PicAPI.Stats.loadStats();
            } else {
                PicAPI.UI.showToast(data.error || '恢复失败', 'error');
            }
        } catch (e) {
            console.error('restoreImage failed:', e);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    async destroyImage(hash) {
        if (!hash) {
            console.error('destroyImage: invalid hash');
            return;
        }

        if (!confirm('确定要彻底删除吗？此操作不可恢复！')) return;

        try {
            const res = await fetch('/api/admin/images/destroy', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ hash })
            });

            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }

            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('已彻底删除', 'success');
                this.loadImages(1);
                if (PicAPI.Stats && PicAPI.Stats.loadStats) PicAPI.Stats.loadStats();
            } else {
                PicAPI.UI.showToast(data.error || '删除失败', 'error');
            }
        } catch (e) {
            console.error('destroyImage failed:', e);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    toggleTrashMode() {
        this.isTrashMode = !this.isTrashMode;
        const btn = document.getElementById('trash-btn');
        if (btn) {
            btn.textContent = this.isTrashMode ? '退出回收站' : '回收站';
            btn.classList.toggle('btn-active', this.isTrashMode);
        }
        const deleteAllBtn = document.getElementById('delete-all-trash-btn');
        if (deleteAllBtn) {
            deleteAllBtn.style.display = this.isTrashMode ? '' : 'none';
        }
        this.loadImages(1);
    },

    toggleSelectMode() {
        this.isSelectMode = !this.isSelectMode;
        const btn = document.getElementById('select-btn');
        if (btn) {
            btn.textContent = this.isSelectMode ? '取消选择' : '多选';
            btn.classList.toggle('btn-active', this.isSelectMode);
        }
        const deleteSelBtn = document.getElementById('delete-selected-btn');
        if (deleteSelBtn) {
            deleteSelBtn.style.display = this.isSelectMode ? '' : 'none';
        }
        if (!this.isSelectMode) {
            this.selectedImages.clear();
        }
        this.loadImages(1);
    },

    toggleImageSelection(hash, event) {
        event.stopPropagation();
        if (this.selectedImages.has(hash)) {
            this.selectedImages.delete(hash);
        } else {
            this.selectedImages.add(hash);
        }
    },

    async batchDeleteSelected() {
        if (this.selectedImages.size === 0) {
            PicAPI.UI.showToast('请先选择图片', 'error');
            return;
        }
        if (!confirm('确定要删除选中的 ' + this.selectedImages.size + ' 张图片吗？此操作不可恢复！')) return;
        
        let successCount = 0;
        let failCount = 0;
        const hashes = Array.from(this.selectedImages);

        for (let i = 0; i < hashes.length; i++) {
            try {
                const res = await fetch('/api/admin/images/destroy', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                    },
                    body: JSON.stringify({ hash: hashes[i] })
                });
                if (!res.ok) {
                    failCount++;
                    continue;
                }
                const data = await res.json();
                if (data.success) {
                    successCount++;
                } else {
                    failCount++;
                }
            } catch (e) {
                failCount++;
            }
        }

        PicAPI.UI.showToast('删除完成：成功 ' + successCount + ' 个，失败 ' + failCount + ' 个');
        this.selectedImages.clear();
        this.isSelectMode = false;
        const btn = document.getElementById('select-btn');
        if (btn) {
            btn.textContent = '多选';
            btn.classList.remove('btn-active');
        }
        const deleteSelBtn = document.getElementById('delete-selected-btn');
        if (deleteSelBtn) {
            deleteSelBtn.style.display = 'none';
        }
        this.loadImages(1);
        if (PicAPI.Stats && PicAPI.Stats.loadStats) PicAPI.Stats.loadStats();
    },

    onThumbError(img, hash) {
        img.onerror = null;
        const item = img.closest('.image-item');
        const username = item ? item.dataset.username : '';
        const type = item ? item.dataset.type : '';
        const fallbackSrc = `/uploads/${username}/${type}/${hash}.webp`;

        // Try server-side regeneration first
        fetch('/api/admin/images/regenerate-thumb', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ hash: hash })
        })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (data && data.success) {
                    img.src = '/temp/' + hash + '.webp?t=' + Date.now();
                } else {
                    img.src = fallbackSrc;
                }
            })
            .catch(function() {
                img.src = fallbackSrc;
            });
    },

    onThumbLoad(img, hash) {
        this.detectBlur(img, hash);
        this.classifyOrientation(img);
    },

    /**
     * Detect blurry thumbnails using Laplacian variance algorithm.
     * Silently ignores errors (e.g. cross-origin canvas).
     */
    detectBlur(imgEl, hash) {
        try {
            if (!imgEl || !hash) return;

            const canvas = document.createElement('canvas');
            const ctx = canvas.getContext('2d');
            if (!ctx) return;

            const w = Math.min(imgEl.naturalWidth, this.BLUR_MAX_DIM);
            const h = Math.min(imgEl.naturalHeight, this.BLUR_MAX_DIM);
            if (w <= 2 || h <= 2) return;

            canvas.width = w;
            canvas.height = h;
            ctx.drawImage(imgEl, 0, 0, w, h);

            const imageData = ctx.getImageData(0, 0, w, h);
            const data = imageData.data;

            // Compute Laplacian variance
            const values = [];
            let mean = 0;

            for (let y = 1; y < h - 1; y++) {
                for (let x = 1; x < w - 1; x++) {
                    const idx = (y * w + x) * 4;
                    const gray = data[idx] * 0.299 + data[idx + 1] * 0.587 + data[idx + 2] * 0.114;

                    const topIdx = ((y - 1) * w + x) * 4;
                    const bottomIdx = ((y + 1) * w + x) * 4;
                    const leftIdx = (y * w + (x - 1)) * 4;
                    const rightIdx = (y * w + (x + 1)) * 4;

                    const grayTop = data[topIdx] * 0.299 + data[topIdx + 1] * 0.587 + data[topIdx + 2] * 0.114;
                    const grayBottom = data[bottomIdx] * 0.299 + data[bottomIdx + 1] * 0.587 + data[bottomIdx + 2] * 0.114;
                    const grayLeft = data[leftIdx] * 0.299 + data[leftIdx + 1] * 0.587 + data[leftIdx + 2] * 0.114;
                    const grayRight = data[rightIdx] * 0.299 + data[rightIdx + 1] * 0.587 + data[rightIdx + 2] * 0.114;

                    const laplacian = Math.abs(4 * gray - grayTop - grayBottom - grayLeft - grayRight);
                    values.push(laplacian);
                    mean += laplacian;
                }
            }

            if (values.length === 0) return;

            mean /= values.length;
            let variance = 0;
            for (let i = 0; i < values.length; i++) {
                const diff = values[i] - mean;
                variance += diff * diff;
            }
            variance /= values.length;

            if (variance < this.BLUR_THRESHOLD) {
                const item = imgEl.closest('.image-item');
                if (item && !item.querySelector('.blur-badge')) {
                    const badge = document.createElement('div');
                    badge.className = 'blur-badge';
                    badge.textContent = '模糊';
                    item.appendChild(badge);
                }
            }
        } catch (e) {
            // Silently ignore (cross-origin, security errors, etc.)
        }
    },

    /**
     * Classify thumbnail orientation for large-view waterfall layout.
     * Adds landscape/portrait/square class to .image-item.
     */
    classifyOrientation(imgEl) {
        if (!imgEl) return;

        const item = imgEl.closest('.image-item');
        if (!item) return;

        const w = imgEl.naturalWidth;
        const h = imgEl.naturalHeight;
        if (!w || !h) return;

        const ratio = w / h;

        item.classList.remove('landscape', 'portrait', 'square');
        if (ratio > 1.2) {
            item.classList.add('landscape');
        } else if (ratio < 0.8) {
            item.classList.add('portrait');
        } else {
            item.classList.add('square');
        }
    },

    openImagePreviewByHash(hash) {
        const img = this.currentImages.find(i => i.hash === hash);
        if (!img) return;
        this.openImagePreview(img);
    },

    openImagePreview(img) {
        if (!img || !img.hash) {
            console.error('openImagePreview: invalid img object');
            return;
        }

        const modal = document.getElementById('previewModal');
        const container = document.getElementById('previewContainer');
        const metaEl = document.getElementById('previewMeta');
        if (!modal || !container) return;

        // Increment preview ID to prevent stale loads
        const previewId = ++this.currentPreviewId;

        // Reset state
        this.previewState = { scale: 1, pX: 0, pY: 0, isDragging: false, startX: 0, startY: 0 };
        this.currentPreviewResolution = '';

        // Show modal with loading state
        container.classList.remove('active', 'closing');
        container.innerHTML = '<div class="preview-loading">' +
            '<div class="spinner"></div>' +
            '<span>加载中...</span>' +
            '</div>';
        if (metaEl) metaEl.textContent = '';
        modal.classList.add('active');
        // Make loading spinner visible immediately
        requestAnimationFrame(() => {
            container.classList.add('active');
        });

        const isRedirect = (img.mime_type === 'application/x-url-redirect') || img.is_redirect;
        const url = isRedirect
            ? (img.redirect_url || '')
            : `/uploads/${img.username}/${img.type}/${img.hash}.webp`;

        // Validate URL protocol
        if (url && !/^(https?:\/\/|\/)/i.test(url)) {
            container.innerHTML = '<p style="color:#fff;">无效的图片地址</p>';
            return;
        }

        if (isRedirect) {
            this._loadRedirectPreview(container, metaEl, img, url, previewId);
        } else {
            this._loadDirectPreview(container, metaEl, img, url, previewId);
        }
    },

    _loadDirectPreview(container, metaEl, img, url, previewId) {
        const imgEl = new Image();
        imgEl.className = 'preview-img';

        imgEl.onload = () => {
            if (this.currentPreviewId !== previewId) return;
            // Brief fade for smooth transition from loading to image
            container.classList.remove('active');
            container.innerHTML = '';
            container.appendChild(imgEl);
            this.currentPreviewResolution = imgEl.naturalWidth + 'x' + imgEl.naturalHeight;
            this.setupPreviewInteractions(imgEl);
            this._renderPreviewMeta(metaEl, img);
            requestAnimationFrame(() => {
                container.classList.add('active');
            });
        };

        imgEl.onerror = () => {
            if (this.currentPreviewId !== previewId) return;
            container.innerHTML = '<p style="color:rgba(255,255,255,0.7);">加载图片失败</p>';
            container.classList.add('active');
        };

        imgEl.src = url;
    },

    _loadRedirectPreview(container, metaEl, img, url, previewId) {
        if (!url) {
            container.innerHTML = '<p style="color:rgba(255,255,255,0.7);">301 跳转地址为空</p>';
            container.classList.add('active');
            return;
        }

        const imgEl = new Image();
        imgEl.className = 'preview-img';

        imgEl.onload = () => {
            if (this.currentPreviewId !== previewId) return;
            container.classList.remove('active');
            container.innerHTML = '';
            container.appendChild(imgEl);
            this.currentPreviewResolution = imgEl.naturalWidth + 'x' + imgEl.naturalHeight;
            this.setupPreviewInteractions(imgEl);
            this._renderPreviewMeta(metaEl, img);
            requestAnimationFrame(() => {
                container.classList.add('active');
            });
        };

        imgEl.onerror = () => {
            if (this.currentPreviewId !== previewId) return;
            // Fallback: show URL text + open in new window button
            const fallback = document.createElement('div');
            fallback.style.cssText = 'text-align:center;color:rgba(255,255,255,0.8);';

            const p = document.createElement('p');
            p.textContent = '无法加载 301 跳转图片';
            fallback.appendChild(p);

            const urlP = document.createElement('p');
            urlP.style.cssText = 'font-size:12px;margin-top:8px;word-break:break-all;';
            urlP.textContent = url;
            fallback.appendChild(urlP);

            const btn = document.createElement('button');
            btn.className = 'btn btn-primary';
            btn.style.marginTop = '16px';
            btn.textContent = '在新窗口打开';
            btn.onclick = () => window.open(url, '_blank');
            fallback.appendChild(btn);

            container.innerHTML = '';
            container.appendChild(fallback);
            this._renderPreviewMeta(metaEl, img);
            container.classList.add('active');
        };

        imgEl.src = url;
    },

    downloadImageByHash(hash) {
        const img = this.currentImages.find(i => i.hash === hash);
        if (!img) return;
        
        const url = `/uploads/${img.username}/${img.type}/${img.hash}.webp`;
        const a = document.createElement('a');
        a.href = url;
        a.download = `${hash}.webp`;
        a.click();
    },

    async changeImageType(hash, currentType) {
        const newType = prompt('请选择新类型 (pc / mobile):', currentType);
        if (!newType || newType === currentType) return;

        // Validate type
        const validTypes = ['pc', 'mobile'];
        if (validTypes.indexOf(newType.toLowerCase()) === -1) {
            PicAPI.UI.showToast('无效的类型，请输入 pc 或 mobile', 'error');
            return;
        }

        try {
            const res = await fetch('/api/admin/images/change-type', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ hash, type: newType.toLowerCase() })
            });
            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('分类已更改');
                this.loadImages(1);
            } else {
                PicAPI.UI.showToast(data.error || '更改失败', 'error');
            }
        } catch (e) {
            console.error('changeImageType failed:', e);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    async allowLowRes(hash) {
        if (!hash) {
            console.error('allowLowRes: invalid hash');
            return;
        }

        try {
            const res = await fetch('/api/admin/images/lowres/allow', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ hash })
            });

            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }

            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('已允许展示', 'success');
                this.loadImages(1);
            } else {
                PicAPI.UI.showToast(data.error || '操作失败', 'error');
            }
        } catch (e) {
            console.error('allowLowRes failed:', e);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    async disallowLowRes(hash) {
        if (!hash) {
            console.error('disallowLowRes: invalid hash');
            return;
        }

        try {
            const res = await fetch('/api/admin/images/lowres/disallow', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ hash })
            });

            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }

            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('已取消允许', 'success');
                this.loadImages(1);
            } else {
                PicAPI.UI.showToast(data.error || '操作失败', 'error');
            }
        } catch (e) {
            console.error('disallowLowRes failed:', e);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    renderPagination(containerId, currentPage, totalPages) {
        const container = document.getElementById(containerId);
        if (!container) return;
        
        if (totalPages <= 1) {
            container.innerHTML = '';
            return;
        }
        
        let html = '';
        
        if (currentPage > 1) {
            html += `<button class="page-item" onclick="PicAPI.Images.loadImages(${currentPage - 1})">上一页</button>`;
        }
        
        const MAX_BUTTONS = 7;
        let startPage = Math.max(1, currentPage - Math.floor(MAX_BUTTONS / 2));
        let endPage = Math.min(totalPages, startPage + MAX_BUTTONS - 1);
        
        if (endPage - startPage < MAX_BUTTONS - 1) {
            startPage = Math.max(1, endPage - MAX_BUTTONS + 1);
        }
        
        if (startPage > 1) {
            html += '<button class="page-item" onclick="PicAPI.Images.loadImages(1)">1</button>';
            if (startPage > 2) html += '<span class="page-item" style="cursor:default;">...</span>';
        }
        
        for (let i = startPage; i <= endPage; i++) {
            html += `<button class="page-item ${i === currentPage ? 'active' : ''}" onclick="PicAPI.Images.loadImages(${i})">${i}</button>`;
        }
        
        if (endPage < totalPages) {
            if (endPage < totalPages - 1) html += '<span class="page-item" style="cursor:default;">...</span>';
            html += `<button class="page-item" onclick="PicAPI.Images.loadImages(${totalPages})">${totalPages}</button>`;
        }
        
        if (currentPage < totalPages) {
            html += `<button class="page-item" onclick="PicAPI.Images.loadImages(${currentPage + 1})">下一页</button>`;
        }
        
        container.innerHTML = html;
    },

    openInvalidsModal(invalids) {
        if (!Array.isArray(invalids) || invalids.length === 0) {
            PicAPI.UI.showToast('没有无效文件', 'info');
            return;
        }

        const listEl = document.getElementById('invalids-list');
        if (!listEl) return;

        listEl.innerHTML = '';
        invalids.forEach(function(item, idx) {
            const path = typeof item === 'string' ? item : (item.path || item.file || '');
            const div = document.createElement('div');
            div.style.cssText = 'display:flex;align-items:center;gap:8px;padding:8px;border-bottom:1px solid var(--md-outline-variant);';

            const chk = document.createElement('input');
            chk.type = 'checkbox';
            chk.className = 'invalid-file-chk';
            chk.value = path;
            div.appendChild(chk);

            const nameSpan = document.createElement('span');
            nameSpan.style.cssText = 'font-size:13px;word-break:break-all;flex:1;';
            nameSpan.textContent = path;
            div.appendChild(nameSpan);

            listEl.appendChild(div);
        });

        // Reset select-all
        const selectAll = document.getElementById('invalids-select-all');
        if (selectAll) selectAll.checked = false;

        PicAPI.UI.showModal('invalidsModal');
    },

    selectAllInvalids(chk) {
        const checked = chk ? chk.checked : false;
        const boxes = document.querySelectorAll('.invalid-file-chk');
        for (let i = 0; i < boxes.length; i++) {
            boxes[i].checked = checked;
        }
    },

    async deleteSelectedInvalids() {
        const boxes = document.querySelectorAll('.invalid-file-chk:checked');
        if (boxes.length === 0) {
            PicAPI.UI.showToast('请先选择文件', 'error');
            return;
        }
        if (!confirm('确定要删除选中的 ' + boxes.length + ' 个无效文件吗？')) return;

        const paths = [];
        for (let i = 0; i < boxes.length; i++) {
            paths.push(boxes[i].value);
        }

        try {
            const res = await fetch('/api/admin/images/invalids/delete', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ paths: paths })
            });
            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('删除成功', 'success');
                PicAPI.UI.closeModal('invalidsModal');
            } else {
                PicAPI.UI.showToast(data.error || '删除失败', 'error');
            }
        } catch (e) {
            console.error('deleteSelectedInvalids failed:', e);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    async archiveSelectedInvalids() {
        const boxes = document.querySelectorAll('.invalid-file-chk:checked');
        if (boxes.length === 0) {
            PicAPI.UI.showToast('请先选择文件', 'error');
            return;
        }

        const paths = [];
        for (let i = 0; i < boxes.length; i++) {
            paths.push(boxes[i].value);
        }

        try {
            const res = await fetch('/api/admin/images/invalids/archive', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ paths: paths })
            });

            if (res.ok) {
                const blob = await res.blob();
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'invalids_archive.zip';
                a.click();
                URL.revokeObjectURL(url);
                PicAPI.UI.showToast('归档下载完成', 'success');
                PicAPI.UI.closeModal('invalidsModal');
            } else {
                const data = await res.json().catch(function() { return {}; });
                PicAPI.UI.showToast(data.error || '归档失败', 'error');
            }
        } catch (e) {
            console.error('archiveSelectedInvalids failed:', e);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    openEnhanceModal(hash) {
        if (!hash || !/^[a-f0-9]+$/i.test(hash)) {
            PicAPI.UI.showToast('无效的图片 hash', 'error');
            return;
        }

        const img = this.currentImages.find(function(i) { return i.hash === hash; });
        if (!img) {
            PicAPI.UI.showToast('未找到图片', 'error');
            return;
        }

        this._enhanceHash = hash;
        this._enhanceImg = img;

        // Reset slider
        const slider = document.getElementById('enhance-slider');
        if (slider) slider.value = 0;
        const display = document.getElementById('enhance-value-display');
        if (display) display.textContent = '0';

        PicAPI.UI.showModal('enhanceModal');

        // Load image to thumbnail canvas
        const url = '/uploads/' + img.username + '/' + img.type + '/' + img.hash + '.webp';
        const thumbCanvas = document.getElementById('enhance-thumb-canvas');
        const previewCanvas = document.getElementById('enhance-preview-canvas');

        if (!thumbCanvas || !previewCanvas) return;

        const imgEl = new Image();
        imgEl.crossOrigin = 'anonymous';

        imgEl.onload = () => {
            try {
                this.currentEnhanceImage = imgEl;

                // Draw thumbnail
                const tCtx = thumbCanvas.getContext('2d');
                const maxThumbW = thumbCanvas.parentElement?.clientWidth || 300;
                const maxThumbH = thumbCanvas.parentElement?.clientHeight || 300;
                const thumbScale = Math.min(maxThumbW / imgEl.naturalWidth, maxThumbH / imgEl.naturalHeight, 1);
                thumbCanvas.width = Math.round(imgEl.naturalWidth * thumbScale);
                thumbCanvas.height = Math.round(imgEl.naturalHeight * thumbScale);
                tCtx.drawImage(imgEl, 0, 0, thumbCanvas.width, thumbCanvas.height);

                // Setup preview canvas with zoom
                const container = previewCanvas.parentElement;
                const cw = container ? container.clientWidth : 400;
                const ch = container ? container.clientHeight : 400;
                this.enhanceMinZoom = Math.max(cw / imgEl.naturalWidth, ch / imgEl.naturalHeight);
                this.enhanceZoom = this.enhanceMinZoom;
                this.enhanceViewOffset = { x: 0, y: 0 };

                this._renderEnhancePreview(previewCanvas, imgEl, cw, ch);
                this.updateViewfinder(thumbCanvas, previewCanvas, imgEl);
                this.updateZoomDisplay();
                this.setupEnhanceInteractions(previewCanvas, thumbCanvas, imgEl);
            } catch (e) {
                console.error('Canvas draw failed:', e);
                PicAPI.UI.showToast('无法加载图片到画布', 'error');
            }
        };

        imgEl.onerror = () => {
            PicAPI.UI.showToast('加载图片失败', 'error');
        };

        imgEl.src = url;
    },

    updateEnhancePreview() {
        const slider = document.getElementById('enhance-slider');
        if (!slider) return;

        let value = parseInt(slider.value, 10);
        if (isNaN(value)) value = 0;
        value = Math.max(0, Math.min(100, value));
        slider.value = value;

        const display = document.getElementById('enhance-value-display');
        if (display) display.textContent = String(value);

        const previewCanvas = document.getElementById('enhance-preview-canvas');
        if (!previewCanvas || !this._enhanceOriginalData) return;

        try {
            const ctx = previewCanvas.getContext('2d');
            const original = this._enhanceOriginalData;
            const w = original.width;
            const h = original.height;

            if (value === 0) {
                ctx.putImageData(original, 0, 0);
                return;
            }

            // Apply unsharp mask convolution
            const strength = value / 100;
            const src = original.data;
            const output = ctx.createImageData(w, h);
            const dst = output.data;

            for (let y = 1; y < h - 1; y++) {
                for (let x = 1; x < w - 1; x++) {
                    const idx = (y * w + x) * 4;
                    for (let c = 0; c < 3; c++) {
                        const center = src[idx + c];
                        const neighbors = (
                            src[((y - 1) * w + x) * 4 + c] +
                            src[((y + 1) * w + x) * 4 + c] +
                            src[(y * w + x - 1) * 4 + c] +
                            src[(y * w + x + 1) * 4 + c]
                        ) / 4;
                        const sharpened = center + (center - neighbors) * strength * 2;
                        dst[idx + c] = Math.max(0, Math.min(255, Math.round(sharpened)));
                    }
                    dst[idx + 3] = src[idx + 3]; // alpha
                }
            }

            // Copy border pixels
            for (let x = 0; x < w; x++) {
                for (let c = 0; c < 4; c++) {
                    dst[x * 4 + c] = src[x * 4 + c];
                    dst[((h - 1) * w + x) * 4 + c] = src[((h - 1) * w + x) * 4 + c];
                }
            }
            for (let y = 0; y < h; y++) {
                for (let c = 0; c < 4; c++) {
                    dst[(y * w) * 4 + c] = src[(y * w) * 4 + c];
                    dst[(y * w + w - 1) * 4 + c] = src[(y * w + w - 1) * 4 + c];
                }
            }

            ctx.putImageData(output, 0, 0);
        } catch (e) {
            console.error('Sharpen preview failed:', e);
        }
    },

    resetEnhanceSettings() {
        const slider = document.getElementById('enhance-slider');
        if (slider) slider.value = 0;
        const display = document.getElementById('enhance-value-display');
        if (display) display.textContent = '0';
        // Reset zoom
        this.enhanceZoom = this.enhanceMinZoom;
        this.enhanceViewOffset = { x: 0, y: 0 };
        const previewCanvas = document.getElementById('enhance-preview-canvas');
        const thumbCanvas = document.getElementById('enhance-thumb-canvas');
        if (previewCanvas && this.currentEnhanceImage) {
            const container = previewCanvas.parentElement;
            const cw = container ? container.clientWidth : 400;
            const ch = container ? container.clientHeight : 400;
            this._renderEnhancePreview(previewCanvas, this.currentEnhanceImage, cw, ch);
            if (thumbCanvas) this.updateViewfinder(thumbCanvas, previewCanvas, this.currentEnhanceImage);
        }
        this.updateZoomDisplay();
    },

    /**
     * Render the enhance preview canvas at current zoom/offset
     */
    _renderEnhancePreview(canvas, imgEl, cw, ch) {
        canvas.width = cw;
        canvas.height = ch;
        const ctx = canvas.getContext('2d');
        ctx.clearRect(0, 0, cw, ch);

        const zoom = this.enhanceZoom;
        const ox = this.enhanceViewOffset.x;
        const oy = this.enhanceViewOffset.y;

        // Source region in image coordinates
        const sw = cw / zoom;
        const sh = ch / zoom;
        const sx = (imgEl.naturalWidth - sw) / 2 - ox / zoom;
        const sy = (imgEl.naturalHeight - sh) / 2 - oy / zoom;

        ctx.drawImage(imgEl, sx, sy, sw, sh, 0, 0, cw, ch);

        // Store original data for sharpen preview
        try {
            this._enhanceOriginalData = ctx.getImageData(0, 0, cw, ch);
        } catch (e) {
            // Cross-origin
        }

        // Apply current sharpen if slider > 0
        const slider = document.getElementById('enhance-slider');
        const val = slider ? parseInt(slider.value, 10) : 0;
        if (val > 0) {
            this.updateEnhancePreview();
        }
    },

    /**
     * Setup mouse drag and wheel zoom on the enhance preview canvas
     */
    setupEnhanceInteractions(previewCanvas, thumbCanvas, imgEl) {
        // Remove old listeners by replacing element (simple approach)
        const container = previewCanvas.parentElement;
        if (!container) return;

        const self = this;

        // Wheel zoom
        const onWheel = (e) => {
            e.preventDefault();
            const delta = e.deltaY > 0 ? -0.1 : 0.1;
            const newZoom = Math.max(self.enhanceMinZoom, Math.min(4, self.enhanceZoom + delta));
            if (newZoom === self.enhanceZoom) return;
            self.enhanceZoom = newZoom;
            self._clampEnhanceOffset(imgEl, container.clientWidth, container.clientHeight);
            self._renderEnhancePreview(previewCanvas, imgEl, container.clientWidth, container.clientHeight);
            self.updateViewfinder(thumbCanvas, previewCanvas, imgEl);
            self.updateZoomDisplay();
        };

        // Drag
        const onMouseDown = (e) => {
            self.enhanceDragging = true;
            self.enhanceDragStart = { x: e.clientX, y: e.clientY };
            self.enhanceDragOffsetStart = { x: self.enhanceViewOffset.x, y: self.enhanceViewOffset.y };
            previewCanvas.style.cursor = 'grabbing';
        };

        const onMouseMove = (e) => {
            if (!self.enhanceDragging) return;
            const dx = e.clientX - self.enhanceDragStart.x;
            const dy = e.clientY - self.enhanceDragStart.y;
            self.enhanceViewOffset.x = self.enhanceDragOffsetStart.x + dx;
            self.enhanceViewOffset.y = self.enhanceDragOffsetStart.y + dy;
            self._clampEnhanceOffset(imgEl, container.clientWidth, container.clientHeight);
            self._renderEnhancePreview(previewCanvas, imgEl, container.clientWidth, container.clientHeight);
            self.updateViewfinder(thumbCanvas, previewCanvas, imgEl);
        };

        const onMouseUp = () => {
            self.enhanceDragging = false;
            previewCanvas.style.cursor = 'grab';
        };

        // Store references for cleanup
        if (this._enhanceCleanup) this._enhanceCleanup();
        container.addEventListener('wheel', onWheel, { passive: false });
        previewCanvas.addEventListener('mousedown', onMouseDown);
        document.addEventListener('mousemove', onMouseMove);
        document.addEventListener('mouseup', onMouseUp);
        previewCanvas.style.cursor = 'grab';

        this._enhanceCleanup = () => {
            container.removeEventListener('wheel', onWheel);
            previewCanvas.removeEventListener('mousedown', onMouseDown);
            document.removeEventListener('mousemove', onMouseMove);
            document.removeEventListener('mouseup', onMouseUp);
        };
    },

    /**
     * Clamp enhance view offset to valid range
     */
    _clampEnhanceOffset(imgEl, cw, ch) {
        const zoom = this.enhanceZoom;
        const maxOx = Math.max(0, (imgEl.naturalWidth * zoom - cw) / 2);
        const maxOy = Math.max(0, (imgEl.naturalHeight * zoom - ch) / 2);
        this.enhanceViewOffset.x = Math.max(-maxOx, Math.min(maxOx, this.enhanceViewOffset.x));
        this.enhanceViewOffset.y = Math.max(-maxOy, Math.min(maxOy, this.enhanceViewOffset.y));
    },

    /**
     * Update the viewfinder overlay on the thumbnail canvas
     */
    updateViewfinder(thumbCanvas, previewCanvas, imgEl) {
        const vf = document.getElementById('enhanceViewfinder');
        if (!vf || !thumbCanvas || !imgEl) return;

        const zoom = this.enhanceZoom;
        const container = previewCanvas.parentElement;
        const cw = container ? container.clientWidth : 400;
        const ch = container ? container.clientHeight : 400;

        // Viewfinder size in thumbnail coordinates
        const thumbScaleX = thumbCanvas.width / imgEl.naturalWidth;
        const thumbScaleY = thumbCanvas.height / imgEl.naturalHeight;

        const vfW = (cw / zoom) * thumbScaleX;
        const vfH = (ch / zoom) * thumbScaleY;

        // Viewfinder position
        const ox = this.enhanceViewOffset.x;
        const oy = this.enhanceViewOffset.y;
        const centerX = imgEl.naturalWidth / 2 - ox / zoom;
        const centerY = imgEl.naturalHeight / 2 - oy / zoom;
        const vfLeft = (centerX - (cw / zoom) / 2) * thumbScaleX;
        const vfTop = (centerY - (ch / zoom) / 2) * thumbScaleY;

        vf.style.width = Math.round(vfW) + 'px';
        vf.style.height = Math.round(vfH) + 'px';
        vf.style.left = Math.round(Math.max(0, vfLeft)) + 'px';
        vf.style.top = Math.round(Math.max(0, vfTop)) + 'px';
        vf.style.display = 'block';
    },

    /**
     * Update zoom percentage display
     */
    updateZoomDisplay() {
        const el = document.getElementById('enhance-zoom-display');
        if (el) {
            el.textContent = Math.round(this.enhanceZoom * 100) + '%';
        }
        const dimEl = document.getElementById('enhance-dim-display');
        if (dimEl && this.currentEnhanceImage) {
            dimEl.textContent = this.currentEnhanceImage.naturalWidth + ' × ' + this.currentEnhanceImage.naturalHeight;
        }
    },

    /**
     * Reset enhance zoom to default level
     */
    resetEnhanceZoom() {
        this.enhanceZoom = this.enhanceMinZoom;
        this.enhanceViewOffset = { x: 0, y: 0 };
        const previewCanvas = document.getElementById('enhance-preview-canvas');
        const thumbCanvas = document.getElementById('enhance-thumb-canvas');
        if (previewCanvas && this.currentEnhanceImage) {
            const container = previewCanvas.parentElement;
            const cw = container ? container.clientWidth : 400;
            const ch = container ? container.clientHeight : 400;
            this._renderEnhancePreview(previewCanvas, this.currentEnhanceImage, cw, ch);
            if (thumbCanvas) this.updateViewfinder(thumbCanvas, previewCanvas, this.currentEnhanceImage);
        }
        this.updateZoomDisplay();
    },

    async applyEnhancement() {
        const slider = document.getElementById('enhance-slider');
        let value = slider ? parseInt(slider.value, 10) : 0;
        value = Math.max(0, Math.min(100, value));

        if (value === 0) {
            PicAPI.UI.showToast('锐化强度为 0，无需处理', 'info');
            return;
        }

        if (!confirm('确定要应用锐化效果吗？此操作将修改原图。')) return;

        const hash = this._enhanceHash;
        const img = this._enhanceImg;
        const imgEl = this.currentEnhanceImage;
        if (!hash || !img || !imgEl) return;

        const applyBtn = document.querySelector('#enhanceModal .btn-primary');
        const processing = document.getElementById('enhance-processing');
        try {
            // Disable button and show spinner
            if (applyBtn) {
                applyBtn.disabled = true;
                applyBtn.textContent = '上传中...';
            }
            if (processing) processing.style.display = 'flex';

            // 1. Render full-resolution sharpened image on canvas
            const fullCanvas = document.createElement('canvas');
            fullCanvas.width = imgEl.naturalWidth;
            fullCanvas.height = imgEl.naturalHeight;
            const ctx = fullCanvas.getContext('2d');
            ctx.drawImage(imgEl, 0, 0);

            const imageData = ctx.getImageData(0, 0, fullCanvas.width, fullCanvas.height);
            const sharpened = this.applySharpen(imageData, value / 100);
            ctx.putImageData(sharpened, 0, 0);

            // 2. Export as WebP blob
            const blob = await new Promise((resolve, reject) => {
                fullCanvas.toBlob((b) => {
                    if (b) resolve(b);
                    else reject(new Error('Canvas 导出失败'));
                }, 'image/webp', 0.92);
            });

            // 3. Upload via FormData
            const formData = new FormData();
            formData.append('image', blob, hash + '.webp');
            formData.append('hash', hash);
            formData.append('username', img.username || '');
            formData.append('type', img.type || '');

            const res = await fetch('/api/admin/images/replace', {
                method: 'POST',
                headers: {
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: formData
            });

            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('锐化已应用', 'success');
                PicAPI.UI.closeModal('enhanceModal');
                if (this._enhanceCleanup) this._enhanceCleanup();
                this.currentEnhanceImage = null;
                this.loadImages(1);
            } else {
                PicAPI.UI.showToast(data.error || '锐化失败', 'error');
            }
        } catch (e) {
            console.error('applyEnhancement failed:', e);
            PicAPI.UI.showToast('锐化应用失败: ' + e.message, 'error');
        } finally {
            if (applyBtn) {
                applyBtn.disabled = false;
                applyBtn.textContent = '应用';
            }
            if (processing) processing.style.display = 'none';
        }
    },

    /**
     * Apply sharpen convolution to ImageData
     * Kernel: [0, -a, 0, -a, 1+4a, -a, 0, -a, 0]
     */
    applySharpen(imageData, amount) {
        if (amount <= 0) return imageData;

        const w = imageData.width;
        const h = imageData.height;
        const src = imageData.data;
        const output = new ImageData(new Uint8ClampedArray(src), w, h);
        const dst = output.data;
        const a = amount;

        for (let y = 1; y < h - 1; y++) {
            for (let x = 1; x < w - 1; x++) {
                const idx = (y * w + x) * 4;
                for (let c = 0; c < 3; c++) {
                    const center = src[idx + c];
                    const top = src[((y - 1) * w + x) * 4 + c];
                    const bottom = src[((y + 1) * w + x) * 4 + c];
                    const left = src[(y * w + x - 1) * 4 + c];
                    const right = src[(y * w + x + 1) * 4 + c];
                    const val = center * (1 + 4 * a) - a * (top + bottom + left + right);
                    dst[idx + c] = Math.max(0, Math.min(255, Math.round(val)));
                }
                dst[idx + 3] = src[idx + 3];
            }
        }

        // Copy edge pixels
        for (let x = 0; x < w; x++) {
            for (let c = 0; c < 4; c++) {
                dst[x * 4 + c] = src[x * 4 + c];
                dst[((h - 1) * w + x) * 4 + c] = src[((h - 1) * w + x) * 4 + c];
            }
        }
        for (let y = 1; y < h - 1; y++) {
            for (let c = 0; c < 4; c++) {
                dst[(y * w) * 4 + c] = src[(y * w) * 4 + c];
                dst[(y * w + w - 1) * 4 + c] = src[(y * w + w - 1) * 4 + c];
            }
        }

        return output;
    },

    closePreview() {
        const modal = document.getElementById('previewModal');
        if (!modal || !modal.classList.contains('active')) return;

        this.currentPreviewId++;

        const container = document.getElementById('previewContainer');
        const metaEl = document.getElementById('previewMeta');

        // Keep modal visible during exit animation
        modal.classList.remove('active');
        modal.classList.add('closing');

        // Start container exit animation
        if (container) {
            container.classList.remove('active');
            container.classList.add('closing');
        }

        if (metaEl) metaEl.innerHTML = '';

        // Hide modal + cleanup after container animation
        const self = this;
        const CLEANUP_DELAY = 120;
        setTimeout(function() {
            modal.classList.remove('closing');
            if (container) {
                container.classList.remove('closing');
                const imgs = container.querySelectorAll('img');
                for (let i = 0; i < imgs.length; i++) {
                    const src = imgs[i].src || '';
                    if (src.startsWith('blob:')) {
                        URL.revokeObjectURL(src);
                    }
                    if (imgs[i]._previewCleanup) {
                        imgs[i]._previewCleanup();
                    }
                }
                container.innerHTML = '';
            }
            self.previewState = { scale: 1, pX: 0, pY: 0, isDragging: false, startX: 0, startY: 0 };
            self.currentPreviewResolution = '';
        }, CLEANUP_DELAY);
    },

    setupPreviewInteractions(el) {
        if (!el) return;

        // Mouse wheel zoom
        const onWheel = (e) => {
            e.preventDefault();
            const delta = e.deltaY > 0 ? -0.15 : 0.15;
            let newScale = this.previewState.scale + delta;
            newScale = Math.max(this.PREVIEW_MIN_ZOOM, Math.min(this.PREVIEW_MAX_ZOOM, newScale));
            this.previewState.scale = newScale;
            this.applyPreviewTransform(el);
        };

        el.addEventListener('wheel', onWheel, { passive: false });

        // Drag to pan
        const onMouseDown = (e) => {
            if (e.button !== 0) return;
            this.previewState.isDragging = true;
            this.previewState.startX = e.clientX - this.previewState.pX;
            this.previewState.startY = e.clientY - this.previewState.pY;
            el.style.cursor = 'grabbing';
            e.preventDefault();
        };

        const onMouseMove = (e) => {
            if (!this.previewState.isDragging) return;
            this.previewState.pX = e.clientX - this.previewState.startX;
            this.previewState.pY = e.clientY - this.previewState.startY;
            this.applyPreviewTransform(el);
        };

        const onMouseUp = () => {
            this.previewState.isDragging = false;
            el.style.cursor = 'grab';
        };

        el.addEventListener('mousedown', onMouseDown);
        document.addEventListener('mousemove', onMouseMove);
        document.addEventListener('mouseup', onMouseUp);

        // Store cleanup references
        el._previewCleanup = () => {
            el.removeEventListener('wheel', onWheel);
            el.removeEventListener('mousedown', onMouseDown);
            document.removeEventListener('mousemove', onMouseMove);
            document.removeEventListener('mouseup', onMouseUp);
        };
    },

    applyPreviewTransform(el) {
        if (!el) return;
        const { scale, pX, pY } = this.previewState;
        el.style.transform = `translate(${pX}px, ${pY}px) scale(${scale})`;
    },

    _renderPreviewMeta(metaEl, img) {
        if (!metaEl || !img) return;

        const filename = (img.hash || 'unknown') + '.webp';
        const category = img.username || '-';
        const type = img.type || '-';
        const resolution = this.currentPreviewResolution || '-';

        // Build multi-line meta display
        metaEl.innerHTML = '';

        // Line 1: filename
        const line1 = document.createElement('span');
        line1.textContent = filename;
        metaEl.appendChild(line1);

        // Line 2: file size (populated async)
        metaEl.appendChild(document.createElement('br'));
        const sizeSpan = document.createElement('span');
        sizeSpan.className = 'preview-meta-size';
        sizeSpan.textContent = '大小: 获取中...';
        metaEl.appendChild(sizeSpan);

        // Line 3: resolution
        metaEl.appendChild(document.createElement('br'));
        const resSpan = document.createElement('span');
        resSpan.textContent = '分辨率: ' + resolution;
        metaEl.appendChild(resSpan);

        // Line 4: category/type
        metaEl.appendChild(document.createElement('br'));
        const catSpan = document.createElement('span');
        catSpan.textContent = '分类: ' + category + '/' + type;
        metaEl.appendChild(catSpan);

        // Fetch real file size via HEAD request
        const isRedirect = (img.mime_type === 'application/x-url-redirect') || img.is_redirect;
        if (!isRedirect) {
            const url = `/uploads/${img.username}/${img.type}/${img.hash}.webp`;
            fetch(url, { method: 'HEAD' })
                .then(res => {
                    const len = res.headers.get('content-length');
                    if (len) {
                        sizeSpan.textContent = '大小: ' + PicAPI.Utils.formatBytes(parseInt(len, 10));
                    } else {
                        sizeSpan.textContent = '大小: -';
                    }
                })
                .catch(() => {
                    sizeSpan.textContent = '大小: -';
                });
        } else {
            sizeSpan.textContent = '大小: 301 跳转';
        }

        // Refresh button on new line
        metaEl.appendChild(document.createElement('br'));
        const refreshBtn = document.createElement('span');
        refreshBtn.style.cssText = 'cursor:pointer;opacity:0.7;font-size:11px;';
        refreshBtn.textContent = '🔄 刷新';
        refreshBtn.title = '刷新元数据';
        refreshBtn.onclick = (e) => this.refreshPreviewMeta(e, img);
        metaEl.appendChild(refreshBtn);
    },

    async refreshPreviewMeta(event, img) {
        if (event) event.stopPropagation();
        if (!img || !img.hash) return;

        const metaEl = document.getElementById('previewMeta');
        if (!metaEl) return;

        const isRedirect = (img.mime_type === 'application/x-url-redirect') || img.is_redirect;

        // Perform HEAD request to get real file size and sync if needed
        if (!isRedirect) {
            const url = `/uploads/${img.username}/${img.type}/${img.hash}.webp`;
            try {
                const headRes = await fetch(url, { method: 'HEAD' });
                const contentLength = headRes.headers.get('content-length');
                if (contentLength) {
                    const realSize = parseInt(contentLength, 10);
                    const dbSize = img.file_size ? parseInt(img.file_size, 10) : 0;

                    // Sync with database if sizes differ
                    if (dbSize > 0 && realSize !== dbSize) {
                        fetch('/api/admin/images/sync-size', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                            },
                            body: JSON.stringify({ hash: img.hash, size: realSize })
                        }).catch(() => { /* ignore sync errors */ });
                    }

                    // Update img object with real size for display
                    img.file_size = realSize;
                }
            } catch (e) {
                // Use database size as fallback
                console.warn('HEAD request failed:', e);
            }
        }

        // Re-render meta with updated data
        this._renderPreviewMeta(metaEl, img);
        PicAPI.UI.showToast('元数据已刷新', 'success');
    },

    /**
     * Manually regenerate thumbnail via enqueue + polling.
     * Updates button state during the process.
     */
    async regenerateThumb(hash, btnEl) {
        if (!hash || !/^[a-f0-9]+$/i.test(hash)) {
            PicAPI.UI.showToast('无效的图片 hash', 'error');
            return;
        }

        const originalText = btnEl ? btnEl.textContent : '';
        const POLL_INTERVAL = 1000;
        const MAX_POLLS = 30;

        try {
            // Step 1: Enqueue
            if (btnEl) {
                btnEl.textContent = '排队中...';
                btnEl.disabled = true;
            }

            const enqueueRes = await fetch('/api/admin/thumbs/enqueue', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ hash: hash })
            });
            const enqueueData = await enqueueRes.json();

            if (!enqueueData || !enqueueData.job_id) {
                PicAPI.UI.showToast(enqueueData?.error || '入队失败', 'error');
                this._restoreRegenerateBtn(btnEl, originalText);
                return;
            }

            const jobId = enqueueData.job_id;
            if (btnEl) btnEl.textContent = '生成中...';

            // Step 2: Poll status
            let polls = 0;
            const poll = async () => {
                if (polls >= MAX_POLLS) {
                    PicAPI.UI.showToast('缩略图生成超时', 'error');
                    this._restoreRegenerateBtn(btnEl, originalText);
                    return;
                }
                polls++;

                try {
                    // Trigger processing tick
                    await fetch('/api/admin/thumbs/tick', { method: 'POST' })
                        .catch(function() { /* ignore tick errors */ });

                    const statusRes = await fetch('/api/admin/thumbs/status?job_id=' + encodeURIComponent(jobId));
                    const statusData = await statusRes.json();
                    const status = statusData?.status || '';

                    if (status === 'done') {
                        PicAPI.UI.showToast('缩略图已重新生成', 'success');
                        this._restoreRegenerateBtn(btnEl, originalText);
                        this._refreshThumbByHash(hash);
                        return;
                    }

                    if (status === 'failed') {
                        const errMsg = statusData?.error || '生成失败';
                        PicAPI.UI.showToast(errMsg, 'error');
                        this._restoreRegenerateBtn(btnEl, originalText);
                        return;
                    }

                    // Still processing, continue polling
                    setTimeout(poll, POLL_INTERVAL);
                } catch (e) {
                    console.error('regenerateThumb poll error:', e);
                    PicAPI.UI.showToast('查询状态失败', 'error');
                    this._restoreRegenerateBtn(btnEl, originalText);
                }
            };

            await poll();
        } catch (e) {
            console.error('regenerateThumb failed:', e);
            PicAPI.UI.showToast('网络错误', 'error');
            this._restoreRegenerateBtn(btnEl, originalText);
        }
    },

    /** @private Restore regenerate button state */
    _restoreRegenerateBtn(btnEl, originalText) {
        if (!btnEl) return;
        btnEl.textContent = originalText;
        btnEl.disabled = false;
    },

    /** @private Refresh thumbnail image src with cache-busting */
    _refreshThumbByHash(hash) {
        if (!hash) return;
        const item = document.querySelector('.image-item[data-hash="' + hash + '"]');
        if (!item) return;
        const img = item.querySelector('img');
        if (img) {
            img.src = '/temp/' + hash + '.webp?t=' + Date.now();
        }
    },

    async clearTrash() {
        if (!confirm('确定要清空回收站吗？此操作不可恢复！')) return;
        try {
            const res = await fetch('/api/admin/trash/clear', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                }
            });
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('回收站已清空');
                this.loadImages(1);
                if (PicAPI.Stats && PicAPI.Stats.loadStats) PicAPI.Stats.loadStats();
            } else {
                PicAPI.UI.showToast(data.error || '清空失败', 'error');
            }
        } catch (e) {
            console.error('clearTrash failed:', e);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    }
};

// Bind preview modal close events (click backdrop / close button)
const _previewModal = document.getElementById('previewModal');
const _previewClose = document.getElementById('previewClose');
const _previewContainer = document.getElementById('previewContainer');

if (_previewModal) {
    // Click on modal backdrop (areas not covered by container)
    _previewModal.addEventListener('click', function(e) {
        if (e.target === _previewModal) {
            PicAPI.Images.closePreview();
        }
    });
}

if (_previewClose) {
    _previewClose.addEventListener('click', function() {
        PicAPI.Images.closePreview();
    });
}

if (_previewContainer) {
    // Click on container blank area (not on the image itself)
    _previewContainer.addEventListener('click', function(e) {
        if (e.target === _previewContainer) {
            PicAPI.Images.closePreview();
        }
    });
}

// ESC key to close preview
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && _previewModal && _previewModal.classList.contains('active')) {
        e.preventDefault();
        PicAPI.Images.closePreview();
    }
});

})();

// 导出到全局作用域
window.allowLowRes = (hash) => window.PicAPI.Images.allowLowRes(hash);
window.disallowLowRes = (hash) => window.PicAPI.Images.disallowLowRes(hash);
window.regenerateThumb = (hash) => {
	const btn = event?.target ?? null;
	window.PicAPI.Images.regenerateThumb(hash, btn);
};
