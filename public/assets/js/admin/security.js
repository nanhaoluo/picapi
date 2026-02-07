/**
 * PicAPI Admin - 安全模块
 * 处理访问控制、令牌验证、数据加密
 * 
 * 注意：V2版本暂时简化了访问控制功能
 * 完整的SSL握手、客户端指纹等功能请使用V1版本
 */

'use strict';

PicAPI.Security = {
    currentTokenId: null,
    
    /**
     * 初始化访问控制
     * V2简化版：显示提示信息，引导用户使用V1版本
     */
    async initAccessControl() {
        const container = document.getElementById('access-control-content');
        if (!container) return;
        
        container.innerHTML = `
            <div class="card" style="max-width: 600px; margin: 40px auto; text-align: center; padding: 40px;">
                <div style="font-size: 48px; margin-bottom: 20px;">🔐</div>
                <h2 style="margin-bottom: 16px;">访问控制功能</h2>
                <p style="color: #666; margin-bottom: 24px; line-height: 1.6;">
                    访问控制功能包含复杂的SSL握手、客户端指纹验证、<br>
                    加密传输等高级安全特性。
                </p>
                <p style="color: #888; margin-bottom: 32px; font-size: 14px;">
                    V2版本正在开发中，请暂时使用V1版本访问此功能。
                </p>
                <div style="display: flex; gap: 12px; justify-content: center;">
                    <button class="btn btn-primary" onclick="window.location.href='/imgadmin'">
                        前往V1版本
                    </button>
                    <button class="btn" onclick="PicAPI.ViewManager.switchView('dashboard')">
                        返回仪表盘
                    </button>
                </div>
                <div style="margin-top: 32px; padding-top: 24px; border-top: 1px solid #eee;">
                    <p style="font-size: 12px; color: #999;">
                        V1版本包含完整的安全特性：<br>
                        SSL握手 • 客户端指纹 • 双重加密 • 防篡改水印
                    </p>
                </div>
            </div>
        `;
    },
    
    /**
     * 注销令牌
     */
    async revokeToken(tokenId) {
        try {
            if (tokenId && PicAPI.API) {
                await PicAPI.API.revokeSecurityToken(tokenId);
            }
            PicAPI.UI.showToast('令牌已注销', 'success');
            setTimeout(() => {
                PicAPI.ViewManager.switchView('dashboard');
            }, 1000);
        } catch (error) {
            console.error('令牌注销失败:', error);
        }
    }
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.Security = PicAPI.Security;
