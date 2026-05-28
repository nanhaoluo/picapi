/**
 * PicAPI Admin - Security Hardening Module
 * DOM integrity, clipboard protection, idle timeout, anti-automation, HTML sanitizer
 * Requirements: 11.7, 11.8, 11.9, 11.11, 11.12, 11.13, 11.14
 */

'use strict';

(function() {
	const ANTI_AUTOMATION_WINDOW = 1000; // 1 second
	const ANTI_AUTOMATION_LIMIT = 10;
	const IDLE_WARNING_SECONDS = 60;
	const ALLOWED_TAGS = ['b', 'i', 'em', 'strong', 'a', 'p', 'br', 'ul', 'ol', 'li', 'span', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'code', 'blockquote', 'table', 'thead', 'tbody', 'tr', 'th', 'td'];
	const ALLOWED_ATTRS = ['href', 'title', 'class', 'id', 'target', 'rel'];

	PicAPI.SecurityHardening = {
		_domObserver: null,
		_idleTimer: null,
		_warningTimer: null,
		_countdownInterval: null,
		_apiCallTimestamps: [],
		_idleTimeoutSeconds: 0,

		/**
		 * Initialize all security hardening modules
		 */
		init() {
			this.initDOMIntegrity();
			this.initClipboardProtection();
			this.initAntiAutomation();
		},

		/**
		 * Monitor DOM for unauthorized script injection
		 * Requirements: 11.9
		 */
		initDOMIntegrity() {
			if (!window.MutationObserver) {
				console.warn('MutationObserver not supported');
				return;
			}

			if (this._domObserver) {
				this._domObserver.disconnect();
			}

			this._domObserver = new MutationObserver((mutations) => {
				for (let i = 0; i < mutations.length; i++) {
					const mutation = mutations[i];
					for (let j = 0; j < mutation.addedNodes.length; j++) {
						const node = mutation.addedNodes[j];
						if (node.nodeType === Node.ELEMENT_NODE && node.tagName === 'SCRIPT') {
							// Check if script has valid nonce
							const nonce = node.getAttribute('nonce') || '';
							if (!nonce) {
								console.error('DOM Integrity: unauthorized script injection detected');
								node.remove();
								this._reportViolation('script_injection', {
									src: node.src || 'inline',
								});
							}
						}
					}
				}
			});

			this._domObserver.observe(document.documentElement, {
				childList: true,
				subtree: true,
			});
		},

		/**
		 * Prevent copying of sensitive data
		 * Requirements: 11.12
		 */
		initClipboardProtection() {
			document.addEventListener('copy', (e) => {
				const selection = window.getSelection();
				if (!selection) return;

				const selectedNode = selection.anchorNode?.parentElement;
				if (!selectedNode) return;

				// Check if selection is within a sensitive element
				const sensitive = selectedNode.closest('[data-sensitive]');
				if (sensitive) {
					e.preventDefault();
					console.warn('Clipboard protection: copy of sensitive data blocked');
				}
			});
		},

		/**
		 * Initialize idle session timeout with countdown warning
		 * Requirements: 11.14
		 * @param {number} seconds - timeout in seconds
		 */
		initIdleTimeout(seconds) {
			if (typeof seconds !== 'number' || seconds <= 0) {
				console.error('initIdleTimeout: positive seconds required');
				return;
			}

			this._idleTimeoutSeconds = seconds;
			const warningAt = seconds - IDLE_WARNING_SECONDS;

			const resetTimers = () => {
				if (this._idleTimer) clearTimeout(this._idleTimer);
				if (this._warningTimer) clearTimeout(this._warningTimer);
				if (this._countdownInterval) {
					clearInterval(this._countdownInterval);
					this._countdownInterval = null;
				}

				// Hide warning if visible
				const warningEl = document.getElementById('idle-warning');
				if (warningEl) {
					warningEl.style.display = 'none';
				}

				// Set warning timer
				if (warningAt > 0) {
					this._warningTimer = setTimeout(() => {
						this._showIdleWarning();
					}, warningAt * 1000);
				}

				// Set logout timer
				this._idleTimer = setTimeout(() => {
					this._performIdleLogout();
				}, seconds * 1000);
			};

			// Activity events that reset the timer
			const events = ['mousedown', 'mousemove', 'keypress', 'scroll', 'touchstart', 'click'];
			events.forEach((evt) => {
				document.addEventListener(evt, resetTimers, { passive: true });
			});

			resetTimers();
		},

		/**
		 * Monitor for rapid API calls (anti-automation)
		 * Requirements: 11.7
		 */
		initAntiAutomation() {
			this._apiCallTimestamps = [];
		},

		/**
		 * Record an API call for anti-automation tracking
		 * @returns {boolean} true if allowed, false if rate exceeded
		 */
		recordApiCall() {
			const now = Date.now();
			this._apiCallTimestamps.push(now);

			// Remove timestamps older than the window
			const cutoff = now - ANTI_AUTOMATION_WINDOW;
			while (this._apiCallTimestamps.length > 0 && this._apiCallTimestamps[0] < cutoff) {
				this._apiCallTimestamps.shift();
			}

			if (this._apiCallTimestamps.length > ANTI_AUTOMATION_LIMIT) {
				console.warn('Anti-automation: rate limit exceeded');
				this._showCooldownWarning();
				return false;
			}

			return true;
		},

		/**
		 * Sanitize HTML using whitelist approach
		 * Requirements: 11.13
		 * @param {string} html - raw HTML string
		 * @returns {string} sanitized HTML
		 */
		sanitizeHTML(html) {
			if (typeof html !== 'string') {
				return '';
			}

			if (html.trim() === '') {
				return '';
			}

			const parser = new DOMParser();
			const doc = parser.parseFromString(html, 'text/html');
			const body = doc.body;

			if (!body) {
				return '';
			}

			return this._sanitizeNode(body);
		},

		/**
		 * Recursively sanitize DOM nodes
		 * @param {Node} node
		 * @returns {string}
		 * @private
		 */
		_sanitizeNode(node) {
			let result = '';

			for (let i = 0; i < node.childNodes.length; i++) {
				const child = node.childNodes[i];

				if (child.nodeType === Node.TEXT_NODE) {
					result += this._escapeHtml(child.textContent || '');
					continue;
				}

				if (child.nodeType !== Node.ELEMENT_NODE) {
					continue;
				}

				const tagName = child.tagName.toLowerCase();

				if (ALLOWED_TAGS.indexOf(tagName) === -1) {
					// Tag not allowed - include children only
					result += this._sanitizeNode(child);
					continue;
				}

				// Build allowed attributes
				let attrs = '';
				for (let j = 0; j < child.attributes.length; j++) {
					const attr = child.attributes[j];
					const attrName = attr.name.toLowerCase();

					if (ALLOWED_ATTRS.indexOf(attrName) === -1) {
						continue;
					}

					// Block javascript: URLs in href
					if (attrName === 'href') {
						const val = attr.value.trim().toLowerCase();
						if (val.startsWith('javascript:') || val.startsWith('data:')) {
							continue;
						}
					}

					attrs += ' ' + attrName + '="' + this._escapeAttr(attr.value) + '"';
				}

				const inner = this._sanitizeNode(child);

				// Self-closing tags
				if (tagName === 'br') {
					result += '<br />';
				} else {
					result += '<' + tagName + attrs + '>' + inner + '</' + tagName + '>';
				}
			}

			return result;
		},

		/**
		 * Escape HTML special characters
		 * @param {string} text
		 * @returns {string}
		 * @private
		 */
		_escapeHtml(text) {
			const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
			return text.replace(/[&<>"']/g, (c) => map[c]);
		},

		/**
		 * Escape attribute value
		 * @param {string} val
		 * @returns {string}
		 * @private
		 */
		_escapeAttr(val) {
			return val.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
		},

		/**
		 * Show idle timeout warning with countdown
		 * @private
		 */
		_showIdleWarning() {
			let warningEl = document.getElementById('idle-warning');
			if (!warningEl) {
				warningEl = document.createElement('div');
				warningEl.id = 'idle-warning';
				warningEl.className = 'idle-warning-overlay';
				document.body.appendChild(warningEl);
			}

			let remaining = IDLE_WARNING_SECONDS;
			warningEl.textContent = '会话即将过期，' + remaining + ' 秒后自动登出';
			warningEl.style.display = 'flex';

			if (this._countdownInterval) clearInterval(this._countdownInterval);
			this._countdownInterval = setInterval(() => {
				remaining--;
				if (remaining <= 0) {
					clearInterval(this._countdownInterval);
					this._countdownInterval = null;
					return;
				}
				warningEl.textContent = '会话即将过期，' + remaining + ' 秒后自动登出';
			}, 1000);
		},

		/**
		 * Perform idle logout
		 * @private
		 */
		_performIdleLogout() {
			console.warn('Idle timeout: logging out');
			window.location.href = '/login?reason=idle';
		},

		/**
		 * Show cooldown warning for anti-automation
		 * @private
		 */
		_showCooldownWarning() {
			if (PicAPI.UI && PicAPI.UI.showToast) {
				PicAPI.UI.showToast('操作过于频繁，请稍后再试', 'warning');
			}
		},

		/**
		 * Report security violation to server
		 * @param {string} type
		 * @param {Object} details
		 * @private
		 */
		_reportViolation(type, details) {
			try {
				const data = JSON.stringify({
					type: type,
					details: details,
					timestamp: Date.now(),
				});
				navigator.sendBeacon('/api/admin/security/violation', 
					new Blob([data], { type: 'application/json' }));
			} catch (err) {
				console.error('Failed to report violation:', err);
			}
		}
	};
})();
