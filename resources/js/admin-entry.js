/**
 * PicAPI 管理后台 - Vite 打包入口
 * 
 * 按依赖顺序导入所有管理后台 JS 模块。
 * 构建后产出 admin.bundle.js，替代 dashboard.php 中的 17 个 <script> 标签。
 * 
 * 迁移步骤：
 * 1. npm run build
 * 2. 在 dashboard.php 中将所有 <script src="/assets/js/admin/..."> 替换为：
 *    <script src="/assets/dist/admin.bundle.js"></script>
 */

// 基础层（无依赖）
import '../../public/assets/js/admin/appearance.js';
import '../../public/assets/js/admin/core.js';
import '../../public/assets/js/admin/icons.js';

// UI 层（依赖 core）
import '../../public/assets/js/admin/modals.js';
import '../../public/assets/js/admin/api.js';
import '../../public/assets/js/admin/theme.js';
import '../../public/assets/js/admin/animations.js';
import '../../public/assets/js/admin/ui.js';

// 安全层
import '../../public/assets/js/admin/crypto.js';
import '../../public/assets/js/admin/security-hardening.js';
import '../../public/assets/js/admin-security.js';
import '../../public/assets/js/admin/security.js';

// 业务层（依赖 core + api + ui）
import '../../public/assets/js/admin/users.js';
import '../../public/assets/js/admin/categories.js';
import '../../public/assets/js/admin/images.js';
import '../../public/assets/js/admin/image-compress.js';
import '../../public/assets/js/admin/upload.js';
import '../../public/assets/js/admin/stats.js';

// 装饰层
import '../../public/assets/js/admin/particles.js';

// 事件绑定（最后加载）
import '../../public/assets/js/admin/events.js';
