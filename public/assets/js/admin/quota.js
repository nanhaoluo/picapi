/**
 * PicAPI Admin - 套餐卡密管理模块
 */
'use strict';

PicAPI.Quota = {
    currentPage: 1,
    pageSize: 20,
    _initialized: false,
    selectedIds: new Set(),

    init() {
        if (this._initialized) return;
        this._initialized = true;
        this.bindEvents();
    },

    bindEvents() {
        const createPlanBtn = document.getElementById('create-plan-btn');
        if (createPlanBtn) createPlanBtn.addEventListener('click', () => this.showPlanModal());

        const generateBtn = document.getElementById('generate-codes-btn');
        if (generateBtn) generateBtn.addEventListener('click', () => this.generateCodes());

        const copyBtn = document.getElementById('copy-codes-btn');
        if (copyBtn) copyBtn.addEventListener('click', () => this.copyCodes());

        const refreshBtn = document.getElementById('refresh-quota-btn');
        if (refreshBtn) refreshBtn.addEventListener('click', () => this.loadAll());

        const statusFilter = document.getElementById('redeem-status-filter');
        if (statusFilter) statusFilter.addEventListener('change', () => { this.currentPage = 1; this.loadCodes(); });

        const searchInput = document.getElementById('redeem-search');
        if (searchInput) searchInput.addEventListener('input', PicAPI.Utils.debounce(() => { this.currentPage = 1; this.loadCodes(); }, 400));

        // 批量操作事件
        const selectAll = document.getElementById('redeem-select-all');
        if (selectAll) selectAll.addEventListener('change', (e) => this.toggleSelectAll(e.target.checked));

        const batchDisableBtn = document.getElementById('redeem-batch-disable-btn');
        if (batchDisableBtn) batchDisableBtn.addEventListener('click', () => this.batchAction('disable'));

        const batchDeleteBtn = document.getElementById('redeem-batch-delete-btn');
        if (batchDeleteBtn) batchDeleteBtn.addEventListener('click', () => this.batchAction('delete'));

        const batchCancelBtn = document.getElementById('redeem-batch-cancel-btn');
        if (batchCancelBtn) batchCancelBtn.addEventListener('click', () => this.clearSelection());
    },

    loadAll() {
        this.init();
        this.loadPlans();
        this.loadCodes();
        this.loadStats();
        this.loadUsageStats();
    },

    // ========== Plans ==========
    async loadPlans() {
        try {
            const data = await PicAPI.API.get('/api/admin/plans');
            if (!data.success) throw new Error(data.error || 'Unknown error');
            const plans = data.plans || [];
            this.renderPlans(plans);
            this.updatePlanSelect(plans);
        } catch (e) {
            console.error('加载套餐失败:', e);
        }
    },

    renderPlans(plans) {
        const tbody = document.getElementById('plans-tbody');
        if (!tbody) return;
        if (!plans.length) {
            tbody.innerHTML = '<tr><td colspan="10" style="text-align:center;padding:20px;">暂无套餐</td></tr>';
            return;
        }
        tbody.innerHTML = plans.map(p => `<tr>
            <td>${this.esc(p.name)}</td>
            <td><code>${this.esc(p.slug)}</code></td>
            <td>${PicAPI.Utils.formatBytes(p.storage_limit)}</td>
            <td>${PicAPI.Utils.formatBytes(p.bandwidth_limit)}</td>
            <td>${p.upload_limit}</td>
            <td>${p.api_limit}</td>
            <td>${p.duration_days || '∞'}</td>
            <td>${p.subscriber_count || 0}</td>
            <td>${p.is_default ? '✓' : ''}</td>
            <td style="white-space:nowrap;">
                <button class="btn btn-sm" data-plan-edit="${p.id}">编辑</button>
                ${!p.is_default ? `<button class="btn btn-sm btn-danger" data-plan-delete="${p.id}">删除</button>` : ''}
            </td>
        </tr>`).join('');

        tbody.querySelectorAll('[data-plan-edit]').forEach(btn => {
            btn.addEventListener('click', () => this.showPlanModal(parseInt(btn.dataset.planEdit)));
        });
        tbody.querySelectorAll('[data-plan-delete]').forEach(btn => {
            btn.addEventListener('click', () => this.deletePlan(parseInt(btn.dataset.planDelete)));
        });
    },

    updatePlanSelect(plans) {
        const sel = document.getElementById('redeem-plan-select');
        if (!sel) return;
        sel.innerHTML = plans.filter(p => p.is_active).map(p => `<option value="${p.id}">${this.esc(p.name)}</option>`).join('');
    },

    async showPlanModal(planId) {
        let plan = null;
        if (planId) {
            try {
                const data = await PicAPI.API.get('/api/admin/plans');
                const plans = data.plans || [];
                plan = plans.find(p => p.id === planId);
            } catch (e) { /* ignore */ }
        }

        const old = document.getElementById('planEditModal');
        if (old) old.remove();

        const title = plan ? '编辑套餐' : '新增套餐';
        const modal = document.createElement('div');
        modal.className = 'modal';
        modal.id = 'planEditModal';
        modal.innerHTML = `<div class="modal-content" style="max-width:440px;max-height:90vh;overflow-y:auto;">
            <h3>${title}</h3>
            <div class="modal-form">
                <div><label style="font-size:12px;">名称</label><input type="text" id="plan-name" class="md-input" value="${plan ? this.esc(plan.name) : ''}"></div>
                <div><label style="font-size:12px;">标识(slug)</label><input type="text" id="plan-slug" class="md-input" value="${plan ? this.esc(plan.slug) : ''}" ${plan ? 'readonly style="opacity:0.6"' : ''}></div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                    <div><label style="font-size:12px;">存储限制(MB)</label><input type="number" id="plan-storage" class="md-input" value="${plan ? Math.round(plan.storage_limit / 1048576) : 100}"></div>
                    <div><label style="font-size:12px;">带宽/月(MB)</label><input type="number" id="plan-bandwidth" class="md-input" value="${plan ? Math.round(plan.bandwidth_limit / 1048576) : 1024}"></div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                    <div><label style="font-size:12px;">上传/日</label><input type="number" id="plan-upload" class="md-input" value="${plan ? plan.upload_limit : 20}"></div>
                    <div><label style="font-size:12px;">API/日</label><input type="number" id="plan-api" class="md-input" value="${plan ? plan.api_limit : 200}"></div>
                </div>
                <div><label style="font-size:12px;">有效天数(0=永久)</label><input type="number" id="plan-duration" class="md-input" value="${plan ? (plan.duration_days || 0) : 30}"></div>
                <div class="modal-actions">
                    <button class="btn btn-cancel" id="plan-modal-cancel">取消</button>
                    <button class="btn btn-primary" id="plan-modal-save">保存</button>
                </div>
            </div>
        </div>`;
        document.body.appendChild(modal);

        // 使用统一的模态框显示方式
        modal.addEventListener('click', (e) => { if (e.target === modal) PicAPI.UI.closeModal('planEditModal'); });
        modal.querySelector('#plan-modal-cancel').addEventListener('click', () => PicAPI.UI.closeModal('planEditModal'));
        modal.querySelector('#plan-modal-save').addEventListener('click', () => this.savePlan(planId || 0));
        PicAPI.UI.showModal('planEditModal');
    },

    async savePlan(planId) {
        const durationRaw = parseInt(document.getElementById('plan-duration').value);
        const body = {
            name: document.getElementById('plan-name').value,
            slug: document.getElementById('plan-slug').value,
            storage_limit: parseInt(document.getElementById('plan-storage').value) * 1048576,
            bandwidth_limit: parseInt(document.getElementById('plan-bandwidth').value) * 1048576,
            upload_limit: parseInt(document.getElementById('plan-upload').value),
            api_limit: parseInt(document.getElementById('plan-api').value),
            duration_days: isNaN(durationRaw) ? 0 : durationRaw,
        };
        try {
            let data;
            if (planId) {
                body.id = planId;
                data = await PicAPI.API.post('/api/admin/plans/update', body);
            } else {
                data = await PicAPI.API.post('/api/admin/plans/create', body);
            }
            if (!data.success) throw new Error(data.error || 'Unknown error');
            PicAPI.UI.closeModal('planEditModal');
            setTimeout(() => { const el = document.getElementById('planEditModal'); if (el) el.remove(); }, 300);
            PicAPI.UI.showToast('套餐已保存', 'success');
            this.loadPlans();
        } catch (e) {
            PicAPI.UI.showToast('保存失败: ' + e.message, 'error');
        }
    },

    async deletePlan(planId) {
        if (!confirm('确定删除此套餐？')) return;
        try {
            const data = await PicAPI.API.post('/api/admin/plans/delete', { id: planId });
            if (!data.success) throw new Error(data.error || 'Unknown error');
            PicAPI.UI.showToast('套餐已删除', 'success');
            this.loadPlans();
        } catch (e) {
            PicAPI.UI.showToast('删除失败: ' + e.message, 'error');
        }
    },

    // ========== Redeem Codes ==========
    async generateCodes() {
        const planId = document.getElementById('redeem-plan-select')?.value;
        const count = parseInt(document.getElementById('redeem-count')?.value) || 10;
        const expireDays = parseInt(document.getElementById('redeem-expire-days')?.value) || 0;
        if (!planId) { PicAPI.UI.showToast('请选择套餐', 'error'); return; }

        // Convert expire_days to expires_at
        let expiresAt = null;
        if (expireDays > 0) {
            const d = new Date();
            d.setDate(d.getDate() + expireDays);
            expiresAt = d.toISOString().slice(0, 19).replace('T', ' ');
        }

        try {
            const data = await PicAPI.API.post('/api/admin/redeem/generate', {
                plan_id: parseInt(planId), count, expires_at: expiresAt
            });
            if (!data.success) throw new Error(data.error || 'Unknown error');

            const area = document.getElementById('generated-codes-area');
            const textarea = document.getElementById('generated-codes-text');
            if (area && textarea) {
                textarea.value = (data.codes || []).join('\n');
                area.style.display = 'block';
            }
            PicAPI.UI.showToast('已生成 ' + (data.codes || []).length + ' 个卡密', 'success');
            this.loadCodes();
            this.loadStats();
        } catch (e) {
            PicAPI.UI.showToast('生成失败: ' + e.message, 'error');
        }
    },

    copyCodes() {
        const textarea = document.getElementById('generated-codes-text');
        if (textarea && textarea.value) {
            PicAPI.Utils.copyToClipboard(textarea.value).then(() => {
                PicAPI.UI.showToast('已复制到剪贴板', 'success');
            });
        }
    },

    async loadCodes() {
        const status = document.getElementById('redeem-status-filter')?.value || '';
        const search = document.getElementById('redeem-search')?.value || '';
        try {
            const params = new URLSearchParams({ page: this.currentPage, limit: this.pageSize });
            if (status) params.set('status', status);
            if (search) params.set('search', search);
            const data = await PicAPI.API.get('/api/admin/redeem/list?' + params);
            if (!data.success) throw new Error(data.error || 'Unknown error');
            this.renderCodes(data.codes || []);
            this.renderCodesPagination(data.total || 0);
        } catch (e) {
            console.error('加载卡密失败:', e);
        }
    },

    renderCodes(codes) {
        const tbody = document.getElementById('redeem-codes-tbody');
        if (!tbody) return;
        this.clearSelection();
        if (!codes.length) {
            tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:20px;">暂无卡密</td></tr>';
            return;
        }
        const statusMap = { unused: '未使用', used: '已使用', disabled: '已禁用', expired: '已过期' };
        const statusColor = { unused: '#4CAF50', used: '#2196F3', disabled: '#f44336', expired: '#FF9800' };
        tbody.innerHTML = codes.map(c => `<tr>
            <td><input type="checkbox" class="redeem-row-check" data-id="${c.id}" value="${c.id}"></td>
            <td><code style="font-size:11px;">${this.esc(c.code)}</code></td>
            <td>${this.esc(c.plan_name || '-')}</td>
            <td><span style="color:${statusColor[c.status] || '#666'};font-weight:600;">${statusMap[c.status] || c.status}</span></td>
            <td>${c.redeemed_by_name ? this.esc(c.redeemed_by_name) : '-'}</td>
            <td style="font-size:12px;">${c.created_at || '-'}</td>
            <td>${c.status === 'unused' ? '<button class="btn btn-sm btn-danger" data-code-disable="' + c.id + '">禁用</button>' : ''}</td>
        </tr>`).join('');

        tbody.querySelectorAll('[data-code-disable]').forEach(btn => {
            btn.addEventListener('click', () => this.disableCode(parseInt(btn.dataset.codeDisable)));
        });
        tbody.querySelectorAll('.redeem-row-check').forEach(cb => {
            cb.addEventListener('change', () => this.onRowCheckChange(cb));
        });
    },

    renderCodesPagination(total) {
        const container = document.getElementById('redeem-codes-pagination');
        if (!container) return;
        const totalPages = Math.ceil(total / this.pageSize);
        if (totalPages <= 1) { container.innerHTML = ''; return; }
        container.innerHTML = '';
        for (let i = 1; i <= Math.min(totalPages, 10); i++) {
            const btn = document.createElement('button');
            btn.className = 'btn btn-sm' + (i === this.currentPage ? ' btn-primary' : '');
            btn.textContent = i;
            btn.addEventListener('click', () => this.goPage(i));
            container.appendChild(btn);
            container.appendChild(document.createTextNode(' '));
        }
    },

    goPage(page) {
        this.currentPage = page;
        this.loadCodes();
    },

    async disableCode(id) {
        if (!confirm('确定禁用此卡密？')) return;
        try {
            const data = await PicAPI.API.post('/api/admin/redeem/disable', { id });
            if (!data.success) throw new Error(data.error || 'Unknown error');
            PicAPI.UI.showToast('卡密已禁用', 'success');
            this.loadCodes();
            this.loadStats();
        } catch (e) {
            PicAPI.UI.showToast('禁用失败: ' + e.message, 'error');
        }
    },

    // ========== Redeem Stats ==========
    async loadStats() {
        try {
            const data = await PicAPI.API.get('/api/admin/redeem/stats');
            if (!data.success) throw new Error(data.error || 'Unknown error');
            const s = data.stats || {};
            const setEl = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
            setEl('stat-codes-total', s.total || 0);
            setEl('stat-codes-unused', s.unused || 0);
            setEl('stat-codes-used', s.used || 0);
            setEl('stat-codes-expired', s.expired || 0);
            setEl('stat-codes-disabled', s.disabled || 0);
        } catch (e) {
            console.error('加载卡密统计失败:', e);
        }
    },

    // ========== Usage Stats (Admin) ==========
    async loadUsageStats() {
        try {
            const data = await PicAPI.API.get('/api/admin/usage/stats');
            if (!data.success) return;
            this.renderTopUsers(data.top_users || []);
            this.renderUsageChart(data.global_daily || []);
        } catch (e) {
            console.error('加载用量统计失败:', e);
        }
    },

    renderTopUsers(users) {
        const tbody = document.getElementById('usage-top-users-tbody');
        if (!tbody) return;
        if (!users.length) {
            tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;padding:16px;">暂无数据</td></tr>';
            return;
        }
        tbody.innerHTML = users.map((u, i) => `<tr>
            <td>${i + 1}</td>
            <td>${this.esc(u.username)}</td>
            <td>${u.total_uploads || 0}</td>
            <td>${PicAPI.Utils.formatBytes(u.total_bandwidth || 0)}</td>
            <td>${u.total_api_calls || 0}</td>
        </tr>`).join('');
    },

    renderUsageChart(dailyData) {
        const container = document.getElementById('usage-chart-container');
        if (!container || !dailyData.length) {
            if (container) container.innerHTML = '<div style="text-align:center;padding:20px;color:#888;">暂无用量数据</div>';
            return;
        }

        // Simple bar chart using CSS
        const maxBw = Math.max(...dailyData.map(d => parseInt(d.bandwidth_bytes) || 0), 1);
        const bars = dailyData.slice(-14).map(d => {
            const bw = parseInt(d.bandwidth_bytes) || 0;
            const pct = Math.max(2, Math.round(bw / maxBw * 100));
            const label = d.date ? d.date.substring(5) : '';
            return `<div style="display:flex;flex-direction:column;align-items:center;flex:1;min-width:0;">
                <div style="font-size:10px;color:#888;margin-bottom:2px;">${PicAPI.Utils.formatBytes(bw)}</div>
                <div style="width:100%;max-width:32px;background:#6750A4;border-radius:4px 4px 0 0;height:${pct}px;transition:height 0.3s;"></div>
                <div style="font-size:10px;color:#888;margin-top:4px;">${this.esc(label)}</div>
            </div>`;
        }).join('');

        container.innerHTML = `<div style="display:flex;align-items:flex-end;gap:4px;height:140px;padding:8px 0;">${bars}</div>`;
    },

    // ========== 批量操作 ==========
    toggleSelectAll(checked) {
        document.querySelectorAll('.redeem-row-check').forEach(cb => {
            cb.checked = checked;
            const id = parseInt(cb.dataset.id);
            if (checked) this.selectedIds.add(id); else this.selectedIds.delete(id);
        });
        this.updateBatchBar();
    },

    onRowCheckChange(cb) {
        const id = parseInt(cb.dataset.id);
        if (cb.checked) this.selectedIds.add(id); else this.selectedIds.delete(id);
        const allCbs = document.querySelectorAll('.redeem-row-check');
        const selectAll = document.getElementById('redeem-select-all');
        if (selectAll) selectAll.checked = allCbs.length > 0 && this.selectedIds.size >= allCbs.length;
        this.updateBatchBar();
    },

    updateBatchBar() {
        const bar = document.getElementById('redeem-batch-bar');
        const countEl = document.getElementById('redeem-selected-count');
        if (!bar) return;
        if (this.selectedIds.size > 0) {
            bar.style.display = 'block';
            if (countEl) countEl.textContent = this.selectedIds.size;
        } else {
            bar.style.display = 'none';
        }
    },

    clearSelection() {
        this.selectedIds.clear();
        document.querySelectorAll('.redeem-row-check').forEach(cb => cb.checked = false);
        const selectAll = document.getElementById('redeem-select-all');
        if (selectAll) selectAll.checked = false;
        this.updateBatchBar();
    },

    async batchAction(action) {
        const count = this.selectedIds.size;
        if (count === 0) { PicAPI.UI.showToast('请先选择卡密', 'error'); return; }
        const actionLabel = action === 'disable' ? '禁用' : '删除';
        if (!confirm(`确定批量${actionLabel} ${count} 个卡密？${action === 'delete' ? '\n注意：只能删除未使用和已禁用的卡密，已使用的不会被删除。' : ''}`)) return;
        try {
            const data = await PicAPI.API.post('/api/admin/redeem/batch', {
                ids: Array.from(this.selectedIds), action
            });
            if (!data.success) throw new Error(data.error || 'Unknown error');
            PicAPI.UI.showToast(`已${actionLabel} ${data.affected} 个卡密`, 'success');
            this.clearSelection();
            this.loadCodes();
            this.loadStats();
        } catch (e) {
            PicAPI.UI.showToast(`批量${actionLabel}失败: ` + e.message, 'error');
        }
    },

    esc(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
};
