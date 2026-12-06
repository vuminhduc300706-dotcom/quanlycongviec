
<?php
require_once "config.php";
kiemTraDangNhap();

$userId = currentUserId();
$taskId = (int)($_GET['id'] ?? $_POST['task_id'] ?? 0);

if ($taskId <= 0) {
    thongBao('danger', 'Mã công việc không hợp lệ.');
    redirectHome();
}

$stmt = $conn->prepare(
    "SELECT id, title FROM tasks WHERE id = ? AND user_id = ? LIMIT 1"
);
$stmt->bind_param("ii", $taskId, $userId);
$stmt->execute();
$task = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$task) {
    thongBao('danger', 'Không tìm thấy công việc hoặc bạn không có quyền xóa.');
    redirectHome();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $conn->begin_transaction();

    try {
        $tables = [
            "DELETE FROM reminders WHERE task_id = ?",
            "DELETE FROM subtasks WHERE task_id = ?",
            "DELETE FROM attachments WHERE task_id = ?",
            "DELETE FROM task_projects WHERE task_id = ?",
            "DELETE FROM task_tags WHERE task_id = ?"
        ];

        foreach ($tables as $sql) {
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $taskId);
            $stmt->execute();
            $stmt->close();
        }

        $stmt = $conn->prepare(
            "DELETE FROM tasks WHERE id = ? AND user_id = ?"
        );
        $stmt->bind_param("ii", $taskId, $userId);
        $stmt->execute();

        if ($stmt->affected_rows !== 1) {
            throw new Exception('Không xóa được công việc.');
        }

        $stmt->close();
        $conn->commit();

        thongBao('success', 'Đã xóa công việc: ' . $task['title']);
        redirectHome();

    } catch (Throwable $exception) {
        $conn->rollback();
        thongBao('danger', 'Không thể xóa công việc. Vui lòng thử lại.');
        redirectHome();
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Xóa công việc - TASKFLOW</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-5" style="max-width:550px">
    <div class="card shadow-sm">
        <div class="card-body p-4 text-center">
            <h3 class="text-danger">Xác nhận xóa</h3>
            <p class="mt-3">Bạn có chắc chắn muốn xóa công việc này không?</p>
            <h5><?= e($task['title']) ?></h5>
            <p class="text-muted small">Các lời nhắc và dữ liệu liên quan đến công việc cũng sẽ bị xóa.</p>

            <form method="POST" class="d-flex justify-content-center gap-2 mt-4">
                <input type="hidden" name="task_id" value="<?= $taskId ?>">
                <button type="submit" class="btn btn-danger">Xác nhận xóa</button>
                <a href="index.php" class="btn btn-outline-secondary">Hủy</a>
            </form>
        </div>
    </div>
</div>
</body>
</html>
