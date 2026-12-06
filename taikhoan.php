
<?php
require_once "config.php";
kiemTraDangNhap();

$userId = currentUserId();
$error = '';

$stmt = $conn->prepare("SELECT id, username, password FROM users WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    session_destroy();
    header("Location: dangnhap.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $currentPassword = $_POST['current_password'] ?? '';
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if ($username === '') {
        $error = 'Tên tài khoản không được để trống.';
    } elseif ($currentPassword === '') {
        $error = 'Vui lòng nhập mật khẩu hiện tại để xác nhận.';
    } elseif (!password_verify($currentPassword, $user['password'])) {
        $error = 'Mật khẩu hiện tại không chính xác.';
    } elseif ($newPassword !== '' && strlen($newPassword) < 6) {
        $error = 'Mật khẩu mới phải có ít nhất 6 ký tự.';
    } elseif ($newPassword !== '' && $newPassword !== $confirmPassword) {
        $error = 'Mật khẩu xác nhận không khớp.';
    } else {
        $check = $conn->prepare(
            "SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1"
        );
        $check->bind_param("si", $username, $userId);
        $check->execute();
        $exists = $check->get_result()->num_rows > 0;
        $check->close();

        if ($exists) {
            $error = 'Tên tài khoản này đã được sử dụng.';
        } else {
            if ($newPassword !== '') {
                $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

                $stmt = $conn->prepare(
                    "UPDATE users SET username = ?, password = ? WHERE id = ?"
                );
                $stmt->bind_param("ssi", $username, $hashedPassword, $userId);
            } else {
                $stmt = $conn->prepare(
                    "UPDATE users SET username = ? WHERE id = ?"
                );
                $stmt->bind_param("si", $username, $userId);
            }

            if ($stmt->execute()) {
                $_SESSION['username'] = $username;
                $stmt->close();

                thongBao('success', 'Thông tin tài khoản đã được cập nhật.');
                redirectHome();
            } else {
                $error = 'Không thể cập nhật tài khoản.';
                $stmt->close();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tài khoản - TASKFLOW</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-5" style="max-width:650px">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3>Thông tin tài khoản</h3>
        <a href="index.php" class="btn btn-outline-secondary">Quay lại</a>
    </div>

    <div class="card shadow-sm">
        <div class="card-body p-4">
            <?php if ($error): ?>
                <div class="alert alert-danger"><?= e($error) ?></div>
            <?php endif; ?>

            <form method="POST">
                <label class="form-label">Tên tài khoản</label>
                <input class="form-control mb-3" name="username"
                       value="<?= e($_POST['username'] ?? $user['username']) ?>" required>

                <hr>
                <p class="fw-bold">Xác nhận mật khẩu hiện tại</p>

                <label class="form-label">Mật khẩu hiện tại</label>
                <div class="input-group mb-3">
                    <input class="form-control password-field" type="password"
                           name="current_password" required>
                    <button class="btn btn-outline-secondary toggle-password" type="button">Hiện</button>
                </div>

                <hr>
                <p class="fw-bold">Đổi mật khẩu</p>
                <p class="text-muted small">Để trống nếu không muốn đổi mật khẩu.</p>

                <label class="form-label">Mật khẩu mới</label>
                <div class="input-group mb-3">
                    <input class="form-control password-field" type="password"
                           name="new_password">
                    <button class="btn btn-outline-secondary toggle-password" type="button">Hiện</button>
                </div>

                <label class="form-label">Xác nhận mật khẩu mới</label>
                <div class="input-group mb-4">
                    <input class="form-control password-field" type="password"
                           name="confirm_password">
                    <button class="btn btn-outline-secondary toggle-password" type="button">Hiện</button>
                </div>

                <button class="btn btn-primary w-100">Lưu thay đổi</button>
            </form>

            <hr>
            <a href="xoataikhoan.php" class="btn btn-outline-danger w-100">
                Xóa tài khoản
            </a>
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
