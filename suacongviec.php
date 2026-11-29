
<?php
require_once "config.php";
kiemTraDangNhap();

$userId = currentUserId();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

$q = $conn->prepare(
    "SELECT * FROM tasks WHERE id=? AND user_id=?"
);
$q->bind_param("ii", $id, $userId);
$q->execute();
$task = $q->get_result()->fetch_assoc();
$q->close();

if (!$task) {
    thongBao('warning', 'Không tìm thấy công việc.');
    redirectHome();
}

$error = '';

/*
|--------------------------------------------------------------------------
| Tự động phân loại mức ưu tiên
|--------------------------------------------------------------------------
*/
function phanLoaiUuTienSua($title, $description, $tagNames = []) {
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
| Xử lý cập nhật công việc
|--------------------------------------------------------------------------
*/
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    !isset($_POST['add_subtask']) &&
    !isset($_POST['toggle_subtask']) &&
    !isset($_POST['delete_subtask'])
) {
    $title = trim($_POST['title'] ?? '');
    $desc = trim($_POST['description'] ?? '');

    $date = $_POST['start_date'] ?? $task['start_date'];
    $time = $_POST['start_time'] ?? $task['start_time'];

    $deadlineInput = trim($_POST['deadline'] ?? '');
    $deadline = null;

    if ($deadlineInput !== '') {
        $deadline = str_replace('T', ' ', $deadlineInput);

        if (strlen($deadline) === 16) {
            $deadline .= ':00';
        }
    }

    $status = $_POST['status'] ?? 'Chưa bắt đầu';

    if ($title === '') {
        $error = 'Tên công việc không được để trống.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $error = 'Ngày bắt đầu không hợp lệ.';
    } elseif (!preg_match('/^\d{2}:\d{2}$/', $time)) {
        $error = 'Giờ bắt đầu không hợp lệ.';
    } elseif (!in_array($status, statusList(), true)) {
        $error = 'Dữ liệu không hợp lệ.';
    } else {

        /*
        |--------------------------------------------------------------------------
        | Lấy nhãn hiện tại của công việc
        |--------------------------------------------------------------------------
        */
        $tagNames = [];

        $tagQuery = $conn->prepare(
            "SELECT tg.name
             FROM task_tags tt
             INNER JOIN tags tg ON tg.id = tt.tag_id
             WHERE tt.task_id = ? AND tg.user_id = ?"
        );

        $tagQuery->bind_param("ii", $id, $userId);
        $tagQuery->execute();

        $tagResult = $tagQuery->get_result();

        while ($row = $tagResult->fetch_assoc()) {
            $tagNames[] = $row['name'];
        }

        $tagQuery->close();

        /*
        |--------------------------------------------------------------------------
        | Tự động xác định mức ưu tiên mới
        |--------------------------------------------------------------------------
        */
        $priority = phanLoaiUuTienSua(
            $title,
            $desc,
            $tagNames
        );

        /*
        |--------------------------------------------------------------------------
        | Cập nhật database
        |--------------------------------------------------------------------------
        */
        $u = $conn->prepare(
            "UPDATE tasks
             SET title=?,
                 description=?,
                 start_date=?,
                 start_time=?,
                 priority=?,
                 deadline=?,
                 status=?
             WHERE id=? AND user_id=?"
        );

        $u->bind_param(
            "sssssssii",
            $title,
            $desc,
            $date,
            $time,
            $priority,
            $deadline,
            $status,
            $id,
            $userId
        );

        if ($u->execute()) {
            $u->close();

            thongBao(
                'success',
                'Đã cập nhật công việc. Mức ưu tiên mới: ' . $priority
            );

            redirectHome();
        }

        $error = 'Không thể cập nhật công việc.';
        $u->close();
    }
}

/*
|--------------------------------------------------------------------------
| Thêm công việc con
|--------------------------------------------------------------------------
*/
if (isset($_POST['add_subtask'])) {
    $st = trim($_POST['subtask_title'] ?? '');

    if ($st !== '') {
        $a = $conn->prepare(
            "INSERT INTO subtasks(task_id, title)
             VALUES (?, ?)"
        );

        $a->bind_param("is", $id, $st);
        $a->execute();
        $a->close();
    }

    header("Location: suacongviec.php?id=$id");
    exit;
}

/*
|--------------------------------------------------------------------------
| Hoàn thành / bỏ hoàn thành công việc con
|--------------------------------------------------------------------------
*/
if (isset($_POST['toggle_subtask'])) {
    $sid = (int)($_POST['subtask_id'] ?? 0);

    $a = $conn->prepare(
        "UPDATE subtasks
         SET is_done = 1 - is_done
         WHERE id = ? AND task_id = ?"
    );

    $a->bind_param("ii", $sid, $id);
    $a->execute();
    $a->close();

    header("Location: suacongviec.php?id=$id");
    exit;
}

/*
|--------------------------------------------------------------------------
| Xóa công việc con
|--------------------------------------------------------------------------
*/
if (isset($_POST['delete_subtask'])) {
    $sid = (int)($_POST['subtask_id'] ?? 0);

    $a = $conn->prepare(
        "DELETE FROM subtasks
         WHERE id = ? AND task_id = ?"
    );

    $a->bind_param("ii", $sid, $id);
    $a->execute();
    $a->close();

    header("Location: suacongviec.php?id=$id");
    exit;
}

/*
|--------------------------------------------------------------------------
| Lấy danh sách công việc con
|--------------------------------------------------------------------------
*/
$subs = $conn->prepare(
    "SELECT * FROM subtasks
     WHERE task_id=?
     ORDER BY id"
);

$subs->bind_param("i", $id);
$subs->execute();
$subRows = $subs->get_result()->fetch_all(MYSQLI_ASSOC);
$subs->close();

/*
|--------------------------------------------------------------------------
| Lấy danh sách tệp đính kèm
|--------------------------------------------------------------------------
*/
$att = $conn->prepare(
    "SELECT * FROM attachments
     WHERE task_id=?"
);

$att->bind_param("i", $id);
$att->execute();
$attRows = $att->get_result()->fetch_all(MYSQLI_ASSOC);
$att->close();
?>

<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Sửa công việc</title>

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
        <h3>Chi tiết công việc</h3>

        <a href="index.php" class="btn btn-light">
            ← Quay lại
        </a>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <form method="post">

        <input type="hidden" name="id" value="<?= $id ?>">

        <label class="form-label">Tên công việc</label>

        <input
            class="form-control mb-3"
            name="title"
            value="<?= e($_POST['title'] ?? $task['title']) ?>"
            required
        >

        <label class="form-label">Mô tả</label>

        <textarea
            class="form-control mb-3"
            name="description"
            rows="3"
        ><?= e($_POST['description'] ?? $task['description']) ?></textarea>

        <div class="row">

            <div class="col-md-6 mb-3">
                <label class="form-label">Ngày bắt đầu</label>

                <input
                    class="form-control"
                    type="date"
                    name="start_date"
                    value="<?= e($_POST['start_date'] ?? $task['start_date']) ?>"
                    required
                >
            </div>

            <div class="col-md-6 mb-3">
                <label class="form-label">Giờ bắt đầu</label>

                <input
                    class="form-control"
                    type="time"
                    name="start_time"
                    value="<?= e($_POST['start_time'] ?? substr($task['start_time'], 0, 5)) ?>"
                    required
                >
            </div>

            <div class="col-md-6 mb-3">
                <label class="form-label">Hạn hoàn thành</label>

                <input
                    class="form-control"
                    type="datetime-local"
                    name="deadline"
                    value="<?= !empty($task['deadline'])
                        ? e(date('Y-m-d\TH:i', strtotime($task['deadline'])))
                        : '' ?>"
                >
            </div>

            <div class="col-md-6 mb-3">
                <label class="form-label">Mức ưu tiên hiện tại</label>

                <input
                    class="form-control"
                    value="<?= e($task['priority']) ?> - Sẽ tự phân loại lại khi lưu"
                    disabled
                >

                <div class="priority-note mt-2">
                    Hệ thống tự xác định mức ưu tiên dựa trên
                    tên công việc, mô tả và nhãn hiện tại.
                </div>
            </div>

            <div class="col-md-6 mb-3">
                <label class="form-label">Trạng thái</label>

                <select class="form-select" name="status">
                    <?php foreach (statusList() as $s): ?>
                        <option
                            value="<?= e($s) ?>"
                            <?= ($_POST['status'] ?? $task['status']) === $s ? 'selected' : '' ?>
                        >
                            <?= e($s) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

        </div>

        <button type="submit" class="btn btn-primary">
            Lưu thay đổi
        </button>

    </form>

    <hr>

    <h5>Checklist công việc con</h5>

    <form method="post" class="d-flex gap-2 mb-3">

        <input
            class="form-control"
            name="subtask_title"
            placeholder="Tên việc nhỏ..."
            required
        >

        <button
            class="btn btn-outline-primary"
            name="add_subtask"
            value="1"
        >
            Thêm
        </button>

    </form>

    <?php foreach ($subRows as $s): ?>

        <div class="d-flex align-items-center gap-2 border-bottom py-2">

            <form method="post">
                <input
                    type="hidden"
                    name="subtask_id"
                    value="<?= (int)$s['id'] ?>"
                >

                <button
                    class="btn btn-sm btn-outline-success"
                    name="toggle_subtask"
                    value="1"
                >
                    <?= $s['is_done'] ? '✓' : '○' ?>
                </button>
            </form>

            <span class="<?= $s['is_done']
                ? 'text-decoration-line-through text-muted'
                : '' ?>">
                <?= e($s['title']) ?>
            </span>

            <form method="post" class="ms-auto">
                <input
                    type="hidden"
                    name="subtask_id"
                    value="<?= (int)$s['id'] ?>"
                >

                <button
                    class="btn btn-sm btn-outline-danger"
                    name="delete_subtask"
                    value="1"
                >
                    Xóa
                </button>
            </form>

        </div>

    <?php endforeach; ?>

    <hr>

    <h5>Tệp đính kèm</h5>

    <?php if (!$attRows): ?>
        <p class="text-muted">Chưa có tệp đính kèm.</p>
    <?php endif; ?>

    <?php foreach ($attRows as $a): ?>
        <p>
            <a
                href="uploads/<?= rawurlencode($a['stored_name']) ?>"
                target="_blank"
                rel="noopener"
            >
                <?= e($a['original_name']) ?>
            </a>
        </p>
    <?php endforeach; ?>

</main>

</body>
</html>
