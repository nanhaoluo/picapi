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
        qualitySearchRounds: 4,      // 二分质量搜索次数
        scaleSteps: [1, 0.75, 0.55], // 缩放比例
        batchConcurrency: 2,         // 批量压缩并发，避免主线程/内存被压满
        largeFileSize: 6 * 1024 * 1024,
        largeFileConcurrency: 1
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
        
        try {
            const source = await this._decodeImage(file);
            const compressed = await this._compressImageSource(source, file, updateStatus);
            this._releaseImageSource(source);
            return compressed;
        } catch (error) {
            console.error('压缩失败:', error);
            return file;
        }
    },

    /**
     * 解码图片。createImageBitmap 可减少 <img> 布局相关开销；失败时回退。
     */
    async _decodeImage(file) {
        if ('createImageBitmap' in window) {
            try {
                return await createImageBitmap(file, {
                    imageOrientation: 'from-image',
                    premultiplyAlpha: 'default',
                    colorSpaceConversion: 'default'
                });
            } catch (e) {
                console.warn('createImageBitmap 解码失败，回退 Image:', e);
            }
        }

        return await new Promise((resolve) => {
            const img = new Image();
            const url = URL.createObjectURL(file);

            img.onload = () => {
                URL.revokeObjectURL(url);
                resolve(img);
            };

            img.onerror = () => {
                URL.revokeObjectURL(url);
                resolve(null);
            };

            img.src = url;
        });
    },

    _releaseImageSource(source) {
        if (source && typeof source.close === 'function') {
            source.close();
        }
    },

    /**
     * 压缩图片源（内部方法）
     */
    async _compressImageSource(source, originalFile, updateStatus) {
        if (!source) return originalFile;

        let w = source.width || source.naturalWidth;
        let h = source.height || source.naturalHeight;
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

        const canvas = this._createCanvas();
        const ctx = canvas.getContext('2d', { alpha: true, desynchronized: true });
        if (!ctx) return originalFile;
        ctx.imageSmoothingEnabled = true;
        ctx.imageSmoothingQuality = 'medium';

        let bestBlob = null;
        let bestQuality = 0;

        for (const scale of this.config.scaleSteps) {
            const scaledW = Math.round(w * scale);
            const scaledH = Math.round(h * scale);

            // 最小尺寸保护
            if (scaledW < 200 || scaledH < 200) continue;

            this._resizeCanvas(canvas, scaledW, scaledH);
            ctx.clearRect(0, 0, scaledW, scaledH);
            ctx.drawImage(source, 0, 0, scaledW, scaledH);

            updateStatus(`压缩中: ${scaledW}x${scaledH}`);

            const result = await this._findBestQuality(canvas, this.config.maxSize);
            if (result.blob) {
                bestBlob = result.blob;
                bestQuality = result.quality;

                if (result.blob.size <= this.config.maxSize) {
                    const ratio = ((1 - result.blob.size / originalFile.size) * 100).toFixed(1);
                    updateStatus(`压缩完成: ${PicAPI.Utils.formatBytes(originalFile.size)} → ${PicAPI.Utils.formatBytes(result.blob.size)} (-${ratio}%)`);
                    this._resetCanvas(canvas);
                    return result.blob;
                }
            }

            await this._yieldToBrowser();
        }

        this._resetCanvas(canvas);

        if (bestBlob && bestBlob.size < originalFile.size) {
            updateStatus(`压缩完成: 质量${Math.round(bestQuality * 100)}%`);
            return bestBlob;
        }

        return originalFile;
    },

    _createCanvas() {
        if (typeof OffscreenCanvas !== 'undefined') {
            return new OffscreenCanvas(1, 1);
        }
        return document.createElement('canvas');
    },

    _resizeCanvas(canvas, width, height) {
        const nextWidth = Math.max(1, width);
        const nextHeight = Math.max(1, height);
        if (canvas.width !== nextWidth) canvas.width = nextWidth;
        if (canvas.height !== nextHeight) canvas.height = nextHeight;
    },

    _resetCanvas(canvas) {
        this._resizeCanvas(canvas, 1, 1);
    },

    async _findBestQuality(canvas, targetSize) {
        const minQuality = this.config.minQuality;
        const maxQuality = this.config.startQuality;
        const probeQuality = Math.min(maxQuality, 0.72);
        let probeBlob = null;

        try {
            probeBlob = await this._canvasToBlob(canvas, 'image/webp', probeQuality);
        } catch (e) {
            console.warn('toBlob探测失败:', e);
        }

        if (probeBlob && probeBlob.size > 0) {
            if (probeBlob.size <= targetSize && probeBlob.size >= targetSize * 0.72) {
                return {
                    blob: probeBlob,
                    quality: probeQuality
                };
            }
        }

        let low = minQuality;
        let high = maxQuality;
        let best = probeBlob && probeBlob.size <= targetSize ? probeBlob : null;
        let bestQuality = best ? probeQuality : minQuality;
        let smallest = probeBlob || null;
        let smallestQuality = probeBlob ? probeQuality : minQuality;

        if (probeBlob) {
            if (probeBlob.size > targetSize) {
                high = Math.max(minQuality, probeQuality - 0.04);
            } else {
                low = Math.min(maxQuality, probeQuality + 0.04);
            }
        }

        for (let i = 0; i < this.config.qualitySearchRounds; i++) {
            const quality = (low + high) / 2;
            let blob = null;

            try {
                blob = await this._canvasToBlob(canvas, 'image/webp', quality);
            } catch (e) {
                console.warn('toBlob失败:', e);
                break;
            }

            if (!blob) break;

            let retained = false;
            if (!smallest || blob.size < smallest.size) {
                smallest = blob;
                smallestQuality = quality;
                retained = true;
            }

            if (blob.size <= targetSize) {
                best = blob;
                bestQuality = quality;
                low = quality;
                retained = true;
            } else {
                high = quality;
            }

            if (!retained) blob = null;
        }

        return {
            blob: best || smallest,
            quality: best ? bestQuality : smallestQuality
        };
    },

    _yieldToBrowser() {
        return new Promise(resolve => {
            if ('requestIdleCallback' in window) {
                requestIdleCallback(resolve, { timeout: 80 });
            } else {
                setTimeout(resolve, 0);
            }
        });
    },

    /**
     * Canvas转Blob的Promise包装
     */
    _canvasToBlob(canvas, type, quality) {
        if (canvas.convertToBlob) {
            return canvas.convertToBlob({ type, quality });
        }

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
        const fileList = Array.from(files || []);
        const results = new Array(fileList.length);
        const hasLargeFile = fileList.some(file => file && file.size >= this.config.largeFileSize);
        const configuredConcurrency = hasLargeFile ? this.config.largeFileConcurrency : this.config.batchConcurrency;
        const concurrency = Math.max(1, Math.min(configuredConcurrency, fileList.length));
        let cursor = 0;
        let finished = 0;

        const worker = async () => {
            while (cursor < fileList.length) {
                const index = cursor++;
                const file = fileList[index];

                if (progressCallback) {
                    progressCallback(finished + 1, fileList.length, file.name);
                }

                results[index] = await this._compressBatchItem(file);
                finished++;
            }
        };

        await Promise.all(Array.from({ length: concurrency }, worker));
        return results;
    },

    async _compressBatchItem(file) {
        if (!file.type.startsWith('image/') ||
            file.type === 'image/gif' ||
            file.size <= this.config.targetSize) {
            return {
                original: file,
                compressed: file,
                saved: 0,
                ratio: 0,
                skipped: true
            };
        }

        try {
            const compressed = await this.compressImage(file);
            return {
                original: file,
                compressed: compressed,
                saved: Math.max(0, file.size - compressed.size),
                ratio: ((1 - compressed.size / file.size) * 100).toFixed(1)
            };
        } catch (error) {
            console.error('压缩失败:', file.name, error);
            return {
                original: file,
                compressed: file,
                saved: 0,
                ratio: 0,
                error: error.message
            };
        }
    }
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.ImageCompress = PicAPI.ImageCompress;
