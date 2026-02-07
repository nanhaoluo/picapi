/**
 * PicAPI Admin - UI组件模块
 * 提供模态框、Toast、加载指示器等UI组件
 */

'use strict';

PicAPI.UI = {
    // ==================== 模态框 ====================
    showModal(id) {
        const modal = document.getElementById(id);
        if (modal) {
            modal.classList.add('active');
            // 触发自定义事件
            modal.dispatchEvent(new CustomEvent('modal:show'));
        }
    },
    
    closeModal(id) {
        const modal = document.getElementById(id);
        if (modal) {
            modal.classList.remove('active');
            
            // 关闭上传模态框时隐藏进度条
            if (id === 'uploadModal') {
                const totalContainer = document.getElementById('total-progress-container');
                if (totalContainer) totalContainer.style.display = 'none';
            }
            
            // 触发自定义事件
            modal.dispatchEvent(new CustomEvent('modal:close'));
        }
    },
    
    // ==================== Toast通知 ====================
    showToast(msg, type = 'success', detail = null) {
        const toast = document.createElement('div');
        toast.className = 'toast';
        toast.style.borderLeft = `4px solid ${type === 'success' ? 'var(--success-color)' : 'var(--danger-color)'}`;
        
        const main = document.createElement('div');
        main.textContent = msg;
        toast.appendChild(main);
        
        if (detail) {
            const detailDiv = document.createElement('div');
            detailDiv.className = 'detail';
            detailDiv.textContent = typeof detail === 'string' ? detail : JSON.stringify(detail);
            toast.appendChild(detailDiv);
        }
        
        document.body.appendChild(toast);
        
        // 动画显示
        setTimeout(() => toast.classList.add('show'), 10);
        
        // 自动关闭
        setTimeout(() => {
            toast.classList.remove('show');
            setTimeout(() => document.body.removeChild(toast), 300);
        }, 3000);
    },
    
    // ==================== 确认对话框 ====================
    confirm(message, onConfirm, onCancel = null) {
        const overlay = document.createElement('div');
        overlay.className = 'modal-overlay active';
        overlay.style.zIndex = '10000';
        
        const dialog = document.createElement('div');
        dialog.className = 'modal-content';
        dialog.style.maxWidth = '400px';
        dialog.innerHTML = `
            <h3 style="margin-bottom: 16px;">确认操作</h3>
            <p style="margin-bottom: 24px; color: var(--on-surface-variant);">${PicAPI.Utils.escapeHtml(message)}</p>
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
            setTimeout(() => document.body.removeChild(overlay), 300);
        };
        
        dialog.querySelector('[data-action="confirm"]').onclick = () => {
            cleanup();
            if (onConfirm) onConfirm();
        };
        
        dialog.querySelector('[data-action="cancel"]').onclick = () => {
            cleanup();
            if (onCancel) onCancel();
        };
        
        overlay.onclick = (e) => {
            if (e.target === overlay) {
                cleanup();
                if (onCancel) onCancel();
            }
        };
    },
    
    // ==================== 加载指示器 ====================
    showLoading(message = '加载中...') {
        let loader = document.getElementById('global-loader');
        if (!loader) {
            loader = document.createElement('div');
            loader.id = 'global-loader';
            loader.className = 'global-loader';
            loader.innerHTML = `
                <div class="loader-content">
                    <div class="spinner"></div>
                    <div class="loader-message">${PicAPI.Utils.escapeHtml(message)}</div>
                </div>
            `;
            document.body.appendChild(loader);
        } else {
            loader.querySelector('.loader-message').textContent = message;
        }
        loader.classList.add('active');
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
                    <div class="empty-message">${PicAPI.Utils.escapeHtml(message)}</div>
                </div>
            `;
        }
    },
    
    // ==================== 错误状态 ====================
    showError(containerId, message, retry = null) {
        const container = document.getElementById(containerId);
        if (container) {
            const retryBtn = retry ? `<button class="btn btn-primary" onclick="${retry}">重试</button>` : '';
            container.innerHTML = `
                <div class="error-state">
                    <div class="error-icon">⚠️</div>
                    <div class="error-message">${PicAPI.Utils.escapeHtml(message)}</div>
                    ${retryBtn}
                </div>
            `;
        }
    }
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.UI = PicAPI.UI;
