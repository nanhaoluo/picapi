/**
 * PicAPI Admin - 图片压缩模块
 * 客户端图片压缩功能
 */

'use strict';

PicAPI.ImageCompress = {
    // 压缩配置
    config: {
        targetSize: 200 * 1024,      // 目标大小 200KB
        maxSize: 300 * 1024,         // 最大允许 300KB
        maxDimension: 2560,          // 最大边长 2560px
        minQuality: 0.3,             // 最低质量
        startQuality: 0.85,          // 起始质量
        qualityStep: 0.1,            // 质量递减步长
        scaleSteps: [1, 0.8, 0.6, 0.5, 0.4], // 缩放比例
    },
    
    /**
     * 压缩单个图片文件
     * @param {File} file - 原始文件
     * @param {Function} statusCallback - 状态回调函数
     * @returns {Promise<Blob|File>} 压缩后的文件
     */
    async compressImage(file, statusCallback = null) {
        // GIF不压缩
        if (file.type === 'image/gif') {
            return file;
        }
        
        // 小文件不需要压缩
        if (file.size <= this.config.targetSize) {
            return file;
        }
        
        const updateStatus = (msg) => {
            if (statusCallback) statusCallback(msg);
        };
        
        return new Promise((resolve, reject) => {
            const img = new Image();
            const url = URL.createObjectURL(file);
            
            img.onload = async () => {
                URL.revokeObjectURL(url);
                
                try {
                    const compressed = await this._compressImageElement(img, file, updateStatus);
                    resolve(compressed);
                } catch (error) {
                    console.error('压缩失败:', error);
                    resolve(file); // 失败时返回原文件
                }
            };
            
            img.onerror = () => {
                URL.revokeObjectURL(url);
                console.error('图片加载失败');
                resolve(file); // 加载失败返回原文件
            };
            
            img.src = url;
        });
    },
    
    /**
     * 压缩图片元素（内部方法）
     */
    async _compressImageElement(img, originalFile, updateStatus) {
        let w = img.width;
        let h = img.height;
        const originalW = w;
        const originalH = h;
        
        // 第一步：限制最大尺寸
        const MAX_DIM = this.config.maxDimension;
        if (w > MAX_DIM || h > MAX_DIM) {
            if (w > h) { 
                h = Math.round(h * (MAX_DIM / w)); 
                w = MAX_DIM; 
            } else { 
                w = Math.round(w * (MAX_DIM / h)); 
                h = MAX_DIM; 
            }
            updateStatus(`缩放: ${originalW}x${originalH} → ${w}x${h}`);
        }
        
        // 创建canvas
        const canvas = document.createElement('canvas');
        const ctx = canvas.getContext('2d');
        
        // 尝试不同的质量和尺寸组合
        for (const scale of this.config.scaleSteps) {
            const scaledW = Math.round(w * scale);
            const scaledH = Math.round(h * scale);
            
            // 最小尺寸保护
            if (scaledW < 200 || scaledH < 200) continue;
            
            canvas.width = scaledW;
            canvas.height = scaledH;
            ctx.clearRect(0, 0, scaledW, scaledH);
            ctx.drawImage(img, 0, 0, scaledW, scaledH);
            
            // 尝试不同质量
            let quality = this.config.startQuality;
            while (quality >= this.config.minQuality) {
                updateStatus(`压缩中: ${scaledW}x${scaledH}, 质量${Math.round(quality*100)}%`);
                
                try {
                    const blob = await this._canvasToBlob(canvas, 'image/webp', quality);
                    
                    if (blob && blob.size <= this.config.maxSize) {
                        const ratio = ((1 - blob.size / originalFile.size) * 100).toFixed(1);
                        updateStatus(`压缩完成: ${PicAPI.Utils.formatBytes(originalFile.size)} → ${PicAPI.Utils.formatBytes(blob.size)} (-${ratio}%)`);
                        return blob;
                    }
                } catch (e) {
                    console.warn('toBlob失败:', e);
                }
                
                quality -= this.config.qualityStep;
            }
        }
        
        // 所有尝试都失败，使用最大压缩
        updateStatus('使用最大压缩');
        canvas.width = Math.round(w * 0.4);
        canvas.height = Math.round(h * 0.4);
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
        
        try {
            const blob = await this._canvasToBlob(canvas, 'image/webp', 0.3);
            if (blob) return blob;
        } catch (e) {
            console.warn('最大压缩失败:', e);
        }
        
        // 实在不行返回原文件
        return originalFile;
    },
    
    /**
     * Canvas转Blob的Promise包装
     */
    _canvasToBlob(canvas, type, quality) {
        return new Promise((resolve, reject) => {
            try {
                canvas.toBlob(blob => {
                    if (blob) resolve(blob);
                    else reject(new Error('toBlob返回null'));
                }, type, quality);
            } catch (e) {
                reject(e);
            }
        });
    },
    
    /**
     * 批量压缩文件列表
     * @param {Array} files - 文件数组
     * @param {Function} progressCallback - 进度回调 (current, total)
     * @returns {Promise<Array>} 压缩后的文件数组
     */
    async compressBatch(files, progressCallback = null) {
        const results = [];
        
        for (let i = 0; i < files.length; i++) {
            const file = files[i];
            
            if (progressCallback) {
                progressCallback(i + 1, files.length, file.name);
            }
            
            // 只压缩图片且非GIF
            if (file.type.startsWith('image/') && 
                file.type !== 'image/gif' && 
                file.size > this.config.targetSize) {
                
                try {
                    const compressed = await this.compressImage(file);
                    results.push({
                        original: file,
                        compressed: compressed,
                        saved: file.size - compressed.size,
                        ratio: ((1 - compressed.size / file.size) * 100).toFixed(1)
                    });
                } catch (error) {
                    console.error('压缩失败:', file.name, error);
                    results.push({
                        original: file,
                        compressed: file,
                        saved: 0,
                        ratio: 0,
                        error: error.message
                    });
                }
            } else {
                // 不需要压缩的文件
                results.push({
                    original: file,
                    compressed: file,
                    saved: 0,
                    ratio: 0,
                    skipped: true
                });
            }
        }
        
        return results;
    }
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.ImageCompress = PicAPI.ImageCompress;
