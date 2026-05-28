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
    currentImagesByHash: new Map(),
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

    // Intersection Observer for lazy loading
    imageObserver: null,
    _swipeBound: false,
    _blurQueue: [],
    _blurQueueRunning: false,
    _blurCanvas: null,
    _thumbRegenQueue: [],
    _thumbRegenActive: 0,
    _thumbRegenLimit: 2,

    // Reset view state (called when leaving view)
    reset() {
        const grid = document.getElementById('images-grid');
        if (grid) grid.innerHTML = '';
        this.currentImages = [];
        this.currentImagesByHash = new Map();
        this.resetSelection();
    },

    // Reset selection state
    resetSelection() {
        this.selectedImages.clear();
        this.isSelectMode = false;
        const btn = document.getElementById('select-btn');
        if (btn) {
            btn.textContent = '多选';
            btn.classList.remove('btn-active');
        }
        this.renderSelectionToolbar();
    },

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

            const icon = (name) => PicAPI.Icons ? PicAPI.Icons.getSVG(name, 48, '', '1.5') : '';

            if (!username && !this.isTrashMode) {
                grid.innerHTML = '<div class="empty-state">' + icon('image') + '<p>请选择分类</p></div>';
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
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            const data = await res.json();
            
            grid.innerHTML = '';
            
            if (!data.images || data.images.length === 0) {
                const emptyMsg = this.isTrashMode ? '回收站为空' : '暂无图片';
                const emptyIcon = this.isTrashMode ? icon('delete') : icon('image');
                grid.innerHTML = '<div class="empty-state">' + emptyIcon + '<p>' + emptyMsg + '</p></div>';
                pagination.innerHTML = '';
                return;
            }

            this.currentImages = data.images;
            this._indexCurrentImages(data.images);
            window.currentImages = data.images;

            const fragment = document.createDocumentFragment();
            data.images.forEach(img => {
                const el = this._createImageItem(img);
                fragment.appendChild(el);
            });
            grid.appendChild(fragment);
            
            this.renderPagination('images-pagination', data.page, data.pages);
            this.enableSwipe(grid);

            // Initialize Intersection Observer for lazy loading
            this.initImageObserver();
            
            // Observe all new images
            grid.querySelectorAll('img.lazy-load').forEach(img => this.imageObserver.observe(img));

            // Apply entry animations
            if (PicAPI.Animations) {
                PicAPI.Animations.observeScrollFadeIn(grid);
                const effectsEnabled = !PicAPI.Appearance || PicAPI.Appearance.shouldEnableEffects();
                const canHover = window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches;
                const items = grid.children;
                if (effectsEnabled && canHover && items.length <= 36) {
                    for (let i = 0; i < items.length; i++) {
                        PicAPI.Animations.applyTiltEffect(items[i]);
                    }
                }
            }
        } catch (e) {
            console.error('加载图片失败:', e);
            PicAPI.UI.showToast('加载图片失败', 'error', e.message);
        }
    },

    _indexCurrentImages(images) {
        this.currentImagesByHash = new Map();
        (images || []).forEach(img => {
            if (img && img.hash) {
                this.currentImagesByHash.set(img.hash, img);
            }
        });
    },

    _getImageByHash(hash) {
        return this.currentImagesByHash.get(hash) || null;
    },

    initImageObserver() {
        if (this.imageObserver) return;
        
        this.imageObserver = new IntersectionObserver((entries, observer) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    const img = entry.target;
                    const src = img.getAttribute('data-src');
                    if (src) {
                        img.src = src;
                        img.classList.remove('lazy-load');
                        observer.unobserve(img);
                    }
                }
            });
        }, {
            root: null, // viewport
            rootMargin: '200px 0px', // load before visible
            threshold: 0.01
        });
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

    _disableNativeImageDrag(imgEl) {
        if (!imgEl) return;
        imgEl.draggable = false;
        imgEl.setAttribute('draggable', 'false');
        imgEl.ondragstart = (e) => {
            e.preventDefault();
            return false;
        };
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
            // Allow clicking checkbox specifically
            chk.onclick = (e) => this.toggleImageSelection(img.hash, e);
            div.appendChild(chk);
            
            // In select mode, clicking the item toggles selection
            div.onclick = (e) => {
                // Prevent double toggle if clicking checkbox
                if (e.target !== chk) {
                    chk.checked = !chk.checked;
                    this.toggleImageSelection(img.hash, e);
                }
            };
            
            if (this.selectedImages.has(img.hash)) {
                div.classList.add('selected');
            }
        }

        // Content
        if (isRedirect) {
            const placeholder = document.createElement('div');
            placeholder.className = 'image-redirect-placeholder';
            const icon = PicAPI.Icons ? PicAPI.Icons.getSVG('externalLink', 24) : '';
            placeholder.innerHTML = icon + '<span>301</span>';
            // Only open preview if NOT in select mode
            if (!this.isSelectMode) {
                placeholder.onclick = () => this.openImagePreviewByHash(img.hash);
            }
            div.appendChild(placeholder);
        } else {
            const imgEl = document.createElement('img');
            // Use data-src for IntersectionObserver lazy loading
            imgEl.dataset.src = '/temp/' + img.hash + '.webp';
            imgEl.src = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'; // Transparent placeholder
            imgEl.className = 'lazy-load';
            imgEl.loading = 'lazy';
            imgEl.decoding = 'async';
            this._disableNativeImageDrag(imgEl);
            
            // Only open preview if NOT in select mode
            if (!this.isSelectMode) {
                imgEl.onclick = () => this.openImagePreviewByHash(img.hash);
            }
            
            imgEl.onerror = () => this.onThumbError(imgEl, img.hash);
            imgEl.onload = () => {
                // Only add 'loaded' if it's the real image
                if (imgEl.src.indexOf('data:') !== 0) {
                    imgEl.classList.add('loaded');
                    this.onThumbLoad(imgEl, img.hash);
                }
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
            const res = await fetch('/api/admin/images/refresh', { 
                method: 'POST',
                headers: {
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                }
            });
            const text = await res.text();
            let data = {};
            try { data = JSON.parse(text); } catch (parseErr) { data = { error: text }; }
            
            if (res.ok) {
                const msg = `同步完成，清理记录 ${data.db_deleted || 0} 条，压缩 ${data.compressed_count || 0} 项，新增 ${data.created_count || 0} 条，重命名 ${data.renamed || 0} 项，移动 ${data.moved || 0} 项，修正类型 ${data.type_fixed || 0} 项，删除预览 ${data.thumb_deleted_count || 0} 项`;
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
                    console.error('加载分类列表失败:', res.status);
                    return;
                }
                const data = await res.json();
                const users = (data.users || []).filter(function(u) {
                    return u.role !== 'admin';
                });
                const savedUser = localStorage.getItem('imageUser') || '';
                userSel.innerHTML = '';
                const defaultOpt = document.createElement('option');
                defaultOpt.value = '';
                defaultOpt.textContent = '选择分类';
                userSel.appendChild(defaultOpt);
                users.forEach(function(u) {
                    const opt = document.createElement('option');
                    opt.value = u.username;
                    opt.textContent = u.username;
                    if (u.username === savedUser) opt.selected = true;
                    userSel.appendChild(opt);
                });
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

    enableSwipe(grid = document.getElementById('images-grid')) {
        if (!grid || this._swipeBound) return;
        this._swipeBound = true;

        let startX = 0;
        let startItem = null;

        grid.addEventListener('touchstart', (e) => {
            startItem = e.target.closest('.image-item');
            if (!startItem || !grid.contains(startItem)) return;
            startX = e.changedTouches[0].clientX;
        }, { passive: true });

        grid.addEventListener('touchend', (e) => {
            if (!startItem || this.isTrashMode) {
                startItem = null;
                return;
            }

            const endX = e.changedTouches[0].clientX;
            if (startX - endX > 80) {
                const hash = startItem.dataset.hash || '';
                if (hash) this.softDeleteImage(hash);
            }
            startItem = null;
        }, { passive: true });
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

        // Ensure context menu exists
        if (PicAPI.Modals && PicAPI.Modals.ensure) {
            PicAPI.Modals.ensure('imageContextMenu');
        }

        const menu = document.getElementById('imageContextMenu');
        if (!menu) return;

        // Find image data to get low-res info
        const imgData = this._getImageByHash(hash);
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

            const icon = (name) => PicAPI.Icons ? PicAPI.Icons.getSVG(name, 16) : '';

            if (lowResAllowed) {
                item.innerHTML = icon('xCircle') + '<span>取消允许展示</span>';
                item.onclick = () => { this.disallowLowRes(hash); this.closeContextMenu(); };
            } else {
                item.innerHTML = icon('checkCircle') + '<span>允许展示</span>';
                item.onclick = () => { this.allowLowRes(hash); this.closeContextMenu(); };
            }

            // Insert before the last divider (before delete)
            const lastDivider = menu.querySelectorAll('.context-menu-divider');
            const insertBefore = lastDivider.length > 0 ? lastDivider[lastDivider.length - 1] : null;
            if (insertBefore && insertBefore.parentNode) {
                insertBefore.parentNode.insertBefore(divider, insertBefore);
                insertBefore.parentNode.insertBefore(item, insertBefore);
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

        // Ensure context menu exists
        if (PicAPI.Modals && PicAPI.Modals.ensure) {
            PicAPI.Modals.ensure('imageContextMenu');
        }

        const menu = document.getElementById('imageContextMenu');
        if (!menu) return;

        this.contextMenuData = { hash, username: '', type: '', isRedirect: false };
        
        const originalHTML = menu.innerHTML;
        const icon = (name) => PicAPI.Icons ? PicAPI.Icons.getSVG(name, 16) : '';

        const esc = PicAPI.Utils.escapeHtml;
        menu.innerHTML = `
            <div class="context-menu-item" data-action="restore" data-hash="${esc(hash)}">
                ${icon('rotateCcw')}
                <span>恢复</span>
            </div>
            <div class="context-menu-item context-menu-item-danger" data-action="destroy" data-hash="${esc(hash)}">
                ${icon('delete')}
                <span>彻底删除</span>
            </div>
        `;
        menu.querySelectorAll('[data-action]').forEach(el => {
            el.addEventListener('click', () => {
                const h = el.dataset.hash;
                if (el.dataset.action === 'restore') PicAPI.Images.restoreImage(h);
                else PicAPI.Images.destroyImage(h);
                PicAPI.Images.closeContextMenu();
            });
        });
        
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
        if (menu) menu.classList.remove('active');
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
        
        // Hide/Show floating toolbar
        this.renderSelectionToolbar();
        
        if (!this.isSelectMode) {
            this.selectedImages.clear();
        }
        this.loadImages(1);
    },

    toggleImageSelection(hash, event) {
        if (event) event.stopPropagation();
        
        if (this.selectedImages.has(hash)) {
            this.selectedImages.delete(hash);
            // Remove visual selection
            const item = document.querySelector(`.image-item[data-hash="${hash}"]`);
            if (item) item.classList.remove('selected');
        } else {
            this.selectedImages.add(hash);
            // Add visual selection
            const item = document.querySelector(`.image-item[data-hash="${hash}"]`);
            if (item) item.classList.add('selected');
        }
        
        this.renderSelectionToolbar();
    },

    renderSelectionToolbar() {
        let toolbar = document.getElementById('selection-toolbar');
        
        if (!this.isSelectMode) {
            if (toolbar) toolbar.classList.remove('active');
            return;
        }
        
        if (!toolbar) {
            toolbar = document.createElement('div');
            toolbar.id = 'selection-toolbar';
            toolbar.className = 'selection-toolbar glass-card';
            toolbar.innerHTML = `
                <div class="selection-count">已选择 <span id="selection-num">0</span> 项</div>
                <div class="selection-actions">
                    <button class="btn btn-sm" id="selection-cancel-btn">取消</button>
                    <button class="btn btn-sm btn-danger" id="selection-delete-btn">删除选中</button>
                </div>
            `;
            document.body.appendChild(toolbar);
            toolbar.querySelector('#selection-cancel-btn')?.addEventListener('click', () => this.toggleSelectMode());
            toolbar.querySelector('#selection-delete-btn')?.addEventListener('click', () => this.batchDeleteSelected());
        }
        
        const numEl = document.getElementById('selection-num');
        if (numEl) numEl.textContent = this.selectedImages.size;
        
        toolbar.classList.add('active');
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
        this.renderSelectionToolbar();
        this.loadImages(1);
        if (PicAPI.Stats && PicAPI.Stats.loadStats) PicAPI.Stats.loadStats();
    },

    onThumbError(img, hash) {
        img.onerror = null;
        const item = img.closest('.image-item');
        const username = item ? item.dataset.username : '';
        const type = item ? item.dataset.type : '';
        const fallbackSrc = `/uploads/${username}/${type}/${hash}.webp`;

        this._thumbRegenQueue.push({ img, hash, fallbackSrc });
        this._drainThumbRegenQueue();
    },

    _drainThumbRegenQueue() {
        while (this._thumbRegenActive < this._thumbRegenLimit && this._thumbRegenQueue.length > 0) {
            const task = this._thumbRegenQueue.shift();
            this._thumbRegenActive++;
            this._regenerateThumb(task)
                .catch(() => {
                    task.img.src = task.fallbackSrc;
                })
                .finally(() => {
                    this._thumbRegenActive--;
                    this._drainThumbRegenQueue();
                });
        }
    },

    async _regenerateThumb(task) {
        const res = await fetch('/api/admin/images/regenerate-thumb', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': PicAPI.State?.csrfToken || ''
            },
            body: JSON.stringify({ hash: task.hash })
        });

        if (!res.ok) {
            throw new Error('HTTP ' + res.status);
        }

        const data = await res.json();
        if (data && data.success) {
            task.img.onerror = () => {
                task.img.onerror = null;
                task.img.src = task.fallbackSrc;
            };
            task.img.src = '/temp/' + task.hash + '.webp?t=' + Date.now();
        } else {
            task.img.src = task.fallbackSrc;
        }
    },

    onThumbLoad(img, hash) {
        this.classifyOrientation(img);
        this.queueBlurDetection(img, hash);
    },

    queueBlurDetection(img, hash) {
        if (!img || !hash) return;

        const row = this._getImageByHash(hash);
        if (row && typeof row.size === 'number' && row.size > 48 * 1024) {
            return;
        }

        const canHover = !window.matchMedia || window.matchMedia('(hover: hover) and (pointer: fine)').matches;
        if (!canHover || document.hidden) {
            return;
        }

        this._blurQueue.push({ img, hash });
        if (!this._blurQueueRunning) {
            this._blurQueueRunning = true;
            const schedule = window.requestIdleCallback || ((cb) => setTimeout(() => cb({ timeRemaining: () => 8 }), 50));
            schedule((deadline) => this._drainBlurQueue(deadline), { timeout: 600 });
        }
    },

    _drainBlurQueue(deadline) {
        const budget = () => !deadline || deadline.timeRemaining() > 4;
        while (this._blurQueue.length > 0 && budget()) {
            const task = this._blurQueue.shift();
            this.detectBlur(task.img, task.hash);
        }

        if (this._blurQueue.length > 0) {
            const schedule = window.requestIdleCallback || ((cb) => setTimeout(() => cb({ timeRemaining: () => 8 }), 50));
            schedule((nextDeadline) => this._drainBlurQueue(nextDeadline), { timeout: 600 });
        } else {
            this._blurQueueRunning = false;
        }
    },

    /**
     * Detect blurry thumbnails using Laplacian variance algorithm.
     * Silently ignores errors (e.g. cross-origin canvas).
     */
    detectBlur(imgEl, hash) {
        try {
            if (!imgEl || !hash) return;

            const canvas = this._blurCanvas || (this._blurCanvas = document.createElement('canvas'));
            const ctx = canvas.getContext('2d');
            if (!ctx) return;

            const scale = Math.min(
                1,
                this.BLUR_MAX_DIM / Math.max(imgEl.naturalWidth || 1, imgEl.naturalHeight || 1)
            );
            const w = Math.max(1, Math.round((imgEl.naturalWidth || 0) * scale));
            const h = Math.max(1, Math.round((imgEl.naturalHeight || 0) * scale));
            if (w <= 2 || h <= 2) return;

            canvas.width = w;
            canvas.height = h;
            ctx.drawImage(imgEl, 0, 0, w, h);

            const imageData = ctx.getImageData(0, 0, w, h);
            const data = imageData.data;

            // Compute Laplacian variance without allocating a per-pixel array.
            let mean = 0;
            let m2 = 0;
            let count = 0;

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
                    count++;
                    const delta = laplacian - mean;
                    mean += delta / count;
                    m2 += delta * (laplacian - mean);
                }
            }

            if (count === 0) return;
            const variance = m2 / count;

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
        const img = this._getImageByHash(hash);
        if (!img) return;
        this.openImagePreview(img);
    },

    openImagePreview(img) {
        if (!img || !img.hash) {
            console.error('openImagePreview: invalid img object');
            return;
        }

        // Ensure modal exists
        if (PicAPI.Modals && PicAPI.Modals.ensure) {
            PicAPI.Modals.ensure('previewModal');
            // Bind close button if not bound
            const closeBtn = document.getElementById('previewClose');
            if (closeBtn && !closeBtn.onclick) {
                closeBtn.onclick = () => PicAPI.UI.closeModal('previewModal');
            }
            // Bind click outside to close
            const modal = document.getElementById('previewModal');
            if (modal && !modal.onclick) {
                modal.onclick = (e) => {
                    if (e.target === modal || e.target.id === 'previewContainer') {
                        PicAPI.UI.closeModal('previewModal');
                    }
                };
            }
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
        this._disableNativeImageDrag(imgEl);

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
        this._disableNativeImageDrag(imgEl);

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
        const img = this._getImageByHash(hash);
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
            const res = await fetch('/api/admin/images/move', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ hash, type: newType.toLowerCase() })
            });
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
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

    renderPagination(elementId, page, totalPages) {
        const el = document.getElementById(elementId);
        if (!el) return;
        if (totalPages <= 1) {
            el.innerHTML = '';
            return;
        }

        let html = '';
        if (page > 1) {
            html += `<button class="page-item" data-page="${page - 1}">上一页</button>`;
        }

        const start = Math.max(1, page - 2);
        const end = Math.min(totalPages, page + 2);

        if (start > 1) {
            html += '<button class="page-item" data-page="1">1</button>';
            if (start > 2) html += '<span class="page-ellipsis">...</span>';
        }

        for (let i = start; i <= end; i++) {
            html += `<button class="page-item ${i === page ? 'active' : ''}" data-page="${i}">${i}</button>`;
        }

        if (end < totalPages) {
            if (end < totalPages - 1) html += '<span class="page-ellipsis">...</span>';
            html += `<button class="page-item" data-page="${totalPages}">${totalPages}</button>`;
        }

        if (page < totalPages) {
            html += `<button class="page-item" data-page="${page + 1}">下一页</button>`;
        }

        el.innerHTML = html;
        el.querySelectorAll('[data-page]').forEach((btn) => {
            btn.addEventListener('click', () => this.loadImages(parseInt(btn.dataset.page, 10)));
        });
    },

    setupPreviewInteractions(imgEl) {
        const container = document.getElementById('previewContainer');
        let scale = 1;
        let pX = 0, pY = 0;
        let isDragging = false;
        let startX = 0, startY = 0;

        const updateTransform = () => {
            imgEl.style.transform = `translate(${pX}px, ${pY}px) scale(${scale})`;
        };

        container.onwheel = (e) => {
            e.preventDefault();
            const delta = e.deltaY > 0 ? 0.9 : 1.1;
            const newScale = Math.max(this.PREVIEW_MIN_ZOOM, Math.min(this.PREVIEW_MAX_ZOOM, scale * delta));
            scale = newScale;
            updateTransform();
        };

        imgEl.onmousedown = (e) => {
            isDragging = true;
            startX = e.clientX - pX;
            startY = e.clientY - pY;
            imgEl.style.cursor = 'grabbing';
        };

        window.onmousemove = (e) => {
            if (!isDragging) return;
            e.preventDefault();
            pX = e.clientX - startX;
            pY = e.clientY - startY;
            updateTransform();
        };

        window.onmouseup = () => {
            isDragging = false;
            imgEl.style.cursor = 'grab';
        };
        
        imgEl.ondblclick = () => {
            scale = 1;
            pX = 0;
            pY = 0;
            updateTransform();
        };
    },

    _renderPreviewMeta(el, img) {
        if (!el || !img) return;
        const res = this.currentPreviewResolution || '-';
        const size = (PicAPI.Utils && PicAPI.Utils.formatBytes) ? PicAPI.Utils.formatBytes(img.size) : (img.size + ' B');
        const date = (img.created_at || '').substring(0, 16);
        
        const esc = PicAPI.Utils.escapeHtml;
        el.innerHTML = `
            <div style="font-weight:600;margin-bottom:4px;color:rgba(255,255,255,0.9);">${esc(img.hash)}</div>
            <div style="display:grid;grid-template-columns:auto 1fr;gap:4px 12px;color:rgba(255,255,255,0.7);">
                <span>用户:</span> <span style="color:#fff;">${esc(img.username)}</span>
                <span>类型:</span> <span style="color:#fff;">${esc(img.type)}</span>
                <span>尺寸:</span> <span style="color:#fff;">${esc(res)}</span>
                <span>大小:</span> <span style="color:#fff;">${esc(size)}</span>
                <span>时间:</span> <span style="color:#fff;">${esc(date)}</span>
            </div>
        `;
    },

    openEnhanceModal(hash) {
        const img = this._getImageByHash(hash);
        if (!img) return;
        
        this.currentEnhanceImage = img;
        PicAPI.UI.showModal('enhanceModal');
        
        this.enhanceZoom = 1;
        this.enhanceViewOffset = { x: 0, y: 0 };
        const slider = document.getElementById('enhance-slider');
        if (slider) slider.value = 0;
        const valDisp = document.getElementById('enhance-value-display');
        if (valDisp) valDisp.textContent = '0';
        const zoomDisp = document.getElementById('enhance-zoom-display');
        if (zoomDisp) zoomDisp.textContent = '100%';
        
        const canvas = document.getElementById('enhance-thumb-canvas');
        if (!canvas) return;
        const ctx = canvas.getContext('2d');
        const image = new Image();
        image.src = `/uploads/${img.username}/${img.type}/${img.hash}.webp`;
        image.onload = () => {
            canvas.width = image.width;
            canvas.height = image.height;
            ctx.drawImage(image, 0, 0);
            const dimDisp = document.getElementById('enhance-dim-display');
            if (dimDisp) dimDisp.textContent = `${image.width}x${image.height}`;
            this.updateEnhancePreview();
        };
    },

    updateEnhancePreview() {
        const slider = document.getElementById('enhance-slider');
        const val = slider ? slider.value : 0;
        const valDisp = document.getElementById('enhance-value-display');
        if (valDisp) valDisp.textContent = val;
        
        // Simple preview (just copy thumb for now as demo)
        const srcCanvas = document.getElementById('enhance-thumb-canvas');
        const dstCanvas = document.getElementById('enhance-preview-canvas');
        if (srcCanvas && dstCanvas) {
            dstCanvas.width = srcCanvas.width;
            dstCanvas.height = srcCanvas.height;
            const ctx = dstCanvas.getContext('2d');
            ctx.drawImage(srcCanvas, 0, 0);
        }
    },
    
    resetEnhanceZoom() {
        this.enhanceZoom = 1;
        this.enhanceViewOffset = { x: 0, y: 0 };
        const zoomDisp = document.getElementById('enhance-zoom-display');
        if (zoomDisp) zoomDisp.textContent = '100%';
        this.updateEnhancePreview();
    },
    
    resetEnhanceSettings() {
        const slider = document.getElementById('enhance-slider');
        if (slider) slider.value = 0;
        this.updateEnhancePreview();
    },
    
    applyEnhancement() {
        PicAPI.UI.showToast('锐化功能暂未实现 (Demo)', 'info');
        PicAPI.UI.closeModal('enhanceModal');
    },

    openInvalidsModal(invalids) {
        PicAPI.UI.showModal('invalidsModal');
        const list = document.getElementById('invalids-list');
        if (list && Array.isArray(invalids)) {
            list.innerHTML = ''; // Clear existing
            invalids.forEach(f => {
                const div = document.createElement('div');
                div.className = 'invalid-item';
                div.style.padding = '4px 0';
                
                const checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.className = 'invalid-check';
                checkbox.value = f.path; // Value attribute is safe
                
                const span = document.createElement('span');
                span.style.marginLeft = '8px';
                span.style.fontSize = '12px';
                span.textContent = f.path; // Safe text content
                
                div.appendChild(checkbox);
                div.appendChild(span);
                list.appendChild(div);
            });
        }
    },
    
    selectAllInvalids(cb) {
        const checks = document.querySelectorAll('.invalid-check');
        checks.forEach(c => c.checked = cb.checked);
    },
    
    archiveSelectedInvalids() {
        PicAPI.UI.showToast('归档功能暂未实现', 'info');
    },
    
    deleteSelectedInvalids() {
        PicAPI.UI.showToast('删除功能暂未实现', 'info');
    }
};
// Add missing methods that might be cut off or in partial updates
// Assuming renderPagination and _renderPreviewMeta and setupPreviewInteractions are defined in other files or assumed global?
// Wait, looking at previous Read, they were NOT in the file?
// Ah, `images.js` was 999 lines.
// `renderPagination` is likely in `ui.js` or `images.js` but I missed it?
// `Read` showed up to line 999. The file ends at 999.
// `setupPreviewInteractions` and `_renderPreviewMeta` were missing from the `Read` output?
// No, I see `_loadDirectPreview` calls them.
// I must ensure I don't break the file by truncating.
// I will just append the rest if I can find it, or assume `Read` got most of it.
// Actually, `Read` got up to `disallowLowRes`.
// I should make sure I didn't lose `setupPreviewInteractions` etc.
// The file seems to have more methods.
// I'll read the REST of the file starting from line 990.

})();
