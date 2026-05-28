/**
 * PicAPI Admin - API模块
 * 封装所有API调用，统一错误处理和安全验证
 */

'use strict';

PicAPI.API = {
	// Sensitive endpoints that require encryption
	_sensitivePatterns: [
		'/api/admin/security/',
		'/api/admin/users/',
		'/api/admin/firewall/',
	],

	// AES-GCM key length and IV length constants
	_AES_KEY_BITS: 256,
	_AES_IV_BYTES: 12,

	/**
	 * Client-side AES-256-GCM encryption using the RSA-negotiated session key.
	 * Returns {encrypted, iv, ciphertext, tag}; the AES key never leaves this session.
	 * @param {Object} data - plaintext object to encrypt
	 * @returns {Promise<Object|null>} {key: hex, iv: hex, data: hex} or null on failure
	 * @private
	 */
	async _clientEncrypt(data) {
		if (PicAPI.Crypto && PicAPI.Crypto.ensureReady) {
			const ready = await PicAPI.Crypto.ensureReady();
			if (!ready) return null;
			const encrypted = await PicAPI.Crypto.encrypt(JSON.stringify(data));
			if (encrypted) return encrypted;
		}
		return null;
	},

	/**
	 * Convert Uint8Array to hex string
	 * @param {Uint8Array} bytes
	 * @returns {string}
	 * @private
	 */
	_toHex(bytes) {
		if (!bytes || bytes.length === 0) return '';
		let hex = '';
		for (let i = 0; i < bytes.length; i++) {
			hex += bytes[i].toString(16).padStart(2, '0');
		}
		return hex;
	},

	/**
	 * Check if URL is a sensitive endpoint
	 * @param {string} url
	 * @returns {boolean}
	 * @private
	 */
	_isSensitive(url) {
		if (!url || typeof url !== 'string') return false;
		for (let i = 0; i < this._sensitivePatterns.length; i++) {
			if (url.indexOf(this._sensitivePatterns[i]) !== -1) {
				return true;
			}
		}
		return false;
	},

	/**
	 * Show friendly error message to user
	 * @param {string} message
	 * @private
	 */
	_showError(message) {
		if (PicAPI.UI && typeof PicAPI.UI.showToast === 'function') {
			PicAPI.UI.showToast(message, 'error');
		} else {
			console.error('API error:', message);
		}
	},

	/**
	 * Base request method with unified error handling
	 * @param {string} url
	 * @param {Object} options
	 * @returns {Promise<Object>}
	 */
	async request(url, options = {}) {
		// Anti-automation check
		if (PicAPI.SecurityHardening && PicAPI.SecurityHardening.recordApiCall) {
			if (!PicAPI.SecurityHardening.recordApiCall()) {
				throw new Error('Rate limit exceeded');
			}
		}

		const defaultOptions = {
			headers: {
				'Content-Type': 'application/json',
				'X-CSRF-Token': PicAPI.State.csrfToken
			},
			credentials: 'same-origin'
		};

		const method = (options.method || 'GET').toUpperCase();
		const isSensitive = this._isSensitive(url);
		if (isSensitive && PicAPI.Crypto && PicAPI.Crypto.ensureReady) {
			const ready = await PicAPI.Crypto.ensureReady();
			if (!ready) {
				throw new Error('Crypto initialization failed');
			}
		}

		const mergedOptions = {
			...defaultOptions,
			...options,
			headers: {
				...defaultOptions.headers,
				...options.headers
			}
		};

		// Attach security token if available
		const secToken = PicAPI.State?.securityToken;
		if (secToken && !options.skipToken) {
			mergedOptions.headers['X-Security-Token'] = secToken;
		}

		// Add session fingerprint header
		if (PicAPI.Crypto && PicAPI.Crypto._initialized) {
			try {
				const fingerprint = await PicAPI.Crypto.getFingerprint();
				if (fingerprint) {
					mergedOptions.headers['X-Session-Fingerprint'] = fingerprint;
				}
			} catch (e) {
				console.warn('Failed to compute fingerprint:', e);
			}
		}

		// Layer 3: Access-control independent encryption for sensitive endpoints
		// On top of HTTPS (layer 1) + private SSL (layer 2)
		let bodyStr = mergedOptions.body || '';
		if (bodyStr && isSensitive && !mergedOptions.skipEncryption) {
			try {
				const plainObj = JSON.parse(bodyStr);
				const encrypted = await this._clientEncrypt(plainObj);
				if (encrypted) {
					bodyStr = JSON.stringify(encrypted);
					mergedOptions.body = bodyStr;
					mergedOptions.headers['X-Client-Encrypted'] = '1';
				} else {
					throw new Error('Client encryption unavailable');
				}
			} catch (e) {
				console.error('Access-control encryption failed:', e);
				throw new Error('Client encryption failed');
			}
		}

		// Add HMAC signature
		if (PicAPI.Crypto && PicAPI.Crypto._initialized && PicAPI.Crypto.hmacKey) {
			try {
				const timestamp = String(Math.floor(Date.now() / 1000));
				const signature = await PicAPI.Crypto.sign(url, timestamp, bodyStr);
				if (signature) {
					mergedOptions.headers['X-Request-Signature'] = signature;
					mergedOptions.headers['X-Request-Timestamp'] = timestamp;
				}
				if (PicAPI.Crypto.signDeviceRequest && isSensitive) {
					const deviceSig = await PicAPI.Crypto.signDeviceRequest(method, url, timestamp, bodyStr);
					if (deviceSig?.deviceId && deviceSig?.signature) {
						mergedOptions.headers['X-Device-ID'] = deviceSig.deviceId;
						mergedOptions.headers['X-Device-Signature'] = deviceSig.signature;
					}
				}
			} catch (e) {
				console.warn('HMAC signing failed:', e);
			}
		}

		// Rate limit check
		const now = Date.now();
		const MIN_API_INTERVAL = 100;
		if (now - PicAPI.State.lastApiCall < MIN_API_INTERVAL) {
			await new Promise(resolve => setTimeout(resolve, MIN_API_INTERVAL));
		}
		PicAPI.State.lastApiCall = now;

		try {
			const response = await fetch(url, mergedOptions);

			// Handle HTTP errors
			if (!response.ok) {
				let errorData = {};
				try {
					errorData = await response.json();
				} catch (_) {
					// Response body is not JSON
				}
				const error = new Error(errorData.error || `HTTP ${response.status}: ${response.statusText}`);
				error.status = response.status;
				throw error;
			}

			const data = await response.json();

			// Validate response structure
			if (data === null || data === undefined) {
				throw new Error('API 返回空响应');
			}

			// Decrypt encrypted responses
			if (data.encrypted === true && PicAPI.Crypto && PicAPI.Crypto._initialized) {
				try {
					const decrypted = await PicAPI.Crypto.decrypt(data);
					if (decrypted) {
						return JSON.parse(decrypted);
					}
				} catch (e) {
					console.warn('Response decryption failed:', e);
				}
			}

			return data;
		} catch (error) {
			console.error('API 请求失败:', url, error);
			throw error;
		}
	},

	/**
	 * GET request
	 * @param {string} url
	 * @returns {Promise<Object>}
	 */
	async get(url) {
		return this.request(url, { method: 'GET' });
	},

	/**
	 * POST request
	 * @param {string} url
	 * @param {*} data
	 * @param {Object} options
	 * @returns {Promise<Object>}
	 */
	async post(url, data, options = {}) {
		return this.request(url, {
			method: 'POST',
			body: JSON.stringify(data),
			...options
		});
	},

	/**
	 * PUT request
	 * @param {string} url
	 * @param {*} data
	 * @param {Object} options
	 * @returns {Promise<Object>}
	 */
	async put(url, data, options = {}) {
		return this.request(url, {
			method: 'PUT',
			body: JSON.stringify(data),
			...options
		});
	},

	/**
	 * DELETE request
	 * @param {string} url
	 * @param {*} data
	 * @param {Object} options
	 * @returns {Promise<Object>}
	 */
	async delete(url, data, options = {}) {
		return this.request(url, {
			method: 'DELETE',
			body: JSON.stringify(data),
			...options
		});
	},

	// ==================== Stats ====================
	async getStats() {
		try {
			return await this.get('/api/admin/stats');
		} catch (error) {
			this._showError('获取统计数据失败，请稍后重试');
			throw error;
		}
	},

	// ==================== Images ====================
	async getImages(page = 1, pageSize = 50, filters = {}) {
		try {
			const params = new URLSearchParams({
				page,
				page_size: pageSize,
				...filters
			});
			return await this.get(`/api/admin/images?${params}`);
		} catch (error) {
			this._showError('获取图片列表失败，请稍后重试');
			throw error;
		}
	},

	async deleteImage(hash) {
		if (!hash) {
			this._showError('缺少图片标识');
			return { success: false, error: '缺少图片标识' };
		}
		try {
			return await this.delete('/api/admin/images/delete', { hash });
		} catch (error) {
			this._showError('删除图片失败，请稍后重试');
			throw error;
		}
	},

	async batchDeleteImages(hashes) {
		if (!Array.isArray(hashes) || hashes.length === 0) {
			this._showError('未选择要删除的图片');
			return { success: false, error: '未选择要删除的图片' };
		}
		try {
			return await this.delete('/api/admin/images/batch-delete', { hashes });
		} catch (error) {
			this._showError('批量删除图片失败，请稍后重试');
			throw error;
		}
	},

	async restoreImage(hash) {
		if (!hash) {
			this._showError('缺少图片标识');
			return { success: false, error: '缺少图片标识' };
		}
		try {
			return await this.post('/api/admin/images/restore', { hash });
		} catch (error) {
			this._showError('恢复图片失败，请稍后重试');
			throw error;
		}
	},

	async permanentDeleteImage(hash) {
		if (!hash) {
			this._showError('缺少图片标识');
			return { success: false, error: '缺少图片标识' };
		}
		try {
			return await this.delete('/api/admin/images/permanent-delete', { hash });
		} catch (error) {
			this._showError('永久删除图片失败，请稍后重试');
			throw error;
		}
	},

	// ==================== Users ====================
	async getUsers() {
		try {
			return await this.get('/api/admin/users');
		} catch (error) {
			this._showError('获取用户列表失败，请稍后重试');
			throw error;
		}
	},

	async createUser(userData) {
		if (!userData || typeof userData !== 'object') {
			this._showError('用户数据无效');
			return { success: false, error: '用户数据无效' };
		}
		try {
			return await this.post('/api/admin/users/create', userData);
		} catch (error) {
			this._showError('创建用户失败，请稍后重试');
			throw error;
		}
	},

	async updateUser(userId, userData) {
		if (!userId) {
			this._showError('缺少用户 ID');
			return { success: false, error: '缺少用户 ID' };
		}
		try {
			return await this.put(`/api/admin/users/${userId}`, userData);
		} catch (error) {
			this._showError('更新用户失败，请稍后重试');
			throw error;
		}
	},

	async deleteUser(userId) {
		if (!userId) {
			this._showError('缺少用户 ID');
			return { success: false, error: '缺少用户 ID' };
		}
		try {
			return await this.delete(`/api/admin/users/${userId}`);
		} catch (error) {
			this._showError('删除用户失败，请稍后重试');
			throw error;
		}
	},

	async resetUserPassword(userId) {
		if (!userId) {
			this._showError('缺少用户 ID');
			return { success: false, error: '缺少用户 ID' };
		}
		try {
			return await this.post(`/api/admin/users/${userId}/reset-password`);
		} catch (error) {
			this._showError('重置密码失败，请稍后重试');
			throw error;
		}
	},

	// ==================== Security ====================
	async requestSecurityToken() {
		try {
			return await this.post('/api/admin/security/token', {});
		} catch (error) {
			this._showError('请求安全令牌失败，请稍后重试');
			throw error;
		}
	},

	async verifySecurityToken(tokenId, code) {
		if (!tokenId || !code) {
			this._showError('令牌 ID 和验证码不能为空');
			return { success: false, error: '令牌 ID 和验证码不能为空' };
		}
		try {
			return await this.post('/api/admin/security/token/verify', { token_id: tokenId, code });
		} catch (error) {
			this._showError('验证安全令牌失败，请稍后重试');
			throw error;
		}
	},

	async renewSecurityToken(token, fingerprint) {
		try {
			return await this.post('/api/admin/security/token/renew', {
				token: token,
				fingerprint: fingerprint
			}, { skipToken: true });
		} catch (error) {
			console.error('续期安全令牌失败:', error);
			throw error;
		}
	},

	async revokeSecurityToken(tokenId) {
		if (!tokenId) return { success: true };
		try {
			return await this.post('/api/admin/security/token/revoke', { token_id: tokenId });
		} catch (e) {
			// Token already revoked or expired - not an error
			return { success: true };
		}
	},

	async getFirewallRules() {
		try {
			return await this.get('/api/admin/firewall/rules');
		} catch (error) {
			this._showError('获取防火墙规则失败，请稍后重试');
			throw error;
		}
	},

	async addFirewallRule(rule) {
		if (!rule || typeof rule !== 'object') {
			this._showError('防火墙规则数据无效');
			return { success: false, error: '防火墙规则数据无效' };
		}
		try {
			return await this.post('/api/admin/firewall/rules', rule);
		} catch (error) {
			this._showError('添加防火墙规则失败，请稍后重试');
			throw error;
		}
	},

	async deleteFirewallRule(ruleId) {
		if (!ruleId) {
			this._showError('缺少规则 ID');
			return { success: false, error: '缺少规则 ID' };
		}
		try {
			return await this.delete(`/api/admin/firewall/rules/${ruleId}`);
		} catch (error) {
			this._showError('删除防火墙规则失败，请稍后重试');
			throw error;
		}
	},

	// ==================== Queue ====================
	async tickQueue(max = 3) {
		try {
			return await this.post('/api/admin/thumbs/tick', { max });
		} catch (error) {
			this._showError('队列处理失败，请稍后重试');
			throw error;
		}
	}
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.API = PicAPI.API;
