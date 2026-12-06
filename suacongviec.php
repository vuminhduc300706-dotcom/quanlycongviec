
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

$stmt = $conn->prepare(
    "SELECT id, name FROM projects WHERE user_id = ? ORDER BY name"
);
$stmt->bind_param("i", $userId);
$stmt->execute();
$projects = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$stmt = $conn->prepare(
    "SELECT id, name FROM tags WHERE user_id = ? ORDER BY name"
);
$stmt->bind_param("i", $userId);
$stmt->execute();
$tags = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$stmt = $conn->prepare(
    "SELECT project_id FROM task_projects WHERE task_id = ? LIMIT 1"
);
$stmt->bind_param("i", $taskId);
$stmt->execute();
$currentProject = $stmt->get_result()->fetch_assoc();
$stmt->close();

$stmt = $conn->prepare(
    "SELECT tag_id FROM task_tags WHERE task_id = ?"
);
$stmt->bind_param("i", $taskId);
$stmt->execute();
$currentTags = array_map(
    'intval',
    array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'tag_id')
);
$stmt->close();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $startDate = $_POST['start_date'] ?? '';
    $startTime = $_POST['start_time'] ?? '';
    $deadlineInput = trim($_POST['deadline'] ?? '');
    $status = $_POST['status'] ?? '';
    $projectId = (int)($_POST['project_id'] ?? 0);
    $tagIds = $_POST['tag_ids'] ?? [];

    if (!is_array($tagIds)) {
        $tagIds = [];
    }

    $tagIds = array_values(array_unique(array_filter(
        array_map('intval', $tagIds),
        fn($id) => $id > 0
    )));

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

    if ($error === '' && $projectId > 0) {
        $check = $conn->prepare(
            "SELECT id FROM projects WHERE id = ? AND user_id = ?"
        );
        $check->bind_param("ii", $projectId, $userId);
        $check->execute();
        $valid = $check->get_result()->num_rows > 0;
        $check->close();

        if (!$valid) {
            $error = 'Dự án không hợp lệ.';
        }
    }

    if ($error === '' && $tagIds) {
        $marks = implode(',', array_fill(0, count($tagIds), '?'));
        $types = 'i' . str_repeat('i', count($tagIds));
        $values = array_merge([$userId], $tagIds);

        $check = $conn->prepare(
            "SELECT COUNT(*) AS total FROM tags
             WHERE user_id = ? AND id IN ($marks)"
        );
        $check->bind_param($types, ...$values);
        $check->execute();
        $count = (int)$check->get_result()->fetch_assoc()['total'];
        $check->close();

        if ($count !== count($tagIds)) {
            $error = 'Có nhãn không hợp lệ.';
        }
    }

    if ($error === '') {
        $priority = phanLoaiUuTienEdit($title, $description);

        $conn->begin_transaction();

        try {
            // Cập nhật công việc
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
                    $hasReminder = $checkReminder->get_result()->num_rows > 0;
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

            // Cập nhật dự án
            $stmt = $conn->prepare(
                "DELETE FROM task_projects WHERE task_id = ?"
            );
            $stmt->bind_param("i", $taskId);
            $stmt->execute();
            $stmt->close();

            if ($projectId > 0) {
                $stmt = $conn->prepare(
                    "INSERT INTO task_projects (task_id, project_id)
                     VALUES (?, ?)"
                );
                $stmt->bind_param("ii", $taskId, $projectId);
                $stmt->execute();
                $stmt->close();
            }

            // Cập nhật nhãn
            $stmt = $conn->prepare(
                "DELETE FROM task_tags WHERE task_id = ?"
            );
            $stmt->bind_param("i", $taskId);
            $stmt->execute();
            $stmt->close();

            if ($tagIds) {
                $stmt = $conn->prepare(
                    "INSERT INTO task_tags (task_id, tag_id) VALUES (?, ?)"
                );

                foreach ($tagIds as $tagId) {
                    $stmt->bind_param("ii", $taskId, $tagId);
                    $stmt->execute();
                }

                $stmt->close();
            }

            $conn->commit();

            thongBao('success', 'Đã cập nhật công việc và lời nhắc.');
            redirectHome();

        } catch (Throwable $exception) {
            $conn->rollback();
            $error = 'Không thể cập nhật công việc: ' . $exception->getMessage();
        }
    }

    $task['title'] = $title;
    $task['description'] = $description;
    $task['start_date'] = $startDate;
    $task['start_time'] = $startTime;
    $task['deadline'] = $deadline;
    $task['status'] = $status;
    $currentProject = ['project_id' => $projectId];
    $currentTags = $tagIds;
}

/* Hàm phân loại ưu tiên giống chức năng thêm việc */
function phanLoaiUuTienEdit($title, $description = '') {
    $text = mb_strtolower($title . ' ' . $description, 'UTF-8');

    foreach (['gấp', 'khẩn', 'deadline', 'thi', 'nộp bài', 'báo cáo', 'họp', 'sự cố'] as $word) {
        if (mb_strpos($text, $word) !== false) {
            return 'Cao';
        }
    }

    foreach (['giải trí', 'xem phim', 'nghe nhạc', 'tham khảo', 'việc phụ', 'không gấp', 'dọn dẹp', 'mua sắm'] as $word) {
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
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>

<body class="bg-light">
<div class="container py-4" style="max-width:850px">

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3>Sửa công việc</h3>
        <a href="index.php" class="btn btn-outline-secondary">Quay lại</a>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger"><?= e($error) ?></div>
    <?php endif; ?>

    <div class="card shadow-sm">
        <div class="card-body p-4">

            <form method="POST">
                <input type="hidden" name="task_id" value="<?= $taskId ?>">

                <label class="form-label">Tên công việc *</label>
                <input class="form-control mb-3" name="title"
                       value="<?= e($task['title']) ?>" required>

                <label class="form-label">Mô tả</label>
                <textarea class="form-control mb-3" name="description" rows="3"><?= e($task['description']) ?></textarea>

                <div class="row">
                    <div class="col-md-6">
                        <label class="form-label">Ngày bắt đầu</label>
                        <input class="form-control mb-3" type="date" name="start_date"
                               value="<?= e($task['start_date']) ?>" required>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Giờ bắt đầu</label>
                        <input class="form-control mb-3" type="time" name="start_time"
                               value="<?= e(substr($task['start_time'], 0, 5)) ?>" required>
                    </div>
                </div>

                <label class="form-label">Hạn hoàn thành</label>
                <input class="form-control mb-3" type="datetime-local"
                       name="deadline" value="<?= e($deadlineValue) ?>">

                <label class="form-label">Mức ưu tiên hiện tại</label>
                <input class="form-control mb-3"
                       value="<?= e($task['priority']) ?> (tự phân loại khi lưu)" disabled>

                <label class="form-label">Trạng thái</label>
                <select class="form-select mb-3" name="status">
                    <?php foreach (statusList() as $item): ?>
                        <option value="<?= e($item) ?>"
                            <?= $task['status'] === $item ? 'selected' : '' ?>>
                            <?= e($item) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label class="form-label">Dự án</label>
                <select class="form-select mb-3" name="project_id">
                    <option value="0">Không chọn dự án</option>
                    <?php foreach ($projects as $project): ?>
                        <option value="<?= (int)$project['id'] ?>"
                            <?= (int)($currentProject['project_id'] ?? 0) === (int)$project['id'] ? 'selected' : '' ?>>
                            <?= e($project['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label class="form-label">Nhãn</label>
                <select class="form-select mb-4" name="tag_ids[]" multiple size="4">
                    <?php foreach ($tags as $tag): ?>
                        <option value="<?= (int)$tag['id'] ?>"
                            <?= in_array((int)$tag['id'], $currentTags, true) ? 'selected' : '' ?>>
                            <?= e($tag['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <button class="btn btn-primary w-100">Lưu thay đổi</button>
            </form>

        </div>
    </div>
</div>
</body>
</html>
