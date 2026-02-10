/**
 * PicAPI Admin - 统计模块
 * 处理仪表板统计数据的加载和显示
 */

'use strict';

PicAPI.Stats = {
    intervalId: null,
    refreshMs: 60000,
    _onVisibilityChange: null,

    async load(force = false) {
        if (!force && document.hidden) return;
        try {
            const res = await fetch('/api/admin/stats');
            const data = await res.json();
            this.render(data);
        } catch (error) {
            console.error('加载统计失败:', error);
        }
    },

    startAutoRefresh() {
        if (this.intervalId) return;
        if (!this._onVisibilityChange) {
            this._onVisibilityChange = () => {
                if (!document.hidden && PicAPI.State.currentView === 'dashboard') {
                    this.load(true);
                }
            };
        }
        document.addEventListener('visibilitychange', this._onVisibilityChange);
        this.load(true);
        this.intervalId = setInterval(() => {
            if (PicAPI.State.currentView === 'dashboard' && !document.hidden) {
                this.load();
            }
        }, this.refreshMs);
    },

    stopAutoRefresh() {
        if (this.intervalId) {
            clearInterval(this.intervalId);
            this.intervalId = null;
        }
        if (this._onVisibilityChange) {
            document.removeEventListener('visibilitychange', this._onVisibilityChange);
        }
    },
    
    render(data) {
        // Apply stagger fade-in to stats grid
        const statsGrid = document.getElementById('stats-grid');
        if (statsGrid && PicAPI.Animations) {
            PicAPI.Animations.staggerFadeIn(statsGrid);
        }

        // Count-up animation helper
        const animateValue = (el, value) => {
            if (!el) return;
            if (PicAPI.Animations && typeof value === 'number') {
                PicAPI.Animations.countUp(el, value);
            } else {
                el.textContent = String(value || 0);
            }
        };

        // 总图片数
        animateValue(document.getElementById('stat-count'), parseInt(data.count) || 0);
        
        // 占用空间
        const statSize = document.getElementById('stat-size');
        if (statSize) {
            const sizeBytes = data.size || 0;
            statSize.textContent = (sizeBytes / 1024 / 1024).toFixed(2) + ' MB';
        }
        
        // 回收站
        animateValue(document.getElementById('stat-trash'), parseInt(data.trash_count) || 0);
        
        // 缓存数量
        const tempCount = data.temp_count;
        if (typeof tempCount === 'number') {
            animateValue(document.getElementById('stat-temp-count'), tempCount);
        } else {
            const el = document.getElementById('stat-temp-count');
            if (el) el.textContent = tempCount ?? '-';
        }
        
        // 缓存空间
        const statTempSize = document.getElementById('stat-temp-size');
        if (statTempSize) {
            const tempBytes = data.temp_size_bytes || 0;
            statTempSize.textContent = (tempBytes / 1024 / 1024).toFixed(2) + ' MB';
        }
        
        // 任务队列
        const statQueue = document.getElementById('stat-queue');
        if (statQueue && data.queue) {
            const pending = (data.queue.queued || 0) + (data.queue.processing || 0);
            if (pending > 0) {
                animateValue(statQueue, pending);
            } else {
                statQueue.textContent = '空闲';
            }
            statQueue.style.color = pending > 0 ? 'var(--md-primary)' : '';
        }

        // Remove skeleton placeholders from API grid
        const apiGrid = document.getElementById('api-grid');
        if (apiGrid) {
            const skeletons = apiGrid.querySelectorAll('.skeleton');
            for (let i = 0; i < skeletons.length; i++) {
                if (PicAPI.Animations) {
                    PicAPI.Animations.removeShimmer(skeletons[i]);
                }
            }
        }
    }
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.Stats = PicAPI.Stats;
