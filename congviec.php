<?php
require_once "config.php";
kiemTraDangNhap();

$userId = currentUserId();
$error = '';

function phanLoaiUuTien($title, $description = '', $tagNames = []) {
    $text = mb_strtolower(
        $title . ' ' . $description . ' ' . implode(' ', $tagNames),
        'UTF-8'
    );

    $high = [
        'gấp', 'khẩn', 'deadline', 'thi', 'nộp bài',
        'báo cáo', 'họp', 'sự cố', 'quan trọng'
    ];

    $low = [
        'giải trí', 'xem phim', 'nghe nhạc',
        'tham khảo', 'sắp xếp', 'việc phụ',
        'không gấp', 'dọn dẹp', 'mua sắm'
    ];

    foreach ($high as $word) {
        if (mb_strpos($text, $word) !== false) {
            return 'Cao';
        }
    }

    foreach ($low as $word) {
        if (mb_strpos($text, $word) !== false) {
            return 'Thấp';
        }
    }

    return 'Trung bình';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $startDate = $_POST['start_date'] ?? '';
    $startTime = $_POST['start_time'] ?? '';
    $deadline = trim($_POST['deadline'] ?? '');
    $status = $_POST['status'] ?? 'Chưa bắt đầu';
    $remindAt = trim($_POST['remind_at'] ?? '');

    if ($title === '') {
        $error = 'Vui lòng nhập tên công việc.';
    } elseif (
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)
        || !strtotime($startDate)
    ) {
        $error = 'Ngày bắt đầu không hợp lệ.';
    } elseif (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $startTime)) {
        $error = 'Giờ bắt đầu không hợp lệ.';
    } elseif (!in_array($status, statusList(), true)) {
        $error = 'Trạng thái không hợp lệ.';
    } else {
        $priority = phanLoaiUuTien($title, $description);

        $deadlineValue = null;

        if ($deadline !== '') {
            $deadlineDate = DateTime::createFromFormat('Y-m-d\TH:i', $deadline);

            if (!$deadlineDate) {
                $error = 'Hạn hoàn thành không hợp lệ.';
            } else {
                $deadlineValue = $deadlineDate->format('Y-m-d H:i:s');
            }
        }

        $remindValue = null;

        if ($remindAt !== '') {
            $remindDate = DateTime::createFromFormat('Y-m-d\TH:i', $remindAt);

            if (!$remindDate) {
                $error = 'Thời gian nhắc nhở không hợp lệ.';
            } else {
                $remindValue = $remindDate->format('Y-m-d H:i:s');
            }
        }

        if ($error === '') {
            $conn->begin_transaction();

            try {
                $stmt = $conn->prepare(
                    "INSERT INTO tasks
                    (user_id, title, description, start_time, priority,
                     deadline, status, start_date)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
                );

                $stmt->bind_param(
                    "isssssss",
                    $userId,
                    $title,
                    $description,
                    $startTime,
                    $priority,
                    $deadlineValue,
                    $status,
                    $startDate
                );

                $stmt->execute();
                $taskId = $stmt->insert_id;
                $stmt->close();

                if ($remindValue !== null) {
                    $stmt = $conn->prepare(
                        "INSERT INTO reminders
                         (task_id, remind_at, is_sent, reminder_type)
                         VALUES (?, ?, 0, 'manual')"
                    );

                    $stmt->bind_param("is", $taskId, $remindValue);
                    $stmt->execute();
                    $stmt->close();
                }

                $conn->commit();

                thongBao(
                    'success',
                    'Đã thêm công việc. Mức ưu tiên: ' . $priority
                );

                redirectHome();

            } catch (Throwable $exception) {
                $conn->rollback();
                $error = 'Không thể lưu công việc: ' . $exception->getMessage();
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

    <title>Thêm công việc - TASKFLOW</title>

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
        <h3>✿ Thêm công việc</h3>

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

                <label class="form-label">Tên công việc *</label>
                <input
                    class="form-control mb-3"
                    name="title"
                    value="<?= e($_POST['title'] ?? '') ?>"
                    required
                >

                <label class="form-label">Mô tả</label>
                <textarea
                    class="form-control mb-3"
                    name="description"
                    rows="3"
                ><?= e($_POST['description'] ?? '') ?></textarea>

                <div class="row">
                    <div class="col-md-6">
                        <label class="form-label">Ngày bắt đầu *</label>
                        <input
                            class="form-control mb-3"
                            type="date"
                            name="start_date"
                            value="<?= e($_POST['start_date'] ?? date('Y-m-d')) ?>"
                            required
                        >
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Giờ bắt đầu *</label>
                        <input
                            class="form-control mb-3"
                            type="time"
                            name="start_time"
                            value="<?= e($_POST['start_time'] ?? '08:00') ?>"
                            required
                        >
                    </div>
                </div>

                <label class="form-label">Hạn hoàn thành</label>
                <input
                    class="form-control mb-3"
                    type="datetime-local"
                    name="deadline"
                    value="<?= e($_POST['deadline'] ?? '') ?>"
                >

                <label class="form-label">Mức ưu tiên</label>
                <input
                    class="form-control mb-2"
                    value="Tự động phân loại: Cao / Trung bình / Thấp"
                    disabled
                >

                <div class="form-text mb-3">
                    Hệ thống phân loại dựa trên từ khóa trong tên và mô tả công việc.
                </div>

                <label class="form-label">Trạng thái</label>
                <select class="form-select mb-3" name="status">
                    <?php foreach (statusList() as $item): ?>
                        <option
                            value="<?= e($item) ?>"
                            <?= ($_POST['status'] ?? 'Chưa bắt đầu') === $item ? 'selected' : '' ?>
                        >
                            <?= e($item) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label class="form-label">Nhắc nhở thủ công</label>
                <input
                    class="form-control mb-4"
                    type="datetime-local"
                    name="remind_at"
                    value="<?= e($_POST['remind_at'] ?? '') ?>"
                >

                <button class="btn btn-primary w-100 py-2">
                    ✿ Lưu công việc
                </button>

            </form>
        </div>
    </div>
</div>
</body>
</html>