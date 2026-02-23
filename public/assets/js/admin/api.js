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
     * Client-side AES-256-GCM encryption compatible with server decryptClientData
     * Generates a temporary key, encrypts data, returns {key, iv, data} in hex
     * @param {Object} data - plaintext object to encrypt
     * @returns {Promise<Object|null>} {key: hex, iv: hex, data: hex} or null on failure
     * @private
     */
    async _clientEncrypt(data) {
        if (!window.crypto || !window.crypto.subtle) {
            return null;
        }

        if (!data || typeof data !== 'object') {
            console.error('_clientEncrypt: data must be an object');
            return null;
        }

        try {
            const key = await crypto.subtle.generateKey(
                { name: 'AES-GCM', length: this._AES_KEY_BITS },
                true,
                ['encrypt']
            );

            const iv = crypto.getRandomValues(new Uint8Array(this._AES_IV_BYTES));
            const encoded = new TextEncoder().encode(JSON.stringify(data));

            const encrypted = await crypto.subtle.encrypt(
                { name: 'AES-GCM', iv: iv },
                key,
                encoded
            );

            const exportedKey = await crypto.subtle.exportKey('raw', key);

            return {
                key: this._toHex(new Uint8Array(exportedKey)),
                iv: this._toHex(iv),
                data: this._toHex(new Uint8Array(encrypted))
            };
        } catch (e) {
            console.error('_clientEncrypt failed:', e);
            return null;
        }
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

    // Check if URL is a sensitive endpoint
    _isSensitive(url) {
        for (let i = 0; i < this._sensitivePatterns.length; i++) {
            if (url.indexOf(this._sensitivePatterns[i]) !== -1) {
                return true;
            }
        }
        return false;
    },

    // 基础请求方法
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
        if (bodyStr && this._isSensitive(url)) {
            try {
                const plainObj = JSON.parse(bodyStr);
                const encrypted = await this._clientEncrypt(plainObj);
                if (encrypted) {
                    bodyStr = JSON.stringify(encrypted);
                    mergedOptions.body = bodyStr;
                    mergedOptions.headers['X-Client-Encrypted'] = '1';
                }
            } catch (e) {
                console.warn('Access-control encryption failed, sending plaintext:', e);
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
            } catch (e) {
                console.warn('HMAC signing failed:', e);
            }
        }
        
        // 速率限制检查
        const now = Date.now();
        if (now - PicAPI.State.lastApiCall < 100) {
            await new Promise(resolve => setTimeout(resolve, 100));
        }
        PicAPI.State.lastApiCall = now;
        
        try {
            const response = await fetch(url, mergedOptions);
            
            // 处理HTTP错误
            if (!response.ok) {
                const errorData = await response.json().catch(() => ({}));
                const error = new Error(errorData.error || `HTTP ${response.status}: ${response.statusText}`);
                error.status = response.status;
                throw error;
            }
            
            let data = await response.json();

            // Decrypt encrypted responses
            if (data && data.encrypted === true && PicAPI.Crypto && PicAPI.Crypto._initialized) {
                try {
                    const decrypted = await PicAPI.Crypto.decrypt(data);
                    if (decrypted) {
                        data = JSON.parse(decrypted);
                    }
                } catch (e) {
                    console.warn('Response decryption failed:', e);
                }
            }

            return data;
        } catch (error) {
            throw error;
        }
    },
    
    // GET请求
    async get(url) {
        return this.request(url, { method: 'GET' });
    },
    
    // POST请求
    async post(url, data, options = {}) {
        return this.request(url, {
            method: 'POST',
            body: JSON.stringify(data),
            ...options
        });
    },
    
    // PUT请求
    async put(url, data, options = {}) {
        return this.request(url, {
            method: 'PUT',
            body: JSON.stringify(data),
            ...options
        });
    },
    
    // DELETE请求
    async delete(url, data, options = {}) {
        return this.request(url, {
            method: 'DELETE',
            body: JSON.stringify(data),
            ...options
        });
    },
    
    // ==================== 统计相关 ====================
    async getStats() {
        return this.get('/api/admin/stats');
    },
    
    // ==================== 图片相关 ====================
    async getImages(page = 1, pageSize = 50, filters = {}) {
        const params = new URLSearchParams({
            page,
            page_size: pageSize,
            ...filters
        });
        return this.get(`/api/admin/images?${params}`);
    },
    
    async deleteImage(hash) {
        return this.delete('/api/admin/images/delete', { hash });
    },
    
    async batchDeleteImages(hashes) {
        return this.delete('/api/admin/images/batch-delete', { hashes });
    },
    
    async restoreImage(hash) {
        return this.post('/api/admin/images/restore', { hash });
    },
    
    async permanentDeleteImage(hash) {
        return this.delete('/api/admin/images/permanent-delete', { hash });
    },
    
    // ==================== 用户相关 ====================
    async getUsers() {
        return this.get('/api/admin/users');
    },
    
    async createUser(userData) {
        return this.post('/api/admin/users/create', userData);
    },
    
    async updateUser(userId, userData) {
        return this.put(`/api/admin/users/${userId}`, userData);
    },
    
    async deleteUser(userId) {
        return this.delete(`/api/admin/users/${userId}`);
    },
    
    async resetUserPassword(userId) {
        return this.post(`/api/admin/users/${userId}/reset-password`);
    },
    
    // ==================== 安全相关 ====================
    async requestSecurityToken() {
        return this.post('/api/admin/security/token', {});
    },
    
    async verifySecurityToken(tokenId, code) {
        return this.post('/api/admin/security/token/verify', { token_id: tokenId, code });
    },
    
    async renewSecurityToken(token, fingerprint) {
        return this.post('/api/admin/security/token/renew', {
            token: token,
            fingerprint: fingerprint
        }, { skipToken: true });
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
        return this.get('/api/admin/firewall/rules');
    },
    
    async addFirewallRule(rule) {
        return this.post('/api/admin/firewall/rules', rule);
    },
    
    async deleteFirewallRule(ruleId) {
        return this.delete(`/api/admin/firewall/rules/${ruleId}`);
    },
    
    // ==================== 队列相关 ====================
    async tickQueue(max = 3) {
        return this.post('/api/admin/thumbs/tick', { max });
    }
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.API = PicAPI.API;
