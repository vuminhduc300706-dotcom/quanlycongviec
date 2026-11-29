
<?php
require_once "config.php";
kiemTraDangNhap();

$userId = currentUserId();
$error = '';

/*
|--------------------------------------------------------------------------
| Hàm tự động phân loại mức ưu tiên
|--------------------------------------------------------------------------
| Dựa trên tên công việc, mô tả và tên các nhãn.
| Đây là phân loại theo từ khóa, không phải AI học máy.
*/
function phanLoaiUuTien($title, $description, $tagNames = []) {
    $content = $title . ' ' . $description . ' ' . implode(' ', $tagNames);

    if (function_exists('mb_strtolower')) {
        $content = mb_strtolower($content, 'UTF-8');
    } else {
        $content = strtolower($content);
    }

    $tuKhoaCao = [
        'gấp', 'khẩn cấp', 'khẩn',
        'ngay lập tức', 'quan trọng',
        'deadline', 'hạn chót',
        'thi', 'kiểm tra', 'nộp bài',
        'bảo vệ', 'báo cáo',
        'họp', 'sự cố', 'cấp bách'
    ];

    $tuKhoaThap = [
        'giải trí', 'xem phim',
        'nghe nhạc', 'tham khảo',
        'sắp xếp cá nhân',
        'việc phụ', 'không gấp',
        'dọn dẹp', 'mua sắm'
    ];

    foreach ($tuKhoaCao as $keyword) {
        if (strpos($content, $keyword) !== false) {
            return 'Cao';
        }
    }

    foreach ($tuKhoaThap as $keyword) {
        if (strpos($content, $keyword) !== false) {
            return 'Thấp';
        }
    }

    return 'Trung bình';
}

/*
|--------------------------------------------------------------------------
| Lấy danh sách dự án
|--------------------------------------------------------------------------
*/
$projects = $conn->prepare(
    "SELECT id, name
     FROM projects
     WHERE user_id = ?
     ORDER BY name"
);
$projects->bind_param("i", $userId);
$projects->execute();
$projectRows = $projects->get_result()->fetch_all(MYSQLI_ASSOC);
$projects->close();

/*
|--------------------------------------------------------------------------
| Lấy danh sách nhãn
|--------------------------------------------------------------------------
*/
$tags = $conn->prepare(
    "SELECT id, name
     FROM tags
     WHERE user_id = ?
     ORDER BY name"
);
$tags->bind_param("i", $userId);
$tags->execute();
$tagRows = $tags->get_result()->fetch_all(MYSQLI_ASSOC);
$tags->close();

/*
|--------------------------------------------------------------------------
| Xử lý thêm công việc
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');

    $startDate = $_POST['start_date'] ?? date('Y-m-d');
    $startTime = $_POST['start_time'] ?? '09:00';

    $deadlineInput = trim($_POST['deadline'] ?? '');

    $deadline = null;

    if ($deadlineInput !== '') {
        $deadline = str_replace('T', ' ', $deadlineInput);

        if (strlen($deadline) === 16) {
            $deadline .= ':00';
        }
    }

    // Mức ưu tiên sẽ được hệ thống tự phân loại.
    $priority = 'Trung bình';

    $status = $_POST['status'] ?? 'Chưa bắt đầu';

    $projectId = (int)($_POST['project_id'] ?? 0);

    $tagIds = $_POST['tag_ids'] ?? [];

    if (!is_array($tagIds)) {
        $tagIds = [];
    }

    $tagIds = array_unique(
        array_filter(
            array_map('intval', $tagIds),
            function ($id) {
                return $id > 0;
            }
        )
    );

    $remindInput = trim($_POST['remind_at'] ?? '');
    $remindAt = null;

    if ($remindInput !== '') {
        $remindAt = str_replace('T', ' ', $remindInput);

        if (strlen($remindAt) === 16) {
            $remindAt .= ':00';
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Kiểm tra dữ liệu
    |--------------------------------------------------------------------------
    */
    if ($title === '') {
        $error = 'Vui lòng nhập tên công việc.';
    } elseif (
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)
    ) {
        $error = 'Ngày bắt đầu không hợp lệ.';
    } elseif (
        !preg_match('/^\d{2}:\d{2}$/', $startTime)
    ) {
        $error = 'Giờ bắt đầu không hợp lệ.';
    } elseif (!in_array($status, statusList(), true)) {
        $error = 'Trạng thái không hợp lệ.';
    } else {

        /*
        |--------------------------------------------------------------------------
        | Lấy tên các nhãn hợp lệ thuộc tài khoản hiện tại
        |--------------------------------------------------------------------------
        */
        $tagNames = [];

        if (!empty($tagIds)) {
            $tagPlaceholders = implode(',', array_fill(0, count($tagIds), '?'));

            $sqlTags = "
                SELECT id, name
                FROM tags
                WHERE user_id = ?
                AND id IN ($tagPlaceholders)
            ";

            $tagStmt = $conn->prepare($sqlTags);

            $types = 'i' . str_repeat('i', count($tagIds));
            $params = array_merge([$userId], $tagIds);

            $tagStmt->bind_param($types, ...$params);
            $tagStmt->execute();

            $selectedTags = $tagStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $tagStmt->close();

            foreach ($selectedTags as $tag) {
                $tagNames[] = $tag['name'];
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Tự động xác định mức ưu tiên
        |--------------------------------------------------------------------------
        */
        $priority = phanLoaiUuTien(
            $title,
            $description,
            $tagNames
        );

        /*
        |--------------------------------------------------------------------------
        | Thêm công việc vào database
        |--------------------------------------------------------------------------
        */
        $stmt = $conn->prepare(
            "INSERT INTO tasks
            (
                user_id,
                title,
                description,
                start_time,
                priority,
                deadline,
                status,
                start_date
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );

        $stmt->bind_param(
            "isssssss",
            $userId,
            $title,
            $description,
            $startTime,
            $priority,
            $deadline,
            $status,
            $startDate
        );

        if ($stmt->execute()) {

            $taskId = $stmt->insert_id;
            $stmt->close();

            /*
            |--------------------------------------------------------------------------
            | Gắn dự án
            |--------------------------------------------------------------------------
            */
            if ($projectId > 0) {

                $p = $conn->prepare(
                    "INSERT IGNORE INTO task_projects
                    (task_id, project_id)
                    SELECT ?, id
                    FROM projects
                    WHERE id = ? AND user_id = ?"
                );

                $p->bind_param(
                    "iii",
                    $taskId,
                    $projectId,
                    $userId
                );

                $p->execute();
                $p->close();
            }

            /*
            |--------------------------------------------------------------------------
            | Gắn nhãn
            |--------------------------------------------------------------------------
            */
            foreach ($tagIds as $tid) {

                $t = $conn->prepare(
                    "INSERT IGNORE INTO task_tags
                    (task_id, tag_id)
                    SELECT ?, id
                    FROM tags
                    WHERE id = ? AND user_id = ?"
                );

                $t->bind_param(
                    "iii",
                    $taskId,
                    $tid,
                    $userId
                );

                $t->execute();
                $t->close();
            }

            /*
            |--------------------------------------------------------------------------
            | Tạo nhắc nhở thủ công nếu người dùng nhập thời gian
            |--------------------------------------------------------------------------
            */
            if ($remindAt !== null) {

                $r = $conn->prepare(
                    "INSERT INTO reminders
                    (task_id, remind_at, reminder_type)
                    VALUES (?, ?, 'manual')"
                );

                $r->bind_param(
                    "is",
                    $taskId,
                    $remindAt
                );

                $r->execute();
                $r->close();
            }

            /*
            |--------------------------------------------------------------------------
            | Tải tệp đính kèm
            |--------------------------------------------------------------------------
            */
            if (
                !empty($_FILES['attachment']['name']) &&
                $_FILES['attachment']['error'] === UPLOAD_ERR_OK
            ) {

                $allowed = [
                    'pdf', 'png', 'jpg', 'jpeg',
                    'doc', 'docx', 'txt'
                ];

                $originalName = $_FILES['attachment']['name'];

                $ext = strtolower(
                    pathinfo($originalName, PATHINFO_EXTENSION)
                );

                if (
                    in_array($ext, $allowed, true) &&
                    $_FILES['attachment']['size'] <= 5 * 1024 * 1024
                ) {

                    $dir = __DIR__ . '/uploads';

                    if (!is_dir($dir)) {
                        mkdir($dir, 0755, true);
                    }

                    $stored = bin2hex(random_bytes(16)) . '.' . $ext;

                    if (
                        move_uploaded_file(
                            $_FILES['attachment']['tmp_name'],
                            $dir . '/' . $stored
                        )
                    ) {

                        $a = $conn->prepare(
                            "INSERT INTO attachments
                            (task_id, original_name, stored_name)
                            VALUES (?, ?, ?)"
                        );

                        $a->bind_param(
                            "iss",
                            $taskId,
                            $originalName,
                            $stored
                        );

                        $a->execute();
                        $a->close();
                    }
                }
            }

            thongBao(
                'success',
                'Đã thêm công việc. Mức ưu tiên được hệ thống tự động phân loại: ' . $priority
            );

            redirectHome();

        } else {

            $error = 'Không thể thêm công việc: ' . $stmt->error;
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

    <title>Thêm công việc</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <style>
        body {
            background: #f5f7fb;
        }

        .panel {
            max-width: 850px;
            margin: 35px auto;
            background: white;
            padding: 28px;
            border-radius: 18px;
            box-shadow: 0 8px 30px #15233b0d;
        }

        .priority-note {
            background: #eef5ff;
            border: 1px solid #d8e7ff;
            border-radius: 10px;
            padding: 12px;
            color: #315b91;
            font-size: 14px;
        }
    </style>
</head>

<body>

<main class="panel">

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3>Thêm công việc</h3>

        <a href="index.php" class="btn btn-light">
            ← Quay lại
        </a>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data">

        <div class="mb-3">
            <label class="form-label">Tên công việc *</label>

            <input
                class="form-control"
                name="title"
                value="<?= e($_POST['title'] ?? '') ?>"
                required
                autofocus
            >
        </div>

        <div class="mb-3">
            <label class="form-label">Mô tả</label>

            <textarea
                class="form-control"
                name="description"
                rows="3"
            ><?= e($_POST['description'] ?? '') ?></textarea>
        </div>

        <div class="row">

            <div class="col-md-6 mb-3">
                <label class="form-label">Ngày bắt đầu</label>

                <input
                    class="form-control"
                    type="date"
                    name="start_date"
                    value="<?= e($_POST['start_date'] ?? date('Y-m-d')) ?>"
                    required
                >
            </div>

            <div class="col-md-6 mb-3">
                <label class="form-label">Giờ bắt đầu</label>

                <input
                    class="form-control"
                    type="time"
                    name="start_time"
                    value="<?= e($_POST['start_time'] ?? '09:00') ?>"
                    required
                >
            </div>

            <div class="col-md-6 mb-3">
                <label class="form-label">Hạn hoàn thành</label>

                <input
                    class="form-control"
                    type="datetime-local"
                    name="deadline"
                    value="<?= e($_POST['deadline'] ?? '') ?>"
                >
            </div>

            <div class="col-md-6 mb-3">
                <label class="form-label">Mức ưu tiên</label>

                <input
                    class="form-control"
                    value="Hệ thống tự động phân loại khi lưu"
                    disabled
                >

                <div class="priority-note mt-2">
                    Mức ưu tiên được xác định dựa trên tên công việc,
                    mô tả và các nhãn đã chọn.
                </div>
            </div>

            <div class="col-md-6 mb-3">
                <label class="form-label">Trạng thái</label>

                <select class="form-select" name="status">
                    <?php
                    $selectedStatus = $_POST['status'] ?? 'Chưa bắt đầu';
                    foreach (statusList() as $s):
                    ?>
                        <option
                            value="<?= e($s) ?>"
                            <?= $selectedStatus === $s ? 'selected' : '' ?>
                        >
                            <?= e($s) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-md-6 mb-3">
                <label class="form-label">Dự án</label>

                <select class="form-select" name="project_id">
                    <option value="0">Không thuộc dự án</option>

                    <?php foreach ($projectRows as $p): ?>
                        <option
                            value="<?= (int)$p['id'] ?>"
                            <?= (int)($_POST['project_id'] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>
                        >
                            <?= e($p['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-md-6 mb-3">
                <label class="form-label">Nhãn</label>

                <select class="form-select" name="tag_ids[]" multiple>
                    <?php foreach ($tagRows as $t): ?>
                        <option
                            value="<?= (int)$t['id'] ?>"
                            <?= in_array((int)$t['id'], array_map('intval', $_POST['tag_ids'] ?? []), true) ? 'selected' : '' ?>
                        >
                            <?= e($t['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <small class="text-muted">
                    Giữ Ctrl để chọn nhiều nhãn.
                </small>
            </div>

            <div class="col-md-6 mb-3">
                <label class="form-label">Nhắc nhở riêng</label>

                <input
                    class="form-control"
                    type="datetime-local"
                    name="remind_at"
                    value="<?= e($_POST['remind_at'] ?? '') ?>"
                >
            </div>

            <div class="col-md-6 mb-3">
                <label class="form-label">Tệp đính kèm</label>

                <input
                    class="form-control"
                    type="file"
                    name="attachment"
                    accept=".pdf,.png,.jpg,.jpeg,.doc,.docx,.txt"
                >

                <small class="text-muted">
                    Tối đa 5 MB.
                </small>
            </div>

        </div>

        <button type="submit" class="btn btn-primary">
            Lưu công việc
        </button>

        <a href="index.php" class="btn btn-light ms-2">
            Hủy
        </a>

    </form>

</main>

</body>
</html>
