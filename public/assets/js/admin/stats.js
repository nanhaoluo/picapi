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
            const data = await PicAPI.API.get('/api/admin/stats');
            if (data) this.render(data);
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
        const cacheCount = Number(data.cache_count ?? data.temp_count ?? 0);
        if (Number.isFinite(cacheCount)) {
            animateValue(document.getElementById('stat-temp-count'), cacheCount);
        } else {
            const el = document.getElementById('stat-temp-count');
            if (el) el.textContent = data.cache_count ?? data.temp_count ?? '-';
        }
        
        // 缓存空间
        const statTempSize = document.getElementById('stat-temp-size');
        if (statTempSize) {
            const cacheBytes = Number(data.cache_size_bytes ?? data.temp_size_bytes ?? 0);
            statTempSize.textContent = ((Number.isFinite(cacheBytes) ? cacheBytes : 0) / 1024 / 1024).toFixed(2) + ' MB';
        }
        
        // 任务队列
        const statQueue = document.getElementById('stat-queue');
        if (statQueue && data.queue) {
            const queued = Number(data.queue.queued || 0);
            const processing = Number(data.queue.processing || 0);
            const failed = Number(data.queue.failed || 0);
            const active = Number(data.queue.active ?? (queued + processing));
            if (active > 0) {
                animateValue(statQueue, active);
            } else {
                statQueue.textContent = '空闲';
            }
            statQueue.style.color = active > 0 ? 'var(--md-primary)' : '';
            const total = Number(data.queue.total ?? 0);
            statQueue.title = '待处理 ' + queued +
                '，处理中 ' + processing +
                '，失败 ' + failed +
                '，总计 ' + total;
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
            const data = await PicAPI.API.get('/api/admin/queue/tasks');
            if (!data) throw new Error('Empty response');
            const items = Array.isArray(data.items) ? data.items : (Array.isArray(data) ? data : []);
            this.renderList(items, summaryEl, listEl, data.stats || null);
        } catch (e) {
            console.error('Queue refresh failed:', e);
            listEl.innerHTML = '<p style="color:var(--md-error);text-align:center;padding:20px;">加载失败</p>';
        }
    },

    renderList(items, summaryEl, listEl, stats = null) {
        if (!listEl) return;

        // Summary counts
        const counts = { queued: 0, processing: 0, done: 0, failed: 0 };
        items.forEach(function(t) {
            const s = PicAPI.Queue.normalizeStatus(t.status || '');
            if (counts.hasOwnProperty(s)) counts[s]++;
        });

        if (summaryEl) {
            const source = stats || counts;
            const total = stats ? (stats.total || 0) : items.length;
            summaryEl.textContent = '排队: ' + (source.queued || 0) +
                ' | 处理中: ' + (source.processing || 0) +
                ' | 完成: ' + (source.done || 0) +
                ' | 失败: ' + (source.failed || 0) +
                ' | 总计: ' + total;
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

            const status = PicAPI.Queue.normalizeStatus(task.status || 'unknown');
            const isFailed = status === 'failed';

            const header = document.createElement('div');
            header.style.cssText = 'display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;';

            const typeSpan = document.createElement('span');
            typeSpan.style.fontWeight = '600';
            typeSpan.textContent = (task.queue_label ? task.queue_label + ' / ' : '') + PicAPI.Queue.formatType(task.type);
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
        status = this.normalizeStatus(status);
        const map = { queued: '排队中', processing: '处理中', done: '已完成', failed: '失败' };
        return map[status] || status;
    },

    normalizeStatus(status) {
        const map = {
            pending: 'queued',
            queued: 'queued',
            ready: 'queued',
            retry: 'queued',
            running: 'processing',
            processing: 'processing',
            claimed: 'processing',
            completed: 'done',
            complete: 'done',
            done: 'done',
            success: 'done',
            failed: 'failed',
            error: 'failed'
        };
        return map[String(status || '').toLowerCase()] || 'unknown';
    },

    formatType(type) {
        const map = { compress: '压缩', compression: '压缩', batch_compress: '批量压缩', thumbnail: '缩略图', enhance: '锐化', cleanup: '清理' };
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
        
        // Bind events
        const btnHealth = document.getElementById('btn-health-check');
        if (btnHealth) btnHealth.addEventListener('click', () => this.loadHealthCheck());

        this._populateCategoryFilter();
        if (PicAPI.Animations) {
            const cards = container.querySelectorAll('.card, .stat-card, .glass-card');
            if (cards.length > 0) {
                PicAPI.Animations.observeScrollFadeIn({ children: cards });
            }
        }
        this.initialized = true;
        this.loadStats();
    },

    destroy() {
        const container = document.getElementById('stats-view');
        if (container) container.innerHTML = '';
        this.initialized = false;
        this.logsPage = 1;
    },

    /**
     * Populate category filter from current user list
     * @private
     */
    _populateCategoryFilter() {
        const sel = document.getElementById('stats-category');
        if (!sel) return;
        const users = PicAPI.State?.users;
        if (!Array.isArray(users) || users.length === 0) return;
        users.forEach(function(u) {
            const opt = document.createElement('option');
            opt.value = u.username || '';
            opt.textContent = u.username || '-';
            sel.appendChild(opt);
        });
    },

    generateHTML() {
        const icon = PicAPI.Icons ? PicAPI.Icons.getSVG.bind(PicAPI.Icons) : (name) => '';
        
        return (
            // Summary stat cards
            '<div class="access-stats-grid" id="access-stats-summary">' +
            this._summaryCardHTML('总请求', '0', 'stat-icon-primary', 'activity') +
            this._summaryCardHTML('独立 IP', '0', 'stat-icon-secondary', 'mapPin') +
            this._summaryCardHTML('独立图片', '0', 'stat-icon-tertiary', 'image') +
            '</div>' +

            // Charts row: Trend + Endpoints
            '<div class="access-stats-cards-grid" style="grid-template-columns:1fr 1fr;">' +
            this._sectionCardHTML('每日趋势', 'trend', 'access-trend') +
            this._sectionCardHTML('端点分布', 'network', 'access-endpoints') +
            '</div>' +

            // Stats row: Browsers + Devices + Referers
            '<div class="access-stats-cards-grid" style="grid-template-columns:1fr 1fr 1fr;">' +
            this._sectionCardHTML('浏览器', 'browser', 'access-browsers') +
            this._sectionCardHTML('设备类型', 'mobile', 'access-devices') +
            this._sectionCardHTML('来源', 'link', 'access-referers') +
            '</div>' +

            // Top IPs table
            this._sectionCardHTML('热门 IP', 'mapPin', null,
                '<div class="table-container"><table><thead><tr><th>IP</th><th>请求数</th><th class="mobile-hide">客户端</th></tr></thead>' +
                '<tbody id="access-top-ips"></tbody></table></div>') +

            // Access logs table
            this._sectionCardHTML('访问日志', 'fileText', null,
                '<div class="table-container"><table><thead><tr><th>时间</th><th>分类</th><th class="mobile-hide">端点</th>' +
                '<th class="mobile-hide">类型</th><th>IP</th><th class="mobile-hide">客户端</th><th class="mobile-hide">来源</th></tr></thead>' +
                '<tbody id="access-logs-tbody"></tbody></table></div>' +
                '<div id="access-logs-pagination" class="pagination" style="margin-top:12px;"></div>') +

            // Health check
            this._sectionCardHTML('健康检查', 'activity', null,
                '<div id="access-health-content"><button class="btn btn-sm" id="btn-health-check">' +
                icon('activity', 14) +
                ' 运行检查</button></div>') +

            '</div>'
        );
    },

    /**
     * Generate summary stat card HTML
     * @private
     */
    _summaryCardHTML(label, value, iconClass, iconName) {
        const svg = PicAPI.Icons ? PicAPI.Icons.getSVG(iconName, 18) : '';
        return '<div class="glass-card stat-card">' +
            '<div class="stat-card-header">' +
            '<div class="stat-icon ' + iconClass + '">' +
            svg +
            '</div></div>' +
            '<div class="stat-value">' + value + '</div>' +
            '<div class="stat-label">' + label + '</div>' +
            '</div>';
    },

    /**
     * Generate section card wrapper HTML
     * @private
     */
    _sectionCardHTML(title, iconName, contentId, innerHTML) {
        const svg = PicAPI.Icons ? PicAPI.Icons.getSVG(iconName, 16) : '';
        const contentAttr = contentId ? ' id="' + contentId + '"' : '';
        const body = innerHTML || '<div' + contentAttr + '><div class="as-placeholder">加载中...</div></div>';
        const wrappedBody = innerHTML ? body : '<div' + contentAttr + '><div class="as-placeholder">加载中...</div></div>';
        return '<div class="glass-card section-card"><div class="section-card-header"><div class="section-card-title">' +
            svg +
            '<h3>' + title + '</h3></div></div>' +
            (innerHTML ? innerHTML : '<div' + contentAttr + '><div class="as-placeholder">加载中...</div></div>') +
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

            const data = await PicAPI.API.get(url);
            if (!data) throw new Error('Empty response');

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

        const values = [
            s.total_requests || s.total || 0,
            s.unique_ips || 0,
            s.unique_images || 0
        ];

        const valueEls = el.querySelectorAll('.stat-value');
        for (let i = 0; i < valueEls.length && i < values.length; i++) {
            const v = values[i];
            if (typeof v === 'number' && PicAPI.Animations) {
                PicAPI.Animations.countUp(valueEls[i], v);
            } else {
                valueEls[i].textContent = String(v);
            }
        }

        if (PicAPI.Animations) {
            PicAPI.Animations.staggerFadeIn(el, { force: true });
        }
    },

    /**
     * Render bar list for endpoints/browsers/devices/referers
     * @private
     */
    _renderBarList(el, items, nameKey, countKey, color) {
        if (!el) return;
        if (!items || items.length === 0) {
            el.innerHTML = '<div class="as-empty">暂无数据</div>';
            return;
        }

        el.innerHTML = '';
        const max = Math.max.apply(null, items.map(function(i) {
            return i[countKey] || i.cnt || i.count || 0;
        }));

        items.forEach(function(item) {
            const name = item[nameKey] || item.name || '-';
            const cnt = item[countKey] || item.cnt || item.count || 0;
            const pct = max > 0 ? (cnt / max * 100) : 0;

            const row = document.createElement('div');
            row.className = 'as-bar-row';

            const info = document.createElement('div');
            info.className = 'as-bar-info';

            const nameEl = document.createElement('span');
            nameEl.className = 'as-bar-name';
            nameEl.textContent = name;
            nameEl.title = name;
            info.appendChild(nameEl);

            const cntEl = document.createElement('span');
            cntEl.className = 'as-bar-count';
            cntEl.textContent = String(cnt);
            info.appendChild(cntEl);

            row.appendChild(info);

            const track = document.createElement('div');
            track.className = 'as-bar-track';
            const bar = document.createElement('div');
            bar.className = 'as-bar-fill';
            bar.style.width = pct + '%';
            if (color) bar.style.background = color;
            track.appendChild(bar);
            row.appendChild(track);

            el.appendChild(row);
        });
    },

    renderEndpoints(endpoints) {
        const el = document.getElementById('access-endpoints');
        this._renderBarList(el, endpoints.slice(0, 10), 'endpoint', 'cnt', 'var(--md-primary)');
    },

    renderTrend(trend) {
        const el = document.getElementById('access-trend');
        if (!el) return;
        if (!trend || trend.length === 0) {
            el.innerHTML = '<div class="as-empty">暂无数据</div>';
            return;
        }

        el.innerHTML = '';
        const max = Math.max.apply(null, trend.map(function(t) { return t.cnt || t.count || 0; }));

        // Build a mini bar chart
        const chart = document.createElement('div');
        chart.className = 'as-trend-chart';

        trend.forEach(function(t) {
            const cnt = t.cnt || t.count || 0;
            const pct = max > 0 ? (cnt / max * 100) : 0;

            const col = document.createElement('div');
            col.className = 'as-trend-col';
            col.title = (t.date || '-') + ': ' + cnt;

            const bar = document.createElement('div');
            bar.className = 'as-trend-bar';
            bar.style.height = Math.max(pct, 2) + '%';
            col.appendChild(bar);

            const label = document.createElement('div');
            label.className = 'as-trend-label';
            // Show short date (MM-DD)
            const dateStr = t.date || '';
            label.textContent = dateStr.length > 5 ? dateStr.substring(5) : dateStr;
            col.appendChild(label);

            chart.appendChild(col);
        });

        el.appendChild(chart);
    },

    renderTopIPs(ips) {
        const el = document.getElementById('access-top-ips');
        if (!el) return;
        if (!ips || ips.length === 0) {
            el.innerHTML = '<tr><td colspan="3" style="text-align:center;color:var(--md-on-surface-variant);padding:20px;">暂无数据</td></tr>';
            return;
        }
        el.innerHTML = '';
        ips.slice(0, 20).forEach(function(ip) {
            const tr = document.createElement('tr');
            const tdIp = document.createElement('td');
            tdIp.textContent = ip.ip || '-';
            tr.appendChild(tdIp);
            const tdCnt = document.createElement('td');
            tdCnt.style.fontWeight = '600';
            tdCnt.textContent = String(ip.cnt || ip.count || 0);
            tr.appendChild(tdCnt);
            const tdUa = document.createElement('td');
            tdUa.className = 'mobile-hide';
            tdUa.style.cssText = 'max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;';
            tdUa.textContent = (ip.user_agent || '-').substring(0, 60);
            tr.appendChild(tdUa);
            el.appendChild(tr);
        });
    },

    renderBrowserStats(browsers) {
        const el = document.getElementById('access-browsers');
        this._renderBarList(el, browsers.slice(0, 8), 'browser', 'cnt', 'var(--md-secondary)');
    },

    renderDeviceStats(devices) {
        const el = document.getElementById('access-devices');
        if (!el) return;
        if (!devices || devices.length === 0) {
            el.innerHTML = '<div class="as-empty">暂无数据</div>';
            return;
        }

        el.innerHTML = '';
        const total = devices.reduce(function(sum, d) { return sum + (d.cnt || d.count || 0); }, 0);
        const colors = ['var(--md-primary)', 'var(--md-secondary)', 'var(--md-tertiary)', 'var(--md-error)'];
        
        const getIcon = (name) => {
            const n = (name || '').toLowerCase();
            if (n.includes('mobile')) return PicAPI.Icons ? PicAPI.Icons.get('mobile') : '';
            if (n.includes('tablet')) return PicAPI.Icons ? PicAPI.Icons.get('tablet') : '';
            if (n.includes('bot')) return PicAPI.Icons ? PicAPI.Icons.get('bot') : '';
            return PicAPI.Icons ? PicAPI.Icons.get('desktop') : '';
        };

        devices.forEach(function(d, idx) {
            const name = d.device_type || d.device || d.name || '-';
            const cnt = d.cnt || d.count || 0;
            const pct = total > 0 ? Math.round(cnt / total * 100) : 0;
            const color = colors[idx % colors.length];
            const iconPath = getIcon(name);

            const row = document.createElement('div');
            row.className = 'as-device-row';

            row.innerHTML = '<div class="as-device-icon" style="color:' + color + ';">' +
                '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + iconPath + '</svg>' +
                '</div>' +
                '<div class="as-device-info">' +
                '<div class="as-device-name">' + name + '</div>' +
                '<div class="as-device-meta">' + cnt + ' 次 · ' + pct + '%</div>' +
                '</div>' +
                '<div class="as-device-pct" style="color:' + color + ';">' + pct + '%</div>';

            el.appendChild(row);
        });
    },

    renderRefererStats(referers) {
        const el = document.getElementById('access-referers');
        this._renderBarList(el, referers.slice(0, 8), 'referer_domain', 'cnt', 'var(--md-tertiary)');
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

            const data = await PicAPI.API.get(url);
            if (!data) throw new Error('Empty response');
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
                    if (page > 1) html += '<button class="page-item" data-page="' + (page - 1) + '">上一页</button>';
                    const start = Math.max(1, page - 3);
                    const end = Math.min(totalPages, page + 3);
                    for (let i = start; i <= end; i++) {
                        html += '<button class="page-item ' + (i === page ? 'active' : '') + '" data-page="' + i + '">' + i + '</button>';
                    }
                    if (page < totalPages) html += '<button class="page-item" data-page="' + (page + 1) + '">下一页</button>';
                    paginationEl.innerHTML = html;
                    paginationEl.querySelectorAll('[data-page]').forEach((btn) => {
                        btn.addEventListener('click', () => this.loadAccessLogs(parseInt(btn.dataset.page, 10)));
                    });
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
            const data = await PicAPI.API.post('/api/admin/access-logs/cleanup', {});

            if (data && data.success) {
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
            const data = await PicAPI.API.get('/api/admin/health');
            if (!data) throw new Error('Empty response');

            el.innerHTML = '';

            // Overall status banner
            const overallStatus = data.status || 'unknown';
            const overallOk = overallStatus === 'healthy';
            const banner = document.createElement('div');
            banner.style.cssText = 'display:flex;align-items:center;gap:8px;padding:8px 12px;margin-bottom:8px;border-radius:8px;font-size:13px;font-weight:600;' +
                'background:' + (overallOk ? 'var(--md-success-container, #e8f5e9)' : 'var(--md-error-container, #ffebee)') + ';' +
                'color:' + (overallOk ? 'var(--md-on-success-container, #2e7d32)' : 'var(--md-on-error-container, #d32f2f)') + ';';
            banner.textContent = overallOk ? '系统状态正常' : '系统存在异常';
            el.appendChild(banner);

            // Render each check item from checks object
            const checks = data.checks || {};
            const checkNames = {
                database: '数据库',
                storage: '磁盘存储',
                directories: '目录权限',
                extensions: 'PHP 扩展',
                queue: '任务队列',
                php: 'PHP 配置'
            };

            const keys = Object.keys(checks);
            for (let i = 0; i < keys.length; i++) {
                const key = keys[i];
                const item = checks[key];
                if (!item || typeof item !== 'object') continue;

                const row = document.createElement('div');
                row.style.cssText = 'display:flex;justify-content:space-between;align-items:center;padding:8px 0;font-size:13px;border-bottom:1px solid var(--md-outline-variant);';

                const nameEl = document.createElement('span');
                nameEl.textContent = checkNames[key] || key;
                row.appendChild(nameEl);

                const statusEl = document.createElement('span');
                const itemOk = item.status === 'healthy';
                const itemWarn = item.status === 'warning';
                statusEl.style.cssText = 'font-weight:600;color:' +
                    (itemOk ? 'var(--md-success, #2e7d32)' : (itemWarn ? 'var(--md-warning, #f57c00)' : 'var(--md-error, #d32f2f)')) + ';';
                statusEl.textContent = itemOk ? '正常' : (item.message || (itemWarn ? '警告' : '异常'));
                row.appendChild(statusEl);

                el.appendChild(row);
            }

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

// ─── 迁移管理模块 ───────────────────────────────────────
PicAPI.MigrationManager = {
    async loadStatus() {
        const tbody = document.getElementById('migration-tbody');
        if (!tbody) return;
        try {
            const data = await PicAPI.API.get('/api/admin/migration/status');
            if (!data || !data.migrations) {
                tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;padding:20px;">加载失败</td></tr>';
                return;
            }
            this.render(data.migrations, tbody);
        } catch (e) {
            tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;padding:20px;color:var(--md-error);">加载失败</td></tr>';
        }
    },

    render(migrations, tbody) {
        if (!migrations.length) {
            tbody.innerHTML = '<tr><td colspan="4" style="text-align:center;padding:20px;">暂无数据表</td></tr>';
            return;
        }
        tbody.innerHTML = '';
        migrations.forEach(m => {
            const tr = document.createElement('tr');
            const missingCols = m.missing_columns || [];
            const missingIdx = m.missing_indexes || [];
            const hasMissing = missingCols.length > 0 || missingIdx.length > 0;

            let statusBadge;
            if (!m.exists) {
                statusBadge = '<span style="color:var(--md-error,#d32f2f);font-weight:600;">✗ 缺失</span>';
            } else if (hasMissing) {
                statusBadge = '<span style="color:var(--md-warning,#ed6c02);font-weight:600;">⚠ 需修复</span>';
            } else {
                statusBadge = '<span style="color:var(--md-success,#2e7d32);font-weight:600;">✓ 正常</span>';
            }

            let details = '-';
            if (!m.exists) {
                details = '表不存在';
            } else if (hasMissing) {
                const parts = [];
                if (missingCols.length > 0) {
                    parts.push('缺失字段: ' + missingCols.join(', '));
                }
                if (missingIdx.length > 0) {
                    parts.push('缺失索引: ' + missingIdx.join(', '));
                }
                details = this.esc(parts.join('；'));
            }

            tr.innerHTML =
                '<td style="font-family:monospace;font-size:13px;">' + this.esc(m.name) + '</td>' +
                '<td>' + statusBadge + '</td>' +
                '<td style="font-size:12px;">' + details + '</td>' +
                '<td>-</td>';
            tbody.appendChild(tr);
        });
    },

    async runAll() {
        if (!confirm('确定执行所有待运行的迁移？')) return;
        try {
            const res = await fetch('/api/admin/migration/run', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': PicAPI.State?.csrfToken || '' }
            });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            if (data.success) {
                const s = data.summary;
                if (s) {
                    const parts = [];
                    if (s.applied > 0) parts.push('执行 ' + s.applied + ' 个');
                    if (s.skipped > 0) parts.push('跳过 ' + s.skipped + ' 个');
                    if (s.failed > 0) parts.push('失败 ' + s.failed + ' 个');
                    const msg = parts.length > 0 ? parts.join('，') : '无待执行迁移';
                    PicAPI.UI.showToast(msg, s.failed > 0 ? 'warning' : 'success');
                } else {
                    PicAPI.UI.showToast('迁移执行完成', 'success');
                }
                this.loadStatus();
            } else {
                PicAPI.UI.showToast(data.error || '执行失败', 'error');
            }
        } catch (e) {
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    async rollbackLast() {
        if (!confirm('确定回滚最近一批迁移？此操作可能导致数据丢失。')) return;
        try {
            const res = await fetch('/api/admin/migration/rollback', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': PicAPI.State?.csrfToken || '' }
            });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('回滚完成', 'success');
                this.loadStatus();
            } else {
                PicAPI.UI.showToast(data.error || '回滚失败', 'error');
            }
        } catch (e) {
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    async rollbackOne(name) {
        if (!confirm('确定回滚迁移 [' + name + ']？此操作可能导致数据丢失。')) return;
        try {
            const res = await fetch('/api/admin/migration/rollback', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': PicAPI.State?.csrfToken || '' },
                body: JSON.stringify({ name })
            });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('回滚 ' + name + ' 完成', 'success');
                this.loadStatus();
            } else {
                PicAPI.UI.showToast(data.error || '回滚失败', 'error');
            }
        } catch (e) {
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    esc(s) {
        const d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML;
    }
};
