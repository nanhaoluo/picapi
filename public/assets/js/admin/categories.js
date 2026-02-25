/**
 * PicAPI Admin - 子分类管理模块
 */
'use strict';

PicAPI.CategoryManager = {
    currentUserId: 0,
    currentUsername: '',

    /**
     * 加载指定用户的子分类列表
     */
    async load(userId, username) {
        this.currentUserId = userId;
        this.currentUsername = username;

        const panel = document.getElementById('category-panel');
        const title = document.getElementById('category-panel-title');
        const tbody = document.querySelector('#category-table tbody');
        if (!panel || !tbody) return;

        panel.style.display = '';
        if (title) title.textContent = '子分类 — ' + username;
        tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:20px;">加载中...</td></tr>';

        try {
            const res = await fetch('/api/admin/categories?user_id=' + userId);
            const data = await res.json();
            const cats = data.categories || [];
            this.render(cats, tbody);
        } catch (e) {
            console.error('加载子分类失败:', e);
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:20px;color:var(--md-error);">加载失败</td></tr>';
        }
    },

    render(cats, tbody) {
        if (cats.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:20px;color:var(--on-surface-variant);">暂无子分类</td></tr>';
            return;
        }
        const esc = PicAPI.UserManager ? PicAPI.UserManager.escapeHtml.bind(PicAPI.UserManager) : (s => s);
        tbody.innerHTML = cats.map(c => {
            const pub = parseInt(c.is_public) === 1
                ? '<span style="color:var(--md-primary);">公开</span>'
                : '<span style="color:var(--on-surface-variant);">私有</span>';
            return '<tr draggable="true" data-cat-id="' + c.id + '" style="cursor:grab;">' +
                '<td style="color:#aaa;">⠿</td>' +
                '<td>' + esc(c.name) + '</td>' +
                '<td><code>' + esc(c.slug) + '</code></td>' +
                '<td>' + pub + '</td>' +
                '<td>' + (c.image_count || 0) + '</td>' +
                '<td><div style="display:flex;gap:8px;">' +
                '<button class="btn btn-sm btn-edit-cat" data-id="' + c.id + '">编辑</button>' +
                '<button class="btn btn-sm btn-danger btn-delete-cat" data-id="' + c.id + '">删除</button>' +
                '</div></td></tr>';
        }).join('');

        this._bindEvents(tbody);
        this._initDragSort(tbody);
    },

    _bindEvents(tbody) {
        if (!tbody || tbody.dataset.eventsBound) return;
        
        tbody.addEventListener('click', (e) => {
            const btn = e.target.closest('.btn');
            if (btn) {
                const id = parseInt(btn.dataset.id, 10);
                if (isNaN(id)) return;
                
                if (btn.classList.contains('btn-edit-cat')) {
                    this.openEditModal(id);
                } else if (btn.classList.contains('btn-delete-cat')) {
                    this.remove(id);
                }
            }
        });
        
        tbody.dataset.eventsBound = 'true';
    },

    openCreateModal() {
        if (!this.currentUserId) {
            PicAPI.UI.showToast('请先选择一个分类用户', 'error');
            return;
        }
        document.getElementById('categoryModalTitle').textContent = '新增子分类';
        document.getElementById('cat-edit-id').value = '';
        document.getElementById('cat-user-id').value = this.currentUserId;
        document.getElementById('cat-name').value = '';
        document.getElementById('cat-slug').value = '';
        document.getElementById('cat-desc').value = '';
        document.getElementById('cat-public').checked = true;
        document.getElementById('cat-slug-group').style.display = '';
        PicAPI.UI.showModal('categoryModal');
    },

    async openEditModal(id) {
        try {
            const res = await fetch('/api/admin/categories?user_id=' + this.currentUserId);
            const data = await res.json();
            const cat = (data.categories || []).find(c => parseInt(c.id) === id);
            if (!cat) { PicAPI.UI.showToast('分类不存在', 'error'); return; }

            document.getElementById('categoryModalTitle').textContent = '编辑子分类';
            document.getElementById('cat-edit-id').value = cat.id;
            document.getElementById('cat-user-id').value = this.currentUserId;
            document.getElementById('cat-name').value = cat.name;
            document.getElementById('cat-slug').value = cat.slug;
            document.getElementById('cat-desc').value = cat.description || '';
            document.getElementById('cat-public').checked = parseInt(cat.is_public) === 1;
            document.getElementById('cat-slug-group').style.display = 'none';
            PicAPI.UI.showModal('categoryModal');
        } catch (e) {
            PicAPI.UI.showToast('加载失败', 'error');
        }
    },

    async save() {
        const editId = document.getElementById('cat-edit-id').value;
        const userId = parseInt(document.getElementById('cat-user-id').value);
        const name = document.getElementById('cat-name').value.trim();
        const slug = document.getElementById('cat-slug').value.trim();
        const desc = document.getElementById('cat-desc').value.trim();
        const isPublic = document.getElementById('cat-public').checked;

        if (!name) { PicAPI.UI.showToast('请输入名称', 'error'); return; }

        const isEdit = editId !== '';
        const url = isEdit ? '/api/admin/categories/update' : '/api/admin/categories/create';
        const body = isEdit
            ? { id: parseInt(editId), name, description: desc, is_public: isPublic }
            : { user_id: userId, name, slug, description: desc, is_public: isPublic };

        if (!isEdit && !slug) { PicAPI.UI.showToast('请输入 Slug', 'error'); return; }

        try {
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify(body)
            });
            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast(isEdit ? '更新成功' : '创建成功', 'success');
                PicAPI.UI.closeModal('categoryModal');
                this.load(this.currentUserId, this.currentUsername);
            } else {
                PicAPI.UI.showToast(data.error || '操作失败', 'error');
            }
        } catch (e) {
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    async remove(id) {
        if (!confirm('确定删除该子分类？')) return;
        try {
            const res = await fetch('/api/admin/categories/delete', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': PicAPI.State?.csrfToken || ''
                },
                body: JSON.stringify({ id })
            });
            const data = await res.json();
            if (data.success) {
                PicAPI.UI.showToast('删除成功', 'success');
                this.load(this.currentUserId, this.currentUsername);
            } else {
                PicAPI.UI.showToast(data.error || '删除失败', 'error');
            }
        } catch (e) {
            PicAPI.UI.showToast('网络错误', 'error');
        }
    },

    _initDragSort(tbody) {
        let dragRow = null;
        tbody.querySelectorAll('tr[draggable]').forEach(tr => {
            tr.addEventListener('dragstart', () => { dragRow = tr; tr.style.opacity = '0.4'; });
            tr.addEventListener('dragend', () => { tr.style.opacity = '1'; dragRow = null; });
            tr.addEventListener('dragover', e => e.preventDefault());
            tr.addEventListener('drop', e => {
                e.preventDefault();
                if (!dragRow || dragRow === tr) return;
                const rows = [...tbody.querySelectorAll('tr[draggable]')];
                const from = rows.indexOf(dragRow), to = rows.indexOf(tr);
                if (from < to) tr.after(dragRow); else tr.before(dragRow);
                this._saveSortOrder(tbody);
            });
        });
    },

    async _saveSortOrder(tbody) {
        const items = [...tbody.querySelectorAll('tr[data-cat-id]')].map((tr, i) => ({id: +tr.dataset.catId, sort_order: i}));
        try {
            await fetch('/api/admin/categories/sort', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': PicAPI.State?.csrfToken || '' },
                body: JSON.stringify({ items })
            });
        } catch (e) {}
    }
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.CategoryManager = PicAPI.CategoryManager;
