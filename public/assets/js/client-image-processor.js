/**
 * 客户端图片处理器
 * 在浏览器端完成图片压缩、转换、哈希计算
 * 大幅减轻服务器负担
 */

class ClientImageProcessor {
	constructor() {
		this.maxSize = 200 * 1024; // 目标 200KB
		this.maxAllowedSize = 250 * 1024; // 最大容许 250KB
		this.minSize = 1024; // 最小 1KB
		this.optimalSize = 100 * 1024; // 最优 100KB
		this.maxDimension = 4096; // 最大尺寸
		this.chunkSize = 1024 * 1024; // 分片大小 1MB
		this.qualitySearchRounds = 4;
		this.scaleSteps = [1, 0.75, 0.55, 0.4];
		this.largeFileSize = 6 * 1024 * 1024;
		this.batchConcurrency = 2;
		this.largeFileBatchConcurrency = 1;
		this._capabilities = null;
	}

	debugLog(...args) {
		try {
			if (window.PicAPI?.debug === true || localStorage.getItem('picapi_debug') === '1') {
				console.debug(...args);
			}
		} catch (error) {
			// Ignore storage access failures in restricted browsing contexts.
		}
	}

	/**
	 * 检测浏览器能力
	 */
	detectCapabilities() {
		if (this._capabilities) {
			return this._capabilities;
		}

		this._capabilities = {
			canvas: !!document.createElement('canvas').getContext,
			webp: this.checkWebPSupport(),
			worker: typeof Worker !== 'undefined',
			crypto: typeof crypto !== 'undefined' && typeof crypto.subtle !== 'undefined',
			fileReader: typeof FileReader !== 'undefined',
			imageBitmap: typeof createImageBitmap !== 'undefined',
			offscreenCanvas: typeof OffscreenCanvas !== 'undefined'
		};
		return this._capabilities;
	}

	/**
	 * 检测 WebP 支持
	 */
	checkWebPSupport() {
		try {
			const canvas = document.createElement('canvas');
			canvas.width = 1;
			canvas.height = 1;
			return canvas.toDataURL('image/webp').indexOf('data:image/webp') === 0;
		} catch (error) {
			console.error('[客户端] WebP 支持检测失败:', error);
			return false;
		}
	}

	/**
	 * 主处理函数 - 压缩并转换为 WebP
	 */
	async processImage(file, options = {}) {
		if (!file) {
			return {
				success: false,
				error: '文件参数不能为空',
				fallbackToServer: true
			};
		}

		const capabilities = this.detectCapabilities();

		if (!capabilities.canvas || !capabilities.webp) {
			return {
				success: false,
				error: '浏览器不支持客户端处理',
				fallbackToServer: true
			};
		}

		try {
			this.debugLog(`[客户端] 开始处理: ${file.name}, 大小: ${(file.size / 1024).toFixed(2)}KB`);

			// 1. 读取图片
			const img = await this.loadImage(file);
			let result;
			let dimensions;

			try {
				// 2. 计算目标尺寸
				dimensions = this.calculateDimensions(img.width, img.height, options.type);

				// 3. 压缩并转换为 WebP
				result = await this.compressToWebP(img, dimensions, options);
			} finally {
				this.releaseImage(img);
				}

			if (!result.success) {
				return result;
			}

			// 4. 计算哈希
			const hash = await this.calculateHash(result.blob);

			// 5. 创建新文件对象
			const processedFile = new File([result.blob], `${hash}.webp`, {
				type: 'image/webp'
			});

			this.debugLog(`[客户端] 处理完成: ${(file.size / 1024).toFixed(2)}KB -> ${(result.blob.size / 1024).toFixed(2)}KB, 质量: ${result.quality}`);

			return {
				success: true,
				file: processedFile,
				hash: hash,
				originalSize: file.size,
				compressedSize: result.blob.size,
				quality: result.quality,
				dimensions: dimensions,
				clientCompressed: true
			};

		} catch (error) {
			console.error('[客户端] 处理失败:', error);
			return {
				success: false,
				error: error.message,
				fallbackToServer: true
			};
		}
	}

	/**
	 * 加载图片
	 */
	loadImage(file) {
		if (typeof createImageBitmap !== 'undefined') {
			return createImageBitmap(file, {
				imageOrientation: 'from-image',
				premultiplyAlpha: 'default',
				colorSpaceConversion: 'default'
			}).catch(() => this.loadImageElement(file));
		}

		return this.loadImageElement(file);
	}

	loadImageElement(file) {
		return new Promise((resolve, reject) => {
			if (!file) {
				reject(new Error('文件参数不能为空'));
				return;
			}

			const img = new Image();
			const url = URL.createObjectURL(file);

			img.onload = () => {
				URL.revokeObjectURL(url);
				resolve(img);
			};

			img.onerror = () => {
				URL.revokeObjectURL(url);
				reject(new Error('图片加载失败'));
			};

			img.src = url;
		});
	}

	releaseImage(image) {
		if (image && typeof image.close === 'function') {
			image.close();
		}
	}

	/**
	 * 计算目标尺寸
	 */
	calculateDimensions(width, height, type) {
		let targetWidth = width;
		let targetHeight = height;

		// 限制最大尺寸
		if (width > this.maxDimension || height > this.maxDimension) {
			const ratio = Math.min(this.maxDimension / width, this.maxDimension / height);
			targetWidth = Math.round(width * ratio);
			targetHeight = Math.round(height * ratio);
		}

		// 根据类型调整（可选）
		if (type === 'mobile' && width > height) {
			// 移动端横图可能需要额外处理
		}

		return {
			original: { width, height },
			target: { width: targetWidth, height: targetHeight },
			resized: targetWidth !== width || targetHeight !== height
		};
	}

	/**
	 * 压缩为 WebP
	 */
	async compressToWebP(img, dimensions, options = {}) {
		const canvas = this.createCanvas(dimensions.target.width, dimensions.target.height);
		const ctx = canvas.getContext('2d', { alpha: true, desynchronized: true });

		if (!ctx) {
			return {
				success: false,
				error: 'Canvas 2D 上下文创建失败'
			};
		}

		// 高质量缩放
		ctx.imageSmoothingEnabled = true;
		ctx.imageSmoothingQuality = 'medium';
		ctx.drawImage(img, 0, 0, dimensions.target.width, dimensions.target.height);

		let result = await this.findBestQuality(canvas, this.maxAllowedSize);
		if (result.blob && result.blob.size <= this.maxAllowedSize && result.blob.size >= this.minSize) {
			this.resetCanvas(canvas);
			return {
				success: true,
				blob: result.blob,
				quality: Math.round(result.quality * 100),
				warning: result.blob.size > this.maxSize ? '文件略大于目标但在容许范围内' : undefined
			};
		}

		// 如果还是太大，尝试进一步缩小尺寸
		for (const scale of this.scaleSteps.slice(1)) {
			const scaledWidth = Math.round(dimensions.target.width * scale);
			const scaledHeight = Math.round(dimensions.target.height * scale);

			this.resizeCanvas(canvas, scaledWidth, scaledHeight);
			ctx.drawImage(img, 0, 0, scaledWidth, scaledHeight);

			result = await this.findBestQuality(canvas, this.maxAllowedSize);
			if (result.blob && result.blob.size <= this.maxAllowedSize && result.blob.size >= this.minSize) {
				this.resetCanvas(canvas);
				return {
					success: true,
					blob: result.blob,
					quality: Math.round(result.quality * 100),
					scaled: scale
				};
				}

			await this.yieldToBrowser();
		}

		this.resetCanvas(canvas);
		return {
			success: false,
			error: '无法压缩到目标大小'
		};
	}

	createCanvas(width, height) {
		const canvas = typeof OffscreenCanvas !== 'undefined'
			? new OffscreenCanvas(width, height)
			: document.createElement('canvas');
		this.resizeCanvas(canvas, width, height);
		return canvas;
	}

	resizeCanvas(canvas, width, height) {
		const nextWidth = Math.max(1, width);
		const nextHeight = Math.max(1, height);
		if (canvas.width !== nextWidth) canvas.width = nextWidth;
		if (canvas.height !== nextHeight) canvas.height = nextHeight;
	}

	resetCanvas(canvas) {
		this.resizeCanvas(canvas, 1, 1);
	}

	async findBestQuality(canvas, targetSize) {
		const probeQuality = 0.72;
		let probeBlob = null;
		try {
			probeBlob = await this.canvasToBlob(canvas, 'image/webp', probeQuality);
		} catch (error) {
			console.warn('[客户端] WebP 质量探测失败:', error);
		}

		if (probeBlob && probeBlob.size > 0) {
			if (probeBlob.size <= targetSize && probeBlob.size >= targetSize * 0.72) {
				return {
					blob: probeBlob,
					quality: probeQuality
				};
			}
		}

		let low = 0.3;
		let high = 0.9;
		let best = probeBlob && probeBlob.size <= targetSize ? probeBlob : null;
		let bestQuality = best ? probeQuality : low;
		let smallest = probeBlob || null;
		let smallestQuality = probeBlob ? probeQuality : low;

		if (probeBlob) {
			if (probeBlob.size > targetSize) {
				high = Math.max(low, probeQuality - 0.04);
			} else {
				low = Math.min(high, probeQuality + 0.04);
			}
		}

		for (let i = 0; i < this.qualitySearchRounds; i++) {
			const quality = (low + high) / 2;
			let blob = await this.canvasToBlob(canvas, 'image/webp', quality);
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
	}

	/**
	 * Canvas 转 Blob
	 */
	canvasToBlob(canvas, type, quality) {
		if (canvas.convertToBlob) {
			return canvas.convertToBlob({ type, quality });
		}

		return new Promise((resolve, reject) => {
			try {
				canvas.toBlob(
					(blob) => {
						if (blob) {
							resolve(blob);
						} else {
							reject(new Error('Canvas 转换失败'));
						}
					},
					type,
					quality
				);
			} catch (error) {
				reject(new Error('Canvas toBlob 调用失败: ' + error.message));
			}
		});
	}

	yieldToBrowser() {
		return new Promise(resolve => {
			if ('requestIdleCallback' in window) {
				requestIdleCallback(resolve, { timeout: 80 });
			} else {
				setTimeout(resolve, 0);
			}
		});
	}

	/**
	 * 计算 SHA-256 哈希
	 */
	async calculateHash(blob) {
		try {
			const arrayBuffer = await blob.arrayBuffer();
			const hashBuffer = await crypto.subtle.digest('SHA-256', arrayBuffer);
			const hashArray = Array.from(new Uint8Array(hashBuffer));
			return hashArray.map(b => b.toString(16).padStart(2, '0')).join('');
		} catch (error) {
			console.error('[客户端] 哈希计算失败:', error);
			// 降级为时间戳+随机数
			return Date.now().toString(36) + Math.random().toString(36).substring(2);
		}
	}

	/**
	 * 批量处理图片
	 */
	async processBatch(files, options = {}, onProgress = null) {
		if (!files || files.length === 0) {
			return [];
		}

		const fileList = Array.from(files);
		const results = new Array(fileList.length);
		const total = fileList.length;
		const hasLargeFile = fileList.some(file => file && file.size >= this.largeFileSize);
		const concurrency = Math.max(1, Math.min(
			hasLargeFile ? this.largeFileBatchConcurrency : this.batchConcurrency,
			total
		));
		let cursor = 0;
		let finished = 0;

		const worker = async () => {
			while (cursor < total) {
				const i = cursor++;
				const file = fileList[i];
				try {
					const result = await this.processImage(file, options);
					results[i] = result;
				} catch (error) {
					console.error(`[客户端] 批量处理第 ${i + 1} 个文件失败:`, error);
					results[i] = {
						success: false,
						error: error.message,
						fallbackToServer: true
					};
				}

				finished++;
				if (onProgress) {
					onProgress({
						current: finished,
						total: total,
						file: file.name,
						result: results[i]
					});
				}
			}
		};

		await Promise.all(Array.from({ length: concurrency }, worker));

		return results;
	}

	/**
	 * 分片上传大文件
	 */
	async uploadLargeFile(file, uploadUrl, options = {}) {
		if (!file || !uploadUrl) {
			throw new Error('文件和上传地址不能为空');
		}

		const totalChunks = Math.ceil(file.size / this.chunkSize);
		const uploadId = this.generateUploadId();

		this.debugLog(`[分片上传] 文件: ${file.name}, 大小: ${(file.size / 1024 / 1024).toFixed(2)}MB, 分片数: ${totalChunks}`);

		for (let i = 0; i < totalChunks; i++) {
			const start = i * this.chunkSize;
			const end = Math.min(start + this.chunkSize, file.size);
			const chunk = file.slice(start, end);

			const formData = new FormData();
			formData.append('chunk', chunk);
			formData.append('uploadId', uploadId);
			formData.append('chunkIndex', i.toString());
			formData.append('totalChunks', totalChunks.toString());
			formData.append('fileName', file.name);

			try {
				const response = await fetch(uploadUrl, {
					method: 'POST',
					body: formData
				});

				if (!response.ok) {
					throw new Error(`HTTP ${response.status}`);
				}
			} catch (error) {
				console.error(`[分片上传] 分片 ${i + 1}/${totalChunks} 上传失败:`, error);
				throw new Error(`分片 ${i + 1}/${totalChunks} 上传失败: ${error.message}`);
			}

			if (options.onProgress) {
				options.onProgress({
					uploaded: i + 1,
					total: totalChunks,
					percentage: Math.round(((i + 1) / totalChunks) * 100)
				});
			}
		}

		return { uploadId, totalChunks };
	}

	/**
	 * 生成上传 ID
	 */
	generateUploadId() {
		return Date.now().toString(36) + Math.random().toString(36).substring(2);
	}

	/**
	 * 预览图片
	 */
	async generatePreview(file, maxWidth = 300) {
		if (!file) {
			throw new Error('文件参数不能为空');
		}

		let img = null;
		let canvas = null;
		try {
			img = await this.loadImage(file);
			canvas = document.createElement('canvas');
			const ctx = canvas.getContext('2d');

			if (!ctx) {
				throw new Error('Canvas 2D 上下文创建失败');
			}

			const ratio = Math.min(maxWidth / img.width, maxWidth / img.height);
			canvas.width = Math.round(img.width * ratio);
			canvas.height = Math.round(img.height * ratio);

			ctx.drawImage(img, 0, 0, canvas.width, canvas.height);

			return canvas.toDataURL('image/jpeg', 0.8);
		} catch (error) {
			console.error('[客户端] 预览生成失败:', error);
			throw error;
		} finally {
			this.releaseImage(img);
			if (canvas) this.resetCanvas(canvas);
		}
	}
}

// 导出全局实例
window.ClientImageProcessor = ClientImageProcessor;
window.clientImageProcessor = new ClientImageProcessor();
