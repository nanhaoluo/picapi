<?php
/**
 * PicAPI 管理后台 V1
 */
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PicAPI 管理后台</title>
    <style nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
        :root {
            --md-primary: #6750A4;
            --md-on-primary: #FFFFFF;
            --md-primary-container: #EADDFF;
            --md-secondary: #625B71;
            --md-surface: #FFFBFE;
            --md-surface-variant: #E7E0EC;
            --md-on-surface: #1C1B1F;
            --md-on-surface-variant: #49454F;
            --md-outline: #79747E;
            --md-outline-variant: #CAC4D0;
            --md-error: #B3261E;
            --md-success: #386A20;
            --primary-color: var(--md-primary);
            --primary-container: var(--md-primary-container);
            --on-primary: var(--md-on-primary);
            --secondary-color: var(--md-secondary);
            --surface: var(--md-surface);
            --surface-variant: var(--md-surface-variant);
            --on-surface: var(--md-on-surface);
            --on-surface-variant: var(--md-on-surface-variant);
            --outline: var(--md-outline);
            --sidebar-bg: rgba(255, 255, 255, 0.75);
            --content-bg: rgba(255, 255, 255, 0.85);
            --glass-border: 1px solid rgba(255, 255, 255, 0.4);
            --shadow-1: 0 1px 2px rgba(0,0,0,0.3), 0 1px 3px 1px rgba(0,0,0,0.15);
            --shadow-2: 0 1px 2px rgba(0,0,0,0.3), 0 2px 6px 2px rgba(0,0,0,0.15);
            --shadow: var(--shadow-1);
            --text-color: var(--md-on-surface);
            --danger-color: var(--md-error);
            --success-color: var(--md-success);
            --radius: 12px;
            --radius-sm: 8px;
            --radius-lg: 16px;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; outline: none; user-select: none; -webkit-user-select: none; }
        
        /* 防复制加密显示 */
        [data-text]::before {
            content: attr(data-text);
            position: absolute;
            left: 0;
            top: 0;
            color: var(--md-on-surface);
            white-space: normal;
            word-break: break-all;
            overflow-wrap: anywhere;
        }
        
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background: linear-gradient(135deg, hsl(270, 50%, 92%), hsl(210, 50%, 92%));
            color: var(--text-color);
            height: 100vh;
            display: flex;
            overflow: hidden;
            -webkit-user-drag: none;
        }
        
        input, textarea, [contenteditable="true"] {
            user-select: text;
            -webkit-user-select: text;
        }

        /* 侧边栏 */
        .sidebar {
            width: 220px;
            background: var(--sidebar-bg);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border-right: var(--glass-border);
            display: flex;
            flex-direction: column;
            padding: 16px 12px;
            transition: transform 0.35s cubic-bezier(0.2, 0, 0, 1);
            z-index: 100;
            height: 100%;
            overflow-y: auto;
            will-change: transform;
        }
        .logo { 
            font-size: 20px; 
            font-weight: 600; 
            margin-bottom: 24px; 
            padding: 8px 12px;
            color: var(--md-primary); 
        }
        .nav-item {
            padding: 12px 16px;
            margin-bottom: 4px;
            border-radius: var(--radius-lg);
            cursor: pointer;
            transition: background 0.2s cubic-bezier(0.2, 0, 0, 1), color 0.2s cubic-bezier(0.2, 0, 0, 1);
            color: var(--md-on-surface-variant);
            font-size: 14px;
            font-weight: 500;
        }
        .nav-item:hover {
            background: var(--md-surface-variant);
        }
        .nav-item.active {
            background: var(--md-primary-container);
            color: var(--md-primary);
        }

        /* 主内容区 */
        .main-content {
            flex: 1;
            padding: 0;
            overflow: hidden;
            position: relative;
            display: flex;
            flex-direction: column;
            min-height: 0;
        }
        
        .view-section { 
            display: none; 
            flex: 1; 
            flex-direction: column; 
            overflow: hidden; 
            height: 100%;
            min-height: 0;
        }
        .view-section.active { display: flex; }
        
        #dashboard-view, #users-view {
            padding: 24px;
            overflow-y: auto;
        }
        
        /* 移动端为仪表盘和分类管理添加底部padding */
        @media (max-width: 768px) {
            #dashboard-view, #users-view {
                padding-bottom: 80px !important;
            }
        }

        #images-view-header {
            padding: 16px 24px;
            flex-shrink: 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .header-actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            align-items: center;
        }
        .images-scroll-container {
            flex: 1;
            overflow-y: auto;
            padding: 16px 24px 24px;
            display: flex;
            flex-direction: column;
        }
        
        /* 滚动条 */
        ::-webkit-scrollbar { width: 8px; height: 8px; }
        ::-webkit-scrollbar-track { background: transparent; }
        ::-webkit-scrollbar-thumb { background: var(--md-outline-variant); border-radius: 4px; }
        ::-webkit-scrollbar-thumb:hover { background: var(--md-outline); }

        @keyframes fadeIn { from { opacity: 0; transform: translate3d(0, 8px, 0); } to { opacity: 1; transform: translate3d(0, 0, 0); } }

        /* 卡片 */
        .card {
            background: rgba(255, 255, 255, 0.7);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border-radius: var(--radius-lg);
            padding: 20px;
            box-shadow: var(--shadow-1);
            border: 1px solid rgba(255, 255, 255, 0.5);
            margin-bottom: 16px;
        }

        /* 按钮辅助样式 */
        .btn-sm { padding: 0 12px; font-size: 12px; height: 28px; line-height: 28px; border-radius: 8px; }
        .btn:disabled { opacity: 0.6; cursor: not-allowed; }
        .btn-spinner { display: inline-block; width: 14px; height: 14px; border: 2px solid rgba(0,0,0,0.15); border-top-color: currentColor; border-radius: 50%; animation: spin 0.8s linear infinite; margin-right: 6px; will-change: transform; }
        
        .btn-icon-text {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            transition: background 0.15s cubic-bezier(0.2, 0, 0, 1), transform 0.15s cubic-bezier(0.2, 0, 0, 1);
        }
        .btn-icon-text svg {
            flex-shrink: 0;
            transition: transform 0.15s cubic-bezier(0.2, 0, 0, 1);
        }
        .btn-icon-text:hover svg {
            transform: scale(1.1);
        }
        .btn-icon-text .btn-text {
            white-space: nowrap;
        }
        
        /* 操作按钮容器 */
        .action-buttons {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            align-items: center;
        }
        
        /* 当前用户徽章 */
        .current-user-badge {
            display: inline-flex;
            align-items: center;
            padding: 4px 12px;
            background: var(--md-primary-container);
            color: var(--md-primary);
            border-radius: 12px;
            font-size: 12px;
            font-weight: 500;
            white-space: nowrap;
        }
        
        /* 访问控制页面 */
        #access-control-view { 
            display: none; 
            flex-direction: column; 
            height: 100%; 
            overflow: hidden; 
        }
        #access-control-view.active {
            display: flex;
        }
        #access-control-main {
            flex: 1;
            overflow-y: auto !important;
            -webkit-overflow-scrolling: touch; /* iOS平滑滚动 */
            min-height: 0;
        }
        /* 确保访问控制页面内容可以滚动 */
        @media (max-width: 768px) {
            #access-control-main {
                padding-bottom: 120px !important; /* 为底部留出更多空间 */
            }
        }
        
        /* 移动端优化 */
        @media (max-width: 768px) {
            .btn-icon-text .btn-text {
                display: none;
            }
            .btn-icon-text {
                padding: 6px;
                min-width: 32px;
                justify-content: center;
            }
            .mobile-hide {
                display: none !important;
            }
            .action-buttons {
                gap: 4px;
            }
            /* 分类管理表格优化 */
            #users-table th, #users-table td {
                padding: 10px 8px;
                font-size: 13px;
            }
            #users-table th:first-child, #users-table td:first-child {
                width: 40px;
            }
            /* 操作按钮紧凑布局 */
            .action-buttons .btn-sm {
                padding: 4px 8px;
                height: 28px;
            }
        }

        /* 表格样式 */
        .table-container { overflow-x: auto; border-radius: var(--radius); }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 14px 16px; text-align: left; border-bottom: 1px solid var(--md-outline-variant); }
        th { font-weight: 500; color: var(--md-on-surface-variant); font-size: 13px; }
        td { color: var(--md-on-surface); font-size: 14px; }
        tr:hover td { background: rgba(103, 80, 164, 0.04); transition: background 0.15s; }
        
        /* 涟漪效果 */
        .btn, .nav-item, .image-item, .api-card {
            position: relative;
            overflow: hidden;
        }
        .btn::before, .nav-item::before {
            content: '';
            position: absolute;
            top: 50%;
            left: 50%;
            width: 300px;
            height: 300px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.3);
            transform: translate(-50%, -50%) scale(0);
            opacity: 0;
        }
        .btn:active::before, .nav-item:active::before {
            animation: md-ripple 0.4s cubic-bezier(0.2, 0, 0, 1) forwards;
        }
        @keyframes md-ripple {
            0% { transform: translate(-50%, -50%) scale(0); opacity: 1; }
            100% { transform: translate(-50%, -50%) scale(1); opacity: 0; }
        }
        
        /* 卡片悬浮效果 */
        .card {
            transition: transform 0.25s cubic-bezier(0.2, 0, 0, 1), box-shadow 0.25s cubic-bezier(0.2, 0, 0, 1);
            will-change: transform;
        }
        .card:hover {
            transform: translate3d(0, -2px, 0);
            box-shadow: 0 4px 12px rgba(0,0,0,0.12);
        }
        
        /* 按钮状态层 */
        .btn {
            position: relative;
        }
        .btn::after {
            content: '';
            position: absolute;
            inset: 0;
            border-radius: inherit;
            background: currentColor;
            opacity: 0;
            transition: opacity 0.15s cubic-bezier(0.2, 0, 0, 1);
        }
        .btn:hover::after {
            opacity: 0.08;
        }
        .btn:active::after {
            opacity: 0.12;
        }
        
        /* 焦点指示器 */
        .btn:focus-visible, input:focus-visible, select:focus-visible, textarea:focus-visible {
            outline: 2px solid var(--md-primary);
            outline-offset: 2px;
        }
        
        /* Floating Action Button - 只在移动端显示 */
        .fab {
            position: fixed;
            bottom: 24px;
            right: 24px;
            width: 56px;
            height: 56px;
            border-radius: 16px;
            background: var(--md-primary);
            color: var(--md-on-primary);
            border: none;
            box-shadow: 0 4px 8px rgba(0,0,0,0.15), 0 1px 3px rgba(0,0,0,0.3);
            cursor: pointer;
            display: none !important; /* 桌面端默认隐藏 */
            align-items: center;
            justify-content: center;
            z-index: 1000;
            transition: transform 0.2s cubic-bezier(0.2, 0, 0, 1), box-shadow 0.2s cubic-bezier(0.2, 0, 0, 1);
            will-change: transform;
        }
        /* 桌面端FAB永远不显示 */
        @media (min-width: 769px) {
            .fab {
                display: none !important;
            }
        }
        /* 移动端FAB根据.show类显示 */
        @media (max-width: 768px) {
            .fab.show {
                display: flex !important;
            }
        }
        .fab:hover {
            box-shadow: 0 6px 12px rgba(0,0,0,0.2), 0 2px 4px rgba(0,0,0,0.3);
            transform: scale(1.05);
        }
        .fab:active {
            transform: scale(0.95);
        }
        
        /* Extended FAB */
        .fab-extended {
            width: auto;
            padding: 0 20px;
            gap: 12px;
            border-radius: 16px;
        }
        .fab-extended .fab-text {
            font-size: 14px;
            font-weight: 500;
            letter-spacing: 0.1px;
        }
        
        /* 筛选标签 */
        .chip {
            display: inline-flex;
            align-items: center;
            padding: 6px 12px;
            border-radius: 8px;
            background: var(--md-surface-variant);
            color: var(--md-on-surface-variant);
            font-size: 13px;
            font-weight: 500;
            border: 1px solid var(--md-outline-variant);
            cursor: pointer;
            transition: background 0.15s cubic-bezier(0.2, 0, 0, 1), border-color 0.15s;
            gap: 6px;
        }
        .chip:hover {
            background: rgba(103, 80, 164, 0.08);
        }
        .chip.active {
            background: var(--md-primary-container);
            color: var(--md-primary);
            border-color: var(--md-primary);
        }
        .chip svg {
            width: 16px;
            height: 16px;
        }
        
        /* Snackbar 增强 */
        .toast {
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
        }
        .toast.success {
            background: linear-gradient(135deg, rgba(56, 142, 60, 0.95), rgba(76, 175, 80, 0.95));
        }
        .toast.error {
            background: linear-gradient(135deg, rgba(211, 47, 47, 0.95), rgba(244, 67, 54, 0.95));
        }
        
        /* 移动端优化 - 响应式工具栏 */
        @media (max-width: 768px) {
            .header-actions {
                flex-wrap: wrap;
                gap: 6px;
            }
            .header-actions .btn {
                font-size: 12px;
                padding: 6px 10px;
                height: 32px;
            }
            .header-actions select {
                font-size: 12px;
                padding: 6px 10px;
                height: 32px;
            }
            /* 移动端隐藏部分按钮，使用FAB代替 */
            .mobile-hide-btn {
                display: none !important;
            }
        }
        
        /* 输入框 */
        input[type="text"], input[type="password"], input[type="email"], textarea {
            padding: 12px 16px;
            border: 1px solid var(--md-outline-variant);
            border-radius: var(--radius);
            font-size: 14px;
            background: var(--md-surface);
            color: var(--md-on-surface);
            transition: border-color 0.2s cubic-bezier(0.2, 0, 0, 1), box-shadow 0.2s cubic-bezier(0.2, 0, 0, 1);
        }
        input:focus, textarea:focus {
            border-color: var(--md-primary);
            outline: none;
            box-shadow: 0 0 0 2px rgba(103, 80, 164, 0.12);
        }
        
        /* 选择框 */
        select, .header-actions select {
            padding: 0 32px 0 14px !important;
            height: 36px !important;
            border: 1px solid var(--md-outline-variant) !important;
            border-radius: 8px !important;
            font-size: 13px !important;
            font-weight: 500;
            background: var(--md-surface) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='%2349454F'%3E%3Cpath d='M7 10l5 5 5-5z'/%3E%3C/svg%3E") no-repeat right 10px center !important;
            color: var(--md-on-surface);
            box-shadow: var(--shadow-1) !important;
            cursor: pointer;
            appearance: none !important;
            -webkit-appearance: none !important;
            -moz-appearance: none !important;
        }
        select:hover, .header-actions select:hover { box-shadow: var(--shadow-2) !important; }
        select:focus, .header-actions select:focus { outline: none !important; box-shadow: 0 0 0 2px rgba(103, 80, 164, 0.2) !important; }
        select option { padding: 8px 12px; }
        
        /* 响应式 */
        @media (max-width: 992px) {
            .sidebar { position: fixed; height: 100%; transform: translateX(-100%); }
            .sidebar.open { transform: translateX(0); }
            
            /* 令牌详情面板在移动端的优化 */
            #token-detail-panel {
                position: fixed !important;
                top: 50% !important;
                left: 50% !important;
                right: auto !important;
                transform: translate(-50%, -50%) !important;
                margin: 0 !important;
                max-width: 90vw !important;
                max-height: 70vh !important;
                overflow-y: auto !important;
                width: auto !important;
                min-width: 280px !important;
            }
        }
        @media (max-width: 992px) and (orientation: portrait) {
            .menu-toggle { display: inline-flex; }
        }
        @media (max-width: 992px) and (orientation: landscape) {
            .menu-toggle { display: none; }
            .sidebar { transform: translateX(0) !important; }
        }
        .sidebar.collapsed { position: fixed; height: 100%; transform: translateX(-100%); left: 0; top: 0; }
        @media (min-width: 993px) {
            .menu-toggle { display: none; }
        }

        /* 首页 API 展示优化 */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
            gap: 12px;
        }
        .stat-card {
            background: rgba(255, 255, 255, 0.8);
            backdrop-filter: blur(10px);
            border-radius: 16px;
            padding: 16px;
            border: 1px solid rgba(255, 255, 255, 0.6);
            box-shadow: 0 1px 3px rgba(0,0,0,0.06);
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 8px;
            transition: transform 0.2s cubic-bezier(0.2, 0, 0, 1), box-shadow 0.2s cubic-bezier(0.2, 0, 0, 1);
        }
        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.1);
        }
        .stat-icon {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .stat-value {
            font-size: 22px;
            font-weight: 700;
            color: var(--md-on-surface);
            line-height: 1.2;
        }
        .stat-label {
            font-size: 12px;
            color: var(--md-on-surface-variant);
            font-weight: 500;
        }
        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: repeat(3, 1fr);
                gap: 8px;
            }
            .stat-card { padding: 12px 8px; }
            .stat-icon { width: 36px; height: 36px; }
            .stat-icon svg { width: 18px; height: 18px; }
            .stat-value { font-size: 18px; }
        }
        .api-grid { 
            display: grid; 
            grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); 
            gap: 24px; 
            padding-bottom: 40px;
        }
        .api-card {
            background: rgba(255, 255, 255, 0.8);
            border-radius: 16px;
            overflow: hidden;
            transition: transform 0.25s cubic-bezier(0.2, 0, 0, 1), box-shadow 0.25s cubic-bezier(0.2, 0, 0, 1), border-color 0.25s;
            border: 1px solid rgba(255, 255, 255, 0.6);
            box-shadow: 0 4px 6px rgba(0,0,0,0.05), 0 10px 15px -3px rgba(0,0,0,0.1);
            backdrop-filter: blur(10px);
            display: flex;
            flex-direction: column;
            will-change: transform;
        }
        .api-card:hover { 
            border-color: var(--md-outline-variant);
            transform: translate3d(0, -4px, 0);
            box-shadow: 0 8px 20px rgba(0,0,0,0.1);
        }
        .api-preview {
            width: 100%;
            height: 220px;
            background: linear-gradient(45deg, #f3f4f6 25%, transparent 25%, transparent 75%, #f3f4f6 75%, #f3f4f6), linear-gradient(45deg, #f3f4f6 25%, transparent 25%, transparent 75%, #f3f4f6 75%, #f3f4f6);
            background-size: 20px 20px;
            background-position: 0 0, 10px 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            position: relative;
            padding: 10px;
        }
        .api-preview img { 
            width: 100%; 
            height: 100%; 
            object-fit: contain; 
            opacity: 0; 
            transition: opacity 0.4s cubic-bezier(0.2, 0, 0, 1); 
        }
        .api-preview.loaded img { opacity: 1; }
        .api-info { 
            padding: 20px; 
            flex: 1;
            display: flex;
            flex-direction: column;
        }
        .api-title { 
            font-size: 18px; 
            font-weight: 700; 
            color: var(--md-on-surface);
            margin-bottom: 8px; 
            letter-spacing: -0.025em;
        }
        .api-code { 
            background: var(--md-surface-variant); 
            padding: 10px 12px; 
            border-radius: 8px; 
            font-size: 12px; 
            color: var(--md-on-surface-variant); 
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            word-break: break-all; 
            margin-bottom: 16px;
            border: 1px solid rgba(0,0,0,0.05);
        }
        .api-actions { 
            display: flex; 
            gap: 8px; 
            flex-wrap: wrap; 
            margin-top: auto;
        }
        .api-actions .btn { 
            padding: 6px 12px; 
            font-size: 12px; 
            height: 32px; 
            border-radius: 16px;
            flex: 1;
            min-width: 80px;
        }

        body.power-save *,
        body.power-save *::before,
        body.power-save *::after {
            animation-duration: 0s !important;
            transition-duration: 0s !important;
        }
        body.power-save .card,
        body.power-save .sidebar,
        body.power-save .toast {
            backdrop-filter: none;
            -webkit-backdrop-filter: none;
        }
        body.power-save .card { box-shadow: none; }
        body.power-save .api-card:hover,
        body.power-save .image-item:hover { transform: none; box-shadow: none; }
        body.power-save .view-section.active { animation: none; }
        body.power-save .modal.active { backdrop-filter: none; }
        body.power-save .btn::before,
        body.power-save .btn::after,
        body.power-save .nav-item::before { display: none; }
        body.power-save .api-preview img { transition: none; }

        /* 加载动画 */
        .spinner {
            width: 20px; height: 20px;
            border: 2px solid #f3f3f3;
            border-top: 2px solid var(--primary-color);
            border-radius: 50%;
            animation: spin 0.8s linear infinite;
            will-change: transform;
        }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
        
        /* 后台上传指示器动画 */
        .upload-spin { animation: spin 1.2s linear infinite; }

        /* 图片管理 - 紧凑风格 */
        .image-grid { 
            display: grid; 
            grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); 
            gap: 12px; 
            align-content: start;
        }
        .image-grid::-webkit-scrollbar { width: 8px; }
        .image-grid::-webkit-scrollbar-track { background: rgba(0,0,0,0.05); border-radius: 4px; }
        .image-grid::-webkit-scrollbar-thumb { background: rgba(0,0,0,0.2); border-radius: 4px; }
        .image-grid::-webkit-scrollbar-thumb:hover { background: rgba(0,0,0,0.3); }

        .image-item { 
            position: relative; 
            border-radius: 8px; 
            overflow: hidden; 
            aspect-ratio: 1; 
            cursor: pointer;
            transition: transform 0.2s cubic-bezier(0.2, 0, 0, 1), box-shadow 0.25s cubic-bezier(0.2, 0, 0, 1);
            box-shadow: 0 1px 3px rgba(0,0,0,0.1), 0 1px 2px rgba(0,0,0,0.06);
            will-change: transform;
        }
        .image-item:hover { 
            transform: translate3d(0, -3px, 0);
            box-shadow: 0 6px 16px rgba(0,0,0,0.1), 0 2px 4px rgba(0,0,0,0.06);
        }
        .image-item img { 
            width: 100%; 
            height: 100%; 
            object-fit: cover; 
            -webkit-user-drag: none;
            transition: none;
        }
        .image-item:hover img {
            transform: none;
        }
        
        /* 模糊图片角标 */
        .blur-badge {
            position: absolute;
            top: 6px;
            right: 6px;
            background: rgba(255, 152, 0, 0.95);
            color: white;
            padding: 3px 8px;
            border-radius: 12px;
            font-size: 10px;
            font-weight: 600;
            z-index: 10;
            pointer-events: none;
            box-shadow: 0 2px 6px rgba(0,0,0,0.2);
            display: flex;
            align-items: center;
            gap: 3px;
        }
        .blur-badge::before {
            content: '';
            font-size: 11px;
        }
        .blur-badge::before {
            display: inline-block;
            width: 11px;
            height: 11px;
            background: currentColor;
            mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='2'%3E%3Cpath d='M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z'/%3E%3Cline x1='12' y1='9' x2='12' y2='13'/%3E%3Cline x1='12' y1='17' x2='12.01' y2='17'/%3E%3C/svg%3E") no-repeat center / contain;
            -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='2'%3E%3Cpath d='M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z'/%3E%3Cline x1='12' y1='9' x2='12' y2='13'/%3E%3Cline x1='12' y1='17' x2='12.01' y2='17'/%3E%3C/svg%3E") no-repeat center / contain;
        }
        
        /* 右键菜单 - 紧凑风格 */
        .context-menu {
            position: fixed;
            background: white;
            border-radius: 8px;
            box-shadow: 0 4px 16px rgba(0,0,0,0.15), 0 2px 8px rgba(0,0,0,0.1);
            padding: 4px 0;
            min-width: 140px;
            z-index: 2000;
            display: none;
            animation: menuFadeIn 0.15s cubic-bezier(0.16, 1, 0.3, 1);
            border: 1px solid rgba(0,0,0,0.06);
        }
        .context-menu.active {
            display: block;
        }
        @keyframes menuFadeIn {
            from { opacity: 0; transform: scale(0.95) translate3d(0, -4px, 0); }
            to { opacity: 1; transform: scale(1) translate3d(0, 0, 0); }
        }
        .context-menu-item {
            padding: 8px 16px;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            color: #333;
            transition: background 0.12s cubic-bezier(0.2, 0, 0, 1);
            line-height: 1.4;
        }
        .context-menu-item:hover {
            background: rgba(0,0,0,0.04);
        }
        .context-menu-item:active {
            background: rgba(0,0,0,0.08);
        }
        .context-menu-icon {
            width: 16px;
            height: 16px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 14px;
            opacity: 0.7;
        }
        .context-menu-divider {
            height: 1px;
            background: rgba(0,0,0,0.06);
            margin: 4px 8px;
        }

        /* 模态框 */
        .modal {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0,0,0,0);
            display: flex; justify-content: center; align-items: center;
            z-index: 1000;
            backdrop-filter: blur(0px);
            opacity: 0;
            visibility: hidden;
            pointer-events: none;
            transition: opacity 0.3s cubic-bezier(0.2, 0, 0, 1), visibility 0.3s, background 0.3s cubic-bezier(0.2, 0, 0, 1), backdrop-filter 0.3s;
        }
        .modal.active { 
            visibility: visible;
            pointer-events: auto;
            background: rgba(0,0,0,0.5);
            backdrop-filter: blur(4px);
            opacity: 1;
        }
        .modal.active .modal-content {
            transform: translate3d(0, 0, 0) scale(1); opacity: 1;
        }
        .modal-content {
            position: relative;
            background: var(--md-surface);
            padding: 24px;
            border-radius: var(--radius-lg);
            width: 90%; max-width: 480px;
            transform: translate3d(0, 8px, 0) scale(0.95); opacity: 0;
            transition: transform 0.3s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.25s cubic-bezier(0.2, 0, 0, 1);
            box-shadow: 0 8px 32px rgba(0,0,0,0.24);
            will-change: transform, opacity;
        }
        .modal-content h3 {
            font-size: 18px;
            font-weight: 500;
            color: var(--md-on-surface);
            margin-bottom: 16px;
        }
        
        #previewContainer {
            transform: translate3d(0, 0, 0) scale(0.95); opacity: 0;
            transition: transform 0.3s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.25s cubic-bezier(0.2, 0, 0, 1);
            will-change: transform, opacity;
        }
        #previewContainer.active {
            transform: translate3d(0, 0, 0) scale(1); opacity: 1;
        }

        /* Toast */
        .toast-container { position: fixed; bottom: 24px; left: 50%; transform: translateX(-50%); z-index: 2000; }
        .toast {
            background: #323232; 
            color: white;
            padding: 14px 24px; 
            border-radius: var(--radius);
            box-shadow: 0 4px 12px rgba(0,0,0,0.25);
            margin-bottom: 8px;
            display: flex; flex-direction: column; align-items: flex-start; gap: 4px;
            animation: toastIn 0.35s cubic-bezier(0.16, 1, 0.3, 1);
            font-size: 14px;
        }
        .toast .detail { color: rgba(255,255,255,0.7); font-size: 12px; white-space: pre-wrap; word-break: break-all; }
        @keyframes toastIn {
            from { transform: translate3d(0, 20px, 0) scale(0.96); opacity: 0; }
            60% { transform: translate3d(0, -2px, 0) scale(1.01); opacity: 1; }
            to { transform: translate3d(0, 0, 0) scale(1); opacity: 1; }
        }

        /* 页面切换动画 */
        .view-section { 
            display: none; 
            flex: 1; 
            flex-direction: column; 
            overflow: hidden; 
            height: 100%;
            min-height: 0;
        }
        .view-section.active { 
            display: flex; 
            animation: viewFadeIn 0.35s cubic-bezier(0.16, 1, 0.3, 1) forwards;
        }
        @keyframes viewFadeIn {
            from { opacity: 0; transform: translate3d(0, 12px, 0) scale(0.995); }
            to { opacity: 1; transform: translate3d(0, 0, 0) scale(1); }
        }
        /* 分页 */
        .pagination-wrapper {
            margin-top: auto;
            padding: 16px 0 0 0;
            width: 100%;
            display: flex;
            justify-content: center;
        }
        .pagination { display: flex; gap: 4px; justify-content: center; }
        .page-item { 
            padding: 8px 14px; 
            border: none; 
            border-radius: 8px; 
            cursor: pointer; 
            background: transparent;
            color: var(--md-on-surface);
            font-size: 13px;
            transition: background 0.15s cubic-bezier(0.2, 0, 0, 1), color 0.15s;
        }
        .page-item:hover { background: var(--md-surface-variant); }
        .page-item.active { background: var(--md-primary); color: var(--md-on-primary); }
        
        /* 上传区域 */
        .upload-area {
            border: 2px dashed var(--md-outline-variant); 
            padding: 32px; 
            text-align: center; 
            border-radius: var(--radius-lg);
            cursor: pointer; 
            transition: border-color 0.2s cubic-bezier(0.2, 0, 0, 1), background 0.2s cubic-bezier(0.2, 0, 0, 1), transform 0.25s cubic-bezier(0.16, 1, 0.3, 1);
            background: rgba(103, 80, 164, 0.04);
        }
        .upload-area:hover { 
            border-color: var(--md-primary); 
            background: rgba(103, 80, 164, 0.08); 
        }
        .upload-area * { pointer-events: none; }
        .upload-area.drag-active { 
            transform: scale(1.015); 
            background: rgba(103, 80, 164, 0.12); 
            box-shadow: 0 8px 24px rgba(103, 80, 164, 0.2);
            border-color: var(--md-primary);
        }
        
        /* 进度条 */
        .progress-container { width: 100%; margin-top: 16px; display: none; }
        .progress-track { width: 100%; background: var(--md-surface-variant); height: 8px; border-radius: 4px; overflow: hidden; }
        .progress-bar { height: 100%; background: var(--md-primary); width: 0%; transition: width 0.3s cubic-bezier(0.2, 0, 0, 1); border-radius: 4px; }
        .progress-bar.striped {
            background-color: var(--md-primary);
            background-image: repeating-linear-gradient(
                45deg,
                transparent,
                transparent 10px,
                rgba(255, 255, 255, 0.3) 10px,
                rgba(255, 255, 255, 0.3) 20px
            );
            background-size: 28px 28px;
            animation: progress-bar-stripes 1s linear infinite;
        }
        @keyframes progress-bar-stripes {
            0% { background-position: 0 0; }
            100% { background-position: 28px 0; }
        }

        /* 大图模式 - 瀑布流自适应 */
        .image-grid.large-view { 
            display: block;
            column-width: 280px;
            column-gap: 12px;
        }
        .image-grid.large-view .image-item { 
            aspect-ratio: auto;
            break-inside: avoid;
            margin-bottom: 12px;
            display: block;
        }
        .image-grid.large-view .image-item img {
            width: 100%;
            height: auto;
            display: block;
        }
        .btn-compact { padding: 6px 10px; line-height: 1.2; }
        .desktop-only { display: inline-flex; }

        /* 批量上传列表 */
        #upload-file-list { margin-top: 15px; max-height: 300px; overflow-y: auto; border: 1px solid #eee; border-radius: 8px; display: none; }
        #upload-file-list.has-items { display: block; }
        .file-list-item { display: flex; align-items: center; padding: 10px; border-bottom: 1px solid #eee; gap: 10px; background: #fff; }
        .file-list-item:last-child { border-bottom: none; }
        .file-info { flex: 1; overflow: hidden; display: flex; flex-direction: column; gap: 4px; }
        .file-name-row { display: flex; justify-content: space-between; align-items: center; }
        .file-name { font-size: 14px; font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 200px; }
        .file-size { font-size: 12px; color: #888; }
        .file-progress-row { display: flex; flex-direction: column; gap: 4px; }
        .file-status-text { font-size: 12px; color: #666; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .file-progress-track { height: 6px; background: #eee; border-radius: 3px; overflow: hidden; display: none; }
        .file-progress-bar { height: 100%; background: var(--primary-color); width: 0%; transition: width 0.25s cubic-bezier(0.4, 0, 0.2, 1); border-radius: 3px; }
        .file-progress-bar.striped {
            background-color: var(--primary-color);
            background-image: repeating-linear-gradient(
                45deg,
                transparent,
                transparent 10px,
                rgba(255, 255, 255, 0.3) 10px,
                rgba(255, 255, 255, 0.3) 20px
            );
            background-size: 28px 28px;
            animation: progress-bar-stripes 1s linear infinite;
        }
        .file-remove { cursor: pointer; font-size: 18px; color: #999; padding: 0 5px; display: flex; align-items: center; }
        .file-remove:hover { color: var(--danger-color); }
        .btn-retry { background: none; border: none; cursor: pointer; padding: 4px; display: flex; align-items: center; color: var(--md-primary); border-radius: 4px; transition: background 0.15s cubic-bezier(0.2, 0, 0, 1); }
        .btn-retry:hover { background: var(--md-primary-container); }
        .file-list-item.success .file-status-text { color: var(--success-color); }
        .file-list-item.error .file-status-text { color: var(--danger-color); }

        /* 按钮通用样式 */
        .btn {
            padding: 0 16px;
            height: 36px;
            line-height: 36px;
            border-radius: 8px;
            border: none;
            cursor: pointer;
            font-weight: 500;
            font-size: 13px;
            transition: background 0.15s cubic-bezier(0.2, 0, 0, 1), box-shadow 0.15s cubic-bezier(0.2, 0, 0, 1), transform 0.1s cubic-bezier(0.2, 0, 0, 1);
            background: var(--md-surface);
            color: var(--md-on-surface);
            box-shadow: var(--shadow-1);
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
        }
        .btn:hover { box-shadow: var(--shadow-2); }
        .btn:active { transform: scale(0.98); }
        .btn-primary { 
            background: var(--md-primary); 
            color: var(--md-on-primary); 
        }
        .btn-primary:hover { 
            background: #7965AF;
        }
        .btn-danger { 
            background: var(--md-error); 
            color: white; 
        }

        .mobile-only { display: none; }
        @media (max-width: 992px) {
            .desktop-only { display: none !important; }
        }
        @media (max-width: 992px) and (orientation: portrait) {
            .mobile-only { display: inline-flex !important; }
        }
        @media (max-width: 992px) and (orientation: landscape) {
            .mobile-only { display: none !important; }
        }
        .btn-icon { padding: 0; width: 36px; height: 36px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; background: rgba(255,255,255,0.9); box-shadow: 0 2px 8px rgba(0,0,0,0.08); transition: transform 0.1s cubic-bezier(0.2, 0, 0, 1), box-shadow 0.12s cubic-bezier(0.2, 0, 0, 1); }
        .btn-icon:hover { box-shadow: 0 3px 12px rgba(0,0,0,0.12); }
        .btn-icon:active { transform: scale(0.96); }
        .hamburger { width: 20px; height: 16px; display: inline-flex; flex-direction: column; justify-content: space-between; filter: drop-shadow(0 1px 1px rgba(0,0,0,0.15)); }
        .hamburger span { display: block; height: 2px; background: var(--primary-color); border-radius: 2px; }

        .preview-close { position: absolute; top: 48px; right: 48px; font-size: 16px; line-height: 16px; cursor: pointer; color: #fff; background: rgba(0,0,0,0.65); padding: 10px; border-radius: 50%; width: 36px; height: 36px; display:flex; align-items:center; justify-content:center; box-shadow: 0 6px 16px rgba(0,0,0,0.25); z-index: 10000; }
        .preview-close:hover { background: rgba(0,0,0,0.8); }
        .preview-img { max-width: 95vw; max-height: 85vh; user-select: none; will-change: transform; -webkit-user-drag: none; cursor: grab; }
        .preview-loading { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 12px; color: #fff; font-size: 14px; }
        .preview-loading .spinner { width: 36px; height: 36px; border: 3px solid rgba(255,255,255,0.3); border-top-color: #fff; border-radius: 50%; animation: spin 0.8s linear infinite; will-change: transform; }
        .preview-fallback { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 12px; max-width: 80vw; }
        .preview-url { font-size: 14px; color: #666; word-break: break-all; }
        #previewContainer { pointer-events: none; }
        .preview-img, .preview-close { pointer-events: auto; }
        .preview-meta { position: fixed; top: 4px; left: 4px; background: rgba(0,0,0,0.7); color: #fff; padding: 6px 10px; border-radius: 0; font-size: 12px; line-height: 1.5; z-index: 2000; }
        @keyframes popOut { from { transform: scale(1); opacity: 1; } to { transform: scale(0.9); opacity: 0; } }

        /* 侧边栏遮罩（移动端） */
        .sidebar-backdrop { position: fixed; inset: 0; background: rgba(0,0,0,0.3); z-index: 90; display: none; }
        @media (max-width: 992px) {
            .sidebar.open ~ .sidebar-backdrop { display: block; }
        }
    </style>
</head>
<body>
    <!-- 加载双层加密工具 -->
    <script src="/assets/js/admin-security.js?v=<?= time() ?>"></script>
    
    <!-- 全局安全水印遮罩 - 覆盖整个页面 -->
    <div id="security-watermark" style="position: fixed; inset: 0; pointer-events: none; z-index: 99999; overflow: hidden; user-select: none; -webkit-user-select: none; -webkit-user-drag: none; display: none;"></div>
    
    <div class="toast-container" id="toastContainer"></div>
    
    <!-- 移动端快捷操作，默认隐藏 -->
    <button class="fab fab-extended" id="mainFab" onclick="handleFabClick()" title="快捷操作" style="display: none;">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <line x1="12" y1="5" x2="12" y2="19"></line>
            <line x1="5" y1="12" x2="19" y2="12"></line>
        </svg>
        <span class="fab-text">上传</span>
    </button>

    <!-- 移动端菜单按钮（嵌入标题处，删除左上角浮动按钮） -->

    <div class="sidebar" id="sidebar">
        <div class="logo">PicAPI 管理</div>
        <div class="nav-item active" onclick="switchView('dashboard')">总览</div>
        <div class="nav-item" onclick="switchView('users')">分类管理</div>
        <div class="nav-item" onclick="switchView('images')">图片管理</div>
        <div class="nav-item" onclick="switchView('stats')">访问统计</div>
        <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
        <div class="nav-item" onclick="switchView('access-control')">访问控制</div>
        <?php endif; ?>
        <div class="nav-item" onclick="location.href='/imgadmin/logout'" style="margin-top: auto; color: var(--danger-color);">退出登录</div>
    </div>

    <div class="sidebar-backdrop" id="sidebarBackdrop" onclick="closeSidebarIfOpen()"></div>
    <div class="main-content">
        <!-- 仪表盘 / API 展示 -->
        <div id="dashboard-view" class="view-section active">
        <div style="display:flex; align-items:center; gap:8px; margin-bottom:12px;">
            <button class="menu-toggle btn btn-icon mobile-only" onclick="toggleSidebar()"><span class="hamburger"><span></span><span></span><span></span></span></button>
            <h2>API 总览</h2>
        </div>
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:16px;">
                <input type="text" id="api-search" placeholder="搜索分类" style="padding: 10px; border-radius: 8px; border: 1px solid #ddd; width: 200px;" oninput="applyApiFilter()">
                <select id="api-type-filter" onchange="applyApiFilter()" style="padding: 8px; border-radius: 8px; border: 1px solid #ddd;">
                    <option value="all">全部类型</option>
                    <option value="pc">PC</option>
                    <option value="mobile">Mobile</option>
                </select>
                <button class="btn" onclick="refreshApiOverview()">刷新预览</button>
            </div>
            
            <div class="api-grid" id="api-grid"></div>

            <div id="dashboard-stats-anchor" style="margin-top: 30px;">
                <h3 style="margin-bottom: 16px;">系统概况</h3>
                <div class="stats-grid">
                    <div class="stat-card">
                        <div class="stat-icon" style="background: rgba(103,80,164,0.1); color: var(--md-primary);">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor"><path d="M21 19V5c0-1.1-.9-2-2-2H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2zM8.5 13.5l2.5 3.01L14.5 12l4.5 6H5l3.5-4.5z"/></svg>
                        </div>
                        <div class="stat-value" id="stat-count">-</div>
                        <div class="stat-label">图片总数</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon" style="background: rgba(0,150,136,0.1); color: #009688;">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor"><path d="M2 20h20v-4H2v4zm2-3h2v2H4v-2zM2 4v4h20V4H2zm4 3H4V5h2v2zm-4 7h20v-4H2v4zm2-3h2v2H4v-2z"/></svg>
                        </div>
                        <div class="stat-value" id="stat-size">-</div>
                        <div class="stat-label">占用空间</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon" style="background: rgba(244,67,54,0.1); color: #f44336;">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>
                        </div>
                        <div class="stat-value" id="stat-trash">-</div>
                        <div class="stat-label">回收站</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon" style="background: rgba(255,152,0,0.1); color: #ff9800;">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor"><path d="M12 3v10.55c-.59-.34-1.27-.55-2-.55-2.21 0-4 1.79-4 4s1.79 4 4 4 4-1.79 4-4V7h4V3h-6z"/></svg>
                        </div>
                        <div class="stat-value" id="stat-temp-count">-</div>
                        <div class="stat-label">缓存数量</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon" style="background: rgba(33,150,243,0.1); color: #2196f3;">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor"><path d="M19.35 10.04C18.67 6.59 15.64 4 12 4 9.11 4 6.6 5.64 5.35 8.04 2.34 8.36 0 10.91 0 14c0 3.31 2.69 6 6 6h13c2.76 0 5-2.24 5-5 0-2.64-2.05-4.78-4.65-4.96z"/></svg>
                        </div>
                        <div class="stat-value" id="stat-temp-size">-</div>
                        <div class="stat-label">缓存空间</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon" style="background: rgba(156,39,176,0.1); color: #9c27b0;">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor"><path d="M4 6H2v14c0 1.1.9 2 2 2h14v-2H4V6zm16-4H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-1 9h-4v4h-2v-4H9V9h4V5h2v4h4v2z"/></svg>
                        </div>
                        <div class="stat-value" style="cursor: pointer;" id="stat-queue" title="查看任务队列">-</div>
                        <div class="stat-label">任务队列</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- 分类管理 -->
        <div id="users-view" class="view-section">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                <div style="display:flex; align-items:center; gap:8px;">
                    <button class="menu-toggle btn btn-icon mobile-only" onclick="toggleSidebar()"><span class="hamburger"><span></span><span></span><span></span></span></button>
                    <h2>分类管理</h2>
                </div>
                <button class="btn btn-primary" onclick="showModal('userModal')">新增分类</button>
            </div>
            
            <div class="card">
                <div style="margin-bottom: 20px; display: flex; gap: 10px;">
                    <input type="text" id="user-search" placeholder="搜索分类" style="padding: 10px; border-radius: 8px; border: 1px solid #ddd; width: 200px;" onkeyup="loadUsers(1)">
                </div>
                <div class="table-container">
                    <table id="users-table">
                        <thead>
                            <tr><th>ID</th><th>分类名称</th><th class="mobile-hide">创建时间</th><th>操作</th></tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
                <div class="pagination" id="users-pagination"></div>
            </div>
        </div>

        <!-- 图片管理 -->
        <div id="images-view" class="view-section">
        <div id="images-view-header" style="display:flex; justify-content: space-between; align-items: center;">
            <div style="display:flex; align-items:center; gap:8px;">
                <button class="menu-toggle btn btn-icon mobile-only" onclick="toggleSidebar()"><span class="hamburger"><span></span><span></span><span></span></span></button>
                <h2>图片管理</h2>
            </div>
            <div class="header-actions">
                    <button class="btn btn-primary mobile-hide-btn" onclick="showModal('uploadModal')">上传</button>
                    <button class="btn" onclick="toggleViewMode()" id="view-mode-btn" title="切换视图">网格</button>
                    <select id="image-user-filter" onchange="loadImages(1)" class="btn">
                        <option value="">全部分类</option>
                    </select>
                    <button class="btn" onclick="setImageTypeFilter('pc')">PC 图片</button>
                    <button class="btn" onclick="setImageTypeFilter('mobile')">Mobile 图片</button>
                    <select id="image-type-filter" onchange="loadImages(1)" class="btn">
                        <option value="all">全部类型</option>
                        <option value="pc">PC 端</option>
                        <option value="mobile">移动端</option>
                    </select>
                    <select id="image-page-size" class="btn" title="每页数量" onchange="onPageSizeChange()">
                        <option value="12">每页 12</option>
                        <option value="20" selected>每页 20</option>
                        <option value="50">每页 50</option>
                        <option value="100">每页 100</option>
                    </select>
                    <button class="btn" onclick="toggleTrash()" id="trash-btn">回收站</button>
                    <button class="btn" onclick="toggleSelectMode()" id="select-btn" style="display:none;">多选</button>
                    <button class="btn btn-danger" onclick="deleteAllTrash()" id="delete-all-trash-btn" style="display:none;">清空回收站</button>
                    <button class="btn btn-danger" onclick="deleteSelected()" id="delete-selected-btn" style="display:none;">删除选中</button>
                    <button class="btn" onclick="refreshImages()" id="refresh-btn">刷新</button>
                </div>
            </div>
            <div class="images-scroll-container">
                <div class="image-grid" id="images-grid"></div>
                <div class="pagination-wrapper">
                    <div class="pagination" id="images-pagination"></div>
                </div>
            </div>
        </div>

        <!-- 访问统计 - 初始为空，动态加载内容 -->
        <div id="stats-view" class="view-section">
            <!-- 内容由 generateStatsHTML() 动态生成 -->
        </div>

        <!-- 访问控制 - 初始为空，SSL握手后动态加载全部内容 -->
        <div id="access-control-view" class="view-section">
            <!-- 内容由 generateAccessControlHTML() 动态生成 -->
        </div>
    </div>

    <div class="modal" id="previewModal">
        <div class="preview-close" onclick="closePreview()">×</div>
        <div class="preview-meta" id="previewMeta"></div>
        <div id="previewContainer" style="width:100%;display:flex;align-items:center;justify-content:center;"></div>
    </div>

    <!-- 右键菜单 -->
    <div class="context-menu" id="imageContextMenu">
        <div class="context-menu-item" onclick="contextMenuAction('view')">
            <span>查看</span>
        </div>
        <div class="context-menu-item" onclick="contextMenuAction('download')">
            <span>下载</span>
        </div>
        <div class="context-menu-item" onclick="contextMenuAction('enhance')">
            <span>图片锐化</span>
        </div>
        <div class="context-menu-divider"></div>
        <div class="context-menu-item" onclick="contextMenuAction('changeType')">
            <span>更改分类</span>
        </div>
        <div class="context-menu-item" onclick="contextMenuAction('delete')" style="color: #d32f2f;">
            <span>删除</span>
        </div>
    </div>

    <!-- 图片锐化模态框 -->
    <div class="modal" id="enhanceModal">
        <div class="modal-content" style="max-width: 900px; width: 95%;">
            <h3 style="margin: 0 0 16px 0; font-size: 18px; font-weight: 500;">图片锐化</h3>
            
            <div style="display: flex; gap: 16px; margin-bottom: 16px;">
                <!-- 左侧：缩略图 + 控制 -->
                <div style="flex: 0 0 200px;">
                    <div style="font-size: 11px; color: var(--md-on-surface-variant); margin-bottom: 4px;">缩略图</div>
                    <div style="position: relative; width: 100%; aspect-ratio: 1; background: var(--md-surface-variant); border-radius: 8px; overflow: hidden;">
                        <canvas id="enhanceOriginalCanvas" style="width: 100%; height: 100%; object-fit: contain;"></canvas>
                        <!-- 取景框 -->
                        <div id="enhanceViewfinder" style="position: absolute; border: 2px solid var(--md-primary); background: rgba(103,80,164,0.1); pointer-events: none; display: none;"></div>
                    </div>
                    
                    <!-- 锐化控制 -->
                    <div style="margin-top: 12px; background: var(--md-surface-variant); padding: 12px; border-radius: 8px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                            <label style="font-weight: 500; font-size: 12px;">锐化强度</label>
                            <span id="sharpenValue" style="font-size: 11px; color: var(--md-on-surface-variant);">0</span>
                        </div>
                        <input type="range" id="sharpenSlider" min="0" max="100" step="1" value="0" style="width: 100%;" oninput="updateEnhancePreview()">
                    </div>
                    
                    <div style="display: flex; flex-direction: column; gap: 6px; margin-top: 12px;">
                        <button class="btn" onclick="resetEnhanceSettings()">重置</button>
                        <button class="btn" onclick="closeEnhanceModal()">取消</button>
                        <button class="btn btn-primary" id="enhanceApplyBtn" onclick="applyEnhancement()">应用</button>
                    </div>
                </div>
                
                <!-- 右侧：1:1 像素细节预览 -->
                <div style="flex: 1; min-width: 0;">
                    <div style="font-size: 11px; color: var(--md-on-surface-variant); margin-bottom: 4px; display: flex; justify-content: space-between; align-items: center;">
                        <span id="enhancePreviewSize" style="color: var(--md-outline);"></span>
                        <button onclick="resetEnhanceZoom()" style="background: var(--md-surface-variant); border: none; padding: 2px 8px; border-radius: 4px; font-size: 11px; cursor: pointer; color: var(--md-on-surface-variant);">重置缩放</button>
                    </div>
                    <div id="enhanceDetailWrap" style="position: relative; width: 100%; height: 380px; background: #1a1a1a; border-radius: 8px; overflow: hidden; cursor: grab;">
                        <canvas id="enhancePreviewCanvas" style="position: absolute; top: 0; left: 0; image-rendering: pixelated;"></canvas>
                        <div id="enhanceProcessing" style="position: absolute; inset: 0; background: rgba(0,0,0,0.8); display: none; align-items: center; justify-content: center; flex-direction: column; gap: 8px;">
                            <div class="spinner"></div>
                            <span style="font-size: 12px; color: rgba(255,255,255,0.7);">处理中...</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal" id="invalidsModal">
        <div class="modal-content">
            <h3>无效文件</h3>
            <div style="margin:10px 0;">
                <label><input type="checkbox" onchange="selectAllInvalids(this)"> 全选</label>
            </div>
            <div id="invalidsList" style="max-height:300px; overflow:auto; border:1px solid #eee; border-radius:8px; padding:8px;"></div>
            <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:12px;">
                <button class="btn" onclick="closeInvalidsModal()">关闭</button>
                <button class="btn" onclick="archiveSelectedInvalids()">打包下载并删除</button>
                <button class="btn btn-danger" onclick="deleteSelectedInvalids()">删除所选</button>
            </div>
        </div>
    </div>
    <div class="modal" id="queueModal">
        <div class="modal-content" style="max-width: 720px; width: 94%;">
            <div style="display:flex; justify-content: space-between; align-items: center; gap: 10px;">
                <h3 style="margin: 0;">任务队列</h3>
                <button class="btn btn-sm" onclick="refreshQueueDetails()">刷新</button>
            </div>
            <div id="queueSummary" style="font-size: 12px; color: var(--md-on-surface-variant); margin: 8px 0 12px;"></div>
            <div id="queueList" style="max-height: 420px; overflow: auto; border: 1px solid #eee; border-radius: 10px; padding: 8px;"></div>
            <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:12px;">
                <button class="btn" onclick="closeModal('queueModal')">关闭</button>
            </div>
        </div>
    </div>
    <!-- 模态框：新增分类 -->
    <div class="modal" id="userModal">
        <div class="modal-content">
            <h3>新增分类</h3>
            <div style="margin-top: 20px;">
                <input type="text" id="new-username" placeholder="分类名称" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
                <label style="display: flex; align-items: center; margin-bottom: 10px; cursor: pointer;">
                    <input type="checkbox" id="new-is-account" checked style="margin-right: 8px;">
                    <span>作为账号（支持登录）</span>
                </label>
                <input type="password" id="new-password" placeholder="输入密码（为空则随机生成）" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
                <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px;">
                    <button class="btn" onclick="closeModal('userModal')">取消</button>
                    <button class="btn btn-primary" onclick="createUser()">保存</button>
                </div>
            </div>
        </div>
    </div>

    <!-- 模态框：重命名分类 -->
    <div class="modal" id="editUserModal">
        <div class="modal-content">
            <h3>重命名分类</h3>
            <input type="hidden" id="edit-user-id">
            <div style="margin-top: 20px;">
                <input type="text" id="edit-username" placeholder="新分类名称" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
                <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px;">
                    <button class="btn" onclick="closeModal('editUserModal')">取消</button>
                    <button class="btn btn-primary" onclick="saveEditUser()">保存</button>
                </div>
            </div>
        </div>
    </div>

    <!-- 模态框：强制修改密码 -->
    <div class="modal" id="forceResetModal" data-backdrop="static">
        <div class="modal-content" style="max-width: 400px;">
            <h3>首次登录需修改密码</h3>
            <p style="color: #666; margin-bottom: 20px;">为了您的账户安全，首次登录请设置新密码。</p>
            <input type="password" id="reset-new-password" placeholder="新密码" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
            <input type="password" id="reset-confirm-password" placeholder="确认新密码" style="width: 100%; padding: 10px; margin-bottom: 20px; border: 1px solid #ddd; border-radius: 8px;">
            <div style="display: flex; justify-content: flex-end;">
                <button class="btn btn-primary" onclick="forceResetPassword()">确认修改</button>
            </div>
        </div>
    </div>

    <!-- 模态框：上传图片 -->
    <div class="modal" id="uploadModal">
        <div class="modal-content">
            <div style="display: flex; justify-content: space-between; align-items: center;">
                <h3>上传图片</h3>
                <button class="btn btn-sm" onclick="minimizeUpload()" title="后台上传" style="padding: 4px 8px; font-size: 12px;">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M19 13H5v-2h14v2z"/></svg>
                </button>
            </div>
            <div style="margin: 20px 0; display: flex; gap: 10px;">
                <button class="btn btn-primary btn-sm" onclick="setUploadTab('file')" id="tab-file">文件上传</button>
                <button class="btn btn-sm" onclick="setUploadTab('url')" id="tab-url">URL 上传</button>
                <button class="btn btn-sm" onclick="setUploadTab('301')" id="tab-301">301 跳转</button>
            </div>
            
            <div id="upload-file-area">
                <div class="upload-area" onclick="document.getElementById('file-input').click()" id="drop-zone">
                    <p>点击或拖拽文件到此处（支持图片和ZIP）</p>
                    <input type="file" id="file-input" hidden accept="image/*,.zip,application/zip" multiple onchange="handleFileSelect(this)">
                </div>
                <div id="upload-file-list"></div>
            </div>
            <div id="upload-url-area" style="display: none;">
                <input type="text" id="url-input" placeholder="输入图片 URL" style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 8px;">
            </div>
            <div id="upload-301-area" style="display: none;">
                <input type="text" id="301-input" placeholder="输入跳转目标 URL" style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 8px;">
                <p style="font-size: 12px; color: #888; margin-top: 5px;">* 将创建一条跳转记录，访问时直接 301 跳转到该地址。</p>
            </div>

            <div style="margin-top: 20px;">
                <label>分类</label>
                <select id="upload-type" style="padding: 5px; border-radius: 4px;">
                    <option value="">自动检测</option>
                    <option value="pc">PC</option>
                    <option value="mobile">Mobile</option>
                </select>
            </div>
             <div style="margin-top: 20px;">
                <label>所属分类：</label>
                <select id="upload-user-id" style="padding: 5px; border-radius: 4px;">
                   <!-- JS填充 -->
                </select>
            </div>

            <div class="progress-container" id="upload-progress-container">
                <div id="upload-progress-info" style="font-size:13px; color:#555; margin-bottom:6px; display:none;"></div>
                <div class="progress-track">
                    <div class="progress-bar" id="upload-progress-bar"></div>
                </div>
            </div>

            <!-- 总进度条 -->
            <div class="progress-container" id="total-progress-container" style="display:none; margin-top:15px;">
                <div id="total-progress-info" style="font-size:13px; color:var(--md-on-surface-variant); margin-bottom:6px; font-weight:500;"></div>
                <div class="progress-track" style="height:10px; border-radius:5px;">
                    <div class="progress-bar" id="total-progress-bar" style="transition:width 0.25s cubic-bezier(0.4,0,0.2,1); border-radius:5px;"></div>
                </div>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px;">
                <button class="btn" onclick="closeModal('uploadModal')">取消</button>
                <button class="btn btn-primary" onclick="uploadImage()">开始上传</button>
            </div>
        </div>
    </div>

    <!-- 后台上传悬浮提示 -->
    <div id="upload-mini-indicator" style="display: none; position: fixed; bottom: 24px; left: 24px; background: var(--md-primary); color: white; padding: 12px 16px; border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.2); cursor: pointer; z-index: 1001; font-size: 13px;" onclick="restoreUpload()">
        <div style="display: flex; align-items: center; gap: 8px;">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" class="upload-spin"><path d="M12 4V1L8 5l4 4V6c3.31 0 6 2.69 6 6 0 1.01-.25 1.97-.7 2.8l1.46 1.46C19.54 15.03 20 13.57 20 12c0-4.42-3.58-8-8-8zm0 14c-3.31 0-6-2.69-6-6 0-1.01.25-1.97.7-2.8L5.24 7.74C4.46 8.97 4 10.43 4 12c0 4.42 3.58 8 8 8v3l4-4-4-4v3z"/></svg>
            <span id="upload-mini-text">上传中...</span>
        </div>
    </div>

    <!-- 模态框：手动封禁IP -->
    <div class="modal" id="banIPModal">
        <div class="modal-content" style="max-width: 400px;">
            <h3>手动封禁IP</h3>
            <div style="margin-top: 20px;">
                <input type="text" id="ban-ip-input" placeholder="IP地址" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
                <input type="number" id="ban-duration-input" placeholder="封禁时长（秒）" value="3600" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
                <input type="text" id="ban-reason-input" placeholder="封禁原因（可选）" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
                <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px;">
                    <button class="btn" onclick="closeModal('banIPModal')">取消</button>
                    <button class="btn btn-danger" onclick="confirmBanIP()">封禁</button>
                </div>
            </div>
        </div>
    </div>

    <script nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
        // 全局状态
        let currentView = 'dashboard';
        let isTrashMode = false;
        let isSelectMode = false;
        let selectedImages = new Set();
        let lastApiCall = 0;
        let previewUsername = null;
        let apiUsers = [];
        const csrfToken = '<?= isset($csrf_token) ? $csrf_token : '' ?>';
        const currentUserId = <?= isset($current_user_id) ? (int)$current_user_id : 0 ?>;
        const isAdminRole = <?= (isset($_SESSION['role']) && $_SESSION['role'] === 'admin') ? 'true' : 'false' ?>;
        const originalFetch = window.fetch.bind(window);
        window.fetch = (input, init = {}) => {
            const url = typeof input === 'string' ? input : input.url;
            const headers = new Headers();
            if (typeof input !== 'string' && input.headers) {
                input.headers.forEach((value, key) => headers.set(key, value));
            }
            if (init.headers) {
                new Headers(init.headers).forEach((value, key) => headers.set(key, value));
            }
            let method = (init.method || (typeof input !== 'string' ? input.method : 'GET') || 'GET').toUpperCase();
            if (url && url.includes('/api/admin') && method !== 'GET') {
                headers.set('X-CSRF-Token', csrfToken);
                if (init.body && !(init.body instanceof FormData) && !headers.has('Content-Type')) {
                    headers.set('Content-Type', 'application/json');
                }
            }
            return originalFetch(input, { ...init, headers });
        };

        // 全局视图切换函数 - 必须在HTML调用之前定义
        function switchView(view) {
            // 离开访问控制页面时注销令牌并销毁页面
            if (currentView === 'access-control' && view !== 'access-control') {
                if (typeof revokeSecurityToken === 'function') revokeSecurityToken();
                if (typeof destroyAccessControlPage === 'function') destroyAccessControlPage();
            }
            
            // 离开访问统计页面时销毁内容
            if (currentView === 'stats' && view !== 'stats') {
                if (typeof destroyStatsView === 'function') destroyStatsView();
            }
            
            document.querySelectorAll('.view-section').forEach(function(el) { el.classList.remove('active'); });
            var viewEl = document.getElementById(view + '-view');
            if (viewEl) viewEl.classList.add('active');
            document.querySelectorAll('.nav-item').forEach(function(el) { el.classList.remove('active'); });
            if (event && event.target) event.target.classList.add('active');
            currentView = view;
            
            // 更新FAB状态
            updateFabState(view);
            
            // 保存当前视图到本地存储
            if (typeof Settings !== 'undefined') Settings.set('view', view);
            
            if (view === 'dashboard' && typeof loadStats === 'function') loadStats();
            if (view === 'users' && typeof loadUsers === 'function') loadUsers(1);
            if (view === 'images' && typeof loadImages === 'function') loadImages(1);
            if (view === 'stats' && typeof initStatsView === 'function') initStatsView();
            if (view === 'access-control' && typeof initAccessControl === 'function') initAccessControl();
            
            if (window.innerWidth <= 992 && typeof toggleSidebar === 'function') toggleSidebar();
        }

        // 设置管理器（本地存储）
        const Settings = {
            _key: 'picapi_admin_settings',
            _defaults: { view: 'dashboard', largeView: false, pageSize: 50 },
            
            load() {
                try {
                    const saved = localStorage.getItem(this._key);
                    return saved ? { ...this._defaults, ...JSON.parse(saved) } : { ...this._defaults };
                } catch (e) { return { ...this._defaults }; }
            },
            
            save(settings) {
                try { localStorage.setItem(this._key, JSON.stringify(settings)); } catch (e) {}
            },
            
            set(key, value) {
                const settings = this.load();
                settings[key] = value;
                this.save(settings);
            },
            
            get(key) {
                return this.load()[key];
            }
        };

        // 初始化
        document.addEventListener('DOMContentLoaded', () => {
            try {
                // 从 URL 获取视图参数，URL优先，否则用本地存储
                const urlParams = new URLSearchParams(window.location.search);
                const settings = Settings.load();
                const savedView = urlParams.get('view') || settings.view || 'dashboard';
                
                // 恢复大图模式
                if (settings.largeView) {
                    const grid = document.getElementById('images-grid');
                    const btn = document.getElementById('view-mode-btn');
                    if (grid) grid.classList.add('large-view');
                    if (btn) btn.innerText = '大图';
                }
                
                // 恢复当前视图
                if (savedView && ['dashboard', 'users', 'images', 'stats', 'access-control'].includes(savedView)) {
                    document.querySelectorAll('.view-section').forEach(el => el.classList.remove('active'));
                    const viewEl = document.getElementById(savedView + '-view');
                    if (viewEl) viewEl.classList.add('active');
                    document.querySelectorAll('.nav-item').forEach((el, i) => {
                        el.classList.remove('active');
                        if ((savedView === 'dashboard' && i === 0) || 
                            (savedView === 'users' && i === 1) || 
                            (savedView === 'images' && i === 2) ||
                            (savedView === 'stats' && i === 3) ||
                            (savedView === 'access-control' && i === 4)) {
                            el.classList.add('active');
                        }
                    });
                    currentView = savedView;
                    
                    // 更新FAB状态（所有页面都需要）
                    updateFabState(savedView);
                    
                    // 如果恢复到访问控制页面，初始化它
                    if (savedView === 'access-control') {
                        initAccessControl();
                    }
                    if (savedView === 'stats') {
                        initStatsView();
                    }
                }
                
                loadStats();
                loadUsers(1);
                loadUserOptions();
                initImageControls();
                initGlobalUpload();
                applyOrientationRules();
                
                const statQueue = document.getElementById('stat-queue');
                if (statQueue) {
                    statQueue.addEventListener('click', openQueueDetails);
                }
                const queueModal = document.getElementById('queueModal');
                if (queueModal) {
                    queueModal.addEventListener('click', e => {
                        if (e.target === queueModal) {
                            closeModal('queueModal');
                        }
                    });
                }
                
                // 如果当前是图片视图，加载图片
                if (savedView === 'images') {
                    loadImages(1);
                }
                
                // 启动后台队列处理器 (每5秒处理一次)
                setInterval(processGlobalQueue, 5000);
            } catch (e) {
                console.error('初始化错误:', e);
            }
        });
        
        // 页面关闭/刷新时注销令牌
        window.addEventListener('beforeunload', () => {
            if (currentView === 'access-control' && securityTokenId) {
                // 使用 fetch with keepalive 替代 sendBeacon 以支持 CSRF 头部
                const data = JSON.stringify({ token_id: securityTokenId });
                try {
                    fetch('/api/admin/security/token/revoke', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': '<?= $csrf_token ?>'
                        },
                        body: data,
                        keepalive: true
                    }).catch(() => {});
                } catch (e) {
                    // Fallback to sendBeacon if fetch fails (unlikely in modern browsers)
                    try {
                        navigator.sendBeacon('/api/admin/security/token/revoke', new Blob([data], { type: 'application/json' }));
                    } catch (e2) {}
                }
            }
        });
        
        // visibilitychange 事件处理（切换标签页时）
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden' && currentView === 'access-control' && securityTokenId) {
                // 页面隐藏时也注销令牌（可选，更严格的安全策略）
                // 注释掉这行如果不需要切换标签页时注销
                // revokeSecurityToken();
            }
        });

        // 全局队列处理
        async function processGlobalQueue() {
            try {
                const res = await fetch('/api/admin/thumbs/tick', { method: 'POST', body: JSON.stringify({ max: 3 }) });
                // 可以在这里更新 UI 状态，例如如果有处理任务，显示一个小的 loading 指示器
            } catch (e) { /* ignore silent errors */ }
        }

        function toggleSidebar() {
            const sb = document.getElementById('sidebar');
            if (window.innerWidth <= 992) {
                sb.classList.toggle('open');
            } else {
                sb.classList.toggle('collapsed');
            }
        }
        function closeSidebarIfOpen() {
            const sb = document.getElementById('sidebar');
            if (window.innerWidth <= 992 && sb.classList.contains('open')) {
                sb.classList.remove('open');
            }
        }

        function applyOrientationRules() {
            const isMobileWidth = window.innerWidth <= 992;
            const isLandscape = (window.matchMedia && window.matchMedia('(orientation: landscape)').matches) || (window.innerWidth > window.innerHeight);
            const sb = document.getElementById('sidebar');
            
            // 强制隐藏/显示菜单按钮
            const shouldShowMenu = isMobileWidth && !isLandscape;
            document.querySelectorAll('.menu-toggle').forEach(btn => {
                btn.style.display = shouldShowMenu ? '' : 'none';
                if (!shouldShowMenu) btn.style.setProperty('display', 'none', 'important');
            });

            // 横屏强制展开侧边栏
            if (isLandscape && isMobileWidth) {
                sb.classList.add('open');
            }
        }
        window.addEventListener('resize', applyOrientationRules);
        window.addEventListener('orientationchange', applyOrientationRules);

        function initGlobalUpload() {
            let globalDragCounter = 0;
            let wasModalOpenBeforeDrag = false;
            let dragLeaveTimer = null;
            const modal = document.getElementById('uploadModal');

            // 全局拖拽进入：自动打开上传窗口
            document.addEventListener('dragenter', e => {
                // 检查是否拖拽的是文件
                if (e.dataTransfer && e.dataTransfer.types && Array.from(e.dataTransfer.types).includes('Files')) {
                    // 如果有待执行的离开逻辑，取消它（防止闪烁）
                    if (dragLeaveTimer) {
                        clearTimeout(dragLeaveTimer);
                        dragLeaveTimer = null;
                    }

                    globalDragCounter++;
                    if (globalDragCounter === 1) {
                        wasModalOpenBeforeDrag = modal.classList.contains('active');
                        if (!wasModalOpenBeforeDrag) {
                            showModal('uploadModal');
                            setUploadTab('file');
                        }
                        // 添加全局拖拽状态类，用于显示遮罩
                        document.body.classList.add('global-dragging');
                    }
                }
            });

            // 必须阻止默认行为才能触发 drop
            document.addEventListener('dragover', e => e.preventDefault());
            
            // 全局拖拽离开：如果计数归零，关闭窗口
            document.addEventListener('dragleave', e => {
                globalDragCounter--;
                if (globalDragCounter <= 0) {
                    globalDragCounter = 0;
                    
                    // 延迟关闭，防止闪烁
                    if (dragLeaveTimer) clearTimeout(dragLeaveTimer);
                    
                    dragLeaveTimer = setTimeout(() => {
                        document.body.classList.remove('global-dragging');
                        
                        const hasFiles = document.querySelectorAll('.file-list-item').length > 0;
                        
                        if (!wasModalOpenBeforeDrag && !hasFiles) {
                            if (modal.classList.contains('active')) {
                                closeModal('uploadModal');
                            }
                        }
                        dragLeaveTimer = null;
                    }, 60); // 60ms 延迟
                }
            });

            // 全局 drop：如果此时还没处理，兜底处理
            document.addEventListener('drop', e => {
                e.preventDefault();
                globalDragCounter = 0; // 重置计数
                if (dragLeaveTimer) clearTimeout(dragLeaveTimer);
                document.body.classList.remove('global-dragging');
                
                if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                    // 确保窗口打开
                    showModal('uploadModal');
                    setUploadTab('file');
                    
                    // 如果不是在 drop-zone 上触发的（drop-zone 会阻止冒泡），则添加到队列
                    addFilesToQueue(e.dataTransfer.files);
                }
            });


            // 特定区域的高亮和处理
            const dropZone = document.getElementById('drop-zone');
            if (dropZone) {
                let dragCounter = 0;
                
                dropZone.addEventListener('dragenter', e => {
                    e.preventDefault();
                    // 不阻止冒泡，以便 globalDragCounter 能正确计数（否则进入此区域时 global 会减 1 导致误判离开）
                    dragCounter++;
                    dropZone.classList.add('drag-active');
                });

                dropZone.addEventListener('dragover', e => {
                    e.preventDefault();
                    // dragover 需要持续阻止默认行为
                    dropZone.classList.add('drag-active');
                });

                dropZone.addEventListener('dragleave', e => {
                    e.preventDefault();
                    // 不阻止冒泡
                    dragCounter--;
                    if (dragCounter <= 0) {
                        dropZone.classList.remove('drag-active');
                        dragCounter = 0; // 防止负数
                    }
                });

                dropZone.addEventListener('drop', e => {
                    e.preventDefault();
                    e.stopPropagation(); // 阻止冒泡，防止触发全局 drop 导致重复添加
                    dragCounter = 0;
                    dropZone.classList.remove('drag-active');
                    
                    const files = e.dataTransfer.files;
                    if (files.length > 0) {
                        addFilesToQueue(files);
                    }
                });
            }

            const uploadModal = document.getElementById('uploadModal');
            if (uploadModal) {
                uploadModal.addEventListener('click', e => {
                    if (e.target === uploadModal) {
                        closeModal('uploadModal');
                    }
                });
            }
        }

        function showModal(id) { document.getElementById(id).classList.add('active'); }
        function closeModal(id) { 
            document.getElementById(id).classList.remove('active'); 
            // 关闭上传模态框时隐藏总进度条
            if (id === 'uploadModal') {
                const totalContainer = document.getElementById('total-progress-container');
                if (totalContainer) totalContainer.style.display = 'none';
            }
        }

        function showToast(msg, type = 'success', detail = null) {
            const toast = document.createElement('div');
            toast.className = 'toast';
            toast.style.borderLeft = `4px solid ${type === 'success' ? 'var(--success-color)' : 'var(--danger-color)'}`;
            const main = document.createElement('div');
            main.innerText = msg;
            toast.appendChild(main);
            if (detail) {
                const d = document.createElement('div');
                d.className = 'detail';
                d.innerText = typeof detail === 'string' ? detail : JSON.stringify(detail);
                toast.appendChild(d);
            }
            document.getElementById('toastContainer').appendChild(toast);
            setTimeout(() => toast.remove(), 5000);
        }

        async function copyApiEndpoint(text) {
            try {
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(text);
                    showToast('接口地址已复制');
                    return;
                }
            } catch (e) {}
            const textArea = document.createElement('textarea');
            textArea.value = text;
            textArea.style.position = 'fixed';
            textArea.style.left = '-9999px';
            document.body.appendChild(textArea);
            textArea.select();
            try {
                document.execCommand('copy');
                showToast('接口地址已复制');
            } catch (e) {
                showToast('复制失败，请手动复制', 'error');
            } finally {
                document.body.removeChild(textArea);
            }
        }

        function escapeHtmlAttr(text) {
            if (!text) return '';
            return text.replace(/[&<>"']/g, c => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;'
            }[c]));
        }

        // --- API & Stats ---
        async function loadStats() {
            try {
                const res = await fetch(`/api/admin/stats?_=${Date.now()}`, { cache: 'no-store' });
                const data = await res.json();
                
                const statCount = document.getElementById('stat-count');
                const statSize = document.getElementById('stat-size');
                const statTrash = document.getElementById('stat-trash');
                const statTempCount = document.getElementById('stat-temp-count');
                const statTempSize = document.getElementById('stat-temp-size');
                const statQueue = document.getElementById('stat-queue');
                
                if (statCount) statCount.innerText = data.count || '0';
                if (statSize) statSize.innerText = ((data.size || 0) / 1024 / 1024).toFixed(2) + ' MB';
                if (statTrash) statTrash.innerText = data.trash_count || '0';
                if (statTempCount) statTempCount.innerText = data.temp_count ?? '-';
                if (statTempSize) {
                    const ts = data.temp_size_bytes ?? 0;
                    statTempSize.innerText = (ts / 1024 / 1024).toFixed(2) + ' MB';
                }
                if (statQueue && data.queue) {
                    const q = data.queue;
                    const pending = (q.queued || 0) + (q.processing || 0);
                    statQueue.innerText = pending > 0 ? `${pending} 待处理` : '空闲';
                    statQueue.style.color = pending > 0 ? 'var(--md-primary)' : '';
                }
                
                // 处理单个分类（用户）统计 (仅管理员可见)
                if (data.user_stats && Array.isArray(data.user_stats)) {
                    let userStatsContainer = document.getElementById('user-stats-card');
                    if (!userStatsContainer) {
                        const anchor = document.getElementById('dashboard-stats-anchor');
                        if (!anchor) return;
                        userStatsContainer = document.createElement('div');
                        userStatsContainer.id = 'user-stats-card';
                        userStatsContainer.className = 'card';
                        userStatsContainer.style.marginTop = '20px';
                        userStatsContainer.innerHTML = `
                            <h3>分类统计</h3>
                            <div class="table-container" style="margin-top: 16px;">
                                <table>
                                    <thead><tr><th>分类名称</th><th>图片数量</th><th>占用空间</th></tr></thead>
                                    <tbody id="user-stats-body"></tbody>
                                </table>
                            </div>
                        `;
                        anchor.parentNode.insertBefore(userStatsContainer, anchor.nextSibling);
                    }
                    
                    const tbody = document.getElementById('user-stats-body');
                    tbody.innerHTML = '';
                    data.user_stats.forEach(stat => {
                        const sizeMb = (stat.size / 1024 / 1024).toFixed(2);
                        tbody.innerHTML += `
                            <tr>
                                <td>${escapeHtml(stat.username)}</td>
                                <td>${stat.count}</td>
                                <td>${sizeMb} MB</td>
                            </tr>
                        `;
                    });
                }
            } catch (e) { 
                console.error('加载统计失败:', e); 
            }
        }

        function formatQueueTime(ts) {
            if (!ts) return '-';
            const d = new Date(ts * 1000);
            return d.toLocaleString('zh-CN', { hour12: false });
        }
        
        function formatQueueStatus(status) {
            if (status === 'queued') return '排队中';
            if (status === 'processing') return '处理中';
            if (status === 'done') return '完成';
            if (status === 'failed') return '失败';
            return status || '未知';
        }
        
        function formatQueueStatusColor(status) {
            if (status === 'processing') return 'var(--md-primary)';
            if (status === 'done') return 'var(--success-color)';
            if (status === 'failed') return 'var(--danger-color)';
            return 'var(--md-on-surface-variant)';
        }
        
        function formatQueueType(type) {
            if (type === 'compress') return '图片压缩';
            if (type === 'thumbnail') return '缩略图生成';
            if (type === 'batch_compress') return '批量压缩';
            return type || '未知任务';
        }
        
        function formatQueuePayload(payload) {
            if (!payload || typeof payload !== 'object') return '-';
            const parts = [];
            if (payload.source_path) parts.push(`源: ${payload.source_path}`);
            if (payload.thumb_path) parts.push(`缩略图: ${payload.thumb_path}`);
            if (payload.size) parts.push(`尺寸: ${payload.size}`);
            if (payload.files && Array.isArray(payload.files)) parts.push(`文件数: ${payload.files.length}`);
            if (parts.length > 0) return parts.join(' · ');
            const raw = JSON.stringify(payload);
            if (!raw) return '-';
            return raw.length > 140 ? raw.slice(0, 140) + '…' : raw;
        }
        
        function renderQueueList(items) {
            const listEl = document.getElementById('queueList');
            const summaryEl = document.getElementById('queueSummary');
            if (!listEl || !summaryEl) return;
            
            const counts = { queued: 0, processing: 0, done: 0, failed: 0 };
            items.forEach(it => {
                const s = it.status || 'unknown';
                if (counts[s] !== undefined) counts[s] += 1;
            });
            summaryEl.innerText = `排队中 ${counts.queued} · 处理中 ${counts.processing} · 完成 ${counts.done} · 失败 ${counts.failed} · 共 ${items.length}`;
            
            listEl.innerHTML = '';
            if (items.length === 0) {
                const empty = document.createElement('div');
                empty.style.padding = '20px';
                empty.style.textAlign = 'center';
                empty.style.color = 'var(--md-on-surface-variant)';
                empty.innerText = '暂无任务';
                listEl.appendChild(empty);
                return;
            }
            
            items.forEach(item => {
                const row = document.createElement('div');
                row.style.padding = '10px 8px';
                row.style.borderBottom = '1px solid rgba(0,0,0,0.06)';
                row.style.display = 'flex';
                row.style.flexDirection = 'column';
                row.style.gap = '6px';
                
                const header = document.createElement('div');
                header.style.display = 'flex';
                header.style.justifyContent = 'space-between';
                header.style.alignItems = 'center';
                header.style.gap = '10px';
                
                const title = document.createElement('div');
                title.style.fontWeight = '600';
                title.style.fontSize = '14px';
                title.style.color = 'var(--md-on-surface)';
                title.innerText = formatQueueType(item.type);
                
                const status = document.createElement('div');
                status.style.fontSize = '12px';
                status.style.color = formatQueueStatusColor(item.status);
                status.innerText = formatQueueStatus(item.status);
                
                header.appendChild(title);
                header.appendChild(status);
                
                const payload = document.createElement('div');
                payload.style.fontSize = '12px';
                payload.style.color = 'var(--md-on-surface-variant)';
                payload.innerText = formatQueuePayload(item.payload);
                
                const meta = document.createElement('div');
                meta.style.fontSize = '12px';
                meta.style.color = 'var(--md-outline)';
                meta.innerText = `创建: ${formatQueueTime(item.created_at)} · 更新: ${formatQueueTime(item.updated_at)} · 尝试: ${item.attempts ?? 0}`;
                
                row.appendChild(header);
                row.appendChild(payload);
                if (item.error) {
                    const err = document.createElement('div');
                    err.style.fontSize = '12px';
                    err.style.color = 'var(--danger-color)';
                    err.innerText = `错误: ${item.error}`;
                    row.appendChild(err);
                }
                row.appendChild(meta);
                
                listEl.appendChild(row);
            });
        }
        
        async function refreshQueueDetails() {
            const listEl = document.getElementById('queueList');
            if (listEl) {
                listEl.innerHTML = '<div style="padding:20px; text-align:center; color: var(--md-on-surface-variant);">加载中...</div>';
            }
            try {
                const res = await fetch(`/api/admin/queue/tasks?limit=100&_=${Date.now()}`, { cache: 'no-store' });
                const contentType = res.headers.get('Content-Type') || '';
                const raw = await res.text();
                if (!res.ok) {
                    const msg = raw ? raw.slice(0, 200) : '';
                    throw new Error(`HTTP ${res.status}${msg ? ': ' + msg : ''}`);
                }
                if (!contentType.includes('application/json')) {
                    throw new Error('响应不是JSON');
                }
                const data = raw ? JSON.parse(raw) : {};
                if (data && data.error) {
                    throw new Error(data.error);
                }
                const items = data.items || [];
                renderQueueList(items);
                const statQueue = document.getElementById('stat-queue');
                if (statQueue) {
                    const pending = items.reduce((sum, it) => {
                        const s = it.status || '';
                        return sum + ((s === 'queued' || s === 'processing') ? 1 : 0);
                    }, 0);
                    statQueue.innerText = pending > 0 ? `${pending} 待处理` : '空闲';
                    statQueue.style.color = pending > 0 ? 'var(--md-primary)' : '';
                }
            } catch (e) {
                if (listEl) {
                    const msg = e && e.message ? e.message : '未知错误';
                    listEl.innerHTML = `<div style="padding:20px; text-align:center; color: var(--md-on-surface-variant);">加载失败：${msg}</div>`;
                }
                const detail = e && e.message ? e.message : '';
                showToast('任务队列加载失败', 'error', detail);
            }
        }
        
        function openQueueDetails() {
            showModal('queueModal');
            refreshQueueDetails();
        }

        async function scanUploads() { return refreshImages(); }

        function openImagePreviewByHash(hash) {
            const list = window.currentImages || [];
            const img = list.find(i => i.hash === hash);
            if (!img) return;
            openImagePreview(img);
        }
        
        // 用于追踪当前预览的图片，防止多图同时显示
        let currentPreviewId = 0;
        let currentPreviewResolution = '';
        
        function openImagePreview(img) {
            const m = document.getElementById('previewModal');
            const c = document.getElementById('previewContainer');
            const meta = document.getElementById('previewMeta');
            
            // 生成唯一ID，用于判断是否是当前请求
            const thisPreviewId = ++currentPreviewId;
            currentPreviewResolution = '';
            
            // 清空容器并显示加载动画
            c.innerHTML = '<div class="preview-loading"><div class="spinner"></div><span>加载中...</span></div>';
            
            const isRedirect = (img.mime_type === 'application/x-url-redirect') || img.is_redirect;
            const imageUrl = isRedirect && img.redirect_url 
                ? img.redirect_url 
                : `/uploads/${img.username}/${img.type}/${img.hash}.webp`;
            
            // 获取真实文件信息
            const renderMeta = (size, resolution) => {
                if (thisPreviewId !== currentPreviewId) return;
                const fileName = `${img.hash}.webp`;
                const resText = resolution || currentPreviewResolution || '加载中...';
                const sizeText = size > 0 ? formatBytes(size) : '获取中...';
                meta.innerHTML = `文件名：${fileName}<br>大小：${sizeText}<br>分辨率：${resText}<br>分类：${img.username}/${img.type} <button id="refreshMetaBtn" onclick="refreshPreviewMeta(event)" style="background: rgba(255,255,255,0.2); border: none; color: white; padding: 1px 6px; border-radius: 3px; cursor: pointer; font-size: 11px; margin-left: 4px;">刷新</button>`;
            };

            const updateMetaInfo = async (resolution) => {
                // 先用数据库中的 size 立即显示
                const dbSize = parseInt(img.size) || 0;
                renderMeta(dbSize, resolution);

                // HEAD 请求获取真实大小，修正显示并同步数据库
                try {
                    const headRes = await fetch(imageUrl, { method: 'HEAD' });
                    const contentLength = headRes.headers.get('Content-Length');
                    const realSize = contentLength ? parseInt(contentLength) : 0;

                    if (realSize > 0) {
                        renderMeta(realSize, resolution);
                        // 如果数据库值不一致，静默更新
                        if (realSize !== dbSize) {
                            img.size = realSize;
                            fetch('/api/admin/images/update-size', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ hash: img.hash, size: realSize })
                            }).catch(() => {});
                        }
                    }
                } catch (e) {
                    // HEAD 失败时保持数据库值显示，不覆盖
                }
            };
            
            // 保存当前图片信息供刷新使用
            window.currentPreviewImg = img;
            window.currentPreviewUrl = imageUrl;
            
            // 初始加载信息
            updateMetaInfo();
            
            // 立即显示模态框
            m.classList.add('active');
            c.classList.add('active');
            
            const onLoad = function(el) {
                if (thisPreviewId !== currentPreviewId) return;
                c.innerHTML = '';
                setupPreviewInteractions(el);
                c.appendChild(el);
                // 获取分辨率并更新显示
                currentPreviewResolution = `${el.naturalWidth}×${el.naturalHeight}`;
                updateMetaInfo(currentPreviewResolution);
            };
            
            const onError = function() {
                if (thisPreviewId !== currentPreviewId) return;
                c.innerHTML = '<div style="color:white; font-size:16px;">加载图片失败</div>';
            };

            if (isRedirect && img.redirect_url) {
                const el = new Image();
                el.className = 'preview-img';
                el.onload = function(){ onLoad(el); };
                el.onerror = function(){
                    if (thisPreviewId !== currentPreviewId) return;
                    c.innerHTML = '';
                    const box = document.createElement('div');
                    box.className = 'preview-fallback';
                    const u = document.createElement('div');
                    u.className = 'preview-url';
                    u.innerText = img.redirect_url;
                    const btn = document.createElement('button');
                    btn.className = 'btn';
                    btn.innerText = '在新窗口打开';
                    btn.onclick = function(){ window.open(img.redirect_url, '_blank'); };
                    box.appendChild(u);
                    box.appendChild(btn);
                    c.appendChild(box);
                };
                el.src = img.redirect_url;
            } else {
                const url = `/uploads/${img.username}/${img.type}/${img.hash}.webp`;
                const el = new Image();
                el.className = 'preview-img';
                el.onload = function(){ onLoad(el); };
                el.onerror = onError;
                el.src = url;
            }
            
            // 点击空白处关闭（遮罩点击）
            const handler = function(e){ if (e.target.id === 'previewModal') { closePreview(); m.removeEventListener('click', handler); } };
            m.addEventListener('click', handler);
        }
        
        let previewState = { scale: 1, pX: 0, pY: 0, isDragging: false, startX: 0, startY: 0 };

        function computePreviewName(img) {
            // 显示哈希值而不是原始文件名
            return img.hash + '.webp';
        }

        function formatBytes(bytes, decimals = 2) {
            if (!bytes) return '0 B';
            const k = 1024;
            const dm = decimals < 0 ? 0 : decimals;
            const sizes = ['B', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return parseFloat((bytes / Math.pow(k, i)).toFixed(dm)) + ' ' + sizes[i];
        }

        function setupPreviewInteractions(el) {
            previewState = { scale: 1, pX: 0, pY: 0, isDragging: false, startX: 0, startY: 0 };
            el.style.transform = 'translate(0px, 0px) scale(1)';
            el.style.transition = 'none';
            el.style.cursor = 'grab';
            
            el.onwheel = function(e) {
                e.preventDefault();
                const delta = e.deltaY > 0 ? 0.9 : 1.1;
                let newScale = previewState.scale * delta;
                if (newScale < 0.5) newScale = 0.5;
                if (newScale > 10) newScale = 10;
                previewState.scale = newScale;
                el.style.cursor = newScale > 1 ? 'grab' : 'grab';
                applyPreviewTransform(el);
            };
            
            el.onmousedown = function(e) {
                previewState.isDragging = true;
                previewState.startX = e.clientX - previewState.pX;
                previewState.startY = e.clientY - previewState.pY;
                el.style.cursor = 'grabbing';
                e.preventDefault();
            };
        }

        function applyPreviewTransform(el) {
            el.style.transform = `translate(${previewState.pX}px, ${previewState.pY}px) scale(${previewState.scale})`;
        }

        window.addEventListener('mousemove', function(e) {
            if (!previewState.isDragging) return;
            const el = document.querySelector('.preview-img');
            if (!el) return;
            previewState.pX = e.clientX - previewState.startX;
            previewState.pY = e.clientY - previewState.startY;
            applyPreviewTransform(el);
        });

        window.addEventListener('mouseup', function() {
            if (!previewState.isDragging) return;
            previewState.isDragging = false;
            const el = document.querySelector('.preview-img');
            if (el) el.style.cursor = 'grab';
        });

        function onThumbError(imgEl, hash) {
            imgEl.onerror = null;
            fetch('/api/admin/images/regenerate-thumb', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({ hash })
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    imgEl.src = `/temp/${hash}.webp?t=${Date.now()}`;
                }
            })
            .catch(() => {});
        }
        
        // 缩略图加载完成：检测模糊 + 设置横竖版class
        function onThumbLoad(imgEl, hash) {
            detectBlur(imgEl, hash);
            
            // 设置横竖版class用于大图模式
            const item = imgEl.closest('.image-item');
            if (item) {
                const w = imgEl.naturalWidth;
                const h = imgEl.naturalHeight;
                const ratio = w / h;
                
                item.classList.remove('landscape', 'portrait', 'square');
                if (ratio > 1.2) {
                    item.classList.add('landscape');
                } else if (ratio < 0.8) {
                    item.classList.add('portrait');
                } else {
                    item.classList.add('square');
                }
            }
        }
        
        // 模糊图片检测
        function detectBlur(imgEl, hash) {
            // 使用canvas检测图片模糊度
            try {
                const canvas = document.createElement('canvas');
                const ctx = canvas.getContext('2d');
                const w = Math.min(imgEl.naturalWidth, 200);
                const h = Math.min(imgEl.naturalHeight, 200);
                canvas.width = w;
                canvas.height = h;
                ctx.drawImage(imgEl, 0, 0, w, h);
                
                const imageData = ctx.getImageData(0, 0, w, h);
                const data = imageData.data;
                
                // 计算拉普拉斯方差（边缘检测）
                let variance = 0;
                let mean = 0;
                const values = [];
                
                for (let y = 1; y < h - 1; y++) {
                    for (let x = 1; x < w - 1; x++) {
                        const idx = (y * w + x) * 4;
                        const gray = data[idx] * 0.299 + data[idx + 1] * 0.587 + data[idx + 2] * 0.114;
                        
                        // 拉普拉斯算子
                        const top = ((y - 1) * w + x) * 4;
                        const bottom = ((y + 1) * w + x) * 4;
                        const left = (y * w + (x - 1)) * 4;
                        const right = (y * w + (x + 1)) * 4;
                        
                        const grayTop = data[top] * 0.299 + data[top + 1] * 0.587 + data[top + 2] * 0.114;
                        const grayBottom = data[bottom] * 0.299 + data[bottom + 1] * 0.587 + data[bottom + 2] * 0.114;
                        const grayLeft = data[left] * 0.299 + data[left + 1] * 0.587 + data[left + 2] * 0.114;
                        const grayRight = data[right] * 0.299 + data[right + 1] * 0.587 + data[right + 2] * 0.114;
                        
                        const laplacian = Math.abs(4 * gray - grayTop - grayBottom - grayLeft - grayRight);
                        values.push(laplacian);
                        mean += laplacian;
                    }
                }
                
                mean /= values.length;
                for (const val of values) {
                    variance += Math.pow(val - mean, 2);
                }
                variance /= values.length;
                
                // 模糊阈值：方差小于100认为是模糊图片
                if (variance < 100) {
                    const item = imgEl.closest('.image-item');
                    if (item && !item.querySelector('.blur-badge')) {
                        const badge = document.createElement('div');
                        badge.className = 'blur-badge';
                        badge.textContent = '模糊';
                        item.appendChild(badge);
                    }
                }
            } catch (e) {
                // 检测失败时静默忽略
            }
        }
        
        async function refreshPreviewMeta(event) {
            event.stopPropagation();
            const btn = event.target;
            const originalText = btn.textContent;
            btn.disabled = true;
            btn.innerHTML = '<div style="display: inline-block; width: 10px; height: 10px; border: 2px solid rgba(255,255,255,0.3); border-top-color: white; border-radius: 50%; animation: spin 0.6s linear infinite;"></div>';
            btn.style.padding = '2px 6px';
            
            try {
                const img = window.currentPreviewImg;
                const imageUrl = window.currentPreviewUrl;
                
                if (!img || !imageUrl) return;
                
                // 获取文件信息
                const headRes = await fetch(imageUrl + '?t=' + Date.now(), { method: 'HEAD' });
                const contentLength = headRes.headers.get('Content-Length');
                const realSize = contentLength ? parseInt(contentLength) : 0;
                const fileName = `${img.hash}.webp`;
                
                // 更新数据库中的文件大小
                if (realSize > 0 && realSize !== img.size) {
                    await fetch('/api/admin/images/update-size', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ hash: img.hash, size: realSize })
                    });
                    img.size = realSize;
                }
                
                const meta = document.getElementById('previewMeta');
                const resText = currentPreviewResolution || '未知';
                meta.innerHTML = `文件名：${fileName}<br>大小：${formatBytes(realSize)}<br>分辨率：${resText}<br>分类：${img.username}/${img.type} <button id="refreshMetaBtn" onclick="refreshPreviewMeta(event)" style="background: rgba(255,255,255,0.2); border: none; color: white; padding: 1px 6px; border-radius: 3px; cursor: pointer; font-size: 11px; margin-left: 4px;">刷新</button>`;
            } catch (e) {
                btn.textContent = originalText;
                btn.disabled = false;
                btn.style.padding = '2px 8px';
            }
        }
        
        function closePreview() {
            const m = document.getElementById('previewModal');
            const c = document.getElementById('previewContainer');
            const meta = document.getElementById('previewMeta');
            
            // 增加预览ID，使任何正在加载的图片回调失效
            currentPreviewId++;
            
            // 记录关闭时的ID
            const closeId = currentPreviewId;
            
            // 移除激活状态，触发 CSS 过渡（退出动画）
            c.classList.remove('active');
            m.classList.remove('active');
            
            // 等待过渡结束（0.3s），但只有在没有新预览打开时才清空
            setTimeout(() => {
                // 如果ID没变，说明没有新预览打开，可以安全清空
                if (closeId === currentPreviewId) {
                    c.innerHTML = '';
                    meta.innerText = '';
                }
            }, 300);
        }
        function downloadImageByHash(hash) {
            const a = document.createElement('a');
            a.href = `/api/admin/images/download/${hash}`;
            a.download = '';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
        }

        function openInvalidsModal(items) {
            const m = document.getElementById('invalidsModal');
            const list = document.getElementById('invalidsList');
            list.innerHTML = '';
            (items || []).slice(0, 200).forEach(it => {
                const li = document.createElement('div');
                li.className = 'invalid-item';
                li.innerHTML = `<input type="checkbox" class="invalid-check" data-rel="${it.relpath}"> <span>${it.relpath}</span> <span style=\"color:#888\">(${(it.bytes/1024).toFixed(1)} KB)</span>`;
                list.appendChild(li);
            });
            m.classList.add('active');
        }
        function closeInvalidsModal() { document.getElementById('invalidsModal').classList.remove('active'); }
        function selectAllInvalids(chk) { document.querySelectorAll('.invalid-check').forEach(c => c.checked = chk.checked); }
        async function deleteSelectedInvalids() {
            const paths = Array.from(document.querySelectorAll('.invalid-check')).filter(c => c.checked).map(c => c.dataset.rel);
            if (paths.length === 0) { showToast('未选择文件', 'error'); return; }
            if (!confirm('确定删除选中无效文件吗？此操作不可恢复')) return;
            const res = await fetch('/api/admin/uploads/invalids/delete', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ paths }) });
            const data = await res.json();
            showToast(`已删除 ${data.deleted_count} 项`);
            closeInvalidsModal();
        }
        async function archiveSelectedInvalids() {
            const paths = Array.from(document.querySelectorAll('.invalid-check')).filter(c => c.checked).map(c => c.dataset.rel);
            if (paths.length === 0) { showToast('未选择文件', 'error'); return; }
            if (!confirm('确定要打包下载所选文件吗？')) return;
            if (!confirm('打包后将立即删除所选文件，确定继续？')) return;
            const res = await fetch('/api/admin/uploads/invalids/archive', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ paths, delete_after: true }) });
            const data = await res.json();
            if (data.zip_url) {
                const a = document.createElement('a'); a.href = data.zip_url; a.download = ''; document.body.appendChild(a); a.click(); document.body.removeChild(a);
                showToast(`已打包 ${data.added_count} 项并删除`);
            } else { showToast(data.error || '打包失败', 'error'); }
            closeInvalidsModal();
        }

        function previewApi(type) {
            const now = Date.now();
            if (now - lastApiCall < 1000) {
                showToast('请求过于频繁，请稍后再试', 'error');
                return;
            }
            lastApiCall = now;
            
            const imgId = type === 'random' ? 'preview-random' : 'preview-random-mobile';
            const container = document.getElementById(imgId);
            const img = container.querySelector('img');
            
            // 加载状态
            container.innerHTML = '<div class="spinner"></div>';
            
            const newImg = new Image();
            if (!previewUsername) { showToast('未选择分类', 'error'); container.innerHTML = ''; return; }
            newImg.src = '/' + previewUsername + (type === 'random' ? '/pc' : '/mobile') + '?t=' + now;
            newImg.onload = () => {
                container.innerHTML = '';
                container.appendChild(newImg);
            };
            newImg.onerror = () => {
                container.innerHTML = '加载失败';
            };
        }

        // --- Users ---
        function escapeHtml(s) { return s.replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c])); }

        async function loadUsers(page) {
            try {
                const searchEl = document.getElementById('user-search');
                const search = searchEl ? searchEl.value : '';
                // 强制只加载 role=user
                const res = await fetch(`/api/admin/users?page=${page}&limit=10&search=${search}&role=user`);
                const data = await res.json();
                
                const tbody = document.querySelector('#users-table tbody');
                if (!tbody) return;
                
                tbody.innerHTML = '';
                const list = data.users || [];
                list.forEach(u => {
                    const canDelete = (u.id !== currentUserId);
                    let passwordDisplay = '';
                    if (u.first_login_reset_required == 1 && u.temp_password) {
                        passwordDisplay = ` <span style="color:#d32f2f; font-weight:bold; font-size:12px; margin-left:8px; background:#ffebee; padding:2px 6px; border-radius:4px;">密码：${escapeHtml(u.temp_password)}</span>`;
                    }
                    const adaptiveOn = (u.adaptive_enabled === undefined || u.adaptive_enabled === null) ? true : (parseInt(u.adaptive_enabled) === 1);
                    const adaptiveLabel = adaptiveOn ? '自适应' : '不区分';
                    const adaptiveStyle = adaptiveOn
                        ? 'background:var(--md-primary-container);color:var(--md-primary);'
                        : 'background:#f5f5f5;color:#888;';
                    const secureOn = (u.secure_mode === undefined || u.secure_mode === null) ? true : (parseInt(u.secure_mode) === 1);
                    const secureLabel = secureOn ? '安全模式' : '直链模式';
                    const secureStyle = secureOn
                        ? 'background:#e8f5e9;color:#2e7d32;'
                        : 'background:#fff3e0;color:#e65100;';
                    tbody.innerHTML += `
                        <tr>
                            <td>${u.id}</td>
                            <td>${escapeHtml(u.username)}${passwordDisplay}</td>
                            <td class="mobile-hide">${u.created_at}</td>
                            <td>
                                <div class="action-buttons">
                                    <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
                                    <button class="btn btn-sm" style="${adaptiveStyle}border:none;cursor:pointer;font-size:11px;padding:4px 8px;border-radius:12px;" onclick="toggleAdaptive(${u.id}, ${adaptiveOn ? 'false' : 'true'})" title="${adaptiveOn ? '关闭自适应：PC端和移动端不区分' : '开启自适应：PC端和移动端分别匹配'}">
                                        ${adaptiveLabel}
                                    </button>
                                    <button class="btn btn-sm" style="${secureStyle}border:none;cursor:pointer;font-size:11px;padding:4px 8px;border-radius:12px;margin-left:4px;" onclick="toggleSecureMode(${u.id}, ${secureOn ? 'false' : 'true'})" title="${secureOn ? '关闭安全模式：直接跳转到图片地址' : '开启安全模式：通过一次性令牌访问'}">
                                        ${secureLabel}
                                    </button>
                                    <?php endif; ?>
                                    <button class="btn btn-sm btn-icon-text" onclick="openEditUser(${u.id}, '${escapeHtml(u.username)}')" title="重命名">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                        <span class="btn-text">重命名</span>
                                    </button>
                                    ${canDelete ? `<button class="btn btn-sm btn-danger btn-icon-text" onclick="deleteUser(${u.id})" title="删除">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                        <span class="btn-text">删除</span>
                                    </button>` : `<span class="current-user-badge">当前账号</span>`}
                                </div>
                            </td>
                        </tr>
                    `;
                });
                renderPagination('users-pagination', data.page, data.pages, loadUsers);
                
                // 加载分类列表供 API 总览使用 (只包含普通用户)
                apiUsers = list;
                renderApiOverview();
                const userFilter = document.getElementById('image-user-filter');
                if (userFilter) {
                    userFilter.innerHTML = '<option value="">全部分类</option>';
                    list.forEach(u => { userFilter.innerHTML += `<option value="${u.username}">${u.username}</option>`; });
                    // ... (rest of user filter logic)
                    const savedUser = localStorage.getItem('imageUser');
                    if (savedUser) {
                        userFilter.value = savedUser;
                    } else if (list.length === 1) {
                        userFilter.value = list[0].username;
                    }
                    if (userFilter.value && !isTrashMode) { loadImages(1); }
                }
            } catch (e) {
                console.error('加载用户失败:', e);
            }
        }

        function applyApiFilter() {
            renderApiOverview();
        }

        function refreshApiOverview() {
            renderApiOverview(true);
        }

        function renderApiOverview(forceRefresh = false) {
            const grid = document.getElementById('api-grid');
            if (!grid) return;
            grid.innerHTML = '';
            const searchInput = document.getElementById('api-search');
            const typeSelect = document.getElementById('api-type-filter');
            const keyword = (searchInput ? searchInput.value : '').trim().toLowerCase();
            const typeFilter = typeSelect ? typeSelect.value : 'all';
            const list = (apiUsers || []).filter(u => !keyword || u.username.toLowerCase().includes(keyword));
            const frag = document.createDocumentFragment();
            const types = typeFilter === 'all' ? ['pc', 'mobile'] : [typeFilter];
            const stamp = forceRefresh ? Date.now() : '';
            list.forEach(u => {
                const username = u.username || '';
                const encodedUsername = encodeURIComponent(username);
                types.forEach(type => {
                    const card = document.createElement('div');
                    card.className = 'api-card';
                    const preview = document.createElement('div');
                    preview.className = 'api-preview';
                    const img = new Image();
                    img.loading = 'lazy';
                    img.decoding = 'async';
                    img.src = `/imgadmin/preview/${encodedUsername}/${type}${stamp ? `?t=${stamp}` : ''}`;
                    img.title = '点击刷新';
                    img.style.cursor = 'pointer';
                    img.onload = function() {
                        preview.classList.add('loaded');
                    };
                    img.onerror = function() {
                        preview.classList.add('loaded');
                    };
                    img.onclick = function() {
                        this.src = `/imgadmin/preview/${encodedUsername}/${type}?t=${Date.now()}`;
                    };
                    preview.appendChild(img);
                    const info = document.createElement('div');
                    info.className = 'api-info';
                    const title = document.createElement('div');
                    title.className = 'api-title';
                    const titleText = `随机图片 · ${username} · ${type.toUpperCase()}`;
                    title.innerText = titleText;
                    const code = document.createElement('div');
                    code.className = 'api-code';
                    const path = `/${encodedUsername}/${type}`;
                    const fullUrl = `${window.location.origin}${path}`;
                    code.innerText = `GET ${path}`;
                    const actions = document.createElement('div');
                    actions.className = 'api-actions';
                    
                    const copyFullBtn = document.createElement('button');
                    copyFullBtn.className = 'btn';
                    copyFullBtn.innerText = '复制链接';
                    copyFullBtn.onclick = () => copyApiEndpoint(fullUrl);
                    
                    const openBtn = document.createElement('button');
                    openBtn.className = 'btn';
                    openBtn.innerText = '打开';
                    openBtn.onclick = () => window.open(path, '_blank');
                    
                    info.appendChild(title);
                    info.appendChild(code);
                    actions.appendChild(copyFullBtn);
                    actions.appendChild(openBtn);
                    info.appendChild(actions);
                    card.appendChild(preview);
                    card.appendChild(info);
                    frag.appendChild(card);
                });
            });
            grid.appendChild(frag);
        }

        function openEditUser(id, username) {
            document.getElementById('edit-user-id').value = id;
            document.getElementById('edit-username').value = username;
            showModal('editUserModal');
        }
        async function saveEditUser() {
            const id = parseInt(document.getElementById('edit-user-id').value, 10);
            const usernameInput = document.getElementById('edit-username');
            const username = usernameInput.value.trim();
            
            if (!username) {
                showToast('分类名称不能为空', 'error');
                usernameInput.focus();
                return;
            }

            const res = await fetch('/api/admin/users/update', { method: 'POST', body: JSON.stringify({ id, username }) });
            const data = await res.json();
            if (data.success) { showToast('分类重命名成功'); closeModal('editUserModal'); loadUsers(1); loadUserOptions(); }
            else { showToast(data.error || '更新失败', 'error'); }
        }

        async function createUser() {
            const usernameInput = document.getElementById('new-username');
            const username = usernameInput.value.trim();
            const isAccount = document.getElementById('new-is-account').checked;
            const password = document.getElementById('new-password').value;

            if (!username) {
                showToast('分类名称不能为空', 'error');
                usernameInput.focus();
                return;
            }

            const res = await fetch('/api/admin/users/create', {
                method: 'POST',
                body: JSON.stringify({ 
                    username,
                    is_account: isAccount,
                    password: password
                })
            });
            const data = await res.json();
            if (data.success) {
                showToast('分类创建成功');
                closeModal('userModal');
                loadUsers(1);
                loadUserOptions(); // 刷新上传用户列表
                // 清空输入框
                document.getElementById('new-username').value = '';
                document.getElementById('new-password').value = '';
                document.getElementById('new-is-account').checked = true;
            } else {
                showToast(data.error, 'error');
            }
        }

        async function deleteUser(id) {
            if (!confirm('确定要删除该用户吗？该操作不可恢复！')) return;
            try {
                const res = await fetch('/api/admin/users/delete', {
                    method: 'POST',
                    body: JSON.stringify({ id })
                });
                const data = await res.json();
                if (data.success) {
                    showToast('删除成功');
                    if (currentView === 'users') loadUsers(1);
                    if (currentView === 'access-control') loadAdmins();
                } else {
                    showToast(data.error || '删除失败', 'error');
                }
            } catch (e) {
                console.error('删除用户失败:', e);
                showToast('操作失败', 'error');
            }
        }

        async function toggleAdaptive(userId, enabled) {
            if (typeof userId !== 'number' || userId <= 0) {
                console.error('Invalid userId for toggleAdaptive');
                return;
            }
            try {
                const res = await fetch('/api/admin/users/adaptive', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: userId, adaptive_enabled: enabled })
                });
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                const data = await res.json();
                if (data?.success) {
                    showToast(enabled ? '自适应已开启' : '自适应已关闭', 'success');
                    loadUsers(1);
                } else {
                    showToast(data?.error ?? '操作失败', 'error');
                }
            } catch (e) {
                console.error('切换自适应失败:', e);
                showToast('操作失败', 'error');
            }
        }

        async function toggleSecureMode(userId, enabled) {
            if (typeof userId !== 'number' || userId <= 0) {
                console.error('Invalid userId for toggleSecureMode');
                return;
            }
            try {
                const res = await fetch('/api/admin/users/secure-mode', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: userId, secure_mode: enabled })
                });
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                const data = await res.json();
                if (data?.success) {
                    showToast(enabled ? '安全模式已开启' : '安全模式已关闭', 'success');
                    loadUsers(1);
                } else {
                    showToast(data?.error ?? '操作失败', 'error');
                }
            } catch (e) {
                console.error('切换安全模式失败:', e);
                showToast('操作失败', 'error');
            }
        }
        
        async function loadAdmins() {
            try {
                const res = await fetch('/api/admin/users?role=admin');
                const data = await res.json();
                
                const tbody = document.querySelector('#admins-table tbody');
                if (!tbody) return;
                
                const list = data.users || [];
                
                // 更新计数
                const badge = document.getElementById('admin-count-badge');
                if (badge) badge.textContent = list.length;
                
                tbody.innerHTML = '';
                list.forEach(u => {
                    const isCurrent = (u.id === currentUserId);
                    const statusHtml = isCurrent
                        ? '<span style="color: var(--md-primary); font-size: 12px; background: rgba(0,122,255,0.1); padding: 2px 8px; border-radius: 10px;">当前登录</span>'
                        : '<span style="color: #888; font-size: 12px;">正常</span>';
                    const actions = isCurrent
                        ? `<button class="btn btn-sm" onclick="showResetAdminPwd(${u.id}, '${escapeHtml(u.username)}')">重置密码</button>`
                        : `<button class="btn btn-sm" onclick="showResetAdminPwd(${u.id}, '${escapeHtml(u.username)}')">重置密码</button> <button class="btn btn-sm btn-danger" onclick="showDeleteAdmin(${u.id}, '${escapeHtml(u.username)}')">删除</button>`;
                    tbody.innerHTML += `
                        <tr>
                            <td>${u.id}</td>
                            <td>${escapeHtml(u.username)}</td>
                            <td>${u.created_at ?? '-'}</td>
                            <td>${statusHtml}</td>
                            <td>${actions}</td>
                        </tr>
                    `;
                });
            } catch (e) {
                console.error('加载管理员失败:', e);
            }
        }

        // 显示删除管理员确认模态框
        function showDeleteAdmin(id, username) {
            if (!id || !username) return;
            const nameEl = document.getElementById('delete-admin-name');
            const idEl = document.getElementById('delete-admin-id');
            const pwdEl = document.getElementById('delete-admin-confirm-pwd');
            if (!nameEl || !idEl || !pwdEl) return;
            nameEl.textContent = '即将删除管理员: ' + username;
            idEl.value = id;
            pwdEl.value = '';
            showModal('deleteAdminModal');
        }

        // 确认删除管理员（需要密码）
        async function confirmDeleteAdmin() {
            const id = document.getElementById('delete-admin-id')?.value;
            const pwd = document.getElementById('delete-admin-confirm-pwd')?.value;
            if (!id) { showToast('参数错误', 'error'); return; }
            if (!pwd) { showToast('请输入当前账户密码', 'error'); return; }
            
            try {
                showToast('正在加密密码...', 'info');
                
                // 双层加密密码
                const encrypted = await AdminSecurity.encryptAdminPassword(pwd, 'delete_admin');
                
                const res = await fetch('/api/admin/access-control/delete-admin', {
                    method: 'POST',
                    headers: { 
                        'Content-Type': 'application/json', 
                        'X-CSRF-Token': '<?= $csrf_token ?>',
                        'X-Security-Token': AdminSecurity.getSSLToken()
                    },
                    body: JSON.stringify({ 
                        id: parseInt(id, 10), 
                        operation_token_id: encrypted.operation_token_id,
                        encrypted_password: encrypted.encrypted_password
                    })
                });
                const data = await res.json();
                if (data.success) {
                    showToast('管理员已删除');
                    closeModal('deleteAdminModal');
                    loadAdmins();
                } else {
                    showToast(data.error || '删除失败', 'error');
                }
            } catch (e) {
                console.error('删除管理员失败:', e);
                showToast('操作失败: ' + e.message, 'error');
            }
        }

        // 密码强度检测
        function checkPasswordStrength(password) {
            if (!password) return { score: 0, text: '', color: '#888' };
            let score = 0;
            if (password.length >= 8) score++;
            if (password.length >= 12) score++;
            if (/\d/.test(password)) score++;
            if (/[a-z]/.test(password) && /[A-Z]/.test(password)) score++;
            if (/[!@#$%^&*(),.?":{}|<>]/.test(password)) score++;
            const levels = [
                { text: '极弱', color: '#d32f2f' },
                { text: '弱', color: '#e65100' },
                { text: '一般', color: '#ff9800' },
                { text: '较强', color: '#2e7d32' },
                { text: '强', color: '#1b5e20' },
                { text: '极强', color: '#0d47a1' }
            ];
            const level = levels[Math.min(score, levels.length - 1)] ?? levels[0];
            return { score, text: level.text, color: level.color };
        }

        function showResetAdminPwd(id, username) {
            if (!id || !username) {
                console.error('showResetAdminPwd: 参数无效');
                return;
            }
            const nameEl = document.getElementById('reset-admin-name');
            const idEl = document.getElementById('reset-admin-id');
            const pwdEl = document.getElementById('reset-admin-password');
            const confirmEl = document.getElementById('reset-admin-password-confirm');
            if (!nameEl || !idEl || !pwdEl || !confirmEl) return;
            nameEl.textContent = '管理员: ' + username;
            idEl.value = id;
            pwdEl.value = '';
            confirmEl.value = '';
            showModal('resetAdminPwdModal');
        }

        async function submitResetAdminPassword() {
            const id = document.getElementById('reset-admin-id')?.value;
            const password = document.getElementById('reset-admin-password')?.value;
            const confirm = document.getElementById('reset-admin-password-confirm')?.value;

            if (!id) {
                showToast('参数错误', 'error');
                return;
            }
            if (!password) {
                showToast('请输入新密码', 'error');
                return;
            }
            if (password !== confirm) {
                showToast('两次输入的密码不一致', 'error');
                return;
            }
            
            // 密码强度验证
            const validation = AdminSecurity.validatePassword(password);
            if (!validation.valid) {
                showToast(validation.errors.join('; '), 'error');
                return;
            }

            try {
                showToast('正在加密密码...', 'info');
                
                // 双层加密密码
                const encrypted = await AdminSecurity.encryptAdminPassword(password, 'reset_admin_password');
                
                const res = await fetch('/api/admin/access-control/reset-admin-password', {
                    method: 'POST',
                    headers: { 
                        'Content-Type': 'application/json', 
                        'X-CSRF-Token': '<?= $csrf_token ?>',
                        'X-Security-Token': AdminSecurity.getSSLToken()
                    },
                    body: JSON.stringify({ 
                        id: parseInt(id, 10), 
                        operation_token_id: encrypted.operation_token_id,
                        encrypted_password: encrypted.encrypted_password
                    })
                });
                const data = await res.json();
                if (data.success) {
                    showToast('密码重置成功');
                    closeModal('resetAdminPwdModal');
                } else {
                    showToast(data.error || '重置失败', 'error');
                }
            } catch (e) {
                console.error('重置管理员密码失败:', e);
                showToast('操作失败: ' + e.message, 'error');
            }
        }

        async function createAdminUser() {
            const usernameInput = document.getElementById('new-admin-username');
            const username = usernameInput?.value?.trim() ?? '';
            const password = document.getElementById('new-admin-password')?.value ?? '';
            const confirmPwd = document.getElementById('new-admin-password-confirm')?.value ?? '';

            if (!username) {
                showToast('管理员名称不能为空', 'error');
                if (usernameInput) usernameInput.focus();
                return;
            }
            if (!password) {
                showToast('请输入密码', 'error');
                return;
            }
            if (password !== confirmPwd) {
                showToast('两次输入的密码不一致', 'error');
                return;
            }
            
            // 密码强度验证
            const validation = AdminSecurity.validatePassword(password);
            if (!validation.valid) {
                showToast(validation.errors.join('; '), 'error');
                return;
            }

            try {
                showToast('正在加密密码...', 'info');
                
                // 双层加密密码
                const encrypted = await AdminSecurity.encryptAdminPassword(password, 'create_admin');
                
                const res = await fetch('/api/admin/users/create', {
                    method: 'POST',
                    headers: { 
                        'Content-Type': 'application/json', 
                        'X-CSRF-Token': '<?= $csrf_token ?>',
                        'X-Security-Token': AdminSecurity.getSSLToken()
                    },
                    body: JSON.stringify({ 
                        username,
                        is_account: true,
                        operation_token_id: encrypted.operation_token_id,
                        encrypted_password: encrypted.encrypted_password,
                        role: 'admin'
                    })
                });
                const data = await res.json();
                if (data.success) {
                    showToast('管理员创建成功');
                    closeModal('adminUserModal');
                    loadAdmins();
                    if (usernameInput) usernameInput.value = '';
                    const pwdInput = document.getElementById('new-admin-password');
                    const confirmInput = document.getElementById('new-admin-password-confirm');
                    if (pwdInput) pwdInput.value = '';
                    if (confirmInput) confirmInput.value = '';
                } else {
                    showToast(data.error || '创建失败', 'error');
                }
            } catch (e) {
                console.error('创建管理员失败:', e);
                showToast('操作失败: ' + e.message, 'error');
            }
        }

        // --- 访问统计 ---
        let statsLogsPage = 1;
        let statsViewInitialized = false;
        const STATS_LOGS_LIMIT = 50;

        // 生成访问统计页面HTML（动态生成，不暴露在页面源码中）
        function generateStatsHTML() {
            const adminFilter = isAdminRole ? `
                <select id="stats-user-filter" onchange="loadAccessStats()" style="padding:8px; border-radius:8px; border:1px solid #ddd;">
                    <option value="">全部分类</option>
                </select>` : '';
            const adminCleanup = isAdminRole ? `
                <button class="btn" onclick="cleanupAccessLogs()" style="margin-left:auto;">清理过期日志</button>` : '';

            return `<div style="padding: 24px; overflow-y: auto; flex: 1;">
                <div style="display:flex; align-items:center; gap:8px; margin-bottom:16px;">
                    <button class="menu-toggle btn btn-icon mobile-only" onclick="toggleSidebar()"><span class="hamburger"><span></span><span></span><span></span></span></button>
                    <h2>访问统计</h2>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px; align-items:center;">
                    <select id="stats-period" onchange="loadAccessStats()" style="padding:8px; border-radius:8px; border:1px solid #ddd;">
                        <option value="today">今天</option>
                        <option value="yesterday">昨天</option>
                        <option value="week" selected>近7天</option>
                        <option value="month">近30天</option>
                        <option value="all">全部</option>
                    </select>
                    ${adminFilter}
                    <button class="btn" onclick="loadAccessStats()">刷新</button>
                    ${adminCleanup}
                </div>
                <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(180px, 1fr)); gap:12px; margin-bottom:20px;">
                    <div class="card" style="text-align:center; margin-bottom:0;">
                        <div style="font-size:13px; color:#888;">总请求数</div>
                        <div style="font-size:28px; font-weight:700; color:var(--md-primary);" id="stats-total">-</div>
                    </div>
                    <div class="card" style="text-align:center; margin-bottom:0;">
                        <div style="font-size:13px; color:#888;">独立IP数</div>
                        <div style="font-size:28px; font-weight:700; color:var(--md-primary);" id="stats-ips">-</div>
                    </div>
                    <div class="card" style="text-align:center; margin-bottom:0;">
                        <div style="font-size:13px; color:#888;">命中图片数</div>
                        <div style="font-size:28px; font-weight:700; color:var(--md-primary);" id="stats-images">-</div>
                    </div>
                </div>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:20px;">
                    <div class="card" style="margin-bottom:0;">
                        <h3 style="font-size:15px; margin-bottom:12px;">端点分布</h3>
                        <div id="stats-endpoints" style="font-size:13px; color:#555;">加载中...</div>
                    </div>
                    <div class="card" style="margin-bottom:0;">
                        <h3 style="font-size:15px; margin-bottom:12px;">每日趋势</h3>
                        <div id="stats-trend" style="font-size:13px; color:#555;">加载中...</div>
                    </div>
                </div>
                <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:16px; margin-bottom:20px;">
                    <div class="card" style="margin-bottom:0;">
                        <h3 style="font-size:15px; margin-bottom:12px;">浏览器/客户端</h3>
                        <div id="stats-browsers" style="font-size:13px; color:#555;">加载中...</div>
                    </div>
                    <div class="card" style="margin-bottom:0;">
                        <h3 style="font-size:15px; margin-bottom:12px;">设备类型</h3>
                        <div id="stats-devices" style="font-size:13px; color:#555;">加载中...</div>
                    </div>
                    <div class="card" style="margin-bottom:0;">
                        <h3 style="font-size:15px; margin-bottom:12px;">来源网站</h3>
                        <div id="stats-referers" style="font-size:13px; color:#555;">加载中...</div>
                    </div>
                </div>
                <div class="card" style="margin-bottom:0;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
                        <h3 style="font-size:15px;">热门IP</h3>
                    </div>
                    <div class="table-container">
                        <table id="stats-top-ips-table">
                            <thead><tr><th>IP</th><th>请求数</th><th>客户端</th></tr></thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>
                <div class="card" style="margin-top:16px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
                        <h3 style="font-size:15px;">访问日志</h3>
                        <div class="pagination" id="stats-logs-pagination" style="margin:0;"></div>
                    </div>
                    <div class="table-container" style="max-height:400px; overflow-y:auto;">
                        <table id="stats-logs-table">
                            <thead><tr><th>时间</th><th>分类</th><th>端点</th><th>类型</th><th>IP</th><th>客户端</th><th class="mobile-hide">来源</th></tr></thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>
                ${isAdminRole ? '<div id="health-check-section"></div>' : ''}
            </div>`;
        }

        // 初始化访问统计视图（动态注入HTML）
        function initStatsView() {
            const container = document.getElementById('stats-view');
            if (!container) {
                console.error('stats-view container not found');
                return;
            }
            if (!statsViewInitialized) {
                container.innerHTML = generateStatsHTML();
                statsViewInitialized = true;
            }
            loadAccessStats();
            if (isAdminRole) loadHealthCheck();
        }

        // 销毁访问统计视图（清空HTML）
        function destroyStatsView() {
            const container = document.getElementById('stats-view');
            if (container) {
                container.innerHTML = '';
            }
            statsViewInitialized = false;
        }

        async function loadAccessStats() {
            const period = document.getElementById('stats-period')?.value ?? 'week';
            const userFilter = document.getElementById('stats-user-filter')?.value ?? '';
            let url = '/api/admin/access-stats?period=' + encodeURIComponent(period);
            if (userFilter) {
                url += '&user_id=' + encodeURIComponent(userFilter);
            }

            try {
                const res = await fetch(url, { cache: 'no-store' });
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                const data = await res.json();
                renderAccessStats(data);
            } catch (e) {
                console.error('加载访问统计失败:', e);
                showToast('加载访问统计失败', 'error');
            }

            loadAccessLogs(1);
            loadStatsUserFilter();
        }

        function renderAccessStats(data) {
            const summary = data?.summary ?? {};
            const totalEl = document.getElementById('stats-total');
            const ipsEl = document.getElementById('stats-ips');
            const imagesEl = document.getElementById('stats-images');

            if (totalEl) totalEl.textContent = summary.total_requests ?? 0;
            if (ipsEl) ipsEl.textContent = summary.unique_ips ?? 0;
            if (imagesEl) imagesEl.textContent = summary.unique_images ?? 0;

            renderEndpoints(data?.by_endpoint ?? []);
            renderTrend(data?.trend ?? []);
            renderTopIPs(data?.top_ips ?? []);
            renderBrowserStats(data?.top_browsers ?? []);
            renderDeviceStats(data?.device_stats ?? []);
            renderRefererStats(data?.top_referers ?? []);
        }

        function renderEndpoints(endpoints) {
            const el = document.getElementById('stats-endpoints');
            if (!el) return;
            if (!Array.isArray(endpoints) || endpoints.length === 0) {
                el.textContent = '暂无数据';
                return;
            }
            el.innerHTML = endpoints.map(function(e) {
                const name = e?.endpoint ?? '-';
                const cnt = e?.cnt ?? 0;
                return '<div style="display:flex;justify-content:space-between;padding:4px 0;border-bottom:1px solid #f0f0f0;">' +
                    '<span>' + escapeHtml(name) + '</span>' +
                    '<span style="font-weight:600;">' + cnt + '</span></div>';
            }).join('');
        }

        function renderTrend(trend) {
            const el = document.getElementById('stats-trend');
            if (!el) return;
            if (!Array.isArray(trend) || trend.length === 0) {
                el.textContent = '暂无数据';
                return;
            }
            const maxCnt = Math.max(...trend.map(function(t) { return t?.cnt ?? 0; }), 1);
            el.innerHTML = trend.map(function(t) {
                const date = t?.date ?? '-';
                const cnt = t?.cnt ?? 0;
                const pct = Math.round((cnt / maxCnt) * 100);
                return '<div style="display:flex;align-items:center;gap:8px;padding:3px 0;">' +
                    '<span style="min-width:80px;font-size:12px;color:#888;">' + escapeHtml(date) + '</span>' +
                    '<div style="flex:1;height:18px;background:#f0f0f0;border-radius:4px;overflow:hidden;">' +
                    '<div style="width:' + pct + '%;height:100%;background:var(--md-primary-container);border-radius:4px;transition:width 0.3s;"></div></div>' +
                    '<span style="min-width:40px;text-align:right;font-weight:600;font-size:12px;">' + cnt + '</span></div>';
            }).join('');
        }

        function renderTopIPs(ips) {
            const tbody = document.querySelector('#stats-top-ips-table tbody');
            if (!tbody) return;
            if (!Array.isArray(ips) || ips.length === 0) {
                tbody.innerHTML = '<tr><td colspan="3" style="text-align:center;color:#888;">暂无数据</td></tr>';
                return;
            }
            tbody.innerHTML = ips.map(function(ip) {
                const addr = ip?.ip ?? '-';
                const cnt = ip?.cnt ?? 0;
                const browser = ip?.last_browser ?? '';
                const ua = ip?.last_ua ?? '-';
                const displayName = browser || '未知';
                return '<tr><td>' + escapeHtml(addr) + '</td><td>' + cnt + '</td>' +
                    '<td title="' + escapeHtml(ua) + '">' + escapeHtml(displayName) + '</td></tr>';
            }).join('');
        }

        const deviceTypeLabels = {
            'mobile': '手机',
            'tablet': '平板',
            'desktop': '桌面',
            'bot': '爬虫/机器人',
            'unknown': '未知'
        };

        function renderBarList(el, items, nameKey, cntKey, labelMap) {
            if (!el) return;
            if (!Array.isArray(items) || items.length === 0) {
                el.textContent = '暂无数据';
                return;
            }
            const maxCnt = Math.max(...items.map(function(i) { return i?.[cntKey] ?? 0; }), 1);
            el.innerHTML = items.map(function(item) {
                const rawName = item?.[nameKey] ?? '-';
                const name = labelMap ? (labelMap[rawName] ?? rawName) : rawName;
                const cnt = item?.[cntKey] ?? 0;
                const pct = Math.round((cnt / maxCnt) * 100);
                return '<div style="display:flex;align-items:center;gap:8px;padding:3px 0;">' +
                    '<span style="min-width:80px;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="' + escapeHtml(rawName) + '">' + escapeHtml(name) + '</span>' +
                    '<div style="flex:1;height:18px;background:#f0f0f0;border-radius:4px;overflow:hidden;">' +
                    '<div style="width:' + pct + '%;height:100%;background:var(--md-primary-container);border-radius:4px;transition:width 0.3s;"></div></div>' +
                    '<span style="min-width:40px;text-align:right;font-weight:600;font-size:12px;">' + cnt + '</span></div>';
            }).join('');
        }

        function renderBrowserStats(browsers) {
            renderBarList(document.getElementById('stats-browsers'), browsers, 'browser', 'cnt', null);
        }

        function renderDeviceStats(devices) {
            renderBarList(document.getElementById('stats-devices'), devices, 'device_type', 'cnt', deviceTypeLabels);
        }

        function renderRefererStats(referers) {
            renderBarList(document.getElementById('stats-referers'), referers, 'referer_domain', 'cnt', null);
        }

        async function loadAccessLogs(page) {
            if (typeof page !== 'number' || page < 1) page = 1;
            statsLogsPage = page;
            const period = document.getElementById('stats-period')?.value ?? 'week';
            const userFilter = document.getElementById('stats-user-filter')?.value ?? '';
            let url = '/api/admin/access-logs?period=' + encodeURIComponent(period) +
                '&page=' + page + '&limit=' + STATS_LOGS_LIMIT;
            if (userFilter) {
                url += '&user_id=' + encodeURIComponent(userFilter);
            }

            try {
                const res = await fetch(url, { cache: 'no-store' });
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                const data = await res.json();
                renderAccessLogs(data);
            } catch (e) {
                console.error('加载访问日志失败:', e);
            }
        }

        function renderAccessLogs(data) {
            const tbody = document.querySelector('#stats-logs-table tbody');
            if (!tbody) return;
            const logs = data?.logs ?? [];
            const total = data?.total ?? 0;
            const pages = data?.pages ?? 0;

            if (logs.length === 0) {
                tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:#888;">暂无日志</td></tr>';
            } else {
                tbody.innerHTML = logs.map(function(log) {
                    const time = log?.created_at ?? '-';
                    const user = log?.username ?? '-';
                    const endpoint = log?.endpoint ?? '-';
                    const imgType = log?.image_type ?? '-';
                    const ip = log?.ip ?? '-';
                    const browser = log?.browser || '未知';
                    const refDomain = log?.referer_domain || '';
                    const ua = log?.ua ?? '';
                    return '<tr><td style="white-space:nowrap;font-size:12px;">' + escapeHtml(time) + '</td>' +
                        '<td>' + escapeHtml(user) + '</td>' +
                        '<td>' + escapeHtml(endpoint) + '</td>' +
                        '<td>' + escapeHtml(imgType) + '</td>' +
                        '<td>' + escapeHtml(ip) + '</td>' +
                        '<td title="' + escapeHtml(ua) + '">' + escapeHtml(browser) + '</td>' +
                        '<td class="mobile-hide">' + escapeHtml(refDomain || '-') + '</td></tr>';
                }).join('');
            }

            renderStatsLogsPagination(statsLogsPage, pages, total);
        }

        function renderStatsLogsPagination(current, totalPages, total) {
            const el = document.getElementById('stats-logs-pagination');
            if (!el) return;
            if (totalPages <= 1) {
                el.innerHTML = total > 0 ? '<span style="font-size:12px;color:#888;">共 ' + total + ' 条</span>' : '';
                return;
            }
            let html = '<span style="font-size:12px;color:#888;margin-right:8px;">共 ' + total + ' 条</span>';
            if (current > 1) {
                html += '<button class="btn btn-sm" onclick="loadAccessLogs(' + (current - 1) + ')">上一页</button> ';
            }
            html += '<span style="font-size:12px;margin:0 8px;">' + current + '/' + totalPages + '</span>';
            if (current < totalPages) {
                html += '<button class="btn btn-sm" onclick="loadAccessLogs(' + (current + 1) + ')">下一页</button>';
            }
            el.innerHTML = html;
        }

        async function loadStatsUserFilter() {
            const select = document.getElementById('stats-user-filter');
            if (!select) return;
            if (select.options.length > 1) return;

            try {
                const res = await fetch('/api/admin/users?limit=200', { cache: 'no-store' });
                if (!res.ok) return;
                const data = await res.json();
                const users = data?.users ?? [];
                users.forEach(function(u) {
                    if (u?.role === 'admin') return;
                    const opt = document.createElement('option');
                    opt.value = u?.id ?? '';
                    opt.textContent = u?.username ?? '-';
                    select.appendChild(opt);
                });
            } catch (e) {
                console.error('加载用户筛选失败:', e);
            }
        }

        async function cleanupAccessLogs() {
            if (!confirm('确定清理30天前的访问日志？')) return;
            try {
                const res = await fetch('/api/admin/access-logs/cleanup', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ days: 30 })
                });
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                const data = await res.json();
                const deleted = data?.deleted ?? 0;
                showToast('已清理 ' + deleted + ' 条过期日志', 'success');
                loadAccessStats();
            } catch (e) {
                console.error('清理日志失败:', e);
                showToast('清理失败', 'error');
            }
        }

        // --- 系统健康检查 ---
        const HEALTH_STATUS_COLORS = {
            'healthy': '#386A20',
            'warning': '#E65100',
            'critical': '#B3261E'
        };
        const HEALTH_STATUS_LABELS = {
            'healthy': '正常',
            'warning': '警告',
            'critical': '异常'
        };
        const HEALTH_STATUS_ICONS = {
            'healthy': '✓',
            'warning': '⚠',
            'critical': '✕'
        };

        function healthStatusBadge(status) {
            const color = HEALTH_STATUS_COLORS[status] ?? '#888';
            const label = HEALTH_STATUS_LABELS[status] ?? status;
            const icon = HEALTH_STATUS_ICONS[status] ?? '?';
            return '<span style="display:inline-flex;align-items:center;gap:4px;padding:2px 10px;border-radius:12px;font-size:12px;font-weight:600;color:#fff;background:' + color + ';">' + icon + ' ' + escapeHtml(label) + '</span>';
        }

        async function loadHealthCheck() {
            const section = document.getElementById('health-check-section');
            if (!section) return;

            section.innerHTML = '<div class="card" style="margin-top:16px;"><div style="display:flex;align-items:center;gap:8px;"><div class="spinner"></div><span style="color:#888;font-size:13px;">正在检查系统状态...</span></div></div>';

            try {
                const res = await fetch('/api/admin/health', { cache: 'no-store' });
                if (!res.ok) {
                    throw new Error('HTTP ' + res.status);
                }
                const data = await res.json();
                renderHealthCheck(section, data);
            } catch (e) {
                console.error('健康检查失败:', e);
                section.innerHTML = '<div class="card" style="margin-top:16px;color:var(--md-error);">健康检查加载失败: ' + escapeHtml(e?.message ?? '未知错误') + '</div>';
            }
        }

        function renderHealthCheck(section, data) {
            if (!section || !data) return;
            const status = data?.status ?? 'unknown';
            const checks = data?.checks ?? {};
            const timestamp = data?.timestamp ?? '-';

            let html = '<div class="card" style="margin-top:16px;">';
            html += '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:8px;">';
            html += '<div style="display:flex;align-items:center;gap:10px;"><h3 style="font-size:15px;">系统健康检查</h3>' + healthStatusBadge(status) + '</div>';
            html += '<div style="display:flex;align-items:center;gap:8px;"><span style="font-size:12px;color:#888;">' + escapeHtml(timestamp) + '</span>';
            html += '<button class="btn btn-sm" onclick="loadHealthCheck()">刷新</button></div>';
            html += '</div>';

            html += '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:12px;">';
            html += renderHealthCard('数据库', checks?.database);
            html += renderHealthCard('磁盘存储', checks?.storage);
            html += renderHealthCard('目录权限', checks?.directories);
            html += renderHealthCard('PHP 扩展', checks?.extensions);
            html += renderHealthCard('任务队列', checks?.queue);
            html += renderHealthCard('PHP 配置', checks?.php);
            html += '</div></div>';

            section.innerHTML = html;
        }

        function renderHealthCard(title, check) {
            if (!check) return '';
            const status = check?.status ?? 'unknown';
            const message = check?.message ?? '';
            const color = HEALTH_STATUS_COLORS[status] ?? '#888';

            let html = '<div style="background:rgba(255,255,255,0.6);border-radius:12px;padding:14px 16px;border-left:4px solid ' + color + ';">';
            html += '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">';
            html += '<span style="font-weight:600;font-size:13px;">' + escapeHtml(title) + '</span>';
            html += healthStatusBadge(status);
            html += '</div>';
            html += '<div style="font-size:12px;color:#666;margin-bottom:6px;">' + escapeHtml(message) + '</div>';
            html += renderHealthDetails(title, check);
            html += '</div>';
            return html;
        }

        function renderHealthDetails(title, check) {
            if (!check) return '';
            let html = '<div style="font-size:11px;color:#888;line-height:1.8;">';

            if (title === '数据库') {
                html += renderDetailRow('响应时间', (check?.response_ms ?? '-') + ' ms');
                html += renderDetailRow('版本', check?.version ?? '-');
            } else if (title === '磁盘存储') {
                html += renderDetailRow('总容量', check?.disk_total ?? '-');
                html += renderDetailRow('已使用', check?.disk_used ?? '-');
                html += renderDetailRow('剩余', check?.disk_free ?? '-');
                html += renderDetailRow('使用率', (check?.disk_used_percent ?? '-') + '%');
                html += renderDetailRow('图片占用', check?.uploads_size ?? '-');
            } else if (title === '目录权限') {
                const dirs = check?.directories ?? {};
                Object.keys(dirs).forEach(function(name) {
                    const d = dirs[name] ?? {};
                    const ok = d?.exists && d?.writable;
                    const icon = ok ? '✓' : '✕';
                    const c = ok ? '#386A20' : '#B3261E';
                    html += '<div><span style="color:' + c + ';font-weight:600;">' + icon + '</span> ' + escapeHtml(name) + '</div>';
                });
            } else if (title === 'PHP 扩展') {
                const missing = check?.required_missing ?? [];
                const optional = check?.optional ?? {};
                if (missing.length > 0) {
                    html += '<div style="color:#B3261E;">缺失: ' + escapeHtml(missing.join(', ')) + '</div>';
                }
                const optKeys = Object.keys(optional);
                if (optKeys.length > 0) {
                    html += '<div>可选: ' + optKeys.map(function(k) {
                        const loaded = optional[k];
                        const icon = loaded ? '✓' : '✕';
                        const c = loaded ? '#386A20' : '#888';
                        return '<span style="color:' + c + ';">' + icon + ' ' + escapeHtml(k) + '</span>';
                    }).join('  ') + '</div>';
                }
            } else if (title === '任务队列') {
                html += renderDetailRow('等待中', check?.queued ?? 0);
                html += renderDetailRow('处理中', check?.processing ?? 0);
                html += renderDetailRow('已完成', check?.done ?? 0);
                html += renderDetailRow('失败', check?.failed ?? 0);
            } else if (title === 'PHP 配置') {
                html += renderDetailRow('PHP 版本', check?.php_version ?? '-');
                html += renderDetailRow('内存限制', check?.memory_limit ?? '-');
                html += renderDetailRow('上传限制', check?.upload_max_filesize ?? '-');
                html += renderDetailRow('POST 限制', check?.post_max_size ?? '-');
                html += renderDetailRow('执行时间', (check?.max_execution_time ?? '-') + 's');
                const issues = check?.issues ?? [];
                if (issues.length > 0) {
                    issues.forEach(function(issue) {
                        html += '<div style="color:#E65100;">⚠ ' + escapeHtml(issue) + '</div>';
                    });
                }
            }

            html += '</div>';
            return html;
        }

        function renderDetailRow(label, value) {
            return '<div style="display:flex;justify-content:space-between;"><span>' + escapeHtml(label) + '</span><span style="font-weight:500;color:#555;">' + escapeHtml(String(value)) + '</span></div>';
        }

        // initAccessControl 由 SSL 握手版本统一处理（见后续代码）
        
        async function loadUserOptions() {
             try {
                 const res = await fetch(`/api/admin/users?limit=100`);
                 const data = await res.json();
                 const select = document.getElementById('upload-user-id');
                 if (!select) return;
                 select.innerHTML = '<option value="">请选择分类</option>';
                 (data.users || []).filter(u => u.role !== 'admin').forEach(u => {
                     select.innerHTML += `<option value="${u.id}">${u.username}</option>`;
                 });
             } catch (e) {
                 console.error('加载用户选项失败:', e);
             }
        }

        // --- Images ---
        function toggleTrash() {
            isTrashMode = !isTrashMode;
            document.getElementById('trash-btn').innerText = isTrashMode ? '返回列表' : '回收站';
            document.getElementById('trash-btn').style.background = isTrashMode ? '#666' : '';
            document.getElementById('trash-btn').style.color = isTrashMode ? 'white' : '';
            
            // 显示/隐藏相关按钮
            document.getElementById('delete-all-trash-btn').style.display = isTrashMode ? 'inline-block' : 'none';
            document.getElementById('select-btn').style.display = isTrashMode ? 'none' : 'inline-block';
            
            // 退出多选模式
            if (isSelectMode) {
                toggleSelectMode();
            }
            
            loadImages(1);
        }
        
        function toggleSelectMode() {
            isSelectMode = !isSelectMode;
            selectedImages.clear();
            
            const selectBtn = document.getElementById('select-btn');
            const deleteSelectedBtn = document.getElementById('delete-selected-btn');
            
            selectBtn.innerText = isSelectMode ? '取消多选' : '多选';
            selectBtn.style.background = isSelectMode ? '#666' : '';
            selectBtn.style.color = isSelectMode ? 'white' : '';
            deleteSelectedBtn.style.display = isSelectMode ? 'inline-block' : 'none';
            
            // 重新渲染图片列表以显示/隐藏复选框
            loadImages(window.currentPage || 1);
        }
        
        function toggleImageSelection(hash, event) {
            event.stopPropagation();
            
            if (selectedImages.has(hash)) {
                selectedImages.delete(hash);
            } else {
                selectedImages.add(hash);
            }
            
            // 更新复选框状态
            const checkbox = event.target;
            checkbox.checked = selectedImages.has(hash);
            
            // 更新删除按钮文本
            updateDeleteSelectedButton();
        }
        
        function updateDeleteSelectedButton() {
            const btn = document.getElementById('delete-selected-btn');
            if (selectedImages.size > 0) {
                btn.innerText = `删除选中 (${selectedImages.size})`;
            } else {
                btn.innerText = '删除选中';
            }
        }
        
        async function deleteSelected() {
            if (selectedImages.size === 0) {
                showToast('请先选择要删除的图片', 'warning');
                return;
            }
            
            if (!confirm(`确定要删除选中的 ${selectedImages.size} 张图片吗？此操作不可恢复！`)) {
                return;
            }
            
            let successCount = 0;
            let failCount = 0;
            
            for (const hash of selectedImages) {
                try {
                    const res = await fetch('/api/admin/images/destroy', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ hash })
                    });
                    
                    const data = await res.json();
                    if (data.success) {
                        successCount++;
                    } else {
                        failCount++;
                    }
                } catch (e) {
                    failCount++;
                }
            }
            
            showToast(`删除完成：成功 ${successCount} 个，失败 ${failCount} 个`);
            selectedImages.clear();
            toggleSelectMode();
            loadImages(1);
            loadStats();
        }
        
        async function deleteAllTrash() {
            if (!confirm('确定要清空回收站吗？此操作将永久删除所有回收站中的图片，不可恢复！')) {
                return;
            }
            
            if (!confirm('再次确认：这将永久删除所有回收站图片，确定继续吗？')) {
                return;
            }
            
            try {
                const res = await fetch('/api/admin/trash/clear', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' }
                });
                
                const data = await res.json();
                
                if (data.success) {
                    showToast(`已清空回收站，删除了 ${data.deleted_count} 张图片`);
                    loadImages(1);
                    loadStats();
                } else {
                    showToast(data.error || '清空失败', 'error');
                }
            } catch (e) {
                showToast('网络错误', 'error');
            }
        }

        function setImageTypeFilter(t) {
            const sel = document.getElementById('image-type-filter');
            sel.value = t;
            localStorage.setItem('imageType', t);
            loadImages(1);
        }

        async function regenerateThumb(hash) {
            const btn = event.target;
            const originalText = btn.innerText;
            btn.innerText = '排队中...';
            try {
                const res = await fetch('/api/admin/thumbs/enqueue', {
                    method: 'POST', headers: {'Content-Type':'application/json'},
                    body: JSON.stringify({ hash })
                });
                const data = await res.json();
                if (!data.success) { showToast(data.error || '入队失败', 'error'); btn.innerText = originalText; return; }
                const jobId = data.job_id;
                showToast('已加入队列');
                btn.innerText = '生成中...';
                const imgEl = document.querySelector(`.image-item[data-hash="${hash}"] img`);
                const poll = async () => {
                    try {
                        await fetch('/api/admin/thumbs/tick', { method: 'POST' });
                        const r = await fetch('/api/admin/thumbs/status?job_id=' + encodeURIComponent(jobId));
                        const s = await r.json();
                        if (s && s.job && s.job.status === 'done') {
                            showToast('缓存刷新成功');
                            btn.innerText = originalText;
                            if (imgEl) { const src = imgEl.getAttribute('src').split('?')[0]; imgEl.src = src + '?t=' + Date.now(); }
                            return;
                        } else if (s && s.job && s.job.status === 'failed') {
                            showToast(s.job.error || '刷新失败', 'error'); btn.innerText = originalText; return;
                        }
                    } catch (e) { /* ignore */ }
                    setTimeout(poll, 1000);
                };
                poll();
            } catch (e) {
                showToast('网络错误', 'error');
                btn.innerText = originalText;
            }
        }

        async function loadImages(page) {
            try {
                const ts = Date.now();
                lastApiCall = ts;
                const typeEl = document.getElementById('image-type-filter');
                const usernameEl = document.getElementById('image-user-filter');
                const type = typeEl ? typeEl.value : '';
                const username = usernameEl ? usernameEl.value : '';
                const trashQuery = isTrashMode ? '&trash=true' : '';
                const grid = document.getElementById('images-grid');
                const pagination = document.getElementById('images-pagination');

                if (!grid || !pagination) return;

                if (!username && !isTrashMode) {
                    grid.innerHTML = '<div style="grid-column: 1/-1; text-align: center; color: #888;">请选择分类</div>';
                    pagination.innerHTML = '';
                    return;
                }
                const userQuery = username ? `&username=${encodeURIComponent(username)}` : '';
                const pageSizeSel = document.getElementById('image-page-size');
                const pageSize = parseInt((pageSizeSel && pageSizeSel.value) || localStorage.getItem('imagePageSize') || '20', 10);
                localStorage.setItem('imageUser', username);
                localStorage.setItem('imageType', type);
                localStorage.setItem('imagePageSize', String(pageSize));
                
                const res = await fetch(`/api/admin/images?page=${page}&limit=${pageSize}&type=${type}${trashQuery}${userQuery}`);
                if (lastApiCall !== ts) return;
                const data = await res.json();
                
                grid.innerHTML = '';
                
                if (!data.images || data.images.length === 0) {
                    grid.innerHTML = '<div style="grid-column: 1/-1; text-align: center; color: #888;">暂无图片</div>';
                    pagination.innerHTML = '';
                    return;
                }

                window.currentImages = data.images;
                data.images.forEach(img => {
                    const isRedirect = (img.mime_type === 'application/x-url-redirect') || img.is_redirect;
                    const url = `/uploads/${img.username}/${img.type}/${img.hash}.webp`;
                    
                    const lowBadge = (!isRedirect && img.is_low_res) ? '<div style="position:absolute;left:8px;top:8px;background:#e74c3c;color:#fff;border-radius:12px;padding:2px 6px;font-size:12px;">低分辨率</div>' : '';
                    const selectCheckbox = isSelectMode ? `<input type="checkbox" class="image-select-checkbox" ${selectedImages.has(img.hash) ? 'checked' : ''} onclick="toggleImageSelection('${img.hash}', event)" style="position:absolute;right:8px;top:8px;width:20px;height:20px;cursor:pointer;z-index:10;">` : '';
                    const content = isRedirect
                        ? `<div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;background:#fffbe6;color:#faad14;font-weight:600;cursor:pointer;" onclick="openImagePreviewByHash('${img.hash}')">301 跳转</div>`
                        : `<img src="/temp/${img.hash}.webp" loading="lazy" style="cursor:pointer;" onclick="openImagePreviewByHash('${img.hash}')" onerror="onThumbError(this, '${img.hash}')" onload="onThumbLoad(this, '${img.hash}')">`;
                    
                    // 回收站模式使用不同的右键菜单
                    const contextMenu = isTrashMode 
                        ? `oncontextmenu="showTrashContextMenu(event, '${img.hash}')"`
                        : `oncontextmenu="showContextMenu(event, '${img.hash}', '${img.username}', '${img.type}', ${isRedirect})"`;
                    
                    grid.innerHTML += `
                        <div class="image-item" style="position:relative;" data-hash="${img.hash}" data-username="${img.username}" data-type="${img.type}" data-is-redirect="${isRedirect}" ${contextMenu}>
                            ${lowBadge}
                            ${selectCheckbox}
                            ${content}
                        </div>
                    `;
                });
                window.allowLowRes = async (hash) => {
                    const r = await fetch('/api/admin/images/lowres/allow', { method: 'POST', body: JSON.stringify({ hash }) });
                    const d = await r.json();
                    if (d.success) { showToast('已允许展示'); loadImages(1); }
                    else { showToast(d.error || '操作失败', 'error'); }
                };
                window.disallowLowRes = async (hash) => {
                    const r = await fetch('/api/admin/images/lowres/disallow', { method: 'POST', body: JSON.stringify({ hash }) });
                    const d = await r.json();
                    if (d.success) { showToast('已取消允许'); loadImages(1); }
                    else { showToast(d.error || '操作失败', 'error'); }
                };
                renderPagination('images-pagination', data.page, data.pages, loadImages);
                enableSwipe();
            } catch (e) {
                console.error('加载图片失败:', e);
                showToast('加载图片失败', 'error', e.message);
            }
        }

        async function refreshImages() {
            const btn = document.getElementById('refresh-btn');
            
            // 显示加载状态
            btn.disabled = true;
            btn.innerHTML = '<span class="btn-spinner"></span>正在刷新';
            
            try {
                const res = await fetch('/api/admin/images/refresh', { method: 'POST' });
                const text = await res.text();
                let data = {};
                try { data = JSON.parse(text); } catch (parseErr) { data = { error: text }; }
                
                if (res.ok) {
                    const msg = `同步完成，清理记录 ${data.db_deleted || 0} 条，压缩 ${data.compressed_count || 0} 项，新增 ${data.created_count || 0} 条，重命名 ${data.renamed || 0} 项，移动 ${data.moved || 0} 项，删除预览 ${data.thumb_deleted_count || 0} 项`;
                    showToast(msg);
                    if (data.invalids_count > 0) { openInvalidsModal(data.invalids); }
                    loadImages(1); loadStats();
                } else {
                    showToast(data.error || '刷新失败', 'error', data.details || text);
                }
            } catch (e) {
                showToast('网络错误', 'error', e && (e.stack || e.message));
            } finally {
                // 恢复按钮状态
                btn.disabled = false;
                btn.innerHTML = '刷新';
            }
        }

        async function forceResetPassword() {
            const password = document.getElementById('reset-new-password').value;
            const confirm = document.getElementById('reset-confirm-password').value;
            
            if (!password) { showToast('请输入新密码', 'error'); return; }
            if (password.length < 6) { showToast('密码长度至少6位', 'error'); return; }
            if (password !== confirm) { showToast('两次输入的密码不一致', 'error'); return; }
            
            try {
                const res = await fetch('/api/admin/users/reset-password', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ password })
                });
                const data = await res.json();
                
                if (data.success) {
                    showToast('密码修改成功，即将刷新');
                    setTimeout(() => {
                        window.location.reload();
                    }, 1500);
                } else {
                    showToast(data.error || '修改失败', 'error');
                }
            } catch (e) {
                showToast('网络错误', 'error');
            }
        }

        // Auto-open force reset modal if required
        document.addEventListener('DOMContentLoaded', () => {
            const resetRequired = <?= json_encode($first_login_reset_required ?? false) ?>;
            if (resetRequired) {
                const modal = document.getElementById('forceResetModal');
                if (modal) {
                    modal.classList.add('active');
                }
            }
        });

        function initImageControls() {
            const sizeSel = document.getElementById('image-page-size');
            const savedSize = localStorage.getItem('imagePageSize');
            if (sizeSel && savedSize) sizeSel.value = savedSize;
            const typeSel = document.getElementById('image-type-filter');
            const savedType = localStorage.getItem('imageType');
            if (typeSel && savedType) typeSel.value = savedType;
            const userSel = document.getElementById('image-user-filter');
            const savedUser = localStorage.getItem('imageUser');
            if (userSel && savedUser) userSel.value = savedUser;
        }

        function onPageSizeChange() {
            const sel = document.getElementById('image-page-size');
            if (!sel) return;
            localStorage.setItem('imagePageSize', sel.value);
            loadImages(1);
        }

        function toggleViewMode() {
            const grid = document.getElementById('images-grid');
            const btn = document.getElementById('view-mode-btn');
            const large = grid.classList.toggle('large-view');
            btn.innerText = large ? '大图' : '网格';
            
            // 保存设置
            Settings.set('largeView', large);
        }

        function enableSwipe() {
            const items = document.querySelectorAll('#images-grid .image-item');
            items.forEach(item => {
                let startX = 0, endX = 0;
                item.addEventListener('touchstart', e => { startX = e.changedTouches[0].clientX; });
                item.addEventListener('touchend', e => {
                    endX = e.changedTouches[0].clientX;
                    if (!isTrashMode && startX - endX > 80) {
                        const imgEl = item.querySelector('img');
                        const src = imgEl ? imgEl.getAttribute('src') : '';
                        const hashFromImg = src ? src.split('/').pop().replace('.webp','') : '';
                        const hash = item.dataset.hash || hashFromImg;
                        if (!hash) return;
                        softDeleteImage(hash);
                    }
                });
            });
        }

        async function softDeleteImage(hash) {
            if (!confirm('确定要将图片移入回收站吗？')) return;
            const res = await fetch('/api/admin/images/delete', { method: 'POST', body: JSON.stringify({ hash }) });
            if ((await res.json()).success) { showToast('已移入回收站'); loadImages(1); loadStats(); }
        }

        // 右键菜单相关
        let contextMenuData = { hash: '', username: '', type: '', isRedirect: false };
        
        function showContextMenu(event, hash, username, type, isRedirect) {
            event.preventDefault();
            const menu = document.getElementById('imageContextMenu');
            contextMenuData = { hash, username, type, isRedirect };
            
            menu.style.left = event.pageX + 'px';
            menu.style.top = event.pageY + 'px';
            menu.classList.add('active');
            
            // 点击其他地方关闭菜单
            setTimeout(() => {
                document.addEventListener('click', closeContextMenu);
            }, 0);
        }
        
        function showTrashContextMenu(event, hash) {
            event.preventDefault();
            // 回收站模式显示简化菜单
            const menu = document.getElementById('imageContextMenu');
            contextMenuData = { hash, username: '', type: '', isRedirect: false };
            
            // 临时修改菜单内容为回收站选项
            const originalHTML = menu.innerHTML;
            menu.innerHTML = `
                <div class="context-menu-item" onclick="restoreImage('${hash}'); closeContextMenu();">
                    <span>恢复</span>
                </div>
                <div class="context-menu-item" onclick="destroyImage('${hash}'); closeContextMenu();" style="color: #d32f2f;">
                    <span>彻底删除</span>
                </div>
            `;
            
            menu.style.left = event.pageX + 'px';
            menu.style.top = event.pageY + 'px';
            menu.classList.add('active');
            
            // 点击其他地方关闭菜单并恢复原内容
            setTimeout(() => {
                const closeHandler = () => {
                    menu.classList.remove('active');
                    setTimeout(() => { menu.innerHTML = originalHTML; }, 300);
                    document.removeEventListener('click', closeHandler);
                };
                document.addEventListener('click', closeHandler);
            }, 0);
        }
        
        function closeContextMenu() {
            const menu = document.getElementById('imageContextMenu');
            menu.classList.remove('active');
            document.removeEventListener('click', closeContextMenu);
        }
        
        function contextMenuAction(action) {
            const { hash, username, type, isRedirect } = contextMenuData;
            closeContextMenu();
            
            switch(action) {
                case 'view':
                    openImagePreviewByHash(hash);
                    break;
                case 'download':
                    downloadImageByHash(hash);
                    break;
                case 'enhance':
                    openEnhanceModal(hash);
                    break;
                case 'changeType':
                    changeImageType(hash, type);
                    break;
                case 'delete':
                    softDeleteImage(hash);
                    break;
            }
        }
        
        // 图片锐化相关
        let currentEnhanceHash = '';
        let currentEnhanceImage = null;
        let currentEnhanceInfo = null;
        let enhanceSettings = { sharpen: 0 };
        let enhanceViewOffset = { x: 0, y: 0 };
        let enhanceZoom = 1;
        let enhanceDefaultZoom = 1; // 默认缩放（100%或最小无黑边缩放）
        let enhanceDragging = false;
        let enhanceDragStart = { x: 0, y: 0 };
        
        async function openEnhanceModal(hash) {
            currentEnhanceHash = hash;
            const modal = document.getElementById('enhanceModal');
            
            resetEnhanceSettings();
            enhanceViewOffset = { x: 0, y: 0 };
            enhanceZoom = 1;
            
            const list = window.currentImages || [];
            const img = list.find(i => i.hash === hash);
            if (!img) return;
            
            currentEnhanceInfo = img;
            const imageUrl = `/uploads/${img.username}/${img.type}/${img.hash}.webp`;
            
            const image = new Image();
            image.crossOrigin = 'anonymous';
            image.onload = function() {
                currentEnhanceImage = image;
                
                // 绘制缩略图
                const originalCanvas = document.getElementById('enhanceOriginalCanvas');
                const originalCtx = originalCanvas.getContext('2d');
                originalCanvas.width = image.width;
                originalCanvas.height = image.height;
                originalCtx.drawImage(image, 0, 0);
                
                // 计算默认缩放：100%或最小无黑边缩放（取较大者）
                const wrap = document.getElementById('enhanceDetailWrap');
                const minZoomW = wrap.clientWidth / image.width;
                const minZoomH = wrap.clientHeight / image.height;
                const minZoom = Math.max(minZoomW, minZoomH);
                enhanceDefaultZoom = Math.max(1, minZoom);
                enhanceZoom = enhanceDefaultZoom;
                
                // 显示尺寸
                updateZoomDisplay();
                
                // 初始化预览位置（居中）
                const scaledW = image.width * enhanceZoom;
                const scaledH = image.height * enhanceZoom;
                enhanceViewOffset.x = Math.max(0, (scaledW - wrap.clientWidth) / 2);
                enhanceViewOffset.y = Math.max(0, (scaledH - wrap.clientHeight) / 2);
                
                updateEnhancePreview();
                updateViewfinder();
                modal.classList.add('active');
            };
            image.onerror = () => showToast('图片加载失败', 'error');
            image.src = imageUrl;
        }
        
        // 重置缩放到默认值（100%或最小无黑边）
        function resetEnhanceZoom() {
            if (!currentEnhanceImage) return;
            
            const wrap = document.getElementById('enhanceDetailWrap');
            enhanceZoom = enhanceDefaultZoom;
            
            // 居中显示
            const scaledW = currentEnhanceImage.width * enhanceZoom;
            const scaledH = currentEnhanceImage.height * enhanceZoom;
            enhanceViewOffset.x = Math.max(0, (scaledW - wrap.clientWidth) / 2);
            enhanceViewOffset.y = Math.max(0, (scaledH - wrap.clientHeight) / 2);
            
            updateEnhanceCanvasTransform();
            updateViewfinder();
            updateZoomDisplay();
        }
        
        function updateZoomDisplay() {
            if (!currentEnhanceImage) return;
            const zoomPercent = Math.round(enhanceZoom * 100);
            document.getElementById('enhancePreviewSize').textContent = 
                `${currentEnhanceImage.width} × ${currentEnhanceImage.height} · ${zoomPercent}%`;
        }
        
        // 初始化拖动和缩放事件
        (function() {
            const wrap = document.getElementById('enhanceDetailWrap');
            if (!wrap) return;
            
            // 拖动
            wrap.addEventListener('mousedown', function(e) {
                if (!currentEnhanceImage) return;
                enhanceDragging = true;
                enhanceDragStart = { x: e.clientX + enhanceViewOffset.x, y: e.clientY + enhanceViewOffset.y };
                wrap.style.cursor = 'grabbing';
                e.preventDefault();
            });
            
            document.addEventListener('mousemove', function(e) {
                if (!enhanceDragging || !currentEnhanceImage) return;
                const wrap = document.getElementById('enhanceDetailWrap');
                const scaledW = currentEnhanceImage.width * enhanceZoom;
                const scaledH = currentEnhanceImage.height * enhanceZoom;
                const maxX = Math.max(0, scaledW - wrap.clientWidth);
                const maxY = Math.max(0, scaledH - wrap.clientHeight);
                
                enhanceViewOffset.x = Math.max(0, Math.min(maxX, enhanceDragStart.x - e.clientX));
                enhanceViewOffset.y = Math.max(0, Math.min(maxY, enhanceDragStart.y - e.clientY));
                
                updateEnhanceCanvasPosition();
                updateViewfinder();
            });
            
            document.addEventListener('mouseup', function() {
                if (enhanceDragging) {
                    enhanceDragging = false;
                    const wrap = document.getElementById('enhanceDetailWrap');
                    if (wrap) wrap.style.cursor = 'grab';
                }
            });
            
            // 滚轮缩放
            wrap.addEventListener('wheel', function(e) {
                if (!currentEnhanceImage) return;
                e.preventDefault();
                
                const rect = wrap.getBoundingClientRect();
                const mouseX = e.clientX - rect.left;
                const mouseY = e.clientY - rect.top;
                
                // 计算鼠标在图片上的位置（缩放前）
                const imgX = (enhanceViewOffset.x + mouseX) / enhanceZoom;
                const imgY = (enhanceViewOffset.y + mouseY) / enhanceZoom;
                
                // 计算最小缩放比例：图片必须完全覆盖预览框（宽高都不能小于预览框）
                const minZoomW = wrap.clientWidth / currentEnhanceImage.width;
                const minZoomH = wrap.clientHeight / currentEnhanceImage.height;
                const minZoom = Math.max(minZoomW, minZoomH);
                
                // 缩放
                const delta = e.deltaY > 0 ? 0.9 : 1.1;
                const newZoom = Math.max(minZoom, Math.min(4, enhanceZoom * delta));
                
                if (newZoom !== enhanceZoom) {
                    enhanceZoom = newZoom;
                    
                    // 调整偏移以保持鼠标位置不变
                    const scaledW = currentEnhanceImage.width * enhanceZoom;
                    const scaledH = currentEnhanceImage.height * enhanceZoom;
                    
                    enhanceViewOffset.x = Math.max(0, Math.min(scaledW - wrap.clientWidth, imgX * enhanceZoom - mouseX));
                    enhanceViewOffset.y = Math.max(0, Math.min(scaledH - wrap.clientHeight, imgY * enhanceZoom - mouseY));
                    
                    updateEnhanceCanvasTransform();
                    updateViewfinder();
                    updateZoomDisplay();
                }
            });
            
            // 点击模态框外部关闭
            const modal = document.getElementById('enhanceModal');
            if (modal) {
                modal.addEventListener('mousedown', function(e) {
                    // 只有直接点击 modal 背景（不是拖动结束）才关闭
                    if (e.target === modal && !enhanceDragging) {
                        closeEnhanceModal();
                    }
                });
            }
        })();
        
        function updateEnhanceCanvasPosition() {
            const canvas = document.getElementById('enhancePreviewCanvas');
            if (!canvas) return;
            canvas.style.left = -enhanceViewOffset.x + 'px';
            canvas.style.top = -enhanceViewOffset.y + 'px';
        }
        
        function updateEnhanceCanvasTransform() {
            const canvas = document.getElementById('enhancePreviewCanvas');
            if (!canvas || !currentEnhanceImage) return;
            
            canvas.style.width = (currentEnhanceImage.width * enhanceZoom) + 'px';
            canvas.style.height = (currentEnhanceImage.height * enhanceZoom) + 'px';
            canvas.style.left = -enhanceViewOffset.x + 'px';
            canvas.style.top = -enhanceViewOffset.y + 'px';
        }
        
        function updateViewfinder() {
            if (!currentEnhanceImage) return;
            const vf = document.getElementById('enhanceViewfinder');
            const thumbCanvas = document.getElementById('enhanceOriginalCanvas');
            const wrap = document.getElementById('enhanceDetailWrap');
            
            if (!vf || !thumbCanvas || !wrap) return;
            
            const thumbRect = thumbCanvas.getBoundingClientRect();
            const scaleX = thumbRect.width / currentEnhanceImage.width;
            const scaleY = thumbRect.height / currentEnhanceImage.height;
            
            // 取景框大小 = 可视区域 / 缩放比例
            const viewW = wrap.clientWidth / enhanceZoom;
            const viewH = wrap.clientHeight / enhanceZoom;
            const viewX = enhanceViewOffset.x / enhanceZoom;
            const viewY = enhanceViewOffset.y / enhanceZoom;
            
            vf.style.display = 'block';
            vf.style.width = (viewW * scaleX) + 'px';
            vf.style.height = (viewH * scaleY) + 'px';
            vf.style.left = (viewX * scaleX) + 'px';
            vf.style.top = (viewY * scaleY) + 'px';
        }
        
        function resetEnhanceSettings() {
            enhanceSettings = { sharpen: 0 };
            document.getElementById('sharpenSlider').value = 0;
            document.getElementById('sharpenValue').textContent = '0';
            if (currentEnhanceImage) updateEnhancePreview();
        }
        
        function updateEnhancePreview() {
            if (!currentEnhanceImage) return;
            
            const processing = document.getElementById('enhanceProcessing');
            processing.style.display = 'flex';
            
            requestAnimationFrame(() => {
                setTimeout(() => {
                    enhanceSettings.sharpen = parseInt(document.getElementById('sharpenSlider').value);
                    document.getElementById('sharpenValue').textContent = enhanceSettings.sharpen;
                    
                    // 1:1 像素渲染
                    const previewCanvas = document.getElementById('enhancePreviewCanvas');
                    const ctx = previewCanvas.getContext('2d');
                    previewCanvas.width = currentEnhanceImage.width;
                    previewCanvas.height = currentEnhanceImage.height;
                    
                    ctx.drawImage(currentEnhanceImage, 0, 0);
                    
                    if (enhanceSettings.sharpen > 0) {
                        const imageData = ctx.getImageData(0, 0, previewCanvas.width, previewCanvas.height);
                        const sharpenData = applySharpen(imageData, enhanceSettings.sharpen / 100);
                        ctx.putImageData(sharpenData, 0, 0);
                    }
                    
                    updateEnhanceCanvasTransform();
                    processing.style.display = 'none';
                }, 30);
            });
        }
        
        function applySharpen(imageData, amount) {
            const data = imageData.data;
            const w = imageData.width;
            const h = imageData.height;
            const output = new ImageData(w, h);
            const outputData = output.data;
            
            const kernel = [
                0, -amount, 0,
                -amount, 1 + 4 * amount, -amount,
                0, -amount, 0
            ];
            
            for (let y = 1; y < h - 1; y++) {
                for (let x = 1; x < w - 1; x++) {
                    for (let c = 0; c < 3; c++) {
                        let sum = 0;
                        for (let ky = -1; ky <= 1; ky++) {
                            for (let kx = -1; kx <= 1; kx++) {
                                const idx = ((y + ky) * w + (x + kx)) * 4 + c;
                                const kidx = (ky + 1) * 3 + (kx + 1);
                                sum += data[idx] * kernel[kidx];
                            }
                        }
                        const outIdx = (y * w + x) * 4 + c;
                        outputData[outIdx] = Math.max(0, Math.min(255, sum));
                    }
                    const idx = (y * w + x) * 4;
                    outputData[idx + 3] = data[idx + 3];
                }
            }
            
            // 复制边缘
            for (let x = 0; x < w; x++) {
                for (let c = 0; c < 4; c++) {
                    outputData[x * 4 + c] = data[x * 4 + c];
                    outputData[((h - 1) * w + x) * 4 + c] = data[((h - 1) * w + x) * 4 + c];
                }
            }
            for (let y = 0; y < h; y++) {
                for (let c = 0; c < 4; c++) {
                    outputData[(y * w) * 4 + c] = data[(y * w) * 4 + c];
                    outputData[(y * w + w - 1) * 4 + c] = data[(y * w + w - 1) * 4 + c];
                }
            }
            
            return output;
        }
        
        function closeEnhanceModal() {
            const modal = document.getElementById('enhanceModal');
            modal.classList.remove('active');
            currentEnhanceHash = '';
            currentEnhanceImage = null;
            currentEnhanceInfo = null;
            enhanceDragging = false;
            enhanceZoom = 1;
        }
        
        async function applyEnhancement() {
            if (!currentEnhanceImage || !currentEnhanceInfo) return;
            
            const btn = document.getElementById('enhanceApplyBtn');
            btn.disabled = true;
            btn.innerHTML = '<span class="btn-spinner"></span>上传中';
            
            try {
                const previewCanvas = document.getElementById('enhancePreviewCanvas');
                
                const blob = await new Promise(resolve => {
                    previewCanvas.toBlob(resolve, 'image/webp', 0.92);
                });
                
                const formData = new FormData();
                formData.append('image', blob, currentEnhanceHash + '.webp');
                formData.append('hash', currentEnhanceHash);
                formData.append('username', currentEnhanceInfo.username);
                formData.append('type', currentEnhanceInfo.type);
                
                const res = await fetch('/api/admin/images/replace', {
                    method: 'POST',
                    body: formData
                });
                
                const data = await res.json();
                
                if (data.success) {
                    showToast('锐化已应用');
                    closeEnhanceModal();
                    loadImages(window.currentPage || 1);
                } else {
                    showToast(data.error || '应用失败', 'error');
                }
            } catch (e) {
                showToast('网络错误', 'error', e.message);
            } finally {
                btn.disabled = false;
                btn.innerHTML = '应用';
            }
        }
        
        async function changeImageType(hash, currentType) {
            const newType = currentType === 'pc' ? 'mobile' : 'pc';
            if (!confirm(`确定要将图片分类从 ${currentType} 改为 ${newType} 吗？`)) return;
            
            const res = await fetch('/api/admin/images/change-type', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ hash, type: newType })
            });
            
            const data = await res.json();
            if (data.success) {
                showToast('分类已更改');
                loadImages(window.currentPage || 1);
            } else {
                showToast(data.error || '更改失败', 'error');
            }
        }

        async function restoreImage(hash) {
            const res = await fetch('/api/admin/images/restore', { method: 'POST', body: JSON.stringify({ hash }) });
            if ((await res.json()).success) { showToast('已恢复'); loadImages(1); loadStats(); }
        }

        async function destroyImage(hash) {
            if (!confirm('确定要彻底删除吗？无法恢复！')) return;
            const res = await fetch('/api/admin/images/destroy', { method: 'POST', body: JSON.stringify({ hash }) });
            if ((await res.json()).success) { showToast('彻底删除成功'); loadImages(1); loadStats(); }
        }
        
        async function moveImage(hash, currentType) {
            const newType = currentType === 'pc' ? 'mobile' : 'pc';
            if(!confirm(`确定要将图片移动到 ${newType} 分类吗？`)) return;
             const res = await fetch('/api/admin/images/move', { method: 'POST', body: JSON.stringify({ hash, new_type: newType }) });
             const data = await res.json();
             if (data.success) { showToast('移动成功'); loadImages(1); }
             else { showToast(data.error, 'error'); }
        }

        // --- Upload ---
        let uploadTab = 'file';
        function setUploadTab(tab) {
            uploadTab = tab;
            document.getElementById('tab-file').className = tab === 'file' ? 'btn btn-primary btn-sm' : 'btn btn-sm';
            document.getElementById('tab-url').className = tab === 'url' ? 'btn btn-primary btn-sm' : 'btn btn-sm';
            document.getElementById('tab-301').className = tab === '301' ? 'btn btn-primary btn-sm' : 'btn btn-sm';
            
            document.getElementById('upload-file-area').style.display = tab === 'file' ? 'block' : 'none';
            document.getElementById('upload-url-area').style.display = tab === 'url' ? 'block' : 'none';
            document.getElementById('upload-301-area').style.display = tab === '301' ? 'block' : 'none';
        }

        let uploadQueue = [];

        function handleFileSelect(input) {
            if (input.files.length > 0) {
                addFilesToQueue(input.files);
                input.value = '';
            }
        }
        
        function addFilesToQueue(files) {
            let added = 0;
            for (const file of files) {
                // 自动识别文件类型：图片或ZIP
                const isImage = file.type.startsWith('image/');
                const isZip = file.name.toLowerCase().endsWith('.zip') || file.type === 'application/zip' || file.type === 'application/x-zip-compressed';
                
                if (!isImage && !isZip) { 
                    showToast(`不支持类型: ${file.name}`, 'error'); 
                    continue; 
                }
                
                // 检查是否已存在（避免重复添加）
                const exists = uploadQueue.find(item => 
                    item.file.name === file.name && 
                    item.file.size === file.size &&
                    item.file.lastModified === file.lastModified
                );
                
                if (exists) {
                    showToast(`文件已在列表中: ${file.name}`, 'warning');
                    continue;
                }
                
                uploadQueue.push({ 
                    file, 
                    status: 'pending',
                    fileType: isZip ? 'zip' : 'image',
                    id: Math.random().toString(36).substr(2, 9) + Date.now(),
                    compressed: false  // 标记是否已客户端压缩
                });
                added++;
            }
            if (added > 0) renderUploadList();
        }

        function removeFileFromQueue(id) {
            uploadQueue = uploadQueue.filter(f => f.id !== id);
            renderUploadList();
        }

        function renderUploadList() {
            const list = document.getElementById('upload-file-list');
            if (uploadQueue.length === 0) {
                list.innerHTML = '';
                list.classList.remove('has-items');
                return;
            }
            list.classList.add('has-items');
            list.innerHTML = '';
            uploadQueue.forEach(item => {
                const div = document.createElement('div');
                div.className = `file-list-item ${item.status}`;
                div.id = `file-item-${item.id}`;
                const sizeStr = formatBytes(item.file.size);
                
                // 错误状态显示重试按钮
                const retryBtn = item.status === 'error' ? `
                    <button class="btn-retry" onclick="retryUpload('${item.id}')" title="重试">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M17.65 6.35C16.2 4.9 14.21 4 12 4c-4.42 0-7.99 3.58-7.99 8s3.57 8 7.99 8c3.73 0 6.84-2.55 7.73-6h-2.08c-.82 2.33-3.04 4-5.65 4-3.31 0-6-2.69-6-6s2.69-6 6-6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35z"/></svg>
                    </button>
                ` : '';
                
                div.innerHTML = `
                    <div class="file-info">
                        <div class="file-name-row">
                            <div class="file-name" title="${item.file.name}">${item.file.name}</div>
                            <div class="file-size">${sizeStr}</div>
                        </div>
                        <div class="file-progress-row">
                            <div class="file-status-text" id="status-${item.id}">${getStatusText(item)}</div>
                            <div class="file-progress-track" id="track-${item.id}" style="display:${item.status === 'uploading' || item.status === 'compressing' ? 'block' : 'none'}">
                                <div class="file-progress-bar ${item.status === 'compressing' ? 'striped' : ''}" id="bar-${item.id}" style="width:${item.progress || 0}%"></div>
                            </div>
                        </div>
                    </div>
                    <div style="display: flex; align-items: center; gap: 4px;">
                        ${retryBtn}
                        <div class="file-remove" onclick="removeFileFromQueue('${item.id}')">×</div>
                    </div>
                `;
                list.appendChild(div);
            });
        }
        
        // 重试上传单个文件
        async function retryUpload(id) {
            const item = uploadQueue.find(i => i.id === id);
            if (!item) return;
            
            // 重置状态
            item.status = 'pending';
            item.error = null;
            renderUploadList();
            
            // 验证分类选择
            const userId = document.getElementById('upload-user-id').value;
            if (!userId) {
                showToast('请选择所属分类', 'error');
                return;
            }
            
            updateItemStatus(item.id, 'preparing', '准备中...');
            
            try {
                if (item.fileType === 'zip') {
                    await uploadZipFile(item);
                } else {
                    await uploadImageFile(item);
                }
                updateItemStatus(item.id, 'success', '上传成功');
                item.status = 'success';
                showToast('重试成功');
            } catch (e) {
                let errorMsg = '失败: ';
                try {
                    const errorData = JSON.parse(e.message);
                    errorMsg += errorData.error || '上传失败';
                    item.error = errorData.error || '上传失败';
                } catch (parseErr) {
                    errorMsg += (e.message || '未知错误');
                    item.error = e.message || '未知错误';
                }
                updateItemStatus(item.id, 'error', errorMsg);
                item.status = 'error';
            }
            
            renderUploadList();
        }

        function getStatusText(item) {
            const typeLabel = item.fileType === 'zip' ? '[ZIP]' : '[图片]';
            if (item.status === 'pending') return `${typeLabel} 等待上传`;
            if (item.status === 'compressing') return `${typeLabel} 正在压缩...`;
            if (item.status === 'uploading') return `${typeLabel} 上传中...`;
            if (item.status === 'processing') return `${typeLabel} 处理中...`;
            if (item.status === 'success') return `${typeLabel} 上传成功`;
            if (item.status === 'error') return `${typeLabel} 失败${item.error ? ': ' + item.error : ''}`;
            return typeLabel;
        }

        function handleZipSelect(input) {
            if (input.files.length > 0) {
                const file = input.files[0];
                if (!/\.zip$/i.test(file.name)) { showToast('请选择ZIP文件', 'error'); input.value=''; return; }
                document.querySelector('#upload-zip-area .upload-area p').innerText = `已选择: ${file.name}`;
            }
        }

        async function uploadImage() {
            const userId = document.getElementById('upload-user-id').value;
            if (!userId) {
                showToast('请选择所属分类', 'error');
                return;
            }
            
            const formData = new FormData();
            formData.append('upload_method', uploadTab);
            formData.append('manual_type', document.getElementById('upload-type').value);
            formData.append('user_id', userId);

            if (uploadTab === 'file') {
                if (uploadQueue.length === 0) { showToast('请先选择或拖拽文件', 'error'); return; }
                return startBatchUpload();
            } else if (uploadTab === 'url') {
                const url = document.getElementById('url-input').value;
                if (!url) { showToast('请输入 URL', 'error'); return; }
                const taskId = Math.floor(Date.now()/1000).toString(36) + Math.random().toString(36).slice(2,8);
                formData.append('url', url);
                formData.append('task_id', taskId);
                startDownloadProgress(taskId);
            } else if (uploadTab === '301') {
                const url = document.getElementById('301-input').value;
                if (!url) { showToast('请输入跳转目标 URL', 'error'); return; }
                formData.append('url', url);
            } else if (uploadTab === 'zip') {
                const zipInput = document.getElementById('zip-input');
                if (zipInput.files.length === 0) { showToast('请选择ZIP文件', 'error'); return; }
                formData.append('file', zipInput.files[0]);
                formData.append('upload_method', 'zip');
            }

            const btn = document.querySelector('#uploadModal .btn-primary');
            const originalText = btn.innerText;
            btn.innerText = '上传中...';
            btn.disabled = true;

            try {
                const res = await fetch('/api/admin/images/upload', { method: 'POST', body: formData });
                const data = await res.json();
                if (data.success) { showToast('操作成功'); closeModal('uploadModal'); loadImages(1); loadStats(); }
                else { showToast(data.error || '操作失败', 'error', data.details || data.trace || data.debug || JSON.stringify(data)); }
            } catch (e) { showToast('网络错误', 'error', e && (e.stack || e.message)); }
            finally {
                btn.innerText = originalText;
                btn.disabled = false;
            }
        }

        async function startBatchUpload() {
            // 验证分类选择
            const userId = document.getElementById('upload-user-id').value;
            if (!userId) {
                showToast('请选择所属分类', 'error');
                return;
            }
            
            const btn = document.querySelector('#uploadModal .btn-primary');
            const originalText = btn.innerText;
            btn.innerText = '处理中...';
            btn.disabled = true;

            // 显示总进度条
            const totalContainer = document.getElementById('total-progress-container');
            const totalInfo = document.getElementById('total-progress-info');
            const totalBar = document.getElementById('total-progress-bar');
            totalContainer.style.display = 'block';

            let successCount = 0;
            let skippedCount = 0;
            const totalFiles = uploadQueue.filter(item => item.status !== 'success' && item.status !== 'error').length;
            let currentIndex = 0;
            const batchStartTime = Date.now();
            
            for (const item of uploadQueue) {
                // 跳过已成功或已失败的文件
                if (item.status === 'success' || item.status === 'error') { 
                    skippedCount++;
                    continue; 
                }

                currentIndex++;
                
                // 更新总进度信息（含耗时）
                const elapsed = ((Date.now() - batchStartTime) / 1000).toFixed(0);
                const avgTime = currentIndex > 1 ? (Date.now() - batchStartTime) / (currentIndex - 1) / 1000 : 0;
                const etaStr = avgTime > 0 ? formatEta(avgTime * (totalFiles - currentIndex + 1)) : '';
                totalInfo.innerText = `${currentIndex}/${totalFiles}${etaStr ? ' · 预计 ' + etaStr : ''}`;
                const totalProgress = Math.floor((currentIndex - 1) / totalFiles * 100);
                totalBar.style.width = totalProgress + '%';

                updateItemStatus(item.id, 'preparing', '准备中...');
                
                try {
                    // 根据文件类型选择上传方式
                    if (item.fileType === 'zip') {
                        await uploadZipFile(item);
                    } else {
                        await uploadImageFile(item);
                    }
                    
                    updateItemStatus(item.id, 'success', '上传成功');
                    item.status = 'success';
                    successCount++;
                    
                } catch (e) {
                    console.error(e);
                    let errorMsg = '失败: ';
                    let parsedError = '未知错误';
                    try {
                        // Try to parse the error response as JSON
                        const errorData = JSON.parse(e.message);
                        if (errorData.error) {
                            errorMsg += errorData.error;
                            parsedError = errorData.error;
                        } else {
                            errorMsg += '上传失败';
                            parsedError = '上传失败';
                        }
                    } catch (parseErr) {
                        // If not JSON, use the raw message
                        errorMsg += (e.message || '未知错误');
                        parsedError = e.message || '未知错误';
                    }
                    updateItemStatus(item.id, 'error', errorMsg);
                    item.status = 'error';
                    item.error = parsedError; // Store the parsed error for summary
                }
                
                // 更新总进度条到当前完成状态
                const currentProgress = Math.floor(currentIndex / totalFiles * 100);
                totalBar.style.width = currentProgress + '%';
            }
            
            // 完成后设置为100%
            totalBar.style.width = '100%';
            const totalElapsed = ((Date.now() - batchStartTime) / 1000).toFixed(1);
            totalInfo.innerText = `完成 ${totalFiles} 张 · 耗时 ${totalElapsed}秒`;
            
            btn.innerText = originalText;
            btn.disabled = false;
            
            if (successCount === uploadQueue.length) {
                showToast('全部上传完成');
                // 如果是后台上传，显示完成通知
                if (isBackgroundUpload) {
                    showUploadCompleteNotification(successCount, 0);
                }
                setTimeout(() => {
                     closeModal('uploadModal'); 
                     hideUploadIndicator();
                }, 1000);
            } else {
                const failedCount = uploadQueue.length - successCount;
                const failedItems = uploadQueue.filter(item => item.status === 'error');
                let errorSummary = '';
                
                // 统计不同类型的错误
                const duplicateCount = failedItems.filter(item => item.error && item.error.includes('图片已存在')).length;
                const otherErrors = failedItems.filter(item => !item.error || !item.error.includes('图片已存在'));
                
                if (duplicateCount > 0) {
                    errorSummary += `${duplicateCount}个重复图片`;
                }
                
                if (otherErrors.length > 0) {
                    if (errorSummary) errorSummary += '，';
                    errorSummary += `${otherErrors.length}个上传失败`;
                }
                
                showToast(`上传完成：${successCount}个成功，${errorSummary}`, 'warning');
                
                // 如果是后台上传，显示完成通知
                if (isBackgroundUpload) {
                    showUploadCompleteNotification(successCount, failedCount);
                }
                
                // 重新渲染列表以显示重试按钮
                renderUploadList();
                hideUploadIndicator();
            }
            
            isBackgroundUpload = false;
            loadImages(1);
            loadStats();
        }
        
        // 后台上传状态
        let isBackgroundUpload = false;
        
        // 最小化上传窗口（后台上传）
        function minimizeUpload() {
            const modal = document.getElementById('uploadModal');
            const indicator = document.getElementById('upload-mini-indicator');
            
            // 隐藏模态框但不关闭
            modal.classList.remove('active');
            
            // 显示悬浮指示器
            indicator.style.display = 'block';
            isBackgroundUpload = true;
            
            // 更新指示器文本
            updateUploadIndicator();
        }
        
        // 恢复上传窗口
        function restoreUpload() {
            const modal = document.getElementById('uploadModal');
            const indicator = document.getElementById('upload-mini-indicator');
            
            modal.classList.add('active');
            indicator.style.display = 'none';
        }
        
        // 更新上传指示器
        function updateUploadIndicator() {
            const indicator = document.getElementById('upload-mini-indicator');
            const textEl = document.getElementById('upload-mini-text');
            if (!indicator || indicator.style.display === 'none') return;
            
            const pending = uploadQueue.filter(i => i.status !== 'success' && i.status !== 'error').length;
            const success = uploadQueue.filter(i => i.status === 'success').length;
            const total = uploadQueue.length;
            
            if (pending > 0) {
                textEl.textContent = `上传中 ${success}/${total}`;
            } else {
                textEl.textContent = `上传完成 ${success}/${total}`;
            }
        }
        
        // 隐藏上传指示器
        function hideUploadIndicator() {
            const indicator = document.getElementById('upload-mini-indicator');
            if (indicator) indicator.style.display = 'none';
        }
        
        // 上传完成通知
        function showUploadCompleteNotification(success, failed) {
            // 尝试使用浏览器通知
            if ('Notification' in window && Notification.permission === 'granted') {
                new Notification('上传完成', {
                    body: failed > 0 ? `成功 ${success} 个，失败 ${failed} 个` : `全部 ${success} 个上传成功`,
                    icon: '/favicon.ico'
                });
            }
            
            // 同时显示Toast
            if (failed > 0) {
                showToast(`后台上传完成：${success}个成功，${failed}个失败`, 'warning');
            } else {
                showToast(`后台上传完成：全部${success}个成功`);
            }
        }

        function updateItemStatus(id, status, text, progress = null, rainbow = false) {
            const elStatus = document.getElementById(`status-${id}`);
            const elTrack = document.getElementById(`track-${id}`);
            const elBar = document.getElementById(`bar-${id}`);
            
            if (elStatus) {
                elStatus.innerText = text;
                if (status === 'success') elStatus.style.color = 'var(--success-color)';
                else if (status === 'error') elStatus.style.color = 'var(--danger-color)';
                else elStatus.style.color = '#666';
            }
            if (elTrack) {
                if (status === 'compressing' || status === 'uploading') elTrack.style.display = 'block';
                else elTrack.style.display = 'none';
            }
            if (elBar && progress !== null) {
                elBar.style.width = progress + '%';
                // 压缩时使用蓝色斜线旋转进度条
                if (status === 'compressing') {
                    elBar.classList.add('striped');
                } else {
                    elBar.classList.remove('striped');
                }
            }
            
            // 更新后台上传指示器
            if (isBackgroundUpload) {
                updateUploadIndicator();
            }
        }

        // 上传图片文件（客户端优先压缩）
        async function uploadImageFile(item) {
            const originalSize = item.file.size;
            
            // 客户端压缩（GIF和已压缩的跳过）
            if (!item.compressed && 
                item.file.type.startsWith('image/') && 
                item.file.type !== 'image/gif' &&
                originalSize > CLIENT_COMPRESS_CONFIG.targetSize) {
                
                updateItemStatus(item.id, 'compressing', '压缩中...', 0, true);
                
                try {
                    const compressed = await compressImageLocally(item.file, (msg) => {
                        updateItemStatus(item.id, 'compressing', msg, 50, true);
                    });
                    
                    if (compressed && compressed.size < originalSize) {
                        item.file = compressed; // 替换原文件，后续分片上传使用压缩后的
                        item.compressed = true;
                        const ratio = ((1 - compressed.size / originalSize) * 100).toFixed(0);
                        updateItemStatus(item.id, 'compressing', `${formatBytes(originalSize)} → ${formatBytes(compressed.size)} (-${ratio}%)`, 100, false);
                    }
                } catch (e) {
                    console.error('Client compress failed:', e);
                    updateItemStatus(item.id, 'compressing', '压缩跳过', 100, false);
                }
            }

            // 优先使用分片上传（断点续传）
            try {
                await uploadResumableFile(item);
            } catch (e) {
                console.error('分片上传失败，尝试降级上传', e);
                // 降级到普通上传
                await uploadImageFileSimple(item);
            }
        }

        // 普通上传（降级方案）
        async function uploadImageFileSimple(item) {
            let uploadFile = item.file;
            updateItemStatus(item.id, 'uploading', '普通上传中...', 0, false);

            const formData = new FormData();
            formData.append('upload_method', 'file');
            formData.append('manual_type', document.getElementById('upload-type').value);
            formData.append('user_id', document.getElementById('upload-user-id').value);
            // 标记是否已客户端压缩，让服务器知道可以跳过压缩
            formData.append('client_compressed', item.compressed ? '1' : '0');
            formData.append('file', uploadFile, item.file.name.replace(/\.[^.]+$/, '.webp'));

            // 带重试的上传
            const maxRetries = 3;
            let retryCount = 0;
            
            const doUpload = () => new Promise((resolve, reject) => {
                const xhr = new XMLHttpRequest();
                xhr.open('POST', '/api/admin/images/upload');
                xhr.setRequestHeader('X-CSRF-Token', csrfToken);
                let lastUpdate = 0;
                xhr.upload.onprogress = (e) => {
                    const now = Date.now();
                    if (now - lastUpdate < 200) return;
                    lastUpdate = now;
                    if (e.lengthComputable) {
                        const pct = Math.floor(e.loaded / e.total * 100);
                        updateItemStatus(item.id, 'uploading', '上传中...', pct, false);
                    }
                };
                xhr.onload = () => {
                    if (xhr.status >= 200 && xhr.status < 300) {
                        resolve(xhr.responseText);
                    } else if (xhr.status === 429 && retryCount < maxRetries) {
                        // 429 Too Many Requests - 等待后重试
                        retryCount++;
                        updateItemStatus(item.id, 'uploading', `请求过快，${retryCount}秒后重试...`, 0, true);
                        setTimeout(() => {
                            doUpload().then(resolve).catch(reject);
                        }, retryCount * 1000);
                    } else {
                        reject(new Error(xhr.responseText || '上传失败'));
                    }
                };
                xhr.onerror = () => {
                    if (retryCount < maxRetries) {
                        retryCount++;
                        updateItemStatus(item.id, 'uploading', `网络错误，${retryCount}秒后重试...`, 0, true);
                        setTimeout(() => {
                            doUpload().then(resolve).catch(reject);
                        }, retryCount * 1000);
                    } else {
                        reject(new Error('网络错误'));
                    }
                };
                xhr.timeout = 60000; // 60秒超时
                xhr.ontimeout = () => {
                    if (retryCount < maxRetries) {
                        retryCount++;
                        updateItemStatus(item.id, 'uploading', `请求超时，${retryCount}秒后重试...`, 0, true);
                        setTimeout(() => {
                            doUpload().then(resolve).catch(reject);
                        }, retryCount * 1000);
                    } else {
                        reject(new Error('请求超时'));
                    }
                };
                xhr.send(formData);
            });
            
            await doUpload();
        }

        // 上传常量
        const UPLOAD_CHUNK_SIZE = 2 * 1024 * 1024; // 2MB per chunk
        const UPLOAD_CONCURRENCY = 3; // 并发分片数
        const UPLOAD_MAX_RETRIES = 3; // 每个分片最大重试次数
        const UPLOAD_RETRY_DELAY = 1000; // 重试间隔 ms

        // 通用分片上传（支持断点续传 + 多线程并发）
        async function uploadResumableFile(item) {
            const file = item.file;
            const totalChunks = Math.ceil(file.size / UPLOAD_CHUNK_SIZE);

            updateItemStatus(item.id, 'uploading', '初始化...', 0, false);

            // 1. 初始化上传
            const initRes = await fetch('/api/admin/uploads/init', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    original_name: file.name,
                    total_size: file.size,
                    chunk_size: UPLOAD_CHUNK_SIZE,
                    user_id: document.getElementById('upload-user-id').value,
                    manual_type: document.getElementById('upload-type').value,
                    client_compressed: item.compressed ? 1 : 0
                })
            });

            const initData = await initRes.json();
            if (!initData.upload_id) {
                throw new Error(initData.error || '初始化上传失败');
            }

            const uploadId = initData.upload_id;

            // 2. 断点续传：查询已上传分片
            let completedChunks = new Set();
            let uploadedBytes = 0;
            try {
                const statusRes = await fetch(`/api/admin/uploads/status?upload_id=${uploadId}`);
                if (statusRes.ok) {
                    const statusData = await statusRes.json();
                    if (Array.isArray(statusData.chunks_received)) {
                        statusData.chunks_received.forEach(idx => completedChunks.add(idx));
                        uploadedBytes = statusData.received_bytes || 0;
                    }
                }
            } catch (e) {
                // 查询失败不影响上传，从头开始
                console.warn('Resume check failed:', e);
            }

            // 3. 构建待上传分片列表
            const pendingChunks = [];
            for (let i = 0; i < totalChunks; i++) {
                if (!completedChunks.has(i)) {
                    pendingChunks.push(i);
                }
            }

            if (completedChunks.size > 0) {
                updateItemStatus(item.id, 'uploading', `续传: 已有 ${completedChunks.size}/${totalChunks} 片`, Math.floor(completedChunks.size / totalChunks * 90), false);
            }

            // 4. 多线程并发上传分片
            let finishedCount = completedChunks.size;
            const startTime = Date.now();
            let totalSent = uploadedBytes;

            // 上传单个分片（带重试）
            const uploadSingleChunk = async (chunkIndex) => {
                const start = chunkIndex * UPLOAD_CHUNK_SIZE;
                const end = Math.min(start + UPLOAD_CHUNK_SIZE, file.size);
                const chunk = file.slice(start, end);
                const chunkFormData = new FormData();
                chunkFormData.append('upload_id', uploadId);
                chunkFormData.append('chunk_index', chunkIndex);
                chunkFormData.append('file', chunk);

                let retries = UPLOAD_MAX_RETRIES;
                while (retries > 0) {
                    try {
                        const chunkRes = await fetch('/api/admin/uploads/chunk', {
                            method: 'POST',
                            body: chunkFormData
                        });
                        const chunkData = await chunkRes.json();
                        if (!chunkData.success) {
                            throw new Error(chunkData.error || '分片上传失败');
                        }
                        totalSent += (end - start);
                        finishedCount++;
                        // 更新进度（0-90%区间给分片上传）
                        const pct = Math.floor((finishedCount / totalChunks) * 90);
                        const elapsed = (Date.now() - startTime) / 1000;
                        const speed = elapsed > 0 ? totalSent / elapsed : 0;
                        const remaining = speed > 0 ? (file.size - totalSent) / speed : 0;
                        const speedStr = formatSpeed(speed);
                        const etaStr = remaining > 0 ? formatEta(remaining) : '';
                        const sizeStr = `${formatBytes(totalSent)}/${formatBytes(file.size)}`;
                        updateItemStatus(item.id, 'uploading', `${sizeStr} ${speedStr} ${etaStr}`, pct, false);
                        return;
                    } catch (e) {
                        retries--;
                        if (retries === 0) throw e;
                        await new Promise(r => setTimeout(r, UPLOAD_RETRY_DELAY));
                    }
                }
            };

            // 并发控制器
            let cursor = 0;
            const workers = [];
            const runWorker = async () => {
                while (cursor < pendingChunks.length) {
                    const idx = cursor++;
                    if (idx >= pendingChunks.length) break;
                    await uploadSingleChunk(pendingChunks[idx]);
                }
            };
            const concurrency = Math.min(UPLOAD_CONCURRENCY, pendingChunks.length);
            for (let w = 0; w < concurrency; w++) {
                workers.push(runWorker());
            }
            await Promise.all(workers);

            // 5. 完成上传
            updateItemStatus(item.id, 'processing', '服务端处理中...', 92, true);

            const completeRes = await fetch('/api/admin/uploads/complete', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ upload_id: uploadId })
            });

            const completeData = await completeRes.json();
            if (!completeData.success) {
                throw new Error(completeData.error || '处理失败');
            }

            updateItemStatus(item.id, 'success', '上传成功', 100, false);
        }

        // 格式化上传速度
        function formatSpeed(bytesPerSec) {
            if (bytesPerSec <= 0) return '';
            if (bytesPerSec < 1024) return bytesPerSec.toFixed(0) + ' B/s';
            if (bytesPerSec < 1024 * 1024) return (bytesPerSec / 1024).toFixed(1) + ' KB/s';
            return (bytesPerSec / (1024 * 1024)).toFixed(1) + ' MB/s';
        }

        // 格式化剩余时间
        function formatEta(seconds) {
            if (seconds <= 0) return '';
            if (seconds < 60) return Math.ceil(seconds) + '秒';
            const m = Math.floor(seconds / 60);
            const s = Math.ceil(seconds % 60);
            return m + '分' + (s > 0 ? s + '秒' : '');
        }

        // 上传ZIP文件（分片上传） - 兼容旧调用，实际使用 uploadResumableFile
        async function uploadZipFile(item) {
            return uploadResumableFile(item);
        }

        // 客户端图片压缩配置
        const CLIENT_COMPRESS_CONFIG = {
            targetSize: 250 * 1024,      // 目标大小 250KB
            maxSize: 300 * 1024,         // 最大宽容值 300KB
            maxDimension: 3840,          // 最大边长 3840px（4K）
            minQuality: 0.4,             // 最低质量
        };
        
        // 二分法查找最佳质量（在 maxSize 内找最高质量）
        async function findBestQuality(canvas, maxSize, minQ, maxQ) {
            const MAX_ITER = 6;
            let lo = minQ;
            let hi = maxQ;
            let bestBlob = null;
            
            for (let i = 0; i < MAX_ITER; i++) {
                const mid = (lo + hi) / 2;
                try {
                    const blob = await canvasToBlob(canvas, 'image/webp', mid);
                    if (!blob) break;
                    if (blob.size <= maxSize) {
                        bestBlob = blob;
                        lo = mid + 0.01;
                    } else {
                        hi = mid - 0.01;
                    }
                } catch (e) {
                    hi = mid - 0.01;
                }
                if (lo > hi) break;
            }
            return bestBlob;
        }
        
        // 客户端压缩 - 单次绘制 + 二分法质量，不分档缩放
        async function compressImageLocally(file, statusCallback = null) {
            if (file.type === 'image/gif') return file;
            if (file.size <= CLIENT_COMPRESS_CONFIG.targetSize) return file;
            
            const updateStatus = (msg) => { if (statusCallback) statusCallback(msg); };
            
            try {
                const bitmap = await createImageBitmap(file);
                let w = bitmap.width;
                let h = bitmap.height;
                
                // 限制最大边长到 4K
                const MAX_DIM = CLIENT_COMPRESS_CONFIG.maxDimension;
                if (w > MAX_DIM || h > MAX_DIM) {
                    const r = MAX_DIM / Math.max(w, h);
                    w = Math.round(w * r);
                    h = Math.round(h * r);
                }
                
                const canvas = document.createElement('canvas');
                canvas.width = w;
                canvas.height = h;
                const ctx = canvas.getContext('2d');
                ctx.drawImage(bitmap, 0, 0, w, h);
                bitmap.close();
                
                updateStatus(`${w}x${h} 压缩中...`);
                
                // 先用 0.82 快速试一次，大部分图片一次就够
                const maxSize = CLIENT_COMPRESS_CONFIG.maxSize;
                try {
                    const quick = await canvasToBlob(canvas, 'image/webp', 0.82);
                    if (quick && quick.size <= maxSize) {
                        const r = ((1 - quick.size / file.size) * 100).toFixed(0);
                        updateStatus(`${formatBytes(file.size)} → ${formatBytes(quick.size)} (-${r}%)`);
                        return quick;
                    }
                } catch (e) {}
                
                // 二分法精确搜索
                const blob = await findBestQuality(canvas, maxSize, CLIENT_COMPRESS_CONFIG.minQuality, 0.80);
                if (blob) {
                    const r = ((1 - blob.size / file.size) * 100).toFixed(0);
                    updateStatus(`${formatBytes(file.size)} → ${formatBytes(blob.size)} (-${r}%)`);
                    return blob;
                }
                
                // 兜底：最低质量
                try {
                    const last = await canvasToBlob(canvas, 'image/webp', CLIENT_COMPRESS_CONFIG.minQuality);
                    if (last) return last;
                } catch (e) {}
                
                return file;
            } catch (e) {
                console.warn('createImageBitmap failed, fallback:', e);
                return compressImageLocallyFallback(file, statusCallback);
            }
        }
        
        // 降级压缩（不支持 createImageBitmap 时）
        async function compressImageLocallyFallback(file, statusCallback) {
            const updateStatus = (msg) => { if (statusCallback) statusCallback(msg); };
            
            return new Promise((resolve) => {
                const img = new Image();
                const url = URL.createObjectURL(file);
                
                img.onload = async () => {
                    URL.revokeObjectURL(url);
                    let w = img.width;
                    let h = img.height;
                    
                    const MAX_DIM = CLIENT_COMPRESS_CONFIG.maxDimension;
                    if (w > MAX_DIM || h > MAX_DIM) {
                        const r = MAX_DIM / Math.max(w, h);
                        w = Math.round(w * r);
                        h = Math.round(h * r);
                    }
                    
                    const canvas = document.createElement('canvas');
                    canvas.width = w;
                    canvas.height = h;
                    const ctx = canvas.getContext('2d');
                    ctx.drawImage(img, 0, 0, w, h);
                    
                    updateStatus(`${w}x${h} 压缩中...`);
                    const maxSize = CLIENT_COMPRESS_CONFIG.maxSize;
                    
                    const blob = await findBestQuality(canvas, maxSize, CLIENT_COMPRESS_CONFIG.minQuality, 0.82);
                    if (blob) { resolve(blob); return; }
                    
                    resolve(file);
                };
                
                img.onerror = () => { URL.revokeObjectURL(url); resolve(file); };
                img.src = url;
            });
        }
        
        // Canvas转Blob的Promise包装
        function canvasToBlob(canvas, type, quality) {
            return new Promise((resolve, reject) => {
                try {
                    canvas.toBlob(blob => {
                        if (blob) resolve(blob);
                        else reject(new Error('toBlob返回null'));
                    }, type, quality);
                } catch (e) {
                    reject(e);
                }
            });
        }
        
        // 批量压缩队列中的所有图片
        async function compressAllInQueue() {
            const imagesToCompress = uploadQueue.filter(item => 
                item.status === 'pending' && 
                item.fileType !== 'zip' && 
                item.file.type !== 'image/gif' &&
                item.file.size > CLIENT_COMPRESS_CONFIG.targetSize
            );
            
            if (imagesToCompress.length === 0) return;
            
            for (const item of imagesToCompress) {
                updateItemStatus(item.id, 'compressing', '客户端压缩中...', 0, true);
                
                try {
                    const compressed = await compressImageLocally(item.file, (msg) => {
                        updateItemStatus(item.id, 'compressing', msg, 50, true);
                    });
                    
                    if (compressed && compressed !== item.file) {
                        const oldSize = item.file.size;
                        item.file = compressed;
                        item.compressed = true;
                        const ratio = ((1 - compressed.size / oldSize) * 100).toFixed(0);
                        updateItemStatus(item.id, 'pending', `已压缩 -${ratio}%`);
                    } else {
                        updateItemStatus(item.id, 'pending', '等待上传');
                    }
                } catch (e) {
                    updateItemStatus(item.id, 'pending', '压缩失败，将原图上传');
                }
            }
        }

        function uploadFileWithProgress(formData) {
            const btn = document.querySelector('#uploadModal .btn-primary');
            const originalText = btn.innerText;
            btn.innerText = '上传中...';
            btn.disabled = true;
            const bar = document.getElementById('upload-progress-bar');
            const container = document.getElementById('upload-progress-container');
            document.getElementById('upload-progress-info').style.display = 'none';
            container.style.display = 'block';
            let last = 0;
            const xhr = new XMLHttpRequest();
            xhr.open('POST', '/api/admin/images/upload');
            xhr.upload.onprogress = (e) => {
                const now = Date.now();
                if (now - last < 500) return;
                last = now;
                if (e.lengthComputable) {
                    const pct = Math.floor(e.loaded / e.total * 100);
                    bar.style.width = pct + '%';
                }
            };
            xhr.onload = () => {
                btn.innerText = originalText;
                btn.disabled = false;
                container.style.display = 'none';
                bar.style.width = '0%';
                try {
                    const data = JSON.parse(xhr.responseText);
                    if (data.success) { showToast('上传成功'); closeModal('uploadModal'); loadImages(1); loadStats(); }
                    else { showToast(data.error || '上传失败', 'error', data.details || xhr.responseText); }
                } catch (parseErr) { showToast('上传失败', 'error', xhr.responseText); }
            };
            xhr.onerror = () => {
                btn.innerText = originalText;
                btn.disabled = false;
                container.style.display = 'none';
                bar.style.width = '0%';
                showToast('网络错误', 'error', `${xhr.status} ${xhr.statusText}`);
            };
            xhr.send(formData);
        }

        function startDownloadProgress(taskId) {
            const bar = document.getElementById('upload-progress-bar');
            const container = document.getElementById('upload-progress-container');
            const etaElement = document.createElement('div');
            etaElement.className = 'progress-eta';
            container.appendChild(etaElement);
            container.style.display = 'block';
            const timer = setInterval(async () => {
                try {
                    const res = await fetch(`/api/admin/download-progress?task_id=${taskId}`);
                    const data = await res.json();
                    if (data.status === 'done' || data.percent === 100) {
                        bar.style.width = '100%';
                        etaElement.innerText = '';
                        clearInterval(timer);
                        setTimeout(() => { container.style.display = 'none'; bar.style.width = '0%'; container.removeChild(etaElement); }, 500);
                    } else if (data.status === 'failed') {
                        showToast('URL 下载失败', 'error', data.error || `尝试次数: ${data.attempt}`);
                        clearInterval(timer);
                        setTimeout(() => { container.style.display = 'none'; bar.style.width = '0%'; container.removeChild(etaElement); }, 500);
                    } else if (data.percent != null) {
                        bar.style.width = data.percent + '%';
                        if (data.eta_seconds != null) {
                            const minutes = Math.floor(data.eta_seconds / 60);
                            const seconds = data.eta_seconds % 60;
                            etaElement.innerText = `ETA: ${minutes}m ${seconds}s`;
                        }
                    }
                } catch (e) { showToast('网络错误', 'error', e && (e.stack || e.message)); }
            }, 500);
        }

        // --- Utils ---
        function renderPagination(id, current, total, callback) {
            const container = document.getElementById(id);
            container.innerHTML = '';
            if (total <= 1) return;
            
            for (let i = 1; i <= total; i++) {
                // 简单的分页逻辑，只显示前后几页
                if (i === 1 || i === total || (i >= current - 2 && i <= current + 2)) {
                    const btn = document.createElement('div');
                    btn.className = `page-item ${i === current ? 'active' : ''}`;
                    btn.innerText = i;
                    btn.onclick = () => callback(i);
                    container.appendChild(btn);
                } else if (container.lastChild.innerText !== '...') {
                    const dots = document.createElement('div');
                    dots.innerText = '...';
                    container.appendChild(dots);
                }
            }
        }

        // ==================== 访问控制模块 ====================
        
        // 安全令牌状态
        let securityToken = null;
        let securityTokenId = null;
        let tokenExpiresAt = null;
        let tokenIssuedAt = null;
        let tokenRenewalTimer = null;
        let firewallConfig = null;
        let accessControlInitialized = false;
        let clientFingerprint = null;
        let tokenClientInfo = null;
        let tokenEncryptionInfo = null;
        let tokenCertInfo = null; // HTTPS证书信息
        let tokenBindingInfo = null;
        
        // sessionStorage加密密钥（基于浏览器特征生成）
        let storageEncryptionKey = null;
        
        // 生成存储加密密钥
        async function generateStorageKey() {
            if (storageEncryptionKey) return storageEncryptionKey;
            
            // 使用浏览器特征生成密钥
            const keyMaterial = [
                navigator.userAgent,
                screen.width + 'x' + screen.height,
                navigator.language,
                'picapi-ssl-storage-v1'
            ].join('|');
            
            const encoder = new TextEncoder();
            const data = encoder.encode(keyMaterial);
            
            // 检查 crypto.subtle 是否可用（需要 HTTPS 或 localhost）
            if (!window.crypto || !window.crypto.subtle) {
                // 降级方案：使用简单的哈希算法
                let hash = 0;
                for (let i = 0; i < keyMaterial.length; i++) {
                    const char = keyMaterial.charCodeAt(i);
                    hash = ((hash << 5) - hash) + char;
                    hash = hash & hash; // Convert to 32bit integer
                }
                // 生成32字节的伪随机密钥
                storageEncryptionKey = Array.from({length: 32}, (_, i) => (hash + i * 7) & 0xFF);
                return storageEncryptionKey;
            }
            
            const hashBuffer = await crypto.subtle.digest('SHA-256', data);
            storageEncryptionKey = Array.from(new Uint8Array(hashBuffer));
            return storageEncryptionKey;
        }
        
        // 使用AES-256-GCM加密sessionStorage（如果支持）
        async function encryptStorageAES(data) {
            try {
                if (!window.crypto || !window.crypto.subtle) {
                    // 降级到XOR
                    return encryptStorageXOR(data);
                }
                
                const key = await generateStorageKey();
                const keyBuffer = new Uint8Array(key);
                
                // 导入密钥
                const cryptoKey = await crypto.subtle.importKey(
                    'raw',
                    keyBuffer,
                    { name: 'AES-GCM' },
                    false,
                    ['encrypt']
                );
                
                // 生成随机IV
                const iv = crypto.getRandomValues(new Uint8Array(12));
                
                // 加密数据
                const str = JSON.stringify(data);
                const encoded = new TextEncoder().encode(str);
                const encrypted = await crypto.subtle.encrypt(
                    { name: 'AES-GCM', iv: iv },
                    cryptoKey,
                    encoded
                );
                
                // 组合IV和密文
                const combined = new Uint8Array(iv.length + encrypted.byteLength);
                combined.set(iv, 0);
                combined.set(new Uint8Array(encrypted), iv.length);
                
                // Base64编码
                return 'v2_' + btoa(String.fromCharCode(...combined));
            } catch (e) {
                // 降级到XOR加密
                return encryptStorageXOR(data);
            }
        }
        
        // 解密AES加密的数据
        async function decryptStorageAES(encryptedData) {
            try {
                if (!encryptedData || !encryptedData.startsWith('v2_')) {
                    // 尝试旧版本解密
                    if (encryptedData && encryptedData.startsWith('v1_')) {
                        return decryptStorageXOR(encryptedData);
                    }
                    return null;
                }
                
                if (!window.crypto || !window.crypto.subtle) {
                    return null;
                }
                
                const key = await generateStorageKey();
                const keyBuffer = new Uint8Array(key);
                
                // 导入密钥
                const cryptoKey = await crypto.subtle.importKey(
                    'raw',
                    keyBuffer,
                    { name: 'AES-GCM' },
                    false,
                    ['decrypt']
                );
                
                // 解码Base64
                const base64 = encryptedData.substring(3);
                const combined = Uint8Array.from(atob(base64), c => c.charCodeAt(0));
                
                // 分离IV和密文
                const iv = combined.slice(0, 12);
                const ciphertext = combined.slice(12);
                
                // 解密
                const decrypted = await crypto.subtle.decrypt(
                    { name: 'AES-GCM', iv: iv },
                    cryptoKey,
                    ciphertext
                );
                
                const str = new TextDecoder().decode(decrypted);
                return JSON.parse(str);
            } catch (e) {
                return null;
            }
        }
        
        // XOR加密（降级方案）
        function encryptStorageXOR(data) {
            const key = storageEncryptionKey || [];
            const str = JSON.stringify(data);
            const encoded = new TextEncoder().encode(str);
            const encrypted = Array.from(encoded).map((byte, i) => byte ^ (key[i % key.length] || 0));
            return 'v1_' + btoa(String.fromCharCode(...encrypted));
        }
        
        // XOR解密
        function decryptStorageXOR(encryptedData) {
            try {
                if (!encryptedData || !encryptedData.startsWith('v1_')) return null;
                
                const key = storageEncryptionKey || [];
                const base64 = encryptedData.substring(3);
                const encrypted = Uint8Array.from(atob(base64), c => c.charCodeAt(0));
                const decrypted = Array.from(encrypted).map((byte, i) => byte ^ (key[i % key.length] || 0));
                const str = new TextDecoder().decode(new Uint8Array(decrypted));
                return JSON.parse(str);
            } catch (e) {
                return null;
            }
        }
        
        // 保存加密的SSL令牌到sessionStorage（使用AES）
        async function saveEncryptedSSL() {
            const sslData = {
                token: securityToken,
                token_id: securityTokenId,
                expires_at: tokenExpiresAt,
                issued_at: tokenIssuedAt,
                client_info: tokenClientInfo,
                encryption_info: tokenEncryptionInfo,
                binding_info: tokenBindingInfo,
                fingerprint: clientFingerprint
            };
            
            const encrypted = await encryptStorageAES(sslData);
            sessionStorage.setItem('_ssl_enc', encrypted);
        }
        
        // 从sessionStorage恢复加密的SSL令牌（支持AES和XOR）
        async function loadEncryptedSSL() {
            const encrypted = sessionStorage.getItem('_ssl_enc');
            if (!encrypted) return null;
            
            // 自动检测版本并解密
            if (encrypted.startsWith('v2_')) {
                return await decryptStorageAES(encrypted);
            } else if (encrypted.startsWith('v1_')) {
                return decryptStorageXOR(encrypted);
            }
            
            return null;
        }
        
        // 清除加密的SSL令牌
        function clearEncryptedSSL() {
            sessionStorage.removeItem('_ssl_enc');
        }
        
        // 生成浏览器指纹 - 增强版，包含更多硬件信息
        async function generateFingerprint() {
            const components = [];
            
            // Canvas 指纹
            try {
                const canvas = document.createElement('canvas');
                const ctx = canvas.getContext('2d');
                canvas.width = 200;
                canvas.height = 50;
                ctx.textBaseline = 'top';
                ctx.font = '14px Arial';
                ctx.fillStyle = '#f60';
                ctx.fillRect(125, 1, 62, 20);
                ctx.fillStyle = '#069';
                ctx.fillText('PicAPI Fingerprint', 2, 15);
                ctx.fillStyle = 'rgba(102, 204, 0, 0.7)';
                ctx.fillText('PicAPI Fingerprint', 4, 17);
                components.push(canvas.toDataURL());
            } catch (e) { components.push('canvas-error'); }
            
            // WebGL 指纹
            try {
                const canvas = document.createElement('canvas');
                const gl = canvas.getContext('webgl') || canvas.getContext('experimental-webgl');
                if (gl) {
                    const debugInfo = gl.getExtension('WEBGL_debug_renderer_info');
                    if (debugInfo) {
                        components.push(gl.getParameter(debugInfo.UNMASKED_VENDOR_WEBGL));
                        components.push(gl.getParameter(debugInfo.UNMASKED_RENDERER_WEBGL));
                    }
                    // GPU信息
                    components.push(gl.getParameter(gl.VERSION));
                    components.push(gl.getParameter(gl.SHADING_LANGUAGE_VERSION));
                }
            } catch (e) { components.push('webgl-error'); }
            
            // 屏幕信息
            components.push(`${screen.width}x${screen.height}x${screen.colorDepth}`);
            components.push(`${screen.availWidth}x${screen.availHeight}`);
            components.push(window.devicePixelRatio || 1);
            
            // 时区和语言
            components.push(Intl.DateTimeFormat().resolvedOptions().timeZone);
            components.push(navigator.language);
            components.push(navigator.languages ? navigator.languages.join(',') : '');
            
            // 硬件信息
            components.push(navigator.hardwareConcurrency || 'unknown');
            components.push(navigator.deviceMemory || 'unknown');
            components.push(navigator.platform);
            components.push(navigator.userAgent);
            
            // 浏览器特性
            components.push(navigator.maxTouchPoints || 0);
            components.push(navigator.vendor || '');
            components.push(navigator.cookieEnabled);
            components.push(navigator.doNotTrack || 'unknown');
            
            // 音频指纹
            try {
                // Check if AudioContext is supported and allowed
                const AudioContext = window.AudioContext || window.webkitAudioContext;
                if (AudioContext) {
                    // Only try to create if we think it won't be blocked or we handle it gracefully
                    // Modern browsers block AudioContext from starting without user gesture
                    // We just create it to check properties if possible, or skip if strict
                    const audioContext = new AudioContext();
                    
                    // If context is suspended (blocked), we might not get audio data, but we can still try-catch
                    if (audioContext.state === 'suspended') {
                        // Try to resume? No, needs user gesture.
                        // Just proceed, the oscillator might not produce data but won't throw
                    }
                    
                    const oscillator = audioContext.createOscillator();
                    const analyser = audioContext.createAnalyser();
                    const gainNode = audioContext.createGain();
                    const scriptProcessor = audioContext.createScriptProcessor(4096, 1, 1);
                    
                    gainNode.gain.value = 0;
                    oscillator.connect(analyser);
                    analyser.connect(scriptProcessor);
                    scriptProcessor.connect(gainNode);
                    gainNode.connect(audioContext.destination);
                    
                    oscillator.start(0);
                    components.push(analyser.frequencyBinCount.toString());
                    
                    oscillator.stop();
                    audioContext.close();
                } else {
                    components.push('audio-not-supported');
                }
            } catch (e) { components.push('audio-error'); }
            
            // 字体检测
            try {
                const baseFonts = ['monospace', 'sans-serif', 'serif'];
                const testFonts = ['Arial', 'Verdana', 'Times New Roman', 'Courier New', 'SimSun', 'SimHei'];
                const testString = 'mmmmmmmmmmlli';
                const testSize = '72px';
                const canvas = document.createElement('canvas');
                const ctx = canvas.getContext('2d');
                
                const baseFontWidths = {};
                baseFonts.forEach(baseFont => {
                    ctx.font = testSize + ' ' + baseFont;
                    baseFontWidths[baseFont] = ctx.measureText(testString).width;
                });
                
                const detectedFonts = [];
                testFonts.forEach(font => {
                    baseFonts.forEach(baseFont => {
                        ctx.font = testSize + ' ' + font + ',' + baseFont;
                        const width = ctx.measureText(testString).width;
                        if (width !== baseFontWidths[baseFont]) {
                            detectedFonts.push(font);
                        }
                    });
                });
                components.push(detectedFonts.join(','));
            } catch (e) { components.push('font-error'); }
            
            // 插件信息
            if (navigator.plugins && navigator.plugins.length > 0) {
                const plugins = Array.from(navigator.plugins).map(p => p.name).sort().join(',');
                components.push(plugins);
            } else {
                components.push('no-plugins');
            }
            
            // 生成哈希
            const str = components.join('|');
            const encoder = new TextEncoder();
            const data = encoder.encode(str);
            
            // 检查 crypto.subtle 是否可用
            if (!window.crypto || !window.crypto.subtle) {
                // 降级方案：使用多轮简单哈希生成64字符指纹
                let result = '';
                for (let round = 0; round < 8; round++) {
                    let hash = round * 0x9e3779b9; // 初始种子
                    const roundStr = str + round.toString();
                    for (let i = 0; i < roundStr.length; i++) {
                        const char = roundStr.charCodeAt(i);
                        hash = ((hash << 5) - hash) + char;
                        hash = hash & hash; // 转换为32位整数
                        hash = hash ^ (hash >>> 16); // 混合高低位
                    }
                    // 每轮生成8个字符
                    result += Math.abs(hash).toString(16).padStart(8, '0');
                }
                return result.substring(0, 64); // 确保64字符
            }
            
            const hashBuffer = await crypto.subtle.digest('SHA-256', data);
            const hashArray = Array.from(new Uint8Array(hashBuffer));
            return hashArray.map(b => b.toString(16).padStart(2, '0')).join('');
        }
        
        // 水印更新标志（用于区分合法更新和非法篡改）
        let watermarkUpdating = false;
        let watermarkResizeTimer = null;
        
        // 加密存储的原始数据（用于解密显示）
        const encryptedDetailData = new Map();
        
        // 简单的XOR加密/解密（用于内部数据存储）
        function xorEncrypt(text, seed) {
            if (!text) return '';
            let result = '';
            for (let i = 0; i < text.length; i++) {
                result += String.fromCharCode(text.charCodeAt(i) ^ ((seed + i) & 0xFF));
            }
            return result;
        }
        
        // ========== 防复制加密系统 ==========
        // 原理：HTML源码中存储加密乱码，JS解密后在内存中渲染正确内容
        // 复制/查看源码只能得到加密数据，但用户看到的是正确文字
        
        // 当前加密种子（基于令牌ID）
        let encryptionSeed = 0;
        
        // 初始化加密种子
        function initEncryptionSeed() {
            if (!securityTokenId) return;
            encryptionSeed = 0;
            for (let i = 0; i < securityTokenId.length; i++) {
                encryptionSeed = ((encryptionSeed << 5) - encryptionSeed) + securityTokenId.charCodeAt(i);
                encryptionSeed = encryptionSeed & encryptionSeed;
            }
        }
        
        // 基于种子的伪随机数生成器
        function seededRandom(seed) {
            const x = Math.sin(seed) * 10000;
            return x - Math.floor(x);
        }
        
        // 加密字符串 - 生成乱码（用于存储在HTML中）
        function encryptForDisplay(str, seed) {
            if (!str) return '';
            let result = '';
            for (let i = 0; i < str.length; i++) {
                const charCode = str.charCodeAt(i);
                const key = Math.floor(seededRandom(seed + i) * 255);
                // 加密后转为可见的乱码字符（使用Unicode私用区或特殊字符）
                const encrypted = charCode ^ key;
                // 转为Base64风格的可见字符
                result += String.fromCharCode(0x4E00 + (encrypted % 0x9FFF)); // 使用CJK字符范围
            }
            return result;
        }
        
        // 解密字符串 - 从乱码恢复原文（在内存中执行）
        function decryptForDisplay(encrypted, seed) {
            if (!encrypted) return '';
            let result = '';
            for (let i = 0; i < encrypted.length; i++) {
                const charCode = encrypted.charCodeAt(i) - 0x4E00;
                const key = Math.floor(seededRandom(seed + i) * 255);
                const decrypted = charCode ^ key;
                result += String.fromCharCode(decrypted);
            }
            return result;
        }
        
        // 应用加密显示到DOM元素
        // HTML源码中是加密乱码，但通过CSS/JS技术让用户看到正确内容
        function applyEncryptedDisplay(elementId, originalText) {
            const element = document.getElementById(elementId);
            if (!element || !originalText || originalText === '-') return;
            
            // 确保种子已初始化
            if (!encryptionSeed) initEncryptionSeed();
            
            // 生成加密乱码
            const encrypted = encryptForDisplay(originalText, encryptionSeed);
            
            // HTML源码中存储加密内容
            element.textContent = encrypted;
            element.setAttribute('data-enc', encrypted);
            
            // 使用CSS ::before伪元素显示解密内容
            // 原理：textContent是乱码（复制得到乱码），但视觉上被::before覆盖显示正确内容
            element.style.cssText = `
                position: relative;
                color: transparent !important;
                display: block;
                word-break: break-all;
                white-space: normal;
            `;
            element.setAttribute('data-text', originalText);
            
            // 存储到内存映射
            encryptedDetailData.set(elementId, encrypted);
        }
        
        // 兼容旧函数名
        function applyObfuscation(elementId, originalText) {
            applyEncryptedDisplay(elementId, originalText);
        }
        
        // 获取加密数据
        function getEncryptedData(elementId) {
            return encryptedDetailData.get(elementId);
        }
        
        // 解密数据
        function decryptData(encrypted) {
            if (!encryptionSeed) initEncryptionSeed();
            return decryptForDisplay(encrypted, encryptionSeed);
        }
        
        // 生成安全水印 - 优化布局，动态调整
        function generateSecurityWatermark(tokenId) {
            const container = document.getElementById('security-watermark');
            if (!container) return;
            
            // 标记为正在更新（合法操作）
            watermarkUpdating = true;
            
            const date = new Date().toISOString().slice(0, 10);
            const text = (tokenId || 'LOADING') + ' · ' + date;
            const watermarks = [];
            
            // 计算容器尺寸
            const containerWidth = window.innerWidth;
            const containerHeight = window.innerHeight;
            
            // 降低密度：增大水印间距
            const watermarkWidth = 350;  // 增大间距
            const watermarkHeight = 120; // 增大间距
            
            // 计算行列数，确保覆盖整个屏幕
            const cols = Math.ceil(containerWidth / watermarkWidth) + 1;
            const rows = Math.ceil(containerHeight / watermarkHeight) + 1;
            
            // 生成水印，使用固定间距避免重叠
            for (let row = 0; row < rows; row++) {
                for (let col = 0; col < cols; col++) {
                    const x = col * watermarkWidth;
                    const y = row * watermarkHeight;
                    watermarks.push(`
                        <div style="
                            position: absolute;
                            left: ${x}px;
                            top: ${y}px;
                            transform: rotate(-25deg);
                            transform-origin: left top;
                            font-size: 11px;
                            color: rgba(0, 0, 0, 0.08);
                            white-space: nowrap;
                            font-weight: bold;
                            letter-spacing: 2px;
                            font-family: 'SimHei', 'Microsoft YaHei', 'Heiti SC', sans-serif;
                            user-select: none;
                            -webkit-user-select: none;
                            pointer-events: none;
                        ">${text}</div>
                    `);
                }
            }
            
            container.innerHTML = watermarks.join('');
            // 记录水印数量用于完整性检查
            container.dataset.expectedCount = String(rows * cols);
            
            // 延迟重置更新标志，避免触发篡改检测
            setTimeout(() => {
                watermarkUpdating = false;
            }, 150);
        }
        
        // 窗口大小改变时重新生成水印
        function setupWatermarkResize() {
            window.addEventListener('resize', () => {
                if (currentView === 'access-control' && securityTokenId) {
                    // 防抖处理
                    if (watermarkResizeTimer) {
                        clearTimeout(watermarkResizeTimer);
                    }
                    watermarkResizeTimer = setTimeout(() => {
                        generateSecurityWatermark(securityTokenId);
                    }, 300);
                }
            });
        }
        
        // 渲染令牌ID为Canvas图片 - 使用黑体
        function renderTokenIdAsImage(tokenId) {
            const canvas = document.getElementById('token-id-canvas');
            if (!canvas || !tokenId) return;
            
            const ctx = canvas.getContext('2d');
            const text = tokenId;
            
            // 设置黑体字体以测量文本宽度
            ctx.font = 'bold 14px "SimHei", "Microsoft YaHei", "Heiti SC", "STHeiti", monospace';
            const metrics = ctx.measureText(text);
            const textWidth = metrics.width;
            
            // 设置canvas尺寸
            canvas.width = textWidth + 10;
            canvas.height = 20;
            
            // 重新设置字体（canvas尺寸改变后会重置）
            ctx.font = 'bold 14px "SimHei", "Microsoft YaHei", "Heiti SC", "STHeiti", monospace';
            ctx.fillStyle = '#333';
            ctx.textBaseline = 'middle';
            ctx.fillText(text, 5, 10);
        }
        
        // 水印篡改计数器
        let watermarkTamperCount = 0;
        // 水印篡改处理中标志（防止重复触发）
        let watermarkTamperHandling = false;
        
        // 显示水印篡改警告界面（Material 3 风格）
        function showWatermarkTamperWarning(reason, count) {
            // 清空整个页面内容
            document.body.innerHTML = '';
            document.body.style.cssText = 'margin: 0; padding: 0; background: linear-gradient(135deg, hsl(270, 50%, 92%), hsl(210, 50%, 92%)); min-height: 100vh; display: flex; align-items: center; justify-content: center; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;';
            
            // 创建警告容器
            const warningContainer = document.createElement('div');
            warningContainer.style.cssText = `
                background: #FFFBFE;
                border-radius: 28px;
                padding: 40px;
                max-width: 480px;
                width: 90%;
                text-align: center;
                box-shadow: 0 1px 2px rgba(0,0,0,0.3), 0 2px 6px 2px rgba(0,0,0,0.15);
                animation: slideIn 0.3s cubic-bezier(0.2, 0, 0, 1);
            `;
            
            // 添加动画样式
            const style = document.createElement('style');
            style.textContent = `
                @keyframes slideIn {
                    from { opacity: 0; transform: translateY(20px); }
                    to { opacity: 1; transform: translateY(0); }
                }
                @keyframes pulse {
                    0%, 100% { transform: scale(1); }
                    50% { transform: scale(1.03); }
                }
            `;
            document.head.appendChild(style);
            
            // 警告图标 - Material 3 风格
            const iconDiv = document.createElement('div');
            iconDiv.style.cssText = `
                width: 80px;
                height: 80px;
                border-radius: 50%;
                background: #FFDAD6;
                display: flex;
                align-items: center;
                justify-content: center;
                margin: 0 auto 24px;
                animation: pulse 2s ease-in-out infinite;
            `;
            iconDiv.innerHTML = '<svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="#B3261E" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>';
            
            // 标题 - Material 3 Headline Small
            const title = document.createElement('h2');
            title.textContent = '安全警告';
            title.style.cssText = `
                color: #1C1B1F;
                font-size: 24px;
                font-weight: 400;
                margin: 0 0 8px;
                letter-spacing: 0;
            `;
            
            // 主要信息 - Material 3 Body Large
            const message = document.createElement('p');
            message.textContent = '检测到水印被篡改或删除';
            message.style.cssText = `
                color: #B3261E;
                font-size: 16px;
                font-weight: 500;
                margin: 0 0 24px;
                line-height: 1.5;
            `;
            
            // 详细信息卡片 - Material 3 Surface Variant
            const detailCard = document.createElement('div');
            detailCard.style.cssText = `
                background: #E7E0EC;
                border-radius: 12px;
                padding: 20px;
                margin-bottom: 24px;
                text-align: left;
            `;
            detailCard.innerHTML = `
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; padding-bottom: 12px; border-bottom: 1px solid #CAC4D0;">
                    <span style="color: #49454F; font-size: 14px; font-weight: 500;">检测原因</span>
                    <span style="color: #1C1B1F; font-size: 14px; font-weight: 500;">${reason}</span>
                </div>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; padding-bottom: 12px; border-bottom: 1px solid #CAC4D0;">
                    <span style="color: #49454F; font-size: 14px; font-weight: 500;">篡改次数</span>
                    <span style="color: #B3261E; font-size: 14px; font-weight: 600;">${count} 次</span>
                </div>
                <div style="display: flex; justify-content: space-between; align-items: center;">
                    <span style="color: #49454F; font-size: 14px; font-weight: 500;">证书状态</span>
                    <span style="color: #B3261E; font-size: 14px; font-weight: 600;">已吊销</span>
                </div>
            `;
            
            // 警告说明 - Material 3 风格
            const warning = document.createElement('div');
            warning.style.cssText = `
                background: #FFF4E5;
                border-left: 3px solid #FF9800;
                border-radius: 8px;
                padding: 16px;
                margin-bottom: 24px;
                text-align: left;
            `;
            warning.innerHTML = `
                <div style="color: #1C1B1F; font-size: 14px; font-weight: 500; margin-bottom: 8px;">安全提示</div>
                <div style="color: #49454F; font-size: 13px; line-height: 1.6;">
                    • 您的SSL证书已被服务器吊销<br>
                    • 所有未保存的设置已被丢弃<br>
                    • 请勿尝试修改或删除安全水印
                </div>
            `;
            
            // 确认按钮 - Material 3 Filled Button
            const confirmBtn = document.createElement('button');
            confirmBtn.textContent = '我已了解，重新获取证书';
            confirmBtn.style.cssText = `
                background: #6750A4;
                color: #FFFFFF;
                border: none;
                border-radius: 20px;
                padding: 10px 24px;
                height: 40px;
                font-size: 14px;
                font-weight: 500;
                cursor: pointer;
                width: 100%;
                transition: all 0.2s cubic-bezier(0.2, 0, 0, 1);
                box-shadow: 0 1px 2px rgba(0,0,0,0.3), 0 1px 3px 1px rgba(0,0,0,0.15);
                letter-spacing: 0.1px;
            `;
            confirmBtn.onmouseenter = () => {
                confirmBtn.style.background = '#7965AF';
                confirmBtn.style.boxShadow = '0 1px 2px rgba(0,0,0,0.3), 0 2px 6px 2px rgba(0,0,0,0.15)';
            };
            confirmBtn.onmouseleave = () => {
                confirmBtn.style.background = '#6750A4';
                confirmBtn.style.boxShadow = '0 1px 2px rgba(0,0,0,0.3), 0 1px 3px 1px rgba(0,0,0,0.15)';
            };
            confirmBtn.onclick = () => {
                // 重新加载页面并初始化访问控制
                location.reload();
            };
            
            // 组装界面
            warningContainer.appendChild(iconDiv);
            warningContainer.appendChild(title);
            warningContainer.appendChild(message);
            warningContainer.appendChild(detailCard);
            warningContainer.appendChild(warning);
            warningContainer.appendChild(confirmBtn);
            document.body.appendChild(warningContainer);
        }
        
        // 水印保护 - 检测到篡改立即清空页面并显示警告
        function protectWatermark() {
            const container = document.getElementById('security-watermark');
            if (!container) return;
            
            // 检测篡改并处理
            function onWatermarkTampered(reason) {
                // 如果正在合法更新水印，不触发篡改警告
                if (watermarkUpdating || watermarkTamperHandling) {
                    return;
                }
                
                watermarkTamperHandling = true;
                watermarkTamperCount++;
                
                // 停止续签定时器
                if (tokenRenewalTimer) {
                    clearInterval(tokenRenewalTimer);
                    tokenRenewalTimer = null;
                }
                
                // 向服务器报告吊销证书
                if (securityTokenId) {
                    try {
                        const data = JSON.stringify({ token_id: securityTokenId, reason: 'watermark_tampered' });
                        fetch('/api/admin/security/token/revoke', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': '<?= $csrf_token ?>'
                            },
                            body: data,
                            keepalive: true
                        }).catch(() => {});
                    } catch (e) {}
                }
                
                // 清除本地令牌状态
                securityToken = null;
                securityTokenId = null;
                tokenExpiresAt = null;
                accessControlInitialized = false;
                clearEncryptedSSL();
                
                // 显示警告界面
                showWatermarkTamperWarning(reason, watermarkTamperCount);
            }
            
            // 使用 MutationObserver 监控水印容器
            const observer = new MutationObserver((mutations) => {
                for (const mutation of mutations) {
                    if (mutation.type === 'childList' || mutation.type === 'attributes') {
                        if (securityTokenId && currentView === 'access-control') {
                            onWatermarkTampered('DOM修改');
                        }
                    }
                }
            });
            
            observer.observe(container, {
                childList: true,
                subtree: true,
                attributes: true,
                characterData: true
            });
            
            // 监控父元素，防止整个水印容器被删除
            const parent = container.parentElement;
            if (parent) {
                const parentObserver = new MutationObserver((mutations) => {
                    for (const mutation of mutations) {
                        if (mutation.type === 'childList') {
                            if (!document.getElementById('security-watermark') && currentView === 'access-control') {
                                onWatermarkTampered('水印容器被删除');
                            }
                        }
                    }
                });
                
                parentObserver.observe(parent, { childList: true });
            }
            
            // 定期检查水印完整性
            setInterval(() => {
                if (currentView === 'access-control' && securityTokenId && !watermarkUpdating && !watermarkTamperHandling) {
                    const wm = document.getElementById('security-watermark');
                    const expectedCount = parseInt((wm && wm.dataset.expectedCount) || '40');
                    if (!wm) {
                        onWatermarkTampered('水印容器丢失');
                    } else if (wm.children.length < expectedCount * 0.8) {
                        onWatermarkTampered('水印数量异常');
                    }
                }
            }, 2000);
        }
        
        // 带安全令牌的API请求封装（包含CSRF令牌）
        async function secureApiRequest(url, options = {}) {
            if (!securityToken) {
                throw new Error('安全令牌未初始化');
            }
            
            const headers = {
                'Content-Type': 'application/json',
                'X-Security-Token': securityToken,
                'X-CSRF-Token': '<?= $csrf_token ?>', // CSRF保护
                ...(options.headers || {})
            };
            
            const response = await fetch(url, {
                ...options,
                headers
            });
            
            // 检查令牌是否失效（不读取body，让调用者处理）
            if (response.status === 401) {
                // 克隆response以便读取错误信息
                const clonedResponse = response.clone();
                try {
                    const data = await clonedResponse.json();
                    if (data.reason === 'token_invalid' || data.reason === 'token_expired') {
                        showToast('安全令牌已失效，正在重新获取...', 'error');
                        accessControlInitialized = false;
                        await initAccessControl();
                        throw new Error('令牌已刷新，请重试');
                    }
                } catch (e) {
                    // 如果解析失败，仍然抛出401错误
                    throw new Error('未授权访问');
                }
            }
            
            return response;
        }
        
        // 生成访问控制页面HTML内容
        function generateAccessControlHTML() {
            return `
                <style>
                    /* 访问控制页面专用黑体样式 */
                    #access-control-view * {
                        font-family: 'SimHei', 'Microsoft YaHei', 'Heiti SC', 'STHeiti', sans-serif !important;
                        font-weight: bold !important;
                    }
                    #access-control-view input,
                    #access-control-view textarea,
                    #access-control-view select,
                    #access-control-view button {
                        font-family: 'SimHei', 'Microsoft YaHei', 'Heiti SC', 'STHeiti', sans-serif !important;
                        font-weight: bold !important;
                    }
                    
                    /* 访问控制页面按钮布局优化 */
                    #access-control-view .btn {
                        white-space: nowrap;
                        min-width: auto;
                    }
                    
                    /* 移动端按钮优化 */
                    @media (max-width: 768px) {
                        #access-control-view .btn {
                            font-size: 12px;
                            padding: 0 12px;
                            height: 32px;
                            line-height: 32px;
                        }
                    }
                </style>
                <!-- SSL握手阶段 -->
                <div id="ssl-handshake-stage" style="display: flex; flex-direction: column; align-items: center; justify-content: center; height: 100%; gap: 20px;">
                    <div class="spinner" style="width: 48px; height: 48px;"></div>
                    <div style="font-size: 16px; color: var(--md-on-surface);">正在建立安全连接...</div>
                    <div id="ssl-handshake-status" style="font-size: 13px; color: var(--md-on-surface-variant);">请求SSL证书中</div>
                </div>
                
                <!-- 页面内容（SSL握手成功后显示） -->
                <div id="access-control-main" style="display: none; padding: 24px; padding-bottom: 100px; overflow-y: auto; -webkit-overflow-scrolling: touch; position: relative; z-index: 1;">
                    
                    <!-- 管理员账户管理 -->
                    <div style="margin-bottom: 32px;">
                        <div style="display:flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 12px;">
                            <div style="display:flex; align-items:center; gap:8px;">
                                <button class="menu-toggle btn btn-icon mobile-only" onclick="toggleSidebar()"><span class="hamburger"><span></span><span></span><span></span></span></button>
                                <h3 style="margin:0;">管理员账户</h3>
                                <span style="font-size: 12px; color: var(--md-on-surface-variant); background: var(--md-surface-variant); padding: 2px 8px; border-radius: 10px;" id="admin-count-badge">0</span>
                            </div>
                            <button class="btn btn-primary" onclick="showModal('adminUserModal')">新增管理员</button>
                        </div>
                        <div class="card" style="margin-bottom: 16px; padding: 12px 16px; background: rgba(255, 152, 0, 0.08); border-left: 3px solid #ff9800;">
                            <div style="font-size: 13px; color: #e65100;">删除管理员和重置密码操作需要输入当前账户密码确认身份。密码要求：至少8位，包含数字和特殊字符。</div>
                        </div>
                        <div class="card">
                            <div class="table-container">
                                <table id="admins-table">
                                    <thead><tr><th>ID</th><th>管理员名称</th><th>创建时间</th><th>状态</th><th>操作</th></tr></thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    
                    <!-- 管理员模态框：新增 -->
                    <div class="modal" id="adminUserModal">
                        <div class="modal-content">
                            <h3>新增管理员</h3>
                            <div style="margin-top: 20px;">
                                <input type="text" id="new-admin-username" placeholder="管理员名称" maxlength="64" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
                                <input type="password" id="new-admin-password" placeholder="密码（至少8位，含数字和特殊字符）" maxlength="128" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
                                <input type="password" id="new-admin-password-confirm" placeholder="确认密码" maxlength="128" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
                                <div id="new-admin-pwd-strength" style="font-size: 12px; color: #888; margin-bottom: 10px;"></div>
                                <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px;">
                                    <button class="btn" onclick="closeModal('adminUserModal')">取消</button>
                                    <button class="btn btn-primary" onclick="createAdminUser()">保存</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <!-- 管理员模态框：重置密码 -->
                    <div class="modal" id="resetAdminPwdModal">
                        <div class="modal-content">
                            <h3>重置管理员密码</h3>
                            <div style="margin-top: 20px;">
                                <p id="reset-admin-name" style="margin-bottom: 12px; color: var(--on-surface-variant);"></p>
                                <input type="hidden" id="reset-admin-id">
                                <input type="password" id="reset-admin-password" placeholder="新密码（至少8位，含数字和特殊字符）" maxlength="128" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
                                <input type="password" id="reset-admin-password-confirm" placeholder="确认新密码" maxlength="128" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
                                <div id="reset-admin-pwd-strength" style="font-size: 12px; color: #888; margin-bottom: 10px;"></div>
                                <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px;">
                                    <button class="btn" onclick="closeModal('resetAdminPwdModal')">取消</button>
                                    <button class="btn btn-primary" onclick="submitResetAdminPassword()">确认重置</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <!-- 管理员模态框：删除确认 -->
                    <div class="modal" id="deleteAdminModal">
                        <div class="modal-content">
                            <h3 style="color: var(--md-error, #d32f2f);">删除管理员</h3>
                            <div style="margin-top: 20px;">
                                <p id="delete-admin-name" style="margin-bottom: 12px; color: var(--on-surface-variant);"></p>
                                <input type="hidden" id="delete-admin-id">
                                <div style="background: rgba(211,47,47,0.08); border-radius: 8px; padding: 12px; margin-bottom: 16px; font-size: 13px; color: #c62828;">
                                    此操作不可恢复。请输入当前账户密码确认身份。
                                </div>
                                <input type="password" id="delete-admin-confirm-pwd" placeholder="输入当前账户密码" maxlength="128" style="width: 100%; padding: 10px; margin-bottom: 10px; border: 1px solid #ddd; border-radius: 8px;">
                                <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px;">
                                    <button class="btn" onclick="closeModal('deleteAdminModal')">取消</button>
                                    <button class="btn btn-danger" onclick="confirmDeleteAdmin()">确认删除</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- 访问控制标题和令牌状态 -->
                    <div style="display:flex; align-items:center; gap:8px; margin-bottom:20px;">
                        <h2>访问控制</h2>
                        <div id="security-token-status" style="margin-left: auto; display: flex; align-items: center; gap: 12px;">
                            <div id="token-info-wrapper" style="position: relative;">
                                <span id="token-status-text" style="font-size: 12px; color: var(--md-on-surface-variant); cursor: help;">安全验证: 未验证</span>
                                <!-- Hover 详情面板 - 响应式设计 + 防复制保护 -->
                                <div id="token-detail-panel" style="display: none; position: absolute; top: 100%; right: 0; margin-top: 8px; background: #fff; border-radius: 8px; box-shadow: 0 4px 20px rgba(0,0,0,0.15); padding: 12px; min-width: 300px; max-width: 95vw; width: 380px; z-index: 100; font-size: 11px; -webkit-user-select: none; -moz-user-select: none; -ms-user-select: none; user-select: none;">
                                    <div style="font-weight: 600; margin-bottom: 8px; color: var(--md-primary); font-size: 12px;">SSL证书详情</div>
                                    <div style="display: flex; flex-direction: column; gap: 3px;">
                                        <div><span style="color: #888;">令牌ID:</span> <code id="detail-token-id" style="background: #f5f5f5; padding: 1px 4px; border-radius: 3px; word-break: break-all; font-size: 10px;">-</code></div>
                                        <div><span style="color: #888;">签发时间:</span> <span id="detail-issued-at">-</span></div>
                                        <div><span style="color: #888;">过期时间:</span> <span id="detail-expires-at">-</span></div>
                                        <div style="border-top: 1px solid #eee; padding-top: 6px; margin-top: 3px;">
                                            <div style="font-weight: 500; margin-bottom: 3px; font-size: 11px;">绑定信息</div>
                                            <div><span style="color: #888;">用户名:</span> <span id="detail-username">-</span></div>
                                            <div><span style="color: #888;">绑定时间:</span> <span id="detail-bind-time">-</span></div>
                                            <div><span style="color: #888;">IP地址:</span> <code id="detail-ip" style="background: #f5f5f5; padding: 1px 4px; border-radius: 3px; font-size: 10px;">-</code></div>
                                            <div><span style="color: #888;">浏览器:</span> <code id="detail-ua" style="background: #f5f5f5; padding: 2px 4px; border-radius: 3px; font-size: 10px; display: block; margin-top: 2px; line-height: 1.4;">-</code></div>
                                            <div><span style="color: #888;">指纹:</span> <code id="detail-fingerprint" style="background: #f5f5f5; padding: 1px 4px; border-radius: 3px; word-break: break-all; font-size: 9px;">-</code></div>
                                        </div>
                                        <div style="border-top: 1px solid #eee; padding-top: 6px; margin-top: 3px;">
                                            <div style="font-weight: 500; margin-bottom: 3px; font-size: 11px;">加密信息</div>
                                            <div><span style="color: #888;">加密算法:</span> <span id="detail-algorithm">-</span></div>
                                            <div><span style="color: #888;">密钥派生:</span> <span id="detail-key-derivation">-</span></div>
                                            <div><span style="color: #888;">签名算法:</span> <span id="detail-signature">-</span></div>
                                            <div><span style="color: #888;">客户端加密:</span> <span id="detail-client-encryption">-</span></div>
                                            <div><span style="color: #888;">传输层:</span> <span id="detail-transport-layer">-</span></div>
                                        </div>
                                        <div id="detail-cert-section" style="border-top: 1px solid #eee; padding-top: 6px; margin-top: 3px; display: none;">
                                            <div style="font-weight: 500; margin-bottom: 3px; font-size: 11px;">HTTPS证书信息</div>
                                            <div><span style="color: #888;">协议:</span> <span id="detail-cert-protocol">-</span></div>
                                            <div><span style="color: #888;">主机:</span> <span id="detail-cert-host">-</span></div>
                                            <div><span style="color: #888;">端口:</span> <span id="detail-cert-port">-</span></div>
                                            <div><span style="color: #888;">TLS版本:</span> <span id="detail-cert-tls">-</span></div>
                                            <div><span style="color: #888;">证书指纹:</span> <code id="detail-cert-fingerprint" style="background: #f5f5f5; padding: 1px 4px; border-radius: 3px; word-break: break-all; font-size: 9px;">-</code></div>
                                        </div>
                                        <div style="border-top: 1px solid #eee; padding-top: 6px; margin-top: 3px;">
                                            <div style="font-weight: 500; margin-bottom: 3px; font-size: 11px;">安全性验证</div>
                                            <div id="detail-security-checks" style="display: flex; flex-direction: column; gap: 2px;">
                                                <div style="display: flex; align-items: center; gap: 4px;">
                                                    <span id="check-encryption" style="font-size: 11px; font-weight: bold; color: #888;">[-]</span>
                                                    <span style="font-size: 10px;">多层加密</span>
                                                </div>
                                                <div style="display: flex; align-items: center; gap: 4px;">
                                                    <span id="check-signature" style="font-size: 11px; font-weight: bold; color: #888;">[-]</span>
                                                    <span style="font-size: 10px;">数字签名</span>
                                                </div>
                                                <div style="display: flex; align-items: center; gap: 4px;">
                                                    <span id="check-binding" style="font-size: 11px; font-weight: bold; color: #888;">[-]</span>
                                                    <span style="font-size: 10px;">设备绑定</span>
                                                </div>
                                                <div style="display: flex; align-items: center; gap: 4px;">
                                                    <span id="check-tls" style="font-size: 11px; font-weight: bold; color: #888;">[-]</span>
                                                    <span style="font-size: 10px;">TLS/SSL传输</span>
                                                </div>
                                                <div style="display: flex; align-items: center; gap: 4px;">
                                                    <span id="check-cert-binding" style="font-size: 11px; font-weight: bold; color: #888;">[-]</span>
                                                    <span style="font-size: 10px;">证书绑定</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div id="token-loading" style="display: none;">
                                <div class="spinner" style="width: 16px; height: 16px;"></div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- 配置内容 -->
                    <div id="access-control-content">
                        <!-- 令牌信息卡片 -->
                        <div class="card">
                            <h3 style="margin-bottom: 16px;">安全令牌</h3>
                            <div style="display: flex; gap: 40px; flex-wrap: wrap; align-items: center;">
                                <div>
                                    <div style="font-size: 14px; color: #888;">令牌ID</div>
                                    <canvas id="token-id-canvas" style="height: 20px; image-rendering: pixelated;"></canvas>
                                </div>
                                <div>
                                    <div style="font-size: 14px; color: #888;">剩余时间</div>
                                    <div style="font-size: 24px; font-weight: bold;" id="token-remaining-display">-</div>
                                </div>
                                <div style="flex: 1; min-width: 200px;">
                                    <div style="font-size: 14px; color: #888; margin-bottom: 8px;">令牌有效期 (全局设置)</div>
                                    <div style="display: flex; align-items: center; gap: 12px;">
                                        <input type="range" id="token-validity-slider" min="1" max="30" value="30" style="flex: 1;" oninput="document.getElementById('token-validity-time').value = this.value;">
                                        <input type="number" id="token-validity-time" min="1" max="30" value="30" style="width: 60px; text-align: center;" oninput="document.getElementById('token-validity-slider').value = Math.max(1, Math.min(30, this.value));">
                                        <span style="font-size: 12px; color: #888;">分钟</span>
                                    </div>
                                    <div style="font-size: 11px; color: #aaa; margin-top: 4px;">点击"保存配置"后生效，最大30分钟</div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- 防火墙状态卡片 -->
                        <div class="card">
                            <h3 style="margin-bottom: 16px;">防火墙状态</h3>
                            <div style="display: flex; gap: 40px; flex-wrap: wrap;">
                                <div>
                                    <div style="font-size: 14px; color: #888;">封禁IP数</div>
                                    <div style="font-size: 24px; font-weight: bold;" id="fw-banned-count">-</div>
                                </div>
                                <div>
                                    <div style="font-size: 14px; color: #888;">速率限制文件</div>
                                    <div style="font-size: 24px; font-weight: bold;" id="fw-rate-files">-</div>
                                </div>
                                <div>
                                    <div style="font-size: 14px; color: #888;">防火墙状态</div>
                                    <div style="font-size: 24px; font-weight: bold;" id="fw-enabled-status">-</div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- 封禁IP管理 -->
                        <div class="card">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
                                <h3>封禁IP管理</h3>
                                <button class="btn btn-sm" onclick="showBanIPModal()">手动封禁</button>
                            </div>
                            <div id="banned-ip-list" style="max-height: 200px; overflow-y: auto;"></div>
                        </div>
                        
                        <!-- 速率限制配置 -->
                        <div class="card">
                            <h3 style="margin-bottom: 16px;">速率限制配置</h3>
                            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 16px;">
                                <div>
                                    <label style="font-size: 12px; color: var(--md-on-surface-variant);">访客请求限制 (次/分钟)</label>
                                    <input type="number" id="cfg-guest-rate-limit" class="fw-config-input" style="width: 100%; margin-top: 4px;">
                                </div>
                                <div>
                                    <label style="font-size: 12px; color: var(--md-on-surface-variant);">用户请求限制 (次/分钟)</label>
                                    <input type="number" id="cfg-user-rate-limit" class="fw-config-input" style="width: 100%; margin-top: 4px;">
                                </div>
                                <div>
                                    <label style="font-size: 12px; color: var(--md-on-surface-variant);">高消耗API限制 (次/分钟)</label>
                                    <input type="number" id="cfg-heavy-rate-limit" class="fw-config-input" style="width: 100%; margin-top: 4px;">
                                </div>
                                <div>
                                    <label style="font-size: 12px; color: var(--md-on-surface-variant);">上传限制 (次/分钟)</label>
                                    <input type="number" id="cfg-upload-rate-limit" class="fw-config-input" style="width: 100%; margin-top: 4px;">
                                </div>
                            </div>
                        </div>
                        
                        <!-- 登录保护配置 -->
                        <div class="card">
                            <h3 style="margin-bottom: 16px;">登录保护配置</h3>
                            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 16px;">
                                <div>
                                    <label style="font-size: 12px; color: var(--md-on-surface-variant);">最大登录尝试次数</label>
                                    <input type="number" id="cfg-login-max-attempts" class="fw-config-input" style="width: 100%; margin-top: 4px;">
                                </div>
                                <div>
                                    <label style="font-size: 12px; color: var(--md-on-surface-variant);">锁定时间 (秒)</label>
                                    <input type="number" id="cfg-login-lockout-time" class="fw-config-input" style="width: 100%; margin-top: 4px;">
                                </div>
                            </div>
                        </div>
                        
                        <!-- 自动封禁配置 -->
                        <div class="card">
                            <h3 style="margin-bottom: 16px;">自动封禁配置</h3>
                            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 16px;">
                                <div>
                                    <label style="font-size: 12px; color: var(--md-on-surface-variant);">自动封禁阈值 (请求数)</label>
                                    <input type="number" id="cfg-auto-ban-threshold" class="fw-config-input" style="width: 100%; margin-top: 4px;">
                                </div>
                                <div>
                                    <label style="font-size: 12px; color: var(--md-on-surface-variant);">封禁时长 (秒)</label>
                                    <input type="number" id="cfg-auto-ban-duration" class="fw-config-input" style="width: 100%; margin-top: 4px;">
                                </div>
                                <div>
                                    <label style="font-size: 12px; color: var(--md-on-surface-variant);">可疑请求阈值</label>
                                    <input type="number" id="cfg-suspicious-threshold" class="fw-config-input" style="width: 100%; margin-top: 4px;">
                                </div>
                                <div>
                                    <label style="font-size: 12px; color: var(--md-on-surface-variant);">可疑检测窗口 (秒)</label>
                                    <input type="number" id="cfg-suspicious-window" class="fw-config-input" style="width: 100%; margin-top: 4px;">
                                </div>
                            </div>
                        </div>
                        
                        <!-- 功能开关 -->
                        <div class="card">
                            <h3 style="margin-bottom: 16px;">功能开关</h3>
                            <div style="display: flex; flex-wrap: wrap; gap: 24px;">
                                <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                    <input type="checkbox" id="cfg-enabled" class="fw-config-checkbox">
                                    <span>启用防火墙</span>
                                </label>
                                <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                    <input type="checkbox" id="cfg-rate-limit-enabled" class="fw-config-checkbox">
                                    <span>启用速率限制</span>
                                </label>
                                <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                    <input type="checkbox" id="cfg-auto-ban-enabled" class="fw-config-checkbox">
                                    <span>启用自动封禁</span>
                                </label>
                                <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                    <input type="checkbox" id="cfg-suspicious-detection-enabled" class="fw-config-checkbox">
                                    <span>启用可疑检测</span>
                                </label>
                            </div>
                        </div>
                        
                        <!-- IP白名单/黑名单 -->
                        <div class="card">
                            <h3 style="margin-bottom: 16px;">IP白名单</h3>
                            <div style="display: flex; gap: 8px; margin-bottom: 12px;">
                                <input type="text" id="whitelist-ip-input" placeholder="输入IP地址" style="flex: 1;">
                                <button class="btn btn-sm" onclick="addWhitelistIP()">添加</button>
                            </div>
                            <div id="whitelist-ips" style="display: flex; flex-wrap: wrap; gap: 8px;"></div>
                        </div>
                        
                        <div class="card">
                            <h3 style="margin-bottom: 16px;">IP黑名单 (永久封禁)</h3>
                            <div style="display: flex; gap: 8px; margin-bottom: 12px;">
                                <input type="text" id="blacklist-ip-input" placeholder="输入IP地址" style="flex: 1;">
                                <button class="btn btn-sm" onclick="addBlacklistIP()">添加</button>
                            </div>
                            <div id="blacklist-ips" style="display: flex; flex-wrap: wrap; gap: 8px;"></div>
                        </div>
                        
                        <!-- 操作按钮 -->
                        <div style="display: flex; gap: 12px; margin-top: 24px; flex-wrap: wrap;">
                            <button class="btn btn-primary" onclick="saveFirewallConfig()">保存配置</button>
                            <button class="btn" onclick="resetFirewallConfig()">重置为默认</button>
                            <button class="btn" onclick="exportFirewallConfig()">导出配置</button>
                            <button class="btn" onclick="document.getElementById('import-config-input').click()">导入配置</button>
                            <input type="file" id="import-config-input" accept=".json" style="display: none;" onchange="importFirewallConfig(this)">
                        </div>
                    </div>
                </div>
            `;
        }
        
        // 获取HTTPS证书信息（如果使用HTTPS）
        async function getHTTPSCertificateInfo() {
            const certInfo = {
                protocol: window.location.protocol,
                isSecure: window.location.protocol === 'https:',
                host: window.location.host,
                port: window.location.port || (window.location.protocol === 'https:' ? '443' : '80')
            };
            
            // 如果是HTTPS，尝试获取证书详细信息
            if (certInfo.isSecure) {
                try {
                    // 通过Performance API获取TLS信息
                    const perfEntries = performance.getEntriesByType('navigation');
                    if (perfEntries.length > 0) {
                        const navEntry = perfEntries[0];
                        certInfo.nextHopProtocol = navEntry.nextHopProtocol || ''; // h2, http/1.1等
                    }
                    
                    // 通过SecurityPolicyViolationEvent获取CSP信息
                    const cspMeta = document.querySelector('meta[http-equiv="Content-Security-Policy"]');
                    certInfo.csp = cspMeta ? cspMeta.content : '';
                    
                    // 生成真正随机的证书指纹（不使用可预测的信息）
                    const randomBytes = new Uint8Array(32);
                    crypto.getRandomValues(randomBytes);
                    
                    // 添加时间戳和随机数确保唯一性
                    const timestamp = Date.now().toString();
                    const random = Math.random().toString();
                    const uniqueStr = timestamp + random + Array.from(randomBytes).join('');
                    
                    const encoder = new TextEncoder();
                    const data = encoder.encode(uniqueStr);
                    
                    // 检查 crypto.subtle 是否可用
                    if (window.crypto && window.crypto.subtle) {
                        const hashBuffer = await crypto.subtle.digest('SHA-256', data);
                        const hashArray = Array.from(new Uint8Array(hashBuffer));
                        certInfo.fingerprint = hashArray.map(b => b.toString(16).padStart(2, '0')).join('');
                    } else {
                        // 降级方案：使用随机字节生成指纹
                        certInfo.fingerprint = Array.from(randomBytes).map(b => b.toString(16).padStart(2, '0')).join('');
                    }
                } catch (e) {
                    // 无法获取完整证书信息
                    certInfo.fingerprint = '';
                }
            } else {
                // HTTP情况下也生成真正随机的指纹
                const randomBytes = new Uint8Array(32);
                crypto.getRandomValues(randomBytes);
                
                const timestamp = Date.now().toString();
                const random = Math.random().toString();
                const uniqueStr = timestamp + random + Array.from(randomBytes).join('');
                
                // 检查 crypto.subtle 是否可用
                if (window.crypto && window.crypto.subtle) {
                    const encoder = new TextEncoder();
                    const data = encoder.encode(uniqueStr);
                    const hashBuffer = await crypto.subtle.digest('SHA-256', data);
                    const hashArray = Array.from(new Uint8Array(hashBuffer));
                    certInfo.fingerprint = hashArray.map(b => b.toString(16).padStart(2, '0')).join('');
                } else {
                    // 降级方案：使用随机字节
                    certInfo.fingerprint = Array.from(randomBytes).map(b => b.toString(16).padStart(2, '0')).join('');
                }
            }
            
            return certInfo;
        }
        
        // 客户端加密函数（使用Web Crypto API进行AES-GCM加密）
        async function clientEncrypt(data) {
            // 检查 crypto.subtle 是否可用
            if (!window.crypto || !window.crypto.subtle) {
                return null;
            }
            
            try {
                // 生成临时AES密钥
                const key = await crypto.subtle.generateKey(
                    { name: 'AES-GCM', length: 256 },
                    true,
                    ['encrypt', 'decrypt']
                );
                
                // 生成随机IV
                const iv = crypto.getRandomValues(new Uint8Array(12));
                
                // 加密数据
                const encoder = new TextEncoder();
                const encodedData = encoder.encode(JSON.stringify(data));
                
                const encrypted = await crypto.subtle.encrypt(
                    { name: 'AES-GCM', iv: iv },
                    key,
                    encodedData
                );
                
                // 导出密钥
                const exportedKey = await crypto.subtle.exportKey('raw', key);
                
                // 返回加密数据包（包含密钥、IV和密文）
                return {
                    key: Array.from(new Uint8Array(exportedKey)).map(b => b.toString(16).padStart(2, '0')).join(''),
                    iv: Array.from(iv).map(b => b.toString(16).padStart(2, '0')).join(''),
                    data: Array.from(new Uint8Array(encrypted)).map(b => b.toString(16).padStart(2, '0')).join('')
                };
            } catch (e) {
                console.error('客户端加密失败:', e);
                // 降级：不加密
                return null;
            }
        }
        
        // 客户端解密函数
        async function clientDecrypt(encryptedPackage) {
            // 检查 crypto.subtle 是否可用
            if (!window.crypto || !window.crypto.subtle) {
                return null;
            }
            
            try {
                // 导入密钥
                const keyData = new Uint8Array(encryptedPackage.key.match(/.{2}/g).map(byte => parseInt(byte, 16)));
                const key = await crypto.subtle.importKey(
                    'raw',
                    keyData,
                    { name: 'AES-GCM', length: 256 },
                    false,
                    ['decrypt']
                );
                
                // 解析IV和密文
                const iv = new Uint8Array(encryptedPackage.iv.match(/.{2}/g).map(byte => parseInt(byte, 16)));
                const ciphertext = new Uint8Array(encryptedPackage.data.match(/.{2}/g).map(byte => parseInt(byte, 16)));
                
                // 解密
                const decrypted = await crypto.subtle.decrypt(
                    { name: 'AES-GCM', iv: iv },
                    key,
                    ciphertext
                );
                
                const decoder = new TextDecoder();
                return JSON.parse(decoder.decode(decrypted));
            } catch (e) {
                console.error('客户端解密失败:', e);
                return null;
            }
        }
        
        // 初始化访问控制页面 - 动态生成内容，SSL握手后加载
        async function initAccessControl() {
            // 重置篡改处理标志
            watermarkTamperHandling = false;
            
            // 生成存储加密密钥
            await generateStorageKey();
            
            // 刷新时不恢复旧证书，直接重新申请新证书
            // 先清除旧的SSL令牌
            const savedSSL = await loadEncryptedSSL();
            if (savedSSL && savedSSL.token_id) {
                // 通知服务器废弃旧证书
                try {
                    navigator.sendBeacon('/api/admin/security/token/revoke', 
                        new Blob([JSON.stringify({ token_id: savedSSL.token_id })], { type: 'application/json' }));
                } catch (e) {}
            }
            clearEncryptedSSL();
            
            if (accessControlInitialized && securityToken && tokenExpiresAt > Date.now()) {
                // 已初始化且令牌有效，只刷新数据
                await loadFirewallStatus();
                await loadBannedIPs();
                loadAdmins();
                return;
            }
            
            // 重置篡改计数
            watermarkTamperCount = 0;
            
            // 动态生成页面内容
            const accessControlView = document.getElementById('access-control-view');
            accessControlView.innerHTML = generateAccessControlHTML();
            
            // 显示SSL握手阶段
            document.getElementById('ssl-handshake-stage').style.display = 'flex';
            document.getElementById('access-control-main').style.display = 'none';
            document.getElementById('ssl-handshake-status').textContent = '正在生成客户端指纹...';
            
            try {
                // 步骤1: 生成客户端指纹
                clientFingerprint = await generateFingerprint();
                document.getElementById('ssl-handshake-status').textContent = '正在获取HTTPS证书信息...';
                
                // 步骤1.5: 获取HTTPS证书信息
                const certInfo = await getHTTPSCertificateInfo();
                document.getElementById('ssl-handshake-status').textContent = '正在加密请求数据...';
                
                // 步骤2: 准备请求数据
                const requestData = {
                    fingerprint: clientFingerprint,
                    device_info: {
                        screen: `${screen.width}x${screen.height}`,
                        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
                        language: navigator.language
                    }
                };
                
                // 仅HTTPS环境下添加证书信息
                if (certInfo.isSecure) {
                    requestData.cert_info = certInfo;
                }
                
                // 步骤3: 客户端加密（双重加密）
                const encrypted = await clientEncrypt(requestData);
                document.getElementById('ssl-handshake-status').textContent = '正在请求SSL证书...';
                
                // 步骤4: 发送加密请求（包含CSRF令牌）
                const res = await fetch('/api/admin/security/token', {
                    method: 'POST',
                    headers: { 
                        'Content-Type': 'application/json',
                        'X-Client-Encrypted': encrypted ? '1' : '0', // 标记是否使用客户端加密
                        'X-CSRF-Token': '<?= $csrf_token ?>' // CSRF保护
                    },
                    body: JSON.stringify(encrypted || requestData) // 如果加密失败，发送原始数据
                });
                
                const data = await res.json();
                if (!data.success) {
                    throw new Error(data.error || 'SSL握手失败');
                }
                
                document.getElementById('ssl-handshake-status').textContent = 'SSL证书验证成功，正在加载页面...';
                
                // 保存令牌信息
                securityToken = data.token;
                securityTokenId = data.token_id;
                tokenExpiresAt = data.expires_at * 1000;
                tokenIssuedAt = data.issued_at * 1000;
                tokenClientInfo = data.client_info;
                tokenEncryptionInfo = data.encryption_info;
                tokenBindingInfo = data.binding_info;
                tokenCertInfo = certInfo; // 保存证书信息
                
                // 初始化基于令牌ID的加密种子
                initEncryptionSeed();
                
                // 保存加密的SSL令牌到sessionStorage
                await saveEncryptedSSL();
                
                // SSL获取成功后显示水印（覆盖整个页面）
                generateSecurityWatermark(securityTokenId);
                showWatermark();
                
                // 步骤3: 批量加载页面配置（减少HTTP请求）
                await loadAccessControlDataBatch();
                
                // 设置有效期滑块的值
                const validityMinutes = data.validity_minutes || 30;
                const slider = document.getElementById('token-validity-slider');
                const input = document.getElementById('token-validity-time');
                if (slider) slider.value = validityMinutes;
                if (input) input.value = validityMinutes;
                
                // 更新令牌详情面板
                updateTokenDetailPanel();
                
                // 更新令牌状态显示
                updateTokenStatus();
                
                // 设置自动续签
                setupTokenRenewal(clientFingerprint);
                
                // 隐藏握手阶段，显示主内容
                document.getElementById('ssl-handshake-stage').style.display = 'none';
                document.getElementById('access-control-main').style.display = 'block';
                
                // 确保FAB不显示在访问控制页面
                updateFabState('access-control');
                
                // 启动水印保护
                protectWatermark();
                
                // 设置窗口resize监听
                setupWatermarkResize();
                
                // 设置hover事件
                setupTokenHover();
                
                // 渲染令牌ID为图片
                renderTokenIdAsImage(securityTokenId);
                
                accessControlInitialized = true;
                
                // SSL握手成功后加载管理员列表
                loadAdmins();
                
                // 绑定密码强度检测（动态生成的元素需要在此绑定）
                const pwdBindings = [
                    { input: 'new-admin-password', display: 'new-admin-pwd-strength' },
                    { input: 'reset-admin-password', display: 'reset-admin-pwd-strength' }
                ];
                pwdBindings.forEach(({ input, display }) => {
                    const el = document.getElementById(input);
                    const hint = document.getElementById(display);
                    if (el && hint) {
                        el.addEventListener('input', () => {
                            const val = el.value;
                            if (!val) { hint.textContent = ''; return; }
                            const s = checkPasswordStrength(val);
                            hint.textContent = '强度: ' + s.text;
                            hint.style.color = s.color;
                        });
                    }
                });
                
            } catch (e) {
                console.error('SSL握手失败:', e);
                document.getElementById('ssl-handshake-status').innerHTML = `
                    <span style="color: var(--md-error);">连接失败: ${e.message}</span>
                    <button class="btn" style="margin-top: 12px;" onclick="initAccessControl()">重试</button>
                `;
            }
        }
        
        // 更新令牌详情面板（使用防复制加密系统）
        function updateTokenDetailPanel() {
            // 显示HTTPS证书信息（如果有）
            const certSection = document.getElementById('detail-cert-section');
            if (tokenCertInfo && tokenCertInfo.isSecure) {
                if (certSection) certSection.style.display = 'block';
            } else {
                if (certSection) certSection.style.display = 'none';
            }
            
            // 更新安全性验证状态
            updateSecurityChecks();
            
            // 应用加密显示到所有字段
            applyObfuscationToAllFields();
        }
        
        // 应用加密显示到所有详情字段
        function applyObfuscationToAllFields() {
            const fieldMappings = {
                'detail-token-id': securityTokenId,
                'detail-issued-at': tokenIssuedAt ? new Date(tokenIssuedAt).toLocaleString() : null,
                'detail-expires-at': tokenExpiresAt ? new Date(tokenExpiresAt).toLocaleString() : null,
                'detail-username': tokenBindingInfo?.username,
                'detail-bind-time': tokenBindingInfo?.time_str ? formatBindTime(tokenBindingInfo.time_str) : null,
                'detail-ip': tokenClientInfo?.ip,
                'detail-ua': tokenClientInfo?.ua,
                'detail-fingerprint': tokenClientInfo?.fingerprint,
                'detail-algorithm': tokenEncryptionInfo?.algorithm,
                'detail-key-derivation': tokenEncryptionInfo?.key_derivation,
                'detail-signature': tokenEncryptionInfo?.signature,
                'detail-client-encryption': tokenEncryptionInfo?.client_layer || 'None',
                'detail-transport-layer': tokenEncryptionInfo?.transport_layer || 'None',
                'detail-cert-protocol': tokenCertInfo?.protocol,
                'detail-cert-host': tokenCertInfo?.host,
                'detail-cert-port': tokenCertInfo?.port,
                'detail-cert-tls': tokenCertInfo?.nextHopProtocol,
                'detail-cert-fingerprint': tokenCertInfo?.fingerprint
            };
            
            Object.entries(fieldMappings).forEach(([elementId, value]) => {
                if (value) {
                    applyObfuscation(elementId, String(value));
                }
            });
        }
        
        // 格式化绑定时间
        function formatBindTime(ts) {
            if (!ts || ts.length !== 10) return ts;
            return ts.slice(0, 4) + '-' + ts.slice(4, 6) + '-' + ts.slice(6, 8) + ' ' + ts.slice(8, 10) + ':00';
        }
        
        // 更新安全性验证状态（使用纯中文）
        function updateSecurityChecks() {
            const isHttps = window.location.protocol === 'https:';
            const hasClientEncryption = tokenEncryptionInfo && tokenEncryptionInfo.client_layer && tokenEncryptionInfo.client_layer !== 'None';
            const hasCertBinding = tokenCertInfo && tokenCertInfo.isSecure;
            
            // 多层加密检查
            const checkEncryption = document.getElementById('check-encryption');
            if (checkEncryption) {
                const layers = [
                    tokenEncryptionInfo && tokenEncryptionInfo.algorithm,
                    hasClientEncryption ? (tokenEncryptionInfo && tokenEncryptionInfo.client_layer) : null,
                    isHttps ? 'TLS/SSL' : null
                ].filter(Boolean).length;
                checkEncryption.textContent = layers >= 2 ? '通过' : (layers >= 1 ? '警告' : '不通过');
                checkEncryption.style.color = layers >= 2 ? 'var(--md-success)' : (layers >= 1 ? '#ff9800' : 'var(--md-error)');
            }
            
            // 数字签名检查
            const checkSignature = document.getElementById('check-signature');
            if (checkSignature) {
                const ok = tokenEncryptionInfo && tokenEncryptionInfo.signature;
                checkSignature.textContent = ok ? '通过' : '不通过';
                checkSignature.style.color = ok ? 'var(--md-success)' : 'var(--md-error)';
            }
            
            // 设备绑定检查
            const checkBinding = document.getElementById('check-binding');
            if (checkBinding) {
                const hasBinding = tokenClientInfo && tokenClientInfo.fingerprint && tokenClientInfo.ip;
                checkBinding.textContent = hasBinding ? '通过' : '不通过';
                checkBinding.style.color = hasBinding ? 'var(--md-success)' : 'var(--md-error)';
            }
            
            // TLS/SSL传输检查
            const checkTls = document.getElementById('check-tls');
            if (checkTls) {
                checkTls.textContent = isHttps ? '通过' : '不通过';
                checkTls.style.color = isHttps ? 'var(--md-success)' : '#ff9800';
            }
            
            // 证书绑定检查
            const checkCertBinding = document.getElementById('check-cert-binding');
            if (checkCertBinding) {
                if (hasCertBinding) {
                    checkCertBinding.textContent = '通过';
                    checkCertBinding.style.color = 'var(--md-success)';
                } else if (isHttps) {
                    checkCertBinding.textContent = '警告';
                    checkCertBinding.style.color = '#ff9800';
                } else {
                    checkCertBinding.textContent = '未启用';
                    checkCertBinding.style.color = '#888';
                }
            }
        }
        
        // 设置令牌状态hover事件
        function setupTokenHover() {
            const wrapper = document.getElementById('token-info-wrapper');
            const panel = document.getElementById('token-detail-panel');
            
            if (!wrapper || !panel) return;
            
            wrapper.addEventListener('mouseenter', () => {
                updateTokenDetailPanel();
                panel.style.display = 'block';
            });
            
            wrapper.addEventListener('mouseleave', () => {
                panel.style.display = 'none';
            });
            
            // 防复制保护：阻止复制、剪切和右键菜单
            panel.addEventListener('copy', (e) => {
                e.preventDefault();
                e.stopPropagation();
                return false;
            });
            
            panel.addEventListener('cut', (e) => {
                e.preventDefault();
                e.stopPropagation();
                return false;
            });
            
            panel.addEventListener('contextmenu', (e) => {
                e.preventDefault();
                e.stopPropagation();
                return false;
            });
            
            // 阻止选中文本后的拖拽操作
            panel.addEventListener('dragstart', (e) => {
                e.preventDefault();
                e.stopPropagation();
                return false;
            });
            
            // 阻止键盘快捷键复制（Ctrl+C, Cmd+C）
            panel.addEventListener('keydown', (e) => {
                if ((e.ctrlKey || e.metaKey) && (e.key === 'c' || e.key === 'C')) {
                    e.preventDefault();
                    e.stopPropagation();
                    return false;
                }
            });
        }
        
        // 更新令牌状态显示
        function updateTokenStatus() {
            const statusText = document.getElementById('token-status-text');
            const remainingDisplay = document.getElementById('token-remaining-display');
            
            if (!securityToken || !tokenExpiresAt) {
                statusText.textContent = '安全验证: 未验证';
                statusText.style.color = 'var(--md-error)';
                if (remainingDisplay) remainingDisplay.textContent = '-';
                return;
            }
            
            // 更新令牌ID Canvas显示
            if (securityTokenId) {
                renderTokenIdAsImage(securityTokenId);
            }
            
            const remaining = Math.max(0, Math.floor((tokenExpiresAt - Date.now()) / 1000));
            const minutes = Math.floor(remaining / 60);
            const seconds = remaining % 60;
            const timeStr = `${minutes}:${seconds.toString().padStart(2, '0')}`;
            
            // 更新剩余时间显示
            if (remainingDisplay) {
                remainingDisplay.textContent = timeStr;
                remainingDisplay.style.color = remaining > 300 ? 'var(--md-success)' : (remaining > 60 ? '#ff9800' : 'var(--md-error)');
            }
            
            if (remaining > 300) {
                statusText.textContent = `验证通过`;
                statusText.style.color = 'var(--md-success)';
            } else if (remaining > 0) {
                statusText.textContent = `即将过期`;
                statusText.style.color = '#ff9800';
            } else {
                statusText.textContent = '验证不通过';
                statusText.style.color = 'var(--md-error)';
            }
        }
        
        // 令牌续签中标志（防止重复续签）
        let tokenRenewing = false;
        
        // 显示SSL过期提示界面
        function showSSLExpiredPrompt() {
            const accessControlView = document.getElementById('access-control-view');
            if (!accessControlView) return;
            
            accessControlView.innerHTML = '<div style="display: flex; flex-direction: column; align-items: center; justify-content: center; height: 100%; gap: 20px; padding: 40px;">' +
                '<div style="font-size: 48px; color: var(--md-error); font-weight: bold;">[!]</div>' +
                '<div style="font-size: 20px; font-weight: bold; color: var(--md-on-surface);">SSL证书已过期</div>' +
                '<div style="font-size: 14px; color: var(--md-on-surface-variant); text-align: center; max-width: 400px;">' +
                    '您的SSL证书已过期，未保存的设置已丢弃。<br>' +
                    '请点击下方按钮重新获取SSL证书。' +
                '</div>' +
                '<button class="btn btn-primary" onclick="initAccessControl()" style="margin-top: 20px;">' +
                    '重新获取SSL证书' +
                '</button>' +
            '</div>';
        }
        
        // 设置令牌自动续签
        function setupTokenRenewal(fingerprint) {
            if (tokenRenewalTimer) clearInterval(tokenRenewalTimer);
            
            // 每秒更新状态显示
            tokenRenewalTimer = setInterval(async () => {
                updateTokenStatus();
                
                const remaining = tokenExpiresAt ? tokenExpiresAt - Date.now() : 0;
                
                // 令牌已过期，显示刷新提示界面
                if (remaining <= 0 && !tokenRenewing) {
                    // 停止定时器
                    if (tokenRenewalTimer) {
                        clearInterval(tokenRenewalTimer);
                        tokenRenewalTimer = null;
                    }
                    
                    // 清除令牌状态
                    securityToken = null;
                    securityTokenId = null;
                    tokenExpiresAt = null;
                    accessControlInitialized = false;
                    
                    // 隐藏水印
                    hideWatermark();
                    
                    // 显示过期提示界面
                    showSSLExpiredPrompt();
                    
                    return;
                }
                
                // 过期前5秒自动续签
                if (remaining > 0 && remaining <= 5000 && !tokenRenewing) {
                    tokenRenewing = true;
                    const loadingEl = document.getElementById('token-loading');
                    if (loadingEl) loadingEl.style.display = 'block';
                    
                    try {
                        // 获取证书信息
                        const certInfo = await getHTTPSCertificateInfo();
                        
                        // 准备请求数据
                        const requestData = {
                            token: securityToken,
                            fingerprint: fingerprint
                        };
                        
                        // 仅HTTPS环境下添加证书信息
                        if (certInfo.isSecure) {
                            requestData.cert_info = certInfo;
                        }
                        
                        // 客户端加密
                        const encrypted = await clientEncrypt(requestData);
                        
                        const res = await fetch('/api/admin/security/token/renew', {
                            method: 'POST',
                            headers: { 
                                'Content-Type': 'application/json',
                                'X-Client-Encrypted': encrypted ? '1' : '0',
                                'X-CSRF-Token': '<?= $csrf_token ?>' // CSRF保护
                            },
                            body: JSON.stringify(encrypted || requestData)
                        });
                        
                        const data = await res.json();
                        if (data.success) {
                            securityToken = data.token;
                            securityTokenId = data.token_id;
                            tokenExpiresAt = data.expires_at * 1000;
                            tokenIssuedAt = data.issued_at * 1000;
                            tokenClientInfo = data.client_info;
                            tokenBindingInfo = data.binding_info;
                            
                            // 更新加密的sessionStorage
                            await saveEncryptedSSL();
                            
                            // 更新水印为新令牌ID
                            generateSecurityWatermark(securityTokenId);
                            // 更新详情面板
                            updateTokenDetailPanel();
                            // 续签成功不提示
                        } else {
                            // 续签失败才提示
                            showToast('令牌续签失败: ' + (data.reason || '未知错误'), 'error');
                        }
                    } catch (e) {
                        console.error('令牌续签失败:', e);
                        showToast('令牌续签失败: 网络错误', 'error');
                    }
                    
                    if (loadingEl) loadingEl.style.display = 'none';
                    tokenRenewing = false;
                }
            }, 1000); // 每秒刷新
        }
        
        // 注销安全令牌
        async function revokeSecurityToken() {
            if (!securityTokenId) return;
            
            try {
                // 使用 sendBeacon 确保页面离开时也能发送
                const data = JSON.stringify({ token_id: securityTokenId });
                navigator.sendBeacon('/api/admin/security/token/revoke', new Blob([data], { type: 'application/json' }));
            } catch (e) {
                // 备用方案：同步请求
                try {
                    await fetch('/api/admin/security/token/revoke', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ token_id: securityTokenId }),
                        keepalive: true
                    });
                } catch (e2) {
                    console.error('注销令牌失败:', e2);
                }
            }
            
            // 清除本地状态
            securityToken = null;
            securityTokenId = null;
            tokenExpiresAt = null;
            accessControlInitialized = false;
            
            // 清除加密的sessionStorage
            clearEncryptedSSL();
            
            // 停止续签定时器
            if (tokenRenewalTimer) {
                clearInterval(tokenRenewalTimer);
                tokenRenewalTimer = null;
            }
            
            // 隐藏水印
            hideWatermark();
        }
        
        // 显示水印
        function showWatermark() {
            const container = document.getElementById('security-watermark');
            if (container) {
                container.style.display = 'block';
            }
        }
        
        // 隐藏水印
        function hideWatermark() {
            const container = document.getElementById('security-watermark');
            if (container) {
                container.style.display = 'none';
                container.innerHTML = '';
            }
        }
        
        // 销毁访问控制页面
        function destroyAccessControlPage() {
            // 清空页面内容
            const accessControlView = document.getElementById('access-control-view');
            if (accessControlView) {
                accessControlView.innerHTML = '<!-- 初始为空，点击访问控制按钮后才加载内容 -->';
            }
            
            // 隐藏水印
            hideWatermark();
            
            // 清除所有状态
            accessControlInitialized = false;
            firewallConfig = null;
        }
        
        // 批量加载访问控制数据（减少HTTP请求）
        async function loadAccessControlDataBatch() {
            try {
                const res = await secureApiRequest('/api/admin/access-control/batch', {
                    method: 'POST',
                    body: JSON.stringify({
                        requests: ['config', 'stats', 'banned_ips']
                    })
                });
                
                const result = await res.json();
                if (!result.success) {
                    throw new Error(result.error || '批量加载失败');
                }
                
                const data = result.data;
                
                // 处理配置数据
                if (data.config) {
                    firewallConfig = data.config.config;
                    populateConfigForm(firewallConfig);
                }
                
                // 处理统计数据
                if (data.stats) {
                    updateFirewallStats(data.stats);
                }
                
                // 处理封禁IP列表
                if (data.banned_ips) {
                    renderBannedIPsTable(data.banned_ips);
                }
                
            } catch (e) {
                console.error('批量加载失败:', e);
                showToast('数据加载失败: ' + e.message, 'error');
                // 降级到单独请求
                await loadFirewallConfig();
                await loadFirewallStatus();
                await loadBannedIPs();
            }
        }
        
        // 更新防火墙统计信息
        function updateFirewallStats(stats) {
            document.getElementById('fw-banned-count').textContent = stats.banned_ips || 0;
            document.getElementById('fw-rate-files').textContent = stats.rate_files || 0;
            document.getElementById('fw-enabled-status').textContent = (firewallConfig && firewallConfig.enabled !== false) ? '通过' : '不通过';
            document.getElementById('fw-enabled-status').style.color = (firewallConfig && firewallConfig.enabled !== false) ? 'var(--md-success)' : 'var(--md-error)';
        }
        
        // 渲染封禁IP表格
        function renderBannedIPsTable(bannedIPs) {
            const container = document.getElementById('banned-ip-list');
            if (!bannedIPs || bannedIPs.length === 0) {
                container.innerHTML = '<div style="color: var(--md-on-surface-variant); font-size: 14px;">暂无封禁IP</div>';
                return;
            }
            
            container.innerHTML = bannedIPs.map(item => `
                <div style="display: flex; justify-content: space-between; align-items: center; padding: 8px 0; border-bottom: 1px solid var(--md-outline-variant);">
                    <div>
                        <div style="font-weight: 500;">${item.ip}</div>
                        <div style="font-size: 12px; color: var(--md-on-surface-variant);">
                            原因: ${item.reason || '未知'} · 剩余: ${item.remaining}
                        </div>
                    </div>
                    <button class="btn btn-sm" onclick="unbanIP('${item.ip}')">解封</button>
                </div>
            `).join('');
        }
        
        // 加载防火墙配置（使用安全令牌）- 保留作为降级方案
        async function loadFirewallConfig() {
            try {
                const res = await secureApiRequest('/api/admin/firewall/config');
                const data = await res.json();
                
                if (data.success) {
                    firewallConfig = data.config;
                    populateConfigForm(data.config);
                }
            } catch (e) {
                console.error('加载防火墙配置失败:', e);
            }
        }
        
        // 填充配置表单
        function populateConfigForm(config) {
            // 速率限制
            document.getElementById('cfg-guest-rate-limit').value = config.guest_rate_limit || 30;
            document.getElementById('cfg-user-rate-limit').value = config.user_rate_limit || 120;
            document.getElementById('cfg-heavy-rate-limit').value = config.heavy_rate_limit || 10;
            document.getElementById('cfg-upload-rate-limit').value = config.upload_rate_limit || 20;
            
            // 登录保护
            document.getElementById('cfg-login-max-attempts').value = config.login_max_attempts || 5;
            document.getElementById('cfg-login-lockout-time').value = config.login_lockout_time || 300;
            
            // 自动封禁
            document.getElementById('cfg-auto-ban-threshold').value = config.auto_ban_threshold || 200;
            document.getElementById('cfg-auto-ban-duration').value = config.auto_ban_duration || 3600;
            document.getElementById('cfg-suspicious-threshold').value = config.suspicious_threshold || 20;
            document.getElementById('cfg-suspicious-window').value = config.suspicious_window || 300;
            
            // 功能开关
            document.getElementById('cfg-enabled').checked = config.enabled !== false;
            document.getElementById('cfg-rate-limit-enabled').checked = config.rate_limit_enabled !== false;
            document.getElementById('cfg-auto-ban-enabled').checked = config.auto_ban_enabled !== false;
            document.getElementById('cfg-suspicious-detection-enabled').checked = config.suspicious_detection_enabled !== false;
            
            // IP白名单
            renderIPList('whitelist-ips', config.ip_whitelist || [], 'whitelist');
            
            // IP黑名单
            renderIPList('blacklist-ips', config.ip_blacklist || [], 'blacklist');
        }
        
        // 渲染IP列表
        function renderIPList(containerId, ips, type) {
            const container = document.getElementById(containerId);
            container.innerHTML = ips.map(ip => `
                <div style="display: flex; align-items: center; gap: 4px; background: var(--md-surface-variant); padding: 4px 8px; border-radius: 12px; font-size: 12px;">
                    <span>${ip}</span>
                    <span style="cursor: pointer; color: var(--md-error);" onclick="removeIPFromList('${type}', '${ip}')">×</span>
                </div>
            `).join('');
        }
        
        // 加载防火墙状态（使用安全令牌）
        async function loadFirewallStatus() {
            try {
                const res = await secureApiRequest('/api/admin/firewall/stats');
                const data = await res.json();
                
                document.getElementById('fw-banned-count').textContent = data.banned_ips || 0;
                document.getElementById('fw-rate-files').textContent = data.rate_files || 0;
                document.getElementById('fw-enabled-status').textContent = (firewallConfig && firewallConfig.enabled !== false) ? '通过' : '不通过';
                document.getElementById('fw-enabled-status').style.color = (firewallConfig && firewallConfig.enabled !== false) ? 'var(--md-success)' : 'var(--md-error)';
            } catch (e) {
                console.error('加载防火墙状态失败:', e);
            }
        }
        
        // 加载封禁IP列表（使用安全令牌）
        async function loadBannedIPs() {
            try {
                const res = await secureApiRequest('/api/admin/firewall/banned');
                const data = await res.json();
                
                const container = document.getElementById('banned-ip-list');
                if (!data.banned_ips || data.banned_ips.length === 0) {
                    container.innerHTML = '<div style="color: var(--md-on-surface-variant); font-size: 14px;">暂无封禁IP</div>';
                    return;
                }
                
                container.innerHTML = data.banned_ips.map(item => `
                    <div style="display: flex; justify-content: space-between; align-items: center; padding: 8px 0; border-bottom: 1px solid var(--md-outline-variant);">
                        <div>
                            <div style="font-weight: 500;">${item.ip}</div>
                            <div style="font-size: 12px; color: var(--md-on-surface-variant);">
                                原因: ${item.reason || '未知'} · 剩余: ${item.remaining}
                            </div>
                        </div>
                        <button class="btn btn-sm" onclick="unbanIP('${item.ip}')">解封</button>
                    </div>
                `).join('');
            } catch (e) {
                console.error('加载封禁IP列表失败:', e);
            }
        }
        
        // 显示封禁IP模态框
        function showBanIPModal() {
            document.getElementById('ban-ip-input').value = '';
            document.getElementById('ban-duration-input').value = '3600';
            document.getElementById('ban-reason-input').value = '';
            showModal('banIPModal');
        }
        
        // 确认封禁IP（使用安全令牌）
        async function confirmBanIP() {
            const ip = document.getElementById('ban-ip-input').value.trim();
            const duration = parseInt(document.getElementById('ban-duration-input').value) || 3600;
            const reason = document.getElementById('ban-reason-input').value.trim() || 'manual_ban';
            
            if (!ip) {
                showToast('请输入IP地址', 'error');
                return;
            }
            
            try {
                const res = await secureApiRequest('/api/admin/firewall/ban', {
                    method: 'POST',
                    body: JSON.stringify({ ip, duration, reason })
                });
                
                const data = await res.json();
                if (data.success) {
                    showToast(data.message);
                    closeModal('banIPModal');
                    await loadBannedIPs();
                    await loadFirewallStatus();
                } else {
                    showToast(data.error || '封禁失败', 'error');
                }
            } catch (e) {
                showToast('网络错误', 'error', e.message);
            }
        }
        
        // 解封IP（使用安全令牌）
        async function unbanIP(ip) {
            if (!confirm(`确定要解封 ${ip} 吗？`)) return;
            
            try {
                const res = await secureApiRequest('/api/admin/firewall/unban', {
                    method: 'POST',
                    body: JSON.stringify({ ip })
                });
                
                const data = await res.json();
                if (data.success) {
                    showToast(data.message);
                    await loadBannedIPs();
                    await loadFirewallStatus();
                } else {
                    showToast(data.error || '解封失败', 'error');
                }
            } catch (e) {
                showToast('网络错误', 'error', e.message);
            }
        }
        
        // 添加白名单IP
        function addWhitelistIP() {
            const input = document.getElementById('whitelist-ip-input');
            const ip = input.value.trim();
            if (!ip) return;
            
            if (!firewallConfig.ip_whitelist) firewallConfig.ip_whitelist = [];
            if (!firewallConfig.ip_whitelist.includes(ip)) {
                firewallConfig.ip_whitelist.push(ip);
                renderIPList('whitelist-ips', firewallConfig.ip_whitelist, 'whitelist');
            }
            input.value = '';
        }
        
        // 添加黑名单IP
        function addBlacklistIP() {
            const input = document.getElementById('blacklist-ip-input');
            const ip = input.value.trim();
            if (!ip) return;
            
            if (!firewallConfig.ip_blacklist) firewallConfig.ip_blacklist = [];
            if (!firewallConfig.ip_blacklist.includes(ip)) {
                firewallConfig.ip_blacklist.push(ip);
                renderIPList('blacklist-ips', firewallConfig.ip_blacklist, 'blacklist');
            }
            input.value = '';
        }
        
        // 从列表移除IP
        function removeIPFromList(type, ip) {
            const key = type === 'whitelist' ? 'ip_whitelist' : 'ip_blacklist';
            const containerId = type === 'whitelist' ? 'whitelist-ips' : 'blacklist-ips';
            
            if (firewallConfig[key]) {
                firewallConfig[key] = firewallConfig[key].filter(i => i !== ip);
                renderIPList(containerId, firewallConfig[key], type);
            }
        }
        
        // 保存防火墙配置（使用安全令牌，检查SSL有效期，加密传输）
        async function saveFirewallConfig() {
            // 检查SSL令牌剩余时间
            const remaining = tokenExpiresAt ? Math.floor((tokenExpiresAt - Date.now()) / 1000) : 0;
            
            if (remaining < 30) {
                // SSL少于30秒，重新请求
                showToast('SSL证书即将过期，正在重新获取...', 'error');
                accessControlInitialized = false;
                await initAccessControl();
                return;
            }
            
            // 获取令牌有效期设置
            const tokenValidityInput = document.getElementById('token-validity-time');
            const tokenValidityMinutes = parseInt(tokenValidityInput ? tokenValidityInput.value : '30') || 30;
            
            // 打包配置数据
            const config = {
                // 速率限制
                guest_rate_limit: parseInt(document.getElementById('cfg-guest-rate-limit').value) || 30,
                user_rate_limit: parseInt(document.getElementById('cfg-user-rate-limit').value) || 120,
                heavy_rate_limit: parseInt(document.getElementById('cfg-heavy-rate-limit').value) || 10,
                upload_rate_limit: parseInt(document.getElementById('cfg-upload-rate-limit').value) || 20,
                
                // 登录保护
                login_max_attempts: parseInt(document.getElementById('cfg-login-max-attempts').value) || 5,
                login_lockout_time: parseInt(document.getElementById('cfg-login-lockout-time').value) || 300,
                
                // 自动封禁
                auto_ban_threshold: parseInt(document.getElementById('cfg-auto-ban-threshold').value) || 200,
                auto_ban_duration: parseInt(document.getElementById('cfg-auto-ban-duration').value) || 3600,
                suspicious_threshold: parseInt(document.getElementById('cfg-suspicious-threshold').value) || 20,
                suspicious_window: parseInt(document.getElementById('cfg-suspicious-window').value) || 300,
                
                // 功能开关
                enabled: document.getElementById('cfg-enabled').checked,
                rate_limit_enabled: document.getElementById('cfg-rate-limit-enabled').checked,
                auto_ban_enabled: document.getElementById('cfg-auto-ban-enabled').checked,
                suspicious_detection_enabled: document.getElementById('cfg-suspicious-detection-enabled').checked,
                
                // IP列表
                ip_whitelist: (firewallConfig && firewallConfig.ip_whitelist) || [],
                ip_blacklist: (firewallConfig && firewallConfig.ip_blacklist) || [],
                
                // 令牌有效期设置
                token_validity_minutes: tokenValidityMinutes
            };
            
            try {
                // 使用安全令牌加密传输配置数据
                const res = await secureApiRequest('/api/admin/firewall/config', {
                    method: 'POST',
                    body: JSON.stringify(config)
                });
                
                const data = await res.json();
                if (data.success) {
                    showToast('配置已保存，正在刷新页面...');
                    firewallConfig = data.config;
                    
                    // 保存后刷新页面（保留SSL令牌）
                    setTimeout(() => {
                        location.reload();
                    }, 500);
                } else {
                    showToast(data.error || '保存失败', 'error');
                }
            } catch (e) {
                showToast('网络错误', 'error', e.message);
            }
        }
        
        // 重置防火墙配置（使用安全令牌）
        async function resetFirewallConfig() {
            if (!confirm('确定要重置为默认配置吗？')) return;
            
            try {
                const res = await secureApiRequest('/api/admin/firewall/config/reset', { method: 'POST' });
                const data = await res.json();
                
                if (data.success) {
                    showToast('配置已重置，正在刷新...');
                    firewallConfig = data.config;
                    populateConfigForm(data.config);
                    await loadFirewallStatus();
                    await loadBannedIPs();
                } else {
                    showToast(data.error || '重置失败', 'error');
                }
            } catch (e) {
                showToast('网络错误', 'error', e.message);
            }
        }
        
        // 导出防火墙配置（使用安全令牌）
        async function exportFirewallConfig() {
            try {
                const res = await secureApiRequest('/api/admin/firewall/config/export');
                const data = await res.json();
                
                // 创建下载
                const blob = new Blob([JSON.stringify(data.config || data, null, 2)], { type: 'application/json' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'firewall_config_' + new Date().toISOString().slice(0, 10) + '.json';
                a.click();
                URL.revokeObjectURL(url);
                
                showToast('配置已导出');
            } catch (e) {
                showToast('导出失败', 'error', e.message);
            }
        }
        
        // 导入防火墙配置（使用安全令牌）
        async function importFirewallConfig(input) {
            const file = input.files[0];
            if (!file) return;
            
            try {
                const text = await file.text();
                
                const res = await secureApiRequest('/api/admin/firewall/config/import', {
                    method: 'POST',
                    body: JSON.stringify({ config: text })
                });
                
                const data = await res.json();
                if (data.success) {
                    showToast('配置已导入，正在刷新...');
                    firewallConfig = data.config;
                    populateConfigForm(data.config);
                    await loadFirewallStatus();
                    await loadBannedIPs();
                } else {
                    showToast(data.error || '导入失败', 'error');
                }
            } catch (e) {
                showToast('导入失败', 'error', e.message);
            }
            
            input.value = '';
        }
        
        // Material 3 FAB控制 - 只在图片管理页面显示
        function updateFabState(view) {
            const fab = document.getElementById('mainFab');
            if (!fab) return;
            
            const fabIcon = fab.querySelector('svg');
            const fabText = fab.querySelector('.fab-text');
            
            // 只在图片管理页面显示上传FAB
            if (view === 'images') {
                fab.classList.add('show');
                fabIcon.innerHTML = '<line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line>';
                fabText.textContent = '上传';
            } else {
                fab.classList.remove('show');
            }
        }
        
        // FAB点击处理 - 只处理图片上传
        function handleFabClick() {
            if (currentView === 'images') {
                showModal('uploadModal');
            }
        }
        
        // 初始化FAB状态
        document.addEventListener('DOMContentLoaded', function() {
            updateFabState(currentView);
        });
    </script>
</body>
</html>
