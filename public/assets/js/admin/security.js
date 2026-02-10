/**
 * PicAPI Admin V2 - Security / Access Control Module
 * Handles firewall rules, banned IPs, rate limiting configuration
 * Requirements: 9.1, 9.2, 9.3
 */

'use strict';

PicAPI.Security = {
	currentTokenId: null,
	_firewallData: null,

	/**
	 * Initialize access control view
	 */
	async initAccessControl() {
		const container = document.getElementById('access-control-content');
		if (!container) return;

		// Show skeleton loading
		container.innerHTML = '<div class="glass-card" style="text-align:center;padding:40px;"><div class="skeleton" style="width:200px;height:16px;margin:0 auto;border-radius:var(--radius-sm);"></div></div>';

		try {
			// Request security token first
			const tokenRes = await PicAPI.API.post('/api/admin/security/token', {});
			if (tokenRes && tokenRes.token_id) {
				this.currentTokenId = tokenRes.token_id;
				PicAPI.State.securityTokenId = tokenRes.token_id;
				PicAPI.State.securityToken = tokenRes.token || '';
			}

			// Load firewall configuration
			await this._loadFirewallConfig(container);
		} catch (error) {
			console.error('Access control init failed:', error);
			container.innerHTML = '<div class="glass-card" style="text-align:center;padding:40px;"><p style="color:var(--md-error);">加载访问控制失败</p><button class="btn btn-primary" id="access-control-retry-btn" style="margin-top:16px;">重试</button></div>';
			const retryBtn = document.getElementById('access-control-retry-btn');
			if (retryBtn) {
				retryBtn.addEventListener('click', () => PicAPI.Security.initAccessControl());
			}
		}
	},

	/**
	 * Load and render firewall configuration
	 * Fetches banned IPs and firewall config from separate endpoints
	 * @private
	 */
	async _loadFirewallConfig(container) {
		try {
			const [bannedRes, configRes] = await Promise.all([
				PicAPI.API.get('/api/admin/firewall/banned'),
				PicAPI.API.get('/api/admin/firewall/config')
			]);

			const data = {
				rules: bannedRes?.banned_ips || [],
				config: configRes?.config || {}
			};
			this._firewallData = data;
			this._renderAccessControl(container, data);
		} catch (error) {
			console.error('Load firewall config failed:', error);
			container.innerHTML = '<div class="glass-card" style="padding:24px;"><p style="color:var(--md-error);">无法加载防火墙配置</p></div>';
		}
	},

	/**
	 * Render access control panel
	 * @private
	 */
	_renderAccessControl(container, data) {
		const rules = data?.rules || [];
		const config = data?.config || {};

		container.innerHTML = `
			<div class="glass-card" style="margin-bottom:16px;">
				<h3 style="margin-bottom:16px;">防火墙状态</h3>
				<div style="display:flex;gap:24px;flex-wrap:wrap;">
					<div>
						<div style="font-size:13px;color:var(--on-surface-variant);">状态</div>
						<div style="font-size:18px;font-weight:600;color:var(--md-success);">运行中</div>
					</div>
					<div>
						<div style="font-size:13px;color:var(--on-surface-variant);">封禁 IP 数</div>
						<div style="font-size:18px;font-weight:600;">${rules.length}</div>
					</div>
					<div>
						<div style="font-size:13px;color:var(--on-surface-variant);">速率限制</div>
						<div style="font-size:18px;font-weight:600;">${config.rate_limit || 60} req/min</div>
					</div>
				</div>
			</div>

			<div class="glass-card" style="margin-bottom:16px;">
				<h3 style="margin-bottom:16px;">封禁 IP 管理</h3>
				<div style="display:flex;gap:8px;margin-bottom:16px;">
					<input type="text" id="ban-ip-input" class="md-input" placeholder="输入 IP 地址" style="flex:1;">
					<button class="btn btn-primary" id="ban-ip-btn">封禁</button>
				</div>
				<div class="table-container">
					<table>
						<thead><tr><th>IP 地址</th><th>封禁时间</th><th>操作</th></tr></thead>
						<tbody id="banned-ips-tbody">
							${rules.length === 0 ? '<tr><td colspan="3" style="text-align:center;color:var(--on-surface-variant);">暂无封禁记录</td></tr>' : rules.map(r => `
								<tr>
									<td>${PicAPI.Utils.escapeHtml(r.ip || '')}</td>
									<td>${r.banned_at || r.created_at || '-'}</td>
									<td><button class="btn btn-sm btn-danger" data-unban-ip="${PicAPI.Utils.escapeHtml(r.ip || '')}">解封</button></td>
								</tr>
							`).join('')}
						</tbody>
					</table>
				</div>
			</div>

			<div class="glass-card">
				<h3 style="margin-bottom:16px;">速率限制配置</h3>
				<div style="display:flex;gap:16px;align-items:flex-end;flex-wrap:wrap;">
					<div>
						<label style="font-size:13px;color:var(--on-surface-variant);">每分钟请求数</label>
						<input type="number" id="rate-limit-input" class="md-input" value="${config.rate_limit || 60}" min="1" max="1000" style="width:120px;margin-top:4px;">
					</div>
					<button class="btn btn-primary" id="save-rate-limit-btn">保存</button>
				</div>
			</div>
		`;

		// Bind events via addEventListener (CSP-safe, no inline handlers)
		const banBtn = document.getElementById('ban-ip-btn');
		if (banBtn) {
			banBtn.addEventListener('click', () => PicAPI.Security.banIp());
		}

		const saveRateBtn = document.getElementById('save-rate-limit-btn');
		if (saveRateBtn) {
			saveRateBtn.addEventListener('click', () => PicAPI.Security.updateRateLimit());
		}

		const unbanBtns = container.querySelectorAll('[data-unban-ip]');
		for (let i = 0; i < unbanBtns.length; i++) {
			const btn = unbanBtns[i];
			const ip = btn.getAttribute('data-unban-ip');
			btn.addEventListener('click', () => PicAPI.Security.unbanIp(ip));
		}
	},

	/**
	 * Ban an IP address
	 */
	async banIp() {
		const input = document.getElementById('ban-ip-input');
		if (!input) return;

		const ip = input.value.trim();
		if (!ip) {
			PicAPI.UI.showToast('请输入 IP 地址', 'error');
			return;
		}

		try {
			await PicAPI.API.post('/api/admin/firewall/ban', { ip: ip });
			PicAPI.UI.showToast('IP 已封禁', 'success');
			input.value = '';
			this.initAccessControl();
		} catch (error) {
			PicAPI.UI.showToast('封禁失败: ' + error.message, 'error');
		}
	},

	/**
	 * Unban an IP address
	 */
	async unbanIp(ip) {
		if (!confirm('确定要解封 ' + ip + ' 吗？')) return;

		try {
			await PicAPI.API.post('/api/admin/firewall/unban', { ip: ip });
			PicAPI.UI.showToast('IP 已解封', 'success');
			this.initAccessControl();
		} catch (error) {
			PicAPI.UI.showToast('解封失败: ' + error.message, 'error');
		}
	},

	/**
	 * Update rate limit configuration
	 */
	async updateRateLimit() {
		const input = document.getElementById('rate-limit-input');
		if (!input) return;

		const limit = parseInt(input.value, 10);
		if (isNaN(limit) || limit < 1 || limit > 1000) {
			PicAPI.UI.showToast('请输入有效的速率限制 (1-1000)', 'error');
			return;
		}

		try {
			await PicAPI.API.post('/api/admin/firewall/config', { rate_limit: limit });
			PicAPI.UI.showToast('速率限制已更新', 'success');
		} catch (error) {
			PicAPI.UI.showToast('更新失败: ' + error.message, 'error');
		}
	},

	/**
	 * Revoke security token
	 */
	async revokeToken(tokenId) {
		try {
			if (tokenId && PicAPI.API) {
				await PicAPI.API.revokeSecurityToken(tokenId);
			}
			this.currentTokenId = null;
			PicAPI.State.securityTokenId = null;
			PicAPI.State.securityToken = '';
		} catch (error) {
			console.error('Token revocation failed:', error);
		}
	}
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.Security = PicAPI.Security;
