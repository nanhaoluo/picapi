/**
 * PicAPI Admin V2 - Animation Engine
 * Canvas particle network, 3D tilt, count-up, stagger, shimmer, ripple, scroll fade-in
 * Requirements: 3.1, 3.2, 3.3, 3.4, 3.7, 3.8, 3.11
 */

'use strict';

(function() {
	const PARTICLE_DENSITY = 0.00004; // particles per square pixel
	const PARTICLE_MIN = 30;
	const PARTICLE_MAX = 120;
	const PARTICLE_SPEED = 0.3;
	const CONNECTION_DISTANCE = 150;
	const TILT_MAX_DEG = 8;
	const COUNT_UP_DEFAULT_DURATION = 1200;
	const STAGGER_DELAY = 60;
	const RIPPLE_DURATION = 500;

	PicAPI.Animations = {
		particleCanvas: null,
		animationFrameId: null,
		_particles: [],
		_resizeHandler: null,
		_scrollObserver: null,
		_tiltCards: new WeakSet(),

		/**
		 * Initialize animation engine
		 * Sets up particle background if canvas exists
		 */
		init() {
			const canvas = document.getElementById('particle-canvas');
			if (canvas && !this._isPowerSave()) {
				this.initParticles(canvas);
			}
		},

		/**
		 * Destroy all animations and release resources
		 */
		destroy() {
			if (this.animationFrameId !== null) {
				cancelAnimationFrame(this.animationFrameId);
				this.animationFrameId = null;
			}

			if (this._resizeHandler) {
				window.removeEventListener('resize', this._resizeHandler);
				this._resizeHandler = null;
			}

			if (this._scrollObserver) {
				this._scrollObserver.disconnect();
				this._scrollObserver = null;
			}

			this._particles = [];
			this.particleCanvas = null;
		},

		/**
		 * Initialize Canvas particle network background
		 * @param {HTMLCanvasElement} canvas
		 */
		initParticles(canvas) {
			if (!canvas || !(canvas instanceof HTMLCanvasElement)) {
				console.error('initParticles: valid canvas element required');
				return;
			}

			this.particleCanvas = canvas;
			const ctx = canvas.getContext('2d');
			if (!ctx) {
				console.error('initParticles: cannot get 2d context');
				return;
			}

			const resize = () => {
				canvas.width = canvas.offsetWidth;
				canvas.height = canvas.offsetHeight;
				// Adjust particle count on resize
				const newArea = canvas.width * canvas.height;
				const target = Math.max(PARTICLE_MIN, Math.min(PARTICLE_MAX, Math.round(newArea * PARTICLE_DENSITY)));
				while (this._particles.length < target) {
					this._particles.push({
						x: Math.random() * canvas.width,
						y: Math.random() * canvas.height,
						vx: (Math.random() - 0.5) * PARTICLE_SPEED,
						vy: (Math.random() - 0.5) * PARTICLE_SPEED,
						radius: Math.random() * 2 + 1
					});
				}
				if (this._particles.length > target) {
					this._particles.length = target;
				}
			};
			resize();

			this._resizeHandler = PicAPI.Utils.debounce(resize, 200);
			window.addEventListener('resize', this._resizeHandler);

			// Create particles based on screen area
			const area = canvas.width * canvas.height;
			const count = Math.max(PARTICLE_MIN, Math.min(PARTICLE_MAX, Math.round(area * PARTICLE_DENSITY)));
			this._particles = [];
			for (let i = 0; i < count; i++) {
				this._particles.push({
					x: Math.random() * canvas.width,
					y: Math.random() * canvas.height,
					vx: (Math.random() - 0.5) * PARTICLE_SPEED,
					vy: (Math.random() - 0.5) * PARTICLE_SPEED,
					radius: Math.random() * 2 + 1
				});
			}

			const animate = () => {
				if (this._isPowerSave()) {
					this.animationFrameId = null;
					return;
				}

				ctx.clearRect(0, 0, canvas.width, canvas.height);
				const w = canvas.width;
				const h = canvas.height;

				// Update and draw particles
				for (let i = 0; i < this._particles.length; i++) {
					const p = this._particles[i];
					p.x += p.vx;
					p.y += p.vy;

					// Wrap around edges
					if (p.x < 0) p.x = w;
					if (p.x > w) p.x = 0;
					if (p.y < 0) p.y = h;
					if (p.y > h) p.y = 0;

					ctx.beginPath();
					ctx.arc(p.x, p.y, p.radius, 0, Math.PI * 2);
					ctx.fillStyle = 'rgba(0, 137, 123, 0.4)';
					ctx.fill();
				}

				// Draw connections
				for (let i = 0; i < this._particles.length; i++) {
					for (let j = i + 1; j < this._particles.length; j++) {
						const a = this._particles[i];
						const b = this._particles[j];
						const dx = a.x - b.x;
						const dy = a.y - b.y;
						const dist = Math.sqrt(dx * dx + dy * dy);

						if (dist < CONNECTION_DISTANCE) {
							const opacity = (1 - dist / CONNECTION_DISTANCE) * 0.3;
							ctx.beginPath();
							ctx.moveTo(a.x, a.y);
							ctx.lineTo(b.x, b.y);
							ctx.strokeStyle = 'rgba(0, 137, 123, ' + opacity + ')';
							ctx.lineWidth = 0.5;
							ctx.stroke();
						}
					}
				}

				this.animationFrameId = requestAnimationFrame(animate);
			};

			this.animationFrameId = requestAnimationFrame(animate);
		},

		/**
		 * Apply 3D mouse-following tilt effect to a card
		 * @param {HTMLElement} card
		 */
		applyTiltEffect(card) {
			if (!card || this._tiltCards.has(card)) {
				return;
			}

			this._tiltCards.add(card);

			card.addEventListener('mousemove', (e) => {
				if (this._isPowerSave()) return;

				const rect = card.getBoundingClientRect();
				const x = e.clientX - rect.left;
				const y = e.clientY - rect.top;
				const centerX = rect.width / 2;
				const centerY = rect.height / 2;

				const rotateX = ((y - centerY) / centerY) * -TILT_MAX_DEG;
				const rotateY = ((x - centerX) / centerX) * TILT_MAX_DEG;

				card.style.transform = 'perspective(800px) rotateX(' + rotateX + 'deg) rotateY(' + rotateY + 'deg) scale3d(1.02, 1.02, 1.02)';
			});

			card.addEventListener('mouseleave', () => {
				card.style.transform = '';
			});
		},

		/**
		 * Animate a number counting up from 0 to target
		 * @param {HTMLElement} element - element to display the number
		 * @param {number} target - target value
		 * @param {number} [duration] - animation duration in ms
		 * @returns {Promise} resolves when animation completes
		 */
		countUp(element, target, duration) {
			if (!element) {
				console.error('countUp: element is required');
				return Promise.resolve();
			}

			if (typeof target !== 'number' || target < 0 || !isFinite(target)) {
				element.textContent = String(target || 0);
				return Promise.resolve();
			}

			duration = typeof duration === 'number' && duration > 0 ? duration : COUNT_UP_DEFAULT_DURATION;
			const intTarget = Math.round(target);

			if (this._isPowerSave()) {
				element.textContent = intTarget.toLocaleString();
				return Promise.resolve();
			}

			return new Promise((resolve) => {
				const startTime = performance.now();

				const step = (now) => {
					const elapsed = now - startTime;
					const progress = Math.min(elapsed / duration, 1);

					// Ease-out cubic
					const eased = 1 - Math.pow(1 - progress, 3);
					const current = Math.round(eased * intTarget);

					element.textContent = current.toLocaleString();

					if (progress < 1) {
						requestAnimationFrame(step);
					} else {
						element.textContent = intTarget.toLocaleString();
						resolve();
					}
				};

				requestAnimationFrame(step);
			});
		},

		/**
		 * Apply staggered fade-in animation to child elements
		 * @param {HTMLElement} container
		 */
		staggerFadeIn(container) {
			if (!container) return;

			const children = container.children;
			if (!children || children.length === 0) return;

			for (let i = 0; i < children.length; i++) {
				const child = children[i];
				child.style.opacity = '0';
				child.style.transform = 'translateY(20px)';
				child.style.transition = 'opacity var(--anim-duration) var(--anim-easing), transform var(--anim-duration) var(--anim-easing)';
				child.style.transitionDelay = (i * STAGGER_DELAY) + 'ms';
			}

			// Trigger reflow then animate
			void container.offsetHeight;

			for (let i = 0; i < children.length; i++) {
				children[i].style.opacity = '1';
				children[i].style.transform = 'translateY(0)';
			}
		},

		/**
		 * Apply shimmer loading placeholder
		 * @param {HTMLElement} element
		 */
		shimmerLoader(element) {
			if (!element) return;
			element.classList.add('skeleton');
		},

		/**
		 * Remove shimmer loading placeholder
		 * @param {HTMLElement} element
		 */
		removeShimmer(element) {
			if (!element) return;
			element.classList.remove('skeleton');
		},

		/**
		 * Trigger Material ink ripple animation from click point
		 * @param {MouseEvent} event
		 * @param {HTMLElement} [targetEl] - explicit target element (for delegated events)
		 */
		inkRipple(event, targetEl) {
			if (this._isPowerSave()) return;

			const target = targetEl || event.currentTarget || event.target;
			if (!target || !(target instanceof HTMLElement)) return;

			// Ensure position context
			const pos = getComputedStyle(target).position;
			if (pos === 'static') {
				target.style.position = 'relative';
			}
			target.style.overflow = 'hidden';

			const rect = target.getBoundingClientRect();
			const size = Math.max(rect.width, rect.height) * 2;
			const x = event.clientX - rect.left - size / 2;
			const y = event.clientY - rect.top - size / 2;

			const ripple = document.createElement('span');
			ripple.className = 'ink-ripple';
			ripple.style.cssText = 'position:absolute;border-radius:50%;pointer-events:none;' +
				'background:var(--state-pressed);' +
				'width:' + size + 'px;height:' + size + 'px;' +
				'left:' + x + 'px;top:' + y + 'px;' +
				'transform:scale(0);opacity:0.5;' +
				'animation:rippleExpand ' + RIPPLE_DURATION + 'ms var(--anim-easing) forwards;';

			target.appendChild(ripple);

			setTimeout(() => {
				if (ripple.parentNode) {
					ripple.parentNode.removeChild(ripple);
				}
			}, RIPPLE_DURATION);
		},

		/**
		 * Set up IntersectionObserver for scroll-triggered fade-in
		 * @param {HTMLElement} grid - container to observe children
		 */
		observeScrollFadeIn(grid) {
			if (!grid || !window.IntersectionObserver) return;

			if (this._scrollObserver) {
				this._scrollObserver.disconnect();
			}

			this._scrollObserver = new IntersectionObserver((entries) => {
				for (let i = 0; i < entries.length; i++) {
					const entry = entries[i];
					if (entry.isIntersecting) {
						entry.target.classList.add('scroll-visible');
						this._scrollObserver.unobserve(entry.target);
					}
				}
			}, {
				threshold: 0.1,
				rootMargin: '0px 0px 50px 0px'
			});

			const items = grid.querySelectorAll('.scroll-fade-item');
			for (let i = 0; i < items.length; i++) {
				items[i].classList.remove('scroll-visible');
				this._scrollObserver.observe(items[i]);
			}
		},

		/**
		 * Check if power-save mode is active
		 * @returns {boolean}
		 * @private
		 */
		_isPowerSave() {
			return document.body.classList.contains('power-save');
		}
	};
})();
