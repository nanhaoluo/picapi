/**
 * PicAPI Admin - 上传模块
 * 处理文件上传、队列管理、拖拽上传
 */

'use strict';

PicAPI.Upload = {
    queue: [],
    isUploading: false,
    uploadIndicator: null,
    
    /**
     * 初始化上传功能
     */
    init() {
        this._initGlobalDragDrop();
        this._initDropZone();
        this._initModalEvents();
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
                <button class="btn-retry" onclick="PicAPI.Upload.retryUpload('${item.id}')" title="重试">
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
                        <button class="btn-remove" onclick="PicAPI.Upload.removeFile('${item.id}')" title="移除">×</button>
                    ` : ''}
                </div>
                ${item.progress > 0 ? `
                    <div class="file-progress">
                        <div class="file-progress-bar" style="width: ${item.progress}%"></div>
                    </div>
                ` : ''}
            `;
            
            list.appendChild(li);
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
        
        const formData = new FormData();
        formData.append('upload_method', 'file');
        formData.append('manual_type', document.getElementById('upload-type')?.value || 'pc');
        formData.append('user_id', document.getElementById('upload-user-id')?.value || PicAPI.State.currentUserId);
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
     * 上传ZIP文件（内部方法）
     */
    async _uploadZipFile(item) {
        // ZIP上传逻辑（分片上传）
        this.updateItemStatus(item.id, 'uploading', 'ZIP上传功能开发中...', 0, false);
        throw new Error('ZIP上传功能开发中');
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

window.PicAPI = window.PicAPI || {};
window.PicAPI.Upload = PicAPI.Upload;
