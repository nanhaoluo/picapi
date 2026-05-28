/**
 * PicAPI Admin - 上传模块
 * 处理文件上传、队列管理、拖拽上传
 */

'use strict';

PicAPI.Upload = {
    queue: [],
    isUploading: false,
    uploadIndicator: null,
    currentTab: 'file',
    isMinimized: false,
    _initialized: false,
    _globalDragBound: false,
    _uploadUsersRequest: null,
    _uploadUsersLoaded: false,
    _currentModal: null,
    _activeUploadItemId: null,
    _queueKeys: new Set(),
    _queueById: new Map(),
    _queueIndexById: new Map(),
    _queueRowById: new Map(),
    _virtualQueueThreshold: 120,
    _virtualQueueBuffer: 8,
    _virtualQueueRowHeight: 64,
    _virtualRenderScheduled: false,
    _batchConcurrency: 2,
    
    /**
     * Switch upload tab (file/url/301)
     */
    setUploadTab(tab) {
        const validTabs = ['file', 'url', '301'];
        if (validTabs.indexOf(tab) === -1) return;

        this.currentTab = tab;

        // Toggle area visibility
        const fileArea = document.getElementById('upload-file-area');
        const urlArea = document.getElementById('upload-url-area');
        const area301 = document.getElementById('upload-301-area');

        if (fileArea) fileArea.style.display = tab === 'file' ? '' : 'none';
        if (urlArea) urlArea.style.display = tab === 'url' ? '' : 'none';
        if (area301) area301.style.display = tab === '301' ? '' : 'none';

        // Update tab button active state
        const tabs = document.querySelectorAll('.upload-tab');
        for (let i = 0; i < tabs.length; i++) {
            const btn = tabs[i];
            const btnTab = btn.getAttribute('data-tab');
            btn.classList.toggle('active', btnTab === tab);
            btn.classList.toggle('btn-primary', btnTab === tab);
        }
    },

    /**
     * Upload by URL
     */
    async uploadByUrl() {
        const input = document.getElementById('upload-url-input');
        if (!input) return;

        const raw = input.value.trim();
        if (!raw) {
            PicAPI.UI.showToast('请输入图片 URL', 'error');
            return;
        }

        const urls = raw.split('\n').map(u => u.trim()).filter(u => u.length > 0);
        if (urls.length === 0) {
            PicAPI.UI.showToast('请输入有效的 URL', 'error');
            return;
        }

        // Validate URLs
        for (let i = 0; i < urls.length; i++) {
            if (!/^https?:\/\//i.test(urls[i])) {
                PicAPI.UI.showToast('URL 必须以 http:// 或 https:// 开头: ' + urls[i], 'error');
                return;
            }
        }

        this.isUploading = true;
        const totalContainer = document.getElementById('total-progress-container');
        if (totalContainer) totalContainer.style.display = 'block';

        let completed = 0;
        const total = urls.length;

        for (const url of urls) {
            try {
                const res = await fetch('/api/admin/images/upload', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                    },
                    body: JSON.stringify({
                        upload_method: 'url',
                        url: url,
                        manual_type: this._getSelectedUploadType(),
                        user_id: this._getSelectedUploadUserId()
                    })
                });
                const data = await this.parseUploadResponse(res, 'URL 上传失败');
                if (data.success) {
                    completed++;
                } else {
                    PicAPI.UI.showToast('上传失败: ' + this.formatUploadError(data, url), 'error');
                }
            } catch (e) {
                console.error('URL upload failed:', url, e);
                PicAPI.UI.showToast('上传失败: ' + this.formatUploadError(e, url), 'error');
            }

            const pct = Math.floor((completed / total) * 100);
            PicAPI.UI.updateProgress('total-progress-bar', pct);
            this.updateMiniIndicator(`上传中 ${completed}/${total}`);
        }

        this.isUploading = false;
        setTimeout(() => { if (totalContainer) totalContainer.style.display = 'none'; }, 1000);
        if (PicAPI.Images) PicAPI.Images.loadImages(1);
        if (PicAPI.Stats) PicAPI.Stats.load();
        PicAPI.UI.showToast(`URL 上传完成: ${completed}/${total}`, 'success');
        input.value = '';
    },

    /**
     * Upload by 301 redirect
     */
    async uploadBy301() {
        const input = document.getElementById('upload-301-input');
        if (!input) return;

        const raw = input.value.trim();
        if (!raw) {
            PicAPI.UI.showToast('请输入跳转目标 URL', 'error');
            return;
        }

        const urls = raw.split('\n').map(u => u.trim()).filter(u => u.length > 0);
        if (urls.length === 0) {
            PicAPI.UI.showToast('请输入有效的 URL', 'error');
            return;
        }

        for (let i = 0; i < urls.length; i++) {
            if (!/^https?:\/\//i.test(urls[i])) {
                PicAPI.UI.showToast('URL 必须以 http:// 或 https:// 开头: ' + urls[i], 'error');
                return;
            }
        }

        this.isUploading = true;
        let completed = 0;
        const total = urls.length;

        for (const url of urls) {
            try {
                const res = await fetch('/api/admin/images/upload', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                    },
                    body: JSON.stringify({
                        upload_method: '301',
                        url: url,
                        manual_type: this._getSelectedUploadType(),
                        user_id: this._getSelectedUploadUserId()
                    })
                });
                const data = await this.parseUploadResponse(res, '301 跳转上传失败');
                if (data.success) {
                    completed++;
                } else {
                    PicAPI.UI.showToast('上传失败: ' + this.formatUploadError(data, url), 'error');
                }
            } catch (e) {
                console.error('301 upload failed:', url, e);
                PicAPI.UI.showToast('上传失败: ' + this.formatUploadError(e, url), 'error');
            }

            this.updateMiniIndicator(`上传中 ${completed}/${total}`);
        }

        this.isUploading = false;
        if (PicAPI.Images) PicAPI.Images.loadImages(1);
        if (PicAPI.Stats) PicAPI.Stats.load();
        PicAPI.UI.showToast(`301 跳转上传完成: ${completed}/${total}`, 'success');
        input.value = '';
    },

    /**
     * Minimize upload modal to floating indicator
     */
    minimizeUpload() {
        this.isMinimized = true;
        PicAPI.UI.closeModal('uploadModal');
        const indicator = document.getElementById('upload-mini-indicator');
        if (indicator) indicator.style.display = 'block';
    },

    /**
     * Restore upload modal from floating indicator
     */
    restoreUpload() {
        this.isMinimized = false;
        const indicator = document.getElementById('upload-mini-indicator');
        if (indicator) indicator.style.display = 'none';
        PicAPI.UI.showModal('uploadModal');
    },

    /**
     * Update floating indicator text
     */
    updateMiniIndicator(text) {
        const el = document.getElementById('upload-mini-text');
        if (el) el.textContent = text || '上传中...';
    },

    formatUploadError(error, fallback = '上传失败') {
        const normalize = (value) => {
            if (value == null) return '';
            if (value instanceof Error) return normalize(value.message);
            if (typeof value === 'object') {
                const picked = value.error || value.message || value.details || value.detail;
                if (picked) return normalize(picked);
                try {
                    return normalize(JSON.stringify(value));
                } catch (e) {
                    return '';
                }
            }

            let text = String(value).trim();
            if (!text) return '';

            try {
                const parsed = JSON.parse(text);
                if (parsed && typeof parsed === 'object') {
                    return normalize(parsed);
                }
            } catch (e) {
                // Not JSON, continue with text cleanup.
            }

            if (text.indexOf('\\u') !== -1) {
                text = text.replace(/\\u([0-9a-fA-F]{4})/g, (_, hex) =>
                    String.fromCharCode(parseInt(hex, 16))
                );
            }

            return text.replace(/^error:\s*/i, '').trim();
        };

        return normalize(error) || fallback;
    },

    async parseUploadResponse(res, fallback = '上传失败') {
        let data = null;
        const text = await res.text().catch(() => '');

        if (text) {
            try {
                data = JSON.parse(text);
            } catch (e) {
                data = text;
            }
        }

        if (!res.ok) {
            throw new Error(this.formatUploadError(data || text || ('HTTP ' + res.status), fallback));
        }

        if (data && typeof data === 'object') {
            return data;
        }

        return data || {};
    },

    /**
     * 初始化上传功能
     */
    init() {
        if (!this._initialized) {
            this._initGlobalDragDrop();
            this._initialized = true;
        }
        this.prepareModal();
    },

    async prepareModal(modal = document.getElementById('uploadModal')) {
        if (!modal) return;
        this._currentModal = modal;

        this._initModalEvents(modal);
        this._initDropZone(modal);
        this._bindModalControls(modal);
        await this._ensureUploadUsers(modal);
    },

    async _ensureUploadUsers(modal = document.getElementById('uploadModal')) {
        const userSel = modal?.querySelector('#upload-user-id');
        if (!userSel) return;

        const hasLoadedUsers = userSel.querySelector('option[data-loaded-user="1"]');
        if (hasLoadedUsers && this._uploadUsersLoaded) {
            this._selectDefaultUploadUser(userSel);
            return;
        }

        const cachedUsers = (PicAPI.UserManager?.users || []).filter(u => u && u.role !== 'admin');
        if (cachedUsers.length > 0 && !hasLoadedUsers) {
            this.populateUserSelectFromUsers(cachedUsers, {}, modal);
        }

        if (!this._uploadUsersRequest) {
            this._uploadUsersRequest = fetch('/api/admin/users?page=1&limit=999', {
                headers: { 'X-CSRF-Token': PicAPI.State?.csrfToken || '' },
                cache: 'no-store'
            }).then(async (res) => {
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                return await res.json();
            }).finally(() => {
                this._uploadUsersRequest = null;
            });
        }

        try {
            const data = await this._uploadUsersRequest;
            const users = (data.users || []).filter(u => u && u.role !== 'admin');
            this._uploadUsersLoaded = true;
            this.populateUserSelectFromUsers(users, { force: true }, modal);
        } catch (e) {
            console.error('加载上传用户失败:', e);
            if (cachedUsers.length === 0) {
                PicAPI.UI?.showToast?.('加载上传用户失败', 'error');
            }
        }
    },

    populateUserSelectFromUsers(users, options = {}, modal = this._currentModal || document.getElementById('uploadModal')) {
        const userSel = modal?.querySelector('#upload-user-id') || document.getElementById('upload-user-id');
        if (!userSel) return;
        if (this._uploadUsersLoaded && options.force !== true) return;

        const previousValue = userSel.value || '';
        userSel.innerHTML = '';

        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = '-- 请选择 --';
        userSel.appendChild(placeholder);

        (users || []).filter(u => u && u.role !== 'admin').forEach(u => {
            const opt = document.createElement('option');
            opt.value = String(u.id);
            opt.textContent = u.username || ('用户 #' + u.id);
            opt.dataset.loadedUser = '1';
            userSel.appendChild(opt);
        });

        if (previousValue && Array.from(userSel.options).some(opt => opt.value === previousValue)) {
            userSel.value = previousValue;
        } else {
            this._selectDefaultUploadUser(userSel);
        }

    },

    _selectDefaultUploadUser(userSel) {
        if (!userSel || userSel.value) return;

        const currentUserId = PicAPI.State?.currentUserId ? String(PicAPI.State.currentUserId) : '';
        if (currentUserId && Array.from(userSel.options).some(opt => opt.value === currentUserId)) {
            userSel.value = currentUserId;
            return;
        }

        const firstUser = Array.from(userSel.options).find(opt => opt.value);
        if (firstUser) {
            userSel.value = firstUser.value;
        }
    },

    _bindModalControls(modal) {
        const fileInput = modal.querySelector('#file-input');
        if (fileInput && fileInput.dataset.uploadBound !== '1') {
            fileInput.dataset.uploadBound = '1';
            fileInput.addEventListener('change', (e) => {
                if (e.target.files && e.target.files.length > 0) {
                    this.addFiles(e.target.files);
                    e.target.value = '';
                }
            });
        }

        const dropZone = modal.querySelector('#drop-zone');
        if (dropZone && dropZone.dataset.uploadClickBound !== '1') {
            dropZone.dataset.uploadClickBound = '1';
            dropZone.addEventListener('click', () => {
                const input = modal.querySelector('#file-input');
                if (input) input.click();
            });
        }
    },

    _getSelectedUploadUserId() {
        const modal = this._currentModal || document.getElementById('uploadModal');
        return modal?.querySelector('#upload-user-id')?.value || PicAPI.State.currentUserId || '';
    },

    _getSelectedUploadType() {
        const modal = this._currentModal || document.getElementById('uploadModal');
        return modal?.querySelector('#upload-type')?.value || '';
    },
    
    /**
     * 添加文件到队列
     */
    addFiles(files) {
        let added = 0;
        if (!this._queueKeys || this._queueKeys.size !== this.queue.length) {
            this._rebuildQueueKeys();
        }
        
        for (const file of files) {
            const queueKey = this._fileQueueKey(file);
            // 检查是否已存在
            const exists = this._queueKeys.has(queueKey);
            
            if (exists) {
                PicAPI.UI.showToast(`文件已在列表中: ${file.name}`, 'warning');
                continue;
            }
            
            const isZip = file.name.toLowerCase().endsWith('.zip');
            
            this.queue.push({
                file,
                status: 'pending',
                fileType: isZip ? 'zip' : 'image',
                id: PicAPI.Utils.generateId(),
                compressed: false,
                progress: 0,
                message: '等待上传',
                queueKey
            });
            const lastItem = this.queue[this.queue.length - 1];
            this._queueById.set(lastItem.id, lastItem);
            this._queueIndexById.set(lastItem.id, this.queue.length - 1);
            this._queueKeys.add(queueKey);
            
            added++;
        }
        
        if (added > 0) {
            this.renderQueue();
            PicAPI.UI.showToast(`已添加 ${added} 个文件`, 'success');
        }
    },
    
    /**
     * 从队列移除文件
     */
    removeFile(id) {
        const removed = this._getQueueItem(id);
        if (removed?.queueKey) this._queueKeys.delete(removed.queueKey);
        if (this._activeUploadItemId === id) this._activeUploadItemId = null;
        const index = this._getQueueIndex(id);
        if (index !== -1) {
            this.queue.splice(index, 1);
        }
        this._rebuildQueueIndexes();
        this.renderQueue();
    },

    _fileQueueKey(file) {
        return [file.name, file.size, file.lastModified || 0].join('|');
    },

    _rebuildQueueKeys() {
        this._queueKeys = new Set();
        this.queue.forEach(item => {
            item.queueKey = item.queueKey || this._fileQueueKey(item.file);
            this._queueKeys.add(item.queueKey);
        });
    },

    _rebuildQueueIndexes() {
        this._queueById = new Map();
        this._queueIndexById = new Map();
        this.queue.forEach((item, index) => {
            this._queueById.set(item.id, item);
            this._queueIndexById.set(item.id, index);
        });
    },

    _getQueueItem(id) {
        if (!this._queueById || this._queueById.size !== this.queue.length) {
            this._rebuildQueueIndexes();
        }
        return this._queueById.get(id) || null;
    },

    _getQueueIndex(id) {
        if (!this._queueIndexById || this._queueIndexById.size !== this.queue.length) {
            this._rebuildQueueIndexes();
        }
        return this._queueIndexById.has(id) ? this._queueIndexById.get(id) : -1;
    },
    
    /**
     * 渲染上传队列
     */
    renderQueue() {
        const list = document.getElementById('upload-file-list');
        if (!list) return;
        
        if (this.queue.length === 0) {
            list.innerHTML = '';
            list.classList.remove('has-items');
            list.classList.remove('is-virtualized');
            list.removeAttribute('data-virtual');
            this._queueById.clear();
            this._queueIndexById.clear();
            this._queueRowById.clear();
            return;
        }
        
        list.classList.add('has-items');
        this._bindQueueScroll(list);

        if (this._shouldVirtualizeQueue()) {
            list.classList.add('is-virtualized');
            list.dataset.virtual = '1';
            this._renderVirtualQueue(list);
            this._keepActiveUploadItemInView(false);
            return;
        }

        list.classList.remove('is-virtualized');
        list.removeAttribute('data-virtual');
        const fragment = document.createDocumentFragment();
        for (let i = 0; i < this.queue.length; i++) {
            fragment.appendChild(this._createQueueRow(this.queue[i]));
        }
        list.replaceChildren(fragment);
        this._indexRenderedQueueRows(list);
        this._keepActiveUploadItemInView(false);
    },

    _bindQueueScroll(list) {
        if (list.dataset.uploadScrollBound === '1') return;
        list.dataset.uploadScrollBound = '1';
        list.addEventListener('scroll', () => {
            if (list.dataset.virtual !== '1') return;
            this._scheduleVirtualQueueRender();
        }, { passive: true });
    },

    _shouldVirtualizeQueue() {
        return this.queue.length > this._virtualQueueThreshold;
    },

    _scheduleVirtualQueueRender() {
        if (this._virtualRenderScheduled) return;
        this._virtualRenderScheduled = true;
        requestAnimationFrame(() => {
            this._virtualRenderScheduled = false;
            const list = document.getElementById('upload-file-list');
            if (list?.dataset.virtual === '1') {
                this._renderVirtualQueue(list);
            }
        });
    },

    _renderVirtualQueue(list) {
        const rowHeight = this._virtualQueueRowHeight;
        const viewportHeight = list.clientHeight || 360;
        const total = this.queue.length;
        const start = Math.max(0, Math.floor(list.scrollTop / rowHeight) - this._virtualQueueBuffer);
        const end = Math.min(total, Math.ceil((list.scrollTop + viewportHeight) / rowHeight) + this._virtualQueueBuffer);
        const savedScrollTop = list.scrollTop;
        const fragment = document.createDocumentFragment();

        if (start > 0) {
            fragment.appendChild(this._createQueueSpacer(start * rowHeight));
        }

        for (let i = start; i < end; i++) {
            fragment.appendChild(this._createQueueRow(this.queue[i]));
        }

        if (end < total) {
            fragment.appendChild(this._createQueueSpacer((total - end) * rowHeight));
        }

        list.replaceChildren(fragment);
        this._indexRenderedQueueRows(list);
        list.scrollTop = savedScrollTop;
    },

    _indexRenderedQueueRows(list) {
        this._queueRowById = new Map();
        if (!list || !list.children) return;

        for (let i = 0; i < list.children.length; i++) {
            const row = list.children[i];
            if (row.dataset && row.dataset.id) {
                this._queueRowById.set(row.dataset.id, row);
            }
        }
    },

    _getRenderedQueueRow(id) {
        return this._queueRowById ? (this._queueRowById.get(id) || null) : null;
    },

    _createQueueSpacer(height) {
        const spacer = document.createElement('div');
        spacer.className = 'queue-virtual-spacer';
        spacer.style.height = Math.max(0, height) + 'px';
        return spacer;
    },

    _createQueueRow(item) {
        const li = document.createElement('div');
        li.className = `file-list-item status-${item.status}`;
        li.dataset.id = item.id;

        const sizeStr = PicAPI.Utils.formatBytes(item.file.size);
        const icon = item.fileType === 'zip' ? '📦' : '🖼️';

        li.innerHTML = `
            <div class="file-info">
                <span class="file-icon">${icon}</span>
                <div class="file-details">
                    <div class="file-name" title="${PicAPI.Utils.escapeHtml(item.file.name)}">
                        ${PicAPI.Utils.escapeHtml(item.file.name)}
                    </div>
                    <div class="file-meta">
                        <span class="file-size">${sizeStr}</span>
                        <span class="file-status">${PicAPI.Utils.escapeHtml(item.message || '')}</span>
                    </div>
                </div>
            </div>
            <div class="file-actions"></div>
            <div class="file-progress" style="display:${item.progress > 0 ? 'block' : 'none'}">
                <div class="file-progress-bar" style="width:${Math.max(0, Math.min(100, item.progress || 0))}%"></div>
            </div>
        `;

        this._renderQueueActions(li, item);
        return li;
    },

    _renderQueueActions(row, item) {
        const actions = row.querySelector('.file-actions');
        if (!actions) return;

        actions.innerHTML = '';

        if (item.status === 'error') {
            const retryBtn = document.createElement('button');
            retryBtn.className = 'btn-retry';
            retryBtn.type = 'button';
            retryBtn.title = '重试';
            retryBtn.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M17.65 6.35C16.2 4.9 14.21 4 12 4c-4.42 0-7.99 3.58-7.99 8s3.57 8 7.99 8c3.73 0 6.84-2.55 7.73-6h-2.08c-.82 2.33-3.04 4-5.65 4-3.31 0-6-2.69-6-6s2.69-6 6-6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35z"/></svg>';
            retryBtn.addEventListener('click', () => this.retryUpload(item.id));
            actions.appendChild(retryBtn);
        }

        if (item.status === 'pending') {
            const removeBtn = document.createElement('button');
            removeBtn.className = 'btn-remove';
            removeBtn.type = 'button';
            removeBtn.title = '移除';
            removeBtn.textContent = '×';
            removeBtn.addEventListener('click', () => this.removeFile(item.id));
            actions.appendChild(removeBtn);
        }
    },
    
    /**
     * 更新队列项状态
     */
    updateItemStatus(id, status, message = '', progress = 0, isProcessing = false) {
        const item = this._getQueueItem(id);
        if (!item) return;
        
        item.status = status;
        item.message = message;
        item.progress = progress;

        if (status === 'uploading' || status === 'compressing') {
            this._trackActiveUploadItem(id);
        }

        this._scheduleItemRender(item);
    },

    _scheduleItemRender(item) {
        if (item._renderScheduled) return;
        item._renderScheduled = true;

        requestAnimationFrame(() => {
            item._renderScheduled = false;
            this._renderQueueItem(item);
        });
    },

    _renderQueueItem(item) {
        const list = document.getElementById('upload-file-list');
        if (list?.dataset.virtual === '1') {
            this._keepActiveUploadItemInView(false);
            this._scheduleVirtualQueueRender();
            return;
        }

        const row = list ? this._getRenderedQueueRow(item.id) : null;
        if (!row) {
            this.renderQueue();
            return;
        }

        row.className = `file-list-item status-${item.status}`;

        const statusEl = row.querySelector('.file-status');
        if (statusEl) statusEl.textContent = item.message || '';

        const progressWrap = row.querySelector('.file-progress');
        const progressBar = row.querySelector('.file-progress-bar');
        const progress = Math.max(0, Math.min(100, item.progress || 0));
        if (progressWrap) progressWrap.style.display = progress > 0 ? 'block' : 'none';
        if (progressBar) progressBar.style.width = progress + '%';

        this._renderQueueActions(row, item);
    },

    _trackActiveUploadItem(id) {
        this._activeUploadItemId = id;
        requestAnimationFrame(() => this._keepActiveUploadItemInView(false));
    },

    _keepActiveUploadItemInView(smooth = true) {
        if (!this._activeUploadItemId) return;
        const list = document.getElementById('upload-file-list');
        if (!list || list.scrollHeight <= list.clientHeight) return;

        if (list.dataset.virtual === '1') {
            const index = this._getQueueIndex(this._activeUploadItemId);
            if (index === -1) return;
            const top = index * this._virtualQueueRowHeight;
            const bottom = top + this._virtualQueueRowHeight;
            this._scrollListToRange(list, top, bottom, smooth);
            this._scheduleVirtualQueueRender();
            return;
        }

        const row = this._getRenderedQueueRow(this._activeUploadItemId);
        if (!row) return;
        this._scrollListToRange(list, row.offsetTop, row.offsetTop + row.offsetHeight, smooth);
    },

    _scrollListToRange(list, top, bottom, smooth) {
        const currentTop = list.scrollTop;
        const currentBottom = currentTop + list.clientHeight;
        let nextTop = null;

        if (top < currentTop) {
            nextTop = top;
        } else if (bottom > currentBottom) {
            nextTop = bottom - list.clientHeight;
        }

        if (nextTop === null) return;
        nextTop = Math.max(0, nextTop);

        if (typeof list.scrollTo === 'function') {
            list.scrollTo({ top: nextTop, behavior: smooth ? 'smooth' : 'auto' });
        } else {
            list.scrollTop = nextTop;
        }
    },
    
    /**
     * 开始批量上传
     */
    async startBatchUpload() {
        if (this.isUploading) {
            PicAPI.UI.showToast('正在上传中...', 'warning');
            return;
        }

        // Route based on current tab
        if (this.currentTab === 'url') {
            return this.uploadByUrl();
        }
        if (this.currentTab === '301') {
            return this.uploadBy301();
        }
        
        const pendingItems = [];
        for (let i = 0; i < this.queue.length; i++) {
            if (this.queue[i].status === 'pending') {
                pendingItems.push(this.queue[i]);
            }
        }
        if (pendingItems.length === 0) {
            PicAPI.UI.showToast('没有待上传的文件', 'warning');
            return;
        }
        
        this.isUploading = true;
        
        // 显示总进度
        const totalContainer = document.getElementById('total-progress-container');
        if (totalContainer) totalContainer.style.display = 'block';
        
        let completed = 0;
        let cursor = 0;
        const total = pendingItems.length;
        const hasHeavyFile = pendingItems.some(item =>
            item.fileType === 'zip' || (item.file && item.file.size >= 12 * 1024 * 1024)
        );
        const concurrency = hasHeavyFile ? 1 : Math.min(this._batchConcurrency, total);
        
        const uploadNext = async () => {
            while (cursor < pendingItems.length) {
                const item = pendingItems[cursor++];
                this._trackActiveUploadItem(item.id);
                try {
                    if (item.fileType === 'zip') {
                        await this._uploadZipFile(item);
                    } else {
                        await this._uploadImageFile(item);
                    }
                    completed++;
                } catch (error) {
                    console.error('上传失败:', item.file.name, error);
                    this.updateItemStatus(item.id, 'error', this.formatUploadError(error));
                }

                // 更新总进度
                const totalProgress = Math.floor((completed / total) * 100);
                this._scheduleTotalProgressUpdate(totalProgress);
            }
        };

        await Promise.all(Array.from({ length: concurrency }, uploadNext));
        
        this.isUploading = false;
        
        // 隐藏总进度
        setTimeout(() => {
            if (totalContainer) totalContainer.style.display = 'none';
        }, 1000);
        
        // 刷新图片列表
        if (PicAPI.Images) {
            PicAPI.Images.loadImages(1);
        }
        if (PicAPI.Stats) {
            PicAPI.Stats.load();
        }
        
        PicAPI.UI.showToast(`上传完成: ${completed}/${total}`, 'success');
    },
    
    /**
     * 上传图片文件（内部方法）
     */
    _scheduleTotalProgressUpdate(progress) {
        this._pendingTotalProgress = Math.max(0, Math.min(100, progress || 0));
        if (this._totalProgressScheduled) return;

        this._totalProgressScheduled = true;
        requestAnimationFrame(() => {
            this._totalProgressScheduled = false;
            PicAPI.UI.updateProgress('total-progress-bar', this._pendingTotalProgress);
        });
    },

    async _uploadImageFile(item) {
        let uploadFile = item.file;
        const originalSize = uploadFile.size;
        
        // 客户端压缩
        if (!item.compressed && 
            uploadFile.type.startsWith('image/') && 
            uploadFile.type !== 'image/gif' &&
            originalSize > PicAPI.ImageCompress.config.targetSize) {
            
            this.updateItemStatus(item.id, 'compressing', '客户端压缩中...', 0, true);
            
            try {
                const compressed = await PicAPI.ImageCompress.compressImage(uploadFile, (msg) => {
                    this.updateItemStatus(item.id, 'compressing', msg, 50, true);
                });
                
                if (compressed && compressed.size < originalSize) {
                    uploadFile = compressed;
                    item.compressed = true;
                    const ratio = ((1 - compressed.size / originalSize) * 100).toFixed(0);
                    this.updateItemStatus(item.id, 'compressing', `压缩完成 -${ratio}%`, 100, false);
                }
            } catch (e) {
                console.warn('压缩失败:', e);
                this.updateItemStatus(item.id, 'compressing', '压缩失败，上传原图', 100, false);
            }
        }
        
        this.updateItemStatus(item.id, 'uploading', '上传中...', 0, false);

        // Large files use chunked upload
        if (uploadFile.size > PicAPI.ResumableUploader.CHUNK_SIZE) {
            const userId = this._getSelectedUploadUserId();
            const manualType = this._getSelectedUploadType();

            const result = await PicAPI.ResumableUploader.upload(
                uploadFile,
                userId,
                manualType,
                item.compressed,
                (progress) => {
                    const msg = `上传中 ${progress.percent}% · ${progress.speed} · 剩余 ${progress.eta}`;
                    this.updateItemStatus(item.id, 'uploading', msg, progress.percent, false);
                    this.updateMiniIndicator(msg);
                }
            );

            if (result !== false) {
                this.updateItemStatus(item.id, 'success', '上传成功', 100, false);
                return;
            }
            // Fallback to simple upload if chunked init failed
        }
        
        const formData = new FormData();
        formData.append('upload_method', 'file');
        formData.append('manual_type', this._getSelectedUploadType());
        formData.append('user_id', this._getSelectedUploadUserId());
        formData.append('client_compressed', item.compressed ? '1' : '0');
        formData.append('file', uploadFile, item.file.name.replace(/\.[^.]+$/, '.webp'));
        
        // 带重试的上传
        await this._uploadWithRetry(item, formData);
    },
    
    /**
     * 带重试机制的上传
     */
    async _uploadWithRetry(item, formData, maxRetries = 3) {
        let retryCount = 0;
        
        const doUpload = () => new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open('POST', '/api/admin/images/upload');
            xhr.setRequestHeader('X-CSRF-Token', PicAPI.State?.csrfToken || '');
            
            let lastUpdate = 0;
            xhr.upload.onprogress = (e) => {
                const now = Date.now();
                if (now - lastUpdate < 200) return;
                lastUpdate = now;
                
                if (e.lengthComputable) {
                    const pct = Math.floor(e.loaded / e.total * 100);
                    this.updateItemStatus(item.id, 'uploading', '上传中...', pct, false);
                }
            };
            
            xhr.onload = () => {
                if (xhr.status >= 200 && xhr.status < 300) {
                    try {
                        const data = JSON.parse(xhr.responseText);
                        if (data.success) {
                            this.updateItemStatus(item.id, 'success', '上传成功', 100, false);
                            resolve(data);
                        } else {
                            reject(new Error(this.formatUploadError(data)));
                        }
                    } catch (e) {
                        reject(new Error(this.formatUploadError(xhr.responseText, '响应解析失败')));
                    }
                } else if (xhr.status === 429 && retryCount < maxRetries) {
                    // 429 Too Many Requests - 等待后重试
                    retryCount++;
                    this.updateItemStatus(item.id, 'uploading', `请求过快，${retryCount}秒后重试...`, 0, true);
                    setTimeout(() => {
                        doUpload().then(resolve).catch(reject);
                    }, retryCount * 1000);
                } else {
                    reject(new Error(this.formatUploadError(xhr.responseText)));
                }
            };
            
            xhr.onerror = () => {
                if (retryCount < maxRetries) {
                    retryCount++;
                    this.updateItemStatus(item.id, 'uploading', `网络错误，${retryCount}秒后重试...`, 0, true);
                    setTimeout(() => {
                        doUpload().then(resolve).catch(reject);
                    }, retryCount * 1000);
                } else {
                    reject(new Error('网络错误'));
                }
            };
            
            xhr.timeout = 60000;
            xhr.ontimeout = () => {
                if (retryCount < maxRetries) {
                    retryCount++;
                    this.updateItemStatus(item.id, 'uploading', `请求超时，${retryCount}秒后重试...`, 0, true);
                    setTimeout(() => {
                        doUpload().then(resolve).catch(reject);
                    }, retryCount * 1000);
                } else {
                    reject(new Error('请求超时'));
                }
            };
            
            xhr.send(formData);
        });
        
        return doUpload();
    },
    
    /**
     * 上传ZIP文件（使用分片上传）
     */
    async _uploadZipFile(item) {
        const userId = this._getSelectedUploadUserId();
        const manualType = this._getSelectedUploadType();

        this.updateItemStatus(item.id, 'uploading', '初始化分片上传...', 0, false);

        const result = await PicAPI.ResumableUploader.upload(
            item.file,
            userId,
            manualType,
            false,
            (progress) => {
                const msg = `上传中 ${progress.percent}% · ${progress.speed} · 剩余 ${progress.eta}`;
                this.updateItemStatus(item.id, 'uploading', msg, progress.percent, false);
                this.updateMiniIndicator(msg);
            }
        );

        if (result === false) {
            // File too small for chunked upload or init failed, use simple upload
            this.updateItemStatus(item.id, 'uploading', '上传中...', 0, false);
            const formData = new FormData();
            formData.append('upload_method', 'zip');
            formData.append('manual_type', manualType);
            formData.append('user_id', userId);
            formData.append('file', item.file);
            await this._uploadWithRetry(item, formData);
        } else {
            this.updateItemStatus(item.id, 'success', '上传成功', 100, false);
        }
    },
    
    /**
     * 重试上传
     */
    async retryUpload(id) {
        const item = this._getQueueItem(id);
        if (!item) return;
        
        item.status = 'pending';
        item.progress = 0;
        item.message = '等待上传';
        this.renderQueue();
        
        // 开始上传
        this.startBatchUpload();
    },
    
    /**
     * 初始化全局拖拽上传
     */
    _initGlobalDragDrop() {
        if (this._globalDragBound) return;
        this._globalDragBound = true;

        let globalDragCounter = 0;
        let wasModalOpenBeforeDrag = false;
        
        document.body.addEventListener('dragenter', (e) => {
            if (!this._eventHasFiles(e)) return;
            e.preventDefault();
            globalDragCounter++;
            
            if (globalDragCounter === 1) {
                const modal = document.getElementById('uploadModal');
                wasModalOpenBeforeDrag = modal?.classList.contains('active') || false;
                document.body.classList.add('global-dragging');
                
                if (!wasModalOpenBeforeDrag) {
                    PicAPI.UI.showModal('uploadModal');
                }
                this.prepareModal(document.getElementById('uploadModal'));
            }
        });
        
        document.body.addEventListener('dragleave', (e) => {
            if (!this._eventHasFiles(e)) return;
            e.preventDefault();
            globalDragCounter = Math.max(0, globalDragCounter - 1);
            
            if (globalDragCounter === 0) {
                document.body.classList.remove('global-dragging');
                
                const hasFiles = this.queue.length > 0;
                if (!wasModalOpenBeforeDrag && !hasFiles) {
                    PicAPI.UI.closeModal('uploadModal');
                }
            }
        });
        
        document.body.addEventListener('dragover', (e) => {
            if (!this._eventHasFiles(e)) return;
            e.preventDefault();
        });
        
        document.body.addEventListener('drop', (e) => {
            if (!this._eventHasFiles(e)) return;
            e.preventDefault();
            globalDragCounter = 0;
            document.body.classList.remove('global-dragging');
            if (e.__picapiUploadHandled) return;

            let modal = document.getElementById('uploadModal');
            if (!modal || !modal.classList.contains('active')) {
                PicAPI.UI.showModal('uploadModal');
                modal = document.getElementById('uploadModal');
            }
            this.prepareModal(modal);

            const files = e.dataTransfer?.files;
            if (files && files.length > 0) {
                this.addFiles(files);
            }
        });
    },

    _eventHasFiles(e) {
        const types = e?.dataTransfer?.types;
        if (!types) return false;
        return Array.from(types).includes('Files');
    },
    
    /**
     * 初始化拖拽区域
     */
    _initDropZone(modal = document.getElementById('uploadModal')) {
        const dropZone = modal?.querySelector('#drop-zone') || document.getElementById('drop-zone');
        if (!dropZone) return;
        if (dropZone.dataset.uploadDropBound === '1') return;
        dropZone.dataset.uploadDropBound = '1';
        
        let dragCounter = 0;
        
        dropZone.addEventListener('dragenter', (e) => {
            e.preventDefault();
            e.stopPropagation();
            dragCounter++;
            dropZone.classList.add('drag-active');
        });
        
        dropZone.addEventListener('dragleave', (e) => {
            e.preventDefault();
            e.stopPropagation();
            dragCounter--;
            if (dragCounter === 0) {
                dropZone.classList.remove('drag-active');
            }
        });
        
        dropZone.addEventListener('dragover', (e) => {
            e.preventDefault();
            e.stopPropagation();
        });
        
        dropZone.addEventListener('drop', (e) => {
            e.preventDefault();
            e.__picapiUploadHandled = true;
            dragCounter = 0;
            dropZone.classList.remove('drag-active');
            
            const files = e.dataTransfer.files;
            if (files.length > 0) {
                this.addFiles(files);
            }
        });
    },
    
    /**
     * 初始化模态框事件
     */
    _initModalEvents(uploadModal = document.getElementById('uploadModal')) {
        if (uploadModal) {
            if (uploadModal.dataset.uploadModalBound === '1') return;
            uploadModal.dataset.uploadModalBound = '1';
            uploadModal.addEventListener('click', (e) => {
                if (e.target === uploadModal) {
                    PicAPI.UI.closeModal('uploadModal');
                }
            });
        }
    }
};

/**
 * PicAPI Admin - 分片上传模块
 * 支持大文件断点续传、并发上传、速度/ETA 计算
 */
PicAPI.ResumableUploader = {
	CHUNK_SIZE: 2 * 1024 * 1024,
	CONCURRENCY: 3,
	MAX_RETRIES: 3,
	MAX_CHUNK_SIZE: 8 * 1024 * 1024,

	/**
	 * Upload a file using chunked upload if it exceeds CHUNK_SIZE,
	 * otherwise return false to indicate fallback to simple upload.
	 */
	async upload(file, userId, manualType, clientCompressed, onProgress) {
		const chunkSize = this.chooseChunkSize(file);
		if (!file || file.size <= chunkSize) {
			return false;
		}

		const totalChunks = Math.ceil(file.size / chunkSize);
		let uploadId = null;

		try {
			// 1. Init upload
			uploadId = await this.initUpload(file, userId, manualType, clientCompressed, totalChunks, chunkSize);
		} catch (e) {
			console.warn('分片上传初始化失败，降级为普通上传:', e);
			return false;
		}

		// 2. Query progress for resume
		let receivedChunks = [];
		try {
			receivedChunks = await this.queryProgress(uploadId);
		} catch (e) {
			// Ignore - upload all chunks
		}

		// 3. Build list of chunks to upload
		const remaining = [];
		const receivedSet = new Set(receivedChunks.map(Number));
		for (let i = 0; i < totalChunks; i++) {
			if (!receivedSet.has(i)) {
				remaining.push(i);
			}
		}

		// 4. Upload chunks with concurrency control
		const startTime = Date.now();
		let uploadedBytes = Math.min(file.size, receivedChunks.length * chunkSize);
		let completedCount = receivedChunks.length;
		const concurrency = Math.min(this.chooseConcurrency(file), remaining.length);
		let cursor = 0;

		const uploadNext = async () => {
			while (cursor < remaining.length) {
				const idx = remaining[cursor++];
				const start = idx * chunkSize;
				const end = Math.min(start + chunkSize, file.size);
				const chunk = file.slice(start, end);

				await this.uploadChunk(uploadId, idx, chunk);

				completedCount++;
				uploadedBytes += (end - start);

				if (typeof onProgress === 'function') {
					const pct = Math.floor((completedCount / totalChunks) * 100);
					const elapsed = (Date.now() - startTime) / 1000;
					const speed = elapsed > 0 ? uploadedBytes / elapsed : 0;
					const remainingBytes = file.size - uploadedBytes;
					const eta = speed > 0 ? remainingBytes / speed : 0;
					onProgress({
						percent: pct,
						speed: this.formatSpeed(speed),
						eta: this.formatETA(eta),
						uploaded: completedCount,
						total: totalChunks
					});
				}
			}
		};

		const workers = [];
		for (let i = 0; i < concurrency; i++) {
			workers.push(uploadNext());
		}
		await Promise.all(workers);

		// 5. Complete upload
		const result = await this.completeUpload(uploadId);
		return result;
	},

	/**
	 * POST /api/admin/uploads/init
	 */
	chooseChunkSize(file) {
		const size = file?.size || 0;
		if (size >= 200 * 1024 * 1024) return this.MAX_CHUNK_SIZE;
		if (size >= 64 * 1024 * 1024) return 4 * 1024 * 1024;
		return this.CHUNK_SIZE;
	},

	chooseConcurrency(file) {
		const connection = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
		const saveData = !!connection?.saveData;
		const cores = navigator.hardwareConcurrency || 4;
		const size = file?.size || 0;

		if (saveData || cores <= 2) return 1;
		if (size >= 200 * 1024 * 1024) return Math.min(2, this.CONCURRENCY);
		return Math.max(1, Math.min(this.CONCURRENCY, Math.floor(cores / 2)));
	},

	async initUpload(file, userId, manualType, clientCompressed, totalChunks, chunkSize) {
		const initBody = {
			original_name: file.name,
			total_size: file.size,
			chunk_size: chunkSize,
			total_chunks: totalChunks,
			user_id: userId,
			manual_type: manualType || null,
			client_compressed: clientCompressed ? 1 : 0
		};
		const res = await fetch('/api/admin/uploads/init', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-CSRF-Token': PicAPI.State?.csrfToken || ''
			},
			body: JSON.stringify(initBody)
		});

		if (!res.ok) {
			throw new Error(PicAPI.Upload?.formatUploadError(
				await this.readErrorPayload(res),
				'初始化失败'
			));
		}

		const data = await res.json();
		if (!data.upload_id) {
			throw new Error('未返回 upload_id');
		}
		return data.upload_id;
	},

	/**
	 * POST /api/admin/uploads/chunk with retry
	 */
	async uploadChunk(uploadId, chunkIndex, chunk) {
		const delays = [1000, 2000, 4000];

		for (let attempt = 0; attempt <= this.MAX_RETRIES; attempt++) {
			try {
				const formData = new FormData();
				formData.append('upload_id', uploadId);
				formData.append('chunk_index', chunkIndex);
				formData.append('file', chunk);

				const res = await fetch('/api/admin/uploads/chunk', {
					method: 'POST',
					headers: {
						'X-CSRF-Token': PicAPI.State?.csrfToken || ''
					},
					body: formData
				});

				if (!res.ok) {
					throw new Error(PicAPI.Upload?.formatUploadError(
						await this.readErrorPayload(res),
						'HTTP ' + res.status
					));
				}

				return true;
			} catch (e) {
				if (attempt >= this.MAX_RETRIES) {
					throw new Error('分片 ' + chunkIndex + ' 上传失败: ' + e.message);
				}
				const delay = delays[attempt] || 4000;
				await new Promise(r => setTimeout(r, delay));
			}
		}
	},

	/**
	 * POST /api/admin/uploads/complete
	 */
	async completeUpload(uploadId) {
		const formData = new FormData();
		formData.append('upload_id', uploadId);

		const res = await fetch('/api/admin/uploads/complete', {
			method: 'POST',
			headers: {
				'X-CSRF-Token': PicAPI.State?.csrfToken || ''
			},
			body: formData
		});

		if (!res.ok) {
			throw new Error(PicAPI.Upload?.formatUploadError(
				await this.readErrorPayload(res),
				'完成上传失败'
			));
		}

		return await res.json();
	},

	/**
	 * GET /api/admin/uploads/status?upload_id=xxx
	 */
	async queryProgress(uploadId) {
		const res = await fetch('/api/admin/uploads/status?upload_id=' + encodeURIComponent(uploadId), {
			headers: {
				'X-CSRF-Token': PicAPI.State?.csrfToken || ''
			}
		});

		if (!res.ok) {
			return [];
		}

		const data = await res.json();
		return Array.isArray(data.chunks_received) ? data.chunks_received : [];
	},

	async readErrorPayload(res) {
		const text = await res.text().catch(() => '');
		if (!text) return null;
		try {
			return JSON.parse(text);
		} catch (e) {
			return text;
		}
	},

	/**
	 * Format upload speed
	 */
	formatSpeed(bytesPerSec) {
		if (bytesPerSec <= 0) return '0 KB/s';
		const MB = 1024 * 1024;
		if (bytesPerSec >= MB) {
			return (bytesPerSec / MB).toFixed(1) + ' MB/s';
		}
		return (bytesPerSec / 1024).toFixed(0) + ' KB/s';
	},

	/**
	 * Format ETA in seconds to human readable
	 */
	formatETA(seconds) {
		if (seconds <= 0 || !isFinite(seconds)) return '--';
		const s = Math.ceil(seconds);
		if (s < 60) return s + '秒';
		const m = Math.floor(s / 60);
		const rem = s % 60;
		if (m < 60) return m + '分' + (rem > 0 ? rem + '秒' : '');
		const h = Math.floor(m / 60);
		return h + '时' + (m % 60) + '分';
	}
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.Upload = PicAPI.Upload;
window.PicAPI.ResumableUploader = PicAPI.ResumableUploader;
