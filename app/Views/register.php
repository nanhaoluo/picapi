<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-Content-Type-Options" content="nosniff">
    <title>注册 - PicAPI</title>
    <style nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
        :root {
            --primary: #6750A4;
            --primary-hover: #523e85;
            --bg-gradient-1: #EADDFF;
            --bg-gradient-2: #F3EDF7;
            --surface: rgba(255, 255, 255, 0.85);
            --shadow: 0 8px 32px 0 rgba(31, 38, 135, 0.15);
            --border: 1px solid rgba(255, 255, 255, 0.5);
            --text: #1C1B1F;
            --error: #B3261E;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; outline: none; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background: linear-gradient(135deg, var(--bg-gradient-1) 0%, var(--bg-gradient-2) 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--text);
            padding: 24px;
        }
        .register-card {
            background: var(--surface);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border: var(--border);
            border-radius: 28px;
            padding: 48px;
            width: 100%;
            max-width: 420px;
            box-shadow: var(--shadow);
        }
        .logo-area { text-align: center; margin-bottom: 32px; }
        .logo-icon {
            width: 64px; height: 64px;
            background: var(--primary);
            border-radius: 16px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 32px;
            margin-bottom: 16px;
            box-shadow: 0 4px 12px rgba(103, 80, 164, 0.3);
        }
        h1 { font-size: 24px; font-weight: 500; }
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; font-size: 14px; font-weight: 500; color: #49454F; margin-bottom: 8px; }
        input {
            width: 100%;
            padding: 16px;
            border: 1px solid #79747E;
            border-radius: 4px;
            font-size: 16px;
            background: rgba(255,255,255,0.8);
            transition: all 0.2s;
            color: #1C1B1F;
        }
        input:focus { border-color: var(--primary); border-width: 2px; padding: 15px; background: #fff; }
        .btn {
            width: 100%;
            padding: 12px;
            background: var(--primary);
            color: white;
            border: none;
            border-radius: 100px;
            font-size: 16px;
            font-weight: 500;
            cursor: pointer;
            transition: all 0.2s;
            margin-top: 12px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.3);
        }
        .btn:hover { background: var(--primary-hover); box-shadow: 0 2px 6px rgba(0,0,0,0.3); }
        .btn:active { transform: scale(0.98); }
        .error-msg {
            background: #F9DEDC;
            color: var(--error);
            padding: 12px;
            border-radius: 12px;
            font-size: 14px;
            margin-bottom: 20px;
            text-align: center;
        }
        .success-msg {
            background: #D7F5E3;
            color: #1B5E20;
            padding: 12px;
            border-radius: 12px;
            font-size: 14px;
            margin-bottom: 20px;
            text-align: center;
        }
        .captcha-group { display: flex; gap: 12px; align-items: center; }
        .captcha-group input { flex: 1; }
        .captcha-label { font-size: 16px; font-weight: 600; color: var(--primary); white-space: nowrap; min-width: 100px; text-align: center; }
        .hint { font-size: 12px; color: #79747E; margin-top: 6px; }
        .footer { margin-top: 24px; text-align: center; font-size: 14px; color: #49454F; }
        .footer a { color: var(--primary); text-decoration: none; }
        .footer a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <div class="register-card">
        <div class="logo-area">
            <div class="logo-icon">P</div>
            <h1>注册 PicAPI</h1>
        </div>

        <?php if (isset($error)): ?>
            <div class="error-msg"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php if (isset($success)): ?>
            <div class="success-msg"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>

        <form method="POST" action="/register" autocomplete="off" id="regForm">
            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
            <div style="position:absolute;left:-9999px;top:-9999px;" aria-hidden="true">
                <input type="text" name="website" tabindex="-1" autocomplete="off">
                <input type="text" name="email_confirm" tabindex="-1" autocomplete="off">
            </div>
            <input type="hidden" name="form_time" value="<?= time() ?>">

            <div class="form-group">
                <label>用户名</label>
                <input type="text" name="username" required autocomplete="username" autofocus
                       value="<?= htmlspecialchars($old_username ?? '') ?>"
                       pattern="[a-zA-Z0-9_]{3,20}" title="3-20位字母、数字或下划线">
                <div class="hint">3-20位字母、数字或下划线</div>
            </div>
            <div class="form-group">
                <label>密码</label>
                <input type="password" name="password" required autocomplete="new-password" minlength="8">
                <div class="hint">至少8位，需包含数字和特殊字符</div>
            </div>
            <div class="form-group">
                <label>确认密码</label>
                <input type="password" name="password_confirm" required autocomplete="new-password">
            </div>
            <div class="form-group">
                <label>验证码：<?= $captcha_a ?> + <?= $captcha_b ?> = ?</label>
                <input type="hidden" name="captcha_answer" value="<?= $captcha_a + $captcha_b ?>">
                <input type="number" name="captcha" required placeholder="请输入计算结果">
            </div>
            <button type="submit" class="btn">注 册</button>
        </form>

        <div class="footer">
            已有账号？<a href="/login">立即登录</a>
        </div>
    </div>
</body>
</html>
