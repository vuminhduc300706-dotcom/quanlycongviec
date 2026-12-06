
<?php
require_once "config.php";
kiemTraDangNhap();

$userId = currentUserId();
$error = '';

$stmt = $conn->prepare(
    "SELECT id, username, password FROM users WHERE id = ? LIMIT 1"
);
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
    $password = $_POST['password'] ?? '';
    $confirmation = trim($_POST['confirmation'] ?? '');

    if ($password === '') {
        $error = 'Vui lòng nhập mật khẩu.';
    } elseif (!password_verify($password, $user['password'])) {
        $error = 'Mật khẩu không chính xác.';
    } elseif ($confirmation !== 'XOA TAI KHOAN') {
        $error = 'Vui lòng nhập chính xác cụm từ XOA TAI KHOAN.';
    } else {
        $conn->begin_transaction();

        try {
            /* Lấy các công việc thuộc người dùng */
            $stmt = $conn->prepare(
                "SELECT id FROM tasks WHERE user_id = ?"
            );
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $taskRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            $taskIds = array_map(
                'intval',
                array_column($taskRows, 'id')
            );

            /* Xóa dữ liệu liên quan đến từng công việc */
            foreach ($taskIds as $taskId) {
                foreach ([
                    "DELETE FROM reminders WHERE task_id = ?",
                    "DELETE FROM subtasks WHERE task_id = ?",
                    "DELETE FROM attachments WHERE task_id = ?",
                    "DELETE FROM task_projects WHERE task_id = ?",
                    "DELETE FROM task_tags WHERE task_id = ?"
                ] as $sql) {
                    $delete = $conn->prepare($sql);
                    $delete->bind_param("i", $taskId);
                    $delete->execute();
                    $delete->close();
                }
            }

            /* Xóa công việc */
            $stmt = $conn->prepare(
                "DELETE FROM tasks WHERE user_id = ?"
            );
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $stmt->close();

            /* Xóa dự án và nhãn của người dùng */
            $stmt = $conn->prepare(
                "DELETE FROM projects WHERE user_id = ?"
            );
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $stmt->close();

            $stmt = $conn->prepare(
                "DELETE FROM tags WHERE user_id = ?"
            );
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $stmt->close();

            /* Xóa tài khoản */
            $stmt = $conn->prepare(
                "DELETE FROM users WHERE id = ?"
            );
            $stmt->bind_param("i", $userId);
            $stmt->execute();

            if ($stmt->affected_rows !== 1) {
                throw new Exception('Không xóa được tài khoản.');
            }

            $stmt->close();
            $conn->commit();

            $_SESSION = [];

            if (ini_get("session.use_cookies")) {
                $params = session_get_cookie_params();

                setcookie(
                    session_name(),
                    '',
                    time() - 42000,
                    $params['path'],
                    $params['domain'],
                    $params['secure'],
                    $params['httponly']
                );
            }

            session_destroy();

            header("Location: dangky.php");
            exit;

        } catch (Throwable $exception) {
            $conn->rollback();
            $error = 'Không thể xóa tài khoản. Vui lòng kiểm tra lại cơ sở dữ liệu.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Xóa tài khoản - TASKFLOW</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-5" style="max-width:550px">
    <div class="card shadow-sm border-danger">
        <div class="card-body p-4">
            <h3 class="text-danger text-center">Xóa tài khoản</h3>

            <div class="alert alert-danger mt-3">
                <strong>Cảnh báo:</strong> Thao tác này sẽ xóa tài khoản
                <strong><?= e($user['username']) ?></strong>, các công việc,
                dự án, nhãn và lời nhắc liên quan. Không thể hoàn tác.
            </div>

            <?php if ($error): ?>
                <div class="alert alert-warning"><?= e($error) ?></div>
            <?php endif; ?>

            <form method="POST">
                <label class="form-label">Mật khẩu hiện tại</label>
                <div class="input-group mb-3">
                    <input class="form-control" type="password"
                           name="password" id="password" required>
                    <button class="btn btn-outline-secondary" type="button"
                            id="togglePassword">Hiện</button>
                </div>

                <label class="form-label">
                    Nhập chính xác cụm từ: <strong>XOA TAI KHOAN</strong>
                </label>
                <input class="form-control mb-4" name="confirmation"
                       placeholder="XOA TAI KHOAN" required>

                <button class="btn btn-danger w-100"
                        onclick="return confirm('Bạn chắc chắn muốn xóa vĩnh viễn tài khoản?')">
                    Xóa tài khoản vĩnh viễn
                </button>
            </form>

            <a href="taikhoan.php" class="btn btn-outline-secondary w-100 mt-2">
                Hủy và quay lại
            </a>
        </div>
    </div>
</div>

<script>
document.getElementById('togglePassword').addEventListener('click', function () {
    const input = document.getElementById('password');
    input.type = input.type === 'password' ? 'text' : 'password';
    this.textContent = input.type === 'password' ? 'Hiện' : 'Ẩn';
});
</script>
</body>
</html>
