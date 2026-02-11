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

        // Category statistics table
        const catTbody = document.getElementById('category-stats-tbody');
        if (catTbody && Array.isArray(data.user_stats)) {
            if (data.user_stats.length === 0) {
                catTbody.innerHTML = '<tr><td colspan="3" style="text-align:center;padding:20px;color:var(--on-surface-variant);">暂无分类数据</td></tr>';
            } else {
                catTbody.innerHTML = '';
                data.user_stats.forEach(function(stat) {
                    const tr = document.createElement('tr');

                    const tdName = document.createElement('td');
                    tdName.textContent = stat.username || '-';
                    tr.appendChild(tdName);

                    const tdCount = document.createElement('td');
                    const count = parseInt(stat.count, 10);
                    tdCount.textContent = isNaN(count) ? '0' : String(count);
                    tr.appendChild(tdCount);

                    const tdSize = document.createElement('td');
                    const sizeVal = parseInt(stat.size, 10);
                    tdSize.textContent = isNaN(sizeVal) ? '0 B' : PicAPI.Utils.formatBytes(sizeVal);
                    tr.appendChild(tdSize);

                    catTbody.appendChild(tr);
                });
            }
        }
    }
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.Stats = PicAPI.Stats;

// ==================== Queue Details Module ====================
PicAPI.Queue = {
    async openDetails() {
        PicAPI.UI.showModal('queueModal');
        await this.refresh();
    },

    async refresh() {
        const listEl = document.getElementById('queue-list');
        const summaryEl = document.getElementById('queue-summary');
        if (!listEl) return;

        listEl.innerHTML = '<div style="text-align:center;padding:20px;"><div class="spinner" style="margin:0 auto;"></div></div>';

        try {
            const res = await fetch('/api/admin/queue/tasks');
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            const items = Array.isArray(data.items) ? data.items : (Array.isArray(data) ? data : []);
            this.renderList(items, summaryEl, listEl);
        } catch (e) {
            console.error('Queue refresh failed:', e);
            listEl.innerHTML = '<p style="color:var(--md-error);text-align:center;padding:20px;">加载失败</p>';
        }
    },

    renderList(items, summaryEl, listEl) {
        if (!listEl) return;

        // Summary counts
        const counts = { queued: 0, processing: 0, done: 0, failed: 0 };
        items.forEach(function(t) {
            const s = (t.status || '').toLowerCase();
            if (counts.hasOwnProperty(s)) counts[s]++;
        });

        if (summaryEl) {
            summaryEl.textContent = '排队: ' + counts.queued +
                ' | 处理中: ' + counts.processing +
                ' | 完成: ' + counts.done +
                ' | 失败: ' + counts.failed +
                ' | 总计: ' + items.length;
        }

        if (items.length === 0) {
            listEl.innerHTML = '<p style="text-align:center;padding:20px;color:var(--on-surface-variant);">队列为空</p>';
            return;
        }

        listEl.innerHTML = '';
        items.forEach(function(task) {
            const div = document.createElement('div');
            div.className = 'queue-task-item';
            div.style.cssText = 'padding:12px;border-bottom:1px solid var(--md-outline-variant);';

            const status = (task.status || 'unknown').toLowerCase();
            const isFailed = status === 'failed';

            const header = document.createElement('div');
            header.style.cssText = 'display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;';

            const typeSpan = document.createElement('span');
            typeSpan.style.fontWeight = '600';
            typeSpan.textContent = PicAPI.Queue.formatType(task.type);
            header.appendChild(typeSpan);

            const statusSpan = document.createElement('span');
            statusSpan.style.cssText = 'font-size:12px;padding:2px 8px;border-radius:10px;' +
                (isFailed ? 'background:#ffebee;color:#d32f2f;' :
                 status === 'done' ? 'background:#e8f5e9;color:#2e7d32;' :
                 status === 'processing' ? 'background:#e3f2fd;color:#1565c0;' :
                 'background:var(--md-surface-variant);color:var(--on-surface-variant);');
            statusSpan.textContent = PicAPI.Queue.formatStatus(status);
            header.appendChild(statusSpan);

            div.appendChild(header);

            const details = document.createElement('div');
            details.style.cssText = 'font-size:12px;color:var(--on-surface-variant);';

            const payloadText = PicAPI.Queue.formatPayload(task.payload);
            if (payloadText) {
                const pLine = document.createElement('div');
                pLine.textContent = payloadText;
                details.appendChild(pLine);
            }

            const timeLine = document.createElement('div');
            timeLine.textContent = '创建: ' + PicAPI.Queue.formatTime(task.created_at) +
                ' | 尝试: ' + (task.attempts || 0) + ' 次';
            details.appendChild(timeLine);

            if (isFailed && task.error) {
                const errLine = document.createElement('div');
                errLine.style.color = '#d32f2f';
                errLine.textContent = '错误: ' + task.error;
                details.appendChild(errLine);
            }

            div.appendChild(details);
            listEl.appendChild(div);
        });
    },

    formatStatus(status) {
        const map = { queued: '排队中', processing: '处理中', done: '已完成', failed: '失败' };
        return map[status] || status;
    },

    formatType(type) {
        const map = { compress: '压缩', thumbnail: '缩略图', enhance: '锐化', cleanup: '清理' };
        return map[type] || type || '未知';
    },

    formatPayload(payload) {
        if (!payload) return '';
        if (typeof payload === 'string') return payload;
        if (payload.source_path) return payload.source_path;
        if (payload.hash) return payload.hash;
        try { return JSON.stringify(payload).substring(0, 100); } catch (e) { return ''; }
    },

    formatTime(ts) {
        if (!ts) return '-';
        const d = new Date(typeof ts === 'number' ? ts * 1000 : ts);
        if (isNaN(d.getTime())) return '-';
        return d.toLocaleString('zh-CN');
    }
};

window.PicAPI.Queue = PicAPI.Queue;

// ==================== Access Stats Module ====================
PicAPI.AccessStats = {
	initialized: false,
	logsPage: 1,
	LOGS_LIMIT: 50,

	init() {
		const container = document.getElementById('stats-view');
		if (!container) return;

		if (this.initialized) {
			this.loadStats();
			return;
		}

		container.innerHTML = this.generateHTML();
		this.initialized = true;
		this.loadStats();
	},

	destroy() {
		const container = document.getElementById('stats-view');
		if (container) container.innerHTML = '';
		this.initialized = false;
		this.logsPage = 1;
	},

	generateHTML() {
		return '<div class="view-header">' +
			'<button class="btn menu-toggle" onclick="PicAPI.ViewManager.toggleSidebar()">' +
			'<span class="hamburger"><span></span><span></span><span></span></span></button>' +
			'<h2>访问统计</h2>' +
			'<div class="view-header-actions">' +
			'<select id="stats-period" class="md-select" onchange="PicAPI.AccessStats.loadStats()">' +
			'<option value="today">今天</option><option value="yesterday">昨天</option>' +
			'<option value="week" selected>本周</option><option value="month">本月</option>' +
			'<option value="all">全部</option></select>' +
			'<select id="stats-category" class="md-select" onchange="PicAPI.AccessStats.loadStats()">' +
			'<option value="">全部分类</option></select>' +
			'<button class="btn btn-sm" onclick="PicAPI.AccessStats.loadStats()">刷新</button>' +
			'<button class="btn btn-sm btn-danger" onclick="PicAPI.AccessStats.cleanupLogs()">清理日志</button>' +
			'</div></div>' +
			'<div style="padding:0 24px 24px;">' +
			'<div class="stats-grid" id="access-stats-summary"></div>' +
			'<div class="access-stats-cards-grid">' +
			'<div class="glass-card section-card"><div class="section-card-header"><div class="section-card-title">' +
			'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>' +
			'<h3>端点分布</h3></div></div><div id="access-endpoints"></div></div>' +
			'<div class="glass-card section-card"><div class="section-card-header"><div class="section-card-title">' +
			'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>' +
			'<h3>每日趋势</h3></div></div><div id="access-trend"></div></div>' +
			'<div class="glass-card section-card"><div class="section-card-header"><div class="section-card-title">' +
			'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>' +
			'<h3>浏览器统计</h3></div></div><div id="access-browsers"></div></div>' +
			'<div class="glass-card section-card"><div class="section-card-header"><div class="section-card-title">' +
			'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>' +
			'<h3>设备类型</h3></div></div><div id="access-devices"></div></div>' +
			'<div class="glass-card section-card"><div class="section-card-header"><div class="section-card-title">' +
			'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>' +
			'<h3>来源统计</h3></div></div><div id="access-referers"></div></div>' +
			'</div>' +
			'<div class="glass-card section-card"><div class="section-card-header"><div class="section-card-title">' +
			'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>' +
			'<h3>热门 IP</h3></div></div>' +
			'<div class="table-container"><table><thead><tr><th>IP</th><th>请求数</th><th class="mobile-hide">客户端</th></tr></thead>' +
			'<tbody id="access-top-ips"></tbody></table></div></div>' +
			'<div class="glass-card section-card"><div class="section-card-header"><div class="section-card-title">' +
			'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>' +
			'<h3>访问日志</h3></div></div>' +
			'<div class="table-container"><table><thead><tr><th>时间</th><th>分类</th><th class="mobile-hide">端点</th>' +
			'<th class="mobile-hide">类型</th><th>IP</th><th class="mobile-hide">客户端</th><th class="mobile-hide">来源</th></tr></thead>' +
			'<tbody id="access-logs-tbody"></tbody></table></div>' +
			'<div id="access-logs-pagination" class="pagination" style="margin-top:12px;"></div></div>' +
			'<div class="glass-card section-card" id="access-health-section"><div class="section-card-header"><div class="section-card-title">' +
			'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>' +
			'<h3>健康检查</h3></div></div>' +
			'<div id="access-health-content"><button class="btn btn-sm" onclick="PicAPI.AccessStats.loadHealthCheck()">运行检查</button></div></div>' +
			'</div>';
	},

	async loadStats() {
		const periodEl = document.getElementById('stats-period');
		const catEl = document.getElementById('stats-category');
		const period = periodEl ? periodEl.value : 'week';
		const category = catEl ? catEl.value : '';

		try {
			let url = '/api/admin/access-stats?period=' + encodeURIComponent(period);
			if (category) url += '&category=' + encodeURIComponent(category);

			const res = await fetch(url);
			if (!res.ok) throw new Error('HTTP ' + res.status);
			const data = await res.json();

			this.renderStats(data);
			this.renderEndpoints(data.by_endpoint || []);
			this.renderTrend(data.trend || []);
			this.renderTopIPs(data.top_ips || []);
			this.renderBrowserStats(data.top_browsers || []);
			this.renderDeviceStats(data.device_stats || []);
			this.renderRefererStats(data.top_referers || []);
			this.loadAccessLogs(1);
		} catch (e) {
			console.error('loadStats failed:', e);
			PicAPI.UI.showToast('加载统计失败', 'error');
		}
	},

	renderStats(data) {
		const el = document.getElementById('access-stats-summary');
		if (!el) return;
		const s = data.summary || data;
		el.innerHTML = '';

		const cards = [
			{ label: '总请求数', value: s.total_requests || s.total || 0 },
			{ label: '独立 IP', value: s.unique_ips || 0 },
			{ label: '独立图片', value: s.unique_images || 0 }
		];

		cards.forEach(function(c) {
			const card = document.createElement('div');
			card.className = 'glass-card stat-card';

			const label = document.createElement('div');
			label.className = 'stat-label';
			label.textContent = c.label;
			card.appendChild(label);

			const val = document.createElement('div');
			val.className = 'stat-value';
			val.textContent = String(c.value);
			card.appendChild(val);

			el.appendChild(card);
		});
	},

	renderEndpoints(endpoints) {
		const el = document.getElementById('access-endpoints');
		if (!el) return;
		if (!endpoints.length) { el.textContent = '暂无数据'; return; }
		el.innerHTML = '';
		endpoints.slice(0, 10).forEach(function(ep) {
			const row = document.createElement('div');
			row.style.cssText = 'display:flex;justify-content:space-between;padding:4px 0;font-size:13px;';
			const name = document.createElement('span');
			name.textContent = ep.endpoint || ep.name || '-';
			row.appendChild(name);
			const cnt = document.createElement('span');
			cnt.style.fontWeight = '600';
			cnt.textContent = String(ep.cnt || ep.count || 0);
			row.appendChild(cnt);
			el.appendChild(row);
		});
	},

	renderTrend(trend) {
		const el = document.getElementById('access-trend');
		if (!el) return;
		if (!trend.length) { el.textContent = '暂无数据'; return; }
		el.innerHTML = '';
		const max = Math.max.apply(null, trend.map(function(t) { return t.cnt || t.count || 0; }));
		trend.forEach(function(t) {
			const row = document.createElement('div');
			row.style.cssText = 'display:flex;align-items:center;gap:8px;padding:2px 0;font-size:12px;';
			const dateSpan = document.createElement('span');
			dateSpan.style.width = '80px';
			dateSpan.textContent = t.date || '-';
			row.appendChild(dateSpan);
			const barWrap = document.createElement('div');
			barWrap.style.cssText = 'flex:1;height:16px;background:var(--md-surface-variant);border-radius:4px;overflow:hidden;';
			const bar = document.createElement('div');
			const pct = max > 0 ? ((t.cnt || t.count || 0) / max * 100) : 0;
			bar.style.cssText = 'height:100%;background:var(--md-primary);border-radius:4px;width:' + pct + '%;';
			barWrap.appendChild(bar);
			row.appendChild(barWrap);
			const cntSpan = document.createElement('span');
			cntSpan.style.width = '40px';
			cntSpan.style.textAlign = 'right';
			cntSpan.textContent = String(t.cnt || t.count || 0);
			row.appendChild(cntSpan);
			el.appendChild(row);
		});
	},

	renderTopIPs(ips) {
		const el = document.getElementById('access-top-ips');
		if (!el) return;
		if (!ips.length) { el.innerHTML = '<tr><td colspan="3" style="text-align:center;color:var(--on-surface-variant);">暂无数据</td></tr>'; return; }
		el.innerHTML = '';
		ips.slice(0, 20).forEach(function(ip) {
			const tr = document.createElement('tr');
			const tdIp = document.createElement('td');
			tdIp.textContent = ip.ip || '-';
			tr.appendChild(tdIp);
			const tdCnt = document.createElement('td');
			tdCnt.textContent = String(ip.cnt || ip.count || 0);
			tr.appendChild(tdCnt);
			const tdUa = document.createElement('td');
			tdUa.className = 'mobile-hide';
			tdUa.textContent = (ip.user_agent || '-').substring(0, 60);
			tr.appendChild(tdUa);
			el.appendChild(tr);
		});
	},

	renderBrowserStats(browsers) {
		const el = document.getElementById('access-browsers');
		if (!el) return;
		if (!browsers.length) { el.textContent = '暂无数据'; return; }
		el.innerHTML = '';
		browsers.slice(0, 8).forEach(function(b) {
			const row = document.createElement('div');
			row.style.cssText = 'display:flex;justify-content:space-between;padding:4px 0;font-size:13px;';
			const name = document.createElement('span');
			name.textContent = b.browser || b.name || '-';
			row.appendChild(name);
			const cnt = document.createElement('span');
			cnt.style.fontWeight = '600';
			cnt.textContent = String(b.cnt || b.count || 0);
			row.appendChild(cnt);
			el.appendChild(row);
		});
	},

	renderDeviceStats(devices) {
		const el = document.getElementById('access-devices');
		if (!el) return;
		if (!devices.length) { el.textContent = '暂无数据'; return; }
		el.innerHTML = '';
		devices.forEach(function(d) {
			const row = document.createElement('div');
			row.style.cssText = 'display:flex;justify-content:space-between;padding:4px 0;font-size:13px;';
			const name = document.createElement('span');
			name.textContent = d.device_type || d.device || d.name || '-';
			row.appendChild(name);
			const cnt = document.createElement('span');
			cnt.style.fontWeight = '600';
			cnt.textContent = String(d.cnt || d.count || 0);
			row.appendChild(cnt);
			el.appendChild(row);
		});
	},

	renderRefererStats(referers) {
		const el = document.getElementById('access-referers');
		if (!el) return;
		if (!referers.length) { el.textContent = '暂无数据'; return; }
		el.innerHTML = '';
		referers.slice(0, 8).forEach(function(r) {
			const row = document.createElement('div');
			row.style.cssText = 'display:flex;justify-content:space-between;padding:4px 0;font-size:13px;';
			const name = document.createElement('span');
			name.style.cssText = 'overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1;';
			name.textContent = r.referer_domain || r.referer || r.name || '-';
			row.appendChild(name);
			const cnt = document.createElement('span');
			cnt.style.cssText = 'font-weight:600;margin-left:8px;';
			cnt.textContent = String(r.cnt || r.count || 0);
			row.appendChild(cnt);
			el.appendChild(row);
		});
	},

	async loadAccessLogs(page) {
		if (!page || page < 1) page = 1;
		this.logsPage = page;

		const periodEl = document.getElementById('stats-period');
		const catEl = document.getElementById('stats-category');
		const period = periodEl ? periodEl.value : 'week';
		const category = catEl ? catEl.value : '';

		const tbody = document.getElementById('access-logs-tbody');
		if (!tbody) return;

		tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:20px;"><div class="spinner" style="margin:0 auto;"></div></td></tr>';

		try {
			let url = '/api/admin/access-logs?page=' + page + '&limit=' + this.LOGS_LIMIT +
				'&period=' + encodeURIComponent(period);
			if (category) url += '&category=' + encodeURIComponent(category);

			const res = await fetch(url);
			if (!res.ok) throw new Error('HTTP ' + res.status);
			const data = await res.json();
			const logs = Array.isArray(data.logs) ? data.logs : (Array.isArray(data) ? data : []);

			tbody.innerHTML = '';
			if (logs.length === 0) {
				tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:var(--on-surface-variant);">暂无日志</td></tr>';
			} else {
				logs.forEach(function(log) {
					const tr = document.createElement('tr');
					const fields = [
						log.created_at || log.time || '-',
						log.category || log.username || '-',
						log.endpoint || '-',
						log.type || '-',
						log.ip || '-',
						(log.user_agent || '-').substring(0, 40),
						(log.referer || '-').substring(0, 40)
					];
					const hideClasses = ['', '', 'mobile-hide', 'mobile-hide', '', 'mobile-hide', 'mobile-hide'];
					fields.forEach(function(val, idx) {
						const td = document.createElement('td');
						if (hideClasses[idx]) td.className = hideClasses[idx];
						td.textContent = val;
						tr.appendChild(td);
					});
					tbody.appendChild(tr);
				});
			}

			// Pagination
			const totalPages = data.pages || Math.ceil((data.total || 0) / this.LOGS_LIMIT) || 1;
			const paginationEl = document.getElementById('access-logs-pagination');
			if (paginationEl) {
				if (totalPages <= 1) {
					paginationEl.innerHTML = '';
				} else {
					let html = '';
					if (page > 1) html += '<button class="page-item" onclick="PicAPI.AccessStats.loadAccessLogs(' + (page - 1) + ')">上一页</button>';
					const start = Math.max(1, page - 3);
					const end = Math.min(totalPages, page + 3);
					for (let i = start; i <= end; i++) {
						html += '<button class="page-item ' + (i === page ? 'active' : '') + '" onclick="PicAPI.AccessStats.loadAccessLogs(' + i + ')">' + i + '</button>';
					}
					if (page < totalPages) html += '<button class="page-item" onclick="PicAPI.AccessStats.loadAccessLogs(' + (page + 1) + ')">下一页</button>';
					paginationEl.innerHTML = html;
				}
			}
		} catch (e) {
			console.error('loadAccessLogs failed:', e);
			tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:var(--md-error);">加载失败</td></tr>';
		}
	},

	async cleanupLogs() {
		if (!confirm('确定清理30天前的访问日志？')) return;

		try {
			const res = await fetch('/api/admin/access-stats/cleanup', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-CSRF-Token': PicAPI.State?.csrfToken || ''
				}
			});

			if (!res.ok) {
				throw new Error('HTTP ' + res.status);
			}

			const data = await res.json();
			if (data.success) {
				PicAPI.UI.showToast('已清理 ' + (data.deleted || 0) + ' 条过期日志', 'success');
				this.loadStats();
			} else {
				PicAPI.UI.showToast(data.error || '清理失败', 'error');
			}
		} catch (e) {
			console.error('cleanupLogs failed:', e);
			PicAPI.UI.showToast('网络错误', 'error');
		}
	},

	async loadHealthCheck() {
		const el = document.getElementById('access-health-content');
		if (!el) return;

		el.innerHTML = '<div class="spinner" style="margin:8px 0;"></div>';

		try {
			const res = await fetch('/api/admin/health');
			if (!res.ok) throw new Error('HTTP ' + res.status);
			const data = await res.json();

			el.innerHTML = '';
			const items = Array.isArray(data.checks) ? data.checks : (Array.isArray(data) ? data : [data]);
			items.forEach(function(item) {
				const row = document.createElement('div');
				row.style.cssText = 'display:flex;justify-content:space-between;padding:6px 0;font-size:13px;border-bottom:1px solid var(--md-outline-variant);';
				const name = document.createElement('span');
				name.textContent = item.name || item.check || '-';
				row.appendChild(name);
				const status = document.createElement('span');
				const ok = item.status === 'ok' || item.ok === true;
				status.style.cssText = 'font-weight:600;color:' + (ok ? 'var(--md-success)' : 'var(--md-error)') + ';';
				status.textContent = ok ? '正常' : (item.message || '异常');
				row.appendChild(status);
				el.appendChild(row);
			});

			const refreshBtn = document.createElement('button');
			refreshBtn.className = 'btn btn-sm';
			refreshBtn.style.marginTop = '12px';
			refreshBtn.textContent = '重新检查';
			refreshBtn.onclick = function() { PicAPI.AccessStats.loadHealthCheck(); };
			el.appendChild(refreshBtn);
		} catch (e) {
			console.error('loadHealthCheck failed:', e);
			el.innerHTML = '<p style="color:var(--md-error);">健康检查失败</p>';
		}
	}
};

window.PicAPI.AccessStats = PicAPI.AccessStats;
