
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
    } elseif (mb_strlen($username, 'UTF-8') > 100) {
        $error = 'Tên đăng nhập không được vượt quá 100 ký tự.';
    } elseif (strlen($password) < 6) {
        $error = 'Mật khẩu phải có ít nhất 6 ký tự.';
    } elseif ($password !== $confirm) {
        $error = 'Mật khẩu xác nhận không khớp.';
    } else {
        $check = $conn->prepare(
            "SELECT id FROM users WHERE username = ? LIMIT 1"
        );

        $check->bind_param("s", $username);
        $check->execute();
        $existing = $check->get_result()->fetch_assoc();
        $check->close();

        if ($existing) {
            $error = 'Tên đăng nhập đã tồn tại.';
        } else {
            $hashedPassword = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            $stmt = $conn->prepare(
                "INSERT INTO users (username, password) VALUES (?, ?)"
            );

            $stmt->bind_param(
                "ss",
                $username,
                $hashedPassword
            );

            if ($stmt->execute()) {
                $newUserId = (int)$conn->insert_id;
                $stmt->close();

                session_regenerate_id(true);

                $_SESSION['user_id'] = $newUserId;
                $_SESSION['username'] = $username;
                $_SESSION['speak_welcome'] = true;

                thongBao(
                    'success',
                    'Đăng ký thành công. Chào mừng bạn đến với hệ thống!'
                );

                redirectHome();
            } else {
                $error = 'Không thể tạo tài khoản. Vui lòng thử lại.';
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
<title>Đăng ký tài khoản</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #f5f7fb;
    font-family: Arial, sans-serif;
}
.register-box {
    width: 100%;
    max-width: 420px;
    background: white;
    padding: 30px;
    border-radius: 18px;
    box-shadow: 0 8px 30px #15233b12;
}
.register-box h2 {
    font-weight: 700;
    text-align: center;
    margin-bottom: 25px;
}
</style>
</head>

<body>

<div class="register-box">

    <h2>Đăng ký</h2>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <form method="post">

        <div class="mb-3">
            <label class="form-label">Tên đăng nhập</label>
            <input type="text"
                   name="username"
                   class="form-control"
                   value="<?= e($_POST['username'] ?? '') ?>"
                   maxlength="100"
                   required autofocus>
        </div>

        <div class="mb-3">
            <label class="form-label">Mật khẩu</label>

            <div class="input-group">
                <input type="password"
                       name="password"
                       id="password"
                       class="form-control"
                       required>

                <button type="button"
                        class="btn btn-outline-secondary"
                        onclick="togglePassword('password', this)">
                    Hiện
                </button>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label">Nhập lại mật khẩu</label>

            <div class="input-group">
                <input type="password"
                       name="confirm_password"
                       id="confirm_password"
                       class="form-control"
                       required>

                <button type="button"
                        class="btn btn-outline-secondary"
                        onclick="togglePassword('confirm_password', this)">
                    Hiện
                </button>
            </div>
        </div>

        <button class="btn btn-primary w-100">
            Tạo tài khoản
        </button>

    </form>

    <div class="text-center mt-3">
        Đã có tài khoản?
        <a href="dangnhap.php">Đăng nhập</a>
    </div>

</div>

<script>
function togglePassword(id, button) {
    const input = document.getElementById(id);

    if (input.type === 'password') {
        input.type = 'text';
        button.textContent = 'Ẩn';
    } else {
        input.type = 'password';
        button.textContent = 'Hiện';
    }
}
</script>

</body>
</html>
