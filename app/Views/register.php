<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-Content-Type-Options" content="nosniff">
    <meta http-equiv="X-Frame-Options" content="DENY">
    <meta http-equiv="X-XSS-Protection" content="1; mode=block">
    <meta name="referrer" content="no-referrer">
    <title>注册 - PicAPI</title>
    <style nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
        :root {
            --primary: #6750A4;
            --primary-hover: #523e85;
            --bg-gradient-1: #e0c3fc;
            --bg-gradient-2: #8ec5fc;
            --surface: rgba(255, 255, 255, 0.7);
            --shadow: 0 8px 32px 0 rgba(31, 38, 135, 0.2);
            --border: 1px solid rgba(255, 255, 255, 0.4);
            --text: #2c3e50;
            --error: #ff4d4f;
            --success: #1B5E20;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; outline: none; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background: linear-gradient(135deg, var(--bg-gradient-1) 0%, var(--bg-gradient-2) 100%);
            background-size: 400% 400%;
            animation: gradientBG 15s ease infinite;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--text);
            overflow-y: auto;
            padding: 24px;
        }
        @keyframes gradientBG {
            0% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
            100% { background-position: 0% 50%; }
        }
        .register-card {
            background: var(--surface);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border: var(--border);
            border-radius: 24px;
            padding: 48px;
            width: 100%;
            max-width: 420px;
            box-shadow: var(--shadow);
            animation: floatUp 0.6s cubic-bezier(0.2, 0.8, 0.2, 1);
            position: relative;
            z-index: 1;
        }
        @keyframes floatUp { from { opacity: 0; transform: translateY(30px); } to { opacity: 1; transform: translateY(0); } }

        .logo-area { text-align: center; margin-bottom: 32px; }
        .logo-icon { width: 48px; height: 48px; background: var(--primary); border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; color: white; font-size: 24px; font-weight: bold; margin-bottom: 16px; box-shadow: 0 4px 12px rgba(103, 80, 164, 0.3); }
        h1 { font-size: 22px; font-weight: 600; letter-spacing: -0.5px; color: #333; }

        .form-group { margin-bottom: 20px; position: relative; }
        .form-group label { display: block; font-size: 12px; font-weight: 600; color: #666; margin-bottom: 8px; margin-left: 4px; text-transform: uppercase; letter-spacing: 0.5px; }
        input {
            width: 100%;
            padding: 14px 16px;
            border: 2px solid transparent;
            border-radius: 12px;
            font-size: 16px;
            background: rgba(255,255,255,0.6);
            transition: all 0.2s;
            color: #333;
        }
        input:hover { background: rgba(255,255,255,0.8); }
        input:focus {
            border-color: var(--primary);
            background: #fff;
            box-shadow: 0 0 0 4px rgba(103, 80, 164, 0.1);
        }
        .hint { font-size: 11px; color: #888; margin-top: 6px; margin-left: 4px; }

        .btn {
            width: 100%;
            padding: 14px;
            background: var(--primary);
            color: white;
            border: none;
            border-radius: 12px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s;
            margin-top: 12px;
            box-shadow: 0 4px 12px rgba(103, 80, 164, 0.2);
        }
        .btn:hover { background: var(--primary-hover); transform: translateY(-2px); box-shadow: 0 6px 16px rgba(103, 80, 164, 0.3); }
        .btn:active { transform: scale(0.98); }

        .error-msg {
            background: rgba(255, 77, 79, 0.1);
            border: 1px solid rgba(255, 77, 79, 0.2);
            color: var(--error);
            padding: 12px;
            border-radius: 12px;
            font-size: 14px;
            margin-bottom: 20px;
            text-align: center;
            display: flex; align-items: center; justify-content: center; gap: 8px;
            animation: shake 0.3s ease-in-out;
        }
        .success-msg {
            background: rgba(27, 94, 32, 0.1);
            border: 1px solid rgba(27, 94, 32, 0.2);
            color: var(--success);
            padding: 12px;
            border-radius: 12px;
            font-size: 14px;
            margin-bottom: 20px;
            text-align: center;
            display: flex; align-items: center; justify-content: center; gap: 8px;
        }
        @keyframes shake { 0%, 100% { transform: translateX(0); } 25% { transform: translateX(-5px); } 75% { transform: translateX(5px); } }

        .footer { margin-top: 24px; text-align: center; font-size: 14px; color: #666; }
        .footer a { color: var(--primary); text-decoration: none; font-weight: 500; }
        .footer a:hover { text-decoration: underline; }

        .circle { position: absolute; border-radius: 50%; filter: blur(40px); opacity: 0.4; z-index: 0; }
        .c1 { top: -10%; left: -10%; width: 300px; height: 300px; background: #a18cd1; }
        .c2 { bottom: -10%; right: -10%; width: 250px; height: 250px; background: #fbc2eb; }

        @media (max-width: 480px) {
            .register-card { padding: 32px 24px; }
        }
    </style>
</head>
<body>
    <div class="circle c1"></div>
    <div class="circle c2"></div>

    <div class="register-card">
        <div class="logo-area">
            <div class="logo-icon">P</div>
            <h1>注册 PicAPI</h1>
        </div>

        <?php if (isset($error)): ?>
            <div class="error-msg">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>
        <?php if (isset($success)): ?>
            <div class="success-msg">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
                <?= htmlspecialchars($success) ?>
            </div>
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
            <button type="submit" class="btn" id="regBtn">注 册</button>
        </form>
        <script nonce="<?= \App\Core\SecurityMiddleware::getCspNonce() ?>">
            (function() {
                var form = document.getElementById('regForm');
                var btn = document.getElementById('regBtn');
                if (!form || !btn) return;
                var submitted = false;
                form.addEventListener('submit', function(e) {
                    if (submitted) { e.preventDefault(); return; }
                    submitted = true;
                    btn.disabled = true;
                    btn.textContent = '注册中...';
                    setTimeout(function() { submitted = false; btn.disabled = false; btn.textContent = '注 册'; }, 5000);
                });
            })();
        </script>

        <div class="footer">
            已有账号？<a href="/login">立即登录</a>
        </div>
    </div>
</body>
</html>
