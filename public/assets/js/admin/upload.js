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
                        manual_type: document.getElementById('upload-type')?.value || '',
                        user_id: document.getElementById('upload-user-id')?.value || PicAPI.State.currentUserId,
                        category_id: document.getElementById('upload-category-id')?.value || ''
                    })
                });
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                const data = await res.json();
                if (data.success) {
                    completed++;
                } else {
                    PicAPI.UI.showToast('上传失败: ' + (data.error || url), 'error');
                }
            } catch (e) {
                console.error('URL upload failed:', url, e);
                PicAPI.UI.showToast('网络错误: ' + url, 'error');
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
                        manual_type: document.getElementById('upload-type')?.value || '',
                        user_id: document.getElementById('upload-user-id')?.value || PicAPI.State.currentUserId,
                        category_id: document.getElementById('upload-category-id')?.value || ''
                    })
                });
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                const data = await res.json();
                if (data.success) {
                    completed++;
                } else {
                    PicAPI.UI.showToast('上传失败: ' + (data.error || url), 'error');
                }
            } catch (e) {
                console.error('301 upload failed:', url, e);
                PicAPI.UI.showToast('网络错误: ' + url, 'error');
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

    /**
     * 初始化上传功能
     */
    init() {
        this._initGlobalDragDrop();
        this._initDropZone();
        this._initModalEvents();
        const userSel = document.getElementById('upload-user-id');
        if (userSel) userSel.addEventListener('change', () => this._loadCategoriesForUser(userSel.value));
    },

    async _loadCategoriesForUser(userId) {
        const sel = document.getElementById('upload-category-id');
        if (!sel) return;
        sel.innerHTML = '<option value="">未分类</option>';
        if (!userId) return;
        try {
            const res = await fetch('/api/admin/categories?user_id=' + userId, {
                headers: { 'X-CSRF-Token': PicAPI.State?.csrfToken || '' }
            });
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            const data = await res.json();
            const cats = data.categories || [];
            sel.innerHTML = '<option value="">未分类</option>' +
                cats.map(c => '<option value="' + c.id + '">' + PicAPI.Utils.escapeHtml(c.name) + '</option>').join('');
        } catch (e) {
            console.error('加载分类失败:', e);
        }
    },
    
    /**
     * 添加文件到队列
     */
    addFiles(files) {
        let added = 0;
        
        for (const file of files) {
            // 检查是否已存在
            const exists = this.queue.some(item => 
                item.file.name === file.name && 
                item.file.size === file.size
            );
            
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
                message: '等待上传'
            });
            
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
        this.queue = this.queue.filter(item => item.id !== id);
        this.renderQueue();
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
            return;
        }
        
        list.classList.add('has-items');
        list.innerHTML = '';
        
        this.queue.forEach(item => {
            const li = document.createElement('div');
            li.className = `file-list-item status-${item.status}`;
            li.dataset.id = item.id;
            
            const sizeStr = PicAPI.Utils.formatBytes(item.file.size);
            const icon = item.fileType === 'zip' ? '📦' : '🖼️';
            
            // 错误状态显示重试按钮
            const retryBtn = item.status === 'error' ? `
                <button class="btn-retry" data-id="${item.id}" title="重试">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M17.65 6.35C16.2 4.9 14.21 4 12 4c-4.42 0-7.99 3.58-7.99 8s3.57 8 7.99 8c3.73 0 6.84-2.55 7.73-6h-2.08c-.82 2.33-3.04 4-5.65 4-3.31 0-6-2.69-6-6s2.69-6 6-6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35z"/>
                    </svg>
                </button>
            ` : '';
            
            li.innerHTML = `
                <div class="file-info">
                    <span class="file-icon">${icon}</span>
                    <div class="file-details">
                        <div class="file-name" title="${PicAPI.Utils.escapeHtml(item.file.name)}">
                            ${PicAPI.Utils.escapeHtml(item.file.name)}
                        </div>
                        <div class="file-meta">
                            <span class="file-size">${sizeStr}</span>
                            <span class="file-status">${item.message}</span>
                        </div>
                    </div>
                </div>
                <div class="file-actions">
                    ${retryBtn}
                    ${item.status === 'pending' ? `
                        <button class="btn-remove" data-id="${item.id}" title="移除">×</button>
                    ` : ''}
                </div>
                ${item.progress > 0 ? `
                    <div class="file-progress">
                        <div class="file-progress-bar" style="width: ${item.progress}%"></div>
                    </div>
                ` : ''}
            `;
            
            list.appendChild(li);
            
            // Bind events
            const removeBtn = li.querySelector('.btn-remove');
            if (removeBtn) {
                removeBtn.addEventListener('click', () => this.removeFile(item.id));
            }
            
            const retryBtnEl = li.querySelector('.btn-retry');
            if (retryBtnEl) {
                retryBtnEl.addEventListener('click', () => this.retryUpload(item.id));
            }
        });
    },
    
    /**
     * 更新队列项状态
     */
    updateItemStatus(id, status, message = '', progress = 0, isProcessing = false) {
        const item = this.queue.find(i => i.id === id);
        if (!item) return;
        
        item.status = status;
        item.message = message;
        item.progress = progress;
        
        this.renderQueue();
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
        
        const pendingItems = this.queue.filter(item => item.status === 'pending');
        if (pendingItems.length === 0) {
            PicAPI.UI.showToast('没有待上传的文件', 'warning');
            return;
        }
        
        this.isUploading = true;
        
        // 显示总进度
        const totalContainer = document.getElementById('total-progress-container');
        if (totalContainer) totalContainer.style.display = 'block';
        
        let completed = 0;
        const total = pendingItems.length;
        
        for (const item of pendingItems) {
            try {
                if (item.fileType === 'zip') {
                    await this._uploadZipFile(item);
                } else {
                    await this._uploadImageFile(item);
                }
                completed++;
            } catch (error) {
                console.error('上传失败:', item.file.name, error);
                this.updateItemStatus(item.id, 'error', error.message || '上传失败');
            }
            
            // 更新总进度
            const totalProgress = Math.floor((completed / total) * 100);
            PicAPI.UI.updateProgress('total-progress-bar', totalProgress);
        }
        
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
            const userId = document.getElementById('upload-user-id')?.value || PicAPI.State.currentUserId;
            const manualType = document.getElementById('upload-type')?.value || 'pc';
            const chunkCatId = document.getElementById('upload-category-id')?.value || '';

            const result = await PicAPI.ResumableUploader.upload(
                uploadFile,
                userId,
                manualType,
                item.compressed,
                (progress) => {
                    const msg = `上传中 ${progress.percent}% · ${progress.speed} · 剩余 ${progress.eta}`;
                    this.updateItemStatus(item.id, 'uploading', msg, progress.percent, false);
                    this.updateMiniIndicator(msg);
                },
                chunkCatId
            );

            if (result !== false) {
                this.updateItemStatus(item.id, 'success', '上传成功', 100, false);
                return;
            }
            // Fallback to simple upload if chunked init failed
        }
        
        const formData = new FormData();
        formData.append('upload_method', 'file');
        formData.append('manual_type', document.getElementById('upload-type')?.value || 'pc');
        formData.append('user_id', document.getElementById('upload-user-id')?.value || PicAPI.State.currentUserId);
        formData.append('client_compressed', item.compressed ? '1' : '0');
        const catId = document.getElementById('upload-category-id')?.value || '';
        if (catId) formData.append('category_id', catId);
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
                            reject(new Error(data.error || '上传失败'));
                        }
                    } catch (e) {
                        reject(new Error('响应解析失败'));
                    }
                } else if (xhr.status === 429 && retryCount < maxRetries) {
                    // 429 Too Many Requests - 等待后重试
                    retryCount++;
                    this.updateItemStatus(item.id, 'uploading', `请求过快，${retryCount}秒后重试...`, 0, true);
                    setTimeout(() => {
                        doUpload().then(resolve).catch(reject);
                    }, retryCount * 1000);
                } else {
                    reject(new Error(xhr.responseText || '上传失败'));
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
        const userId = document.getElementById('upload-user-id')?.value || PicAPI.State.currentUserId;
        const manualType = document.getElementById('upload-type')?.value || '';

        this.updateItemStatus(item.id, 'uploading', '初始化分片上传...', 0, false);

        const zipChunkCatId = document.getElementById('upload-category-id')?.value || '';
        const result = await PicAPI.ResumableUploader.upload(
            item.file,
            userId,
            manualType,
            false,
            (progress) => {
                const msg = `上传中 ${progress.percent}% · ${progress.speed} · 剩余 ${progress.eta}`;
                this.updateItemStatus(item.id, 'uploading', msg, progress.percent, false);
                this.updateMiniIndicator(msg);
            },
            zipChunkCatId
        );

        if (result === false) {
            // File too small for chunked upload or init failed, use simple upload
            this.updateItemStatus(item.id, 'uploading', '上传中...', 0, false);
            const formData = new FormData();
            formData.append('upload_method', 'zip');
            formData.append('manual_type', manualType);
            formData.append('user_id', userId);
            const zipCatId = document.getElementById('upload-category-id')?.value || '';
            if (zipCatId) formData.append('category_id', zipCatId);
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
        const item = this.queue.find(i => i.id === id);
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
        let globalDragCounter = 0;
        let wasModalOpenBeforeDrag = false;
        const modal = document.getElementById('uploadModal');
        
        document.body.addEventListener('dragenter', (e) => {
            e.preventDefault();
            globalDragCounter++;
            
            if (globalDragCounter === 1) {
                wasModalOpenBeforeDrag = modal?.classList.contains('active') || false;
                document.body.classList.add('global-dragging');
                
                if (!wasModalOpenBeforeDrag) {
                    PicAPI.UI.showModal('uploadModal');
                }
            }
        });
        
        document.body.addEventListener('dragleave', (e) => {
            e.preventDefault();
            globalDragCounter--;
            
            if (globalDragCounter === 0) {
                document.body.classList.remove('global-dragging');
                
                const hasFiles = this.queue.length > 0;
                if (!wasModalOpenBeforeDrag && !hasFiles) {
                    PicAPI.UI.closeModal('uploadModal');
                }
            }
        });
        
        document.body.addEventListener('dragover', (e) => {
            e.preventDefault();
        });
        
        document.body.addEventListener('drop', (e) => {
            e.preventDefault();
            globalDragCounter = 0;
            document.body.classList.remove('global-dragging');
        });
    },
    
    /**
     * 初始化拖拽区域
     */
    _initDropZone() {
        const dropZone = document.getElementById('drop-zone');
        if (!dropZone) return;
        
        let dragCounter = 0;
        
        dropZone.addEventListener('dragenter', (e) => {
            e.preventDefault();
            dragCounter++;
            dropZone.classList.add('drag-active');
        });
        
        dropZone.addEventListener('dragleave', (e) => {
            e.preventDefault();
            dragCounter--;
            if (dragCounter === 0) {
                dropZone.classList.remove('drag-active');
            }
        });
        
        dropZone.addEventListener('dragover', (e) => {
            e.preventDefault();
        });
        
        dropZone.addEventListener('drop', (e) => {
            e.preventDefault();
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
    _initModalEvents() {
        const uploadModal = document.getElementById('uploadModal');
        if (uploadModal) {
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

	/**
	 * Upload a file using chunked upload if it exceeds CHUNK_SIZE,
	 * otherwise return false to indicate fallback to simple upload.
	 */
	async upload(file, userId, manualType, clientCompressed, onProgress, categoryId) {
		if (!file || file.size <= this.CHUNK_SIZE) {
			return false;
		}

		const totalChunks = Math.ceil(file.size / this.CHUNK_SIZE);
		let uploadId = null;

		try {
			// 1. Init upload
			uploadId = await this.initUpload(file, userId, manualType, clientCompressed, totalChunks, categoryId);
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
		for (let i = 0; i < totalChunks; i++) {
			if (receivedChunks.indexOf(i) === -1) {
				remaining.push(i);
			}
		}

		// 4. Upload chunks with concurrency control
		const startTime = Date.now();
		let uploadedBytes = receivedChunks.length * this.CHUNK_SIZE;
		let completedCount = receivedChunks.length;

		const uploadNext = async () => {
			while (remaining.length > 0) {
				const idx = remaining.shift();
				const start = idx * this.CHUNK_SIZE;
				const end = Math.min(start + this.CHUNK_SIZE, file.size);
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
		const concurrency = Math.min(this.CONCURRENCY, remaining.length);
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
	async initUpload(file, userId, manualType, clientCompressed, totalChunks, categoryId) {
		const initBody = {
			original_name: file.name,
			total_size: file.size,
			chunk_size: this.CHUNK_SIZE,
			total_chunks: totalChunks,
			user_id: userId,
			manual_type: manualType || null,
			client_compressed: clientCompressed ? 1 : 0
		};
		if (categoryId) initBody.category_id = categoryId;
		const res = await fetch('/api/admin/uploads/init', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-CSRF-Token': PicAPI.State?.csrfToken || ''
			},
			body: JSON.stringify(initBody)
		});

		if (!res.ok) {
			const err = await res.json().catch(() => ({}));
			throw new Error(err.error || '初始化失败');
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
					const err = await res.json().catch(() => ({}));
					throw new Error(err.error || 'HTTP ' + res.status);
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
			const err = await res.json().catch(() => ({}));
			throw new Error(err.error || '完成上传失败');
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
