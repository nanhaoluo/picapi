/**
 * PicAPI Admin - Canvas Particle Background
 */
'use strict';

(function() {
    window.PicAPI = window.PicAPI || {};

    class ParticleSystem {
        constructor() {
            this.canvas = document.getElementById('particle-canvas');
            if (!this.canvas) return;

            this.ctx = this.canvas.getContext('2d');
            this.particles = [];
            this.width = 0;
            this.height = 0;
            this.theme = 'light';
            this.config = {
                count: 60,
                speed: 0.5,
                size: 2,
                color: 'rgba(0, 137, 123, 0.15)', // Default teal
                linkDistance: 150,
                linkColor: 'rgba(0, 137, 123, 0.1)'
            };
            
            this.isRunning = false;
            this.resizeTimeout = null;

            this.init();
        }

        init() {
            this.handleResize();
            window.addEventListener('resize', () => {
                if (this.resizeTimeout) clearTimeout(this.resizeTimeout);
                this.resizeTimeout = setTimeout(() => this.handleResize(), 200);
            });

            // Listen for power save changes
            window.addEventListener('picapi:powersave', (e) => {
                if (e.detail.enabled) {
                    this.stop();
                } else {
                    this.start();
                }
            });

            // Observe theme changes
            const observer = new MutationObserver((mutations) => {
                mutations.forEach((mutation) => {
                    if (mutation.type === 'attributes' && mutation.attributeName === 'data-theme') {
                        this.updateTheme();
                    }
                });
            });
            observer.observe(document.documentElement, { attributes: true });

            this.updateTheme();

            // Initial start check
            if (PicAPI.Appearance && PicAPI.Appearance.shouldEnableEffects()) {
                this.start();
            }
        }

        updateTheme() {
            const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
            this.theme = isDark ? 'dark' : 'light';
            
            if (isDark) {
                this.config.color = 'rgba(255, 255, 255, 0.15)';
                this.config.linkColor = 'rgba(255, 255, 255, 0.08)';
            } else {
                // Teal 700
                this.config.color = 'rgba(0, 121, 107, 0.12)';
                this.config.linkColor = 'rgba(0, 121, 107, 0.08)';
            }
        }

        handleResize() {
            this.width = window.innerWidth;
            this.height = window.innerHeight;
            this.canvas.width = this.width;
            this.canvas.height = this.height;
            
            // Re-init particles based on density
            const density = Math.floor((this.width * this.height) / 15000);
            this.config.count = Math.min(Math.max(density, 30), 100);
            this.initParticles();
        }

        initParticles() {
            this.particles = [];
            for (let i = 0; i < this.config.count; i++) {
                this.particles.push({
                    x: Math.random() * this.width,
                    y: Math.random() * this.height,
                    vx: (Math.random() - 0.5) * this.config.speed,
                    vy: (Math.random() - 0.5) * this.config.speed,
                    size: Math.random() * this.config.size + 1,
                    alpha: 0 // Start invisible for fade in
                });
            }
        }

        start() {
            if (this.isRunning) return;
            this.isRunning = true;
            this.animate();
        }

        stop() {
            this.isRunning = false;
            this.ctx.clearRect(0, 0, this.width, this.height);
        }

        animate() {
            if (!this.isRunning) return;

            this.ctx.clearRect(0, 0, this.width, this.height);
            
            // Update and draw particles
            for (let i = 0; i < this.particles.length; i++) {
                const p = this.particles[i];
                
                // Movement
                p.x += p.vx;
                p.y += p.vy;

                // Bounce off edges
                if (p.x < 0 || p.x > this.width) p.vx *= -1;
                if (p.y < 0 || p.y > this.height) p.vy *= -1;

                // Fade in logic
                if (p.alpha < 1) p.alpha += 0.02;

                // Draw particle
                this.ctx.globalAlpha = p.alpha;
                this.ctx.fillStyle = this.config.color;
                this.ctx.beginPath();
                this.ctx.arc(p.x, p.y, p.size, 0, Math.PI * 2);
                this.ctx.fill();

                // Draw connections
                for (let j = i + 1; j < this.particles.length; j++) {
                    const p2 = this.particles[j];
                    const dx = p.x - p2.x;
                    const dy = p.y - p2.y;
                    const dist = Math.sqrt(dx * dx + dy * dy);

                    if (dist < this.config.linkDistance) {
                        const opacity = (1 - dist / this.config.linkDistance) * Math.min(p.alpha, p2.alpha);
                        this.ctx.strokeStyle = this.config.linkColor;
                        this.ctx.globalAlpha = opacity;
                        this.ctx.lineWidth = 1;
                        this.ctx.beginPath();
                        this.ctx.moveTo(p.x, p.y);
                        this.ctx.lineTo(p2.x, p2.y);
                        this.ctx.stroke();
                    }
                }
            }
            
            this.ctx.globalAlpha = 1; // Reset
            requestAnimationFrame(() => this.animate());
        }
    }

    // Initialize on load
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            window.PicAPI.Particles = new ParticleSystem();
        });
    } else {
        window.PicAPI.Particles = new ParticleSystem();
    }

})();
