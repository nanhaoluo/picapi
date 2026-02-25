/**
 * PicAPI Admin - Event Handlers
 * Replaces inline event handlers to satisfy CSP requirements.
 */

'use strict';

PicAPI.Events = {
	init() {
		try {
			this.attachNavigationEvents();
			this.attachSidebarEvents();
			this.attachHeaderEvents();
			this.attachImageEvents();
			this.attachAccessControlEvents();
			this.attachStatsEvents();
			this.attachUserEvents();
			this.attachUploadEvents();
			this.attachModalEvents();

			// File input handler
			const fileInput = document.getElementById('file-input');
			if (fileInput) {
				fileInput.addEventListener('change', function(e) {
					if (e.target.files.length > 0 && PicAPI.Upload) {
						PicAPI.Upload.addFiles(e.target.files);
					}
				});
			}
		} catch (error) {
			console.error('事件初始化失败:', error);
		}
	},

	attachNavigationEvents() {
		// Navigation Items
		const navItems = document.querySelectorAll('.nav-item[data-view]');
		navItems.forEach(item => {
			item.addEventListener('click', () => {
				const view = item.getAttribute('data-view');
				if (view) PicAPI.ViewManager?.switchView(view);
			});
		});

		// Logout
		const logoutBtn = document.getElementById('logout-btn');
		if (logoutBtn) {
			logoutBtn.addEventListener('click', () => {
				location.href = '/imgadmin/logout';
			});
		}
	},

	attachSidebarEvents() {
		const overlay = document.getElementById('sidebar-overlay');
		if (overlay) {
			overlay.addEventListener('click', () => {
				PicAPI.ViewManager?.closeSidebarIfOpen();
			});
		}

		const toggleBtn = document.getElementById('sidebar-toggle-btn');
		if (toggleBtn) {
			toggleBtn.addEventListener('click', () => {
				PicAPI.ViewManager?.toggleSidebar();
			});
		}
	},

	attachHeaderEvents() {
		// Dashboard Refresh
		const refreshStatsBtn = document.getElementById('refresh-stats-btn');
		if (refreshStatsBtn) {
			refreshStatsBtn.addEventListener('click', () => {
				PicAPI.Stats?.load(true);
			});
		}

		// New Category
		const newCategoryBtn = document.getElementById('new-category-btn');
		if (newCategoryBtn) {
			newCategoryBtn.addEventListener('click', () => {
				PicAPI.UI?.showModal('userModal');
			});
		}
	},

	attachImageEvents() {
		// Upload Button
		const uploadBtn = document.getElementById('upload-modal-btn');
		if (uploadBtn) {
			uploadBtn.addEventListener('click', () => {
				PicAPI.UI?.showModal('uploadModal');
			});
		}

		// Filters
		['image-user-filter', 'image-type-filter', 'image-page-size'].forEach(id => {
			const el = document.getElementById(id);
			if (el) {
				el.addEventListener('change', () => {
					PicAPI.Images?.loadImages(1);
				});
			}
		});

		// Refresh
		const refreshBtn = document.getElementById('refresh-btn');
		if (refreshBtn) {
			refreshBtn.addEventListener('click', () => {
				PicAPI.Images?.refreshImages();
			});
		}

		// Toggles
		const viewModeBtn = document.getElementById('view-mode-btn');
		if (viewModeBtn) viewModeBtn.addEventListener('click', () => PicAPI.Images?.toggleViewMode());

		const trashBtn = document.getElementById('trash-btn');
		if (trashBtn) trashBtn.addEventListener('click', () => PicAPI.Images?.toggleTrashMode());

		const selectBtn = document.getElementById('select-btn');
		if (selectBtn) selectBtn.addEventListener('click', () => PicAPI.Images?.toggleSelectMode());

		// Actions
		const clearTrashBtn = document.getElementById('delete-all-trash-btn');
		if (clearTrashBtn) clearTrashBtn.addEventListener('click', () => PicAPI.Images?.clearTrash());

		const deleteSelectedBtn = document.getElementById('delete-selected-btn');
		if (deleteSelectedBtn) deleteSelectedBtn.addEventListener('click', () => PicAPI.Images?.batchDeleteSelected());
	},

	attachAccessControlEvents() {
		// Token Status Indicator
		const indicator = document.getElementById('token-status-indicator');
		if (indicator) {
			indicator.addEventListener('mouseenter', () => PicAPI.TokenDetail?.showPanel());
			indicator.addEventListener('mouseleave', () => PicAPI.TokenDetail?.hidePanel());
		}

		// Token Detail Panel
		const panel = document.getElementById('token-detail-panel');
		if (panel) {
			panel.addEventListener('mouseenter', () => PicAPI.TokenDetail?.showPanel());
			panel.addEventListener('mouseleave', () => PicAPI.TokenDetail?.hidePanel());
		}

		// Ban IP
		const banIpBtn = document.getElementById('ban-ip-btn');
		if (banIpBtn) {
			banIpBtn.addEventListener('click', () => PicAPI.Security?.showBanIPModal());
		}

		// Add Admin
		const addAdminBtn = document.getElementById('add-admin-btn');
		if (addAdminBtn) {
			addAdminBtn.addEventListener('click', () => PicAPI.UI?.showModal('adminUserModal'));
		}
	},

	attachStatsEvents() {
		const periodSelect = document.getElementById('stats-period');
		if (periodSelect) periodSelect.addEventListener('change', () => PicAPI.AccessStats?.loadStats());

		const categorySelect = document.getElementById('stats-category');
		if (categorySelect) categorySelect.addEventListener('change', () => PicAPI.AccessStats?.loadStats());

		const refreshStatsBtn = document.getElementById('refresh-access-stats-btn');
		if (refreshStatsBtn) refreshStatsBtn.addEventListener('click', () => PicAPI.AccessStats?.loadStats());

		const cleanupLogsBtn = document.getElementById('cleanup-logs-btn');
		if (cleanupLogsBtn) cleanupLogsBtn.addEventListener('click', () => PicAPI.AccessStats?.cleanupLogs());

		const queueCard = document.querySelector('.stat-card-clickable');
		if (queueCard) {
			queueCard.addEventListener('click', () => PicAPI.Queue?.openDetails());
		}

		// Migration Management
		const migRefresh = document.getElementById('migration-refresh-btn');
		if (migRefresh) migRefresh.addEventListener('click', () => PicAPI.MigrationManager?.loadStatus());

		const migRun = document.getElementById('migration-run-btn');
		if (migRun) migRun.addEventListener('click', () => PicAPI.MigrationManager?.runAll());

		const migRollback = document.getElementById('migration-rollback-btn');
		if (migRollback) migRollback.addEventListener('click', () => PicAPI.MigrationManager?.rollbackLast());
	},

	attachUserEvents() {
		// Cleanup deleted users
		const cleanupBtn = document.getElementById('cleanup-deleted-users-btn');
		if (cleanupBtn) cleanupBtn.addEventListener('click', () => PicAPI.UserManager?.cleanupDeletedUsers());

		// Batch actions
		const batchSuspend = document.getElementById('batch-suspend-btn');
		if (batchSuspend) batchSuspend.addEventListener('click', () => PicAPI.UserManager?.batchAction('suspend'));

		const batchActivate = document.getElementById('batch-activate-btn');
		if (batchActivate) batchActivate.addEventListener('click', () => PicAPI.UserManager?.batchAction('activate'));

		// Batch select all
		const batchSelectAll = document.getElementById('batch-select-all');
		if (batchSelectAll) batchSelectAll.addEventListener('change', (e) => PicAPI.UserManager?.toggleSelectAll(e.target));

		// API Preview
		const apiSearch = document.getElementById('api-search');
		if (apiSearch) apiSearch.addEventListener('input', () => PicAPI.UserManager?.applyApiFilter());

		const apiType = document.getElementById('api-type-filter');
		if (apiType) apiType.addEventListener('change', () => PicAPI.UserManager?.applyApiFilter());

		const refreshPreview = document.getElementById('refresh-api-preview-btn');
		if (refreshPreview) refreshPreview.addEventListener('click', () => PicAPI.UserManager?.refreshApiOverview());

		// User Search
		const userSearch = document.getElementById('user-search');
		if (userSearch) userSearch.addEventListener('keyup', () => PicAPI.UserManager?.loadUsers(1));

		// New Subcategory
		const newSubBtn = document.getElementById('new-subcategory-btn');
		if (newSubBtn) newSubBtn.addEventListener('click', () => PicAPI.CategoryManager?.openCreateModal());

		// Category Modal
		const catCancel = document.getElementById('category-modal-cancel');
		if (catCancel) catCancel.addEventListener('click', () => PicAPI.UI?.closeModal('categoryModal'));

		const catSave = document.getElementById('category-modal-save');
		if (catSave) catSave.addEventListener('click', () => PicAPI.CategoryManager?.save());
	},

	attachUploadEvents() {
		const miniIndicator = document.getElementById('upload-mini-indicator');
		if (miniIndicator) {
			miniIndicator.addEventListener('click', () => PicAPI.Upload?.restoreUpload());
		}

		const fab = document.getElementById('mainFab');
		if (fab) {
			fab.addEventListener('click', () => PicAPI.ViewManager?.handleFabClick());
		}
	},

	attachModalEvents() {
		// Modal-specific events are handled by PicAPI.Modals._bindEvents
	}
};

// Initialize events when DOM is ready
document.addEventListener('DOMContentLoaded', function() {
	PicAPI.Events.init();
});
