
<?php
require_once "config.php";
kiemTraDangNhap();

$userId = (int) currentUserId();
$taskId = (int)($_GET['id'] ?? $_POST['task_id'] ?? 0);
$error = '';

if ($taskId <= 0) {
    thongBao('danger', 'Mã công việc không hợp lệ.');
    redirectHome();
}

$stmt = $conn->prepare(
    "SELECT * FROM tasks WHERE id = ? AND user_id = ? LIMIT 1"
);
$stmt->bind_param("ii", $taskId, $userId);
$stmt->execute();
$task = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$task) {
    thongBao('danger', 'Không tìm thấy công việc.');
    redirectHome();
}

// Lưu ngày giờ ban đầu để so sánh khi sửa
$originalStartDate = $task['start_date'];
$originalStartTime = substr($task['start_time'], 0, 5);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $startDate = $_POST['start_date'] ?? '';
    $startTime = $_POST['start_time'] ?? '';
    $deadlineInput = trim($_POST['deadline'] ?? '');
    $status = $_POST['status'] ?? '';

    if ($title === '') {
        $error = 'Vui lòng nhập tên công việc.';
    } elseif (
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)
        || !checkdate(
            (int)substr($startDate, 5, 2),
            (int)substr($startDate, 8, 2),
            (int)substr($startDate, 0, 4)
        )
    ) {
        $error = 'Ngày bắt đầu không hợp lệ.';
    } elseif (!preg_match('/^\d{2}:\d{2}$/', $startTime)) {
        $error = 'Giờ bắt đầu không hợp lệ.';
    } elseif (!in_array($status, statusList(), true)) {
        $error = 'Trạng thái không hợp lệ.';
    }

    $deadline = null;

    if ($error === '' && $deadlineInput !== '') {
        $deadlineDate = DateTime::createFromFormat(
            'Y-m-d\TH:i',
            $deadlineInput
        );

        if (!$deadlineDate) {
            $error = 'Hạn hoàn thành không hợp lệ.';
        } else {
            $deadline = $deadlineDate->format('Y-m-d H:i:s');
        }
    }

    if ($error === '') {
        $priority = phanLoaiUuTienEdit($title, $description);

        $conn->begin_transaction();

        try {
            // Cập nhật thông tin công việc
            $stmt = $conn->prepare(
                "UPDATE tasks
                 SET title = ?, description = ?, start_date = ?,
                     start_time = ?, deadline = ?, priority = ?, status = ?
                 WHERE id = ? AND user_id = ?"
            );

            $stmt->bind_param(
                "sssssssii",
                $title,
                $description,
                $startDate,
                $startTime,
                $deadline,
                $priority,
                $status,
                $taskId,
                $userId
            );

            if (!$stmt->execute()) {
                throw new Exception('Không thể cập nhật công việc.');
            }

            $stmt->close();

            // Nếu ngày hoặc giờ bắt đầu thay đổi thì cập nhật lời nhắc
            if (
                $startDate !== $originalStartDate ||
                $startTime !== $originalStartTime
            ) {
                $newRemindAt = $startDate . ' ' . $startTime . ':00';

                // Chỉ cập nhật lời nhắc bắt đầu, không đụng lời nhắc tuần
                $reminderStmt = $conn->prepare(
                    "UPDATE reminders
                     SET remind_at = ?,
                         is_sent = 0,
                         is_notified = 0
                     WHERE task_id = ?
                       AND reminder_type = 'start'"
                );

                if (!$reminderStmt) {
                    throw new Exception('Không thể chuẩn bị cập nhật lời nhắc.');
                }

                $reminderStmt->bind_param(
                    "si",
                    $newRemindAt,
                    $taskId
                );

                if (!$reminderStmt->execute()) {
                    throw new Exception('Không thể cập nhật lời nhắc.');
                }

                $updatedRows = $reminderStmt->affected_rows;
                $reminderStmt->close();

                // Nếu chưa có lời nhắc bắt đầu thì tạo mới
                if ($updatedRows === 0) {
                    $checkReminder = $conn->prepare(
                        "SELECT id FROM reminders
                         WHERE task_id = ?
                           AND reminder_type = 'start'
                         LIMIT 1"
                    );

                    if (!$checkReminder) {
                        throw new Exception('Không thể kiểm tra lời nhắc.');
                    }

                    $checkReminder->bind_param("i", $taskId);
                    $checkReminder->execute();

                    $hasReminder = $checkReminder
                        ->get_result()
                        ->num_rows > 0;

                    $checkReminder->close();

                    if (!$hasReminder) {
                        $reminderStmt = $conn->prepare(
                            "INSERT INTO reminders
                                (task_id, remind_at, is_sent, is_notified, reminder_type)
                             VALUES (?, ?, 0, 0, 'start')"
                        );

                        if (!$reminderStmt) {
                            throw new Exception('Không thể tạo lời nhắc mới.');
                        }

                        $reminderStmt->bind_param(
                            "is",
                            $taskId,
                            $newRemindAt
                        );

                        if (!$reminderStmt->execute()) {
                            throw new Exception('Không thể tạo lời nhắc mới.');
                        }

                        $reminderStmt->close();
                    }
                }
            }

            $conn->commit();

            thongBao('success', 'Đã cập nhật công việc và lời nhắc.');
            redirectHome();

        } catch (Throwable $exception) {
            $conn->rollback();
            $error = 'Không thể cập nhật công việc: ' . $exception->getMessage();
        }
    }

    // Giữ lại dữ liệu đã nhập nếu có lỗi
    $task['title'] = $title;
    $task['description'] = $description;
    $task['start_date'] = $startDate;
    $task['start_time'] = $startTime;
    $task['deadline'] = $deadline;
    $task['status'] = $status;
}

/* Hàm phân loại ưu tiên */
function phanLoaiUuTienEdit($title, $description = '') {
    $text = mb_strtolower($title . ' ' . $description, 'UTF-8');

    foreach (
        ['gấp', 'khẩn', 'deadline', 'thi', 'nộp bài', 'báo cáo', 'họp', 'sự cố']
        as $word
    ) {
        if (mb_strpos($text, $word) !== false) {
            return 'Cao';
        }
    }

    foreach (
        ['giải trí', 'xem phim', 'nghe nhạc', 'tham khảo', 'việc phụ',
         'không gấp', 'dọn dẹp', 'mua sắm']
        as $word
    ) {
        if (mb_strpos($text, $word) !== false) {
            return 'Thấp';
        }
    }

    return 'Trung bình';
}

$deadlineValue = '';

if (!empty($task['deadline'])) {
    $deadlineValue = date(
        'Y-m-d\TH:i',
        strtotime($task['deadline'])
    );
}
?>

<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Sửa công việc - TASKFLOW</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <style>
        body {
            min-height: 100vh;
            background:
                radial-gradient(circle at 8% 10%, #f0e8ff, transparent 27rem),
                radial-gradient(circle at 92% 85%, #e4f6ed, transparent 27rem),
                #f8f7fc;
            color: #514666;
        }

        .task-form-card {
            background: rgba(255,255,255,.94);
            border: 1px solid #e9e0f4;
            border-radius: 20px;
            box-shadow: 0 9px 28px rgba(117,94,158,.10);
        }

        h3 {
            font-weight: 850;
            background: linear-gradient(95deg,#7861b4,#d47fa7 55%,#69a995);
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
        }

        .form-control,
        .form-select {
            border: 1px solid #e3d9ef;
            border-radius: 11px;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #b69cde;
            box-shadow: 0 0 0 .2rem rgba(173,148,215,.16);
        }

        .btn {
            border-radius: 11px;
            font-weight: 650;
        }

        .btn-primary {
            border: 0;
            background: linear-gradient(110deg,#9b83d0,#c18fc8);
        }
    </style>
</head>

<body>
<div class="container py-4" style="max-width:850px">

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3>✿ Sửa công việc</h3>

        <a href="index.php" class="btn btn-outline-secondary">
            ← Quay lại
        </a>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="task-form-card">
        <div class="card-body p-4">

            <form method="POST">
                <input type="hidden" name="task_id" value="<?= $taskId ?>">

                <label class="form-label">Tên công việc *</label>
                <input
                    class="form-control mb-3"
                    name="title"
                    value="<?= e($task['title']) ?>"
                    required
                >

                <label class="form-label">Mô tả</label>
                <textarea
                    class="form-control mb-3"
                    name="description"
                    rows="3"
                ><?= e($task['description']) ?></textarea>

                <div class="row">
                    <div class="col-md-6">
                        <label class="form-label">Ngày bắt đầu</label>
                        <input
                            class="form-control mb-3"
                            type="date"
                            name="start_date"
                            value="<?= e($task['start_date']) ?>"
                            required
                        >
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Giờ bắt đầu</label>
                        <input
                            class="form-control mb-3"
                            type="time"
                            name="start_time"
                            value="<?= e(substr($task['start_time'], 0, 5)) ?>"
                            required
                        >
                    </div>
                </div>

                <label class="form-label">Hạn hoàn thành</label>
                <input
                    class="form-control mb-3"
                    type="datetime-local"
                    name="deadline"
                    value="<?= e($deadlineValue) ?>"
                >

                <label class="form-label">Mức ưu tiên hiện tại</label>
                <input
                    class="form-control mb-3"
                    value="<?= e($task['priority']) ?> (tự phân loại khi lưu)"
                    disabled
                >

                <label class="form-label">Trạng thái</label>
                <select class="form-select mb-4" name="status">
                    <?php foreach (statusList() as $item): ?>
                        <option
                            value="<?= e($item) ?>"
                            <?= $task['status'] === $item ? 'selected' : '' ?>
                        >
                            <?= e($item) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <button class="btn btn-primary w-100 py-2">
                    ✿ Lưu thay đổi
                </button>
            </form>

        </div>
    </div>
</div>
</body>
</html>
