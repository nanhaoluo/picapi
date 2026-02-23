/**
 * PicAPI Admin - 动画与交互效果模块
 */
'use strict';

(function() {
    window.PicAPI = window.PicAPI || {};

    window.PicAPI.Animations = {
        init() {
            // Auto-observe common elements
            const cards = document.querySelectorAll('.card, .stat-card, .glass-card, .section-card');
            if (cards.length > 0) {
                this.observeScrollFadeIn({ children: cards });
            }
        },

        /**
         * Initialize scroll observer for fade-in animations
         */
        observeScrollFadeIn(container) {
            if (!PicAPI.Appearance || !PicAPI.Appearance.shouldEnableEffects()) {
                // If effects disabled, ensure elements are visible
                if (container) {
                    const els = container.children ? Array.from(container.children) : Array.from(container);
                    els.forEach(el => {
                        el.style.opacity = '1';
                        el.style.transform = 'none';
                        el.classList.add('animated-in');
                    });
                }
                return;
            }

            // Use IntersectionObserver to animate only when visible
            const observer = new IntersectionObserver((entries) => {
                entries.forEach(entry => {
                    if (entry.isIntersecting) {
                        // Use requestAnimationFrame to sync with paint
                        requestAnimationFrame(() => {
                            entry.target.classList.add('animated-in');
                        });
                        observer.unobserve(entry.target);
                    }
                });
            }, { threshold: 0.1 });

            if (container) {
                // Initial state for animation
                const elements = container.children ? Array.from(container.children) : (container.length ? Array.from(container) : []);
                
                elements.forEach(child => {
                    // Only observe if not already animated/visible
                    if (!child.classList.contains('animated-in')) {
                        // Ensure initial state (handled by CSS, but good for safety)
                        // child.style.opacity = '0'; // CSS handles this now
                        observer.observe(child);
                    }
                });
            }
        },

        /**
         * Apply 3D tilt effect to an element
         */
        applyTiltEffect(element) {
            if (!element || !PicAPI.Appearance || !PicAPI.Appearance.shouldEnableEffects()) return;

            element.addEventListener('mousemove', (e) => {
                if (!PicAPI.Appearance.shouldEnableEffects()) return;
                
                const rect = element.getBoundingClientRect();
                const x = e.clientX - rect.left;
                const y = e.clientY - rect.top;
                
                const xPct = x / rect.width;
                const yPct = y / rect.height;
                
                const xRot = (0.5 - yPct) * 10; // Max 5 deg rotation
                const yRot = (xPct - 0.5) * 10;
                
                element.style.transform = `perspective(1000px) rotateX(${xRot}deg) rotateY(${yRot}deg) scale3d(1.02, 1.02, 1.02)`;
            });

            element.addEventListener('mouseleave', () => {
                element.style.transform = 'perspective(1000px) rotateX(0) rotateY(0) scale3d(1, 1, 1)';
            });
        },

        /**
         * Stagger fade in children of a container
         */
        staggerFadeIn(container, options = {}) {
            if (!container || !PicAPI.Appearance || !PicAPI.Appearance.shouldEnableEffects()) {
                if (container) {
                    container.style.opacity = '1';
                    // Ensure children are visible if effects disabled
                    Array.from(container.children).forEach(child => {
                         child.style.opacity = '1';
                         child.style.transform = 'none';
                         child.classList.add('animated-in');
                    });
                }
                return;
            }

            const children = Array.from(container.children);
            const force = options && options.force === true;
            children.forEach((child, index) => {
                if (!force && child.classList.contains('animated-in')) return;
                if (force) {
                    child.classList.remove('animated-in');
                }

                // For new elements, ensure they are hidden first (handled by CSS, but explicit here for safety if no CSS)
                if (getComputedStyle(child).opacity !== '0') {
                    child.style.opacity = '0';
                }
                
                // Use requestAnimationFrame to ensure style application
                requestAnimationFrame(() => {
                    child.style.animation = `staggerFadeIn 0.5s cubic-bezier(0.2, 0.8, 0.2, 1) forwards ${index * 0.1}s`;
                    // Mark as animated so we don't re-animate on view switch
                    child.addEventListener('animationend', () => {
                        child.classList.add('animated-in');
                        child.style.animation = ''; // Clear animation to allow transitions later
                        child.style.opacity = '1';
                    }, { once: true });
                });
            });
        },

        /**
         * Animate number count up
         */
        countUp(element, target) {
            if (!element) return;
            
            // If animations disabled, just set value
            if (PicAPI.Appearance && !PicAPI.Appearance.shouldEnableEffects()) {
                element.textContent = target;
                return;
            }

            const start = parseInt(element.getAttribute('data-target') || '0');
            if (start === target) return;

            const duration = 1500;
            const startTime = performance.now();
            
            // Store target for next time
            element.setAttribute('data-target', target);

            const animate = (currentTime) => {
                const elapsed = currentTime - startTime;
                const progress = Math.min(elapsed / duration, 1);
                
                // Ease out quart
                const ease = 1 - Math.pow(1 - progress, 4);
                
                const current = Math.floor(start + (target - start) * ease);
                element.textContent = current;

                if (progress < 1) {
                    requestAnimationFrame(animate);
                } else {
                    element.textContent = target;
                }
            };

            requestAnimationFrame(animate);
        },

        /**
         * Remove shimmer/skeleton effect
         */
        removeShimmer(element) {
            if (!element) return;
            element.classList.remove('skeleton');
            element.style.opacity = '1'; 
        },

        /**
         * Reset view animations for re-entry
         */
        resetViewAnimations(viewElement) {
            if (!viewElement) return;
            const animatedElements = viewElement.querySelectorAll('.glass-card, .stat-card, .section-card, .scroll-fade-item, .animated-in');
            animatedElements.forEach(el => {
                el.classList.remove('animated-in');
                el.style.opacity = '';
                el.style.transform = '';
                el.style.animation = '';
            });
            
            // Check for stats-grid for staggered animation
            const statsGrid = viewElement.querySelector('#stats-grid');
            if (statsGrid) {
                // Ensure children are reset
                Array.from(statsGrid.children).forEach(child => {
                    child.classList.remove('animated-in');
                    child.style.opacity = '0'; // Force initial transparency to fix flicker
                    child.style.transform = '';
                    child.style.animation = '';
                });
                // Trigger stagger animation
                this.staggerFadeIn(statsGrid);
            }

            // Re-trigger scroll observer for the view (skip stats-grid children to avoid double animation)
            const cards = viewElement.querySelectorAll('.card, .stat-card, .glass-card, .section-card');
            if (cards.length > 0) {
                // Filter out cards that are inside stats-grid if we already animated them
                const cardsToObserve = statsGrid 
                    ? Array.from(cards).filter(c => c.parentElement !== statsGrid) 
                    : cards;
                
                if (cardsToObserve.length > 0) {
                    this.observeScrollFadeIn({ children: cardsToObserve });
                }
            }
        }
    };
})();
