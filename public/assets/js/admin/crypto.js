/**
 * PicAPI Admin V2 - Crypto Module
 * AES-256-GCM encryption, RSA-OAEP key wrapping, HMAC signing, fingerprinting
 * Requirements: 11.1, 11.3, 11.4, 11.5, 11.6, 11.10
 */

'use strict';

(function() {
	const AES_KEY_BITS = 256;
	const AES_IV_BYTES = 12;
	const HMAC_ALGO = 'SHA-256';
	const RSA_HASH = 'SHA-256';
	const HANDSHAKE_URL = '/api/admin/crypto/handshake';
	const SESSION_URL = '/api/admin/crypto/session';
	const MAX_INIT_RETRIES = 3;

	PicAPI.Crypto = {
		sessionKey: null,
		serverPublicKey: null,
		hmacKey: null,
		_initialized: false,

		/**
		 * Initialize crypto module - perform key exchange
		 * @returns {Promise<boolean>}
		 */
		async init() {
			let retries = 0;

			while (retries < MAX_INIT_RETRIES) {
				try {
					// Step 1: Get server RSA public key
					const handshakeResp = await fetch(HANDSHAKE_URL, {
						method: 'POST',
						headers: {
							'Content-Type': 'application/json',
							'X-CSRF-Token': PicAPI.State?.csrfToken || '',
						},
					});

					if (!handshakeResp.ok) {
						throw new Error('Handshake failed: HTTP ' + handshakeResp.status);
					}

					const handshakeData = await handshakeResp.json();
					if (!handshakeData.publicKey) {
						throw new Error('No public key in handshake response');
					}

					// Import RSA public key
					this.serverPublicKey = await this._importRsaPublicKey(handshakeData.publicKey);

					// Step 2: Generate AES session key
					this.sessionKey = await crypto.subtle.generateKey(
						{ name: 'AES-GCM', length: AES_KEY_BITS },
						true,
						['encrypt', 'decrypt']
					);

					// Step 3: Generate HMAC key
					this.hmacKey = await crypto.subtle.generateKey(
						{ name: 'HMAC', hash: HMAC_ALGO },
						true,
						['sign', 'verify']
					);

					// Step 4: Wrap AES key with RSA and send to server
					const wrappedKey = await this.wrapKey(this.sessionKey);
					const wrappedHmac = await this._exportHmacKey();

					const sessionResp = await fetch(SESSION_URL, {
						method: 'POST',
						headers: {
							'Content-Type': 'application/json',
							'X-CSRF-Token': PicAPI.State?.csrfToken || '',
						},
						body: JSON.stringify({
							encryptedKey: wrappedKey,
							hmacKey: wrappedHmac,
						}),
					});

					if (!sessionResp.ok) {
						throw new Error('Session key exchange failed: HTTP ' + sessionResp.status);
					}

					this._initialized = true;
					console.log('Crypto module initialized');
					return true;

				} catch (err) {
					retries++;
					console.error('Crypto init attempt ' + retries + ' failed:', err);

					if (retries >= MAX_INIT_RETRIES) {
						console.error('Crypto init failed after ' + MAX_INIT_RETRIES + ' retries');
						return false;
					}

					// Wait before retry
					await new Promise((r) => setTimeout(r, 1000 * retries));
				}
			}

			return false;
		},

		/**
		 * Encrypt data using AES-256-GCM
		 * @param {string} data - plaintext to encrypt
		 * @returns {Promise<Object>} {iv, ciphertext, tag} base64-encoded
		 */
		async encrypt(data) {
			if (!this.sessionKey) {
				console.error('Crypto.encrypt: session key not initialized');
				return null;
			}

			if (typeof data !== 'string') {
				console.error('Crypto.encrypt: data must be a string');
				return null;
			}

			try {
				const iv = crypto.getRandomValues(new Uint8Array(AES_IV_BYTES));
				const encoded = new TextEncoder().encode(data);

				const encrypted = await crypto.subtle.encrypt(
					{ name: 'AES-GCM', iv: iv, tagLength: 128 },
					this.sessionKey,
					encoded
				);

				// AES-GCM appends the tag to the ciphertext
				const encryptedArray = new Uint8Array(encrypted);
				const ciphertext = encryptedArray.slice(0, encryptedArray.length - 16);
				const tag = encryptedArray.slice(encryptedArray.length - 16);

				return {
					encrypted: true,
					iv: this._toBase64(iv),
					ciphertext: this._toBase64(ciphertext),
					tag: this._toBase64(tag),
				};
			} catch (err) {
				console.error('Crypto.encrypt failed:', err);
				return null;
			}
		},

		/**
		 * Decrypt payload using AES-256-GCM
		 * @param {Object} payload - {iv, ciphertext, tag} base64-encoded
		 * @returns {Promise<string>} decrypted plaintext
		 */
		async decrypt(payload) {
			if (!this.sessionKey) {
				console.error('Crypto.decrypt: session key not initialized');
				return null;
			}

			if (!payload || !payload.iv || !payload.ciphertext || !payload.tag) {
				console.error('Crypto.decrypt: invalid payload');
				return null;
			}

			try {
				const iv = this._fromBase64(payload.iv);
				const ciphertext = this._fromBase64(payload.ciphertext);
				const tag = this._fromBase64(payload.tag);

				// Reconstruct: ciphertext + tag (AES-GCM format)
				const combined = new Uint8Array(ciphertext.length + tag.length);
				combined.set(ciphertext, 0);
				combined.set(tag, ciphertext.length);

				const decrypted = await crypto.subtle.decrypt(
					{ name: 'AES-GCM', iv: iv, tagLength: 128 },
					this.sessionKey,
					combined
				);

				return new TextDecoder().decode(decrypted);
			} catch (err) {
				console.error('Crypto.decrypt failed:', err);
				return null;
			}
		},

		/**
		 * Wrap AES key using RSA-OAEP
		 * @param {CryptoKey} aesKey
		 * @returns {Promise<string>} base64-encoded wrapped key
		 */
		async wrapKey(aesKey) {
			if (!this.serverPublicKey) {
				console.error('Crypto.wrapKey: server public key not available');
				return null;
			}

			try {
				const wrapped = await crypto.subtle.wrapKey(
					'raw',
					aesKey,
					this.serverPublicKey,
					{ name: 'RSA-OAEP' }
				);
				return this._toBase64(new Uint8Array(wrapped));
			} catch (err) {
				console.error('Crypto.wrapKey failed:', err);
				return null;
			}
		},

		/**
		 * Compute HMAC-SHA256 signature
		 * @param {string} url - request URL
		 * @param {string} timestamp - unix timestamp string
		 * @param {string} body - request body string
		 * @returns {Promise<string>} hex-encoded signature
		 */
		async sign(url, timestamp, body) {
			if (!this.hmacKey) {
				console.error('Crypto.sign: HMAC key not initialized');
				return '';
			}

			try {
				const message = url + timestamp + (body || '');
				const encoded = new TextEncoder().encode(message);

				const sig = await crypto.subtle.sign('HMAC', this.hmacKey, encoded);
				return this._toHex(new Uint8Array(sig));
			} catch (err) {
				console.error('Crypto.sign failed:', err);
				return '';
			}
		},

		/**
		 * Compute browser fingerprint hash
		 * @returns {Promise<string>} SHA-256 hex hash
		 */
		async getFingerprint() {
			try {
				const components = [
					screen.width + 'x' + screen.height,
					Intl.DateTimeFormat().resolvedOptions().timeZone || '',
					navigator.language || '',
					navigator.platform || '',
					screen.colorDepth || 0,
				];

				const raw = components.join('|');
				const encoded = new TextEncoder().encode(raw);
				const hash = await crypto.subtle.digest('SHA-256', encoded);
				return this._toHex(new Uint8Array(hash));
			} catch (err) {
				console.error('Crypto.getFingerprint failed:', err);
				return '';
			}
		},

		/**
		 * Import RSA public key from PEM string
		 * @param {string} pem
		 * @returns {Promise<CryptoKey>}
		 * @private
		 */
		async _importRsaPublicKey(pem) {
			const pemBody = pem
				.replace(/-----BEGIN PUBLIC KEY-----/, '')
				.replace(/-----END PUBLIC KEY-----/, '')
				.replace(/\s/g, '');

			const binary = atob(pemBody);
			const bytes = new Uint8Array(binary.length);
			for (let i = 0; i < binary.length; i++) {
				bytes[i] = binary.charCodeAt(i);
			}

			return crypto.subtle.importKey(
				'spki',
				bytes.buffer,
				{ name: 'RSA-OAEP', hash: RSA_HASH },
				false,
				['wrapKey', 'encrypt']
			);
		},

		/**
		 * Export HMAC key as base64 for server
		 * @returns {Promise<string>}
		 * @private
		 */
		async _exportHmacKey() {
			if (!this.hmacKey) return '';
			try {
				const raw = await crypto.subtle.exportKey('raw', this.hmacKey);
				return this._toBase64(new Uint8Array(raw));
			} catch (err) {
				console.error('Failed to export HMAC key:', err);
				return '';
			}
		},

		/**
		 * Convert Uint8Array to base64
		 * @param {Uint8Array} bytes
		 * @returns {string}
		 * @private
		 */
		_toBase64(bytes) {
			let binary = '';
			for (let i = 0; i < bytes.length; i++) {
				binary += String.fromCharCode(bytes[i]);
			}
			return btoa(binary);
		},

		/**
		 * Convert base64 to Uint8Array
		 * @param {string} b64
		 * @returns {Uint8Array}
		 * @private
		 */
		_fromBase64(b64) {
			const binary = atob(b64);
			const bytes = new Uint8Array(binary.length);
			for (let i = 0; i < binary.length; i++) {
				bytes[i] = binary.charCodeAt(i);
			}
			return bytes;
		},

		/**
		 * Convert Uint8Array to hex string
		 * @param {Uint8Array} bytes
		 * @returns {string}
		 * @private
		 */
		_toHex(bytes) {
			let hex = '';
			for (let i = 0; i < bytes.length; i++) {
				hex += bytes[i].toString(16).padStart(2, '0');
			}
			return hex;
		}
	};
})();
