/**
 * PicAPI Admin V2 - Security / Access Control Module
 * Handles firewall rules, banned IPs, rate limiting configuration
 * Requirements: 9.1, 9.2, 9.3
 */

'use strict';

PicAPI.Security = {
	currentTokenId: null,
	_firewallData: null,
	_renewalTimer: null,
	_renewalBusy: false,
	_certInfo: null,
	_fingerprint: '',
	_accessControlInitialized: false,

	// Token renewal constants
	RENEWAL_CHECK_INTERVAL: 1000,
	RENEWAL_THRESHOLD: 5000,

	// Access stats/logs state
	_statsLogsPage: 1,
	_statsPeriod: 'week',
	STATS_LOGS_LIMIT: 30,

	// Access stats/logs state
	_statsLogsPage: 1,
	_statsPeriod: 'week',
	STATS_LOGS_LIMIT: 30,

	/**
	 * Initialize access control view - full SSL handshake flow (matching V1)
	 * Steps: revoke old token -> fingerprint -> cert info -> client encrypt -> request token -> show UI
	 */
	async initAccessControl() {
		const container = document.getElementById('access-control-content');
		if (!container) return;

		// Initialize encrypted storage
		if (PicAPI.EncryptedStorage) {
			await PicAPI.EncryptedStorage.init();
		}

		// If already initialized and token still valid, just refresh data
		if (this._accessControlInitialized && PicAPI.State.securityToken) {
			const expTime = PicAPI.State.tokenExpirationTime;
			if (expTime && expTime > Date.now()) {
				try {
					await this._loadFirewallConfig(container);
					this.loadAdmins();
				} catch (e) {
					console.error('Data refresh failed:', e);
				}
				return;
			}
		}

		// Revoke old token only when starting fresh (not already in memory)
		// This handles page refresh: old token in storage but not in State
		await this._revokeOldToken();

		// Show SSL handshake stage UI
		this._showSSLHandshakeStage(container);

		try {
			// Step 1: Generate client fingerprint
			this._updateHandshakeStatus('正在生成客户端指纹...');
			const fingerprint = (PicAPI.Crypto && PicAPI.Crypto._initialized)
				? await PicAPI.Crypto.getFingerprint()
				: '';

			// Step 2: Collect HTTPS certificate info
			this._updateHandshakeStatus('正在获取HTTPS证书信息...');
			const certInfo = await this._getHTTPSCertificateInfo();

			// Step 3: Prepare and encrypt request data
			this._updateHandshakeStatus('正在加密请求数据...');
			const requestData = {
				fingerprint: fingerprint,
				device_info: {
					screen: screen.width + 'x' + screen.height,
					timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || '',
					language: navigator.language || ''
				}
			};

			// Add cert info only in HTTPS environment
			if (certInfo && certInfo.isSecure) {
				requestData.cert_info = certInfo;
			}

			// Step 4: Client-side AES-GCM encryption (double encryption layer)
			let body = requestData;
			const headers = {
				'Content-Type': 'application/json',
				'X-CSRF-Token': PicAPI.State?.csrfToken || ''
			};

			if (PicAPI.API && PicAPI.API._clientEncrypt) {
				const encrypted = await PicAPI.API._clientEncrypt(requestData);
				if (encrypted) {
					body = encrypted;
					headers['X-Client-Encrypted'] = '1';
				} else {
					headers['X-Client-Encrypted'] = '0';
				}
			}

			// Step 5: Request SSL token
			this._updateHandshakeStatus('正在请求SSL证书...');
			const res = await fetch('/api/admin/security/token', {
				method: 'POST',
				headers: headers,
				body: JSON.stringify(body)
			});

			const data = await res.json();
			if (!data.success && !data.token_id) {
				throw new Error(data.error || 'SSL握手失败');
			}

			this._updateHandshakeStatus('SSL证书验证成功，正在加载页面...');

			// Apply token response (state, watermark, renewal, etc.)
			this._applyTokenResponse(data);

			// Store cert info for renewal use
			this._certInfo = certInfo;
			this._fingerprint = fingerprint;

			// Load firewall configuration and admin list
			await this._loadFirewallConfig(container);
			this.loadAdmins();

			this._accessControlInitialized = true;

		} catch (error) {
			console.error('SSL握手失败:', error);
			this._showSSLHandshakeError(container, error.message || '连接失败');
		}
	},

	/**
	 * Revoke old token from encrypted storage before requesting new one (matching V1)
	 * @private
	 */
	async _revokeOldToken() {
		if (!PicAPI.EncryptedStorage) return;

		try {
			const savedTokenId = await PicAPI.EncryptedStorage.getItem('sec_token_id');
			if (savedTokenId) {
				// Notify server to revoke old token via sendBeacon (fire-and-forget)
				try {
					const payload = JSON.stringify({ token_id: savedTokenId });
					navigator.sendBeacon(
						'/api/admin/security/token/revoke',
						new Blob([payload], { type: 'application/json' })
					);
				} catch (e) {
					// Ignore beacon failure
				}
			}
		} catch (e) {
			console.warn('Failed to load old token for revocation:', e);
		}

		// Clear stored token data
		PicAPI.EncryptedStorage.removeItem('sec_token_id');
		PicAPI.EncryptedStorage.removeItem('sec_token');
	},

	/**
	 * Show SSL handshake progress stage UI
	 * @param {HTMLElement} container
	 * @private
	 */
	_showSSLHandshakeStage(container) {
		if (!container) return;
		container.innerHTML =
			'<div id="ssl-handshake-stage" class="glass-card" style="display:flex;flex-direction:column;align-items:center;justify-content:center;padding:60px 24px;gap:16px;">' +
			'<div class="skeleton" style="width:40px;height:40px;border-radius:50%;animation:pulse 1.5s infinite;"></div>' +
			'<div id="ssl-handshake-status" style="font-size:14px;color:var(--md-on-surface-variant);">正在初始化安全连接...</div>' +
			'</div>';
	},

	/**
	 * Update SSL handshake status text
	 * @param {string} text
	 * @private
	 */
	_updateHandshakeStatus(text) {
		const el = document.getElementById('ssl-handshake-status');
		if (el) el.textContent = text;
	},

	/**
	 * Show SSL handshake error with retry button
	 * @param {HTMLElement} container
	 * @param {string} message
	 * @private
	 */
	_showSSLHandshakeError(container, message) {
		if (!container) return;
		container.innerHTML =
			'<div class="glass-card" style="text-align:center;padding:48px 24px;">' +
			'<svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="var(--md-error)" stroke-width="2" style="margin-bottom:16px;">' +
			'<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>' +
			'<h3 style="color:var(--md-error);margin:0 0 8px;">SSL握手失败</h3>' +
			'<p style="color:var(--on-surface-variant);margin:0 0 24px;">' + PicAPI.Utils.escapeHtml(message) + '</p>' +
			'<button class="btn btn-primary" id="ssl-handshake-retry-btn">重试</button>' +
			'</div>';

		const retryBtn = document.getElementById('ssl-handshake-retry-btn');
		if (retryBtn) {
			retryBtn.addEventListener('click', function() {
				PicAPI.Security.initAccessControl();
			});
		}
	},

	/**
	 * Collect HTTPS certificate and connection info (matching V1 getHTTPSCertificateInfo)
	 * @returns {Promise<Object>} certificate info object
	 * @private
	 */
	async _getHTTPSCertificateInfo() {
		const certInfo = {
			protocol: window.location.protocol,
			isSecure: window.location.protocol === 'https:',
			host: window.location.host,
			port: window.location.port || (window.location.protocol === 'https:' ? '443' : '80')
		};

		try {
			// TLS info via Performance API
			if (typeof performance !== 'undefined' && performance.getEntriesByType) {
				const perfEntries = performance.getEntriesByType('navigation');
				if (perfEntries && perfEntries.length > 0) {
					certInfo.nextHopProtocol = perfEntries[0].nextHopProtocol || '';
				}
			}

			// CSP meta tag
			const cspMeta = document.querySelector('meta[http-equiv="Content-Security-Policy"]');
			certInfo.csp = cspMeta ? cspMeta.content : '';

			// Generate random certificate fingerprint
			const randomBytes = new Uint8Array(32);
			crypto.getRandomValues(randomBytes);

			const uniqueStr = Date.now().toString() + Math.random().toString() + Array.from(randomBytes).join('');

			if (window.crypto && window.crypto.subtle) {
				const encoded = new TextEncoder().encode(uniqueStr);
				const hashBuffer = await crypto.subtle.digest('SHA-256', encoded);
				const hashArray = Array.from(new Uint8Array(hashBuffer));
				certInfo.fingerprint = hashArray.map(function(b) { return b.toString(16).padStart(2, '0'); }).join('');
			} else {
				certInfo.fingerprint = Array.from(randomBytes).map(function(b) { return b.toString(16).padStart(2, '0'); }).join('');
			}
		} catch (e) {
			certInfo.fingerprint = '';
		}

		return certInfo;
	},

	/**
	 * Apply token response data to state, UI, and start renewal
	 * @param {Object} tokenRes - server token response
	 * @private
	 */
	_applyTokenResponse(tokenRes) {
		if (!tokenRes || !tokenRes.token_id) return;

		this.currentTokenId = tokenRes.token_id;
		PicAPI.State.securityTokenId = tokenRes.token_id;
		PicAPI.State.securityToken = tokenRes.token || '';

		// Store token encrypted
		if (PicAPI.EncryptedStorage) {
			PicAPI.EncryptedStorage.setItem('sec_token_id', tokenRes.token_id);
			PicAPI.EncryptedStorage.setItem('sec_token', tokenRes.token || '');
		}

		// Update token detail panel
		if (PicAPI.TokenDetail) {
			const expTime = tokenRes.expires_at
				? tokenRes.expires_at * 1000
				: Date.now() + 3600000;
			const issuedTime = tokenRes.issued_at
				? tokenRes.issued_at * 1000
				: Date.now();
			PicAPI.State.tokenExpirationTime = expTime;
			PicAPI.TokenDetail.update({
				tokenId: tokenRes.token_id,
				issuedTime: issuedTime,
				expirationTime: expTime
			});
		}

		// Show and protect watermark
		if (PicAPI.SecurityWatermark) {
			PicAPI.SecurityWatermark.generate(tokenRes.token_id);
			PicAPI.SecurityWatermark.show();
			PicAPI.SecurityWatermark.protect();
			PicAPI.SecurityWatermark.setupResize(tokenRes.token_id);
		}

		// Start token auto-renewal
		this._setupTokenRenewal();
	},

	/**
	 * Load and render firewall configuration
	 * Fetches banned IPs and firewall config from separate endpoints
	 * @private
	 */
	async _loadFirewallConfig(container) {
		try {
			const [bannedRes, configRes, lbRes, siteRes] = await Promise.all([
				PicAPI.API.get('/api/admin/firewall/banned').catch((e) => {
					console.error('Load banned IPs failed:', e);
					return null;
				}),
				PicAPI.API.get('/api/admin/firewall/config').catch((e) => {
					console.error('Load firewall config failed:', e);
					return null;
				}),
				PicAPI.API.get('/api/admin/load-balancer').catch(() => null),
				PicAPI.API.get('/api/admin/site-config').catch(() => null)
			]);

			const data = {
				rules: bannedRes?.banned_ips || [],
				config: configRes?.config || {},
				lb: lbRes?.data || { enabled: false, strategy: 'weighted-round-robin', nodes: [] },
				forceSecure: siteRes?.force_secure || false
			};
			this._firewallData = data;
			this._renderAccessControl(container, data);
		} catch (error) {
			console.error('Load firewall config failed:', error);
			container.innerHTML = '<div class="glass-card" style="padding:24px;"><p style="color:var(--md-error);">无法加载防火墙配置</p><button class="btn btn-primary" id="fw-retry-btn" style="margin-top:12px;">重试</button></div>';
			const retryBtn = document.getElementById('fw-retry-btn');
			if (retryBtn) {
				retryBtn.addEventListener('click', () => this._loadFirewallConfig(container));
			}
		}
	},

	/**
	 * Render firewall configuration panel with all editable fields
	 * @private
	 */
	_renderConfigPanel(config) {
		const c = config || {};
		const esc = PicAPI.Utils.escapeHtml;

		// Helper: render a number input row
		const numInput = (id, label, value, min, max, unit) => {
			const val = (value !== undefined && value !== null) ? value : '';
			return '<div class="fw-cfg-row">' +
				'<label class="fw-cfg-label" for="' + id + '">' + esc(label) + '</label>' +
				'<div class="fw-cfg-input-wrap">' +
				'<input type="number" id="' + id + '" class="md-input fw-cfg-input" value="' + val + '"' +
				' min="' + (min || 0) + '" max="' + (max || 99999) + '">' +
				(unit ? '<span class="fw-cfg-unit">' + esc(unit) + '</span>' : '') +
				'</div></div>';
		};

		// Helper: render a toggle switch row
		const toggleInput = (id, label, checked) => {
			return '<div class="fw-cfg-row">' +
				'<label class="fw-cfg-label">' + esc(label) + '</label>' +
				'<label class="toggle-switch">' +
				'<input type="checkbox" id="' + id + '"' + (checked ? ' checked' : '') + '>' +
				'<span class="toggle-slider"></span>' +
				'</label></div>';
		};

		let html = '';

		// Section: 速率限制
		html += '<div class="fw-cfg-group">' +
			'<div class="fw-cfg-group-title">速率限制</div>' +
			'<div class="fw-cfg-group-body">' +
			numInput('fw-cfg-guest-rate-limit', '访客速率限制', c.guest_rate_limit, 1, 9999, 'req/min') +
			numInput('fw-cfg-user-rate-limit', '用户速率限制', c.user_rate_limit, 1, 9999, 'req/min') +
			numInput('fw-cfg-heavy-rate-limit', '重操作速率限制', c.heavy_rate_limit, 1, 9999, 'req/min') +
			numInput('fw-cfg-upload-rate-limit', '上传速率限制', c.upload_rate_limit, 1, 9999, 'req/min') +
			'</div></div>';

		// Section: 登录保护
		html += '<div class="fw-cfg-group">' +
			'<div class="fw-cfg-group-title">登录保护</div>' +
			'<div class="fw-cfg-group-body">' +
			numInput('fw-cfg-login-max-attempts', '最大尝试次数', c.login_max_attempts, 1, 100, '次') +
			numInput('fw-cfg-login-lockout-time', '锁定时长', c.login_lockout_time, 1, 86400, '秒') +
			'</div></div>';

		// Section: 自动封禁
		html += '<div class="fw-cfg-group">' +
			'<div class="fw-cfg-group-title">自动封禁</div>' +
			'<div class="fw-cfg-group-body">' +
			numInput('fw-cfg-auto-ban-threshold', '封禁阈值', c.auto_ban_threshold, 1, 99999, '次') +
			numInput('fw-cfg-auto-ban-duration', '封禁时长', c.auto_ban_duration, 1, 2592000, '秒') +
			numInput('fw-cfg-suspicious-threshold', '可疑阈值', c.suspicious_threshold, 1, 99999, '次') +
			numInput('fw-cfg-suspicious-window', '检测窗口', c.suspicious_window, 1, 86400, '秒') +
			'</div></div>';

		// Section: 功能开关
		html += '<div class="fw-cfg-group">' +
			'<div class="fw-cfg-group-title">功能开关</div>' +
			'<div class="fw-cfg-group-body">' +
			toggleInput('fw-cfg-enabled', '防火墙启用', c.enabled !== false) +
			toggleInput('fw-cfg-rate-limit-enabled', '速率限制启用', c.rate_limit_enabled !== false) +
			toggleInput('fw-cfg-auto-ban-enabled', '自动封禁启用', c.auto_ban_enabled !== false) +
			toggleInput('fw-cfg-suspicious-detection-enabled', '可疑检测启用', c.suspicious_detection_enabled !== false) +
			'</div></div>';

		// Token validity
		html += '<div class="fw-cfg-group">' +
			'<div class="fw-cfg-group-title">令牌设置</div>' +
			'<div class="fw-cfg-group-body">' +
			numInput('fw-cfg-token-validity', '令牌有效期', c.token_validity_minutes, 1, 1440, '分钟') +
			'</div></div>';

		// IP whitelist
		const whitelist = Array.isArray(c.ip_whitelist) ? c.ip_whitelist : [];
		html += '<div class="fw-cfg-group">' +
			'<div class="fw-cfg-group-title">IP 白名单</div>' +
			'<div class="fw-cfg-group-body">' +
			'<div class="fw-cfg-row">' +
			'<input type="text" id="fw-cfg-whitelist-input" class="md-input" placeholder="输入 IP 地址" style="flex:1;">' +
			'<button class="btn btn-sm" id="fw-cfg-whitelist-add-btn">添加</button>' +
			'</div>' +
			'<div id="fw-cfg-whitelist-tags" class="fw-cfg-ip-tags">' +
			whitelist.map(ip => this._renderIPTag(ip, 'whitelist')).join('') +
			'</div>' +
			'</div></div>';

		// IP blacklist
		const blacklist = Array.isArray(c.ip_blacklist) ? c.ip_blacklist : [];
		html += '<div class="fw-cfg-group">' +
			'<div class="fw-cfg-group-title">IP 黑名单 (永久封禁)</div>' +
			'<div class="fw-cfg-group-body">' +
			'<div class="fw-cfg-row">' +
			'<input type="text" id="fw-cfg-blacklist-input" class="md-input" placeholder="输入 IP 地址" style="flex:1;">' +
			'<button class="btn btn-sm" id="fw-cfg-blacklist-add-btn">添加</button>' +
			'</div>' +
			'<div id="fw-cfg-blacklist-tags" class="fw-cfg-ip-tags">' +
			blacklist.map(ip => this._renderIPTag(ip, 'blacklist')).join('') +
			'</div>' +
			'</div></div>';

		// Action buttons
		html += '<div class="fw-cfg-actions">' +
			'<button class="btn btn-primary" id="fw-cfg-save-btn">保存配置</button>' +
			'<button class="btn" id="fw-cfg-reset-btn">恢复默认</button>' +
			'<button class="btn" id="fw-cfg-export-btn">导出配置</button>' +
			'<button class="btn" id="fw-cfg-import-btn">导入配置</button>' +
			'<input type="file" id="fw-cfg-import-file" accept=".json" style="display:none;">' +
			'</div>';

		return html;
	},

	/**
	 * Render a removable IP tag chip
	 * @param {string} ip
	 * @param {string} listType - 'whitelist' or 'blacklist'
	 * @returns {string}
	 * @private
	 */
	_renderIPTag(ip, listType) {
		const esc = PicAPI.Utils.escapeHtml;
		return '<span class="fw-cfg-ip-tag" data-ip="' + esc(ip) + '" data-list="' + listType + '">' +
			esc(ip) +
			'<span class="fw-cfg-ip-tag-remove" title="移除">x</span>' +
			'</span>';
	},

	/**
	 * Render access control panel
	 * @private
	 */
	_renderAccessControl(container, data) {
		const rules = data?.rules || [];
		const config = data?.config || {};

		// Helper: format remaining ban duration from server data
		const formatRemaining = (rule) => {
			// Server provides 'remaining' in seconds directly
			if (typeof rule.remaining === 'number') {
				if (rule.remaining <= 0) return '已过期';
				const hours = Math.floor(rule.remaining / 3600);
				const mins = Math.floor((rule.remaining % 3600) / 60);
				if (hours > 0) return hours + '小时' + mins + '分钟';
				if (mins > 0) return mins + '分钟';
				return rule.remaining + '秒';
			}
			// Fallback: compute from expires_at string
			if (rule.expires_at) {
				const expTime = new Date(rule.expires_at).getTime();
				if (isNaN(expTime)) return '-';
				const diff = expTime - Date.now();
				if (diff <= 0) return '已过期';
				const hours = Math.floor(diff / 3600000);
				const mins = Math.floor((diff % 3600000) / 60000);
				if (hours > 0) return hours + '小时' + mins + '分钟';
				if (mins > 0) return mins + '分钟';
				return Math.floor(diff / 1000) + '秒';
			}
			return '-';
		};

		const lb = data?.lb || { enabled: false, strategy: 'weighted-round-robin', nodes: [] };
		const forceSecure = data?.forceSecure || false;

		container.innerHTML = `
			${this._renderLoadBalancerPanel(lb, forceSecure)}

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
						<div class="firewall-status-value" style="color:${config.enabled !== false ? 'var(--md-success)' : 'var(--md-error)'};">${config.enabled !== false ? '运行中' : '已禁用'}</div>
					</div>
					<div class="firewall-status-item">
						<div class="firewall-status-label">封禁 IP 数</div>
						<div class="firewall-status-value">${rules.length}</div>
					</div>
					<div class="firewall-status-item">
						<div class="firewall-status-label">速率限制</div>
						<div class="firewall-status-value">${config.guest_rate_limit || config.rate_limit || 60} req/min</div>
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
					<input type="text" id="ban-ip-input" class="md-input" placeholder="IP 地址" style="flex:2;">
					<input type="number" id="ban-ip-duration" class="md-input" placeholder="时长(秒)" value="3600" min="1" max="2592000" style="flex:1;">
					<input type="text" id="ban-ip-reason" class="md-input" placeholder="封禁原因(可选)" style="flex:2;">
					<button class="btn btn-primary" id="ban-ip-btn">封禁</button>
				</div>

				<div class="table-container">
					<table>
						<thead><tr><th>IP 地址</th><th>封禁原因</th><th>封禁时间</th><th>剩余时长</th><th>操作</th></tr></thead>
						<tbody id="banned-ips-tbody">
							${rules.length === 0 ? '<tr><td colspan="5" style="text-align:center;color:var(--on-surface-variant);">暂无封禁记录</td></tr>' : rules.map(r => `
								<tr>
									<td>${PicAPI.Utils.escapeHtml(r.ip || '')}</td>
									<td>${PicAPI.Utils.escapeHtml(r.reason || '-')}</td>
									<td>${r.banned_at || r.created_at || '-'}</td>
									<td>${formatRemaining(r)}</td>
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
						<h3>防火墙配置</h3>
					</div>
				</div>
				<div id="fw-config-panel">
					${this._renderConfigPanel(config)}
				</div>
			</div>

			<div class="glass-card section-card">
				<div class="section-card-header">
					<div class="section-card-title">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
						<h3>管理员管理</h3>
					</div>
					<button class="btn btn-sm btn-primary" id="add-admin-btn">添加管理员</button>
				</div>
				<div id="admin-table-container">
					<div style="text-align:center;padding:20px;"><div class="skeleton" style="width:120px;height:16px;margin:0 auto;border-radius:var(--radius-sm);"></div></div>
				</div>
			</div>

			<div class="glass-card section-card">
				<div class="section-card-header">
					<div class="section-card-title">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/><circle cx="12" cy="12" r="2"/></svg>
						<h3>访问统计</h3>
					</div>
					<div style="display:flex;align-items:center;gap:8px;">
						<select id="stats-period" class="md-select" style="min-width:100px;">
							<option value="today">今天</option>
							<option value="yesterday">昨天</option>
							<option value="week" selected>近7天</option>
							<option value="month">近30天</option>
							<option value="all">全部</option>
						</select>
						<button class="btn btn-sm" id="stats-refresh-btn">刷新</button>
					</div>
				</div>
				<div id="stats-summary-cards" class="firewall-status-grid" style="margin-bottom:16px;">
					<div class="firewall-status-item">
						<div class="firewall-status-label">总请求数</div>
						<div class="firewall-status-value" id="stats-total" style="color:var(--md-primary);">-</div>
					</div>
					<div class="firewall-status-item">
						<div class="firewall-status-label">独立IP数</div>
						<div class="firewall-status-value" id="stats-ips" style="color:var(--md-primary);">-</div>
					</div>
					<div class="firewall-status-item">
						<div class="firewall-status-label">命中图片数</div>
						<div class="firewall-status-value" id="stats-images" style="color:var(--md-primary);">-</div>
					</div>
				</div>
				<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px;">
					<div class="fw-cfg-group">
						<div class="fw-cfg-group-title">端点分布</div>
						<div id="stats-endpoints" class="fw-cfg-group-body" style="font-size:13px;color:var(--md-on-surface-variant);">加载中...</div>
					</div>
					<div class="fw-cfg-group">
						<div class="fw-cfg-group-title">每日趋势</div>
						<div id="stats-trend" class="fw-cfg-group-body" style="font-size:13px;color:var(--md-on-surface-variant);">加载中...</div>
					</div>
				</div>
				<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;margin-bottom:16px;">
					<div class="fw-cfg-group">
						<div class="fw-cfg-group-title">浏览器/客户端</div>
						<div id="stats-browsers" class="fw-cfg-group-body" style="font-size:13px;">加载中...</div>
					</div>
					<div class="fw-cfg-group">
						<div class="fw-cfg-group-title">设备类型</div>
						<div id="stats-devices" class="fw-cfg-group-body" style="font-size:13px;">加载中...</div>
					</div>
					<div class="fw-cfg-group">
						<div class="fw-cfg-group-title">来源网站</div>
						<div id="stats-referers" class="fw-cfg-group-body" style="font-size:13px;">加载中...</div>
					</div>
				</div>
				<div class="fw-cfg-group">
					<div class="fw-cfg-group-title">热门IP</div>
					<div class="table-container">
						<table id="stats-top-ips-table">
							<thead><tr><th>IP</th><th>请求数</th><th>客户端</th></tr></thead>
							<tbody><tr><td colspan="3" style="text-align:center;color:var(--md-on-surface-variant);">加载中...</td></tr></tbody>
						</table>
					</div>
				</div>
			</div>

			<div class="glass-card section-card">
				<div class="section-card-header">
					<div class="section-card-title">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
						<h3>访问日志</h3>
					</div>
					<div style="display:flex;align-items:center;gap:8px;">
						<div id="stats-logs-pagination" style="display:flex;align-items:center;gap:4px;"></div>
						<button class="btn btn-sm btn-danger" id="stats-cleanup-btn">清理过期日志</button>
					</div>
				</div>
				<div class="table-container" style="max-height:400px;overflow-y:auto;">
					<table id="stats-logs-table">
						<thead><tr><th>时间</th><th>分类</th><th>端点</th><th>类型</th><th>IP</th><th>客户端</th><th class="mobile-hide">来源</th></tr></thead>
						<tbody><tr><td colspan="7" style="text-align:center;color:var(--md-on-surface-variant);">加载中...</td></tr></tbody>
					</table>
				</div>
			</div>
		`;

		// Bind events via addEventListener (CSP-safe, no inline handlers)
		const banBtn = document.getElementById('ban-ip-btn');
		if (banBtn) {
			banBtn.addEventListener('click', () => PicAPI.Security.banIp());
		}

		const saveCfgBtn = document.getElementById('fw-cfg-save-btn');
		if (saveCfgBtn) {
			saveCfgBtn.addEventListener('click', () => PicAPI.Security.saveFirewallConfig());
		}

		const resetCfgBtn = document.getElementById('fw-cfg-reset-btn');
		if (resetCfgBtn) {
			resetCfgBtn.addEventListener('click', () => PicAPI.Security.resetFirewallConfig());
		}

		// Bind IP whitelist/blacklist events
		this._bindIPListEvents();

		// Bind export/import events
		this._bindConfigIOEvents();

		const addAdminBtn = document.getElementById('add-admin-btn');
		if (addAdminBtn) {
			addAdminBtn.addEventListener('click', () => {
				if (PicAPI.UI && PicAPI.UI.showModal) {
					PicAPI.UI.showModal('adminUserModal');
				}
			});
		}

		const unbanBtns = container.querySelectorAll('[data-unban-ip]');
		for (let i = 0; i < unbanBtns.length; i++) {
			const btn = unbanBtns[i];
			const ip = btn.getAttribute('data-unban-ip');
			btn.addEventListener('click', () => PicAPI.Security.unbanIp(ip));
		}

		// Bind load balancer events
		this._bindLoadBalancerEvents();

		// Bind access stats/logs events and load data
		this._bindAccessStatsEvents();
		this._loadAccessStats();
	},

	/**
	 * Render load balancer / CDN settings panel
	 * @private
	 */
	_renderLoadBalancerPanel(lb, forceSecure) {
		const esc = PicAPI.Utils.escapeHtml;
		const enabled = lb?.enabled || false;
		const strategy = lb?.strategy || 'weighted-round-robin';
		const nodes = Array.isArray(lb?.nodes) ? lb.nodes : [];
		const isForceSecure = forceSecure || false;

		// Build node rows
		let nodeRows = '';
		if (nodes.length === 0) {
			nodeRows = '<div class="lb-empty-hint">暂无节点，点击下方按钮添加</div>';
		} else {
			nodeRows = nodes.map((n, i) => this._renderNodeRow(n, i)).join('');
		}

		return `
			<div class="glass-card section-card">
				<div class="section-card-header">
					<div class="section-card-title">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M12 2v4m0 12v4m-7.07-15.07l2.83 2.83m8.48 8.48l2.83 2.83M2 12h4m12 0h4M4.93 19.07l2.83-2.83m8.48-8.48l2.83-2.83"/></svg>
						<h3>负载均衡 / CDN</h3>
					</div>
					<div style="display:flex;align-items:center;gap:12px;">
						<span class="lb-status-badge ${enabled ? 'lb-status-on' : 'lb-status-off'}">${enabled ? '已启用' : '已关闭'}</span>
					</div>
				</div>

				<div class="lb-panel">
					<div class="fw-cfg-group" style="margin-bottom:16px;">
						<div class="fw-cfg-group-title">站点 CDN 保护</div>
						<p class="lb-desc">当网站本身使用 CDN（如 Cloudflare）时，开启此选项强制所有图片走安全模式，防止 CDN 缓存文件直链。</p>
						<div class="fw-cfg-row">
							<label class="fw-cfg-label">强制安全模式</label>
							<label class="toggle-switch">
								<input type="checkbox" id="lb-force-secure" ${isForceSecure ? 'checked' : ''}>
								<span class="toggle-slider"></span>
							</label>
						</div>
					</div>

					<div class="lb-mode-tabs">
						<button class="btn btn-sm lb-mode-tab ${strategy !== 'cdn' ? 'active' : ''}" data-lb-mode="proxy">反向代理</button>
						<button class="btn btn-sm lb-mode-tab ${strategy === 'cdn' ? 'active' : ''}" data-lb-mode="cdn">CDN 模式</button>
					</div>

					<div id="lb-proxy-panel" class="lb-mode-panel" style="${strategy === 'cdn' ? 'display:none;' : ''}">
						<p class="lb-desc">反向代理模式：由本服务器从后端节点获取图片并转发给客户端，真实源地址完全隐藏。</p>

						<div class="fw-cfg-group">
							<div class="fw-cfg-group-title">基本设置</div>
							<div class="fw-cfg-group-body">
							<div class="fw-cfg-row">
								<label class="fw-cfg-label">启用负载均衡</label>
								<label class="toggle-switch">
									<input type="checkbox" id="lb-enabled" ${enabled && strategy !== 'cdn' ? 'checked' : ''}>
									<span class="toggle-slider"></span>
								</label>
							</div>
							<div class="fw-cfg-row">
								<label class="fw-cfg-label" for="lb-strategy">调度策略</label>
								<div class="fw-cfg-input-wrap">
									<select id="lb-strategy" class="md-select lb-select">
										<option value="weighted-round-robin" ${strategy === 'weighted-round-robin' ? 'selected' : ''}>加权轮询</option>
										<option value="random" ${strategy === 'random' ? 'selected' : ''}>加权随机</option>
										<option value="ip-hash" ${strategy === 'ip-hash' ? 'selected' : ''}>IP 哈希（会话保持）</option>
									</select>
								</div>
							</div>
							</div>
						</div>

						<div class="fw-cfg-group">
							<div class="fw-cfg-group-title">后端节点</div>
							<div id="lb-nodes-list">
								${nodeRows}
							</div>
							<button class="btn btn-sm" id="lb-add-node-btn" style="margin-top:8px;">+ 添加节点</button>
						</div>

						<div class="fw-cfg-group">
							<div class="fw-cfg-group-title">高级设置</div>
							<div class="fw-cfg-group-body">
							<div class="fw-cfg-row">
								<label class="fw-cfg-label">连接超时</label>
								<div class="fw-cfg-input-wrap">
									<span class="fw-cfg-unit" style="margin-right:0;">3 秒（固定）</span>
								</div>
							</div>
							<div class="fw-cfg-row">
								<label class="fw-cfg-label">传输超时</label>
								<div class="fw-cfg-input-wrap">
									<span class="fw-cfg-unit" style="margin-right:0;">10 秒（固定）</span>
								</div>
							</div>
							<div class="fw-cfg-row">
								<label class="fw-cfg-label">故障恢复</label>
								<div class="fw-cfg-input-wrap">
									<span class="fw-cfg-unit" style="margin-right:0;">60 秒后自动恢复</span>
								</div>
							</div>
							<div class="fw-cfg-row">
								<label class="fw-cfg-label">失败重试</label>
								<div class="fw-cfg-input-wrap">
									<span class="fw-cfg-unit" style="margin-right:0;">最多 3 个不同节点</span>
								</div>
							</div>
							</div>
						</div>

						<div class="lb-node-status-section" id="lb-node-status" style="${nodes.length === 0 ? 'display:none;' : ''}">
							<div class="fw-cfg-group-title">节点状态</div>
							<div class="lb-node-status-grid">
								${nodes.map(n => {
									const healthy = n.healthy !== false;
									return '<div class="lb-node-status-item">' +
										'<span class="lb-node-dot ' + (healthy ? 'lb-dot-ok' : 'lb-dot-fail') + '"></span>' +
										'<span class="lb-node-status-name">' + esc(n.name || n.url || '') + '</span>' +
										'<span class="lb-node-status-tag">' + (healthy ? '正常' : '异常') + '</span>' +
										(n.fail_count > 0 ? '<span class="lb-node-fail-count">失败 ' + n.fail_count + ' 次</span>' : '') +
										'</div>';
								}).join('')}
							</div>
						</div>
					</div>

					<div id="lb-cdn-panel" class="lb-mode-panel" style="${strategy !== 'cdn' ? 'display:none;' : ''}">
						<p class="lb-desc">CDN 模式：消费一次性 token 后跳转到 CDN 节点的 token URL，终点链接同样为一次性，防止刷流量。</p>
						<p class="lb-desc lb-desc-warn">要求：CDN 节点必须部署相同的 PicAPI 程序，且各节点 storage/.secret_key 文件内容一致。</p>

						<div class="fw-cfg-group">
							<div class="fw-cfg-group-title">基本设置</div>
							<div class="fw-cfg-group-body">
							<div class="fw-cfg-row">
								<label class="fw-cfg-label">启用 CDN</label>
								<label class="toggle-switch">
									<input type="checkbox" id="lb-cdn-enabled" ${enabled && strategy === 'cdn' ? 'checked' : ''}>
									<span class="toggle-slider"></span>
								</label>
							</div>
							</div>
						</div>

						<div class="fw-cfg-group">
							<div class="fw-cfg-group-title">CDN 节点</div>
							<div id="lb-cdn-nodes-list">
								${nodes.length === 0 ? '<div class="lb-empty-hint">暂无 CDN 节点</div>' : nodes.map((n, i) => this._renderNodeRow(n, i)).join('')}
							</div>
							<button class="btn btn-sm" id="lb-cdn-add-node-btn" style="margin-top:8px;">+ 添加 CDN 节点</button>
						</div>
					</div>

					<div class="fw-cfg-actions">
						<button class="btn btn-primary" id="lb-save-btn">保存配置</button>
					</div>
				</div>
			</div>
		`;
	},

	/**
	 * Render a single node row
	 * @private
	 */
	_renderNodeRow(node, index) {
		const esc = PicAPI.Utils.escapeHtml;
		const name = node?.name || '';
		const url = node?.url || '';
		const weight = node?.weight || 1;

		return '<div class="lb-node-row" data-node-index="' + index + '">' +
			'<input type="text" class="md-input lb-node-name" placeholder="名称" value="' + esc(name) + '">' +
			'<input type="text" class="md-input lb-node-url" placeholder="https://cdn.example.com" value="' + esc(url) + '">' +
			'<input type="number" class="md-input lb-node-weight" placeholder="权重" value="' + weight + '" min="1" max="100">' +
			'<button class="btn btn-sm btn-danger lb-node-remove-btn" title="删除">✕</button>' +
			'</div>';
	},

	/**
	 * Bind load balancer panel events
	 * @private
	 */
	_bindLoadBalancerEvents() {
		// Mode tabs
		const tabs = document.querySelectorAll('.lb-mode-tab');
		for (let i = 0; i < tabs.length; i++) {
			tabs[i].addEventListener('click', (e) => {
				const mode = e.currentTarget.getAttribute('data-lb-mode');
				this._switchLbMode(mode);
			});
		}

		// Add node buttons
		const addBtn = document.getElementById('lb-add-node-btn');
		if (addBtn) {
			addBtn.addEventListener('click', () => this._addNodeRow('lb-nodes-list'));
		}
		const cdnAddBtn = document.getElementById('lb-cdn-add-node-btn');
		if (cdnAddBtn) {
			cdnAddBtn.addEventListener('click', () => this._addNodeRow('lb-cdn-nodes-list'));
		}

		// Remove node buttons (delegate)
		this._bindRemoveNodeButtons();

		// Save button
		const saveBtn = document.getElementById('lb-save-btn');
		if (saveBtn) {
			saveBtn.addEventListener('click', () => this.saveLoadBalancerConfig());
		}
	},

	/**
	 * Switch between proxy and CDN mode tabs
	 * @private
	 */
	_switchLbMode(mode) {
		const tabs = document.querySelectorAll('.lb-mode-tab');
		for (let i = 0; i < tabs.length; i++) {
			const tab = tabs[i];
			if (tab.getAttribute('data-lb-mode') === mode) {
				tab.classList.add('active');
			} else {
				tab.classList.remove('active');
			}
		}

		const proxyPanel = document.getElementById('lb-proxy-panel');
		const cdnPanel = document.getElementById('lb-cdn-panel');
		if (proxyPanel) proxyPanel.style.display = mode === 'proxy' ? '' : 'none';
		if (cdnPanel) cdnPanel.style.display = mode === 'cdn' ? '' : 'none';
	},

	/**
	 * Add a new empty node row
	 * @private
	 */
	_addNodeRow(containerId) {
		const container = document.getElementById(containerId);
		if (!container) return;

		// Remove empty hint if present
		const hint = container.querySelector('.lb-empty-hint');
		if (hint) hint.remove();

		const index = container.querySelectorAll('.lb-node-row').length;
		const html = this._renderNodeRow({ name: '', url: '', weight: 1 }, index);
		container.insertAdjacentHTML('beforeend', html);
		this._bindRemoveNodeButtons();
	},

	/**
	 * Bind remove buttons on all node rows
	 * @private
	 */
	_bindRemoveNodeButtons() {
		const btns = document.querySelectorAll('.lb-node-remove-btn');
		for (let i = 0; i < btns.length; i++) {
			const btn = btns[i];
			if (btn._lbBound) continue;
			btn._lbBound = true;
			btn.addEventListener('click', (e) => {
				const row = e.currentTarget.closest('.lb-node-row');
				if (row) row.remove();
			});
		}
	},

	/**
	 * Collect nodes from a container
	 * @private
	 */
	_collectNodes(containerId) {
		const container = document.getElementById(containerId);
		if (!container) return [];

		const rows = container.querySelectorAll('.lb-node-row');
		const nodes = [];
		for (let i = 0; i < rows.length; i++) {
			const row = rows[i];
			const name = (row.querySelector('.lb-node-name')?.value || '').trim();
			const url = (row.querySelector('.lb-node-url')?.value || '').trim();
			const weight = parseInt(row.querySelector('.lb-node-weight')?.value || '1', 10);

			if (!url) continue;
			nodes.push({
				name: name || ('node-' + (i + 1)),
				url: url,
				weight: isNaN(weight) || weight < 1 ? 1 : Math.min(weight, 100)
			});
		}
		return nodes;
	},

	/**
	 * Save load balancer configuration
	 */
	async saveLoadBalancerConfig() {
		// Determine active mode
		const cdnPanel = document.getElementById('lb-cdn-panel');
		const isCdnMode = cdnPanel && cdnPanel.style.display !== 'none';

		let enabled = false;
		let strategy = 'weighted-round-robin';
		let nodes = [];

		if (isCdnMode) {
			const cdnEnabledEl = document.getElementById('lb-cdn-enabled');
			enabled = cdnEnabledEl ? cdnEnabledEl.checked : false;
			strategy = 'cdn';
			nodes = this._collectNodes('lb-cdn-nodes-list');
		} else {
			const enabledEl = document.getElementById('lb-enabled');
			enabled = enabledEl ? enabledEl.checked : false;
			const strategyEl = document.getElementById('lb-strategy');
			strategy = strategyEl ? strategyEl.value : 'weighted-round-robin';
			nodes = this._collectNodes('lb-nodes-list');
		}

		// Validate URLs
		for (let i = 0; i < nodes.length; i++) {
			if (!/^https?:\/\//i.test(nodes[i].url)) {
				PicAPI.UI.showToast('节点 ' + (i + 1) + ' URL 必须以 http:// 或 https:// 开头', 'error');
				return;
			}
		}

		if (enabled && nodes.length === 0) {
			PicAPI.UI.showToast('启用负载均衡需要至少添加一个节点', 'error');
			return;
		}

		// Read force_secure toggle
		const forceSecureEl = document.getElementById('lb-force-secure');
		const forceSecure = forceSecureEl ? forceSecureEl.checked : false;

		try {
			await PicAPI.API.post('/api/admin/load-balancer', {
				enabled: enabled,
				strategy: strategy,
				nodes: nodes,
				force_secure: forceSecure
			});
			PicAPI.UI.showToast('负载均衡配置已保存', 'success');
			// Refresh to show updated status
			this.initAccessControl();
		} catch (error) {
			console.error('Save LB config failed:', error);
			PicAPI.UI.showToast('保存失败: ' + (error?.message || '未知错误'), 'error');
		}
	},

	/**
	 * Ban an IP address from inline form
	 * Validates IP format, duration range, and sends to API
	 */
	async banIp() {
		const ipInput = document.getElementById('ban-ip-input');
		const durInput = document.getElementById('ban-ip-duration');
		const reasonInput = document.getElementById('ban-ip-reason');
		if (!ipInput) return;

		const ip = ipInput.value.trim();
		if (!ip) {
			PicAPI.UI.showToast('请输入 IP 地址', 'error');
			return;
		}

		// Validate IP format
		const IPV4_RE = /^(\d{1,3}\.){3}\d{1,3}$/;
		const IPV6_RE = /^([0-9a-fA-F]{0,4}:){2,7}[0-9a-fA-F]{0,4}$/;
		if (!IPV4_RE.test(ip) && !IPV6_RE.test(ip)) {
			PicAPI.UI.showToast('IP 地址格式无效', 'error');
			return;
		}

		// Validate IPv4 octets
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

		// Parse and validate duration
		const MAX_BAN_DURATION = 2592000; // 30 days
		const duration = parseInt(durInput?.value || '3600', 10);
		if (isNaN(duration) || duration < 1 || duration > MAX_BAN_DURATION) {
			PicAPI.UI.showToast('封禁时长需在 1 - ' + MAX_BAN_DURATION + ' 秒之间', 'error');
			if (durInput) durInput.focus();
			return;
		}

		const reason = (reasonInput?.value || '').trim();

		try {
			const payload = { ip: ip, duration: duration };
			if (reason) {
				payload.reason = reason;
			}

			const data = await PicAPI.API.post('/api/admin/firewall/ban', payload);
			if (data.success || data.message) {
				PicAPI.UI.showToast(data.message || 'IP 已封禁', 'success');
				ipInput.value = '';
				if (reasonInput) reasonInput.value = '';
				this.initAccessControl();
			} else {
				PicAPI.UI.showToast(data.error || '封禁失败', 'error');
			}
		} catch (error) {
			console.error('banIp failed:', error);
			PicAPI.UI.showToast('封禁失败: ' + (error?.message || '网络错误'), 'error');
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
	 * Save full firewall configuration
	 * Reads all 16 config fields from DOM, validates, and sends to API
	 * Requirements: 1.6, 1.7, 1.11
	 */
	async saveFirewallConfig() {
		// Token expiry check — refresh if less than 30s remaining
		const TOKEN_REFRESH_THRESHOLD = 30000; // 30 seconds
		const tokenExp = PicAPI.State?.tokenExpirationTime;
		if (tokenExp && (tokenExp - Date.now() < TOKEN_REFRESH_THRESHOLD)) {
			try {
				await this.initAccessControl();
				return; // re-init will re-render, user can click save again
			} catch (e) {
				console.error('Token refresh failed:', e);
				PicAPI.UI.showToast('令牌刷新失败，请重试', 'error');
				return;
			}
		}

		// Config field definitions: [domId, configKey, min, max, label]
		const NUM_FIELDS = [
			['fw-cfg-guest-rate-limit', 'guest_rate_limit', 1, 9999, '访客速率限制'],
			['fw-cfg-user-rate-limit', 'user_rate_limit', 1, 9999, '用户速率限制'],
			['fw-cfg-heavy-rate-limit', 'heavy_rate_limit', 1, 9999, '重操作速率限制'],
			['fw-cfg-upload-rate-limit', 'upload_rate_limit', 1, 9999, '上传速率限制'],
			['fw-cfg-login-max-attempts', 'login_max_attempts', 1, 100, '最大尝试次数'],
			['fw-cfg-login-lockout-time', 'login_lockout_time', 1, 86400, '锁定时长'],
			['fw-cfg-auto-ban-threshold', 'auto_ban_threshold', 1, 99999, '封禁阈值'],
			['fw-cfg-auto-ban-duration', 'auto_ban_duration', 1, 2592000, '封禁时长'],
			['fw-cfg-suspicious-threshold', 'suspicious_threshold', 1, 99999, '可疑阈值'],
			['fw-cfg-suspicious-window', 'suspicious_window', 1, 86400, '检测窗口'],
			['fw-cfg-token-validity', 'token_validity_minutes', 1, 1440, '令牌有效期']
		];

		const TOGGLE_FIELDS = [
			['fw-cfg-enabled', 'enabled'],
			['fw-cfg-rate-limit-enabled', 'rate_limit_enabled'],
			['fw-cfg-auto-ban-enabled', 'auto_ban_enabled'],
			['fw-cfg-suspicious-detection-enabled', 'suspicious_detection_enabled']
		];

		const config = {};

		// Read and validate number fields
		for (let i = 0; i < NUM_FIELDS.length; i++) {
			const [domId, key, min, max, label] = NUM_FIELDS[i];
			const el = document.getElementById(domId);
			if (!el) {
				console.error('Config field not found:', domId);
				PicAPI.UI.showToast('配置字段缺失: ' + label, 'error');
				return;
			}
			const val = parseInt(el.value, 10);
			if (isNaN(val) || val < min || val > max) {
				PicAPI.UI.showToast(label + ' 需在 ' + min + ' - ' + max + ' 之间', 'error');
				el.focus();
				return;
			}
			config[key] = val;
		}

		// Read toggle fields
		for (let i = 0; i < TOGGLE_FIELDS.length; i++) {
			const [domId, key] = TOGGLE_FIELDS[i];
			const el = document.getElementById(domId);
			if (!el) {
				console.error('Toggle field not found:', domId);
				continue;
			}
			config[key] = el.checked;
		}

		// Collect IP whitelist/blacklist from tags
		config.ip_whitelist = this._collectIPList('whitelist');
		config.ip_blacklist = this._collectIPList('blacklist');

		try {
			await PicAPI.API.post('/api/admin/firewall/config', config);
			PicAPI.UI.showToast('防火墙配置已保存', 'success');
			location.reload();
		} catch (error) {
			console.error('Save firewall config failed:', error);
			PicAPI.UI.showToast('保存失败: ' + (error.message || '未知错误'), 'error');
		}
	},

	/**
	 * Reset firewall configuration to defaults
	 * Requirements: 1.8, 1.9
	 */
	async resetFirewallConfig() {
		if (!confirm('确定要恢复防火墙默认配置吗？此操作不可撤销。')) {
			return;
		}

		try {
			const res = await PicAPI.API.post('/api/admin/firewall/config/reset', {});
			const newConfig = res?.config || {};

			// Update config panel with returned defaults
			const panel = document.getElementById('fw-config-panel');
			if (panel) {
				panel.innerHTML = this._renderConfigPanel(newConfig);
				this._bindConfigPanelEvents();
			}

			// Update cached data
			this._firewallData = this._firewallData || {};
			this._firewallData.config = newConfig;

			PicAPI.UI.showToast('已恢复默认配置', 'success');
		} catch (error) {
			console.error('Reset firewall config failed:', error);
			PicAPI.UI.showToast('重置失败: ' + (error.message || '未知错误'), 'error');
		}
	},

	/**
	 * Bind all config panel buttons (save/reset/IP lists/export/import)
	 * Called after panel render or re-render
	 * @private
	 */
	_bindConfigPanelEvents() {
		const saveCfgBtn = document.getElementById('fw-cfg-save-btn');
		if (saveCfgBtn) {
			saveCfgBtn.addEventListener('click', () => PicAPI.Security.saveFirewallConfig());
		}
		const resetCfgBtn = document.getElementById('fw-cfg-reset-btn');
		if (resetCfgBtn) {
			resetCfgBtn.addEventListener('click', () => PicAPI.Security.resetFirewallConfig());
		}
		this._bindIPListEvents();
		this._bindConfigIOEvents();
	},

	/**
	 * Bind IP whitelist/blacklist add and remove events
	 * @private
	 */
	_bindIPListEvents() {
		const self = this;

		// Add buttons
		const whiteAddBtn = document.getElementById('fw-cfg-whitelist-add-btn');
		if (whiteAddBtn) {
			whiteAddBtn.addEventListener('click', () => self._addIPToList('whitelist'));
		}
		const blackAddBtn = document.getElementById('fw-cfg-blacklist-add-btn');
		if (blackAddBtn) {
			blackAddBtn.addEventListener('click', () => self._addIPToList('blacklist'));
		}

		// Enter key on inputs
		const whiteInput = document.getElementById('fw-cfg-whitelist-input');
		if (whiteInput) {
			whiteInput.addEventListener('keydown', (e) => {
				if (e.key === 'Enter') self._addIPToList('whitelist');
			});
		}
		const blackInput = document.getElementById('fw-cfg-blacklist-input');
		if (blackInput) {
			blackInput.addEventListener('keydown', (e) => {
				if (e.key === 'Enter') self._addIPToList('blacklist');
			});
		}

		// Remove buttons (delegate on container)
		this._bindIPTagRemoveButtons();
	},

	/**
	 * Bind remove buttons on IP tag chips
	 * @private
	 */
	_bindIPTagRemoveButtons() {
		const removeBtns = document.querySelectorAll('.fw-cfg-ip-tag-remove');
		for (let i = 0; i < removeBtns.length; i++) {
			const btn = removeBtns[i];
			if (btn._bound) continue;
			btn._bound = true;
			btn.addEventListener('click', (e) => {
				const tag = e.currentTarget.parentElement;
				if (tag) tag.remove();
			});
		}
	},

	/**
	 * Add an IP to whitelist or blacklist tag container
	 * @param {string} listType - 'whitelist' or 'blacklist'
	 * @private
	 */
	_addIPToList(listType) {
		const inputId = 'fw-cfg-' + listType + '-input';
		const tagsId = 'fw-cfg-' + listType + '-tags';
		const input = document.getElementById(inputId);
		const container = document.getElementById(tagsId);
		if (!input || !container) return;

		const ip = input.value.trim();
		if (!ip) return;

		// Basic IP format validation (IPv4 or IPv6)
		const ipv4Re = /^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(\/\d{1,2})?$/;
		const ipv6Re = /^[0-9a-fA-F:]+$/;
		if (!ipv4Re.test(ip) && !ipv6Re.test(ip)) {
			PicAPI.UI.showToast('IP 格式无效', 'error');
			return;
		}

		// Check duplicate
		const existing = this._collectIPList(listType);
		if (existing.includes(ip)) {
			PicAPI.UI.showToast('IP 已存在', 'error');
			return;
		}

		container.insertAdjacentHTML('beforeend', this._renderIPTag(ip, listType));
		this._bindIPTagRemoveButtons();
		input.value = '';
	},

	/**
	 * Collect all IPs from a tag container
	 * @param {string} listType - 'whitelist' or 'blacklist'
	 * @returns {string[]}
	 * @private
	 */
	_collectIPList(listType) {
		const tagsId = 'fw-cfg-' + listType + '-tags';
		const container = document.getElementById(tagsId);
		if (!container) return [];

		const tags = container.querySelectorAll('.fw-cfg-ip-tag');
		const ips = [];
		for (let i = 0; i < tags.length; i++) {
			const ip = tags[i].getAttribute('data-ip');
			if (ip) ips.push(ip);
		}
		return ips;
	},

	/**
	 * Bind export/import config button events
	 * @private
	 */
	_bindConfigIOEvents() {
		const exportBtn = document.getElementById('fw-cfg-export-btn');
		if (exportBtn) {
			exportBtn.addEventListener('click', () => PicAPI.Security.exportFirewallConfig());
		}
		const importBtn = document.getElementById('fw-cfg-import-btn');
		const importFile = document.getElementById('fw-cfg-import-file');
		if (importBtn && importFile) {
			importBtn.addEventListener('click', () => importFile.click());
			importFile.addEventListener('change', (e) => {
				PicAPI.Security.importFirewallConfig(e.currentTarget);
			});
		}
	},

	/**
	 * Export firewall configuration as JSON file
	 */
	async exportFirewallConfig() {
		try {
			const res = await PicAPI.API.get('/api/admin/firewall/config/export');
			const configData = res?.config || res || {};

			const blob = new Blob(
				[JSON.stringify(configData, null, 2)],
				{ type: 'application/json' }
			);
			const url = URL.createObjectURL(blob);
			const a = document.createElement('a');
			a.href = url;
			a.download = 'firewall_config_' + new Date().toISOString().slice(0, 10) + '.json';
			a.click();
			URL.revokeObjectURL(url);

			PicAPI.UI.showToast('配置已导出', 'success');
		} catch (error) {
			console.error('Export firewall config failed:', error);
			PicAPI.UI.showToast('导出失败: ' + (error.message || '未知错误'), 'error');
		}
	},

	/**
	 * Import firewall configuration from JSON file
	 * @param {HTMLInputElement} input - file input element
	 */
	async importFirewallConfig(input) {
		const file = input?.files?.[0];
		if (!file) return;

		try {
			const text = await file.text();

			// Validate JSON
			let parsed = null;
			try {
				parsed = JSON.parse(text);
			} catch (e) {
				PicAPI.UI.showToast('文件格式无效，请选择 JSON 文件', 'error');
				input.value = '';
				return;
			}

			const res = await PicAPI.API.post('/api/admin/firewall/config/import', {
				config: text
			});

			if (res?.success) {
				PicAPI.UI.showToast('配置已导入', 'success');
				// Re-render config panel with imported config
				const newConfig = res.config || parsed;
				const panel = document.getElementById('fw-config-panel');
				if (panel) {
					panel.innerHTML = this._renderConfigPanel(newConfig);
					this._bindConfigPanelEvents();
				}
				this._firewallData = this._firewallData || {};
				this._firewallData.config = newConfig;
			} else {
				PicAPI.UI.showToast(res?.error || '导入失败', 'error');
			}
		} catch (error) {
			console.error('Import firewall config failed:', error);
			PicAPI.UI.showToast('导入失败: ' + (error.message || '未知错误'), 'error');
		}

		input.value = '';
	},

	/**
	 * Update rate limit configuration (legacy, kept for compatibility)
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
	 * Create admin user (double-layer encryption)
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

		if (password !== confirm) {
			PicAPI.UI.showToast('两次密码不一致', 'error');
			return;
		}

		// Unified password policy: min 8 chars + digit + special char
		if (typeof AdminSecurity !== 'undefined' && AdminSecurity.validatePassword) {
			const validation = AdminSecurity.validatePassword(password);
			if (!validation.valid) {
				PicAPI.UI.showToast(validation.errors.join('; '), 'error');
				return;
			}
		} else if (!password || password.length < 8) {
			PicAPI.UI.showToast('密码长度至少 8 位', 'error');
			return;
		}

		try {
			PicAPI.UI.showToast('正在加密密码...', 'info');

			// Double-layer encryption via AdminSecurity
			if (typeof AdminSecurity !== 'undefined' && AdminSecurity.encryptAdminPassword) {
				const encrypted = await AdminSecurity.encryptAdminPassword(password, 'create_admin');
				const sslToken = AdminSecurity.getSSLToken() || '';

				const res = await fetch('/api/admin/users/create', {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-CSRF-Token': PicAPI.State?.csrfToken || '',
						'X-Security-Token': sslToken
					},
					body: JSON.stringify({
						username: username,
						is_account: true,
						role: 'admin',
						operation_token_id: encrypted.operation_token_id,
						encrypted_password: encrypted.encrypted_password
					})
				});
				const data = await res.json();
				if (data.success) {
					PicAPI.UI.showToast('管理员创建成功', 'success');
					PicAPI.UI.closeModal('adminUserModal');
					this.loadAdmins();
				} else {
					PicAPI.UI.showToast(data.error || '创建失败', 'error');
				}
			} else {
				console.error('AdminSecurity module not available');
				PicAPI.UI.showToast('安全模块未加载，请刷新页面', 'error');
			}
		} catch (e) {
			console.error('createAdminUser failed:', e);
			PicAPI.UI.showToast('操作失败: ' + (e.message || '网络错误'), 'error');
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
	 * Submit reset admin password (double-layer encryption)
	 */
	async submitResetAdminPassword() {
		const adminId = document.getElementById('reset-admin-id')?.value;
		const password = document.getElementById('reset-admin-password')?.value || '';
		const confirm = document.getElementById('reset-admin-password-confirm')?.value || '';

		if (password !== confirm) {
			PicAPI.UI.showToast('两次密码不一致', 'error');
			return;
		}

		// Unified password policy
		if (typeof AdminSecurity !== 'undefined' && AdminSecurity.validatePassword) {
			const validation = AdminSecurity.validatePassword(password);
			if (!validation.valid) {
				PicAPI.UI.showToast(validation.errors.join('; '), 'error');
				return;
			}
		} else if (!password || password.length < 8) {
			PicAPI.UI.showToast('密码长度至少 8 位', 'error');
			return;
		}

		try {
			PicAPI.UI.showToast('正在加密密码...', 'info');

			if (typeof AdminSecurity !== 'undefined' && AdminSecurity.encryptAdminPassword) {
				const encrypted = await AdminSecurity.encryptAdminPassword(password, 'reset_admin_password');
				const sslToken = AdminSecurity.getSSLToken() || '';

				const res = await fetch('/api/admin/access-control/reset-admin-password', {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-CSRF-Token': PicAPI.State?.csrfToken || '',
						'X-Security-Token': sslToken
					},
					body: JSON.stringify({
						id: parseInt(adminId, 10),
						operation_token_id: encrypted.operation_token_id,
						encrypted_password: encrypted.encrypted_password
					})
				});
				const data = await res.json();
				if (data.success) {
					PicAPI.UI.showToast('密码已重置', 'success');
					PicAPI.UI.closeModal('resetAdminPwdModal');
				} else {
					PicAPI.UI.showToast(data.error || '重置失败', 'error');
				}
			} else {
				console.error('AdminSecurity module not available');
				PicAPI.UI.showToast('安全模块未加载，请刷新页面', 'error');
			}
		} catch (e) {
			console.error('submitResetAdminPassword failed:', e);
			PicAPI.UI.showToast('操作失败: ' + (e.message || '网络错误'), 'error');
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
	 * Confirm delete admin (double-layer encryption)
	 */
	async confirmDeleteAdmin() {
		const adminId = document.getElementById('delete-admin-id')?.value;
		const currentPwd = document.getElementById('delete-admin-current-pwd')?.value || '';

		if (!currentPwd) {
			PicAPI.UI.showToast('请输入当前账号密码', 'error');
			return;
		}

		try {
			PicAPI.UI.showToast('正在加密密码...', 'info');

			if (typeof AdminSecurity !== 'undefined' && AdminSecurity.encryptAdminPassword) {
				const encrypted = await AdminSecurity.encryptAdminPassword(currentPwd, 'delete_admin');
				const sslToken = AdminSecurity.getSSLToken() || '';

				const res = await fetch('/api/admin/access-control/delete-admin', {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-CSRF-Token': PicAPI.State?.csrfToken || '',
						'X-Security-Token': sslToken
					},
					body: JSON.stringify({
						id: parseInt(adminId, 10),
						operation_token_id: encrypted.operation_token_id,
						encrypted_password: encrypted.encrypted_password
					})
				});
				const data = await res.json();
				if (data.success) {
					PicAPI.UI.showToast('管理员已删除', 'success');
					PicAPI.UI.closeModal('deleteAdminModal');
					this.loadAdmins();
				} else {
					PicAPI.UI.showToast(data.error || '删除失败', 'error');
				}
			} else {
				console.error('AdminSecurity module not available');
				PicAPI.UI.showToast('安全模块未加载，请刷新页面', 'error');
			}
		} catch (e) {
			console.error('confirmDeleteAdmin failed:', e);
			PicAPI.UI.showToast('操作失败: ' + (e.message || '网络错误'), 'error');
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

			// Use PicAPI.API.post to include security headers (token, fingerprint, HMAC)
			const data = await PicAPI.API.post('/api/admin/firewall/ban', payload);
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
		// Stop renewal timer before revoking
		this._stopTokenRenewal();

		try {
			if (!tokenId) {
				this._clearTokenState();
				return;
			}
			if (PicAPI.API) {
				await PicAPI.API.revokeSecurityToken(tokenId);
			}
			this._clearTokenState();
		} catch (error) {
			console.error('Token revocation failed:', error);
			this._clearTokenState();
		}
	},

	/**
	 * Clear all token-related state
	 * @private
	 */
	_clearTokenState() {
		this.currentTokenId = null;
		PicAPI.State.securityTokenId = null;
		PicAPI.State.securityToken = '';
		PicAPI.State.tokenExpirationTime = null;
		if (PicAPI.EncryptedStorage) {
			PicAPI.EncryptedStorage.removeItem('sec_token_id');
			PicAPI.EncryptedStorage.removeItem('sec_token');
		}
		if (PicAPI.SecurityWatermark) {
			PicAPI.SecurityWatermark.hide();
		}
		// Stop token detail refresh timer
		if (PicAPI.TokenDetail && typeof PicAPI.TokenDetail._stopRefreshTimer === 'function') {
			PicAPI.TokenDetail._stopRefreshTimer();
		}
		// Reset status indicator
		const indicator = document.getElementById('token-status-indicator');
		if (indicator) {
			indicator.textContent = '令牌: 已失效';
		}
	},

	/**
	 * Setup token auto-renewal timer
	 * Checks every second, auto-renews when ≤5s remaining
	 * @private
	 */
	_setupTokenRenewal() {
		this._stopTokenRenewal();

		const self = this;
		this._renewalTimer = setInterval(function() {
			self._checkAndRenewToken();
		}, self.RENEWAL_CHECK_INTERVAL);
	},

	/**
	 * Stop token renewal timer
	 * @private
	 */
	_stopTokenRenewal() {
		if (this._renewalTimer) {
			clearInterval(this._renewalTimer);
			this._renewalTimer = null;
		}
		this._renewalBusy = false;
	},

	/**
	 * Check token expiration and renew if needed
	 * Uses PicAPI.API.post for consistent security headers
	 * @private
	 */
	async _checkAndRenewToken() {
		if (this._renewalBusy) return;

		const expTime = PicAPI.State?.tokenExpirationTime;
		if (!expTime) return;

		const remaining = expTime - Date.now();

		// Token expired - stop timer, show expired prompt
		if (remaining <= 0) {
			this._stopTokenRenewal();
			this._clearTokenState();
			this._accessControlInitialized = false;
			this._showSSLExpiredPrompt();
			return;
		}

		// Auto-renew when ≤5s remaining
		if (remaining > this.RENEWAL_THRESHOLD) return;

		this._renewalBusy = true;

		try {
			const fingerprint = this._fingerprint
				|| ((PicAPI.Crypto && PicAPI.Crypto._initialized)
					? await PicAPI.Crypto.getFingerprint()
					: '');

			const token = PicAPI.State?.securityToken || '';
			if (!token) {
				this._renewalBusy = false;
				return;
			}

			// Build renewal payload
			const requestData = {
				token: token,
				fingerprint: fingerprint
			};

			// Add cert info in HTTPS environment
			const certInfo = this._certInfo || await this._getHTTPSCertificateInfo();
			if (certInfo && certInfo.isSecure) {
				requestData.cert_info = certInfo;
			}

			// Use PicAPI.API.post for consistent security headers
			// (CSRF, Security-Token, fingerprint, HMAC, auto client-encrypt)
			const data = await PicAPI.API.post('/api/admin/security/token/renew', requestData);

			if (data && data.success) {
				this._applyRenewalResponse(data);
			} else {
				const reason = data?.reason || data?.error || '未知错误';
				console.error('Token renewal failed:', reason);
				PicAPI.UI.showToast('令牌续签失败: ' + reason, 'error');
			}
		} catch (e) {
			console.error('Token renewal error:', e);
			PicAPI.UI.showToast('令牌续签失败: 网络错误', 'error');
		}

		this._renewalBusy = false;
	},

	/**
	 * Apply renewal response data to state and UI
	 * @param {Object} data - server renewal response
	 * @private
	 */
	_applyRenewalResponse(data) {
		if (!data) return;

		// Update token state
		this.currentTokenId = data.token_id || this.currentTokenId;
		PicAPI.State.securityTokenId = data.token_id || PicAPI.State.securityTokenId;
		PicAPI.State.securityToken = data.token || PicAPI.State.securityToken;

		const newExpiry = data.expires_at
			? data.expires_at * 1000
			: Date.now() + 3600000;
		PicAPI.State.tokenExpirationTime = newExpiry;

		// Update encrypted storage
		if (PicAPI.EncryptedStorage) {
			PicAPI.EncryptedStorage.setItem('sec_token_id', this.currentTokenId);
			PicAPI.EncryptedStorage.setItem('sec_token', PicAPI.State.securityToken);
		}

		// Update watermark with new token ID
		if (PicAPI.SecurityWatermark) {
			PicAPI.SecurityWatermark.generate(this.currentTokenId);
		}

		// Update token detail panel
		if (PicAPI.TokenDetail) {
			PicAPI.TokenDetail.update({
				tokenId: this.currentTokenId,
				issuedTime: data.issued_at ? data.issued_at * 1000 : Date.now(),
				expirationTime: newExpiry
			});
		}
	},

	/**
	 * Bind access stats panel events (period selector, refresh, cleanup)
	 * @private
	 */
	_bindAccessStatsEvents() {
		const self = this;

		const periodEl = document.getElementById('stats-period');
		if (periodEl) {
			periodEl.addEventListener('change', function() {
				self._statsPeriod = this.value || 'week';
				self._loadAccessStats();
			});
		}

		const refreshBtn = document.getElementById('stats-refresh-btn');
		if (refreshBtn) {
			refreshBtn.addEventListener('click', function() {
				self._loadAccessStats();
			});
		}

		const cleanupBtn = document.getElementById('stats-cleanup-btn');
		if (cleanupBtn) {
			cleanupBtn.addEventListener('click', function() {
				self._cleanupAccessLogs();
			});
		}
	},

	/**
	 * Load access statistics from API
	 * @private
	 */
	async _loadAccessStats() {
		const period = this._statsPeriod || 'week';
		const url = '/api/admin/access-stats?period=' + encodeURIComponent(period);

		try {
			const data = await PicAPI.API.get(url);
			if (!data) {
				console.error('Empty access stats response');
				return;
			}
			this._renderAccessStats(data);
		} catch (e) {
			console.error('Load access stats failed:', e);
			PicAPI.UI.showToast('加载访问统计失败', 'error');
		}

		// Also load logs for current period
		this._loadAccessLogs(1);
	},

	/**
	 * Render access statistics data into DOM
	 * @param {Object} data - API response
	 * @private
	 */
	_renderAccessStats(data) {
		if (!data) return;

		const summary = data.summary ?? {};
		this._setTextById('stats-total', summary.total_requests ?? 0);
		this._setTextById('stats-ips', summary.unique_ips ?? 0);
		this._setTextById('stats-images', summary.unique_images ?? 0);

		this._renderStatsEndpoints(data.by_endpoint ?? []);
		this._renderStatsTrend(data.trend ?? []);
		this._renderStatsTopIPs(data.top_ips ?? []);
		this._renderStatsBarList('stats-browsers', data.top_browsers ?? [], 'browser', 'cnt', null);
		this._renderStatsBarList('stats-devices', data.device_stats ?? [], 'device_type', 'cnt', this._DEVICE_LABELS);
		this._renderStatsBarList('stats-referers', data.top_referers ?? [], 'referer_domain', 'cnt', null);
	},

	// Device type label map
	_DEVICE_LABELS: {
		'mobile': '手机',
		'tablet': '平板',
		'desktop': '桌面',
		'bot': '爬虫/机器人',
		'unknown': '未知'
	},

	/**
	 * Safe helper: set element textContent by ID
	 * @param {string} id
	 * @param {string|number} text
	 * @private
	 */
	_setTextById(id, text) {
		const el = document.getElementById(id);
		if (el) el.textContent = String(text);
	},

	/**
	 * Render endpoint distribution list
	 * @param {Array} endpoints
	 * @private
	 */
	_renderStatsEndpoints(endpoints) {
		const el = document.getElementById('stats-endpoints');
		if (!el) return;

		if (!Array.isArray(endpoints) || endpoints.length === 0) {
			el.textContent = '暂无数据';
			return;
		}

		const esc = PicAPI.Utils.escapeHtml;
		el.innerHTML = endpoints.map(function(e) {
			const name = e?.endpoint ?? '-';
			const cnt = e?.cnt ?? 0;
			return '<div style="display:flex;justify-content:space-between;padding:4px 0;border-bottom:1px solid var(--md-outline-variant,#f0f0f0);">' +
				'<span>' + esc(name) + '</span>' +
				'<span style="font-weight:600;">' + cnt + '</span></div>';
		}).join('');
	},

	/**
	 * Render daily trend bar chart
	 * @param {Array} trend
	 * @private
	 */
	_renderStatsTrend(trend) {
		const el = document.getElementById('stats-trend');
		if (!el) return;

		if (!Array.isArray(trend) || trend.length === 0) {
			el.textContent = '暂无数据';
			return;
		}

		const esc = PicAPI.Utils.escapeHtml;
		const maxCnt = Math.max.apply(null, trend.map(function(t) { return t?.cnt ?? 0; }).concat([1]));

		el.innerHTML = trend.map(function(t) {
			const date = t?.date ?? '-';
			const cnt = t?.cnt ?? 0;
			const pct = Math.round((cnt / maxCnt) * 100);
			return '<div style="display:flex;align-items:center;gap:8px;padding:3px 0;">' +
				'<span style="min-width:80px;font-size:12px;color:var(--md-on-surface-variant,#888);">' + esc(date) + '</span>' +
				'<div style="flex:1;height:18px;background:var(--md-surface-variant,#f0f0f0);border-radius:4px;overflow:hidden;">' +
				'<div style="width:' + pct + '%;height:100%;background:var(--md-primary-container);border-radius:4px;transition:width 0.3s;"></div></div>' +
				'<span style="min-width:40px;text-align:right;font-weight:600;font-size:12px;">' + cnt + '</span></div>';
		}).join('');
	},

	/**
	 * Render top IPs table
	 * @param {Array} ips
	 * @private
	 */
	_renderStatsTopIPs(ips) {
		const tbody = document.querySelector('#stats-top-ips-table tbody');
		if (!tbody) return;

		if (!Array.isArray(ips) || ips.length === 0) {
			tbody.innerHTML = '<tr><td colspan="3" style="text-align:center;color:var(--md-on-surface-variant);">暂无数据</td></tr>';
			return;
		}

		const esc = PicAPI.Utils.escapeHtml;
		tbody.innerHTML = ips.map(function(ip) {
			const addr = ip?.ip ?? '-';
			const cnt = ip?.cnt ?? 0;
			const browser = ip?.last_browser ?? '';
			const ua = ip?.last_ua ?? '-';
			const displayName = browser || '未知';
			return '<tr><td>' + esc(addr) + '</td><td>' + cnt + '</td>' +
				'<td title="' + esc(ua) + '">' + esc(displayName) + '</td></tr>';
		}).join('');
	},

	/**
	 * Render a generic horizontal bar list (browsers, devices, referers)
	 * @param {string} containerId - DOM element ID
	 * @param {Array} items - data array
	 * @param {string} nameKey - key for label
	 * @param {string} cntKey - key for count
	 * @param {Object|null} labelMap - optional label translation map
	 * @private
	 */
	_renderStatsBarList(containerId, items, nameKey, cntKey, labelMap) {
		const el = document.getElementById(containerId);
		if (!el) return;

		if (!Array.isArray(items) || items.length === 0) {
			el.textContent = '暂无数据';
			return;
		}

		const esc = PicAPI.Utils.escapeHtml;
		const maxCnt = Math.max.apply(null, items.map(function(i) { return i?.[cntKey] ?? 0; }).concat([1]));

		el.innerHTML = items.map(function(item) {
			const rawName = item?.[nameKey] ?? '-';
			const name = (labelMap && labelMap[rawName]) ? labelMap[rawName] : rawName;
			const cnt = item?.[cntKey] ?? 0;
			const pct = Math.round((cnt / maxCnt) * 100);
			return '<div style="display:flex;align-items:center;gap:8px;padding:3px 0;">' +
				'<span style="min-width:80px;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="' + esc(rawName) + '">' + esc(name) + '</span>' +
				'<div style="flex:1;height:18px;background:var(--md-surface-variant,#f0f0f0);border-radius:4px;overflow:hidden;">' +
				'<div style="width:' + pct + '%;height:100%;background:var(--md-primary-container);border-radius:4px;transition:width 0.3s;"></div></div>' +
				'<span style="min-width:40px;text-align:right;font-weight:600;font-size:12px;">' + cnt + '</span></div>';
		}).join('');
	},

	/**
	 * Load access logs with pagination
	 * @param {number} page - page number (1-based)
	 * @private
	 */
	async _loadAccessLogs(page) {
		if (typeof page !== 'number' || page < 1) {
			page = 1;
		}
		this._statsLogsPage = page;

		const period = this._statsPeriod || 'week';
		const url = '/api/admin/access-logs?period=' + encodeURIComponent(period) +
			'&page=' + page + '&limit=' + this.STATS_LOGS_LIMIT;

		try {
			const data = await PicAPI.API.get(url);
			if (!data) {
				console.error('Empty access logs response');
				return;
			}
			this._renderAccessLogs(data);
		} catch (e) {
			console.error('Load access logs failed:', e);
		}
	},

	/**
	 * Render access logs table and pagination
	 * @param {Object} data - API response {logs, total, page, pages}
	 * @private
	 */
	_renderAccessLogs(data) {
		const tbody = document.querySelector('#stats-logs-table tbody');
		if (!tbody) return;

		const logs = data?.logs ?? [];
		const total = data?.total ?? 0;
		const pages = data?.pages ?? 0;
		const esc = PicAPI.Utils.escapeHtml;

		if (logs.length === 0) {
			tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:var(--md-on-surface-variant);">暂无日志</td></tr>';
		} else {
			tbody.innerHTML = logs.map(function(log) {
				const time = log?.created_at ?? '-';
				const user = log?.username ?? '-';
				const endpoint = log?.endpoint ?? '-';
				const imgType = log?.image_type ?? '-';
				const ip = log?.ip ?? '-';
				const browser = log?.browser || '未知';
				const refDomain = log?.referer_domain || '-';
				const ua = log?.ua ?? '';
				return '<tr>' +
					'<td style="white-space:nowrap;font-size:12px;">' + esc(time) + '</td>' +
					'<td>' + esc(user) + '</td>' +
					'<td>' + esc(endpoint) + '</td>' +
					'<td>' + esc(imgType) + '</td>' +
					'<td>' + esc(ip) + '</td>' +
					'<td title="' + esc(ua) + '">' + esc(browser) + '</td>' +
					'<td class="mobile-hide">' + esc(refDomain) + '</td></tr>';
			}).join('');
		}

		this._renderLogsPagenation(this._statsLogsPage, pages, total);
	},

	/**
	 * Render access logs pagination controls
	 * @param {number} current - current page
	 * @param {number} totalPages
	 * @param {number} total - total records
	 * @private
	 */
	_renderLogsPagenation(current, totalPages, total) {
		const el = document.getElementById('stats-logs-pagination');
		if (!el) return;

		if (totalPages <= 1) {
			el.innerHTML = total > 0
				? '<span style="font-size:12px;color:var(--md-on-surface-variant);">共 ' + total + ' 条</span>'
				: '';
			return;
		}

		const self = this;
		el.innerHTML = '';

		// Total count label
		const countSpan = document.createElement('span');
		countSpan.style.cssText = 'font-size:12px;color:var(--md-on-surface-variant);margin-right:8px;';
		countSpan.textContent = '共 ' + total + ' 条';
		el.appendChild(countSpan);

		// Previous button
		if (current > 1) {
			const prevBtn = document.createElement('button');
			prevBtn.className = 'btn btn-sm';
			prevBtn.textContent = '上一页';
			prevBtn.addEventListener('click', function() {
				self._loadAccessLogs(current - 1);
			});
			el.appendChild(prevBtn);
		}

		// Page indicator
		const pageSpan = document.createElement('span');
		pageSpan.style.cssText = 'font-size:12px;margin:0 8px;';
		pageSpan.textContent = current + '/' + totalPages;
		el.appendChild(pageSpan);

		// Next button
		if (current < totalPages) {
			const nextBtn = document.createElement('button');
			nextBtn.className = 'btn btn-sm';
			nextBtn.textContent = '下一页';
			nextBtn.addEventListener('click', function() {
				self._loadAccessLogs(current + 1);
			});
			el.appendChild(nextBtn);
		}
	},

	/**
	 * Cleanup old access logs (admin only)
	 * @private
	 */
	async _cleanupAccessLogs() {
		const DEFAULT_CLEANUP_DAYS = 30;

		if (!confirm('确定清理 ' + DEFAULT_CLEANUP_DAYS + ' 天前的访问日志？')) {
			return;
		}

		try {
			const data = await PicAPI.API.post('/api/admin/access-logs/cleanup', {
				days: DEFAULT_CLEANUP_DAYS
			});

			if (!data) {
				console.error('Empty cleanup response');
				PicAPI.UI.showToast('清理失败', 'error');
				return;
			}

			const deleted = data.deleted ?? 0;
			PicAPI.UI.showToast('已清理 ' + deleted + ' 条过期日志', 'success');

			// Refresh stats and logs
			this._loadAccessStats();
		} catch (e) {
			console.error('Cleanup access logs failed:', e);
			PicAPI.UI.showToast('清理失败: ' + (e?.message || '网络错误'), 'error');
		}
	},

	/**
	 * Show SSL expired prompt - full page overlay (matching V1 showSSLExpiredPrompt)
	 * Replaces entire access control content with re-auth prompt
	 * @private
	 */
	_showSSLExpiredPrompt() {
		// Hide watermark
		if (PicAPI.SecurityWatermark) {
			PicAPI.SecurityWatermark.hide();
		}

		const container = document.getElementById('access-control-content');
		if (!container) return;

		container.innerHTML =
			'<div style="display:flex;flex-direction:column;align-items:center;justify-content:center;min-height:300px;gap:20px;padding:40px;">' +
			'<div style="font-size:48px;color:var(--md-error);font-weight:bold;">[!]</div>' +
			'<div style="font-size:20px;font-weight:bold;color:var(--md-on-surface);">SSL证书已过期</div>' +
			'<div style="font-size:14px;color:var(--md-on-surface-variant);text-align:center;max-width:400px;">' +
			'您的SSL证书已过期，未保存的设置已丢弃。<br>请点击下方按钮重新获取SSL证书。' +
			'</div>' +
			'<button class="btn btn-primary" id="ssl-expired-retry-btn" style="margin-top:20px;">重新获取SSL证书</button>' +
			'</div>';

		const retryBtn = document.getElementById('ssl-expired-retry-btn');
		if (retryBtn) {
			retryBtn.addEventListener('click', function() {
				PicAPI.Security.initAccessControl();
			});
		}
	}
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.Security = PicAPI.Security;

/**
 * PicAPI Admin - 安全水印遮罩模块
 * 在访问控制页面覆盖动态水印防止截图泄露
 */
PicAPI.SecurityWatermark = {
	updating: false,
	resizeTimer: null,
	tamperCount: 0,
	tamperHandling: false,
	observer: null,
	bodyObserver: null,
	checkInterval: null,
	GRID_X: 350,
	GRID_Y: 120,
	CHECK_INTERVAL: 3000,
	expectedCount: 0,

	/**
	 * Generate full-screen diagonal watermark
	 */
	generate(tokenId) {
		const container = document.getElementById('security-watermark');
		if (!container) return;

		this.updating = true;

		const vw = window.innerWidth || document.documentElement.clientWidth;
		const vh = window.innerHeight || document.documentElement.clientHeight;
		const cols = Math.ceil(vw / this.GRID_X) + 1;
		const rows = Math.ceil(vh / this.GRID_Y) + 1;
		const now = new Date();
		const dateStr = now.getFullYear() + '-' +
			String(now.getMonth() + 1).padStart(2, '0') + '-' +
			String(now.getDate()).padStart(2, '0') + ' ' +
			String(now.getHours()).padStart(2, '0') + ':' +
			String(now.getMinutes()).padStart(2, '0');
		const text = (tokenId || 'N/A') + ' · ' + dateStr;

		let html = '';
		for (let r = 0; r < rows; r++) {
			for (let c = 0; c < cols; c++) {
				const x = c * this.GRID_X;
				const y = r * this.GRID_Y;
				html += '<div style="position:absolute;left:' + x + 'px;top:' + y +
					'px;transform:rotate(-35deg);color:rgba(0,0,0,0.04);font-size:12px;' +
					'white-space:nowrap;user-select:none;pointer-events:none;">' +
					text + '</div>';
			}
		}

		container.innerHTML = html;
		this.expectedCount = rows * cols;

		this.updating = false;
	},

	/**
	 * Show watermark container
	 */
	show() {
		const el = document.getElementById('security-watermark');
		if (el) el.style.display = 'block';
	},

	/**
	 * Hide watermark container
	 */
	hide() {
		const el = document.getElementById('security-watermark');
		if (el) {
			el.style.display = 'none';
			el.innerHTML = '';
		}
		this.stopProtection();
	},

	/**
	 * Start MutationObserver and periodic integrity check
	 */
	protect() {
		this.stopProtection();
		const container = document.getElementById('security-watermark');
		if (!container) return;

		const self = this;

		// Watch watermark container for changes
		this.observer = new MutationObserver((mutations) => {
			if (self.updating || self.tamperHandling) return;
			for (const m of mutations) {
				if (m.type === 'childList' || m.type === 'attributes') {
					self.onTampered('watermark_modified');
					return;
				}
			}
		});
		this.observer.observe(container, { childList: true, attributes: true, subtree: true });

		// Watch body for watermark container removal
		this.bodyObserver = new MutationObserver((mutations) => {
			if (self.updating || self.tamperHandling) return;
			if (!document.getElementById('security-watermark')) {
				self.onTampered('watermark_removed');
			}
		});
		this.bodyObserver.observe(document.body, { childList: true });

		// Periodic integrity check
		this.checkInterval = setInterval(() => {
			if (self.updating || self.tamperHandling) return;
			const el = document.getElementById('security-watermark');
			if (!el) {
				self.onTampered('watermark_missing');
				return;
			}
			const count = el.children.length;
			if (self.expectedCount > 0 && count < self.expectedCount * 0.8) {
				self.onTampered('watermark_partial_removal');
			}
		}, this.CHECK_INTERVAL);
	},

	/**
	 * Stop all protection mechanisms
	 */
	stopProtection() {
		if (this.observer) {
			this.observer.disconnect();
			this.observer = null;
		}
		if (this.bodyObserver) {
			this.bodyObserver.disconnect();
			this.bodyObserver = null;
		}
		if (this.checkInterval) {
			clearInterval(this.checkInterval);
			this.checkInterval = null;
		}
		if (this.resizeTimer) {
			clearTimeout(this.resizeTimer);
			this.resizeTimer = null;
		}
	},

	/**
	 * Handle tamper detection
	 */
	onTampered(reason) {
		if (this.tamperHandling) return;
		this.tamperHandling = true;
		this.tamperCount++;
		this.stopProtection();

		console.error('Security watermark tampered:', reason);

		// Revoke token
		if (PicAPI.Security && typeof PicAPI.Security.revokeToken === 'function') {
			try { PicAPI.Security.revokeToken(); } catch (e) { /* ignore */ }
		}

		this.showTamperWarning(reason, this.tamperCount);
	},

	/**
	 * Show Material 3 style tamper warning
	 */
	showTamperWarning(reason, count) {
		document.body.innerHTML = '';
		document.body.style.cssText = 'margin:0;padding:0;background:#1a1a2e;display:flex;align-items:center;justify-content:center;min-height:100vh;font-family:system-ui,sans-serif;';

		const card = document.createElement('div');
		card.style.cssText = 'background:#fff;border-radius:16px;padding:40px;max-width:420px;text-align:center;box-shadow:0 8px 32px rgba(0,0,0,0.3);';
		card.innerHTML =
			'<div style="width:64px;height:64px;margin:0 auto 16px;background:#f44336;border-radius:50%;display:flex;align-items:center;justify-content:center;">' +
			'<svg width="32" height="32" viewBox="0 0 24 24" fill="white"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-2 15l-5-5 1.41-1.41L10 14.17l7.59-7.59L19 8l-9 9z"/></svg>' +
			'</div>' +
			'<h2 style="color:#f44336;margin:0 0 8px;font-size:20px;">安全违规</h2>' +
			'<p style="color:#666;margin:0 0 16px;font-size:14px;">检测到页面安全组件被篡改，访问令牌已吊销。</p>' +
			'<p style="color:#999;font-size:12px;">原因: ' + (reason || 'unknown') + ' · 次数: ' + (count || 1) + '</p>' +
			'<button onclick="location.reload()" style="margin-top:20px;padding:10px 24px;background:#1a1a2e;color:#fff;border:none;border-radius:8px;cursor:pointer;font-size:14px;">重新加载</button>';

		document.body.appendChild(card);
	},

	/**
	 * Setup window resize handler with debounce
	 */
	setupResize(tokenId) {
		const self = this;
		window.addEventListener('resize', () => {
			if (self.resizeTimer) clearTimeout(self.resizeTimer);
			self.resizeTimer = setTimeout(() => {
				if (document.getElementById('security-watermark')?.style.display !== 'none') {
					self.generate(tokenId);
				}
			}, 300);
		});
	}
};

window.PicAPI.SecurityWatermark = PicAPI.SecurityWatermark;

/**
 * PicAPI Admin - 令牌详情面板模块
 * 显示 SSL 证书、令牌信息、客户端指纹、加密详情
 */
PicAPI.TokenDetail = {
	_hideTimer: null,
	_refreshTimer: null,
	_lastTokenData: null,

	// Refresh interval for remaining time display (ms)
	REFRESH_INTERVAL: 1000,

	/**
	 * Create a protected div element with anti-copy encryption
	 * @param {string} text - original text to display
	 * @returns {HTMLDivElement}
	 * @private
	 */
	_createProtectedDiv(text) {
		const div = document.createElement('div');
		div.textContent = text || '--';
		return div;
	},

	/**
	 * Populate a container element with protected lines
	 * @param {HTMLElement} container
	 * @param {string[]} lines
	 * @private
	 */
	_fillProtectedLines(container, lines) {
		if (!container || !Array.isArray(lines)) return;
		container.innerHTML = '';
		for (let i = 0; i < lines.length; i++) {
			container.appendChild(this._createProtectedDiv(lines[i]));
		}
	},

	/**
	 * Update panel content with current token and environment data
	 */
	update(tokenData) {
		const infoEl = document.getElementById('token-detail-info');
		const fpEl = document.getElementById('token-detail-fingerprint');
		const cryptoEl = document.getElementById('token-detail-crypto');
		const sslEl = document.getElementById('token-detail-ssl');
		const sslContent = document.getElementById('token-detail-ssl-content');

		if (infoEl && tokenData) {
			const issued = tokenData.issuedTime
				? new Date(tokenData.issuedTime).toLocaleString()
				: '--';
			const expires = tokenData.expirationTime
				? new Date(tokenData.expirationTime).toLocaleString()
				: '--';
			const remaining = this._formatRemaining(tokenData.expirationTime);
			this._fillProtectedLines(infoEl, [
				'ID: ' + (tokenData.tokenId || '--'),
				'签发: ' + issued,
				'过期: ' + expires,
				'剩余: ' + remaining
			]);
		}

		if (fpEl) {
			const ua = navigator.userAgent || '';
			const browser = ua.split(' ').pop() || ua.substring(0, 50);
			this._fillProtectedLines(fpEl, [
				'浏览器: ' + browser,
				'分辨率: ' + screen.width + 'x' + screen.height,
				'语言: ' + (navigator.language || '--'),
				'平台: ' + (navigator.platform || '--')
			]);
		}

		if (cryptoEl) {
			const hasCrypto = typeof crypto !== 'undefined'
				&& typeof crypto.subtle !== 'undefined';
			this._fillProtectedLines(cryptoEl, [
				'算法: ' + (hasCrypto ? 'AES-256-GCM' : 'XOR (降级)'),
				'密钥交换: ' + (location.protocol === 'https:' ? 'TLS' : '无 (HTTP)')
			]);
		}

		// HTTPS certificate info
		const certInfo = this.getHTTPSCertificateInfo();
		if (sslEl && sslContent) {
			if (certInfo) {
				this._fillProtectedLines(sslContent, certInfo);
				sslEl.style.display = '';
			} else {
				sslEl.style.display = 'none';
			}
		}

		// Update status indicator (no emoji)
		this._updateStatusIndicator(tokenData);

		// Cache token data and start periodic refresh for remaining time
		if (tokenData) {
			this._lastTokenData = tokenData;
			this._startRefreshTimer();
		}
	},

	/**
	 * Start periodic timer to refresh remaining time display
	 * @private
	 */
	_startRefreshTimer() {
		this._stopRefreshTimer();

		const self = this;
		this._refreshTimer = setInterval(function() {
			self._refreshRemainingTime();
		}, self.REFRESH_INTERVAL);
	},

	/**
	 * Stop the periodic refresh timer
	 * @private
	 */
	_stopRefreshTimer() {
		if (this._refreshTimer) {
			clearInterval(this._refreshTimer);
			this._refreshTimer = null;
		}
	},

	/**
	 * Refresh only the remaining time in status indicator and info panel
	 * Avoids full re-render to prevent DOM thrashing
	 * @private
	 */
	_refreshRemainingTime() {
		const tokenData = this._lastTokenData;
		if (!tokenData || !tokenData.expirationTime) return;

		const remaining = this._formatRemaining(tokenData.expirationTime);

		// Update status indicator text
		this._updateStatusIndicator(tokenData);

		// Update the "剩余" line in info panel if visible
		const infoEl = document.getElementById('token-detail-info');
		if (!infoEl) return;

		const children = infoEl.children;
		if (!children || children.length < 4) return;

		// The 4th child is the remaining time line
		const remainingDiv = children[3];
		if (!remainingDiv) return;

		const newText = '剩余: ' + remaining;
		remainingDiv.textContent = newText;

		// Stop timer if expired
		if (remaining === '已过期') {
			this._stopRefreshTimer();
		}
	},

	/**
	 * Update the token status indicator text
	 * @param {Object} tokenData
	 * @private
	 */
	_updateStatusIndicator(tokenData) {
		const indicator = document.getElementById('token-status-indicator');
		if (!indicator) return;

		if (!tokenData?.tokenId) {
			indicator.textContent = '令牌: 未获取';
			return;
		}

		const shortId = tokenData.tokenId.substring(0, 8);
		const remaining = this._formatRemaining(tokenData.expirationTime);
		indicator.textContent = shortId + ' | ' + remaining;
	},

	/**
	 * Show the detail panel
	 */
	showPanel() {
		if (this._hideTimer) {
			clearTimeout(this._hideTimer);
			this._hideTimer = null;
		}
		const panel = document.getElementById('token-detail-panel');
		if (panel) panel.style.display = 'block';
	},

	/**
	 * Hide the detail panel with delay
	 */
	hidePanel() {
		this._hideTimer = setTimeout(() => {
			const panel = document.getElementById('token-detail-panel');
			if (panel) panel.style.display = 'none';
		}, 200);
	},

	/**
	 * Get HTTPS certificate info if available
	 */
	getHTTPSCertificateInfo() {
		if (location.protocol !== 'https:') return null;

		const info = [];
		info.push('协议: ' + (location.protocol === 'https:' ? 'HTTPS' : 'HTTP'));

		// Performance API can give some TLS info
		if (typeof performance !== 'undefined' && performance.getEntriesByType) {
			const nav = performance.getEntriesByType('navigation');
			if (nav && nav.length > 0) {
				const entry = nav[0];
				if (entry.secureConnectionStart > 0) {
					info.push('TLS 握手: ' + Math.round(entry.connectEnd - entry.secureConnectionStart) + 'ms');
				}
			}
		}

		return info.length > 1 ? info : null;
	},

	/**
	 * Format remaining time
	 */
	_formatRemaining(expirationTime) {
		if (!expirationTime) return '--';
		const now = Date.now();
		const exp = new Date(expirationTime).getTime();
		const diff = exp - now;
		if (diff <= 0) return '已过期';
		const totalSeconds = Math.floor(diff / 1000);
		const minutes = Math.floor(totalSeconds / 60);
		const seconds = totalSeconds % 60;
		const hours = Math.floor(minutes / 60);
		if (hours > 0) return hours + '时' + (minutes % 60) + '分';
		if (minutes > 0) return minutes + '分' + seconds + '秒';
		return seconds + '秒';
	}
};

window.PicAPI.TokenDetail = PicAPI.TokenDetail;
