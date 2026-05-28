/**
 * 优化的上传器
 * 集成客户端处理和智能上传策略
 */

class OptimizedUploader {
	constructor(options = {}) {
		this.apiUrl = options.apiUrl || '/api/upload';
		this.token = options.token || '';
		this.processor = new ClientImageProcessor();
		this.maxConcurrent = options.maxConcurrent || 3; // 最大并发数
		this.queue = [];
		this.processing = 0;
		this.useClientProcessing = options.useClientProcessing !== false;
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
	 * 上传单个文件
	 */
	async uploadFile(file, options = {}) {
		if (!file) {
			console.error('[优化上传] 文件参数不能为空');
			return { success: false, error: '文件参数不能为空', originalFile: null };
		}

		const startTime = Date.now();

		try {
			// 检查是否使用客户端处理
			let processedFile = file;
			let clientProcessed = false;
			let processingInfo = null;

			if (this.useClientProcessing && this.shouldProcessOnClient(file)) {
				this.debugLog(`[优化上传] 使用客户端处理: ${file.name}`);

				const result = await this.processor.processImage(file, {
					type: options.type || null
				});

				if (result.success) {
					processedFile = result.file;
					clientProcessed = true;
					processingInfo = result;
					this.debugLog(`[优化上传] 客户端处理成功，压缩率: ${((1 - result.compressedSize / result.originalSize) * 100).toFixed(1)}%`);
				} else if (result.fallbackToServer) {
					this.debugLog('[优化上传] 客户端处理失败，回退到服务器处理');
				} else {
					throw new Error(result.error || '客户端处理失败');
				}
			}

			// 上传到服务器
			const formData = new FormData();
			formData.append('image', processedFile);
			if (options.type) {
				formData.append('type', options.type);
			}
			formData.append('browser_compressed', clientProcessed ? 'true' : 'false');

			if (this.token) {
				formData.append('token', this.token);
			}

			const response = await fetch(this.apiUrl, {
				method: 'POST',
				body: formData,
				headers: {
					'X-Requested-With': 'XMLHttpRequest'
				}
			});

			const data = await response.json();

			if (!response.ok) {
				throw new Error(data.message || '上传失败');
			}

			const duration = Date.now() - startTime;

			return {
				success: true,
				data: data.data || data,
				clientProcessed: clientProcessed,
				processingInfo: processingInfo,
				duration: duration,
				originalFile: file
			};

		} catch (error) {
			console.error('[优化上传] 上传失败:', error);
			return {
				success: false,
				error: error.message || '未知上传错误',
				originalFile: file
			};
		}
	}

	/**
	 * 判断是否应该在客户端处理
	 */
	shouldProcessOnClient(file) {
		try {
			// 检查文件参数
			if (!file || !file.type || !file.size) {
				return false;
			}

			// 检查文件类型
			if (!file.type.startsWith('image/')) {
				return false;
			}

			// 检查文件大小（小于 10MB 才在客户端处理）
			const MAX_CLIENT_PROCESS_SIZE = 10 * 1024 * 1024;
			if (file.size > MAX_CLIENT_PROCESS_SIZE) {
				this.debugLog(`[优化上传] 文件过大 (${(file.size / 1024 / 1024).toFixed(2)}MB)，跳过客户端处理`);
				return false;
			}

			// 检查浏览器能力
			if (!this.processor || typeof this.processor.detectCapabilities !== 'function') {
				return false;
			}

			const capabilities = this.processor.detectCapabilities();
			if (!capabilities || !capabilities.canvas || !capabilities.webp) {
				return false;
			}

			return true;
		} catch (error) {
			console.error('[优化上传] 检测客户端处理能力失败:', error);
			return false;
		}
	}

	/**
	 * 批量上传（带队列控制）
	 */
	async uploadBatch(files, options = {}) {
		if (!files || files.length === 0) {
			console.error('[批量上传] 文件列表为空');
			return {
				success: false,
				results: [],
				summary: { total: 0, completed: 0, failed: 0 }
			};
		}

		const results = [];
		const total = files.length;
		let completed = 0;
		let failed = 0;

		this.debugLog(`[批量上传] 开始上传 ${total} 个文件，最大并发: ${this.maxConcurrent}`);

		// 创建上传任务
		const tasks = Array.from(files).map((file, index) => ({
			file: file,
			index: index,
			options: options
		}));

		// 并发控制
		const executeTask = async (task) => {
			this.processing++;

			try {
				const result = await this.uploadFile(task.file, task.options);
				results[task.index] = result;

				if (result.success) {
					completed++;
				} else {
					failed++;
				}

				if (typeof options.onProgress === 'function') {
					try {
						options.onProgress({
							completed: completed,
							failed: failed,
							total: total,
							percentage: Math.round((completed + failed) / total * 100),
							current: result
						});
					} catch (progressError) {
						console.error('[批量上传] 进度回调执行失败:', progressError);
					}
				}

			} catch (error) {
				console.error('[批量上传] 任务执行失败:', error);
				failed++;
				results[task.index] = {
					success: false,
					error: error.message || '任务执行失败',
					originalFile: task.file
				};
			} finally {
				this.processing--;

				// 处理下一个任务
				if (tasks.length > 0) {
					const nextTask = tasks.shift();
					await executeTask(nextTask);
				}
			}
		};

		try {
			// 启动初始并发任务
			const initialTasks = tasks.splice(0, this.maxConcurrent);
			await Promise.all(initialTasks.map(task => executeTask(task)));
		} catch (error) {
			console.error('[批量上传] 并发执行失败:', error);
		}

		this.debugLog(`[批量上传] 完成: 成功 ${completed}, 失败 ${failed}`);

		return {
			success: failed === 0,
			results: results,
			summary: {
				total: total,
				completed: completed,
				failed: failed
			}
		};
	}

	/**
	 * 智能上传（自动选择最佳策略）
	 */
	async smartUpload(files, options = {}) {
		try {
			if (!files) {
				console.error('[智能上传] 文件参数不能为空');
				return { success: false, error: '文件参数不能为空' };
			}

			const fileArray = Array.isArray(files) ? files : [files];

			if (fileArray.length === 0) {
				console.error('[智能上传] 文件列表为空');
				return { success: false, error: '文件列表为空' };
			}

			// 单文件直接上传
			if (fileArray.length === 1) {
				return await this.uploadFile(fileArray[0], options);
			}

			// 多文件批量上传
			return await this.uploadBatch(fileArray, options);
		} catch (error) {
			console.error('[智能上传] 上传失败:', error);
			return {
				success: false,
				error: error.message || '智能上传失败'
			};
		}
	}

	/**
	 * 取消所有上传
	 */
	cancelAll() {
		this.queue = [];
		this.debugLog('[优化上传] 已取消所有待处理任务');
	}

	/**
	 * 获取统计信息
	 */
	getStats() {
		return {
			processing: this.processing,
			queued: this.queue.length,
			maxConcurrent: this.maxConcurrent
		};
	}
}

// 导出全局实例
window.OptimizedUploader = OptimizedUploader;
