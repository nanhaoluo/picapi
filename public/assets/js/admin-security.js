/**
 * 管理员操作双层加密工具
 */

const AdminSecurity = {
	// RSA 密钥缓存
	rsaKeyCache: new Map(),
	
	// 操作令牌有效期（60秒）
	TOKEN_VALIDITY: 60000,
	
	/**
	 * 生成 RSA 操作令牌
	 * @param {string} operation 操作类型 (create_admin|delete_admin|reset_admin_password)
	 * @returns {Promise<{tokenId: string, publicKey: string, expiresAt: number}>}
	 */
	async generateOperationToken(operation) {
		if (!operation) {
			throw new Error('操作类型不能为空');
		}
		
		const allowedOps = ['create_admin', 'delete_admin', 'reset_admin_password'];
		if (!allowedOps.includes(operation)) {
			throw new Error('无效的操作类型');
		}
		
		try {
			// 获取 SSL 令牌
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
				body: JSON.stringify({ operation })
			});
			
			if (!response.ok) {
				throw new Error(`HTTP ${response.status}`);
			}
			
			const data = await response.json();
			if (!data.success) {
				throw new Error(data.error || '令牌生成失败');
			}
			
			// 缓存公钥
			this.rsaKeyCache.set(data.token_id, {
				publicKey: data.public_key,
				expiresAt: data.expires_at * 1000,
				operation: operation
			});
			
			// 60秒后自动清理缓存
			setTimeout(() => {
				this.rsaKeyCache.delete(data.token_id);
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
	 * RSA 加密密码
	 * @param {string} password 明文密码
	 * @param {string} publicKeyPem PEM格式公钥
	 * @returns {Promise<string>} Base64编码的密文
	 */
	async rsaEncrypt(password, publicKeyPem) {
		if (!password) {
			throw new Error('密码不能为空');
		}
		
		if (!publicKeyPem) {
			throw new Error('公钥不能为空');
		}
		
		try {
			// 导入公钥
			const publicKey = await this.importPublicKey(publicKeyPem);
			
			// 将密码转换为 ArrayBuffer
			const encoder = new TextEncoder();
			const data = encoder.encode(password);
			
			// RSA-OAEP 加密
			const encrypted = await crypto.subtle.encrypt(
				{
					name: 'RSA-OAEP'
				},
				publicKey,
				data
			);
			
			// 转换为 Base64
			return this.arrayBufferToBase64(encrypted);
		} catch (error) {
			console.error('RSA加密失败:', error);
			throw new Error('密码加密失败');
		}
	},
	
	/**
	 * 导入 PEM 格式的公钥
	 * @param {string} pem PEM格式公钥
	 * @returns {Promise<CryptoKey>}
	 */
	async importPublicKey(pem) {
		// 移除 PEM 头尾和换行符
		const pemHeader = '-----BEGIN PUBLIC KEY-----';
		const pemFooter = '-----END PUBLIC KEY-----';
		const pemContents = pem
			.replace(pemHeader, '')
			.replace(pemFooter, '')
			.replace(/\s/g, '');
		
		// Base64 解码
		const binaryDer = this.base64ToArrayBuffer(pemContents);
		
		// 导入公钥
		return await crypto.subtle.importKey(
			'spki',
			binaryDer,
			{
				name: 'RSA-OAEP',
				hash: 'SHA-256'
			},
			true,
			['encrypt']
		);
	},
	
	/**
	 * 双层加密管理员操作密码
	 * @param {string} password 明文密码
	 * @param {string} operation 操作类型
	 * @returns {Promise<{operation_token_id: string, encrypted_password: string}>}
	 */
	async encryptAdminPassword(password, operation) {
		if (!password) {
			throw new Error('密码不能为空');
		}
		
		try {
			// 第一步：生成 RSA 操作令牌
			const token = await this.generateOperationToken(operation);
			
			// 第二步：使用公钥加密密码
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
	 * 获取 SSL 令牌
	 * @returns {string|null}
	 */
	getSSLToken() {
		// 从全局变量获取（dashboard_v1.php 中定义）
		return window.securityToken || null;
	},
	
	/**
	 * 获取 CSRF 令牌
	 * @returns {string}
	 */
	getCSRFToken() {
		// 从页面中获取
		const meta = document.querySelector('meta[name="csrf-token"]');
		if (meta) {
			return meta.getAttribute('content');
		}
		
		// 从全局变量获取
		return window.csrfToken || '';
	},
	
	/**
	 * Base64 转 ArrayBuffer
	 * @param {string} base64
	 * @returns {ArrayBuffer}
	 */
	base64ToArrayBuffer(base64) {
		const binaryString = atob(base64);
		const bytes = new Uint8Array(binaryString.length);
		for (let i = 0; i < binaryString.length; i++) {
			bytes[i] = binaryString.charCodeAt(i);
		}
		return bytes.buffer;
	},
	
	/**
	 * ArrayBuffer 转 Base64
	 * @param {ArrayBuffer} buffer
	 * @returns {string}
	 */
	arrayBufferToBase64(buffer) {
		const bytes = new Uint8Array(buffer);
		let binary = '';
		for (let i = 0; i < bytes.byteLength; i++) {
			binary += String.fromCharCode(bytes[i]);
		}
		return btoa(binary);
	},
	
	/**
	 * 验证密码强度
	 * @param {string} password
	 * @returns {{valid: boolean, errors: string[]}}
	 */
	validatePassword(password) {
		const errors = [];
		
		if (!password) {
			errors.push('密码不能为空');
			return { valid: false, errors };
		}
		
		if (password.length < 8) {
			errors.push('密码长度至少为8个字符');
		}
		
		if (!/\d/.test(password)) {
			errors.push('密码必须包含数字');
		}
		
		if (!/[!@#$%^&*(),.?":{}|<>]/.test(password)) {
			errors.push('密码必须包含特殊字符');
		}
		
		return {
			valid: errors.length === 0,
			errors
		};
	},
	
	/**
	 * 清理过期的令牌缓存
	 */
	cleanupExpiredTokens() {
		const now = Date.now();
		for (const [tokenId, data] of this.rsaKeyCache.entries()) {
			if (data.expiresAt < now) {
				this.rsaKeyCache.delete(tokenId);
			}
		}
	}
};

// 每30秒清理一次过期令牌
setInterval(() => {
	AdminSecurity.cleanupExpiredTokens();
}, 30000);

// 导出到全局
window.AdminSecurity = AdminSecurity;
