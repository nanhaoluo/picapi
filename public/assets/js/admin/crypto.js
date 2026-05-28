/**
 * PicAPI Admin - Crypto Module
 * AES-256-GCM encryption, RSA-OAEP key wrapping, HMAC signing, fingerprinting
 * Requirements: 11.1, 11.3, 11.4, 11.5, 11.6, 11.10
 */

'use strict';

(function() {
	const AES_KEY_BITS = 256;
	const AES_IV_BYTES = 12;
	const HMAC_ALGO = 'SHA-256';
	const RSA_HASH = 'SHA-1';
	const HANDSHAKE_URL = '/api/admin/crypto/handshake';
	const SESSION_URL = '/api/admin/crypto/session';
	const MAX_INIT_RETRIES = 3;

	PicAPI.Crypto = {
		sessionKey: null,
		serverPublicKey: null,
		hmacKey: null,
		deviceKeyPair: null,
		deviceId: '',
		_initialized: false,
		_initPromise: null,
		_fingerprintPromise: null,
		_fingerprintDetailsPromise: null,

		/**
		 * Initialize crypto module - perform key exchange
		 * @returns {Promise<boolean>}
		 */
		async init() {
			if (this._initialized) return true;
			if (this._initPromise) return this._initPromise;

			this._initPromise = this._init();
			const ok = await this._initPromise;
			if (!ok) {
				this._initPromise = null;
			}
			return ok;
		},

		async ensureReady() {
			if (this._initialized) return true;
			return this.init();
		},

		async _init() {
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
					await this.ensureDeviceCertificate();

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
					if (window.PicAPI?.State?.debug === true) {
						console.debug('Crypto module initialized');
					}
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
			if (this._fingerprintPromise) {
				return this._fingerprintPromise;
			}

			this._fingerprintPromise = (async () => {
				try {
					const cached = this._getCachedFingerprint();
					if (cached) return cached;

					const components = [
						screen.width + 'x' + screen.height,
						screen.availWidth + 'x' + screen.availHeight,
						screen.colorDepth || 0,
						window.devicePixelRatio || 1,
						Intl.DateTimeFormat().resolvedOptions().timeZone || '',
						navigator.language || '',
						navigator.languages ? navigator.languages.join(',') : '',
						navigator.platform || '',
						navigator.hardwareConcurrency || 'unknown',
						navigator.deviceMemory || 'unknown',
						navigator.maxTouchPoints || 0,
						navigator.vendor || '',
					];

					components.push(this._canvasFingerprint());
					components.push(this._webglFingerprint());
					components.push(this._audioFingerprint());
					components.push(this._fontFingerprint());

					const raw = components.join('|');
					const encoded = new TextEncoder().encode(raw);
					const hash = await crypto.subtle.digest('SHA-256', encoded);
					const fingerprint = this._toHex(new Uint8Array(hash));
					this._setCachedFingerprint(fingerprint);
					return fingerprint;
				} catch (err) {
					console.error('Crypto.getFingerprint failed:', err);
					this._fingerprintPromise = null;
					return '';
				}
			})();

			return this._fingerprintPromise;
		},

		async getFingerprintDetails() {
			if (this._fingerprintDetailsPromise) {
				return this._fingerprintDetailsPromise;
			}

			this._fingerprintDetailsPromise = (async () => {
				const browser = this._detectBrowser();
				const components = this._collectFingerprintComponents();
				const raw = Object.keys(components)
					.sort()
					.map((key) => key + '=' + components[key])
					.join('|');
				let hash = '';
				try {
					const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(raw));
					hash = this._toHex(new Uint8Array(digest));
				} catch (e) {
					hash = await this.getFingerprint();
				}

				return {
					hash: hash,
					browser: browser,
					components: components,
					raw: raw
				};
			})();

			return this._fingerprintDetailsPromise;
		},

		_collectFingerprintComponents() {
			return {
				screen: screen.width + 'x' + screen.height,
				availableScreen: screen.availWidth + 'x' + screen.availHeight,
				colorDepth: String(screen.colorDepth || 0),
				devicePixelRatio: String(window.devicePixelRatio || 1),
				timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || '',
				language: navigator.language || '',
				languages: navigator.languages ? navigator.languages.join(',') : '',
				platform: navigator.platform || '',
				hardwareConcurrency: String(navigator.hardwareConcurrency || 'unknown'),
				deviceMemory: String(navigator.deviceMemory || 'unknown'),
				maxTouchPoints: String(navigator.maxTouchPoints || 0),
				vendor: navigator.vendor || '',
				userAgent: navigator.userAgent || '',
				canvas: this._canvasFingerprint(),
				webgl: this._webglFingerprint(),
				audio: this._audioFingerprint(),
				fonts: this._fontFingerprint()
			};
		},

		_detectBrowser() {
			const ua = navigator.userAgent || '';
			const brands = navigator.userAgentData?.brands || [];
			const brandText = brands.map((b) => b.brand + ' ' + b.version).join(', ');

			let name = 'Unknown';
			let version = '';
			if (/Edg\/([\d.]+)/.test(ua)) {
				name = 'Microsoft Edge';
				version = RegExp.$1;
			} else if (/OPR\/([\d.]+)/.test(ua)) {
				name = 'Opera';
				version = RegExp.$1;
			} else if (/Firefox\/([\d.]+)/.test(ua)) {
				name = 'Firefox';
				version = RegExp.$1;
			} else if (/Chrome\/([\d.]+)/.test(ua) && !/Chromium/.test(ua)) {
				name = 'Chrome';
				version = RegExp.$1;
			} else if (/Version\/([\d.]+).*Safari/.test(ua)) {
				name = 'Safari';
				version = RegExp.$1;
			} else if (/Chromium\/([\d.]+)/.test(ua)) {
				name = 'Chromium';
				version = RegExp.$1;
			}

			return {
				name: name,
				version: version,
				engine: /AppleWebKit/.test(ua) ? 'Blink/WebKit' : (/Gecko\//.test(ua) ? 'Gecko' : 'Unknown'),
				brands: brandText,
				userAgent: ua
			};
		},

		async ensureDeviceCertificate() {
			const stored = await this._loadDeviceKeyPair();
			if (stored) {
				this.deviceKeyPair = stored.keyPair;
				this.deviceId = stored.deviceId;
				return stored;
			}

			const keyPair = await crypto.subtle.generateKey(
				{ name: 'ECDSA', namedCurve: 'P-256' },
				true,
				['sign', 'verify']
			);
			const publicSpki = await crypto.subtle.exportKey('spki', keyPair.publicKey);
			const privateJwk = await crypto.subtle.exportKey('jwk', keyPair.privateKey);
			const publicPem = this._spkiToPem(new Uint8Array(publicSpki));
			const digest = await crypto.subtle.digest('SHA-256', publicSpki);
			const deviceId = this._toHex(new Uint8Array(digest));
			try {
				localStorage.setItem('picapi_device_cert_v1', JSON.stringify({
					deviceId: deviceId,
					privateJwk: privateJwk,
					publicPem: publicPem
				}));
			} catch (e) {}
			this.deviceKeyPair = keyPair;
			this.deviceId = deviceId;
			return { keyPair, deviceId, publicPem };
		},

		async getDeviceCertificatePayload() {
			const cert = await this.ensureDeviceCertificate();
			return {
				device_id: cert.deviceId,
				public_key: cert.publicPem,
				algorithm: 'ECDSA-P256-SHA256'
			};
		},

		async signDeviceRequest(method, url, timestamp, body) {
			const cert = await this.ensureDeviceCertificate();
			const bodyHash = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(body || ''));
			const message = [method || 'POST', url || '', timestamp || '', cert.deviceId, this._toHex(new Uint8Array(bodyHash))].join('\n');
			const sig = await crypto.subtle.sign(
				{ name: 'ECDSA', hash: 'SHA-256' },
				cert.keyPair.privateKey,
				new TextEncoder().encode(message)
			);
			return {
				deviceId: cert.deviceId,
				signature: this._toBase64(new Uint8Array(sig))
			};
		},

		async _loadDeviceKeyPair() {
			try {
				const raw = localStorage.getItem('picapi_device_cert_v1');
				if (!raw) return null;
				const stored = JSON.parse(raw);
				if (!stored?.deviceId || !stored?.privateJwk || !stored?.publicPem) return null;
				const privateKey = await crypto.subtle.importKey(
					'jwk',
					stored.privateJwk,
					{ name: 'ECDSA', namedCurve: 'P-256' },
					true,
					['sign']
				);
				const publicKey = await this._importEcdsaPublicKey(stored.publicPem);
				return {
					deviceId: stored.deviceId,
					publicPem: stored.publicPem,
					keyPair: { privateKey, publicKey }
				};
			} catch (e) {
				return null;
			}
		},

		async _importEcdsaPublicKey(pem) {
			const body = pem.replace(/-----BEGIN PUBLIC KEY-----/, '').replace(/-----END PUBLIC KEY-----/, '').replace(/\s/g, '');
			const binary = atob(body);
			const bytes = new Uint8Array(binary.length);
			for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
			return crypto.subtle.importKey(
				'spki',
				bytes.buffer,
				{ name: 'ECDSA', namedCurve: 'P-256' },
				true,
				['verify']
			);
		},

		_spkiToPem(bytes) {
			let binary = '';
			for (let i = 0; i < bytes.length; i++) binary += String.fromCharCode(bytes[i]);
			const b64 = btoa(binary).replace(/(.{64})/g, '$1\n');
			return '-----BEGIN PUBLIC KEY-----\n' + b64 + '\n-----END PUBLIC KEY-----';
		},

		_getCachedFingerprint() {
			try {
				const raw = sessionStorage.getItem('picapi_fp_cache');
				if (!raw) return '';
				const cached = JSON.parse(raw);
				if (!cached || cached.expires < Date.now()) return '';
				return cached.value || '';
			} catch (e) {
				return '';
			}
		},

		_setCachedFingerprint(value) {
			try {
				sessionStorage.setItem('picapi_fp_cache', JSON.stringify({
					value,
					expires: Date.now() + 10 * 60 * 1000,
				}));
			} catch (e) {}
		},

		/**
		 * Canvas fingerprint component
		 * @returns {string}
		 * @private
		 */
		_canvasFingerprint() {
			try {
				const c = document.createElement('canvas');
				const ctx = c.getContext('2d');
				if (!ctx) return 'canvas-no-ctx';
				c.width = 200;
				c.height = 50;
				ctx.textBaseline = 'top';
				ctx.font = '14px Arial';
				ctx.fillStyle = '#f60';
				ctx.fillRect(125, 1, 62, 20);
				ctx.fillStyle = '#069';
				ctx.fillText('PicAPI FP', 2, 15);
				ctx.fillStyle = 'rgba(102,204,0,0.7)';
				ctx.fillText('PicAPI FP', 4, 17);
				return c.toDataURL();
			} catch (e) {
				return 'canvas-error';
			}
		},

		/**
		 * WebGL fingerprint component
		 * @returns {string}
		 * @private
		 */
		_webglFingerprint() {
			try {
				const c = document.createElement('canvas');
				const gl = c.getContext('webgl') || c.getContext('experimental-webgl');
				if (!gl) return 'webgl-none';
				const parts = [];
				const dbg = gl.getExtension('WEBGL_debug_renderer_info');
				if (dbg) {
					parts.push(gl.getParameter(dbg.UNMASKED_VENDOR_WEBGL) || '');
					parts.push(gl.getParameter(dbg.UNMASKED_RENDERER_WEBGL) || '');
				}
				parts.push(gl.getParameter(gl.VERSION) || '');
				return parts.join(',');
			} catch (e) {
				return 'webgl-error';
			}
		},

		/**
		 * Audio fingerprint component
		 * @returns {string}
		 * @private
		 */
		_audioFingerprint() {
			try {
				const AC = window.AudioContext || window.webkitAudioContext;
				if (!AC) return 'audio-none';
				const ctx = new AC();
				const analyser = ctx.createAnalyser();
				const result = String(analyser.frequencyBinCount);
				ctx.close();
				return result;
			} catch (e) {
				return 'audio-error';
			}
		},

		/**
		 * Font detection fingerprint component
		 * @returns {string}
		 * @private
		 */
		_fontFingerprint() {
			try {
				const baseFonts = ['monospace', 'sans-serif', 'serif'];
				const testFonts = ['Arial', 'Verdana', 'Times New Roman', 'Courier New', 'SimSun', 'SimHei'];
				const testStr = 'mmmmmmmmmmlli';
				const c = document.createElement('canvas');
				const ctx = c.getContext('2d');
				if (!ctx) return 'font-no-ctx';
				const baseW = {};
				baseFonts.forEach((f) => {
					ctx.font = '72px ' + f;
					baseW[f] = ctx.measureText(testStr).width;
				});
				const detected = [];
				testFonts.forEach((font) => {
					baseFonts.forEach((base) => {
						ctx.font = '72px ' + font + ',' + base;
						if (ctx.measureText(testStr).width !== baseW[base]) {
							detected.push(font);
						}
					});
				});
				return detected.join(',');
			} catch (e) {
				return 'font-error';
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

/**
 * PicAPI Admin - 加密存储模块
 * AES-256-GCM 加密 sessionStorage + XOR fallback
 */
PicAPI.EncryptedStorage = {
	VERSION_PREFIX: 'v2_',
	XOR_PREFIX: 'v2_xor_',
	cryptoKey: null,
	_initialized: false,

	/**
	 * Initialize: generate browser-fingerprint-derived key
	 */
	async init() {
		if (this._initialized) return true;

		try {
			if (typeof crypto !== 'undefined' && crypto.subtle) {
				this.cryptoKey = await this.generateKey();
				this._initialized = true;
				return true;
			}
		} catch (e) {
			console.warn('EncryptedStorage: Web Crypto unavailable, using XOR fallback');
		}

		// XOR fallback
		this._initialized = true;
		this.cryptoKey = null;
		return true;
	},

	/**
	 * Generate AES-256-GCM key from browser fingerprint
	 */
	async generateKey() {
		const fp = this.getBrowserFingerprint();
		const encoded = new TextEncoder().encode(fp);
		const hash = await crypto.subtle.digest('SHA-256', encoded);

		return crypto.subtle.importKey(
			'raw',
			hash,
			{ name: 'AES-GCM' },
			false,
			['encrypt', 'decrypt']
		);
	},

	/**
	 * Collect browser fingerprint components
	 */
	getBrowserFingerprint() {
		const parts = [
			navigator.userAgent || '',
			navigator.language || '',
			screen.width + 'x' + screen.height,
			Intl.DateTimeFormat().resolvedOptions().timeZone || '',
			navigator.platform || ''
		];
		return parts.join('|');
	},

	/**
	 * Encrypt and store value in sessionStorage
	 */
	async setItem(key, value) {
		if (!this._initialized) await this.init();

		if (typeof value !== 'string' || value.length === 0) return;

		try {
			if (this.cryptoKey) {
				const encrypted = await this._aesEncrypt(value);
				sessionStorage.setItem(key, this.VERSION_PREFIX + encrypted);
			} else {
				const seed = this.getBrowserFingerprint();
				const encoded = this.xorEncrypt(value, seed);
				sessionStorage.setItem(key, this.XOR_PREFIX + encoded);
			}
		} catch (e) {
			console.error('EncryptedStorage.setItem failed:', e);
		}
	},

	/**
	 * Read and decrypt value from sessionStorage
	 */
	async getItem(key) {
		if (!this._initialized) await this.init();

		const raw = sessionStorage.getItem(key);
		if (!raw) return null;

		try {
			if (raw.startsWith(this.VERSION_PREFIX) && !raw.startsWith(this.XOR_PREFIX)) {
				if (!this.cryptoKey) return null;
				const encrypted = raw.substring(this.VERSION_PREFIX.length);
				return await this._aesDecrypt(encrypted);
			}

			if (raw.startsWith(this.XOR_PREFIX)) {
				const encoded = raw.substring(this.XOR_PREFIX.length);
				const seed = this.getBrowserFingerprint();
				return this.xorDecrypt(encoded, seed);
			}

			// Unrecognized format
			return null;
		} catch (e) {
			console.error('EncryptedStorage.getItem failed, clearing corrupted entry:', e);
			sessionStorage.removeItem(key);
			return null;
		}
	},

	/**
	 * Remove item from sessionStorage
	 */
	removeItem(key) {
		sessionStorage.removeItem(key);
	},

	/**
	 * AES-256-GCM encrypt
	 * @returns {string} base64(iv):base64(ciphertext)
	 */
	async _aesEncrypt(plaintext) {
		const iv = crypto.getRandomValues(new Uint8Array(12));
		const encoded = new TextEncoder().encode(plaintext);

		const encrypted = await crypto.subtle.encrypt(
			{ name: 'AES-GCM', iv: iv },
			this.cryptoKey,
			encoded
		);

		return this._toBase64(iv) + ':' + this._toBase64(new Uint8Array(encrypted));
	},

	/**
	 * AES-256-GCM decrypt
	 * @param {string} ciphertext - base64(iv):base64(encrypted)
	 */
	async _aesDecrypt(ciphertext) {
		const colonIdx = ciphertext.indexOf(':');
		if (colonIdx === -1) throw new Error('Invalid ciphertext format');

		const iv = this._fromBase64(ciphertext.substring(0, colonIdx));
		const data = this._fromBase64(ciphertext.substring(colonIdx + 1));

		const decrypted = await crypto.subtle.decrypt(
			{ name: 'AES-GCM', iv: iv },
			this.cryptoKey,
			data
		);

		return new TextDecoder().decode(decrypted);
	},

	/**
	 * XOR encrypt fallback (non-HTTPS)
	 */
	xorEncrypt(text, seed) {
		if (!text || !seed) return '';
		let result = '';
		for (let i = 0; i < text.length; i++) {
			const charCode = text.charCodeAt(i) ^ seed.charCodeAt(i % seed.length);
			result += String.fromCharCode(charCode);
		}
		return btoa(result);
	},

	/**
	 * XOR decrypt fallback
	 */
	xorDecrypt(encoded, seed) {
		if (!encoded || !seed) return '';
		const text = atob(encoded);
		let result = '';
		for (let i = 0; i < text.length; i++) {
			const charCode = text.charCodeAt(i) ^ seed.charCodeAt(i % seed.length);
			result += String.fromCharCode(charCode);
		}
		return result;
	},

	_toBase64(bytes) {
		let binary = '';
		for (let i = 0; i < bytes.length; i++) {
			binary += String.fromCharCode(bytes[i]);
		}
		return btoa(binary);
	},

	_fromBase64(b64) {
		const binary = atob(b64);
		const bytes = new Uint8Array(binary.length);
		for (let i = 0; i < binary.length; i++) {
			bytes[i] = binary.charCodeAt(i);
		}
		return bytes;
	}
};

window.PicAPI = window.PicAPI || {};
window.PicAPI.EncryptedStorage = PicAPI.EncryptedStorage;
