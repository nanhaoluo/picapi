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

			// Load admin users list
			this.loadAdmins();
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
			<div class="glass-card section-card">
				<div class="section-card-header">
					<div class="section-card-title">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
						<h3>防火墙状态</h3>
					</div>
				</div>
				<div class="firewall-status-grid">
					<div class="firewall-status-item">
						<div class="firewall-status-label">状态</div>
						<div class="firewall-status-value" style="color:var(--md-success);">运行中</div>
					</div>
					<div class="firewall-status-item">
						<div class="firewall-status-label">封禁 IP 数</div>
						<div class="firewall-status-value">${rules.length}</div>
					</div>
					<div class="firewall-status-item">
						<div class="firewall-status-label">速率限制</div>
						<div class="firewall-status-value">${config.rate_limit || 60} req/min</div>
					</div>
				</div>
			</div>

			<div class="glass-card section-card">
				<div class="section-card-header">
					<div class="section-card-title">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
						<h3>封禁 IP 管理</h3>
					</div>
				</div>
				<div class="ban-ip-inline">
					<input type="text" id="ban-ip-input" class="md-input" placeholder="输入 IP 地址">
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

			<div class="glass-card section-card">
				<div class="section-card-header">
					<div class="section-card-title">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
						<h3>速率限制配置</h3>
					</div>
				</div>
				<div class="rate-limit-inline">
					<div>
						<label style="font-size:13px;color:var(--on-surface-variant);">每分钟请求数</label>
						<input type="number" id="rate-limit-input" class="md-input" value="${config.rate_limit || 60}" min="1" max="1000" style="width:120px;margin-top:4px;">
					</div>
					<button class="btn btn-primary" id="save-rate-limit-btn">保存</button>
				</div>
			</div>
		`;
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
	 * Load and render admin users list
	 */
	async loadAdmins() {
		try {
			const res = await fetch('/api/admin/users?role=admin');
			if (!res.ok) throw new Error('HTTP ' + res.status);
			const data = await res.json();
			const admins = Array.isArray(data.users) ? data.users.filter(function(u) { return u.role === 'admin'; }) : [];
			this._renderAdminTable(admins);
		} catch (e) {
			console.error('loadAdmins failed:', e);
			PicAPI.UI.showToast('加载管理员列表失败', 'error');
		}
	},

	_renderAdminTable(admins) {
		const container = document.getElementById('admin-table-container');
		if (!container) return;

		if (admins.length === 0) {
			container.innerHTML = '<p style="text-align:center;color:var(--on-surface-variant);">暂无管理员</p>';
			return;
		}

		const table = document.createElement('table');
		table.innerHTML = '<thead><tr><th>ID</th><th>用户名</th><th class="mobile-hide">创建时间</th><th>状态</th><th>操作</th></tr></thead>';
		const tbody = document.createElement('tbody');

		const currentId = PicAPI.State.currentUserId;

		admins.forEach(function(admin) {
			const tr = document.createElement('tr');
			const isCurrent = admin.id === currentId;

			const tdId = document.createElement('td');
			tdId.textContent = String(admin.id);
			tr.appendChild(tdId);

			const tdName = document.createElement('td');
			tdName.textContent = admin.username || '-';
			tr.appendChild(tdName);

			const tdTime = document.createElement('td');
			tdTime.className = 'mobile-hide';
			tdTime.textContent = admin.created_at || '-';
			tr.appendChild(tdTime);

			const tdStatus = document.createElement('td');
			tdStatus.textContent = isCurrent ? '当前登录' : '正常';
			if (isCurrent) tdStatus.style.color = 'var(--md-primary)';
			tr.appendChild(tdStatus);

			const tdActions = document.createElement('td');
			if (!isCurrent) {
				const resetBtn = document.createElement('button');
				resetBtn.className = 'btn btn-sm';
				resetBtn.textContent = '重置密码';
				resetBtn.onclick = function() { PicAPI.Security.showResetAdminPwdModal(admin.id); };
				tdActions.appendChild(resetBtn);

				const delBtn = document.createElement('button');
				delBtn.className = 'btn btn-sm btn-danger';
				delBtn.style.marginLeft = '4px';
				delBtn.textContent = '删除';
				delBtn.onclick = function() { PicAPI.Security.showDeleteAdminModal(admin.id, admin.username); };
				tdActions.appendChild(delBtn);
			}
			tr.appendChild(tdActions);

			tbody.appendChild(tr);
		});

		table.appendChild(tbody);
		container.innerHTML = '';
		container.appendChild(table);
	},

	/**
	 * Create admin user
	 */
	async createAdminUser() {
		const username = (document.getElementById('admin-new-username')?.value || '').trim();
		const password = document.getElementById('admin-new-password')?.value || '';
		const confirm = document.getElementById('admin-new-password-confirm')?.value || '';

		if (!username || username.length < 2 || username.length > 32) {
			PicAPI.UI.showToast('用户名长度需在 2-32 之间', 'error');
			return;
		}

		if (!/^[a-zA-Z0-9_]+$/.test(username)) {
			PicAPI.UI.showToast('用户名只能包含字母、数字和下划线', 'error');
			return;
		}

		if (!password || password.length < 6) {
			PicAPI.UI.showToast('密码长度至少 6 位', 'error');
			return;
		}

		if (password !== confirm) {
			PicAPI.UI.showToast('两次密码不一致', 'error');
			return;
		}

		const strength = this.checkPasswordStrength(password);
		if (strength.score < 2) {
			PicAPI.UI.showToast('密码强度不足，请包含数字和大小写字母', 'error');
			return;
		}

		try {
			let encryptedPwd = password;
			if (PicAPI.Crypto && PicAPI.Crypto.encrypt) {
				encryptedPwd = await PicAPI.Crypto.encrypt(password);
			}

			const res = await fetch('/api/admin/users/create-admin', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-CSRF-Token': PicAPI.State?.csrfToken || ''
				},
				body: JSON.stringify({ username: username, password: encryptedPwd })
			});
			const data = await res.json();
			if (data.success) {
				PicAPI.UI.showToast('管理员创建成功', 'success');
				PicAPI.UI.closeModal('adminUserModal');
				this.loadAdmins();
			} else {
				PicAPI.UI.showToast(data.error || '创建失败', 'error');
			}
		} catch (e) {
			console.error('createAdminUser failed:', e);
			PicAPI.UI.showToast('网络错误', 'error');
		}
	},

	/**
	 * Password strength checker
	 */
	checkPasswordStrength(pwd) {
		if (!pwd) return { score: 0, level: 'weak' };
		let score = 0;
		if (pwd.length >= 8) score++;
		if (pwd.length >= 12) score++;
		if (/[0-9]/.test(pwd)) score++;
		if (/[a-z]/.test(pwd) && /[A-Z]/.test(pwd)) score++;
		if (/[^a-zA-Z0-9]/.test(pwd)) score++;

		const levels = ['weak', 'weak', 'fair', 'good', 'strong', 'strong'];
		return { score: score, level: levels[Math.min(score, 5)] };
	},

	/**
	 * Password input handler for strength indicator
	 */
	onPasswordInput(inputId, barId) {
		const input = document.getElementById(inputId);
		const bar = document.getElementById(barId);
		if (!input || !bar) return;

		const fill = bar.querySelector('.pwd-strength-fill') || bar;
		const result = this.checkPasswordStrength(input.value);
		const colors = { weak: '#d32f2f', fair: '#f57c00', good: '#388e3c', strong: '#1b5e20' };
		const widths = { weak: '20%', fair: '50%', good: '75%', strong: '100%' };
		fill.style.background = colors[result.level] || '#d32f2f';
		fill.style.width = widths[result.level] || '20%';
	},

	/**
	 * Show reset admin password modal
	 */
	showResetAdminPwdModal(adminId) {
		const idEl = document.getElementById('reset-admin-id');
		if (idEl) idEl.value = adminId;
		const pwdEl = document.getElementById('reset-admin-password');
		if (pwdEl) pwdEl.value = '';
		const confirmEl = document.getElementById('reset-admin-password-confirm');
		if (confirmEl) confirmEl.value = '';
		PicAPI.UI.showModal('resetAdminPwdModal');
	},

	/**
	 * Submit reset admin password
	 */
	async submitResetAdminPassword() {
		const adminId = document.getElementById('reset-admin-id')?.value;
		const password = document.getElementById('reset-admin-password')?.value || '';
		const confirm = document.getElementById('reset-admin-password-confirm')?.value || '';

		if (!password || password.length < 6) {
			PicAPI.UI.showToast('密码长度至少 6 位', 'error');
			return;
		}

		if (password !== confirm) {
			PicAPI.UI.showToast('两次密码不一致', 'error');
			return;
		}

		const strength = this.checkPasswordStrength(password);
		if (strength.score < 2) {
			PicAPI.UI.showToast('密码强度不足', 'error');
			return;
		}

		try {
			let encryptedPwd = password;
			if (PicAPI.Crypto && PicAPI.Crypto.encrypt) {
				encryptedPwd = await PicAPI.Crypto.encrypt(password);
			}

			const res = await fetch('/api/admin/users/reset-password', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-CSRF-Token': PicAPI.State?.csrfToken || ''
				},
				body: JSON.stringify({ id: parseInt(adminId, 10), password: encryptedPwd })
			});
			const data = await res.json();
			if (data.success) {
				PicAPI.UI.showToast('密码已重置', 'success');
				PicAPI.UI.closeModal('resetAdminPwdModal');
			} else {
				PicAPI.UI.showToast(data.error || '重置失败', 'error');
			}
		} catch (e) {
			console.error('submitResetAdminPassword failed:', e);
			PicAPI.UI.showToast('网络错误', 'error');
		}
	},

	/**
	 * Show delete admin confirmation modal
	 */
	showDeleteAdminModal(adminId, username) {
		const idEl = document.getElementById('delete-admin-id');
		if (idEl) idEl.value = adminId;
		const nameEl = document.getElementById('delete-admin-name-display');
		if (nameEl) nameEl.textContent = '确定要删除管理员 "' + (username || '') + '" 吗？';
		const pwdEl = document.getElementById('delete-admin-current-pwd');
		if (pwdEl) pwdEl.value = '';
		PicAPI.UI.showModal('deleteAdminModal');
	},

	/**
	 * Confirm delete admin
	 */
	async confirmDeleteAdmin() {
		const adminId = document.getElementById('delete-admin-id')?.value;
		const currentPwd = document.getElementById('delete-admin-current-pwd')?.value || '';

		if (!currentPwd) {
			PicAPI.UI.showToast('请输入当前账号密码', 'error');
			return;
		}

		try {
			let encryptedPwd = currentPwd;
			if (PicAPI.Crypto && PicAPI.Crypto.encrypt) {
				encryptedPwd = await PicAPI.Crypto.encrypt(currentPwd);
			}

			const res = await fetch('/api/admin/users/delete-admin', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-CSRF-Token': PicAPI.State?.csrfToken || ''
				},
				body: JSON.stringify({ id: parseInt(adminId, 10), current_password: encryptedPwd })
			});
			const data = await res.json();
			if (data.success) {
				PicAPI.UI.showToast('管理员已删除', 'success');
				PicAPI.UI.closeModal('deleteAdminModal');
				this.loadAdmins();
			} else {
				PicAPI.UI.showToast(data.error || '删除失败', 'error');
			}
		} catch (e) {
			console.error('confirmDeleteAdmin failed:', e);
			PicAPI.UI.showToast('网络错误', 'error');
		}
	},

	/**
	 * Show ban IP modal
	 */
	showBanIPModal() {
		const ipEl = document.getElementById('ban-modal-ip');
		if (ipEl) ipEl.value = '';
		const durEl = document.getElementById('ban-modal-duration');
		if (durEl) durEl.value = '3600';
		const reasonEl = document.getElementById('ban-modal-reason');
		if (reasonEl) reasonEl.value = '';
		PicAPI.UI.showModal('banIPModal');
	},

	/**
	 * Confirm ban IP from modal
	 * Validates IP format (IPv4/IPv6), duration range, and calls API
	 */
	async confirmBanIP() {
		const ip = (document.getElementById('ban-modal-ip')?.value || '').trim();
		const durationStr = (document.getElementById('ban-modal-duration')?.value || '').trim();
		const reason = (document.getElementById('ban-modal-reason')?.value || '').trim();

		// Validate IP format (IPv4 or IPv6)
		const IPV4_RE = /^(\d{1,3}\.){3}\d{1,3}$/;
		const IPV6_RE = /^([0-9a-fA-F]{0,4}:){2,7}[0-9a-fA-F]{0,4}$/;

		if (!ip) {
			PicAPI.UI.showToast('请输入 IP 地址', 'error');
			return;
		}

		if (!IPV4_RE.test(ip) && !IPV6_RE.test(ip)) {
			PicAPI.UI.showToast('IP 地址格式无效', 'error');
			return;
		}

		// Validate IPv4 octets range
		if (IPV4_RE.test(ip)) {
			const octets = ip.split('.');
			for (let i = 0; i < octets.length; i++) {
				const val = parseInt(octets[i], 10);
				if (val < 0 || val > 255) {
					PicAPI.UI.showToast('IP 地址格式无效', 'error');
					return;
				}
			}
		}

		const MAX_DURATION = 2592000; // 30 days in seconds
		const duration = parseInt(durationStr, 10);
		if (isNaN(duration) || duration < 1 || duration > MAX_DURATION) {
			PicAPI.UI.showToast('封禁时长需在 1 - ' + MAX_DURATION + ' 秒之间', 'error');
			return;
		}

		try {
			const payload = {
				ip: ip,
				duration: duration
			};
			if (reason) {
				payload.reason = reason;
			}

			const res = await fetch('/api/admin/firewall/ban', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-CSRF-Token': PicAPI.State?.csrfToken || ''
				},
				body: JSON.stringify(payload)
			});

			if (!res.ok) {
				throw new Error('HTTP ' + res.status);
			}

			const data = await res.json();
			if (data.success || data.message) {
				PicAPI.UI.showToast(data.message || 'IP 已封禁', 'success');
				PicAPI.UI.closeModal('banIPModal');
				this.initAccessControl();
			} else {
				PicAPI.UI.showToast(data.error || '封禁失败', 'error');
			}
		} catch (e) {
			console.error('confirmBanIP failed:', e);
			PicAPI.UI.showToast('封禁失败: ' + e.message, 'error');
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
