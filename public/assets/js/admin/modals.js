/**
 * PicAPI Admin - 模态框模板与管理器
 * 实现模态框的按需加载和动态渲染
 */
'use strict';

(function() {
    window.PicAPI = window.PicAPI || {};

    // Helper to get icon safely
    const icon = (name, size, cls) => PicAPI.Icons ? PicAPI.Icons.getSVG(name, size, cls) : '';

    // 模态框 HTML 模板仓库
    const Templates = {
        // 图片预览模态框
        previewModal: `
            <div class="modal" id="previewModal">
                <div class="preview-close" id="previewClose">${icon('x', 24)}</div>
                <div class="preview-meta" id="previewMeta"></div>
                <div id="previewContainer"></div>
            </div>`,

        // 右键菜单 (Context Menu)
        imageContextMenu: `
            <div class="context-menu" id="imageContextMenu">
                <div class="context-menu-item" data-action="view">
                    ${icon('view', 16)}
                    <span>查看</span>
                </div>
                <div class="context-menu-item" data-action="copyLink">
                    ${icon('copy', 16)}
                    <span>复制链接</span>
                </div>
                <div class="context-menu-item" data-action="download">
                    ${icon('download', 16)}
                    <span>下载</span>
                </div>
                <div class="context-menu-divider"></div>
                <div class="context-menu-item" data-action="enhance">
                    ${icon('enhance', 16)}
                    <span>图片锐化</span>
                </div>
                <div class="context-menu-item" data-action="changeType">
                    ${icon('folder', 16)}
                    <span>更改分类</span>
                </div>
                <div class="context-menu-divider"></div>
                <div class="context-menu-item context-menu-item-danger" data-action="delete">
                    ${icon('delete', 16)}
                    <span>删除</span>
                </div>
            </div>`,

        // 新增分类模态框
        userModal: `
            <div class="modal" id="userModal">
                <div class="modal-content">
                    <h3>新增分类</h3>
                    <div class="modal-form">
                        <input type="text" id="new-username" class="md-input" placeholder="分类名称">
                        <label style="display:flex;align-items:center;cursor:pointer;">
                            <input type="checkbox" id="new-is-account" checked style="margin-right:8px;">
                            <span>作为账号（支持登录）</span>
                        </label>
                        <input type="password" id="new-password" class="md-input" placeholder="输入密码（为空则随机生成）">
                        <div class="modal-actions">
                            <button class="btn btn-cancel">取消</button>
                            <button class="btn btn-primary btn-save">保存</button>
                        </div>
                    </div>
                </div>
            </div>`,

        // 编辑分类模态框
        editUserModal: `
            <div class="modal" id="editUserModal">
                <div class="modal-content">
                    <h3>重命名分类</h3>
                    <input type="hidden" id="edit-user-id">
                    <div class="modal-form">
                        <input type="text" id="edit-username" class="md-input" placeholder="新分类名称">
                        <div class="modal-actions">
                            <button class="btn btn-cancel">取消</button>
                            <button class="btn btn-primary btn-save">保存</button>
                        </div>
                    </div>
                </div>
            </div>`,

        // 上传图片模态框
        uploadModal: `
            <div class="modal" id="uploadModal">
                <div class="modal-content" style="max-width:560px;">
                    <div class="modal-header-row">
                        <h3>上传图片</h3>
                        <button class="btn btn-sm btn-minimize" title="最小化">—</button>
                    </div>
                    <div class="upload-tabs">
                        <button class="btn btn-sm upload-tab active" data-tab="file">文件上传</button>
                        <button class="btn btn-sm upload-tab" data-tab="url">URL 上传</button>
                        <button class="btn btn-sm upload-tab" data-tab="301">301 跳转</button>
                    </div>
                    <div id="upload-file-area" class="upload-tab-content">
                        <div class="upload-area" id="drop-zone">
                            <p>点击或拖拽文件到此处</p>
                            <p class="upload-hint">支持图片和ZIP批量导入</p>
                            <input type="file" id="file-input" hidden accept="image/*,.zip" multiple>
                        </div>
                        <div id="upload-file-list"></div>
                    </div>
                    <div id="upload-url-area" class="upload-tab-content" style="display:none;">
                        <textarea id="upload-url-input" class="md-input" placeholder="输入图片 URL，每行一个" rows="5" style="width:100%;resize:vertical;"></textarea>
                    </div>
                    <div id="upload-301-area" class="upload-tab-content" style="display:none;">
                        <p class="upload-hint" style="margin-bottom:8px;">301 跳转模式：不下载图片，仅保存跳转地址。访问时自动 302 跳转到目标 URL。</p>
                        <textarea id="upload-301-input" class="md-input" placeholder="输入跳转目标 URL，每行一个" rows="5" style="width:100%;resize:vertical;"></textarea>
                    </div>
                    <div class="upload-options">
                        <div class="upload-option-item">
                            <label class="upload-option-label">类型</label>
                            <select id="upload-type" class="md-select" style="width:100%;">
                                <option value="">自动检测</option>
                                <option value="pc">PC</option>
                                <option value="mobile">Mobile</option>
                            </select>
                        </div>
                        <div class="upload-option-item">
                            <label class="upload-option-label">所属用户</label>
                            <select id="upload-user-id" class="md-select" style="width:100%;">
                                <option value="">-- 请选择 --</option>
                            </select>
                        </div>
                        <div class="upload-option-item">
                            <label class="upload-option-label">分类</label>
                            <select id="upload-category-id" class="md-select" style="width:100%;">
                                <option value="">未分类</option>
                            </select>
                        </div>
                    </div>
                    <div class="progress-container" id="total-progress-container">
                        <div class="progress-track">
                            <div class="progress-bar" id="total-progress-bar"></div>
                        </div>
                    </div>
                    <div class="modal-actions" style="margin-top:20px;">
                        <button class="btn btn-cancel">取消</button>
                        <button class="btn btn-primary btn-start">开始上传</button>
                    </div>
                </div>
            </div>`,

        // 封禁 IP 模态框
        banIPModal: `
            <div class="modal" id="banIPModal">
                <div class="modal-content" style="max-width:420px;">
                    <h3>手动封禁 IP</h3>
                    <div class="modal-form">
                        <input type="text" id="ban-modal-ip" class="md-input" placeholder="IP 地址 (IPv4/IPv6)">
                        <input type="number" id="ban-modal-duration" class="md-input" placeholder="封禁时长（秒）" value="3600" min="1" max="2592000">
                        <input type="text" id="ban-modal-reason" class="md-input" placeholder="封禁原因（可选）">
                        <div class="modal-actions">
                            <button class="btn btn-cancel">取消</button>
                            <button class="btn btn-danger btn-confirm">确认封禁</button>
                        </div>
                    </div>
                </div>
            </div>`,

        // 新增管理员模态框
        adminUserModal: `
            <div class="modal" id="adminUserModal">
                <div class="modal-content" style="max-width:420px;">
                    <h3>新增管理员</h3>
                    <div class="modal-form">
                        <input type="text" id="admin-new-username" class="md-input" placeholder="用户名">
                        <input type="password" id="admin-new-password" class="md-input" placeholder="密码">
                        <div id="admin-pwd-strength" class="pwd-strength-bar"><div class="pwd-strength-fill"></div></div>
                        <input type="password" id="admin-new-password-confirm" class="md-input" placeholder="确认密码">
                        <div class="modal-actions">
                            <button class="btn btn-cancel">取消</button>
                            <button class="btn btn-primary btn-create">创建</button>
                        </div>
                    </div>
                </div>
            </div>`,

        // 重置管理员密码模态框
        resetAdminPwdModal: `
            <div class="modal" id="resetAdminPwdModal">
                <div class="modal-content" style="max-width:420px;">
                    <h3>重置管理员密码</h3>
                    <input type="hidden" id="reset-admin-id">
                    <div class="modal-form">
                        <input type="password" id="reset-admin-password" class="md-input" placeholder="新密码">
                        <div id="reset-pwd-strength" class="pwd-strength-bar"><div class="pwd-strength-fill"></div></div>
                        <input type="password" id="reset-admin-password-confirm" class="md-input" placeholder="确认新密码">
                        <div class="modal-actions">
                            <button class="btn btn-cancel">取消</button>
                            <button class="btn btn-primary btn-confirm">确认重置</button>
                        </div>
                    </div>
                </div>
            </div>`,

        // 删除管理员确认模态框
        deleteAdminModal: `
            <div class="modal" id="deleteAdminModal">
                <div class="modal-content" style="max-width:400px;">
                    <h3 style="color:var(--md-error);">删除管理员</h3>
                    <input type="hidden" id="delete-admin-id">
                    <div class="modal-form">
                        <p id="delete-admin-name-display" style="margin:0;"></p>
                        <input type="password" id="delete-admin-current-pwd" class="md-input" placeholder="输入当前账号密码确认">
                        <div class="modal-actions">
                            <button class="btn btn-cancel">取消</button>
                            <button class="btn btn-danger btn-confirm">确认删除</button>
                        </div>
                    </div>
                </div>
            </div>`,

        // 图片锐化模态框
        enhanceModal: `
            <div class="modal" id="enhanceModal">
                <div class="modal-content" style="max-width:900px;max-height:90vh;display:flex;flex-direction:column;">
                    <h3 style="margin-bottom:16px;">图片锐化</h3>
                    <div class="enhance-layout">
                        <div class="enhance-left">
                            <div class="enhance-thumb-wrap" style="position:relative;">
                                <canvas id="enhance-thumb-canvas" style="width:100%;height:100%;object-fit:contain;"></canvas>
                                <div id="enhanceViewfinder" style="position:absolute;border:2px solid var(--md-primary);background:rgba(0,150,136,0.15);pointer-events:none;display:none;box-sizing:border-box;"></div>
                            </div>
                            <div class="enhance-slider-group">
                                <label>锐化强度: <span id="enhance-value-display">0</span></label>
                                <input type="range" id="enhance-slider" min="0" max="100" value="0">
                            </div>
                            <div class="enhance-info-row" style="display:flex;gap:12px;font-size:12px;color:var(--md-on-surface-variant);margin-bottom:8px;">
                                <span>缩放: <span id="enhance-zoom-display">100%</span></span>
                                <span>尺寸: <span id="enhance-dim-display">--</span></span>
                                <button class="btn btn-sm btn-reset-zoom" style="font-size:11px;padding:2px 8px;">重置缩放</button>
                            </div>
                            <div class="enhance-actions">
                                <button class="btn btn-reset">重置</button>
                                <button class="btn btn-cancel">取消</button>
                                <button class="btn btn-primary btn-apply">应用</button>
                            </div>
                        </div>
                        <div class="enhance-right">
                            <canvas id="enhance-preview-canvas"></canvas>
                            <div id="enhance-processing" class="enhance-overlay">
                                <div class="spinner" style="width:32px;height:32px;border-width:3px;"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>`,

        // 无效文件管理模态框
        invalidsModal: `
            <div class="modal" id="invalidsModal">
                <div class="modal-content" style="max-width:560px;max-height:80vh;display:flex;flex-direction:column;">
                    <div class="modal-header-row">
                        <h3>无效文件管理</h3>
                        <button class="btn btn-sm btn-close">关闭</button>
                    </div>
                    <div style="margin:12px 0;">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px;">
                            <input type="checkbox" id="invalids-select-all">
                            <span>全选</span>
                        </label>
                    </div>
                    <div id="invalids-list" style="flex:1;overflow-y:auto;margin-bottom:16px;"></div>
                    <div class="modal-actions">
                        <button class="btn btn-archive">归档下载</button>
                        <button class="btn btn-danger btn-delete">删除选中</button>
                    </div>
                </div>
            </div>`,

        // 任务队列模态框
        queueModal: `
            <div class="modal" id="queueModal">
                <div class="modal-content" style="max-width:640px;max-height:80vh;display:flex;flex-direction:column;">
                    <div class="modal-header-row">
                        <h3>任务队列详情</h3>
                        <div style="display:flex;gap:8px;">
                            <button class="btn btn-sm btn-refresh">刷新</button>
                            <button class="btn btn-sm btn-close">关闭</button>
                        </div>
                    </div>
                    <div id="queue-summary" class="queue-summary"></div>
                    <div id="queue-list" style="flex:1;overflow-y:auto;"></div>
                </div>
            </div>`
    };

    PicAPI.Modals = {
        /**
         * 确保模态框已存在于 DOM 中，如果不存在则创建
         * @param {string} modalId 
         */
        ensure(modalId) {
            if (document.getElementById(modalId)) return true;

            const template = Templates[modalId];
            if (!template) {
                console.warn('Unknown modal ID:', modalId);
                return false;
            }

            const div = document.createElement('div');
            div.innerHTML = template.trim();
            const modalEl = div.firstChild;
            document.body.appendChild(modalEl);
            
            // 绑定事件
            this._bindEvents(modalId, modalEl);
            
            return true;
        },

        _bindEvents(modalId, modal) {
            // Common close on backdrop click for all modals (except context menu)
            if (modalId !== 'imageContextMenu') {
                modal.addEventListener('click', (e) => {
                    if (e.target === modal) PicAPI.UI.closeModal(modalId);
                });
            }

            // Specific modals
            if (modalId === 'userModal') {
                modal.querySelector('.btn-cancel').addEventListener('click', () => PicAPI.UI.closeModal(modalId));
                modal.querySelector('.btn-save').addEventListener('click', () => PicAPI.UserManager.createUser());
            } else if (modalId === 'editUserModal') {
                modal.querySelector('.btn-cancel').addEventListener('click', () => PicAPI.UI.closeModal(modalId));
                modal.querySelector('.btn-save').addEventListener('click', () => PicAPI.UserManager.saveEdit());
            } else if (modalId === 'uploadModal') {
                modal.querySelector('.btn-cancel').addEventListener('click', () => PicAPI.UI.closeModal(modalId));
                modal.querySelector('.btn-start').addEventListener('click', () => PicAPI.Upload.startBatchUpload());
                modal.querySelector('.btn-minimize').addEventListener('click', () => PicAPI.Upload.minimizeUpload());
                
                modal.querySelectorAll('.upload-tab').forEach(btn => {
                    btn.addEventListener('click', () => PicAPI.Upload.setUploadTab(btn.dataset.tab));
                });

                const dropZone = modal.querySelector('#drop-zone');
                if (dropZone) {
                    dropZone.addEventListener('click', () => {
                        const fileInput = document.getElementById('file-input');
                        if (fileInput) fileInput.click();
                    });
                    
                    // Init drop zone logic if needed
                    if (PicAPI.Upload && PicAPI.Upload.initDropZone) {
                        PicAPI.Upload.initDropZone();
                    }
                }
            } else if (modalId === 'banIPModal') {
                modal.querySelector('.btn-cancel').addEventListener('click', () => PicAPI.UI.closeModal(modalId));
                modal.querySelector('.btn-confirm').addEventListener('click', () => PicAPI.Security.confirmBanIP());
            } else if (modalId === 'adminUserModal') {
                modal.querySelector('.btn-cancel').addEventListener('click', () => PicAPI.UI.closeModal(modalId));
                modal.querySelector('.btn-create').addEventListener('click', () => PicAPI.Security.createAdminUser());
                modal.querySelector('#admin-new-password').addEventListener('input', () => PicAPI.Security && PicAPI.Security.onPasswordInput('admin-new-password', 'admin-pwd-strength'));
            } else if (modalId === 'resetAdminPwdModal') {
                modal.querySelector('.btn-cancel').addEventListener('click', () => PicAPI.UI.closeModal(modalId));
                modal.querySelector('.btn-confirm').addEventListener('click', () => PicAPI.Security.submitResetAdminPassword());
                modal.querySelector('#reset-admin-password').addEventListener('input', () => PicAPI.Security && PicAPI.Security.onPasswordInput('reset-admin-password', 'reset-pwd-strength'));
            } else if (modalId === 'deleteAdminModal') {
                modal.querySelector('.btn-cancel').addEventListener('click', () => PicAPI.UI.closeModal(modalId));
                modal.querySelector('.btn-confirm').addEventListener('click', () => PicAPI.Security.confirmDeleteAdmin());
            } else if (modalId === 'enhanceModal') {
                modal.querySelector('.btn-cancel').addEventListener('click', () => PicAPI.UI.closeModal(modalId));
                modal.querySelector('.btn-apply').addEventListener('click', () => PicAPI.Images.applyEnhancement());
                modal.querySelector('.btn-reset').addEventListener('click', () => PicAPI.Images.resetEnhanceSettings());
                modal.querySelector('.btn-reset-zoom').addEventListener('click', () => PicAPI.Images.resetEnhanceZoom());
                modal.querySelector('#enhance-slider').addEventListener('input', () => PicAPI.Images.updateEnhancePreview());
            } else if (modalId === 'invalidsModal') {
                modal.querySelector('.btn-close').addEventListener('click', () => PicAPI.UI.closeModal(modalId));
                modal.querySelector('#invalids-select-all').addEventListener('change', (e) => PicAPI.Images.selectAllInvalids(e.target));
                modal.querySelector('.btn-archive').addEventListener('click', () => PicAPI.Images.archiveSelectedInvalids());
                modal.querySelector('.btn-delete').addEventListener('click', () => PicAPI.Images.deleteSelectedInvalids());
            } else if (modalId === 'queueModal') {
                modal.querySelector('.btn-close').addEventListener('click', () => PicAPI.UI.closeModal(modalId));
                modal.querySelector('.btn-refresh').addEventListener('click', () => PicAPI.Queue.refresh());
            } else if (modalId === 'imageContextMenu') {
                modal.querySelectorAll('.context-menu-item').forEach(item => {
                    item.addEventListener('click', () => {
                        const action = item.dataset.action;
                        if (action) PicAPI.Images.contextMenuAction(action);
                    });
                });
            }
        }
    };

})();
