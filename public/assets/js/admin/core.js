/**
 * PicAPI Admin - 核心模块
 * 提供全局状态管理、工具函数、配置管理
 */

'use strict';

const PicAPI = window.PicAPI || {};

// ==================== 全局状态管理 ====================
PicAPI.State = {
    currentView: 'dashboard',
    isTrashMode: false,
    isSelectMode: false,
    selectedImages: new Set(),
    lastApiCall: 0,
    previewUsername: null,
    csrfToken: '',
    currentUserId: 0,
    securityTokenId: null,
    securityToken: '',
    
    // 初始化状态
    init(config = {}) {
        this.csrfToken = config.csrfToken || '';
        this.currentUserId = config.currentUserId || 0;
    },
    
    // 重置选择状态
    resetSelection() {
        this.selectedImages.clear();
        this.isSelectMode = false;
    }
};

// ==================== 配置管理（本地存储） ====================
PicAPI.Settings = {
    _key: 'picapi_admin_settings',
    _defaults: { 
        view: 'dashboard', 
        largeView: false,
        powerSave: false,
        pageSize: 50 
    },
    
    load() {
        try {
            const saved = localStorage.getItem(this._key);
            return saved ? { ...this._defaults, ...JSON.parse(saved) } : { ...this._defaults };
        } catch (e) {
            console.error('加载设置失败:', e);
            return { ...this._defaults };
        }
    },
    
    save(settings) {
        try {
            localStorage.setItem(this._key, JSON.stringify(settings));
        } catch (e) {
            console.error('保存设置失败:', e);
        }
    },
    
    get(key) {
        return this.load()[key];
    },
    
    set(key, value) {
        const settings = this.load();
        settings[key] = value;
        this.save(settings);
    }
};



// ==================== 工具函数 ====================
PicAPI.Utils = {
    // 防抖
    debounce(func, wait) {
        let timeout;
        return function executedFunction(...args) {
            const later = () => {
                clearTimeout(timeout);
                func(...args);
            };
            clearTimeout(timeout);
            timeout = setTimeout(later, wait);
        };
    },
    
    // 节流
    throttle(func, limit) {
        let inThrottle;
        return function(...args) {
            if (!inThrottle) {
                func.apply(this, args);
                inThrottle = true;
                setTimeout(() => inThrottle = false, limit);
            }
        };
    },
    
    // 格式化字节大小
    formatBytes(bytes, decimals = 2) {
        if (!bytes) return '0 B';
        const k = 1024;
        const dm = decimals < 0 ? 0 : decimals;
        const sizes = ['B', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(dm)) + ' ' + sizes[i];
    },
    
    // 格式化日期
    formatDate(dateStr) {
        if (!dateStr) return '';
        const d = new Date(dateStr);
        return d.toLocaleString('zh-CN', {
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit'
        });
    },
    
    // 复制到剪贴板
    async copyToClipboard(text) {
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(text);
                return true;
            } else {
                // 降级方案
                const textArea = document.createElement('textarea');
                textArea.value = text;
                textArea.style.position = 'fixed';
                textArea.style.left = '-999999px';
                document.body.appendChild(textArea);
                textArea.select();
                try {
                    document.execCommand('copy');
                    return true;
                } finally {
                    document.body.removeChild(textArea);
                }
            }
        } catch (err) {
            console.error('复制失败:', err);
            return false;
        }
    },
    
    // 生成随机ID
    generateId() {
        return Math.random().toString(36).substr(2, 9) + Date.now();
    },
    
    // 转义HTML
    escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    },
    
    // 验证URL
    isValidUrl(string) {
        try {
            new URL(string);
            return true;
        } catch (_) {
            return false;
        }
    }
};

// ==================== 视图管理 ====================
PicAPI.ViewManager = {
    _pendingCleanupTimer: null,
    // 切换视图
    switchView(view) {
        const prevView = PicAPI.State.currentView;
        // 离开访问控制页面时注销令牌
        if (prevView === 'access-control' && view !== 'access-control') {
            const tokenId = PicAPI.State.securityTokenId;
            // Clear immediately to prevent duplicate revoke attempts
            PicAPI.State.securityTokenId = null;
            if (tokenId && PicAPI.Security) {
                PicAPI.Security.revokeToken(tokenId).catch(function() { /* ignore */ });
            }
        }

        PicAPI.State.currentView = view;
        PicAPI.Settings.set('view', view);
        
        // 更新 Global Header
        const titleMap = {
            'dashboard': 'API 总览',
            'users': '分类管理',
            'images': '图片管理',
            'access-control': '访问控制',
            'stats': '访问统计',
            'quota': '套餐卡密'
        };
        const titleEl = document.getElementById('global-header-title');
        if (titleEl) titleEl.textContent = titleMap[view] || 'PicAPI';

        // 切换 Global Header Actions
        document.querySelectorAll('.view-header-actions').forEach(el => el.style.display = 'none');
        const actionsIdMap = {
            'dashboard': 'header-actions-dashboard',
            'users': 'header-actions-users',
            'images': 'header-actions-images',
            'access-control': 'header-actions-access-control',
            'stats': 'header-actions-stats',
            'quota': 'header-actions-quota'
        };
        const activeActions = document.getElementById(actionsIdMap[view]);
        if (activeActions) activeActions.style.display = 'flex';

        // 更新URL（不刷新页面）
        const url = new URL(window.location);
        url.searchParams.set('view', view);
        window.history.pushState({}, '', url);
        
        const duration = this.getAnimDurationMs ? this.getAnimDurationMs() : 600;
        const viewEl = document.getElementById(view + '-view');
        const headerEl = document.getElementById('global-header');
        const headerHeight = headerEl ? headerEl.offsetHeight : 0;
        document.documentElement.style.setProperty('--global-header-height', headerHeight + 'px');
        const allViews = document.querySelectorAll('.view-section');
        allViews.forEach((el) => {
            if (el.style.display === 'none') {
                el.style.display = '';
            }
        });
        const activeViews = Array.from(document.querySelectorAll('.view-section.active'));
        activeViews.forEach((el) => {
            if (el === viewEl) return;

            // Lock position/size before making absolute to prevent layout jump
            const rect = el.getBoundingClientRect();
            const parent = el.parentElement;
            if (parent) {
                const parentRect = parent.getBoundingClientRect();
                const computed = window.getComputedStyle(parent);
                const borderTop = parseFloat(computed.borderTopWidth) || 0;
                const borderLeft = parseFloat(computed.borderLeftWidth) || 0;
                
                el.style.top = (rect.top - parentRect.top - borderTop + parent.scrollTop) + 'px';
                el.style.left = (rect.left - parentRect.left - borderLeft + parent.scrollLeft) + 'px';
                el.style.width = rect.width + 'px';
                el.style.height = rect.height + 'px';
            }

            el.classList.remove('entering');
            el.classList.add('leaving');
            setTimeout(() => {
                const leavingView = el.id ? el.id.replace('-view', '') : '';
                const isCurrent = leavingView && PicAPI.State.currentView === leavingView;
                el.classList.remove('leaving');
                el.style.top = '';
                el.style.bottom = '';
                el.style.left = '';
                el.style.right = '';
                el.style.height = '';
                el.style.width = '';
                if (!isCurrent) {
                    el.classList.remove('active');
                }
            }, duration);
        });
        if (viewEl) {
            viewEl.classList.remove('leaving');
            viewEl.style.top = '';
            viewEl.style.bottom = '';
            viewEl.style.left = '';
            viewEl.style.right = '';
            viewEl.style.height = '';
            viewEl.style.display = '';
            // Reset animations before showing to ensure clean state
            if (PicAPI.Animations && PicAPI.Animations.resetViewAnimations) {
                PicAPI.Animations.resetViewAnimations(viewEl);
            }
            
            // Ensure initial hidden state to prevent flash
            viewEl.style.opacity = '0';
            viewEl.classList.add('active');
            
            // Force reflow
            void viewEl.offsetWidth;
            
            // Start entrance animation
            requestAnimationFrame(() => {
                viewEl.classList.add('entering');
                viewEl.style.opacity = '';
                this.loadViewData(view);
                
                setTimeout(() => {
                    viewEl.classList.remove('entering');
                }, duration);
            });
        } else {
            this.loadViewData(view);
        }
        
        // 更新导航高亮
        document.querySelectorAll('.nav-item').forEach((el, i) => {
            el.classList.remove('active');
            if (el.getAttribute('onclick')?.includes(view)) {
                el.classList.add('active');
            }
        });
        
        // 关闭侧边栏（移动端）
        this.closeSidebarIfOpen();
        
        if (this._pendingCleanupTimer) {
            clearTimeout(this._pendingCleanupTimer);
            this._pendingCleanupTimer = null;
        }
        if (prevView && prevView !== view) {
            this._pendingCleanupTimer = setTimeout(() => {
                if (PicAPI.State.currentView !== prevView) {
                    this._cleanupView(prevView);
                }
            }, duration);
        }
    },
    
    // 加载视图数据
    loadViewData(view) {
        // Update FAB visibility
        this.updateFabState(view);
        switch(view) {
            case 'dashboard':
                if (PicAPI.Stats?.startAutoRefresh) {
                    PicAPI.Stats.startAutoRefresh();
                } else if (PicAPI.Stats) {
                    PicAPI.Stats.load();
                }
                if (PicAPI.MigrationManager) PicAPI.MigrationManager.loadStatus();
                break;
            case 'images':
                if (PicAPI.Images) {
                    PicAPI.Images.ensureFiltersReady().then(function() {
                        PicAPI.Images.loadImages(1);
                    });
                }
                break;
            case 'users':
                if (PicAPI.UserManager) PicAPI.UserManager.loadUsers();
                break;
            case 'access-control':
                if (PicAPI.Security) PicAPI.Security.initAccessControl();
                break;
            case 'stats':
                if (PicAPI.AccessStats) PicAPI.AccessStats.init();
                break;
            case 'quota':
                if (PicAPI.Quota) PicAPI.Quota.loadAll();
                break;
        }
    },

    _cleanupView(view) {
        switch(view) {
            case 'dashboard':
                if (PicAPI.Stats && PicAPI.Stats.stopAutoRefresh) {
                    PicAPI.Stats.stopAutoRefresh();
                }
                break;
            case 'images':
                if (PicAPI.Images && PicAPI.Images.reset) {
                    PicAPI.Images.reset();
                }
                break;
            case 'stats':
                if (PicAPI.AccessStats && PicAPI.AccessStats.initialized) {
                    PicAPI.AccessStats.destroy();
                }
                break;
        }
    },

    getAnimDurationMs() {
        const root = document.documentElement;
        const value = getComputedStyle(root).getPropertyValue('--anim-duration').trim();
        if (!value) return 600;
        if (value.endsWith('ms')) return parseFloat(value) || 600;
        if (value.endsWith('s')) return (parseFloat(value) * 1000) || 600;
        const parsed = parseFloat(value);
        return isNaN(parsed) ? 600 : parsed;
    },
    
    // 切换侧边栏
    toggleSidebar() {
        const sb = document.getElementById('sidebar');
        if (window.innerWidth <= 992) {
            sb.classList.toggle('open');
        }
    },
    
    // 关闭侧边栏
    closeSidebarIfOpen() {
        const sb = document.getElementById('sidebar');
        if (window.innerWidth <= 992 && sb.classList.contains('open')) {
            sb.classList.remove('open');
        }
    },
    
    // 应用方向规则（横屏/竖屏）
    applyOrientationRules() {
        const isMobileWidth = window.innerWidth <= 992;
        const isLandscape = window.matchMedia('(orientation: landscape)').matches || 
                           (window.innerWidth > window.innerHeight);
        const shouldShowMenu = isMobileWidth && !isLandscape;
        
        document.querySelectorAll('.menu-toggle').forEach(btn => {
            btn.style.display = shouldShowMenu ? '' : 'none';
        });
    },

    // Update FAB visibility based on current view
    updateFabState(view) {
        const fab = document.getElementById('mainFab');
        if (!fab) return;
        if (view === 'images') {
            fab.classList.add('show');
        } else {
            fab.classList.remove('show');
        }
    },

    // Handle FAB click - open upload modal in images view
    handleFabClick() {
        if (PicAPI.State.currentView === 'images' && PicAPI.UI) {
            PicAPI.UI.showModal('uploadModal');
        }
    }
};

// 初始化
PicAPI.init = function(config = {}) {
        // 初始化状态
        this.State.init(config);
        
        // 初始化主题引擎
        if (this.Theme) {
            this.Theme.init();
        }

        // 初始化墨水涟漪按钮效果
        if (this.UI && this.UI.initRippleButtons) {
            this.UI.initRippleButtons();
        }
        
        // Restore saved settings
        const urlParams = new URLSearchParams(window.location.search);
        const settings = this.Settings.load();
        const savedView = urlParams.get('view') || settings.view || 'dashboard';

        if (this.Appearance) {
            this.Appearance.applyPowerSave(!!settings.powerSave);
            const powerBtn = document.getElementById('power-save-btn');
            if (powerBtn) {
                powerBtn.onclick = () => this.Appearance.togglePowerSave();
            }
        }
        
        // 修复刷新时默认页面闪烁问题
        // 如果当前有 active 的视图但不是目标视图，立即隐藏
        const activeViews = document.querySelectorAll('.view-section.active');
        activeViews.forEach(v => {
            if (v.id !== savedView + '-view') {
                v.classList.remove('active');
                v.style.display = 'none';
            }
        });

        // 切换到保存的视图
        if (['dashboard', 'users', 'images', 'access-control', 'stats', 'quota'].includes(savedView)) {
            this.ViewManager.switchView(savedView);
        }
        
        // 应用方向规则
        this.ViewManager.applyOrientationRules();
    
    // 监听窗口变化
    window.addEventListener('resize', () => this.ViewManager.applyOrientationRules());
    window.addEventListener('orientationchange', () => this.ViewManager.applyOrientationRules());
    
    // 页面卸载时清理
    window.addEventListener('beforeunload', () => {
        if (this.State.currentView === 'access-control' && this.State.securityTokenId) {
            const tokenId = this.State.securityTokenId;
            const csrfToken = this.State.csrfToken || '';
            const data = JSON.stringify({ token_id: tokenId });
            // Use fetch with keepalive to support CSRF header (v1 parity)
            try {
                fetch('/api/admin/security/token/revoke', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': csrfToken
                    },
                    body: data,
                    keepalive: true
                });
            } catch (e) {
                // Fallback to sendBeacon
                try {
                    navigator.sendBeacon('/api/admin/security/token/revoke',
                        new Blob([data], { type: 'application/json' }));
                } catch (e2) {
                    // Silent fail on page unload
                }
            }
        }
    });
    
    console.log('PicAPI Admin 核心模块已加载');
};

// 导出到全局
window.PicAPI = PicAPI;
