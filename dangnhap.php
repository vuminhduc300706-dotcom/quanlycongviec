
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
        $error = 'Vui lòng nhập đầy đủ tên đăng nhập và mật khẩu.';
    } else {
        $stmt = $conn->prepare("
            SELECT id, username, password
            FROM users
            WHERE username = ?
            LIMIT 1
        ");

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
            $error = 'Sai tên đăng nhập hoặc mật khẩu.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Đăng nhập</title>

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
.login-box {
    width: 100%;
    max-width: 420px;
    background: white;
    padding: 30px;
    border-radius: 18px;
    box-shadow: 0 8px 30px #15233b12;
}
.login-box h2 {
    font-weight: 700;
    text-align: center;
    margin-bottom: 25px;
}
</style>
</head>

<body>
<div class="login-box">

    <h2>Đăng nhập</h2>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <?php hienThongBao(); ?>

    <form method="post">

        <div class="mb-3">
            <label class="form-label">Tên đăng nhập</label>
            <input type="text"
                   name="username"
                   class="form-control"
                   value="<?= e($_POST['username'] ?? '') ?>"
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

        <button class="btn btn-primary w-100">
            Đăng nhập
        </button>
    </form>

    <div class="text-center mt-3">
        <a href="quenmatkhau.php">Quên mật khẩu?</a>
    </div>

    <div class="text-center mt-2">
        Chưa có tài khoản?
        <a href="dangky.php">Đăng ký</a>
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
