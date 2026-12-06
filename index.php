
<?php
require_once "config.php";
kiemTraDangNhap();

$userId = (int) currentUserId();

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$statusList = ['Chưa bắt đầu', 'Đang thực hiện', 'Đã hoàn thành'];
$priorityList = ['Cao', 'Trung bình', 'Thấp'];

function jsonResponse($data, $statusCode = 200) {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function bindValues($stmt, $types, $values) {
    if (!$values) return;

    $refs = [];
    $refs[] = &$types;

    foreach ($values as $key => $value) {
        $refs[] = &$values[$key];
    }

    call_user_func_array([$stmt, 'bind_param'], $refs);
}

/* AJAX: Cập nhật trạng thái kéo thả */
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'update_task_status') {

    $taskId = (int)($_POST['task_id'] ?? 0);
    $newStatus = trim($_POST['status'] ?? '');

    if ($taskId <= 0 || !in_array($newStatus, $statusList, true)) {
        jsonResponse(['success' => false, 'message' => 'Dữ liệu không hợp lệ.'], 400);
    }

    $stmt = $conn->prepare(
        "UPDATE tasks SET status = ? WHERE id = ? AND user_id = ?"
    );

    $stmt->bind_param("sii", $newStatus, $taskId, $userId);
    $success = $stmt->execute();

    jsonResponse([
        'success' => $success,
        'message' => $success ? 'Đã cập nhật trạng thái.' : 'Không thể cập nhật.'
    ]);
}

if (isset($_GET['action']) && $_GET['action'] === 'due_reminders') {

    $sql = "
        SELECT
            t.id AS reminder_id,
            t.id AS task_id,
            t.title,
            CONCAT(t.start_date, ' ', t.start_time) AS remind_at
        FROM tasks t
        WHERE t.user_id = ?
          AND t.status <> 'Đã hoàn thành'
          AND CONCAT(t.start_date, ' ', t.start_time) <= NOW()
          AND CONCAT(t.start_date, ' ', t.start_time) >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)
         AND NOT EXISTS (
    SELECT 1
    FROM reminders r
    WHERE r.task_id = t.id
      AND r.reminder_type = 'start'
      AND r.remind_at = CONCAT(t.start_date, ' ', t.start_time)
      AND r.is_notified = 1
)
        ORDER BY t.start_date ASC, t.start_time ASC
        LIMIT 20
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        jsonResponse([]);
    }

    $stmt->bind_param("i", $userId);
    $stmt->execute();

    $result = $stmt->get_result();
    $reminders = [];

    while ($row = $result->fetch_assoc()) {
        $reminders[] = $row;
    }

    jsonResponse($reminders);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'mark_reminders') {

    $ids = $_POST['ids'] ?? [];

    if (!is_array($ids) || empty($ids)) {
        jsonResponse(['success' => true]);
    }

    $ids = array_values(array_unique(array_filter(
        array_map('intval', $ids),
        fn($id) => $id > 0
    )));

    if (!$ids) {
        jsonResponse(['success' => true]);
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids) + 1);
    $values = array_merge([$userId], $ids);

    // Đánh dấu lời nhắc bắt đầu đã tồn tại
    $sqlUpdate = "
        UPDATE reminders r
        INNER JOIN tasks t ON t.id = r.task_id
        SET r.is_notified = 1
        WHERE t.user_id = ?
          AND r.task_id IN ($placeholders)
          AND r.reminder_type = 'start'
    ";

    $stmt = $conn->prepare($sqlUpdate);

    if (!$stmt) {
        jsonResponse(['success' => false], 500);
    }

    bindValues($stmt, $types, $values);

    if (!$stmt->execute()) {
        jsonResponse(['success' => false], 500);
    }

    // Tạo dấu ghi nhận để không đọc lại lời nhắc
    $sqlInsert = "
        INSERT INTO reminders
            (task_id, remind_at, is_sent, is_notified, reminder_type)
        SELECT
            t.id,
            CONCAT(t.start_date, ' ', t.start_time),
            1,
            1,
            'start'
        FROM tasks t
        WHERE t.user_id = ?
          AND t.id IN ($placeholders)
          AND NOT EXISTS (
              SELECT 1
              FROM reminders r
              WHERE r.task_id = t.id
                AND r.reminder_type = 'start'
          )
    ";

    $stmt = $conn->prepare($sqlInsert);

    if (!$stmt) {
        jsonResponse(['success' => false], 500);
    }

    bindValues($stmt, $types, $values);
    $success = $stmt->execute();

    jsonResponse(['success' => $success]);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'update_auto_status') {

    $stmt = $conn->prepare("
        UPDATE tasks
        SET status = 'Đã hoàn thành'
        WHERE user_id = ?
          AND deadline IS NOT NULL
          AND deadline <> '0000-00-00 00:00:00'
          AND deadline <= NOW()
          AND status <> 'Đã hoàn thành'
    ");

    if (!$stmt) {
        jsonResponse(['success' => false], 500);
    }

    $stmt->bind_param("i", $userId);
    $success = $stmt->execute();

    jsonResponse(['success' => $success]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'bulk_delete') {

    $ids = $_POST['task_ids'] ?? [];

    if (!is_array($ids) || empty($ids)) {
        header("Location: index.php");
        exit;
    }

    $ids = array_values(array_filter(
        array_map('intval', $ids),
        fn($id) => $id > 0
    ));

    if ($ids) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $types = str_repeat('i', count($ids) + 1);
        $values = array_merge([$userId], $ids);

        $tables = [
            'reminders',
            'task_projects',
            'task_tags',
            'subtasks',
            'attachments'
        ];

        foreach ($tables as $table) {
            $sql = "
                DELETE child
                FROM `$table` child
                INNER JOIN tasks t ON t.id = child.task_id
                WHERE t.user_id = ?
                  AND t.id IN ($placeholders)
            ";

            $stmt = $conn->prepare($sql);

            if ($stmt) {
                bindValues($stmt, $types, $values);
                $stmt->execute();
            }
        }

        $sql = "
            DELETE FROM tasks
            WHERE user_id = ?
              AND id IN ($placeholders)
        ";

        $stmt = $conn->prepare($sql);

        if ($stmt) {
            bindValues($stmt, $types, $values);
            $stmt->execute();
        }
    }

    header("Location: index.php");
    exit;
}

/* Bộ lọc và chế độ hiển thị */
$search = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$priorityFilter = trim($_GET['priority'] ?? '');
$view = $_GET['view'] ?? 'list';

$allowedViews = ['list', 'board', 'calendar', 'timeline'];

if (!in_array($view, $allowedViews, true)) {
    $view = 'list';
}

$calendarMonth = $_GET['month'] ?? date('Y-m');

if (!preg_match('/^\d{4}-\d{2}$/', $calendarMonth)) {
    $calendarMonth = date('Y-m');
}

$timelineMode = $_GET['period'] ?? 'week';

if (!in_array($timelineMode, ['week', 'month', 'year'], true)) {
    $timelineMode = 'week';
}

/* Lấy danh sách công việc */
$sql = "
    SELECT
        t.*,
        GROUP_CONCAT(DISTINCT p.name SEPARATOR ', ') AS project_names,
        GROUP_CONCAT(DISTINCT g.name SEPARATOR ', ') AS tag_names
    FROM tasks t
    LEFT JOIN task_projects tp ON tp.task_id = t.id
    LEFT JOIN projects p ON p.id = tp.project_id
    LEFT JOIN task_tags tt ON tt.task_id = t.id
    LEFT JOIN tags g ON g.id = tt.tag_id
    WHERE t.user_id = ?
";

$params = [$userId];
$types = "i";

if ($search !== '') {
    $sql .= " AND (t.title LIKE ? OR t.description LIKE ?)";
    $keyword = '%' . $search . '%';
    $params[] = $keyword;
    $params[] = $keyword;
    $types .= "ss";
}

if ($statusFilter !== '' && in_array($statusFilter, $statusList, true)) {
    $sql .= " AND t.status = ?";
    $params[] = $statusFilter;
    $types .= "s";
}

if ($priorityFilter !== '' && in_array($priorityFilter, $priorityList, true)) {
    $sql .= " AND t.priority = ?";
    $params[] = $priorityFilter;
    $types .= "s";
}

$sql .= "
    GROUP BY t.id
    ORDER BY
        CASE t.priority
            WHEN 'Cao' THEN 1
            WHEN 'Trung bình' THEN 2
            WHEN 'Thấp' THEN 3
            ELSE 4
        END,
        t.start_date ASC,
        t.start_time ASC,
        t.id DESC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Lỗi truy vấn công việc: " . h($conn->error));
}

bindValues($stmt, $types, $params);
$stmt->execute();

$result = $stmt->get_result();
$tasks = [];

while ($row = $result->fetch_assoc()) {
    $tasks[] = $row;
}

/* Thống kê */
$totalTasks = count($tasks);
$completedTasks = 0;
$inProgressTasks = 0;
$notStartedTasks = 0;
$upcomingTasks = 0;

foreach ($tasks as $task) {
    if ($task['status'] === 'Đã hoàn thành') {
        $completedTasks++;
    } elseif ($task['status'] === 'Đang thực hiện') {
        $inProgressTasks++;
    } else {
        $notStartedTasks++;
    }

    if (!empty($task['start_date']) && $task['start_date'] >= date('Y-m-d')) {
        $upcomingTasks++;
    }
}

/* Gom công việc theo ngày */
$tasksByDate = [];

foreach ($tasks as $task) {
    if (!empty($task['start_date'])) {
        $date = substr($task['start_date'], 0, 10);
        $tasksByDate[$date][] = $task;
    }
}

/* Tạo dữ liệu lịch tháng */
$calendarDate = DateTime::createFromFormat('Y-m-d', $calendarMonth . '-01');

if (!$calendarDate) {
    $calendarDate = new DateTime(date('Y-m-01'));
}

$firstDay = clone $calendarDate;
$firstDay->modify('monday this week');

$lastDay = clone $calendarDate;
$lastDay->modify('last day of this month');
$lastDay->modify('sunday this week');

$calendarDays = [];
$day = clone $firstDay;

while ($day <= $lastDay) {
    $calendarDays[] = $day->format('Y-m-d');
    $day->modify('+1 day');
}

$previousMonth = (clone $calendarDate)->modify('-1 month')->format('Y-m');
$nextMonth = (clone $calendarDate)->modify('+1 month')->format('Y-m');

$monthNames = [
    1 => 'Tháng 1', 2 => 'Tháng 2', 3 => 'Tháng 3',
    4 => 'Tháng 4', 5 => 'Tháng 5', 6 => 'Tháng 6',
    7 => 'Tháng 7', 8 => 'Tháng 8', 9 => 'Tháng 9',
    10 => 'Tháng 10', 11 => 'Tháng 11', 12 => 'Tháng 12'
];

$currentMonthName = $monthNames[(int)$calendarDate->format('n')]
    . ' năm ' . $calendarDate->format('Y');

/* Dữ liệu Timeline */
$timelineItems = [];
$timelineMin = null;
$timelineMax = null;

foreach ($tasks as $task) {
    if (empty($task['start_date'])) {
        continue;
    }

    $startText = $task['start_date'] . ' ' .
        (!empty($task['start_time']) ? $task['start_time'] : '09:00:00');

    try {
        $start = new DateTime($startText);
    } catch (Exception $e) {
        continue;
    }

    if (!empty($task['deadline']) &&
        $task['deadline'] !== '0000-00-00 00:00:00') {
        try {
            $end = new DateTime($task['deadline']);
        } catch (Exception $e) {
            $end = clone $start;
            $end->modify('+1 day');
        }
    } else {
        $end = clone $start;
        $end->modify('+1 day');
    }

    if ($end <= $start) {
        $end = clone $start;
        $end->modify('+1 hour');
    }

    $startTimestamp = $start->getTimestamp();
    $endTimestamp = $end->getTimestamp();

    $timelineMin = $timelineMin === null
        ? $startTimestamp
        : min($timelineMin, $startTimestamp);

    $timelineMax = $timelineMax === null
        ? $endTimestamp
        : max($timelineMax, $endTimestamp);

    $timelineItems[] = [
        'id' => (int)$task['id'],
        'title' => $task['title'],
        'start' => $startTimestamp,
        'end' => $endTimestamp,
        'priority' => $task['priority'] ?? 'Thấp',
        'status' => $task['status']
    ];
}

if ($timelineMin !== null) {
    $timelineMin -= 7 * 86400;
    $timelineMax += 7 * 86400;
}

$pageTitle = 'Không gian công việc';
?>

<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($pageTitle) ?> - TASKFLOW</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">

    <style>
        :root {
            --bg: #f5f7fb;
            --surface: #ffffff;
            --text: #202938;
            --muted: #758195;
            --border: #e7ebf2;
            --primary: #5b67e8;
            --shadow: 0 5px 20px rgba(31, 45, 61, .05);
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font-family: Arial, sans-serif;
        }

        body.dark-mode {
            --bg: #151923;
            --surface: #202634;
            --text: #edf1f8;
            --muted: #a5afc0;
            --border: #343d4d;
            --primary: #8b91ff;
            --shadow: 0 5px 20px rgba(0, 0, 0, .15);
        }

        a { text-decoration: none; }

        .sidebar {
            width: 245px;
            position: fixed;
            inset: 0 auto 0 0;
            background: var(--surface);
            border-right: 1px solid var(--border);
            padding: 25px 17px;
            z-index: 10;
        }

        .brand {
            font-size: 25px;
            font-weight: 800;
            color: var(--primary);
            margin: 0 0 35px 12px;
            letter-spacing: 1px;
        }

        .nav-link-custom {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 14px;
            margin-bottom: 7px;
            color: var(--muted);
            border-radius: 10px;
            transition: .2s;
        }

        .nav-link-custom:hover,
        .nav-link-custom.active {
            background: rgba(91, 103, 232, .11);
            color: var(--primary);
        }

        .main {
            margin-left: 245px;
            padding: 28px;
            max-width: 1700px;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 25px;
        }

        .topbar h2 {
            font-size: 25px;
            font-weight: 750;
            margin: 0;
        }

        .surface {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 15px;
            box-shadow: var(--shadow);
        }

        .stat-card {
            padding: 20px;
            height: 100%;
        }

        .stat-number {
            font-size: 27px;
            font-weight: 800;
            margin-top: 8px;
        }

        .stat-label {
            color: var(--muted);
            font-size: 13px;
        }

        .search-box {
            display: flex;
            gap: 10px;
            padding: 15px;
            margin: 22px 0;
            flex-wrap: wrap;
        }

        .form-control,
        .form-select {
            background-color: var(--surface);
            color: var(--text);
            border-color: var(--border);
        }

        .form-control:focus,
        .form-select:focus {
            background-color: var(--surface);
            color: var(--text);
        }

        .task-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 13px;
            padding: 16px;
            margin-bottom: 12px;
            box-shadow: var(--shadow);
        }

        .task-title {
            font-weight: 700;
            color: var(--text);
        }

        .task-description {
            color: var(--muted);
            font-size: 13px;
            margin-top: 5px;
        }

        .task-meta {
            color: var(--muted);
            font-size: 12px;
            display: flex;
            gap: 13px;
            flex-wrap: wrap;
            margin-top: 12px;
        }

        .priority {
            display: inline-block;
            border-radius: 20px;
            padding: 4px 9px;
            font-size: 11px;
            font-weight: 700;
        }

        .priority-Cao {
            color: #dc3545;
            background: rgba(220, 53, 69, .12);
        }

        .priority-Trung-bình {
            color: #d18a00;
            background: rgba(255, 193, 7, .15);
        }

        .priority-Thấp {
            color: #198754;
            background: rgba(25, 135, 84, .12);
        }

        .status-label {
            font-size: 11px;
            border-radius: 20px;
            padding: 5px 9px;
            background: rgba(91, 103, 232, .12);
            color: var(--primary);
        }

        .view-tabs {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }

        .view-tabs a {
            color: var(--muted);
            border: 1px solid var(--border);
            padding: 8px 13px;
            border-radius: 9px;
            font-size: 13px;
        }

        .view-tabs a.active {
            background: var(--primary);
            border-color: var(--primary);
            color: white;
        }

        .board {
            display: grid;
            grid-template-columns: repeat(3, minmax(240px, 1fr));
            gap: 15px;
            overflow-x: auto;
            padding-bottom: 10px;
        }

        .board-column {
            background: rgba(120, 130, 150, .08);
            border: 1px dashed var(--border);
            border-radius: 13px;
            padding: 13px;
            min-height: 250px;
        }

        .board-column.drag-over {
            background: rgba(91, 103, 232, .12);
            border-color: var(--primary);
        }

        .board-column h6 {
            font-weight: 700;
            margin-bottom: 15px;
        }

        .board-task { cursor: grab; }

        .calendar-header,
        .calendar-grid {
            display: grid;
            grid-template-columns: repeat(7, minmax(0, 1fr));
            gap: 7px;
        }

        .calendar-header { margin-bottom: 7px; }

        .calendar-cell {
            min-height: 125px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 9px;
            padding: 8px;
            overflow: hidden;
        }

        .calendar-cell.other-month { opacity: .45; }

        .calendar-date {
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 7px;
        }

        .calendar-task {
            display: block;
            padding: 5px 6px;
            border-radius: 5px;
            margin-bottom: 5px;
            background: rgba(91, 103, 232, .12);
            color: var(--text);
            font-size: 10px;
            overflow-wrap: anywhere;
        }

        /* TIMELINE */
        .timeline-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 18px;
        }

        .timeline-viewport {
            width: 100%;
            overflow-x: auto;
            overflow-y: hidden;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--surface);
            scrollbar-width: thin;
            scrollbar-color: var(--primary) var(--border);
        }

        .timeline-viewport::-webkit-scrollbar { height: 10px; }
        .timeline-viewport::-webkit-scrollbar-thumb {
            background: var(--primary);
            border-radius: 10px;
        }

        .timeline-canvas {
            position: relative;
            min-height: 250px;
            padding: 15px 0 25px;
        }

        .timeline-ruler {
            position: relative;
            height: 48px;
            border-bottom: 2px solid #202020;
            margin-bottom: 15px;
        }

        .timeline-tick {
            position: absolute;
            bottom: 0;
            height: 15px;
            border-left: 1px solid #202020;
            font-size: 11px;
            color: var(--text);
            padding-left: 4px;
            white-space: nowrap;
        }

        .timeline-tick span {
            position: absolute;
            bottom: 18px;
            left: 3px;
        }

        .timeline-lanes {
            position: relative;
            min-height: 150px;
        }

        .timeline-lane {
            height: 42px;
            position: relative;
            border-bottom: 1px solid var(--border);
        }

        .timeline-bar {
            position: absolute;
            top: 8px;
            height: 25px;
            min-width: 5px;
            border-radius: 5px;
            padding: 4px 9px;
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            cursor: pointer;
            z-index: 2;
        }

        .timeline-bar.priority-high { background: #e35b65; }
        .timeline-bar.priority-medium { background: #e5a52e; }
        .timeline-bar.priority-low { background: #28a879; }

        .timeline-today {
            position: absolute;
            top: 0;
            bottom: 0;
            width: 0;
            border-left: 2px dashed #e53935;
            z-index: 5;
            pointer-events: none;
        }

        .timeline-today-label {
            position: absolute;
            top: -17px;
            left: 4px;
            color: #e53935;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        .timeline-slider {
            width: 100%;
            accent-color: var(--primary);
            cursor: pointer;
        }

        .timeline-legend {
            display: flex;
            flex-wrap: wrap;
            gap: 18px;
            margin-top: 15px;
            font-size: 12px;
            color: var(--muted);
        }

        .timeline-legend-item {
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .timeline-legend-color {
            width: 18px;
            height: 7px;
            border-radius: 3px;
        }

        .empty-state {
            text-align: center;
            color: var(--muted);
            padding: 40px 15px;
        }

        .btn-primary {
            background: var(--primary);
            border-color: var(--primary);
        }

        .btn-primary:hover {
            background: #4854d7;
            border-color: #4854d7;
        }

        .muted { color: var(--muted); }

        @media (max-width: 900px) {
            .sidebar {
                width: 70px;
                padding: 20px 8px;
            }

            .brand {
                font-size: 0;
                margin-left: 12px;
            }

            .brand:first-letter { font-size: 24px; }

            .nav-link-custom {
                justify-content: center;
                padding: 13px 5px;
                font-size: 0;
            }

            .nav-link-custom i { font-size: 19px; }

            .main {
                margin-left: 70px;
                padding: 17px;
            }
        }

        @media (max-width: 650px) {
            .topbar {
                align-items: flex-start;
                flex-direction: column;
            }

            .board { grid-template-columns: repeat(3, 260px); }

            .calendar-cell {
                min-height: 80px;
                padding: 4px;
            }

            .calendar-task { font-size: 9px; }

            .calendar-header,
            .calendar-grid { gap: 3px; }

            .calendar-date { font-size: 10px; }
        }
    </style>
</head>

<body>

<aside class="sidebar">
    <div class="brand">TASKFLOW</div>

    <a class="nav-link-custom active" href="index.php">
        <i class="bi bi-grid"></i> Tổng quan
    </a>

    <a class="nav-link-custom" href="index.php?view=list">
        <i class="bi bi-list-task"></i> Tất cả công việc
    </a>

    <a class="nav-link-custom" href="index.php?view=calendar">
        <i class="bi bi-calendar3"></i> Lịch công việc
    </a>

    <a class="nav-link-custom" href="index.php?view=board">
        <i class="bi bi-kanban"></i> Bảng công việc
    </a>

    <a class="nav-link-custom" href="index.php?view=timeline">
        <i class="bi bi-calendar-range"></i> Tuần / Tháng / Năm
    </a>

    <a class="nav-link-custom" href="caidat.php">
        <i class="bi bi-gear"></i> Cài đặt
    </a>

    <a class="nav-link-custom" href="taikhoan.php">
        <i class="bi bi-person-circle"></i> Tài khoản
    </a>

    <a class="nav-link-custom" href="dangxuat.php">
        <i class="bi bi-box-arrow-right"></i> Đăng xuất
    </a>
</aside>

<main class="main">

    <div class="topbar">
        <div>
            <h2>Không gian công việc</h2>
            <div class="muted small mt-1">
                Quản lý và theo dõi tiến độ công việc của bạn
            </div>
        </div>

        <div class="d-flex gap-2 flex-wrap">
            <button class="btn btn-outline-secondary" id="darkModeButton"
                    type="button" title="Đổi giao diện">
                <i class="bi bi-moon-stars"></i>
            </button>

            <button class="btn btn-outline-primary" type="button" id="voiceToggle">
                <i class="bi bi-volume-up"></i>
                <span id="voiceToggleText">Tắt nhắc giọng nói</span>
            </button>

            <a href="congviec.php" class="btn btn-primary">
                <i class="bi bi-plus-lg"></i> Thêm công việc
            </a>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-md-3 col-6">
            <div class="surface stat-card">
                <div class="stat-label">Tổng công việc</div>
                <div class="stat-number"><?= $totalTasks ?></div>
                <i class="bi bi-list-task muted"></i>
            </div>
        </div>

        <div class="col-md-3 col-6">
            <div class="surface stat-card">
                <div class="stat-label">Đã hoàn thành</div>
                <div class="stat-number text-success"><?= $completedTasks ?></div>
                <i class="bi bi-check-circle muted"></i>
            </div>
        </div>

        <div class="col-md-3 col-6">
            <div class="surface stat-card">
                <div class="stat-label">Đang thực hiện</div>
                <div class="stat-number text-primary"><?= $inProgressTasks ?></div>
                <i class="bi bi-arrow-repeat muted"></i>
            </div>
        </div>

        <div class="col-md-3 col-6">
            <div class="surface stat-card">
                <div class="stat-label">Chưa bắt đầu</div>
                <div class="stat-number text-warning"><?= $notStartedTasks ?></div>
                <i class="bi bi-hourglass muted"></i>
            </div>
        </div>
    </div>

    <form method="GET" class="surface search-box">
        <input type="hidden" name="view" value="<?= h($view) ?>">

        <input type="text" name="search" class="form-control flex-grow-1"
               placeholder="Tìm kiếm công việc..."
               value="<?= h($search) ?>">

        <select name="status" class="form-select" style="max-width:190px">
            <option value="">Tất cả trạng thái</option>
            <?php foreach ($statusList as $status): ?>
                <option value="<?= h($status) ?>"
                    <?= $statusFilter === $status ? 'selected' : '' ?>>
                    <?= h($status) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <select name="priority" class="form-select" style="max-width:160px">
            <option value="">Mọi mức ưu tiên</option>
            <?php foreach ($priorityList as $priority): ?>
                <option value="<?= h($priority) ?>"
                    <?= $priorityFilter === $priority ? 'selected' : '' ?>>
                    <?= h($priority) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <button class="btn btn-primary" type="submit">
            <i class="bi bi-search"></i> Tìm
        </button>

        <a href="index.php" class="btn btn-outline-secondary">Xóa lọc</a>
    </form>

    <div class="view-tabs">
        <a href="index.php?view=list"
           class="<?= $view === 'list' ? 'active' : '' ?>">
            <i class="bi bi-list-ul"></i> Danh sách
        </a>

        <a href="index.php?view=board"
           class="<?= $view === 'board' ? 'active' : '' ?>">
            <i class="bi bi-kanban"></i> Bảng
        </a>

        <a href="index.php?view=calendar"
           class="<?= $view === 'calendar' ? 'active' : '' ?>">
            <i class="bi bi-calendar3"></i> Lịch
        </a>

        <a href="index.php?view=timeline"
           class="<?= $view === 'timeline' ? 'active' : '' ?>">
            <i class="bi bi-calendar-range"></i> Tuần / Tháng / Năm
        </a>
    </div>

    <?php if ($view === 'list'): ?>

        <div class="d-flex justify-content-between align-items-center mb-3">
            <h5 class="fw-bold mb-0">Danh sách công việc</h5>

            <form method="POST" id="bulkDeleteForm">
                <input type="hidden" name="action" value="bulk_delete">
                <button type="submit" class="btn btn-outline-danger btn-sm">
                    <i class="bi bi-trash"></i> Xóa đã chọn
                </button>
            </form>
        </div>

        <?php if (empty($tasks)): ?>
            <div class="surface empty-state">
                <i class="bi bi-clipboard-check fs-1"></i>
                <h5 class="mt-3">Chưa có công việc</h5>
                <p>Hãy thêm công việc đầu tiên của bạn.</p>
                <a href="congviec.php" class="btn btn-primary">Thêm công việc</a>
            </div>
        <?php else: ?>

            <?php foreach ($tasks as $task): ?>
                <div class="task-card">
                    <div class="d-flex align-items-start gap-2">
                        <input type="checkbox"
                               class="form-check-input task-checkbox mt-1"
                               value="<?= (int)$task['id'] ?>">

                        <div class="flex-grow-1">
                            <div class="d-flex justify-content-between gap-2 flex-wrap">
                                <div>
                                    <a class="task-title"
                                       href="suacongviec.php?id=<?= (int)$task['id'] ?>">
                                        <?= h($task['title']) ?>
                                    </a>

                                    <div class="task-description">
                                        <?= h($task['description'] ?? '') ?>
                                    </div>
                                </div>

                                <div class="d-flex gap-2 flex-wrap align-items-start">
                                    <span class="priority priority-<?= h(str_replace(' ', '-', $task['priority'] ?? 'Thấp')) ?>">
                                        <?= h($task['priority'] ?? 'Thấp') ?>
                                    </span>

                                    <span class="status-label">
                                        <?= h($task['status']) ?>
                                    </span>
                                </div>
                            </div>

                            <div class="task-meta">
                                <?php if (!empty($task['start_date'])): ?>
                                    <span>
                                        <i class="bi bi-calendar"></i>
                                        <?= date('d/m/Y', strtotime($task['start_date'])) ?>
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($task['start_time'])): ?>
                                    <span>
                                        <i class="bi bi-clock"></i>
                                        <?= h(substr($task['start_time'], 0, 5)) ?>
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($task['deadline'])): ?>
                                    <span>
                                        <i class="bi bi-flag"></i>
                                        Hạn: <?= date('d/m/Y H:i', strtotime($task['deadline'])) ?>
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($task['project_names'])): ?>
                                    <span>
                                        <i class="bi bi-folder"></i>
                                        <?= h($task['project_names']) ?>
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($task['tag_names'])): ?>
                                    <span>
                                        <i class="bi bi-tags"></i>
                                        <?= h($task['tag_names']) ?>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <div class="d-flex gap-2 mt-3">
                                <a href="suacongviec.php?id=<?= (int)$task['id'] ?>"
                                   class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-pencil"></i> Sửa
                                </a>

                                <a href="xoacongviec.php?id=<?= (int)$task['id'] ?>"
                                   class="btn btn-sm btn-outline-danger"
                                   onclick="return confirm('Bạn có chắc muốn xóa công việc này?')">
                                    <i class="bi bi-trash"></i> Xóa
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>

        <?php endif; ?>

    <?php elseif ($view === 'board'): ?>

        <h5 class="fw-bold mb-3">Bảng trạng thái công việc</h5>

        <div class="board">
            <?php foreach ($statusList as $status): ?>
                <div class="board-column" data-status="<?= h($status) ?>">
                    <h6>
                        <?= h($status) ?>
                        <span class="muted">
                            (<?= count(array_filter($tasks, fn($t) => $t['status'] === $status)) ?>)
                        </span>
                    </h6>

                    <?php foreach ($tasks as $task): ?>
                        <?php if ($task['status'] === $status): ?>
                            <div class="task-card board-task"
                                 draggable="true"
                                 data-task-id="<?= (int)$task['id'] ?>">

                                <div class="fw-bold"><?= h($task['title']) ?></div>

                                <div class="task-description">
                                    <?= h($task['description'] ?? '') ?>
                                </div>

                                <div class="task-meta">
                                    <span><?= h($task['priority'] ?? '') ?></span>

                                    <?php if (!empty($task['start_date'])): ?>
                                        <span><?= date('d/m/Y', strtotime($task['start_date'])) ?></span>
                                    <?php endif; ?>
                                </div>

                                <a href="suacongviec.php?id=<?= (int)$task['id'] ?>"
                                   class="btn btn-sm btn-outline-primary mt-2">
                                    Chi tiết
                                </a>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="small muted mt-2">
            Kéo thẻ công việc sang cột khác để cập nhật trạng thái.
        </div>

    <?php elseif ($view === 'calendar'): ?>

        <div class="surface p-3">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <a class="btn btn-outline-secondary btn-sm"
                   href="?view=calendar&month=<?= h($previousMonth) ?>">
                    <i class="bi bi-chevron-left"></i>
                </a>

                <h5 class="fw-bold mb-0"><?= h($currentMonthName) ?></h5>

                <a class="btn btn-outline-secondary btn-sm"
                   href="?view=calendar&month=<?= h($nextMonth) ?>">
                    <i class="bi bi-chevron-right"></i>
                </a>
            </div>

            <div class="calendar-header text-center muted small fw-bold">
                <div>Thứ 2</div>
                <div>Thứ 3</div>
                <div>Thứ 4</div>
                <div>Thứ 5</div>
                <div>Thứ 6</div>
                <div>Thứ 7</div>
                <div>Chủ nhật</div>
            </div>

            <div class="calendar-grid">
                <?php foreach ($calendarDays as $date): ?>
                    <?php
                    $isOtherMonth = substr($date, 0, 7) !== $calendarMonth;
                    $isToday = $date === date('Y-m-d');
                    ?>

                    <div class="calendar-cell <?= $isOtherMonth ? 'other-month' : '' ?>"
                         style="<?= $isToday ? 'border:2px solid var(--primary)' : '' ?>">

                        <div class="calendar-date">
                            <?= date('d', strtotime($date)) ?>
                            <?php if ($isToday): ?>
                                <span class="text-primary">Hôm nay</span>
                            <?php endif; ?>
                        </div>

                        <?php foreach (($tasksByDate[$date] ?? []) as $task): ?>
                            <a class="calendar-task"
                               href="suacongviec.php?id=<?= (int)$task['id'] ?>"
                               title="<?= h($task['title']) ?>">
                                <?= h($task['title']) ?>
                            </a>
                        <?php endforeach; ?>

                    </div>
                <?php endforeach; ?>
            </div>
        </div>

<?php elseif ($view === 'timeline'): ?>

    <div class="surface p-3">

        <div class="timeline-toolbar">
            <div>
                <h5 class="fw-bold mb-1">Dòng thời gian công việc</h5>
                <div class="small muted">
                    Theo dõi thời gian bắt đầu và kết thúc của từng công việc.
                </div>
            </div>

            <div class="btn-group">
                <a href="?view=timeline&period=week"
                   class="btn btn-sm <?= $timelineMode === 'week' ? 'btn-primary' : 'btn-outline-primary' ?>">
                    Tuần
                </a>

                <a href="?view=timeline&period=month"
                   class="btn btn-sm <?= $timelineMode === 'month' ? 'btn-primary' : 'btn-outline-primary' ?>">
                    Tháng
                </a>

                <a href="?view=timeline&period=year"
                   class="btn btn-sm <?= $timelineMode === 'year' ? 'btn-primary' : 'btn-outline-primary' ?>">
                    Năm
                </a>
            </div>
        </div>

        <?php if (empty($timelineItems)): ?>

            <div class="empty-state">
                <i class="bi bi-calendar-range fs-1"></i>
                <p class="mt-2">
                    Chưa có công việc có ngày bắt đầu để hiển thị.
                </p>
            </div>

        <?php else: ?>

            <!-- KHUNG DÒNG THỜI GIAN -->
            <div class="timeline-viewport" id="timelineViewport">
                <div class="timeline-canvas" id="timelineCanvas">
                    <div class="timeline-ruler" id="timelineRuler"></div>
                    <div class="timeline-lanes" id="timelineLanes"></div>
                </div>
            </div>

            <!-- THANH TRƯỢT CUỘN NGANG -->
            <div class="mt-3">
                <input type="range"
                       min="0"
                       max="0"
                       value="0"
                       id="timelineSlider"
                       class="timeline-slider"
                       aria-label="Thanh trượt cuộn ngang">

                <div class="small muted mt-1">
                    Kéo thanh trượt để di chuyển ngang qua các mốc thời gian.
                </div>
            </div>

            <!-- ĐIỀU KHIỂN ĐƯỜNG QUÉT -->
            <div class="timeline-sweep-controls mt-3">

                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">

                    <div>
                        <strong>
                            <i class="bi bi-crosshair"></i>
                            Đường quét thời gian
                        </strong>

                        <div class="small muted" id="timelineSweepTime">
                            Đang cập nhật thời gian hiện tại...
                        </div>
                    </div>

                    <button type="button"
                            class="btn btn-sm btn-primary"
                            id="timelineLiveButton">
                        <i class="bi bi-clock-history"></i>
                        Về thời gian hiện tại
                    </button>

                </div>

                <input type="range"
                       min="0"
                       max="1000"
                       value="1000"
                       step="1"
                       id="timelineSweepSlider"
                       class="timeline-slider mt-2"
                       aria-label="Thanh trượt đường quét">

                <div class="small muted mt-1">
                    Kéo thanh này để xem trạng thái công việc tại từng thời điểm.
                    Nhấn "Về thời gian hiện tại" để tiếp tục tự động.
                </div>

            </div>

            <!-- THỐNG KÊ THEO ĐƯỜNG QUÉT -->
            <div class="timeline-sweep-summary mt-3"
                 id="timelineSweepSummary">

                <div class="sweep-summary-item">
                    <span class="sweep-dot upcoming"></span>
                    Sắp tới:
                    <strong id="sweepUpcoming">0</strong>
                </div>

                <div class="sweep-summary-item">
                    <span class="sweep-dot active"></span>
                    Đang diễn ra:
                    <strong id="sweepActive">0</strong>
                </div>

                <div class="sweep-summary-item">
                    <span class="sweep-dot completed"></span>
                    Đã hoàn thành:
                    <strong id="sweepCompleted">0</strong>
                </div>

                <div class="sweep-summary-item">
                    <span class="sweep-dot expired"></span>
                    Đã quá thời gian:
                    <strong id="sweepExpired">0</strong>
                </div>

            </div>

            <!-- CHÚ THÍCH MÀU -->
            <div class="timeline-legend">

                <div class="timeline-legend-item">
                    <span class="timeline-legend-color"
                          style="background:#e35b65"></span>
                    Ưu tiên Cao
                </div>

                <div class="timeline-legend-item">
                    <span class="timeline-legend-color"
                          style="background:#e5a52e"></span>
                    Ưu tiên Trung bình
                </div>

                <div class="timeline-legend-item">
                    <span class="timeline-legend-color"
                          style="background:#28a879"></span>
                    Ưu tiên Thấp
                </div>

                <div class="timeline-legend-item">
                    <span style="display:inline-block;width:18px;border-top:2px dashed #e53935"></span>
                    Hôm nay
                </div>

                <div class="timeline-legend-item">
                    <span style="display:inline-block;width:18px;border-top:3px dashed #e53935"></span>
                    Đường quét
                </div>

            </div>

            <!-- DỮ LIỆU TIMELINE -->
            <script id="timelineData" type="application/json"><?= json_encode(
                $timelineItems,
                JSON_UNESCAPED_UNICODE |
                JSON_HEX_TAG |
                JSON_HEX_APOS |
                JSON_HEX_QUOT |
                JSON_HEX_AMP
            ) ?></script>

            <script>
                window.timelineConfig = {
                    mode: <?= json_encode($timelineMode) ?>,
                    min: <?= (int)$timelineMin ?>,
                    max: <?= (int)$timelineMax ?>
                };
            </script>

        <?php endif; ?>

    </div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
</div>
<div class="mt-3">
    <input type="range" min="0" max="0" value="0"
           id="timelineSlider" class="timeline-slider"
           aria-label="Thanh trượt thời gian">
    <div class="small muted mt-1">
        Kéo thanh trượt để di chuyển ngang qua các mốc thời gian.
    </div>
</div>

<div class="timeline-sweep-controls mt-3">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <strong>Đường quét thời gian</strong>
            <div class="small muted" id="timelineSweepTime">
                Đang cập nhật thời gian hiện tại...
            </div>
        </div>

        <button type="button" class="btn btn-sm btn-primary"
                id="timelineLiveButton">
            <i class="bi bi-clock-history"></i>
            Về thời gian hiện tại
        </button>
    </div>

    <input type="range" min="0" max="1000" value="1000"
           step="1" id="timelineSweepSlider"
           class="timeline-slider mt-2"
           aria-label="Thanh trượt đường quét">

    <div class="small muted mt-1">
        Kéo để xem trạng thái công việc tại từng thời điểm.
        Nhấn "Về thời gian hiện tại" để tiếp tục tự động.
    </div>
</div>

<div class="timeline-sweep-summary mt-3" id="timelineSweepSummary">
    <div class="sweep-summary-item">
        <span class="sweep-dot upcoming"></span>
        Sắp tới: <strong id="sweepUpcoming">0</strong>
    </div>

    <div class="sweep-summary-item">
        <span class="sweep-dot active"></span>
        Đang diễn ra: <strong id="sweepActive">0</strong>
    </div>

    <div class="sweep-summary-item">
        <span class="sweep-dot completed"></span>
        Đã hoàn thành: <strong id="sweepCompleted">0</strong>
    </div>

    <div class="sweep-summary-item">
        <span class="sweep-dot expired"></span>
        Đã quá thời gian: <strong id="sweepExpired">0</strong>
    </div>
</div>

    <?php endif; ?>

    <div class="text-center muted small mt-4">
        TASKFLOW · Quản lý công việc cá nhân
    </div>

</main>

<script>
/* Chế độ tối */
const darkModeButton = document.getElementById('darkModeButton');

function applyDarkMode() {
    const enabled = localStorage.getItem('darkMode') === 'true';
    document.body.classList.toggle('dark-mode', enabled);

    if (darkModeButton) {
        darkModeButton.innerHTML = enabled
            ? '<i class="bi bi-sun"></i>'
            : '<i class="bi bi-moon-stars"></i>';
    }
}

applyDarkMode();

darkModeButton?.addEventListener('click', () => {
    const enabled = document.body.classList.toggle('dark-mode');
    localStorage.setItem('darkMode', enabled ? 'true' : 'false');
    applyDarkMode();
});

/* Xóa nhiều công việc */
const bulkDeleteForm = document.getElementById('bulkDeleteForm');

bulkDeleteForm?.addEventListener('submit', function(event) {
    const selected = document.querySelectorAll('.task-checkbox:checked');

    if (selected.length === 0) {
        event.preventDefault();
        alert('Bạn hãy chọn ít nhất một công việc.');
        return;
    }

    selected.forEach((checkbox) => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'task_ids[]';
        input.value = checkbox.value;
        bulkDeleteForm.appendChild(input);
    });
});

/* Kéo thả công việc ở chế độ bảng */
let draggedTask = null;

document.querySelectorAll('.board-task').forEach(card => {
    card.addEventListener('dragstart', function(event) {
        draggedTask = this;
        event.dataTransfer.setData('text/plain', this.dataset.taskId);
        event.dataTransfer.effectAllowed = 'move';
    });

    card.addEventListener('dragend', function() {
        draggedTask = null;
        document.querySelectorAll('.board-column').forEach(column => {
            column.classList.remove('drag-over');
        });
    });
});

document.querySelectorAll('.board-column').forEach(column => {
    column.addEventListener('dragover', function(event) {
        event.preventDefault();
        this.classList.add('drag-over');
    });

    column.addEventListener('dragleave', function(event) {
        if (!this.contains(event.relatedTarget)) {
            this.classList.remove('drag-over');
        }
    });

    column.addEventListener('drop', async function(event) {
        event.preventDefault();
        this.classList.remove('drag-over');

        const taskId = event.dataTransfer.getData('text/plain');
        const newStatus = this.dataset.status;

        if (!taskId || !newStatus || !draggedTask) return;

        const formData = new FormData();
        formData.append('action', 'update_task_status');
        formData.append('task_id', taskId);
        formData.append('status', newStatus);

        try {
            const response = await fetch('index.php', {
                method: 'POST',
                body: formData
            });

            const result = await response.json();

            if (result.success) {
                location.reload();
            } else {
                alert(result.message || 'Không thể cập nhật trạng thái.');
            }
        } catch (error) {
            alert('Có lỗi khi cập nhật trạng thái.');
        }
    });
});

/* TIMELINE - THUẬT TOÁN SWEEP LINE */
const timelineViewport = document.getElementById('timelineViewport');
const timelineCanvas = document.getElementById('timelineCanvas');
const timelineRuler = document.getElementById('timelineRuler');
const timelineLanes = document.getElementById('timelineLanes');
const timelineSlider = document.getElementById('timelineSlider');

function renderTimeline() {
    if (!timelineViewport || !timelineCanvas ||
        !timelineRuler || !timelineLanes) return;

    const dataElement = document.getElementById('timelineData');
    const tasks = JSON.parse(dataElement?.textContent || '[]');
    const config = window.timelineConfig;

    if (!tasks.length || !config) return;

    const DAY = 86400;
    const startTime = config.min;
    const endTime = config.max;
    const totalDays = Math.max(1, (endTime - startTime) / DAY);

    let pixelsPerDay = 75;

    if (config.mode === 'month') pixelsPerDay = 28;
    if (config.mode === 'year') pixelsPerDay = 12;

    const canvasWidth = Math.max(
        timelineViewport.clientWidth,
        Math.ceil(totalDays * pixelsPerDay)
    );

    timelineCanvas.style.width = canvasWidth + 'px';

    function getPosition(timestamp) {
        return ((timestamp - startTime) / DAY) * pixelsPerDay;
    }

    /* Vạch chia và số trên trục thời gian */
    timelineRuler.innerHTML = '';

    let tickDate = new Date(startTime * 1000);
    tickDate.setHours(0, 0, 0, 0);

    const stepDays = config.mode === 'week'
        ? 1
        : config.mode === 'month' ? 7 : 30;

    while (tickDate.getTime() / 1000 <= endTime) {
        const timestamp = tickDate.getTime() / 1000;
        const tick = document.createElement('div');

        tick.className = 'timeline-tick';
        tick.style.left = getPosition(timestamp) + 'px';

        let label;

        if (config.mode === 'year') {
            label = (tickDate.getMonth() + 1) + '/' + tickDate.getFullYear();
        } else {
            label = tickDate.getDate() + '/' + (tickDate.getMonth() + 1);
        }

        const number = document.createElement('span');
        number.textContent = label;
        tick.appendChild(number);
        timelineRuler.appendChild(tick);

        tickDate.setDate(tickDate.getDate() + stepDays);
    }

    /*
     * Sweep Line:
     * 1. Sắp xếp công việc theo thời điểm bắt đầu.
     * 2. Kiểm tra hàng đang có.
     * 3. Nếu hàng đã kết thúc trước công việc mới thì tái sử dụng.
     * 4. Nếu tất cả hàng đều đang bận thì tạo hàng mới.
     */
    const sortedTasks = [...tasks].sort((a, b) => {
        return a.start - b.start || a.end - b.end;
    });

    const laneEndTimes = [];
    const assignedTasks = [];

    sortedTasks.forEach(task => {
        let lane = laneEndTimes.findIndex(end => end <= task.start);

        if (lane === -1) {
            lane = laneEndTimes.length;
            laneEndTimes.push(task.end);
        } else {
            laneEndTimes[lane] = task.end;
        }

        assignedTasks.push({
            ...task,
            lane: lane
        });
    });

    /* Vẽ các hàng */
    timelineLanes.innerHTML = '';

    const laneCount = Math.max(1, laneEndTimes.length);
    timelineLanes.style.height = (laneCount * 42) + 'px';

    for (let i = 0; i < laneCount; i++) {
        const lane = document.createElement('div');
        lane.className = 'timeline-lane';
        lane.style.position = 'absolute';
        lane.style.left = '0';
        lane.style.right = '0';
        lane.style.top = (i * 42) + 'px';
        timelineLanes.appendChild(lane);
    }

    /* Vẽ các thanh công việc theo thời gian */
    assignedTasks.forEach(task => {
        const bar = document.createElement('a');

        bar.className = 'timeline-bar';

        if (task.priority === 'Cao') {
            bar.classList.add('priority-high');
        } else if (task.priority === 'Trung bình') {
            bar.classList.add('priority-medium');
        } else {
            bar.classList.add('priority-low');
        }

        const left = getPosition(task.start);
        const width = Math.max(5, getPosition(task.end) - left);

        bar.style.left = left + 'px';
        bar.style.width = width + 'px';
        bar.style.top = (task.lane * 42 + 8) + 'px';

        bar.href = 'suacongviec.php?id=' + encodeURIComponent(task.id);
        bar.textContent = task.title;
        bar.title = task.title + ' - ' + task.status;

        timelineLanes.appendChild(bar);
    });

    /* Vạch đỏ nét đứt đánh dấu hôm nay */
    const today = new Date();
    today.setHours(0, 0, 0, 0);

    const todayTimestamp = today.getTime() / 1000;

    if (todayTimestamp >= startTime && todayTimestamp <= endTime) {
        const marker = document.createElement('div');

        marker.className = 'timeline-today';
        marker.style.left = getPosition(todayTimestamp) + 'px';

        const label = document.createElement('span');
        label.className = 'timeline-today-label';
        label.textContent = 'Hôm nay';

        marker.appendChild(label);
        timelineCanvas.appendChild(marker);
    }

    updateTimelineSlider();
}

/* Đồng bộ thanh trượt */
function updateTimelineSlider() {
    if (!timelineViewport || !timelineSlider) return;

    const maxScroll = Math.max(
        0,
        timelineViewport.scrollWidth - timelineViewport.clientWidth
    );

    timelineSlider.max = maxScroll;
    timelineSlider.value = timelineViewport.scrollLeft;
    timelineSlider.disabled = maxScroll <= 0;
}

if (timelineViewport && timelineSlider) {
    renderTimeline();

    timelineViewport.addEventListener('scroll', () => {
        timelineSlider.value = timelineViewport.scrollLeft;
    });

    timelineSlider.addEventListener('input', () => {
        timelineViewport.scrollLeft = Number(timelineSlider.value);
    });

    window.addEventListener('resize', renderTimeline);
}

/* Giọng đọc trình duyệt */
const voiceToggle = document.getElementById('voiceToggle');
let voiceEnabled = localStorage.getItem('voiceReminder') !== 'false';
let availableVoices = [];
let selectedVoice = null;

function updateVoiceButton() {
    if (!voiceToggle) return;

    voiceToggle.innerHTML = voiceEnabled
        ? '<i class="bi bi-volume-up"></i> <span id="voiceToggleText">Tắt nhắc giọng nói</span>'
        : '<i class="bi bi-volume-mute"></i> <span id="voiceToggleText">Bật nhắc giọng nói</span>';
}

function loadVoices() {
    if (!('speechSynthesis' in window)) return;

    availableVoices = window.speechSynthesis.getVoices();

    const savedVoiceName = localStorage.getItem('selectedVoiceName');

    selectedVoice = availableVoices.find(
        voice => voice.name === savedVoiceName
    ) || availableVoices.find(
        voice => voice.lang.toLowerCase().startsWith('vi')
    ) || null;
}

if ('speechSynthesis' in window) {
    loadVoices();
    window.speechSynthesis.onvoiceschanged = loadVoices;
}
function speakText(message) {
    if (!voiceEnabled || !('speechSynthesis' in window)) {
        return Promise.resolve(false);
    }

    return new Promise((resolve) => {
        const utterance = new SpeechSynthesisUtterance(message);

        utterance.lang = 'vi-VN';
        utterance.rate = 0.95;
        utterance.pitch = 1;

        if (selectedVoice) {
            utterance.voice = selectedVoice;
        }

        utterance.onend = () => resolve(true);

        utterance.onerror = (event) => {
            console.error('Lỗi đọc thông báo:', event.error);
            resolve(false);
        };

        window.speechSynthesis.speak(utterance);
    });
}

voiceToggle?.addEventListener('click', () => {
    voiceEnabled = !voiceEnabled;

    localStorage.setItem('voiceReminder', voiceEnabled ? 'true' : 'false');
    updateVoiceButton();

    if (voiceEnabled) {
        speakText('Đã bật nhắc nhở bằng giọng nói.');
    } else if ('speechSynthesis' in window) {
        window.speechSynthesis.cancel();
    }
});

updateVoiceButton();

/* Kiểm tra lời nhắc định kỳ */
let reminderChecking = false;

async function checkDueReminders() {
    if (reminderChecking) return;

    reminderChecking = true;

    try {
        const response = await fetch('index.php?action=due_reminders', {
            cache: 'no-store'
        });

        if (!response.ok) {
            reminderChecking = false;
            return;
        }

        const reminders = await response.json();

        if (!Array.isArray(reminders) || reminders.length === 0) {
            reminderChecking = false;
            return;
        }

        const ids = reminders.map(item => item.reminder_id);
for (const reminder of reminders) {
    const message = 'Đã đến giờ thực hiện công việc: ' + reminder.title;

    if (voiceEnabled) {
        await speakText(message);
    } else {
        alert(message);
    }
}
        const formData = new FormData();
        formData.append('action', 'mark_reminders');

        ids.forEach(id => {
            formData.append('ids[]', id);
        });

        await fetch('index.php', {
            method: 'POST',
            body: formData
        });

    } catch (error) {
        console.error('Lỗi kiểm tra lời nhắc:', error);
    }

    reminderChecking = false;
}

/* Tự động cập nhật trạng thái */
async function updateAutomaticStatus() {
    const formData = new FormData();
    formData.append('action', 'update_auto_status');

    try {
        await fetch('index.php', {
            method: 'POST',
            body: formData
        });
    } catch (error) {
        console.error('Không thể cập nhật trạng thái tự động:', error);
    }
}

updateAutomaticStatus();
checkDueReminders();

setInterval(checkDueReminders, 1000);

/* Service Worker */
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('sw.js')
            .catch(error => {
                console.log('Không đăng ký được Service Worker:', error);
            });
    });
}
</script>

</body>
</html>