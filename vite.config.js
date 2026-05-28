import { defineConfig } from 'vite';
import { resolve } from 'path';

/**
 * PicAPI Vite 构建配置
 * 
 * 将 public/assets/js/admin/ 下的 17 个裸 JS 文件打包为：
 * - admin.bundle.js（管理后台主包）
 * - user-dashboard.bundle.js（用户仪表盘包）
 * 
 * 使用方式：
 * 1. 安装 Node.js 18+
 * 2. npm install
 * 3. npm run build
 * 4. 产出在 public/assets/dist/ 目录
 */
export default defineConfig({
  root: '.',
  publicDir: false,

  build: {
    outDir: 'public/assets/dist',
    emptyOutDir: true,
    sourcemap: false,
    minify: 'terser',

    rollupOptions: {
      input: {
        // 管理后台主入口
        admin: resolve(__dirname, 'resources/js/admin-entry.js'),
        // 用户仪表盘入口
        'user-dashboard': resolve(__dirname, 'resources/js/user-dashboard-entry.js'),
      },
      output: {
        entryFileNames: '[name].bundle.js',
        chunkFileNames: 'chunks/[name]-[hash].js',
        assetFileNames: '[name]-[hash][extname]',
      },
    },

    // 分包策略
    terserOptions: {
      compress: {
        drop_console: true,
        drop_debugger: true,
      },
    },
  },

  // 开发服务器（代理 PHP 后端）
  server: {
    proxy: {
      '/api': 'http://localhost:8080',
      '/imgadmin': 'http://localhost:8080',
      '/dashboard': 'http://localhost:8080',
    },
  },
});
