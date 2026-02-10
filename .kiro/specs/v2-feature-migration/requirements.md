# Requirements Document

## Introduction

将 PicAPI 管理后台 V1 的所有缺失功能完整迁移到 V2 页面，同时优化 V2 的功能排版和布局。V1 页面保持不变。V2 已有模块化 CSS/JS 架构（PicAPI 命名空间），迁移需遵循现有架构风格。

## Glossary

- **Dashboard_V2**: PicAPI 管理后台 V2 版本，基于 Flutter 设计语言的模块化 Web 管理界面
- **Stats_View**: 访问统计视图，展示 API 访问数据、IP 分析、趋势图表等
- **Queue_Modal**: 任务队列详情模态框，展示后台任务处理状态
- **Invalids_Modal**: 无效文件管理模态框，展示和处理无效文件
- **Enhance_Modal**: 图片锐化编辑器模态框，提供锐化强度调节和实时预览
- **Context_Menu**: 图片右键菜单，提供快捷操作选项
- **Upload_Module**: 上传模块，支持文件上传、URL 上传、301 跳转上传
- **API_Overview**: API 总览区域，展示分类 API 预览卡片
- **Admin_Manager**: 管理员管理模块，提供管理员 CRUD 和密码管理
- **BanIP_Modal**: 手动封禁 IP 模态框
- **Blur_Detector**: 模糊图片检测模块，使用拉普拉斯方差算法检测缩略图模糊度
- **Thumb_Regenerator**: 缩略图重新生成模块，当缩略图加载失败时自动请求服务器重新生成
- **Mobile_FAB**: 移动端浮动操作按钮，在图片管理页面提供快捷上传入口

## Requirements

### Requirement 1: 访问统计视图

**User Story:** As a 管理员, I want 在 V2 中查看完整的访问统计, so that 我可以了解 API 的使用情况和访问趋势。

#### Acceptance Criteria

1. THE Dashboard_V2 SHALL display a Stats_View navigation item in the Nav_Rail sidebar
2. WHEN the Stats_View is activated, THE Dashboard_V2 SHALL dynamically generate and render the statistics page HTML
3. THE Stats_View SHALL display summary cards showing total requests, unique IPs, and unique images hit
4. THE Stats_View SHALL display endpoint distribution, daily trend, browser/client stats, device type stats, and referrer stats in card layouts
5. THE Stats_View SHALL display a top IPs table with IP address, request count, and client information
6. THE Stats_View SHALL display a paginated access log table with timestamp, category, endpoint, type, IP, client, and referrer columns
7. THE Stats_View SHALL provide period filter (today, yesterday, week, month, all) and category filter dropdowns
8. WHEN the user leaves the Stats_View, THE Dashboard_V2 SHALL destroy the dynamically generated HTML to prevent DOM leakage
9. WHERE the user has admin role, THE Stats_View SHALL display a cleanup button for expired access logs
10. WHERE the user has admin role, THE Stats_View SHALL display a health check section

### Requirement 2: 任务队列详情

**User Story:** As a 管理员, I want 查看后台任务队列的详细状态, so that 我可以监控图片处理进度。

#### Acceptance Criteria

1. WHEN the user clicks the task queue stat value, THE Dashboard_V2 SHALL open the Queue_Modal
2. THE Queue_Modal SHALL display a summary line showing counts by status (queued, processing, done, failed)
3. THE Queue_Modal SHALL display a scrollable list of tasks with type, status, payload details, timestamps, and attempt count
4. IF a task has failed, THEN THE Queue_Modal SHALL display the error message in red
5. THE Queue_Modal SHALL provide a refresh button to reload task data

### Requirement 3: 无效文件管理

**User Story:** As a 管理员, I want 管理无效文件, so that 我可以清理或归档不符合规范的文件。

#### Acceptance Criteria

1. WHEN invalid files are detected during image operations, THE Dashboard_V2 SHALL open the Invalids_Modal
2. THE Invalids_Modal SHALL display a list of invalid files with checkboxes for selection
3. THE Invalids_Modal SHALL provide a select-all checkbox
4. THE Invalids_Modal SHALL provide delete and archive-download buttons for selected files

### Requirement 4: 图片锐化功能

**User Story:** As a 管理员, I want 对图片进行锐化处理, so that 我可以改善模糊图片的质量。

#### Acceptance Criteria

1. THE Enhance_Modal SHALL display a thumbnail with a viewfinder overlay on the left side
2. THE Enhance_Modal SHALL display a 1:1 pixel-level detail preview canvas on the right side
3. THE Enhance_Modal SHALL provide a sharpen intensity slider (0-100) with real-time preview update
4. WHEN the user adjusts the sharpen slider, THE Enhance_Modal SHALL update the preview canvas in real-time
5. THE Enhance_Modal SHALL provide reset, cancel, and apply buttons
6. WHEN the user clicks apply, THE Enhance_Modal SHALL send the enhancement parameters to the server

### Requirement 5: 右键菜单完善

**User Story:** As a 管理员, I want 图片右键菜单提供完整的操作选项, so that 我可以快速执行常用操作。

#### Acceptance Criteria

1. THE Context_Menu SHALL include view, download, enhance (sharpen), change category, and delete options
2. WHEN the user selects enhance, THE Dashboard_V2 SHALL open the Enhance_Modal for the selected image
3. WHEN the user selects change category, THE Dashboard_V2 SHALL display a category selection interface

### Requirement 6: 上传功能完善

**User Story:** As a 管理员, I want 完整的上传功能, so that 我可以通过多种方式添加图片。

#### Acceptance Criteria

1. THE Upload_Module SHALL provide tab switching between file upload, URL upload, and 301 redirect modes
2. WHEN the URL upload tab is active, THE Upload_Module SHALL display a URL input field
3. WHEN the 301 redirect tab is active, THE Upload_Module SHALL display a redirect URL input field with explanation text
4. THE Upload_Module SHALL provide a minimize button to continue uploading in the background
5. WHEN upload is minimized, THE Dashboard_V2 SHALL display a floating indicator at the bottom-left showing upload progress
6. WHEN the user clicks the floating indicator, THE Dashboard_V2 SHALL restore the upload modal

### Requirement 7: API 总览搜索和筛选

**User Story:** As a 管理员, I want 在 API 总览中搜索和筛选分类, so that 我可以快速找到特定的 API 端点。

#### Acceptance Criteria

1. THE API_Overview SHALL provide a search input to filter categories by name
2. THE API_Overview SHALL provide a type filter dropdown (all, PC, mobile)
3. THE API_Overview SHALL provide a refresh preview button
4. WHEN the search input or type filter changes, THE API_Overview SHALL re-render the API card grid with filtered results

### Requirement 8: 分类统计表格

**User Story:** As a 管理员, I want 在仪表盘查看各分类的统计数据, so that 我可以了解每个分类的图片数量和空间占用。

#### Acceptance Criteria

1. THE Dashboard_V2 SHALL display a category statistics table below the system overview section
2. THE category statistics table SHALL show category name, image count, and storage size columns
3. WHEN statistics data loads, THE Dashboard_V2 SHALL populate the category statistics table with per-category data

### Requirement 9: 管理员管理功能

**User Story:** As a 管理员, I want 管理其他管理员账户, so that 我可以控制后台访问权限。

#### Acceptance Criteria

1. THE Admin_Manager SHALL display an administrators table in the access control view with ID, username, creation time, status, and action columns
2. THE Admin_Manager SHALL provide create, delete, and password reset operations for administrator accounts
3. WHEN creating an administrator, THE Admin_Manager SHALL validate password strength and use double-layer encryption
4. WHEN deleting an administrator, THE Admin_Manager SHALL require current account password confirmation with double-layer encryption
5. WHEN resetting an administrator password, THE Admin_Manager SHALL validate password strength and confirm password match

### Requirement 10: 手动封禁 IP

**User Story:** As a 管理员, I want 手动封禁特定 IP 地址, so that 我可以阻止恶意访问。

#### Acceptance Criteria

1. THE BanIP_Modal SHALL provide input fields for IP address, ban duration (seconds), and ban reason
2. WHEN the user confirms the ban, THE Dashboard_V2 SHALL send the ban request to the server
3. THE BanIP_Modal SHALL provide cancel and confirm buttons

### Requirement 11: 图片预览模态框

**User Story:** As a 管理员, I want 在模态框中预览图片并查看详细信息, so that 我不需要离开管理后台就能查看图片。

#### Acceptance Criteria

1. WHEN the user clicks an image thumbnail, THE Dashboard_V2 SHALL open a full-screen preview modal with the image displayed
2. THE preview modal SHALL display image metadata including filename, file size, resolution, and category/type information
3. THE preview modal SHALL support mouse wheel zoom (0.5x to 10x) and drag-to-pan interactions
4. WHEN the image is loading, THE preview modal SHALL display a loading spinner animation
5. THE preview modal SHALL provide a refresh button to re-fetch file metadata from the server
6. IF the image is a 301 redirect type, THEN THE preview modal SHALL attempt to load the redirect URL and provide a fallback "open in new window" button on failure
7. WHEN the preview modal closes, THE Dashboard_V2 SHALL apply a fade-out animation and clean up resources
8. THE preview modal SHALL display a close button in the top-right corner

### Requirement 12: V2 排版优化

**User Story:** As a 管理员, I want V2 的排版更加合理美观, so that 使用体验更好。

#### Acceptance Criteria

1. THE Dashboard_V2 SHALL use consistent view-header layout across all views with hamburger menu toggle, title, and action buttons
2. THE Dashboard_V2 SHALL apply glass-card styling consistently to all card containers
3. THE Dashboard_V2 SHALL ensure all modals follow the same design pattern with consistent padding, spacing, and button alignment
4. THE Dashboard_V2 SHALL ensure responsive layout works correctly on mobile devices for all newly added views and modals

### Requirement 13: 模糊图片检测

**User Story:** As a 管理员, I want 在图片列表中自动检测模糊图片, so that 我可以快速识别需要优化的图片。

#### Acceptance Criteria

1. WHEN a thumbnail image loads successfully, THE Blur_Detector SHALL analyze the image using Laplacian variance algorithm
2. WHEN the Laplacian variance is below the threshold (100), THE Blur_Detector SHALL display a "模糊" badge on the image item
3. IF the blur detection fails due to canvas cross-origin errors, THEN THE Blur_Detector SHALL silently ignore the error without affecting other functionality

### Requirement 14: 缩略图加载失败自动重新生成

**User Story:** As a 管理员, I want 缩略图加载失败时自动重新生成, so that 图片列表始终能正确显示。

#### Acceptance Criteria

1. WHEN a thumbnail image fails to load, THE Thumb_Regenerator SHALL send a regeneration request to the server API
2. WHEN the server returns a successful regeneration response, THE Thumb_Regenerator SHALL reload the thumbnail with a cache-busting parameter
3. IF the regeneration request fails, THEN THE Thumb_Regenerator SHALL silently handle the error without disrupting the user interface

### Requirement 15: 缩略图方向分类

**User Story:** As a 管理员, I want 缩略图根据图片方向自动分类, so that 大图模式下的瀑布流布局更加美观。

#### Acceptance Criteria

1. WHEN a thumbnail image loads successfully, THE Dashboard_V2 SHALL detect the image aspect ratio from natural dimensions
2. WHEN the aspect ratio is greater than 1.2, THE Dashboard_V2 SHALL add a "landscape" class to the image item
3. WHEN the aspect ratio is less than 0.8, THE Dashboard_V2 SHALL add a "portrait" class to the image item
4. WHEN the aspect ratio is between 0.8 and 1.2 inclusive, THE Dashboard_V2 SHALL add a "square" class to the image item

### Requirement 16: 移动端浮动操作按钮 (FAB)

**User Story:** As a 管理员, I want 在移动端有快捷上传按钮, so that 我可以在手机上方便地上传图片。

#### Acceptance Criteria

1. THE Mobile_FAB SHALL be hidden on desktop screens (width > 768px)
2. WHEN the current view is the images view on mobile, THE Mobile_FAB SHALL be visible with an upload icon and "上传" text
3. WHEN the user clicks the Mobile_FAB in images view, THE Dashboard_V2 SHALL open the upload modal
4. WHEN the current view is not the images view, THE Mobile_FAB SHALL be hidden

### Requirement 17: 缩略图手动重新生成

**User Story:** As a 管理员, I want 手动触发缩略图重新生成, so that 我可以修复显示异常的缩略图。

#### Acceptance Criteria

1. WHEN the user triggers thumbnail regeneration for an image, THE Dashboard_V2 SHALL enqueue a thumbnail generation task via the server API
2. WHILE the thumbnail is being regenerated, THE Dashboard_V2 SHALL display a "生成中..." status on the trigger button
3. WHEN the regeneration task completes successfully, THE Dashboard_V2 SHALL reload the thumbnail with a cache-busting parameter
4. IF the regeneration task fails, THEN THE Dashboard_V2 SHALL display the error message and restore the button state
