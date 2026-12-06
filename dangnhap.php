
<?php
require_once "config.php";

if (!empty($_SESSION['user_id'])) {
    redirectHome();
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username === '' || $password === '') {
        $error = 'Vui lòng nhập tên tài khoản và mật khẩu.';
    } else {
        $stmt = $conn->prepare(
            "SELECT id, username, password FROM users WHERE username = ? LIMIT 1"
        );
        $stmt->bind_param("s", $username);
        $stmt->execute();

        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($user && password_verify($password, $user['password'])) {
            session_regenerate_id(true);

            $_SESSION['user_id'] = (int)$user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['speak_welcome'] = true;

            thongBao('success', 'Đăng nhập thành công.');
            redirectHome();
        } else {
            $error = 'Tên tài khoản hoặc mật khẩu không chính xác.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Đăng nhập - TASKFLOW</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background:#f3f5fb; min-height:100vh; display:grid; place-items:center; }
        .login-box { width:100%; max-width:420px; background:white; padding:30px; border-radius:16px; box-shadow:0 8px 30px #0001; }
        .brand { color:#4f46e5; font-size:28px; font-weight:bold; text-align:center; }
    </style>
</head>
<body>
<div class="login-box">
    <div class="brand mb-2">TASKFLOW</div>
    <h4 class="text-center mb-4">Đăng nhập</h4>

    <?php if ($error): ?>
        <div class="alert alert-danger"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="POST">
        <label class="form-label">Tên tài khoản</label>
        <input class="form-control mb-3" name="username"
               value="<?= e($_POST['username'] ?? '') ?>" required>

        <label class="form-label">Mật khẩu</label>
        <div class="input-group mb-3">
            <input class="form-control" type="password" name="password" id="password" required>
            <button class="btn btn-outline-secondary" type="button" id="togglePassword">Hiện</button>
        </div>

        <button class="btn btn-primary w-100">Đăng nhập</button>
    </form>

    <div class="d-flex justify-content-between mt-3">
        <a href="quenmatkhau.php">Quên mật khẩu?</a>
        <a href="dangky.php">Đăng ký</a>
    </div>
</div>

<script>
document.getElementById('togglePassword').addEventListener('click', function() {
    const input = document.getElementById('password');
    input.type = input.type === 'password' ? 'text' : 'password';
    this.textContent = input.type === 'password' ? 'Hiện' : 'Ẩn';
});
</script>
</body>
</html>
