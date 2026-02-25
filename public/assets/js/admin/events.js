/**
 * PicAPI Admin - Event Handlers
 * Replaces inline event handlers to satisfy CSP requirements.
 */

'use strict';

PicAPI.Events = {
    init() {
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
    },

    attachNavigationEvents() {
        // Navigation Items
        const navItems = document.querySelectorAll('.nav-item[data-view]');
        navItems.forEach(item => {
            item.addEventListener('click', () => {
                const view = item.getAttribute('data-view');
                if (view && PicAPI.ViewManager) {
                    PicAPI.ViewManager.switchView(view);
                }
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
                if (PicAPI.ViewManager) PicAPI.ViewManager.closeSidebarIfOpen();
            });
        }

        const toggleBtn = document.getElementById('sidebar-toggle-btn');
        if (toggleBtn) {
            toggleBtn.addEventListener('click', () => {
                if (PicAPI.ViewManager) PicAPI.ViewManager.toggleSidebar();
            });
        }
    },

    attachHeaderEvents() {
        // Dashboard Refresh
        const refreshStatsBtn = document.getElementById('refresh-stats-btn');
        if (refreshStatsBtn) {
            refreshStatsBtn.addEventListener('click', () => {
                if (PicAPI.Stats) PicAPI.Stats.load(true);
            });
        }

        // New Category
        const newCategoryBtn = document.getElementById('new-category-btn');
        if (newCategoryBtn) {
            newCategoryBtn.addEventListener('click', () => {
                if (PicAPI.UI) PicAPI.UI.showModal('userModal');
            });
        }
    },

    attachImageEvents() {
        // Upload Button
        const uploadBtn = document.getElementById('upload-modal-btn');
        if (uploadBtn) {
            uploadBtn.addEventListener('click', () => {
                if (PicAPI.UI) PicAPI.UI.showModal('uploadModal');
            });
        }

        // Filters
        ['image-user-filter', 'image-type-filter', 'image-page-size'].forEach(id => {
            const el = document.getElementById(id);
            if (el) {
                el.addEventListener('change', () => {
                    if (PicAPI.Images) PicAPI.Images.loadImages(1);
                });
            }
        });

        // Refresh
        const refreshBtn = document.getElementById('refresh-btn');
        if (refreshBtn) {
            refreshBtn.addEventListener('click', () => {
                if (PicAPI.Images) PicAPI.Images.refreshImages();
            });
        }

        // Toggles
        const viewModeBtn = document.getElementById('view-mode-btn');
        if (viewModeBtn) viewModeBtn.addEventListener('click', () => PicAPI.Images && PicAPI.Images.toggleViewMode());

        const trashBtn = document.getElementById('trash-btn');
        if (trashBtn) trashBtn.addEventListener('click', () => PicAPI.Images && PicAPI.Images.toggleTrashMode());

        const selectBtn = document.getElementById('select-btn');
        if (selectBtn) selectBtn.addEventListener('click', () => PicAPI.Images && PicAPI.Images.toggleSelectMode());

        // Actions
        const clearTrashBtn = document.getElementById('delete-all-trash-btn');
        if (clearTrashBtn) clearTrashBtn.addEventListener('click', () => PicAPI.Images && PicAPI.Images.clearTrash());

        const deleteSelectedBtn = document.getElementById('delete-selected-btn');
        if (deleteSelectedBtn) deleteSelectedBtn.addEventListener('click', () => PicAPI.Images && PicAPI.Images.batchDeleteSelected());
    },

    attachAccessControlEvents() {
        // Token Status Indicator
        const indicator = document.getElementById('token-status-indicator');
        if (indicator) {
            indicator.addEventListener('mouseenter', () => PicAPI.TokenDetail && PicAPI.TokenDetail.showPanel());
            indicator.addEventListener('mouseleave', () => PicAPI.TokenDetail && PicAPI.TokenDetail.hidePanel());
        }

        // Token Detail Panel
        const panel = document.getElementById('token-detail-panel');
        if (panel) {
            panel.addEventListener('mouseenter', () => PicAPI.TokenDetail && PicAPI.TokenDetail.showPanel());
            panel.addEventListener('mouseleave', () => PicAPI.TokenDetail && PicAPI.TokenDetail.hidePanel());
        }

        // Ban IP
        const banIpBtn = document.getElementById('ban-ip-btn');
        if (banIpBtn) {
            banIpBtn.addEventListener('click', () => PicAPI.Security && PicAPI.Security.showBanIPModal());
        }

        // Add Admin
        const addAdminBtn = document.getElementById('add-admin-btn');
        if (addAdminBtn) {
            addAdminBtn.addEventListener('click', () => PicAPI.UI && PicAPI.UI.showModal('adminUserModal'));
        }
    },

    attachStatsEvents() {
        const periodSelect = document.getElementById('stats-period');
        if (periodSelect) periodSelect.addEventListener('change', () => PicAPI.AccessStats && PicAPI.AccessStats.loadStats());

        const categorySelect = document.getElementById('stats-category');
        if (categorySelect) categorySelect.addEventListener('change', () => PicAPI.AccessStats && PicAPI.AccessStats.loadStats());

        const refreshStatsBtn = document.getElementById('refresh-access-stats-btn');
        if (refreshStatsBtn) refreshStatsBtn.addEventListener('click', () => PicAPI.AccessStats && PicAPI.AccessStats.loadStats());

        const cleanupLogsBtn = document.getElementById('cleanup-logs-btn');
        if (cleanupLogsBtn) cleanupLogsBtn.addEventListener('click', () => PicAPI.AccessStats && PicAPI.AccessStats.cleanupLogs());

        const queueCard = document.querySelector('.stat-card-clickable'); // Or ID queue-stat-card
        if (queueCard) {
            queueCard.addEventListener('click', () => PicAPI.Queue && PicAPI.Queue.openDetails());
        }

        // Migration Management
        const migRefresh = document.getElementById('migration-refresh-btn');
        if (migRefresh) migRefresh.addEventListener('click', () => PicAPI.MigrationManager && PicAPI.MigrationManager.loadStatus());

        const migRun = document.getElementById('migration-run-btn');
        if (migRun) migRun.addEventListener('click', () => PicAPI.MigrationManager && PicAPI.MigrationManager.runAll());

        const migRollback = document.getElementById('migration-rollback-btn');
        if (migRollback) migRollback.addEventListener('click', () => PicAPI.MigrationManager && PicAPI.MigrationManager.rollbackLast());
    },

    attachUserEvents() {
        // API Preview
        const apiSearch = document.getElementById('api-search');
        if (apiSearch) apiSearch.addEventListener('input', () => PicAPI.UserManager && PicAPI.UserManager.applyApiFilter());

        const apiType = document.getElementById('api-type-filter');
        if (apiType) apiType.addEventListener('change', () => PicAPI.UserManager && PicAPI.UserManager.applyApiFilter());

        const refreshPreview = document.getElementById('refresh-api-preview-btn');
        if (refreshPreview) refreshPreview.addEventListener('click', () => PicAPI.UserManager && PicAPI.UserManager.refreshApiOverview());

        // User Search
        const userSearch = document.getElementById('user-search');
        if (userSearch) userSearch.addEventListener('keyup', () => PicAPI.UserManager && PicAPI.UserManager.loadUsers(1));

        // New Subcategory
        const newSubBtn = document.getElementById('new-subcategory-btn');
        if (newSubBtn) newSubBtn.addEventListener('click', () => PicAPI.CategoryManager && PicAPI.CategoryManager.openCreateModal());
        
        // Category Modal
        const catCancel = document.getElementById('category-modal-cancel');
        if (catCancel) catCancel.addEventListener('click', () => PicAPI.UI && PicAPI.UI.closeModal('categoryModal'));
        
        const catSave = document.getElementById('category-modal-save');
        if (catSave) catSave.addEventListener('click', () => PicAPI.CategoryManager && PicAPI.CategoryManager.save());
    },

    attachUploadEvents() {
        const miniIndicator = document.getElementById('upload-mini-indicator');
        if (miniIndicator) {
            miniIndicator.addEventListener('click', () => PicAPI.Upload && PicAPI.Upload.restoreUpload());
        }

        const fab = document.getElementById('mainFab');
        if (fab) {
            fab.addEventListener('click', () => PicAPI.ViewManager && PicAPI.ViewManager.handleFabClick());
        }
    },
    
    attachModalEvents() {
        // Find all close buttons in modals that don't have specific IDs handled elsewhere
        // Or specific ones.
        // For now, let's handle the ones we removed inline from.
    }
};

// Initialize events when DOM is ready
document.addEventListener('DOMContentLoaded', function() {
    PicAPI.Events.init();
});
