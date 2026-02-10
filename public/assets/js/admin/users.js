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
            tbody.innerHTML = '<tr><td colspan="4" style="text-align:center;padding:40px;"><div class="skeleton" style="width:200px;height:16px;margin:0 auto;border-radius:var(--radius-sm);"></div></td></tr>';
        }

        try {
            const searchEl = document.getElementById('user-search');
            const search = searchEl?.value || '';
            
            const res = await fetch(`/api/admin/users?page=${page}&limit=10&search=${encodeURIComponent(search)}`);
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
     * 渲染用户表格
     */
    renderUsers(users, currentPage, totalPages) {
        const tbody = document.querySelector('#users-table tbody');
        if (!tbody) return;
        
        tbody.innerHTML = users.map(u => {
            const canDelete = u.id !== PicAPI.State.currentUserId;
            
            let passwordDisplay = '';
            // 当没有第一次登陆并修改密码，则在分类列表的分类名称右侧增加密码显示“密码：xxx”
            if (u.first_login_reset_required == 1 && u.temp_password) {
                passwordDisplay = ` <span style="color:#d32f2f; font-weight:bold; font-size:12px; margin-left:8px; background:#ffebee; padding:2px 6px; border-radius:4px;">密码：${this.escapeHtml(u.temp_password)}</span>`;
            }

            return `
                <tr>
                    <td>${u.id}</td>
                    <td>${this.escapeHtml(u.username)}${passwordDisplay}</td>
                    <td class="mobile-hide">${u.created_at || '-'}</td>
                    <td>
                        <div style="display: flex; gap: 8px;">
                            <button class="btn btn-sm" onclick="PicAPI.UserManager.openEditModal(${u.id}, '${this.escapeHtml(u.username)}')">重命名</button>
                            ${canDelete ? `<button class="btn btn-sm btn-danger" onclick="PicAPI.UserManager.deleteUser(${u.id})">删除</button>` : '<span style="color: var(--md-primary); font-size: 12px;">当前账号</span>'}
                        </div>
                    </td>
                </tr>
            `;
        }).join('');
        
        // 渲染分页
        const pagination = document.getElementById('users-pagination');
        if (pagination && totalPages > 1) {
            let html = '';
            for (let i = 1; i <= totalPages; i++) {
                html += `<button class="page-item ${i === currentPage ? 'active' : ''}" onclick="PicAPI.UserManager.loadUsers(${i})">${i}</button>`;
            }
            pagination.innerHTML = html;
        } else if (pagination) {
            pagination.innerHTML = '';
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
                item.previewUrl = `/imgadmin/preview/${item.encodedUsername}/${item.type}?t=${stamp}`;
            }
            return this.renderApiCard(item);
        }).join('');

        this.initApiPreviewLazyLoad();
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
                const path = `/${encodedUsername}/${type}`;
                const title = `随机图片 · ${username} · ${type.toUpperCase()}`;
                items.push({
                    username,
                    encodedUsername,
                    type,
                    path,
                    title,
                    titleEncoded: encodeURIComponent(title),
                    previewUrl: `/imgadmin/preview/${encodedUsername}/${type}?t=${stamp}`
                });
            });
        });
        return items;
    },

    renderApiCard(item) {
        return `
            <div class="api-card">
                <div class="api-preview">
                    <img data-src="${item.previewUrl}" 
                         src="data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=" 
                         loading="lazy" decoding="async"
                         onclick="PicAPI.UserManager.refreshApiPreview(this, '${item.encodedUsername}', '${item.type}')"
                         title="点击刷新"
                         style="cursor: pointer;">
                </div>
                <div class="api-info">
                    <div class="api-title">${this.escapeHtml(item.title)}</div>
                    <div class="api-code">GET ${item.path}</div>
                    <div class="api-actions">
                        <button class="btn btn-sm" onclick="PicAPI.UserManager.copyApiEndpoint('${item.path}')">复制接口</button>
                        <button class="btn btn-sm" onclick="PicAPI.UserManager.copyApiUrl('${item.path}')">复制完整</button>
                        <button class="btn btn-sm" onclick="PicAPI.UserManager.copyApiMarkdown('${item.path}', '${item.titleEncoded}')">复制Markdown</button>
                        <button class="btn btn-sm" onclick="PicAPI.UserManager.copyApiHtml('${item.path}', '${item.titleEncoded}')">复制HTML</button>
                        <button class="btn btn-sm" onclick="PicAPI.UserManager.copyApiCurl('${item.path}')">复制CURL</button>
                        <button class="btn btn-sm" onclick="PicAPI.UserManager.openApiEndpoint('${item.path}')">打开</button>
                    </div>
                </div>
            </div>
        `;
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
        const src = `/imgadmin/preview/${username}/${type}?t=${Date.now()}`;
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
        const text = `![${title}](${url})`;
        const ok = await PicAPI.Utils.copyToClipboard(text);
        PicAPI.UI.showToast(ok ? '已复制Markdown' : '复制失败', ok ? 'success' : 'error');
    },

    async copyApiHtml(path, titleEncoded) {
        if (!PicAPI.Utils?.copyToClipboard) return;
        const title = decodeURIComponent(titleEncoded || '');
        const url = this.getApiUrl(path);
        const text = `<img src="${url}" alt="${this.escapeHtml(title)}">`;
        const ok = await PicAPI.Utils.copyToClipboard(text);
        PicAPI.UI.showToast(ok ? '已复制HTML' : '复制失败', ok ? 'success' : 'error');
    },

    async copyApiCurl(path) {
        if (!PicAPI.Utils?.copyToClipboard) return;
        const url = this.getApiUrl(path);
        const text = `curl -L "${url}"`;
        const ok = await PicAPI.Utils.copyToClipboard(text);
        PicAPI.UI.showToast(ok ? '已复制CURL' : '复制失败', ok ? 'success' : 'error');
    },

    openApiEndpoint(path) {
        const url = this.getApiUrl(path);
        window.open(url, '_blank');
    },

    getApiUrl(path) {
        return `${window.location.origin}${path}`;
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
                users.map(u => `<option value="${u.username}" ${u.username === savedUser ? 'selected' : ''}>${u.username}</option>`).join('');
        }
        
        // 上传模态框的用户选择
        const uploadUserId = document.getElementById('upload-user-id');
        if (uploadUserId) {
            uploadUserId.innerHTML = '<option value="">-- 请选择分类 --</option>' + 
                users.map(u => `<option value="${u.id}">${u.username}</option>`).join('');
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
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ 
                    username,
                    is_account: isAccount,
                    password: password
                })
            });
            const data = await res.json();
            
            if (data.success) {
                if (data.generated_password) {
                     alert(`用户创建成功！\n随机生成的密码：${data.generated_password}\n请务必记录，因为首次登录需要使用它。`);
                } else {
                     PicAPI.UI.showToast('分类创建成功', 'success');
                }
                PicAPI.UI.closeModal('userModal');
                this.loadUsers(1);
                
                // Reset form
                if(document.getElementById('new-username')) document.getElementById('new-username').value = '';
                if(document.getElementById('new-password')) document.getElementById('new-password').value = '';
                if(document.getElementById('new-is-account')) document.getElementById('new-is-account').checked = true;
            } else {
                PicAPI.UI.showToast(data.error || '创建失败', 'error');
            }
        } catch (error) {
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
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id, username })
            });
            const data = await res.json();
            
            if (data.success) {
                PicAPI.UI.showToast('分类重命名成功', 'success');
                PicAPI.UI.closeModal('editUserModal');
                this.loadUsers(this.currentPage);
            } else {
                PicAPI.UI.showToast(data.error || '更新失败', 'error');
            }
        } catch (error) {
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
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id })
            });
            const data = await res.json();
            
            if (data.success) {
                PicAPI.UI.showToast('分类删除成功', 'success');
                this.loadUsers(1);
            } else {
                PicAPI.UI.showToast(data.error || '删除失败', 'error');
            }
        } catch (error) {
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
