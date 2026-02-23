/**
 * PicAPI Admin - 外观与主题管理模块
 */
'use strict';

(function() {
    window.PicAPI = window.PicAPI || {};

    window.PicAPI.Appearance = {
        isPowerSave: false,

        init() {
            // Initial check handled by core.js calling applyPowerSave
        },

        /**
         * Apply or remove power save mode
         * @param {boolean} enable 
         */
        applyPowerSave(enable) {
            this.isPowerSave = enable;
            const btn = document.getElementById('power-save-btn');
            
            if (enable) {
                document.body.classList.add('power-save');
                if (btn) btn.textContent = '省资源：开';
            } else {
                document.body.classList.remove('power-save');
                if (btn) btn.textContent = '省资源：关';
            }

            // Save to settings
            if (PicAPI.Settings) {
                const current = PicAPI.Settings.load();
                current.powerSave = enable;
                PicAPI.Settings.save(current);
            }

            // Trigger event for other modules (like particles)
            window.dispatchEvent(new CustomEvent('picapi:powersave', { 
                detail: { enabled: enable } 
            }));
        },

        /**
         * Toggle power save mode
         */
        togglePowerSave() {
            this.applyPowerSave(!this.isPowerSave);
        },

        /**
         * Check if high performance effects are allowed
         */
        shouldEnableEffects() {
            return !this.isPowerSave;
        }
    };
})();
