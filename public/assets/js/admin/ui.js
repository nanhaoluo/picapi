/**
 * PicAPI Admin - UI组件模块
 * 提供模态框、Toast、加载指示器等UI组件
 */

'use strict';

const TOAST_DISPLAY_MS = 3000;
const TOAST_FADE_MS = 300;
const MODAL_TRANSITION_MS = 300;
const MODAL_CLOSE_TRANSITION_MS = 180;

PicAPI.UI = {
	// ==================== 模态框 ====================
	showModal(id) {
		if (!id) {
			console.error('模态框 ID 不能为空');
			return;
		}

		try {
			// Ensure modal exists in DOM
			if (PicAPI.Modals?.ensure) {
				PicAPI.Modals.ensure(id);
			}

			const modal = document.getElementById(id);
			if (!modal) {
				console.error('模态框元素未找到:', id);
				return;
			}

			modal.classList.add('active');

			// Quick spring entrance
			const content = modal.querySelector('.modal-content');
			if (content && !document.body.classList.contains('power-save')) {
				content.style.transform = 'scale(0.9)';
				content.style.opacity = '0';
				content.style.transition = 'transform 0.25s cubic-bezier(0.34, 1.4, 0.64, 1), opacity 0.18s ease-out';
				void content.offsetHeight;
				content.style.transform = 'scale(1)';
				content.style.opacity = '1';
			}

			modal.dispatchEvent(new CustomEvent('modal:show'));
		} catch (error) {
			console.error('显示模态框失败:', id, error);
		}
	},

	closeModal(id) {
		if (!id) return;

		try {
			const modal = document.getElementById(id);
			if (!modal) return;

			// Special handling for previewModal
			if (id === 'previewModal') {
				this._closePreviewModal(modal);
				return;
			}

			const content = modal.querySelector('.modal-content');
			if (content && !document.body.classList.contains('power-save')) {
				content.style.transition = 'transform 0.15s ease-in, opacity 0.12s ease-in';
				content.style.transform = 'scale(0.92)';
				content.style.opacity = '0';

				const cleanup = () => {
					content.removeEventListener('transitionend', cleanup);
					modal.classList.remove('active');
					content.style.transform = '';
					content.style.opacity = '';
					content.style.transition = '';
				};
				content.addEventListener('transitionend', cleanup, { once: true });

				// Safety fallback in case transitionend doesn't fire
				setTimeout(cleanup, MODAL_CLOSE_TRANSITION_MS);
			} else {
				modal.classList.remove('active');
			}

			if (id === 'uploadModal') {
				const totalContainer = document.getElementById('total-progress-container');
				if (totalContainer) totalContainer.style.display = 'none';
			}

			modal.dispatchEvent(new CustomEvent('modal:close'));
		} catch (error) {
			console.error('关闭模态框失败:', id, error);
		}
	},

	_closePreviewModal(modal) {
		const container = document.getElementById('previewContainer');
		if (container) {
			container.classList.add('closing');
			container.classList.remove('active');
		}
		modal.classList.add('closing');
		modal.classList.remove('active');

		setTimeout(() => {
			if (container) container.classList.remove('closing');
			modal.classList.remove('closing');
			modal.dispatchEvent(new CustomEvent('modal:close'));
		}, MODAL_TRANSITION_MS);
	},

	// ==================== Toast通知 ====================
	formatToastText(value) {
		if (value == null) return '';
		if (value instanceof Error) return this.formatToastText(value.message);

		if (typeof value === 'object') {
			const picked = value.error || value.message || value.details || value.detail;
			if (picked) return this.formatToastText(picked);
			try {
				return this.formatToastText(JSON.stringify(value));
			} catch (e) {
				return '';
			}
		}

		let text = String(value).trim();
		if (!text) return '';

		try {
			const parsed = JSON.parse(text);
			if (parsed && typeof parsed === 'object') {
				return this.formatToastText(parsed);
			}
		} catch (e) {
			// Plain text, continue with escape cleanup.
		}

		if (text.indexOf('\\u') !== -1) {
			text = text.replace(/\\u([0-9a-fA-F]{4})/g, (_, hex) =>
				String.fromCharCode(parseInt(hex, 16))
			);
		}

		return text;
	},

	showToast(msg, type = 'success', detail = null) {
		msg = this.formatToastText(msg);
		detail = this.formatToastText(detail);
		if (!msg) return;

		try {
			const container = document.getElementById('toastContainer');
			const toast = document.createElement('div');
			toast.className = 'toast';
			toast.style.borderLeft = `4px solid ${type === 'success' ? 'var(--success-color)' : type === 'warning' ? 'var(--md-warning)' : 'var(--danger-color)'}`;

			const main = document.createElement('div');
			main.textContent = msg;
			toast.appendChild(main);

			if (detail) {
				const detailDiv = document.createElement('div');
				detailDiv.className = 'detail';
				detailDiv.textContent = detail;
				toast.appendChild(detailDiv);
			}

			const target = container || document.body;
			target.appendChild(toast);

			// Spring bounce entrance
			setTimeout(() => toast.classList.add('show'), 10);

			// Auto-dismiss with fade-slide-down
			setTimeout(() => {
				toast.classList.remove('show');
				toast.classList.add('hide');
				setTimeout(() => {
					if (toast.parentNode) {
						toast.parentNode.removeChild(toast);
					}
				}, TOAST_FADE_MS);
			}, TOAST_DISPLAY_MS);
		} catch (error) {
			console.error('显示 Toast 失败:', error);
		}
	},

	// ==================== 确认对话框 ====================
	confirm(message, onConfirm, onCancel = null) {
		if (!message) {
			console.error('确认对话框消息不能为空');
			return;
		}

		try {
			const overlay = document.createElement('div');
			overlay.className = 'modal-overlay active';
			overlay.style.zIndex = '10000';

			const dialog = document.createElement('div');
			dialog.className = 'modal-content';
			dialog.style.maxWidth = '400px';
			dialog.innerHTML = `
				<h3 style="margin-bottom: 16px;">确认操作</h3>
				<p style="margin-bottom: 24px; color: var(--on-surface-variant);">${PicAPI.Utils?.escapeHtml(message) ?? message}</p>
				<div style="display: flex; gap: 12px; justify-content: flex-end;">
					<button class="btn btn-secondary" data-action="cancel">取消</button>
					<button class="btn btn-primary" data-action="confirm">确认</button>
				</div>
			`;

			overlay.appendChild(dialog);
			document.body.appendChild(overlay);

			// 事件处理
			const cleanup = () => {
				overlay.classList.remove('active');
				setTimeout(() => {
					if (overlay.parentNode) {
						document.body.removeChild(overlay);
					}
				}, TOAST_FADE_MS);
			};

			dialog.querySelector('[data-action="confirm"]')?.addEventListener('click', () => {
				cleanup();
				if (onConfirm) onConfirm();
			});

			dialog.querySelector('[data-action="cancel"]')?.addEventListener('click', () => {
				cleanup();
				if (onCancel) onCancel();
			});

			overlay.addEventListener('click', (e) => {
				if (e.target === overlay) {
					cleanup();
					if (onCancel) onCancel();
				}
			});
		} catch (error) {
			console.error('显示确认对话框失败:', error);
		}
	},

	// ==================== 加载指示器 ====================
	showLoading(message = '加载中...') {
		try {
			let loader = document.getElementById('global-loader');
			if (!loader) {
				loader = document.createElement('div');
				loader.id = 'global-loader';
				loader.className = 'global-loader';
				loader.innerHTML = `
					<div class="loader-content">
						<div class="spinner"></div>
						<div class="loader-message">${PicAPI.Utils?.escapeHtml(message) ?? message}</div>
					</div>
				`;
				document.body.appendChild(loader);
			} else {
				const msgEl = loader.querySelector('.loader-message');
				if (msgEl) msgEl.textContent = message;
			}
			loader.classList.add('active');
		} catch (error) {
			console.error('显示加载指示器失败:', error);
		}
	},

	hideLoading() {
		const loader = document.getElementById('global-loader');
		if (loader) {
			loader.classList.remove('active');
		}
	},

	// ==================== 进度条 ====================
	updateProgress(elementId, percent) {
		const bar = document.getElementById(elementId);
		if (bar) {
			bar.style.width = `${Math.min(100, Math.max(0, percent))}%`;
		}
	},

	showProgress(containerId) {
		const container = document.getElementById(containerId);
		if (container) {
			container.style.display = 'block';
		}
	},

	hideProgress(containerId) {
		const container = document.getElementById(containerId);
		if (container) {
			container.style.display = 'none';
			// 重置进度条
			const bar = container.querySelector('.progress-bar');
			if (bar) bar.style.width = '0%';
		}
	},

	// ==================== 空状态 ====================
	showEmptyState(containerId, message, icon = '📭') {
		const container = document.getElementById(containerId);
		if (container) {
			container.innerHTML = `
				<div class="empty-state">
					<div class="empty-icon">${icon}</div>
					<div class="empty-message">${PicAPI.Utils?.escapeHtml(message) ?? message}</div>
				</div>
			`;
		}
	},

	// ==================== 错误状态 ====================
	showError(containerId, message, retry = null) {
		const container = document.getElementById(containerId);
		if (container) {
			container.innerHTML = `
				<div class="error-state">
					<div class="error-icon">!</div>
					<div class="error-message">${PicAPI.Utils?.escapeHtml(message) ?? message}</div>
				</div>
			`;
			if (retry) {
				const button = document.createElement('button');
				button.type = 'button';
				button.className = 'btn btn-primary';
				button.textContent = '重试';
				button.addEventListener('click', () => {
					if (typeof retry === 'function') retry();
				});
				container.querySelector('.error-state')?.appendChild(button);
			}
		}
	},


	/**
	 * Initialize ink ripple effect on all buttons
	 */
	initRippleButtons() {
		if (!PicAPI.Animations?.inkRipple) return;

		document.addEventListener('click', (e) => {
			const btn = e.target.closest('.btn');
			if (btn && btn instanceof HTMLElement) {
				PicAPI.Animations.inkRipple(e, btn);
			}
		});
	}
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.UI = PicAPI.UI;
