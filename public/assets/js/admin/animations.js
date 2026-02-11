/**
 * PicAPI Admin V2 - Animation Engine
 * Canvas particle network, 3D tilt, count-up, stagger, shimmer, ripple, scroll fade-in
 * Requirements: 3.1, 3.2, 3.3, 3.4, 3.7, 3.8, 3.11
 */

'use strict';

(function() {
	// Particle system constants
	const PARTICLE_DENSITY = 0.000035;
	const PARTICLE_MIN = 25;
	const PARTICLE_MAX = 100;
	const PARTICLE_BASE_SPEED = 0.15;
	const PARTICLE_DRIFT_RANGE = 0.4;
	const CONNECTION_DISTANCE = 180;
	const ATTRACTION_STRENGTH = 0.0003;
	const ATTRACTION_RANGE = 160;
	const PARTICLE_MIN_RADIUS = 0.8;
	const PARTICLE_MAX_RADIUS = 2.5;
	const SPAWN_CHANCE = 0.003;
	const DESPAWN_CHANCE = 0.002;
	const FADE_SPEED = 0.015;
	const MAX_SPEED = 0.6;

	// UI animation constants
	const TILT_MAX_DEG = 8;
	const COUNT_UP_DEFAULT_DURATION = 1200;
	const STAGGER_DELAY = 60;
	const RIPPLE_DURATION = 500;

	PicAPI.Animations = {
		particleCanvas: null,
		animationFrameId: null,
		_particles: [],
		_targetCount: 0,
		_resizeHandler: null,
		_scrollObserver: null,
		_tiltCards: new WeakSet(),

		/**
		 * Initialize animation engine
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
		 * Create a single particle with random properties
		 * @param {number} w - canvas width
		 * @param {number} h - canvas height
		 * @returns {Object} particle object
		 * @private
		 */
		_createParticle(w, h) {
			const angle = Math.random() * Math.PI * 2;
			const speed = PARTICLE_BASE_SPEED + Math.random() * PARTICLE_DRIFT_RANGE;
			return {
				x: Math.random() * w,
				y: Math.random() * h,
				vx: Math.cos(angle) * speed,
				vy: Math.sin(angle) * speed,
				radius: PARTICLE_MIN_RADIUS + Math.random() * (PARTICLE_MAX_RADIUS - PARTICLE_MIN_RADIUS),
				opacity: 0,
				targetOpacity: 0.3 + Math.random() * 0.4,
				alive: true
			};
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

			const self = this;

			const resize = function() {
				canvas.width = canvas.offsetWidth;
				canvas.height = canvas.offsetHeight;
				self._targetCount = Math.max(
					PARTICLE_MIN,
					Math.min(PARTICLE_MAX, Math.round(canvas.width * canvas.height * PARTICLE_DENSITY))
				);
			};
			resize();

			this._resizeHandler = PicAPI.Utils.debounce(resize, 200);
			window.addEventListener('resize', this._resizeHandler);

			// Seed initial particles (all start fading in)
			this._particles = [];
			for (let i = 0; i < this._targetCount; i++) {
				this._particles.push(this._createParticle(canvas.width, canvas.height));
			}

			const isDark = function() {
				return document.documentElement.getAttribute('data-theme') === 'dark';
			};

			const animate = function() {
				if (self._isPowerSave()) {
					self.animationFrameId = null;
					return;
				}

				const w = canvas.width;
				const h = canvas.height;
				if (w === 0 || h === 0) {
					self.animationFrameId = requestAnimationFrame(animate);
					return;
				}

				ctx.clearRect(0, 0, w, h);

				const dark = isDark();
				const baseR = dark ? 77 : 0;
				const baseG = dark ? 182 : 137;
				const baseB = dark ? 172 : 123;

				// Spawn / despawn to maintain target count
				self._manageParticleLifecycle(w, h);

				const particles = self._particles;
				const len = particles.length;

				// Update positions with attraction and boundary wrap
				for (let i = 0; i < len; i++) {
					const p = particles[i];

					// Fade in / fade out
					if (p.alive && p.opacity < p.targetOpacity) {
						p.opacity = Math.min(p.opacity + FADE_SPEED, p.targetOpacity);
					} else if (!p.alive) {
						p.opacity = Math.max(p.opacity - FADE_SPEED, 0);
					}

					// Apply gentle attraction to nearby particles
					for (let j = i + 1; j < len; j++) {
						const q = particles[j];
						const dx = q.x - p.x;
						const dy = q.y - p.y;
						const distSq = dx * dx + dy * dy;

						if (distSq < ATTRACTION_RANGE * ATTRACTION_RANGE && distSq > 1) {
							const dist = Math.sqrt(distSq);
							const force = ATTRACTION_STRENGTH * (1 - dist / ATTRACTION_RANGE);
							const fx = (dx / dist) * force;
							const fy = (dy / dist) * force;
							p.vx += fx;
							p.vy += fy;
							q.vx -= fx;
							q.vy -= fy;
						}
					}

					// Clamp speed
					const speed = Math.sqrt(p.vx * p.vx + p.vy * p.vy);
					if (speed > MAX_SPEED) {
						const scale = MAX_SPEED / speed;
						p.vx *= scale;
						p.vy *= scale;
					}

					p.x += p.vx;
					p.y += p.vy;

					// Soft wrap around edges with margin
					const margin = 20;
					if (p.x < -margin) p.x = w + margin;
					if (p.x > w + margin) p.x = -margin;
					if (p.y < -margin) p.y = h + margin;
					if (p.y > h + margin) p.y = -margin;

					// Draw particle
					if (p.opacity > 0.01) {
						ctx.beginPath();
						ctx.arc(p.x, p.y, p.radius, 0, Math.PI * 2);
						ctx.fillStyle = 'rgba(' + baseR + ',' + baseG + ',' + baseB + ',' + (p.opacity * 0.7) + ')';
						ctx.fill();
					}
				}

				// Draw connections between nearby visible particles
				for (let i = 0; i < len; i++) {
					const a = particles[i];
					if (a.opacity < 0.05) continue;

					for (let j = i + 1; j < len; j++) {
						const b = particles[j];
						if (b.opacity < 0.05) continue;

						const dx = a.x - b.x;
						const dy = a.y - b.y;
						const distSq = dx * dx + dy * dy;

						if (distSq < CONNECTION_DISTANCE * CONNECTION_DISTANCE) {
							const dist = Math.sqrt(distSq);
							const lineOpacity = (1 - dist / CONNECTION_DISTANCE) * 0.25 * Math.min(a.opacity, b.opacity);
							if (lineOpacity > 0.005) {
								ctx.beginPath();
								ctx.moveTo(a.x, a.y);
								ctx.lineTo(b.x, b.y);
								ctx.strokeStyle = 'rgba(' + baseR + ',' + baseG + ',' + baseB + ',' + lineOpacity + ')';
								ctx.lineWidth = 0.6;
								ctx.stroke();
							}
						}
					}
				}

				// Remove fully faded-out particles
				self._particles = particles.filter(function(p) {
					return p.alive || p.opacity > 0.01;
				});

				self.animationFrameId = requestAnimationFrame(animate);
			};

			this.animationFrameId = requestAnimationFrame(animate);
		},

		/**
		 * Manage particle spawn/despawn lifecycle
		 * @param {number} w - canvas width
		 * @param {number} h - canvas height
		 * @private
		 */
		_manageParticleLifecycle(w, h) {
			const current = this._particles.filter(function(p) { return p.alive; }).length;
			const target = this._targetCount;

			// Spawn new particles if below target
			if (current < target && Math.random() < SPAWN_CHANCE * (target - current)) {
				const p = this._createParticle(w, h);
				// Spawn at random edge for natural entry
				const edge = Math.floor(Math.random() * 4);
				if (edge === 0) { p.x = -10; p.y = Math.random() * h; }
				else if (edge === 1) { p.x = w + 10; p.y = Math.random() * h; }
				else if (edge === 2) { p.y = -10; p.x = Math.random() * w; }
				else { p.y = h + 10; p.x = Math.random() * w; }
				this._particles.push(p);
			}

			// Mark random particles for despawn if above target
			if (current > target) {
				for (let i = 0; i < this._particles.length; i++) {
					if (this._particles[i].alive && Math.random() < DESPAWN_CHANCE) {
						this._particles[i].alive = false;
						break;
					}
				}
			}

			// Occasional random despawn/respawn for organic feel
			if (current >= target - 2 && current <= target + 2) {
				if (Math.random() < 0.001) {
					for (let i = 0; i < this._particles.length; i++) {
						if (this._particles[i].alive) {
							this._particles[i].alive = false;
							break;
						}
					}
				}
			}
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
