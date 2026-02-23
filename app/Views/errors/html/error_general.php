<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($code) ? $code : 'Error' ?> - PicAPI</title>
    <style nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
        :root {
            --md-sys-color-surface: #fdfcff;
            --md-sys-color-on-surface: #1a1c1e;
            --md-sys-color-primary: #006493;
            --md-sys-color-outline: #72777f;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --md-sys-color-surface: #1a1c1e;
                --md-sys-color-on-surface: #e2e2e6;
                --md-sys-color-primary: #8bcdff;
                --md-sys-color-outline: #8c9199;
            }
        }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background-color: var(--md-sys-color-surface);
            color: var(--md-sys-color-on-surface);
            display: flex;
            align-items: center;
            justify-content: center;
            height: 100vh;
            margin: 0;
            padding: 20px;
            text-align: center;
        }
        .error-container {
            max-width: 400px;
            animation: fadeIn 0.5s ease-out;
        }
        h1 {
            font-size: 80px;
            font-weight: 300;
            margin: 0;
            color: var(--md-sys-color-primary);
            line-height: 1;
            letter-spacing: -2px;
        }
        p {
            margin: 20px 0 30px;
            font-size: 18px;
            color: var(--md-sys-color-outline);
        }
        .btn {
            display: inline-block;
            padding: 10px 24px;
            background-color: var(--md-sys-color-primary);
            color: var(--md-sys-color-surface);
            text-decoration: none;
            border-radius: 20px;
            font-weight: 500;
            transition: opacity 0.2s;
        }
        .btn:hover {
            opacity: 0.9;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }
    </style>
</head>
<body>
    <div class="error-container">
        <h1><?= isset($code) ? $code : 'Error' ?></h1>
        <p><?= isset($message) ? htmlspecialchars($message) : '发生了未知错误' ?></p>
        <a href="/" class="btn">返回首页</a>
    </div>
</body>
</html>