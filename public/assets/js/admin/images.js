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
                grid.innerHTML = '<div style="grid-column: 1/-1; text-align: center; color: #888;">请选择分类</div>';
                pagination.innerHTML = '';
                return;
            }
            const userQuery = username ? `&username=${encodeURIComponent(username)}` : '';
            const pageSizeSel = document.getElementById('image-page-size');
            const pageSize = parseInt((pageSizeSel && pageSizeSel.value) || localStorage.getItem('imagePageSize') || '20', 10);
            localStorage.setItem('imageUser', username);
            localStorage.setItem('imageType', type);
            localStorage.setItem('imagePageSize', String(pageSize));
            
            const res = await fetch(`/api/admin/images?page=${page}&limit=${pageSize}&type=${type}${trashQuery}${userQuery}`);
            if (this.lastApiCall !== ts) return;
            const data = await res.json();
            
            grid.innerHTML = '';
            
            if (!data.images || data.images.length === 0) {
                grid.innerHTML = '<div style="grid-column: 1/-1; text-align: center; color: #888;">暂无图片</div>';
                pagination.innerHTML = '';
                return;
            }

            this.currentImages = data.images;
            window.currentImages = data.images;
            
            data.images.forEach(img => {
                const isRedirect = (img.mime_type === 'application/x-url-redirect') || img.is_redirect;
                const url = `/uploads/${img.username}/${img.type}/${img.hash}.webp`;
                
                const lowBadge = (!isRedirect && img.is_low_res) ? '<div style="position:absolute;left:8px;top:8px;background:#e74c3c;color:#fff;border-radius:12px;padding:2px 6px;font-size:12px;">低分辨率</div>' : '';
                const selectCheckbox = this.isSelectMode ? `<input type="checkbox" class="image-select-checkbox" ${this.selectedImages.has(img.hash) ? 'checked' : ''} onclick="PicAPI.Images.toggleImageSelection('${img.hash}', event)" style="position:absolute;right:8px;top:8px;width:20px;height:20px;cursor:pointer;z-index:10;">` : '';
                const content = isRedirect
                    ? `<div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;background:#fffbe6;color:#faad14;font-weight:600;cursor:pointer;" onclick="PicAPI.Images.openImagePreviewByHash('${img.hash}')">301 跳转</div>`
                    : `<img src="/temp/${img.hash}.webp" loading="lazy" style="cursor:pointer;" onclick="PicAPI.Images.openImagePreviewByHash('${img.hash}')" onerror="PicAPI.Images.onThumbError(this, '${img.hash}')" onload="PicAPI.Images.onThumbLoad(this, '${img.hash}')">`;
                
                const contextMenu = this.isTrashMode 
                    ? `oncontextmenu="PicAPI.Images.showTrashContextMenu(event, '${img.hash}')"`
                    : `oncontextmenu="PicAPI.Images.showContextMenu(event, '${img.hash}', '${img.username}', '${img.type}', ${isRedirect})"`;
                
                grid.innerHTML += `
                    <div class="image-item scroll-fade-item" style="position:relative;" data-hash="${img.hash}" data-username="${img.username}" data-type="${img.type}" data-is-redirect="${isRedirect}" ${contextMenu}>
                        ${lowBadge}
                        ${selectCheckbox}
                        ${content}
                    </div>
                `;
            });
            
            this.renderPagination('images-pagination', data.page, data.pages);
            this.enableSwipe();

            // Apply V2 animations
            if (PicAPI.Animations) {
                // Scroll fade-in for image items
                PicAPI.Animations.observeScrollFadeIn(grid);

                // 3D tilt effect on image items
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
        const large = grid.classList.toggle('large-view');
        btn.innerText = large ? '大图' : '网格';
        PicAPI.Settings.set('largeView', large);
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
        const res = await fetch('/api/admin/images/delete', { method: 'POST', body: JSON.stringify({ hash }) });
        if ((await res.json()).success) { 
            PicAPI.UI.showToast('已移入回收站'); 
            this.loadImages(1); 
            if (PicAPI.Stats && PicAPI.Stats.loadStats) PicAPI.Stats.loadStats();
        }
    },

    showContextMenu(event, hash, username, type, isRedirect) {
        event.preventDefault();
        const menu = document.getElementById('imageContextMenu');
        this.contextMenuData = { hash, username, type, isRedirect };
        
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
                <span>恢复</span>
            </div>
            <div class="context-menu-item" onclick="PicAPI.Images.destroyImage('${hash}'); PicAPI.Images.closeContextMenu();" style="color: #d32f2f;">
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
        const res = await fetch('/api/admin/images/restore', { method: 'POST', body: JSON.stringify({ hash }) });
        if ((await res.json()).success) {
            PicAPI.UI.showToast('已恢复');
            this.loadImages(1);
            if (PicAPI.Stats && PicAPI.Stats.loadStats) PicAPI.Stats.loadStats();
        }
    },

    async destroyImage(hash) {
        if (!confirm('确定要彻底删除吗？此操作不可恢复！')) return;
        const res = await fetch('/api/admin/images/destroy', { method: 'POST', body: JSON.stringify({ hash }) });
        if ((await res.json()).success) {
            PicAPI.UI.showToast('已彻底删除');
            this.loadImages(1);
            if (PicAPI.Stats && PicAPI.Stats.loadStats) PicAPI.Stats.loadStats();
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
        if (!confirm(`确定要删除选中的 ${this.selectedImages.size} 张图片吗？`)) return;
        
        const hashes = Array.from(this.selectedImages);
        const res = await fetch('/api/admin/images/batch-delete', { 
            method: 'POST', 
            body: JSON.stringify({ hashes }) 
        });
        if ((await res.json()).success) {
            PicAPI.UI.showToast('批量删除成功');
            this.selectedImages.clear();
            this.isSelectMode = false;
            this.loadImages(1);
            if (PicAPI.Stats && PicAPI.Stats.loadStats) PicAPI.Stats.loadStats();
        }
    },

    onThumbError(img, hash) {
        img.onerror = null;
        const item = img.closest('.image-item');
        const username = item ? item.dataset.username : '';
        const type = item ? item.dataset.type : '';
        img.src = `/uploads/${username}/${type}/${hash}.webp`;
    },

    onThumbLoad(img, hash) {
        // 缩略图加载成功
    },

    openImagePreviewByHash(hash) {
        const img = this.currentImages.find(i => i.hash === hash);
        if (!img) return;
        
        const isRedirect = (img.mime_type === 'application/x-url-redirect') || img.is_redirect;
        const url = isRedirect ? img.redirect_url : `/uploads/${img.username}/${img.type}/${img.hash}.webp`;
        
        window.open(url, '_blank');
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
        const newType = prompt('请输入新的分类名称:', currentType);
        if (!newType || newType === currentType) return;
        
        const res = await fetch('/api/admin/images/change-type', {
            method: 'POST',
            body: JSON.stringify({ hash, type: newType })
        });
        if ((await res.json()).success) {
            PicAPI.UI.showToast('分类已更改');
            this.loadImages(1);
        }
    },

    async allowLowRes(hash) {
        const r = await fetch('/api/admin/images/lowres/allow', { method: 'POST', body: JSON.stringify({ hash }) });
        const d = await r.json();
        if (d.success) { 
            PicAPI.UI.showToast('已允许展示'); 
            this.loadImages(1); 
        } else { 
            PicAPI.UI.showToast(d.error || '操作失败', 'error'); 
        }
    },

    async disallowLowRes(hash) {
        const r = await fetch('/api/admin/images/lowres/disallow', { method: 'POST', body: JSON.stringify({ hash }) });
        const d = await r.json();
        if (d.success) { 
            PicAPI.UI.showToast('已取消允许'); 
            this.loadImages(1); 
        } else { 
            PicAPI.UI.showToast(d.error || '操作失败', 'error'); 
        }
    },

    renderPagination(containerId, currentPage, totalPages) {
        const container = document.getElementById(containerId);
        if (!container) return;
        
        if (totalPages <= 1) {
            container.innerHTML = '';
            return;
        }
        
        let html = '<div class="pagination">';
        
        if (currentPage > 1) {
            html += `<button onclick="PicAPI.Images.loadImages(${currentPage - 1})">上一页</button>`;
        }
        
        const maxButtons = 7;
        let startPage = Math.max(1, currentPage - Math.floor(maxButtons / 2));
        let endPage = Math.min(totalPages, startPage + maxButtons - 1);
        
        if (endPage - startPage < maxButtons - 1) {
            startPage = Math.max(1, endPage - maxButtons + 1);
        }
        
        if (startPage > 1) {
            html += `<button onclick="PicAPI.Images.loadImages(1)">1</button>`;
            if (startPage > 2) html += '<span>...</span>';
        }
        
        for (let i = startPage; i <= endPage; i++) {
            html += `<button class="${i === currentPage ? 'active' : ''}" onclick="PicAPI.Images.loadImages(${i})">${i}</button>`;
        }
        
        if (endPage < totalPages) {
            if (endPage < totalPages - 1) html += '<span>...</span>';
            html += `<button onclick="PicAPI.Images.loadImages(${totalPages})">${totalPages}</button>`;
        }
        
        if (currentPage < totalPages) {
            html += `<button onclick="PicAPI.Images.loadImages(${currentPage + 1})">下一页</button>`;
        }
        
        html += '</div>';
        container.innerHTML = html;
    },

    openInvalidsModal(invalids) {
        console.log('Invalid images:', invalids);
    },

    openEnhanceModal(hash) {
        PicAPI.UI.showToast('图片增强功能开发中', 'info');
    },

    closePreview() {
        const modal = document.getElementById('previewModal');
        if (modal) modal.classList.remove('active');
    },

    async clearTrash() {
        if (!confirm('确定要清空回收站吗？此操作不可恢复！')) return;
        const res = await fetch('/api/admin/images/clear-trash', { method: 'POST' });
        if ((await res.json()).success) {
            PicAPI.UI.showToast('回收站已清空');
            this.loadImages(1);
            if (PicAPI.Stats && PicAPI.Stats.loadStats) PicAPI.Stats.loadStats();
        }
    }
};

})();

// 导出到全局作用域
window.allowLowRes = (hash) => window.PicAPI.Images.allowLowRes(hash);
window.disallowLowRes = (hash) => window.PicAPI.Images.disallowLowRes(hash);
