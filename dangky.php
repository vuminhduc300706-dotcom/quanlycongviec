
<?php
require_once "config.php";

if (!empty($_SESSION['user_id'])) {
    redirectHome();
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if ($username === '' || $password === '' || $confirm === '') {
        $error = 'Vui lòng nhập đầy đủ thông tin.';
    } elseif (mb_strlen($username) > 100) {
        $error = 'Tên tài khoản không được quá 100 ký tự.';
    } elseif (strlen($password) < 6) {
        $error = 'Mật khẩu phải có ít nhất 6 ký tự.';
    } elseif ($password !== $confirm) {
        $error = 'Mật khẩu xác nhận không khớp.';
    } else {
        $stmt = $conn->prepare(
            "SELECT id FROM users WHERE username = ? LIMIT 1"
        );
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $exists = $stmt->get_result()->num_rows > 0;
        $stmt->close();

        if ($exists) {
            $error = 'Tên tài khoản đã tồn tại.';
        } else {
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $conn->prepare(
                "INSERT INTO users (username, password) VALUES (?, ?)"
            );
            $stmt->bind_param("ss", $username, $hashedPassword);

            if ($stmt->execute()) {
                session_regenerate_id(true);

                $_SESSION['user_id'] = $stmt->insert_id;
                $_SESSION['username'] = $username;
                $_SESSION['speak_welcome'] = true;

                $stmt->close();

                thongBao('success', 'Đăng ký tài khoản thành công.');
                redirectHome();
            } else {
                $error = 'Không thể tạo tài khoản. Vui lòng thử lại.';
            }

            $stmt->close();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Đăng ký - TASKFLOW</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background:#f3f5fb; min-height:100vh; display:grid; place-items:center; }
        .register-box { width:100%; max-width:430px; background:white; padding:30px; border-radius:16px; box-shadow:0 8px 30px #0001; }
        .brand { color:#4f46e5; font-size:28px; font-weight:bold; text-align:center; }
    </style>
</head>
<body>
<div class="register-box">
    <div class="brand mb-2">TASKFLOW</div>
    <h4 class="text-center mb-4">Tạo tài khoản</h4>

    <?php if ($error): ?>
        <div class="alert alert-danger"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="POST">
        <label class="form-label">Tên tài khoản</label>
        <input class="form-control mb-3" name="username" maxlength="100"
               value="<?= e($_POST['username'] ?? '') ?>" required>

        <label class="form-label">Mật khẩu</label>
        <div class="input-group mb-3">
            <input class="form-control password-field" type="password" name="password" required>
            <button class="btn btn-outline-secondary toggle-password" type="button">Hiện</button>
        </div>

        <label class="form-label">Xác nhận mật khẩu</label>
        <div class="input-group mb-3">
            <input class="form-control password-field" type="password" name="confirm_password" required>
            <button class="btn btn-outline-secondary toggle-password" type="button">Hiện</button>
        </div>

        <button class="btn btn-primary w-100">Đăng ký</button>
    </form>

    <p class="text-center mt-3 mb-0">
        Đã có tài khoản? <a href="dangnhap.php">Đăng nhập</a>
    </p>
</div>

<script>
document.querySelectorAll('.toggle-password').forEach(button => {
    button.addEventListener('click', () => {
        const input = button.previousElementSibling;
        input.type = input.type === 'password' ? 'text' : 'password';
        button.textContent = input.type === 'password' ? 'Hiện' : 'Ẩn';
    });
});
</script>
</body>
</html>
