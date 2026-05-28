/**
 * PicAPI 用户仪表盘 - Vite 打包入口
 * 
 * 用户仪表盘目前使用内联 <script>，此入口文件用于未来将其模块化。
 * 构建后产出 user-dashboard.bundle.js。
 * 
 * 迁移步骤：
 * 1. npm run build
 * 2. 将 dashboard.php 中的内联 <script> 提取到此文件
 * 3. 引用 <script src="/assets/dist/user-dashboard.bundle.js"></script>
 */

// 上传相关
import '../../public/assets/js/client-image-processor.js';
import '../../public/assets/js/optimized-uploader.js';
import '../../public/assets/js/upload-ui-integration.js';
