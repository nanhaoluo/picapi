/**
 * 上传界面集成
 * 将客户端处理集成到现有上传界面
 */

(function() {
	'use strict';

	const DEBUG = (() => {
		try {
			return window.PicAPI?.debug === true || localStorage.getItem('picapi_debug') === '1';
		} catch (error) {
			return false;
		}
	})();

	function debugLog(...args) {
		if (DEBUG) {
			console.debug(...args);
		}
	}

	// 等待 DOM 加载完成
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initUploadOptimization);
	} else {
		initUploadOptimization();
	}

	function initUploadOptimization() {
		// 检查是否存在上传表单
		const uploadForm = document.querySelector('form[action*="upload"]');
		if (!uploadForm) {
			debugLog('[上传优化] 未找到上传表单');
			return;
		}

		debugLog('[上传优化] 初始化客户端处理');

		try {
			// 创建优化上传器实例
			const uploader = new OptimizedUploader({
				apiUrl: '/api/upload',
				token: getAuthToken(),
				useClientProcessing: true,
				maxConcurrent: 3
			});

			// 拦截表单提交
			uploadForm.addEventListener('submit', function(e) {
				e.preventDefault();
				handleOptimizedUpload(uploadForm, uploader);
			});

			// 添加拖拽上传支持
			setupDragAndDrop(uploadForm, uploader);

			// 显示优化状态
			showOptimizationStatus();
		} catch (error) {
			console.error('[上传优化] 初始化失败:', error);
		}
	}

	/**
	 * 处理优化上传
	 */
	async function handleOptimizedUpload(form, uploader) {
		const fileInput = form.querySelector('input[type="file"]');
		const typeSelect = form.querySelector('select[name="type"]');
		
		if (!fileInput || !fileInput.files.length) {
			showMessage('请选择文件', 'error');
			return;
		}

		const files = Array.from(fileInput.files);
		const type = typeSelect ? typeSelect.value : '';

		// 显示进度
		const progressContainer = createProgressContainer();
		form.appendChild(progressContainer);

		try {
			// 批量上传
			const result = await uploader.uploadBatch(files, {
				type: type,
				onProgress: function(progress) {
					updateProgress(progressContainer, progress);
				}
			});

			// 显示结果
			if (result.success) {
				showMessage(`上传成功！共 ${result.summary.completed} 个文件`, 'success');
				
				// 显示详细统计
				showUploadStats(result.results);
				
				// 清空文件选择
				fileInput.value = '';
			} else {
				showMessage(`上传完成，成功 ${result.summary.completed}，失败 ${result.summary.failed}`, 'warning');
			}

		} catch (error) {
			console.error('[上传优化] 上传失败:', error);
			showMessage('上传失败: ' + error.message, 'error');
		} finally {
			// 移除进度容器
			setTimeout(() => {
				if (progressContainer.parentNode) {
					progressContainer.parentNode.removeChild(progressContainer);
				}
			}, 3000);
		}
	}

	/**
	 * 设置拖拽上传
	 */
	function setupDragAndDrop(form, uploader) {
		const dropZone = form.querySelector('.upload-area') || form;

		dropZone.addEventListener('dragover', function(e) {
			e.preventDefault();
			dropZone.classList.add('drag-over');
		});

		dropZone.addEventListener('dragleave', function(e) {
			e.preventDefault();
			dropZone.classList.remove('drag-over');
		});

		dropZone.addEventListener('drop', async function(e) {
			e.preventDefault();
			dropZone.classList.remove('drag-over');

			const files = Array.from(e.dataTransfer.files).filter(f => f.type.startsWith('image/'));
			
			if (files.length === 0) {
				showMessage('请拖拽图片文件', 'error');
				return;
			}

			const typeSelect = form.querySelector('select[name="type"]');
			const type = typeSelect ? typeSelect.value : '';

			const progressContainer = createProgressContainer();
			form.appendChild(progressContainer);

			try {
				const result = await uploader.uploadBatch(files, {
					type: type,
					onProgress: function(progress) {
						updateProgress(progressContainer, progress);
					}
				});

				if (result.success) {
					showMessage(`拖拽上传成功！共 ${result.summary.completed} 个文件`, 'success');
					showUploadStats(result.results);
				}

			} catch (error) {
				console.error('[上传优化] 拖拽上传失败:', error);
				showMessage('拖拽上传失败: ' + error.message, 'error');
			} finally {
				setTimeout(() => {
					if (progressContainer.parentNode) {
						progressContainer.parentNode.removeChild(progressContainer);
					}
				}, 3000);
			}
		});
	}

	/**
	 * 创建进度容器
	 */
	function createProgressContainer() {
		const container = document.createElement('div');
		container.className = 'upload-progress-container';
		container.style.cssText = 'margin-top: 20px; padding: 15px; background: #f5f5f5; border-radius: 8px;';
		
		container.innerHTML = `
			<div class="progress-info" style="margin-bottom: 10px; font-size: 14px; color: #666;">
				<span class="progress-text">准备上传...</span>
			</div>
			<div class="progress-bar-wrapper" style="width: 100%; height: 20px; background: #e0e0e0; border-radius: 10px; overflow: hidden;">
				<div class="progress-bar" style="width: 0%; height: 100%; background: linear-gradient(90deg, #4CAF50, #8BC34A); transition: width 0.3s;"></div>
			</div>
			<div class="progress-stats" style="margin-top: 10px; font-size: 12px; color: #999;">
				<span class="stats-text"></span>
			</div>
		`;
		
		return container;
	}

	/**
	 * 更新进度
	 */
	function updateProgress(container, progress) {
		const progressText = container.querySelector('.progress-text');
		const progressBar = container.querySelector('.progress-bar');
		const statsText = container.querySelector('.stats-text');

		progressText.textContent = `上传中... ${progress.completed + progress.failed}/${progress.total}`;
		progressBar.style.width = progress.percentage + '%';

		let stats = `成功: ${progress.completed}`;
		if (progress.failed > 0) {
			stats += `, 失败: ${progress.failed}`;
		}

		// 显示客户端处理信息
		if (progress.current && progress.current.clientProcessed) {
			const info = progress.current.processingInfo;
			if (info && info.originalSize > 0) {
				const ratio = ((1 - info.compressedSize / info.originalSize) * 100).toFixed(1);
				stats += ` | 客户端压缩: ${ratio}%`;
			}
		}

		statsText.textContent = stats;
	}

	/**
	 * 显示上传统计
	 */
	function showUploadStats(results) {
		let clientProcessed = 0;
		let serverProcessed = 0;
		let totalOriginalSize = 0;
		let totalCompressedSize = 0;

		results.forEach(result => {
			if (result.success) {
				if (result.clientProcessed) {
					clientProcessed++;
					if (result.processingInfo) {
						totalOriginalSize += result.processingInfo.originalSize;
						totalCompressedSize += result.processingInfo.compressedSize;
					}
				} else {
					serverProcessed++;
				}
			}
		});

		if (clientProcessed > 0 && totalOriginalSize > 0) {
			const avgRatio = ((1 - totalCompressedSize / totalOriginalSize) * 100).toFixed(1);
			debugLog(`[上传统计] 客户端处理: ${clientProcessed}, 服务器处理: ${serverProcessed}, 平均压缩率: ${avgRatio}%`);
			
			// 显示统计信息
			const statsDiv = document.createElement('div');
			statsDiv.className = 'upload-stats';
			statsDiv.style.cssText = 'margin-top: 15px; padding: 10px; background: #e8f5e9; border-radius: 5px; font-size: 13px;';
			statsDiv.innerHTML = `
				<strong>📊 上传统计</strong><br>
				客户端处理: ${clientProcessed} 个 | 服务器处理: ${serverProcessed} 个<br>
				平均压缩率: ${avgRatio}% | 节省服务器资源: ${((totalOriginalSize - totalCompressedSize) / 1024 / 1024).toFixed(2)} MB
			`;
			
			const form = document.querySelector('form[action*="upload"]');
			if (form) {
				form.appendChild(statsDiv);
				setTimeout(() => {
					if (statsDiv.parentNode) {
						statsDiv.parentNode.removeChild(statsDiv);
					}
				}, 10000);
			}
		}
	}

	/**
	 * 显示优化状态
	 */
	function showOptimizationStatus() {
		try {
			const processor = new ClientImageProcessor();
			const capabilities = processor.detectCapabilities();

			if (capabilities.canvas && capabilities.webp) {
				debugLog('[上传优化] 客户端处理已启用');
				
				// 在页面上显示提示
				const statusDiv = document.createElement('div');
				statusDiv.className = 'optimization-status';
				statusDiv.style.cssText = 'margin: 10px 0; padding: 8px 12px; background: #e3f2fd; border-left: 4px solid #2196F3; font-size: 13px; color: #1976D2;';
				statusDiv.innerHTML = '⚡ 客户端智能压缩已启用，上传速度更快，服务器负担更小';
				
				const form = document.querySelector('form[action*="upload"]');
				if (form) {
					form.insertBefore(statusDiv, form.firstChild);
				}
			} else {
				debugLog('[上传优化] 浏览器不支持客户端处理，将使用服务器处理');
			}
		} catch (error) {
			console.error('[上传优化] 检测浏览器能力失败:', error);
		}
	}

	/**
	 * 显示消息
	 */
	function showMessage(message, type = 'info') {
		const colors = {
			success: '#4CAF50',
			error: '#f44336',
			warning: '#ff9800',
			info: '#2196F3'
		};

		const messageDiv = document.createElement('div');
		messageDiv.style.cssText = `
			position: fixed;
			top: 20px;
			right: 20px;
			padding: 15px 20px;
			background: ${colors[type] || colors.info};
			color: white;
			border-radius: 5px;
			box-shadow: 0 2px 10px rgba(0,0,0,0.2);
			z-index: 10000;
			animation: slideIn 0.3s ease-out;
		`;
		messageDiv.textContent = message;

		document.body.appendChild(messageDiv);

		setTimeout(() => {
			messageDiv.style.animation = 'slideOut 0.3s ease-out';
			setTimeout(() => {
				if (messageDiv.parentNode) {
					messageDiv.parentNode.removeChild(messageDiv);
				}
			}, 300);
		}, 3000);
	}

	/**
	 * 获取认证令牌
	 */
	function getAuthToken() {
		try {
			// 从 cookie 或 localStorage 获取
			const token = localStorage.getItem('auth_token') || getCookie('auth_token');
			return token || '';
		} catch (error) {
			console.error('[上传优化] 获取认证令牌失败:', error);
			return '';
		}
	}

	/**
	 * 获取 Cookie
	 */
	function getCookie(name) {
		const value = `; ${document.cookie}`;
		const parts = value.split(`; ${name}=`);
		if (parts.length === 2) {
			return parts.pop().split(';').shift();
		}
		return '';
	}

	// 添加动画样式
	const style = document.createElement('style');
	const nonce = document.querySelector('script[nonce]')?.nonce;
	if (nonce) style.setAttribute('nonce', nonce);
	style.textContent = `
		@keyframes slideIn {
			from {
				transform: translateX(100%);
				opacity: 0;
			}
			to {
				transform: translateX(0);
				opacity: 1;
			}
		}
		@keyframes slideOut {
			from {
				transform: translateX(0);
				opacity: 1;
			}
			to {
				transform: translateX(100%);
				opacity: 0;
			}
		}
		.drag-over {
			background: #e3f2fd !important;
			border: 2px dashed #2196F3 !important;
		}
	`;
	document.head.appendChild(style);

})();
