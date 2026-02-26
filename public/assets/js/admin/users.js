/**
 * PicAPI Admin - 用户/分类管理模块
 */

'use strict';

PicAPI.UserManager = {
    currentPage: 1,
    users: [],
    apiItems: [],
    apiPreviewObserver: null,

    /**
     * 加载用户列表
     */
    async loadUsers(page = 1) {
        this.currentPage = page;

        // Show skeleton loading
        const tbody = document.querySelector('#users-table tbody');
        if (tbody) {
            tbody.innerHTML = '<tr><td colspan="8" style="text-align:center;padding:40px;"><div class="skeleton" style="width:200px;height:16px;margin:0 auto;border-radius:var(--radius-sm);"></div></td></tr>';
        }

        try {
            const searchEl = document.getElementById('user-search');
            const search = searchEl?.value || '';

            const res = await fetch('/api/admin/users?page=' + page + '&limit=10&search=' + encodeURIComponent(search));
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            const data = await res.json();

            this.users = (data.users || []).filter(u => u.role !== 'admin');
            this.renderUsers(this.users, data.page, data.pages);
            this.renderApiOverview(this.users);
            this.updateUserFilters(this.users);

        } catch (error) {
            console.error('加载用户失败:', error);
            PicAPI.UI.showToast('加载用户失败', 'error');
        }
    },

    /**
     * 渲染用户表格（7列：ID、分类名称、账号状态、自适应、安全模式、创建时间、操作）
     */
    renderUsers(users, currentPage, totalPages) {
        const tbody = document.querySelector('#users-table tbody');
        if (!tbody) return;

        tbody.innerHTML = users.map(u => {
            const canDelete = u.id !== PicAPI.State.currentUserId;
            const uid = parseInt(u.id, 10);
            const username = this.escapeHtml(u.username);

            // Password display for first-login accounts
            let passwordDisplay = '';
            if (u.first_login_reset_required === 1 && u.temp_password) {
                passwordDisplay = ' <span style="color:#d32f2f;font-weight:bold;font-size:12px;margin-left:8px;background:#ffebee;padding:2px 6px;border-radius:4px;">密码：' + this.escapeHtml(u.temp_password) + '</span>';
            }

            // Account status badge (clickable to toggle)
            const accountBadge = u.is_account
                ? '<span class="badge-account badge-toggle" data-id="' + uid + '" data-current="account" title="点击切换为分类" style="cursor:pointer;">账号</span>'
                : '<span class="badge-category-only badge-toggle" data-id="' + uid + '" data-current="category" title="点击切换为账号" style="cursor:pointer;">分类</span>';

            // Plan badge
            const planBadge = u.plan_name
                ? '<span style="font-size:11px;background:#E8F5E9;color:#2E7D32;padding:1px 6px;border-radius:4px;" title="' + (u.plan_expires ? '到期: ' + u.plan_expires : '永久') + '">' + this.escapeHtml(u.plan_name) + '</span>'
                : (u.role !== 'admin' && u.is_account ? '<span style="font-size:11px;color:#999;">无套餐</span>' : '');

            // User status badge
            const status = u.status || 'active';
            const statusBadge = status === 'suspended'
                ? '<span style="color:#d32f2f;font-size:11px;background:#ffebee;padding:1px 6px;border-radius:4px;">已禁用</span>'
                : '';

            // Adaptive toggle
            const adaptiveChecked = u.adaptive_enabled === 1 ? ' checked' : '';
            const adaptiveToggle = '<label class="toggle-switch">' +
                '<input type="checkbox" data-toggle="adaptive" data-user-id="' + uid + '"' + adaptiveChecked + '>' +
                '<span class="toggle-slider"></span></label>';

            // Secure mode toggle
            const secureChecked = u.secure_mode === 1 ? ' checked' : '';
            const secureToggle = '<label class="toggle-switch">' +
                '<input type="checkbox" data-toggle="secure-mode" data-user-id="' + uid + '"' + secureChecked + '>' +
                '<span class="toggle-slider"></span></label>';

            // Show in home toggle
            const showHomeChecked = (u.show_in_home === 1 || u.show_in_home === undefined) ? ' checked' : '';
            const showHomeToggle = '<label class="toggle-switch">' +
                '<input type="checkbox" data-toggle="show-in-home" data-user-id="' + uid + '"' + showHomeChecked + '>' +
                '<span class="toggle-slider"></span></label>';

            // Action buttons (simplified styles)
            let actions = '<button class="btn btn-sm btn-rename" data-id="' + uid + '" data-username="' + username + '">重命名</button>';
            if (u.is_account) {
                actions += '<button class="btn btn-sm btn-reset" data-id="' + uid + '">重置密码</button>';
            }
            if (canDelete) {
                if (u.is_account) {
                    actions += '<button class="btn btn-sm btn-secondary" data-id="' + uid + '" data-action="assign-plan">套餐</button>';
                }
                if (status === 'suspended') {
                    actions += '<button class="btn btn-sm btn-secondary" data-id="' + uid + '" data-action="activate">启用</button>';
                } else {
                    actions += '<button class="btn btn-sm btn-secondary" data-id="' + uid + '" data-action="suspend">禁用</button>';
                }
                actions += '<button class="btn btn-sm btn-danger btn-delete" data-id="' + uid + '">删除</button>';
                if (u.is_account) {
                    actions += '<button class="btn btn-sm btn-secondary" data-id="' + uid + '" data-action="impersonate">模拟</button>';
                }
            } else {
                actions += '<span style="color:var(--md-primary);font-size:12px;">当前账号</span>';
            }

            const checkboxCell = canDelete
                ? '<td><input type="checkbox" class="batch-checkbox" data-user-id="' + uid + '" onchange="PicAPI.UserManager.updateBatchToolbar()"></td>'
                : '<td></td>';

            return '<tr>' +
                checkboxCell +
                '<td>' + uid + '</td>' +
                '<td><a href="javascript:void(0)" class="category-link" data-id="' + uid + '" data-username="' + username + '" style="color:var(--md-primary);text-decoration:none;cursor:pointer;">' + username + '</a>' + statusBadge + passwordDisplay + '</td>' +
                '<td>' + accountBadge + '</td>' +
                '<td>' + planBadge + '</td>' +
                '<td>' + adaptiveToggle + '</td>' +
                '<td>' + secureToggle + '</td>' +
                '<td>' + showHomeToggle + '</td>' +
                '<td class="mobile-hide">' + (u.created_at || '-') + '</td>' +
                '<td><div style="display:flex;gap:6px;flex-wrap:wrap;">' + actions + '</div></td>' +
                '</tr>';
        }).join('');

        // Reset batch selection
        const selectAll = document.getElementById('batch-select-all');
        if (selectAll) selectAll.checked = false;
        this.updateBatchToolbar();

        // Bind events via delegation
        this._bindTableEvents(tbody);

        // Render pagination
        const pagination = document.getElementById('users-pagination');
        if (pagination && totalPages > 1) {
            let html = '';
            for (let i = 1; i <= totalPages; i++) {
                html += '<button class="page-item ' + (i === currentPage ? 'active' : '') + '" data-page="' + i + '">' + i + '</button>';
            }
            pagination.innerHTML = html;
            this._bindPaginationEvents(pagination);
        } else if (pagination) {
            pagination.innerHTML = '';
        }
    },

    /**
     * Bind table events (toggles and buttons)
     * @private
     */
    _bindTableEvents(tbody) {
        if (!tbody || tbody.dataset.eventsBound) return;
        
        tbody.addEventListener('change', (e) => {
            const input = e.target;
            if (!input || input.tagName !== 'INPUT' || input.type !== 'checkbox') return;

            const toggleType = input.dataset.toggle;
            const userId = parseInt(input.dataset.userId, 10);
            if (!toggleType || isNaN(userId)) return;

            if (toggleType === 'adaptive') {
                this.toggleAdaptive(userId, input.checked);
            } else if (toggleType === 'secure-mode') {
                this.toggleSecureMode(userId, input.checked);
            } else if (toggleType === 'show-in-home') {
                this.toggleShowInHome(userId, input.checked);
            }
        });

        tbody.addEventListener('click', (e) => {
            const btn = e.target.closest('.btn');
            const link = e.target.closest('a.category-link');
            const badge = e.target.closest('.badge-toggle');

            if (badge) {
                const uid = parseInt(badge.dataset.id, 10);
                const current = badge.dataset.current;
                if (!isNaN(uid)) {
                    this.toggleIsAccount(uid, current === 'category');
                }
            } else if (btn) {
                const uid = parseInt(btn.dataset.id, 10);
                if (isNaN(uid)) return;

                if (btn.classList.contains('btn-rename')) {
                    this.openEditModal(uid, btn.dataset.username);
                } else if (btn.classList.contains('btn-reset')) {
                    this.resetUserPassword(uid);
                } else if (btn.classList.contains('btn-delete')) {
                    this.deleteUser(uid);
                } else if (btn.dataset.action === 'assign-plan') {
                    this.showAssignPlanModal(uid);
                } else if (btn.dataset.action === 'impersonate') {
                    this.impersonateUser(uid);
                } else if (btn.dataset.action === 'suspend') {
                    this.toggleUserStatus(uid, 'suspended');
                } else if (btn.dataset.action === 'activate') {
                    this.toggleUserStatus(uid, 'active');
                }
            } else if (link) {
                const uid = parseInt(link.dataset.id, 10);
                if (!isNaN(uid) && PicAPI.CategoryManager) {
                    PicAPI.CategoryManager.load(uid, link.dataset.username);
                }
            }
        });
        
        tbody.dataset.eventsBound = 'true';
    },

    _bindPaginationEvents(pagination) {
        if (!pagination || pagination.dataset.eventsBound) return;
        pagination.addEventListener('click', (e) => {
            const btn = e.target.closest('.page-item');
            if (btn) {
                const page = parseInt(btn.dataset.page, 10);
                if (!isNaN(page)) this.loadUsers(page);
            }
        });
        pagination.dataset.eventsBound = 'true';
    },

    /**
     * Toggle adaptive mode for a user
     */
    async toggleAdaptive(userId, enabled) {
        if (!userId || isNaN(userId)) {
            console.error('toggleAdaptive: invalid userId');
            return;
        }

        const checkbox = document.querySelector('input[data-toggle="adaptive"][data-user-id="' + userId + '"]');
        if (checkbox) checkbox.disabled = true;

        try {
            const res = await fetch('/api/admin/users/adaptive', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ id: userId, adaptive_enabled: enabled ? 1 : 0 })
            });

            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }

            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('自适应模式已更新', 'success');
                this.loadUsers(this.currentPage);
            } else {
                PicAPI.UI.showToast(data.error || '更新失败', 'error');
                this._revertToggle('adaptive', userId, !enabled);
                if (checkbox) checkbox.disabled = false;
            }
        } catch (error) {
            console.error('toggleAdaptive failed:', error);
            PicAPI.UI.showToast('网络错误', 'error');
            this._revertToggle('adaptive', userId, !enabled);
            if (checkbox) checkbox.disabled = false;
        }
    },

    /**
     * Toggle secure mode for a user
     */
    async toggleSecureMode(userId, enabled) {
        if (!userId || isNaN(userId)) {
            console.error('toggleSecureMode: invalid userId');
            return;
        }

        const checkbox = document.querySelector('input[data-toggle="secure-mode"][data-user-id="' + userId + '"]');
        if (checkbox) checkbox.disabled = true;

        try {
            const res = await fetch('/api/admin/users/secure-mode', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ id: userId, secure_mode: enabled ? 1 : 0 })
            });

            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }

            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('安全模式已更新', 'success');
                this.loadUsers(this.currentPage);
            } else {
                PicAPI.UI.showToast(data.error || '更新失败', 'error');
                this._revertToggle('secure-mode', userId, !enabled);
                if (checkbox) checkbox.disabled = false;
            }
        } catch (error) {
            console.error('toggleSecureMode failed:', error);
            PicAPI.UI.showToast('网络错误', 'error');
            this._revertToggle('secure-mode', userId, !enabled);
            if (checkbox) checkbox.disabled = false;
        }
    },

    /**
     * Revert a toggle checkbox to previous state on failure
     * @private
     */
    _revertToggle(toggleType, userId, revertValue) {
        const checkbox = document.querySelector(
            'input[data-toggle="' + toggleType + '"][data-user-id="' + userId + '"]'
        );
        if (checkbox) {
            checkbox.checked = revertValue;
        }
    },

    /**
     * 切换分类的账号/分类模式
     * 切换为分类模式时后端会删除密码
     * 切换为账号模式时后端会生成随机密码
     */
    async toggleIsAccount(userId, setAsAccount) {
        const label = setAsAccount ? '账号模式' : '分类模式';
        const hint = setAsAccount ? '将生成随机密码' : '将清除登录密码';
        if (!confirm('确定切换为「' + label + '」？\n' + hint)) return;

        try {
            const res = await fetch('/api/admin/users/toggle-account', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ id: userId, is_account: setAsAccount })
            });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            if (data.success) {
                let msg = '已切换为' + label;
                if (data.generated_password) {
                    msg += '，新密码：' + data.generated_password;
                }
                PicAPI.UI.showToast(msg, 'success');
                this.loadUsers(this.currentPage);
            } else {
                PicAPI.UI.showToast(data.error || '切换失败', 'error');
            }
        } catch (error) {
            console.error('toggleIsAccount failed:', error);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    /**
     * 切换是否在主页展示
     */
    async toggleShowInHome(userId, enabled) {
        if (!userId || isNaN(userId)) return;

        const checkbox = document.querySelector('input[data-toggle="show-in-home"][data-user-id="' + userId + '"]');
        if (checkbox) checkbox.disabled = true;

        try {
            const res = await fetch('/api/admin/users/show-in-home', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ id: userId, show_in_home: enabled ? 1 : 0 })
            });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast(enabled ? '已设为主页展示' : '已从主页隐藏', 'success');
            } else {
                PicAPI.UI.showToast(data.error || '更新失败', 'error');
                this._revertToggle('show-in-home', userId, !enabled);
            }
        } catch (error) {
            console.error('toggleShowInHome failed:', error);
            PicAPI.UI.showToast('网络错误', 'error');
            this._revertToggle('show-in-home', userId, !enabled);
        } finally {
            if (checkbox) checkbox.disabled = false;
        }
    },

    /**
     * 显示分配套餐模态框
     */
    async showAssignPlanModal(userId) {
        try {
            const data = await PicAPI.API.get('/api/admin/plans');
            const plans = (data.plans || []).filter(p => p.is_active);
            if (!plans.length) {
                PicAPI.UI.showToast('暂无可用套餐，请先在配额管理中创建', 'error');
                return;
            }
            const old = document.getElementById('assignPlanModal');
            if (old) old.remove();

            const options = plans.map(p =>
                '<option value="' + p.id + '" data-days="' + (p.duration_days || 0) + '">' +
                this.escapeHtml(p.name) + ' (' + (p.duration_days ? p.duration_days + '天' : '永久') + ')' +
                '</option>'
            ).join('');

            const modal = document.createElement('div');
            modal.className = 'modal active';
            modal.id = 'assignPlanModal';
            modal.style.cssText = 'display:flex;z-index:9999;';
            modal.innerHTML = '<div class="modal-content" style="max-width:380px;">' +
                '<h3>分配套餐</h3>' +
                '<div style="margin-top:16px;display:grid;gap:12px;">' +
                '<div><label style="font-size:12px;">选择套餐</label>' +
                '<select id="assign-plan-select" class="md-input">' + options + '</select></div>' +
                '<div><label style="font-size:12px;">有效天数（0=使用套餐默认，留空=永久）</label>' +
                '<input type="number" id="assign-plan-days" class="md-input" placeholder="使用套餐默认" min="0"></div>' +
                '<div style="display:flex;gap:8px;justify-content:flex-end;">' +
                '<button class="btn" id="assign-plan-cancel">取消</button>' +
                '<button class="btn btn-primary" id="assign-plan-confirm">确认分配</button>' +
                '</div></div></div>';
            document.body.appendChild(modal);

            modal.addEventListener('click', (e) => { if (e.target === modal) modal.remove(); });
            modal.querySelector('#assign-plan-cancel').addEventListener('click', () => modal.remove());
            modal.querySelector('#assign-plan-confirm').addEventListener('click', () => this.assignPlan(userId, modal));
        } catch (e) {
            PicAPI.UI.showToast('加载套餐列表失败', 'error');
        }
    },

    /**
     * 提交分配套餐
     */
    async assignPlan(userId, modal) {
        const planId = parseInt(document.getElementById('assign-plan-select')?.value);
        const daysInput = document.getElementById('assign-plan-days')?.value;
        const days = daysInput !== '' ? parseInt(daysInput) : 0;
        if (!planId) { PicAPI.UI.showToast('请选择套餐', 'error'); return; }
        try {
            const data = await PicAPI.API.post('/api/admin/plans/assign', {
                user_id: userId, plan_id: planId, duration_days: days
            });
            if (!data.success) throw new Error(data.error || '分配失败');
            if (modal) modal.remove();
            PicAPI.UI.showToast('套餐已分配', 'success');
            this.loadUsers(this.currentPage);
        } catch (e) {
            PicAPI.UI.showToast('分配失败: ' + e.message, 'error');
        }
    },

    /**
     * Reset user password
     */
    async resetUserPassword(userId) {
        if (!userId || isNaN(userId)) {
            console.error('resetUserPassword: invalid userId');
            return;
        }

        if (!confirm('确定要重置该分类的密码吗？')) return;

        try {
            const res = await fetch('/api/admin/users/reset-password', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ id: userId })
            });

            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }

            const data = await res.json();
            if (data.success) {
                const msg = data.new_password
                    ? '密码已重置，新密码：' + data.new_password
                    : '密码重置成功';
                PicAPI.UI.showToast(msg, 'success');
                this.loadUsers(this.currentPage);
            } else {
                PicAPI.UI.showToast(data.error || '重置失败', 'error');
            }
        } catch (error) {
            console.error('resetUserPassword failed:', error);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    /**
     * 渲染API概览（带搜索/筛选）
     */
    renderApiOverview(users, forceRefresh) {
        const grid = document.getElementById('api-grid');
        if (!grid) return;
        const items = this.buildApiItems(users);
        this.apiItems = items;
        this._renderFilteredApiGrid(forceRefresh);
    },

    /**
     * Apply search and type filter to API overview
     */
    applyApiFilter() {
        this._renderFilteredApiGrid(false);
    },

    /**
     * Force refresh all API preview images
     */
    refreshApiOverview() {
        this._renderFilteredApiGrid(true);
    },

    /**
     * Internal: render filtered API grid
     */
    _renderFilteredApiGrid(forceRefresh) {
        const grid = document.getElementById('api-grid');
        if (!grid) return;

        const searchEl = document.getElementById('api-search');
        const typeEl = document.getElementById('api-type-filter');
        const keyword = (searchEl?.value || '').trim().toLowerCase();
        const typeFilter = (typeEl?.value || 'all').toLowerCase();

        let filtered = this.apiItems || [];

        if (keyword) {
            filtered = filtered.filter(item =>
                (item.username || '').toLowerCase().indexOf(keyword) !== -1
            );
        }

        if (typeFilter !== 'all') {
            filtered = filtered.filter(item => item.type === typeFilter);
        }

        if (filtered.length === 0) {
            grid.innerHTML = '<div class="empty-state"><svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg><p>无匹配结果</p></div>';
            return;
        }

        const stamp = forceRefresh ? Date.now() : null;
        grid.innerHTML = filtered.map(item => {
            if (stamp) {
                item.previewUrl = '/imgadmin/preview/' + item.encodedUsername + '/' + item.type + '?t=' + stamp;
            }
            return this.renderApiCard(item);
        }).join('');

        this._bindApiGridEvents(grid);
        this.initApiPreviewLazyLoad();
    },

    _bindApiGridEvents(grid) {
        if (!grid || grid.dataset.eventsBound) return;
        
        grid.addEventListener('click', (e) => {
            const target = e.target;
            const btn = target.closest('.btn');
            const img = target.closest('.api-preview-img');
            
            if (btn) {
                if (btn.classList.contains('btn-copy')) {
                    this.copyApiUrl(btn.dataset.path);
                } else if (btn.classList.contains('btn-open')) {
                    this.openApiEndpoint(btn.dataset.path);
                }
            } else if (img) {
                this.refreshApiPreview(img, img.dataset.username, img.dataset.type);
            }
        });
        
        grid.dataset.eventsBound = 'true';
    },

    buildApiItems(users) {
        const list = Array.isArray(users) ? users : [];
        const types = ['pc', 'mobile'];
        const stamp = Date.now();
        const items = [];
        list.forEach(u => {
            const username = u?.username || '';
            const encodedUsername = encodeURIComponent(username);
            types.forEach(type => {
                const path = '/' + encodedUsername + '/' + type;
                const title = '随机图片 · ' + username + ' · ' + type.toUpperCase();
                items.push({
                    username,
                    encodedUsername,
                    type,
                    path,
                    title,
                    titleEncoded: encodeURIComponent(title),
                    previewUrl: '/imgadmin/preview/' + encodedUsername + '/' + type + '?t=' + stamp
                });
            });
        });
        return items;
    },

    renderApiCard(item) {
        return '<div class="api-card">' +
            '<div class="api-preview">' +
            '<img data-src="' + item.previewUrl + '" ' +
            'src="data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=" ' +
            'loading="lazy" decoding="async" ' +
            'class="api-preview-img" ' +
            'data-username="' + item.encodedUsername + '" ' +
            'data-type="' + item.type + '" ' +
            'title="点击刷新" style="cursor:pointer;">' +
            '</div>' +
            '<div class="api-info">' +
            '<div class="api-title">' + this.escapeHtml(item.title) + '</div>' +
            '<div class="api-code">GET ' + item.path + '</div>' +
            '<div class="api-actions">' +
            '<button class="btn btn-sm btn-copy" data-path="' + item.path + '">复制完整</button>' +
            '<button class="btn btn-sm btn-open" data-path="' + item.path + '">打开</button>' +
            '</div></div></div>';
    },

    initApiPreviewLazyLoad() {
        const grid = document.getElementById('api-grid');
        if (!grid) return;
        const imgs = Array.from(grid.querySelectorAll('img[data-src]'));
        if (imgs.length === 0) return;
        if (!('IntersectionObserver' in window)) {
            imgs.forEach(img => this.loadApiPreviewImage(img));
            return;
        }
        if (this.apiPreviewObserver) {
            this.apiPreviewObserver.disconnect();
        }
        this.apiPreviewObserver = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    const img = entry.target;
                    this.loadApiPreviewImage(img);
                    this.apiPreviewObserver.unobserve(img);
                }
            });
        }, { root: grid, rootMargin: '200px 0px' });
        imgs.forEach(img => this.apiPreviewObserver.observe(img));
    },

    loadApiPreviewImage(img) {
        const src = img.getAttribute('data-src');
        if (!src) return;
        const preview = img.closest('.api-preview');
        if (preview) preview.classList.remove('loaded');
        img.onload = () => {
            if (preview) preview.classList.add('loaded');
        };
        img.src = src;
        img.removeAttribute('data-src');
    },

    refreshApiPreview(img, username, type) {
        if (!img) return;
        const src = '/imgadmin/preview/' + username + '/' + type + '?t=' + Date.now();
        const preview = img.closest('.api-preview');
        if (preview) preview.classList.remove('loaded');
        img.onload = () => {
            if (preview) preview.classList.add('loaded');
        };
        img.src = src;
        img.removeAttribute('data-src');
    },

    async copyApiEndpoint(path) {
        if (!PicAPI.Utils?.copyToClipboard) return;
        const ok = await PicAPI.Utils.copyToClipboard(path);
        PicAPI.UI.showToast(ok ? '已复制接口' : '复制失败', ok ? 'success' : 'error');
    },

    async copyApiUrl(path) {
        if (!PicAPI.Utils?.copyToClipboard) return;
        const url = this.getApiUrl(path);
        const ok = await PicAPI.Utils.copyToClipboard(url);
        PicAPI.UI.showToast(ok ? '已复制链接' : '复制失败', ok ? 'success' : 'error');
    },

    async copyApiMarkdown(path, titleEncoded) {
        if (!PicAPI.Utils?.copyToClipboard) return;
        const title = decodeURIComponent(titleEncoded || '');
        const url = this.getApiUrl(path);
        const text = '![' + title + '](' + url + ')';
        const ok = await PicAPI.Utils.copyToClipboard(text);
        PicAPI.UI.showToast(ok ? '已复制Markdown' : '复制失败', ok ? 'success' : 'error');
    },

    async copyApiHtml(path, titleEncoded) {
        if (!PicAPI.Utils?.copyToClipboard) return;
        const title = decodeURIComponent(titleEncoded || '');
        const url = this.getApiUrl(path);
        const text = '<img src="' + url + '" alt="' + this.escapeHtml(title) + '">';
        const ok = await PicAPI.Utils.copyToClipboard(text);
        PicAPI.UI.showToast(ok ? '已复制HTML' : '复制失败', ok ? 'success' : 'error');
    },

    async copyApiCurl(path) {
        if (!PicAPI.Utils?.copyToClipboard) return;
        const url = this.getApiUrl(path);
        const text = 'curl -L "' + url + '"';
        const ok = await PicAPI.Utils.copyToClipboard(text);
        PicAPI.UI.showToast(ok ? '已复制CURL' : '复制失败', ok ? 'success' : 'error');
    },

    openApiEndpoint(path) {
        const url = this.getApiUrl(path);
        window.open(url, '_blank');
    },

    getApiUrl(path) {
        return window.location.origin + path;
    },

    /**
     * 更新用户筛选下拉框
     */
    updateUserFilters(users) {
        // 图片管理页面的用户筛选
        const imageUserFilter = document.getElementById('image-user-filter');
        if (imageUserFilter) {
            const savedUser = localStorage.getItem('imageUser');
            imageUserFilter.innerHTML = '<option value="">选择分类</option>' +
                users.map(u => '<option value="' + this.escapeHtml(u.username) + '"' + (u.username === savedUser ? ' selected' : '') + '>' + this.escapeHtml(u.username) + '</option>').join('');
        }

        // 上传模态框的用户选择
        const uploadUserId = document.getElementById('upload-user-id');
        if (uploadUserId) {
            uploadUserId.innerHTML = '<option value="">-- 请选择分类 --</option>' +
                users.map(u => '<option value="' + u.id + '">' + this.escapeHtml(u.username) + '</option>').join('');
        }
    },

    /**
     * 打开新增分类模态框
     */
    openCreateModal() {
        document.getElementById('new-username').value = '';
        PicAPI.UI.showModal('userModal');
    },

    /**
     * 创建分类
     */
    async createUser() {
        const username = document.getElementById('new-username')?.value.trim();
        const isAccount = document.getElementById('new-is-account')?.checked;
        const password = document.getElementById('new-password')?.value;

        if (!username) {
            PicAPI.UI.showToast('请输入分类名称', 'error');
            return;
        }

        try {
            const res = await fetch('/api/admin/users/create', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({
                    username,
                    is_account: isAccount,
                    password: password
                })
            });
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            const data = await res.json();

            if (data.success) {
                if (data.generated_password) {
                    alert('用户创建成功！\n随机生成的密码：' + data.generated_password + '\n请务必记录，因为首次登录需要使用它。');
                } else {
                    PicAPI.UI.showToast('分类创建成功', 'success');
                }
                PicAPI.UI.closeModal('userModal');
                this.loadUsers(1);

                // Reset form
                const nameEl = document.getElementById('new-username');
                if (nameEl) nameEl.value = '';
                const pwdEl = document.getElementById('new-password');
                if (pwdEl) pwdEl.value = '';
                const accEl = document.getElementById('new-is-account');
                if (accEl) accEl.checked = true;
            } else {
                PicAPI.UI.showToast(data.error || '创建失败', 'error');
            }
        } catch (error) {
            console.error('createUser failed:', error);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    /**
     * 打开编辑分类模态框
     */
    openEditModal(id, username) {
        document.getElementById('edit-user-id').value = id;
        document.getElementById('edit-username').value = username;
        PicAPI.UI.showModal('editUserModal');
    },

    /**
     * 保存编辑
     */
    async saveEdit() {
        const id = parseInt(document.getElementById('edit-user-id')?.value);
        const username = document.getElementById('edit-username')?.value.trim();

        if (!username) {
            PicAPI.UI.showToast('请输入分类名称', 'error');
            return;
        }

        try {
            const res = await fetch('/api/admin/users/update', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ id, username })
            });
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            const data = await res.json();

            if (data.success) {
                PicAPI.UI.showToast('分类重命名成功', 'success');
                PicAPI.UI.closeModal('editUserModal');
                this.loadUsers(this.currentPage);
            } else {
                PicAPI.UI.showToast(data.error || '更新失败', 'error');
            }
        } catch (error) {
            console.error('saveEdit failed:', error);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    /**
     * 删除分类
     */
    async deleteUser(id) {
        if (!confirm('确定要删除该分类吗？该操作不可恢复！')) return;

        try {
            const res = await fetch('/api/admin/users/delete', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ id })
            });
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            const data = await res.json();

            if (data.success) {
                PicAPI.UI.showToast('分类删除成功', 'success');
                this.loadUsers(1);
            } else {
                PicAPI.UI.showToast(data.error || '删除失败', 'error');
            }
        } catch (error) {
            console.error('deleteUser failed:', error);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    async impersonateUser(id) {
        if (!confirm('将在新标签页中以该用户身份打开仪表盘。继续？')) return;
        try {
            const res = await fetch('/api/admin/users/impersonate', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ user_id: id })
            });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            if (data.success) {
                // 在新标签页打开用户仪表盘，管理后台会自动恢复管理员身份
                window.open('/dashboard', '_blank');
                PicAPI.UI.showToast('已在新标签页打开用户仪表盘', 'success');
            } else {
                PicAPI.UI.showToast(data.error || '模拟登录失败', 'error');
            }
        } catch (error) {
            console.error('impersonateUser failed:', error);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    async toggleUserStatus(id, status) {
        const msg = status === 'suspended' ? '确定禁用该用户？其API密钥将自动失效。' : '确定启用该用户？';
        if (!confirm(msg)) return;
        try {
            const res = await fetch('/api/admin/users/status', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ id, status })
            });
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast(status === 'suspended' ? '已禁用' : '已启用', 'success');
                this.loadUsers(this.currentPage);
            } else {
                PicAPI.UI.showToast(data.error || '操作失败', 'error');
            }
        } catch (error) {
            console.error('toggleUserStatus failed:', error);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    async cleanupDeletedUsers() {
        try {
            PicAPI.UI.showToast('正在查询过期数据…', 'info');
            const previewRes = await fetch('/api/admin/users/cleanup-deleted/preview', {
                headers: { 'X-CSRF-Token': PicAPI.State?.csrfToken || '' }
            });
            if (!previewRes.ok) throw new Error('HTTP ' + previewRes.status);
            const preview = await previewRes.json();

            if (!preview.success) {
                PicAPI.UI.showToast(preview.error || '查询失败', 'error');
                return;
            }

            const count = preview.pending_count || 0;
            const images = preview.total_images || 0;

            if (count === 0) {
                PicAPI.UI.showToast('暂无过期数据需要清理', 'info');
                return;
            }

            let detail = '发现 ' + count + ' 条过期数据（已注销超30天），涉及 ' + images + ' 张图片：\n\n';
            (preview.users || []).forEach(u => {
                detail += '  • ' + u.username + '（' + u.image_count + ' 张图片）\n';
            });
            detail += '\n确定永久清理？此操作不可撤销。';

            if (!confirm(detail)) return;

            const res = await fetch('/api/admin/users/cleanup-deleted', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                }
            });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();

            if (data.success) {
                PicAPI.UI.showToast('清理完成：移除 ' + (data.users_cleaned || 0) + ' 条过期数据，释放 ' + (data.images_deleted || 0) + ' 张图片', 'success');
                this.loadUsers(1);
            } else {
                PicAPI.UI.showToast(data.error || '清理失败', 'error');
            }
        } catch (error) {
            console.error('cleanupDeletedUsers failed:', error);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    /**
     * 全选/取消全选
     */
    toggleSelectAll(el) {
        const checkboxes = document.querySelectorAll('.batch-checkbox');
        checkboxes.forEach(cb => { cb.checked = el.checked; });
        this.updateBatchToolbar();
    },

    /**
     * 更新批量操作工具栏
     */
    updateBatchToolbar() {
        const checked = document.querySelectorAll('.batch-checkbox:checked');
        const toolbar = document.getElementById('batch-toolbar');
        const countEl = document.getElementById('batch-count');
        if (toolbar) {
            toolbar.style.display = checked.length > 0 ? 'flex' : 'none';
        }
        if (countEl) {
            countEl.textContent = '已选 ' + checked.length + ' 项';
        }
    },

    /**
     * 批量操作
     */
    async batchAction(action) {
        const checked = document.querySelectorAll('.batch-checkbox:checked');
        const ids = [...checked].map(cb => parseInt(cb.dataset.userId, 10));
        if (!ids.length) { PicAPI.UI.showToast('请先选择用户', 'error'); return; }

        const labels = { suspend: '禁用', activate: '启用' };
        if (!confirm('确定要批量' + (labels[action] || action) + ' ' + ids.length + ' 个用户吗？')) return;

        try {
            const res = await fetch('/api/admin/users/batch', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ ids, action })
            });
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('批量操作成功，影响 ' + (data.affected || 0) + ' 个用户', 'success');
                this.loadUsers(this.currentPage);
            } else {
                PicAPI.UI.showToast(data.error || '操作失败', 'error');
            }
        } catch (error) {
            console.error('batchAction failed:', error);
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    /**
     * HTML转义
     */
    escapeHtml(str) {
        if (!str) return '';
        return str.replace(/[&<>"']/g, c => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        }[c]));
    }
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.UserManager = PicAPI.UserManager;
