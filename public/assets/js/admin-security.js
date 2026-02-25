/**
 * 管理员操作双层加密工具
 * V1/V2 统一版本 - 兼容 PicAPI 模块化架构
 */

'use strict';

const AdminSecurity = {
	// RSA key cache
	rsaKeyCache: new Map(),

	// Operation token validity (60 seconds)
	TOKEN_VALIDITY: 60000,

	// Password policy constants
	MIN_PASSWORD_LENGTH: 8,
	ALLOWED_OPERATIONS: ['create_admin', 'delete_admin', 'reset_admin_password'],

	/**
	 * Generate RSA operation token from server
	 * @param {string} operation - operation type
	 * @returns {Promise<{tokenId: string, publicKey: string, expiresAt: number}>}
	 */
	async generateOperationToken(operation) {
		if (!operation || typeof operation !== 'string') {
			throw new Error('操作类型不能为空');
		}

		if (this.ALLOWED_OPERATIONS.indexOf(operation) === -1) {
			throw new Error('无效的操作类型: ' + operation);
		}

		try {
			const sslToken = this.getSSLToken();
			if (!sslToken) {
				throw new Error('SSL令牌未初始化，请刷新页面');
			}

			const response = await fetch('/api/admin/security/operation-token', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-Security-Token': sslToken,
					'X-CSRF-Token': this.getCSRFToken()
				},
				body: JSON.stringify({ operation: operation })
			});

			if (!response.ok) {
				const errData = await response.json().catch(() => ({}));
				throw new Error(errData.error || 'HTTP ' + response.status);
			}

			const data = await response.json();
			if (!data.success) {
				throw new Error(data.error || '令牌生成失败');
			}

			if (!data.token_id || !data.public_key) {
				throw new Error('服务器返回数据不完整');
			}

			// Cache public key
			this.rsaKeyCache.set(data.token_id, {
				publicKey: data.public_key,
				expiresAt: data.expires_at * 1000,
				operation: operation
			});

			// Auto-cleanup after validity period
			const tokenId = data.token_id;
			setTimeout(() => {
				this.rsaKeyCache.delete(tokenId);
			}, this.TOKEN_VALIDITY);

			return {
				tokenId: data.token_id,
				publicKey: data.public_key,
				expiresAt: data.expires_at
			};
		} catch (error) {
			console.error('生成操作令牌失败:', error);
			throw error;
		}
	},

	/**
	 * RSA-OAEP encrypt password with public key
	 * @param {string} password - plaintext password
	 * @param {string} publicKeyPem - PEM format public key
	 * @returns {Promise<string>} Base64 encoded ciphertext
	 */
	async rsaEncrypt(password, publicKeyPem) {
		if (!password || typeof password !== 'string') {
			throw new Error('密码不能为空');
		}

		if (!publicKeyPem || typeof publicKeyPem !== 'string') {
			throw new Error('公钥不能为空');
		}

		if (!window.crypto || !window.crypto.subtle) {
			throw new Error('浏览器不支持 Web Crypto API');
		}

		try {
			const publicKey = await this.importPublicKey(publicKeyPem);
			const encoder = new TextEncoder();
			const data = encoder.encode(password);

			const encrypted = await crypto.subtle.encrypt(
				{ name: 'RSA-OAEP' },
				publicKey,
				data
			);

			return this.arrayBufferToBase64(encrypted);
		} catch (error) {
			console.error('RSA加密失败:', error);
			throw new Error('密码加密失败');
		}
	},

	/**
	 * Import PEM format public key
	 * @param {string} pem - PEM public key string
	 * @returns {Promise<CryptoKey>}
	 */
	async importPublicKey(pem) {
		if (!pem || typeof pem !== 'string') {
			throw new Error('PEM公钥格式无效');
		}

		try {
			const pemContents = pem
				.replace('-----BEGIN PUBLIC KEY-----', '')
				.replace('-----END PUBLIC KEY-----', '')
				.replace(/\s/g, '');

			if (pemContents.length === 0) {
				throw new Error('PEM公钥内容为空');
			}

			const binaryDer = this.base64ToArrayBuffer(pemContents);

			return await crypto.subtle.importKey(
				'spki',
				binaryDer,
				{ name: 'RSA-OAEP', hash: 'SHA-256' },
				true,
				['encrypt']
			);
		} catch (error) {
			console.error('导入公钥失败:', error);
			throw new Error('公钥导入失败');
		}
	},

	/**
	 * Double-layer encrypt admin operation password
	 * Layer 1: SSL security token (access control)
	 * Layer 2: RSA operation token (per-operation)
	 * @param {string} password - plaintext password
	 * @param {string} operation - operation type
	 * @returns {Promise<{operation_token_id: string, encrypted_password: string}>}
	 */
	async encryptAdminPassword(password, operation) {
		if (!password || typeof password !== 'string') {
			throw new Error('密码不能为空');
		}

		if (!operation || typeof operation !== 'string') {
			throw new Error('操作类型不能为空');
		}

		try {
			// Step 1: Generate RSA operation token
			const token = await this.generateOperationToken(operation);

			// Step 2: Encrypt password with RSA public key
			const encryptedPassword = await this.rsaEncrypt(password, token.publicKey);

			return {
				operation_token_id: token.tokenId,
				encrypted_password: encryptedPassword
			};
		} catch (error) {
			console.error('双层加密失败:', error);
			throw error;
		}
	},

	/**
	 * Get SSL security token - compatible with both V1 and V2
	 * @returns {string|null}
	 */
	getSSLToken() {
		// V2: PicAPI.State
		if (typeof PicAPI !== 'undefined' && PicAPI.State && PicAPI.State.securityToken) {
			return PicAPI.State.securityToken;
		}

		// V1: global variable
		if (typeof window.securityToken !== 'undefined' && window.securityToken) {
			return window.securityToken;
		}

		return null;
	},

	/**
	 * Get CSRF token - compatible with both V1 and V2
	 * @returns {string}
	 */
	getCSRFToken() {
		// V2: PicAPI.State
		if (typeof PicAPI !== 'undefined' && PicAPI.State && PicAPI.State.csrfToken) {
			return PicAPI.State.csrfToken;
		}

		// V1: global variable
		if (typeof window.csrfToken !== 'undefined' && window.csrfToken) {
			return window.csrfToken;
		}

		// Fallback: meta tag
		const meta = document.querySelector('meta[name="csrf-token"]');
		if (meta) {
			return meta.getAttribute('content') || '';
		}

		return '';
	},

	/**
	 * Validate password strength (unified policy)
	 * @param {string} password
	 * @returns {{valid: boolean, errors: string[]}}
	 */
	validatePassword(password) {
		const errors = [];

		if (!password || typeof password !== 'string') {
			errors.push('密码不能为空');
			return { valid: false, errors: errors };
		}

		if (password.length < this.MIN_PASSWORD_LENGTH) {
			errors.push('密码长度至少为' + this.MIN_PASSWORD_LENGTH + '个字符');
		}

		if (!/\d/.test(password)) {
			errors.push('密码必须包含数字');
		}

		if (!/[!@#$%^&*(),.?":{}|<>]/.test(password)) {
			errors.push('密码必须包含特殊字符');
		}

		return {
			valid: errors.length === 0,
			errors: errors
		};
	},

	/**
	 * Base64 to ArrayBuffer
	 * @param {string} base64
	 * @returns {ArrayBuffer}
	 */
	base64ToArrayBuffer(base64) {
		if (!base64 || typeof base64 !== 'string') {
			return new ArrayBuffer(0);
		}
		try {
			const binaryString = atob(base64);
			const bytes = new Uint8Array(binaryString.length);
			for (let i = 0; i < binaryString.length; i++) {
				bytes[i] = binaryString.charCodeAt(i);
			}
			return bytes.buffer;
		} catch (error) {
			console.error('Base64 解码失败:', error);
			return new ArrayBuffer(0);
		}
	},

	/**
	 * ArrayBuffer to Base64
	 * @param {ArrayBuffer} buffer
	 * @returns {string}
	 */
	arrayBufferToBase64(buffer) {
		if (!buffer) return '';
		const bytes = new Uint8Array(buffer);
		let binary = '';
		for (let i = 0; i < bytes.byteLength; i++) {
			binary += String.fromCharCode(bytes[i]);
		}
		return btoa(binary);
	},

	/**
	 * Cleanup expired token cache entries
	 */
	cleanupExpiredTokens() {
		try {
			const now = Date.now();
			for (const [tokenId, data] of this.rsaKeyCache.entries()) {
				if (data.expiresAt < now) {
					this.rsaKeyCache.delete(tokenId);
				}
			}
		} catch (error) {
			console.error('清理过期令牌失败:', error);
		}
	}
};

// Periodic cleanup of expired tokens
setInterval(() => {
	AdminSecurity.cleanupExpiredTokens();
}, 30000);

// Export to global scope
window.AdminSecurity = AdminSecurity;
