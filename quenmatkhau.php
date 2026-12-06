
<?php
require_once "config.php";

if (!empty($_SESSION['user_id'])) {
    redirectHome();
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if ($username === '' || $newPassword === '' || $confirmPassword === '') {
        $error = 'Vui lòng nhập đầy đủ thông tin.';
    } elseif (strlen($newPassword) < 6) {
        $error = 'Mật khẩu mới phải có ít nhất 6 ký tự.';
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'Mật khẩu xác nhận không khớp.';
    } else {
        $stmt = $conn->prepare(
            "SELECT id FROM users WHERE username = ? LIMIT 1"
        );
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$user) {
            $error = 'Không tìm thấy tài khoản.';
        } else {
            $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

            $stmt = $conn->prepare(
                "UPDATE users SET password = ? WHERE id = ?"
            );
            $stmt->bind_param("si", $hashedPassword, $user['id']);

            if ($stmt->execute()) {
                $success = 'Đổi mật khẩu thành công. Bạn có thể đăng nhập.';
            } else {
                $error = 'Không thể cập nhật mật khẩu.';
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
    <title>Quên mật khẩu - TASKFLOW</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-5" style="max-width:480px">
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h3 class="text-center text-primary fw-bold">TASKFLOW</h3>
            <h5 class="text-center mb-4">Đặt lại mật khẩu</h5>

            <?php if ($error): ?>
                <div class="alert alert-danger"><?= e($error) ?></div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert alert-success"><?= e($success) ?></div>
            <?php endif; ?>

            <form method="POST">
                <label class="form-label">Tên tài khoản</label>
                <input class="form-control mb-3" name="username"
                       value="<?= e($_POST['username'] ?? '') ?>" required>

                <label class="form-label">Mật khẩu mới</label>
                <div class="input-group mb-3">
                    <input class="form-control password-field" type="password"
                           name="new_password" required>
                    <button class="btn btn-outline-secondary toggle-password" type="button">Hiện</button>
                </div>

                <label class="form-label">Xác nhận mật khẩu mới</label>
                <div class="input-group mb-3">
                    <input class="form-control password-field" type="password"
                           name="confirm_password" required>
                    <button class="btn btn-outline-secondary toggle-password" type="button">Hiện</button>
                </div>

                <button class="btn btn-primary w-100">Cập nhật mật khẩu</button>
            </form>

            <div class="text-center mt-3">
                <a href="dangnhap.php">Quay lại đăng nhập</a>
            </div>
        </div>
    </div>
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
