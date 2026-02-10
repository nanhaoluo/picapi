/**
 * PicAPI Admin V2 - Theme Engine
 * Handles light/dark mode switching and persistence
 * Requirements: 2.1, 2.2, 2.3, 2.4
 */

'use strict';

(function() {
	const STORAGE_KEY = 'picapi_theme';
	const VALID_THEMES = ['light', 'dark'];
	const TRANSITION_DURATION = 350;

	PicAPI.Theme = {
		current: 'light',
		_mediaQuery: null,
		_systemChangeHandler: null,

		/**
		 * Initialize theme engine
		 * Reads saved preference from localStorage, falls back to system preference
		 */
		init() {
			const saved = this._loadSaved();
			if (saved && VALID_THEMES.indexOf(saved) !== -1) {
				this.apply(saved);
			} else {
				// No saved preference - use system color scheme
				const systemDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
				this.apply(systemDark ? 'dark' : 'light');
			}

			// Listen for system theme changes
			this._initSystemListener();

			// Bind toggle button
			const toggleBtn = document.getElementById('theme-toggle-btn');
			if (toggleBtn) {
				toggleBtn.addEventListener('click', () => this.toggle());
			}
		},

		/**
		 * Toggle between light and dark mode
		 */
		toggle() {
			const next = this.current === 'light' ? 'dark' : 'light';
			this.apply(next);
		},

		/**
		 * Apply a specific theme
		 * @param {string} theme - 'light' or 'dark'
		 */
		apply(theme) {
			if (VALID_THEMES.indexOf(theme) === -1) {
				console.error('Invalid theme value:', theme);
				return;
			}

			const root = document.documentElement;

			// Enable transition animation
			root.setAttribute('data-theme-transitioning', '');

			// Set theme attribute
			if (theme === 'dark') {
				root.setAttribute('data-theme', 'dark');
			} else {
				root.removeAttribute('data-theme');
			}

			this.current = theme;
			this._persist(theme);

			// Update toggle button text
			const toggleBtn = document.getElementById('theme-toggle-btn');
			if (toggleBtn) {
				toggleBtn.textContent = theme === 'dark' ? '浅色模式' : '深色模式';
			}

			// Remove transition class after animation completes
			setTimeout(() => {
				root.removeAttribute('data-theme-transitioning');
			}, TRANSITION_DURATION);
		},

		/**
		 * Register callback for system theme changes
		 * @param {Function} callback - receives new theme string
		 */
		onSystemChange(callback) {
			if (typeof callback !== 'function') {
				console.error('onSystemChange requires a function callback');
				return;
			}

			if (!window.matchMedia) {
				return;
			}

			const mq = window.matchMedia('(prefers-color-scheme: dark)');
			const handler = (e) => {
				callback(e.matches ? 'dark' : 'light');
			};

			if (mq.addEventListener) {
				mq.addEventListener('change', handler);
			} else if (mq.addListener) {
				mq.addListener(handler);
			}
		},

		/**
		 * Initialize system color scheme listener
		 * Auto-applies system theme only when no user preference is saved
		 * @private
		 */
		_initSystemListener() {
			this.onSystemChange((systemTheme) => {
				// Only auto-switch if user hasn't explicitly set a preference
				const saved = this._loadSaved();
				if (!saved) {
					this.apply(systemTheme);
				}
			});
		},

		/**
		 * Load saved theme from localStorage
		 * @returns {string|null}
		 * @private
		 */
		_loadSaved() {
			try {
				return localStorage.getItem(STORAGE_KEY);
			} catch (e) {
				console.error('Failed to read theme from localStorage:', e);
				return null;
			}
		},

		/**
		 * Persist theme preference to localStorage
		 * @param {string} theme
		 * @private
		 */
		_persist(theme) {
			try {
				localStorage.setItem(STORAGE_KEY, theme);
			} catch (e) {
				console.error('Failed to save theme to localStorage:', e);
			}
		}
	};
})();
