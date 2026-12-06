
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $startDate = $_POST['start_date'] ?? '';
    $startTime = $_POST['start_time'] ?? '';
    $deadline = trim($_POST['deadline'] ?? '');
    $status = $_POST['status'] ?? 'Chưa bắt đầu';
    $projectId = (int)($_POST['project_id'] ?? 0);
    $tagIds = $_POST['tag_ids'] ?? [];
    $remindAt = trim($_POST['remind_at'] ?? '');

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

        if ($error === '' && $projectId > 0) {
            $check = $conn->prepare(
                "SELECT id FROM projects WHERE id = ? AND user_id = ?"
            );
            $check->bind_param("ii", $projectId, $userId);
            $check->execute();
            $validProject = $check->get_result()->num_rows > 0;
            $check->close();

            if (!$validProject) {
                $error = 'Dự án được chọn không hợp lệ.';
            }
        }

        if ($error === '' && count($tagIds) > 0) {
            $marks = implode(',', array_fill(0, count($tagIds), '?'));
            $types = 'i' . str_repeat('i', count($tagIds));
            $values = array_merge([$userId], $tagIds);

            $check = $conn->prepare(
                "SELECT COUNT(*) AS total FROM tags
                 WHERE user_id = ? AND id IN ($marks)"
            );
            $check->bind_param($types, ...$values);
            $check->execute();
            $validTags = (int)$check->get_result()->fetch_assoc()['total'];
            $check->close();

            if ($validTags !== count($tagIds)) {
                $error = 'Một hoặc nhiều nhãn không hợp lệ.';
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

                if ($projectId > 0) {
                    $stmt = $conn->prepare(
                        "INSERT INTO task_projects (task_id, project_id)
                         VALUES (?, ?)"
                    );
                    $stmt->bind_param("ii", $taskId, $projectId);
                    $stmt->execute();
                    $stmt->close();
                }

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

                thongBao('success', 'Đã thêm công việc. Mức ưu tiên: ' . $priority);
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
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4" style="max-width:850px">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3>Thêm công việc</h3>
        <a href="index.php" class="btn btn-outline-secondary">Quay lại</a>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger"><?= e($error) ?></div>
    <?php endif; ?>

    <div class="card shadow-sm">
        <div class="card-body p-4">
            <form method="POST">
                <label class="form-label">Tên công việc *</label>
                <input class="form-control mb-3" name="title"
                       value="<?= e($_POST['title'] ?? '') ?>" required>

                <label class="form-label">Mô tả</label>
                <textarea class="form-control mb-3" name="description" rows="3"><?= e($_POST['description'] ?? '') ?></textarea>

                <div class="row">
                    <div class="col-md-6">
                        <label class="form-label">Ngày bắt đầu *</label>
                        <input class="form-control mb-3" type="date"
                               name="start_date"
                               value="<?= e($_POST['start_date'] ?? date('Y-m-d')) ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Giờ bắt đầu *</label>
                        <input class="form-control mb-3" type="time"
                               name="start_time"
                               value="<?= e($_POST['start_time'] ?? '08:00') ?>" required>
                    </div>
                </div>

                <label class="form-label">Hạn hoàn thành</label>
                <input class="form-control mb-3" type="datetime-local"
                       name="deadline" value="<?= e($_POST['deadline'] ?? '') ?>">

                <label class="form-label">Mức ưu tiên</label>
                <input class="form-control mb-2" value="Tự động phân loại: Cao / Trung bình / Thấp" disabled>
                <div class="form-text mb-3">
                    Hệ thống phân loại dựa trên từ khóa trong tên và mô tả công việc.
                </div>

                <label class="form-label">Trạng thái</label>
                <select class="form-select mb-3" name="status">
                    <?php foreach (statusList() as $item): ?>
                        <option value="<?= e($item) ?>"
                            <?= ($_POST['status'] ?? 'Chưa bắt đầu') === $item ? 'selected' : '' ?>>
                            <?= e($item) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label class="form-label">Dự án</label>
                <select class="form-select mb-3" name="project_id">
                    <option value="0">Không chọn dự án</option>
                    <?php foreach ($projects as $project): ?>
                        <option value="<?= (int)$project['id'] ?>"
                            <?= (int)($_POST['project_id'] ?? 0) === (int)$project['id'] ? 'selected' : '' ?>>
                            <?= e($project['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label class="form-label">Nhãn</label>
                <select class="form-select mb-3" name="tag_ids[]" multiple size="4">
                    <?php foreach ($tags as $tag): ?>
                        <option value="<?= (int)$tag['id'] ?>"
                            <?= in_array((int)$tag['id'], $tagIds ?? [], true) ? 'selected' : '' ?>>
                            <?= e($tag['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text mb-3">Có thể chọn nhiều nhãn bằng cách giữ Ctrl.</div>

                <label class="form-label">Nhắc nhở thủ công</label>
                <input class="form-control mb-4" type="datetime-local"
                       name="remind_at" value="<?= e($_POST['remind_at'] ?? '') ?>">

                <button class="btn btn-primary w-100">Lưu công việc</button>
            </form>
        </div>
    </div>
</div>
</body>
</html>
