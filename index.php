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
            t.description,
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
    $updatedCount = $success ? $stmt->affected_rows : 0;

    jsonResponse([
        'success' => $success,
        'updated' => $updatedCount
    ]);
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

$allowedViews = ['list', 'board', 'calendar', 'timeline', 'completed'];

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

/* Tách công việc đã hoàn thành */
if ($view === 'completed') {
    $sql .= " AND t.status = 'Đã hoàn thành'";
} elseif (!in_array($view, ['timeline', 'board'], true)) {
    // Trang thường ẩn việc đã hoàn thành; riêng Bảng phải hiện đủ 3 cột,
    // bao gồm cả công việc đã hoàn thành và số lượng của cột này.
    $sql .= " AND t.status <> 'Đã hoàn thành'";
}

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

/* Thống kê tổng quan: luôn đếm TOÀN BỘ công việc của tài khoản,
   không phụ thuộc trang đang xem, bộ lọc hay trạng thái hoàn thành. */
$statsSql = "
    SELECT
        COUNT(*) AS total_tasks,
        COALESCE(SUM(status = 'Đã hoàn thành'), 0) AS completed_tasks,
        COALESCE(SUM(status = 'Đang thực hiện'), 0) AS in_progress_tasks,
        COALESCE(SUM(status = 'Chưa bắt đầu'), 0) AS not_started_tasks
    FROM tasks
    WHERE user_id = ?
";

$statsStmt = $conn->prepare($statsSql);

if (!$statsStmt) {
    die("Lỗi truy vấn thống kê: " . h($conn->error));
}

$statsStmt->bind_param("i", $userId);
$statsStmt->execute();
$statsResult = $statsStmt->get_result();
$stats = $statsResult->fetch_assoc() ?: [];

$totalTasks = (int)($stats['total_tasks'] ?? 0);
$completedTasks = (int)($stats['completed_tasks'] ?? 0);
$inProgressTasks = (int)($stats['in_progress_tasks'] ?? 0);
$notStartedTasks = (int)($stats['not_started_tasks'] ?? 0);
$upcomingTasks = 0;

foreach ($tasks as $task) {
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

        /* SWEEP LINE: kéo thủ công và tự động theo thời gian thực */
        .timeline-sweep-line {
            position: absolute;
            top: 0;
            bottom: 0;
            width: 20px;
            z-index: 20;
            cursor: ew-resize;
            touch-action: none;
            transform: translateX(-50%);
        }

        .timeline-sweep-line::before {
            content: "";
            position: absolute;
            left: 9px;
            top: 0;
            bottom: 0;
            border-left: 3px dashed #e53935;
            pointer-events: none;
        }

        .timeline-sweep-label {
            position: absolute;
            top: 2px;
            left: 50%;
            transform: translateX(-50%);
            padding: 4px 7px;
            border-radius: 5px;
            background: #e53935;
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
            pointer-events: none;
        }

        .timeline-bar.is-past {
            opacity: .28;
            filter: grayscale(.4);
        }

        .timeline-bar.is-hidden-past { display: none; }
        .timeline-bar.state-completed { text-decoration: line-through; }
        .timeline-bar.state-expired { outline: 2px solid #7b1e27; }
        .timeline-bar.state-active { outline: 2px solid rgba(255,255,255,.9); }

        .timeline-options {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
            margin: 12px 0;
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

        /* TASKFLOW UI REFRESH - giữ nguyên cấu trúc và chức năng */
        :root {
            --bg: #f4f6fc;
            --surface: #ffffff;
            --text: #20283a;
            --muted: #778198;
            --border: #e8ebf4;
            --primary: #6268df;
            --shadow: 0 8px 26px rgba(38, 48, 92, .065);
        }

        body {
            background:
                radial-gradient(circle at 88% 2%, rgba(112, 119, 235, .07), transparent 25%),
                var(--bg);
            font-family: Inter, "Segoe UI", Arial, sans-serif;
            letter-spacing: .05px;
        }

        .sidebar {
            background: rgba(255,255,255,.96);
            border-right: 1px solid #e9ebf5;
            box-shadow: 5px 0 24px rgba(35,45,90,.035);
            padding-top: 28px;
        }

        .brand {
            color: #6268df;
            letter-spacing: 1.4px;
            font-size: 24px;
        }

        .nav-link-custom {
            min-height: 43px;
            border-radius: 12px;
            font-weight: 600;
            transition: background .18s ease, color .18s ease, transform .18s ease;
        }

        .nav-link-custom:hover {
            background: #f1f2ff;
            color: #555bd1;
            transform: translateX(2px);
        }

        .nav-link-custom.active {
            color: #555bd1;
            background: linear-gradient(100deg, #eeefff, #f7f7ff);
            box-shadow: inset 3px 0 0 #6268df;
        }

        .main {
            padding: 30px clamp(18px, 3vw, 42px);
        }

        .topbar {
            margin-bottom: 27px;
        }

        .topbar h2 {
            color: #252d43;
            letter-spacing: -.45px;
            font-size: clamp(23px, 2vw, 28px);
        }

        .surface,
        .stat-card,
        .search-box {
            border: 1px solid var(--border);
            border-radius: 17px;
            box-shadow: var(--shadow);
        }

        .surface {
            transition: box-shadow .2s ease, transform .2s ease;
        }

        .stat-card {
            background: linear-gradient(145deg, #fff, #fbfbff);
            padding: 21px;
        }

        .stat-number {
            color: #30395a;
            font-size: 30px;
            letter-spacing: -.7px;
        }

        .stat-label {
            font-weight: 600;
            letter-spacing: .1px;
        }

        .search-box {
            background: var(--surface);
            padding: 17px;
        }

        .form-control,
        .form-select {
            border: 1px solid #e2e6f0;
            border-radius: 10px;
            min-height: 40px;
            box-shadow: none;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #8589eb;
            box-shadow: 0 0 0 .2rem rgba(98,104,223,.12);
        }

        .btn {
            border-radius: 10px;
            font-weight: 600;
            transition: transform .16s ease, box-shadow .16s ease;
        }

        .btn:hover {
            transform: translateY(-1px);
        }

        .btn-primary {
            background: #6268df;
            border-color: #6268df;
            box-shadow: 0 4px 10px rgba(98,104,223,.16);
        }

        .btn-primary:hover {
            background: #535bd0;
            border-color: #535bd0;
        }

        .taskflow-greeting {
            background: linear-gradient(110deg, #f0f1ff, #ffffff 75%);
            border: 1px solid #e5e6ff;
            border-radius: 14px;
            color: #414a83;
            padding: 14px 18px;
        }

        .board,
        .calendar,
        .timeline-viewport {
            scrollbar-color: #c6c9ef transparent;
            scrollbar-width: thin;
        }

        .timeline-legend {
            display: flex;
            flex-wrap: wrap;
            gap: 12px 18px;
            padding: 14px 16px;
            margin-top: 14px;
            background: #fafaff;
            border: 1px solid var(--border);
            border-radius: 13px;
        }

        .timeline-legend-item {
            color: #596176;
            font-size: 12px;
            font-weight: 600;
        }

        body.dark-mode {
            --bg: #151a29;
            --surface: #20283a;
            --text: #edf0fa;
            --muted: #a7b0c4;
            --border: #343d53;
            --primary: #9297ff;
            --shadow: 0 8px 26px rgba(0,0,0,.18);
        }

        body.dark-mode .sidebar {
            background: #1b2233;
            border-color: #343d53;
        }

        body.dark-mode .topbar h2,
        body.dark-mode .stat-number {
            color: #edf0fa;
        }

        body.dark-mode .stat-card,
        body.dark-mode .taskflow-greeting,
        body.dark-mode .timeline-legend {
            background: #20283a;
            border-color: #343d53;
            color: #e5e9f7;
        }

        body.dark-mode .nav-link-custom:hover,
        body.dark-mode .nav-link-custom.active {
            background: #303753;
            color: #b9bdff;
        }

        @media (max-width: 650px) {
            .main {
                padding: 16px 12px;
            }

            .stat-card {
                padding: 16px;
            }

            .stat-number {
                font-size: 25px;
            }
        }

    </style>
</head>

<body>

<aside class="sidebar">
    <div class="brand">TASKFLOW</div>

<a class="nav-link-custom <?= $view === 'list' && empty($_GET['view']) ? 'active' : '' ?>" href="index.php">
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

    <a class="nav-link-custom <?= $view === 'timeline' ? 'active' : '' ?>"
   href="index.php?view=timeline">
    <i class="bi bi-calendar-range"></i> Tuần / Tháng / Năm
</a>

<a class="nav-link-custom <?= $view === 'completed' ? 'active' : '' ?>"
   href="index.php?view=completed">
    <i class="bi bi-check-circle"></i> Đã hoàn thành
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

    <?php if ($view === 'list' || $view === 'completed'): ?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <h5 class="fw-bold mb-0">
        <?= $view === 'completed' ? 'Công việc đã hoàn thành' : 'Danh sách công việc' ?>
    </h5>

    <div class="d-flex gap-2">
        <button type="button"
                class="btn btn-outline-primary btn-sm"
                id="selectAllTasks">
            <i class="bi bi-check-all"></i> Chọn tất cả
        </button>

        <form method="POST" id="bulkDeleteForm">
            <input type="hidden" name="action" value="bulk_delete">

            <button type="submit" class="btn btn-outline-danger btn-sm">
                <i class="bi bi-trash"></i> Xóa đã chọn
            </button>
        </form>
    </div>
</div>

        <?php if (empty($tasks)): ?>
            <div class="surface empty-state">
                <i class="bi bi-clipboard-check fs-1"></i>
               <?php if ($view === 'completed'): ?>
    <h5 class="mt-3">Chưa có công việc hoàn thành</h5>
    <p>Các công việc hoàn thành sẽ được hiển thị tại đây.</p>
    <a href="index.php" class="btn btn-primary">Quay lại công việc</a>
<?php else: ?>
    <h5 class="mt-3">Chưa có công việc</h5>
    <p>Hãy thêm công việc đầu tiên của bạn.</p>
    <a href="congviec.php" class="btn btn-primary">Thêm công việc</a>
<?php endif; ?>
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

        <!-- TÙY CHỌN TIMELINE -->
        <div class="timeline-options">
            <label class="form-check-label">
                <input type="checkbox" class="form-check-input" id="timelineHidePast">
                Ẩn công việc đã qua
            </label>

            <button type="button" class="btn btn-sm btn-outline-primary" id="timelineLiveButton">
                <i class="bi bi-clock-history"></i> Về thời gian hiện tại
            </button>
        </div>

        <?php if (empty($timelineItems)): ?>
            <div class="empty-state">
                <i class="bi bi-calendar-range fs-1"></i>
                <p class="mt-2">Chưa có công việc có ngày bắt đầu để hiển thị.</p>
            </div>
        <?php endif; ?>

        <!-- KHUNG TIMELINE LUÔN ĐƯỢC TẠO, KỂ CẢ KHI CHƯA CÓ VIỆC -->
        <div class="timeline-viewport" id="timelineViewport">
            <div class="timeline-canvas" id="timelineCanvas">
                <div class="timeline-ruler" id="timelineRuler"></div>
                <div class="timeline-lanes" id="timelineLanes"></div>
            </div>
        </div>

        <!-- THANH CUỘN NGANG -->
        <div class="mt-3">
            <input type="range" min="0" max="0" value="0"
                   id="timelineSlider" class="timeline-slider"
                   aria-label="Thanh trượt cuộn ngang">
        </div>

        <!-- CHÚ THÍCH LUÔN HIỂN THỊ -->
        <div class="timeline-legend">
            <div class="timeline-legend-item">
                <span class="timeline-legend-color" style="background:#e35b65"></span>
                Ưu tiên Cao
            </div>
            <div class="timeline-legend-item">
                <span class="timeline-legend-color" style="background:#e5a52e"></span>
                Ưu tiên Trung bình
            </div>
            <div class="timeline-legend-item">
                <span class="timeline-legend-color" style="background:#28a879"></span>
                Ưu tiên Thấp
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
                min: <?= (int)($timelineMin ?? (time() - 7 * 86400)) ?>,
                max: <?= (int)($timelineMax ?? (time() + 7 * 86400)) ?>
            };
        </script>

    </div>

</div>

    <?php endif; ?>

    <div class="text-center muted small mt-4">
        TASKFLOW · Quản lý theo dõi công việc cá nhân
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

/* ==========================================
   TASKFLOW TIMELINE - SWEEP LINE
   Tự động theo thời gian thực + kéo thủ công
========================================== */
const timelineViewport = document.getElementById('timelineViewport');
const timelineCanvas = document.getElementById('timelineCanvas');
const timelineRuler = document.getElementById('timelineRuler');
const timelineLanes = document.getElementById('timelineLanes');
const timelineSlider = document.getElementById('timelineSlider');
const timelineHidePast = document.getElementById('timelineHidePast');
const timelineLiveButton = document.getElementById('timelineLiveButton');

let timelineTasks = [];
let timelineStart = 0;
let timelineEnd = 0;
let timelinePixelsPerDay = 75;
let manualSweepTime = null;
let draggingSweepLine = false;
let timelineSweepLine = null;
const TIMELINE_DAY = 86400;

function getTimelineData() {
    const element = document.getElementById('timelineData');
    if (!element) return [];
    try {
        const data = JSON.parse(element.textContent || '[]');
        return Array.isArray(data) ? data : [];
    } catch (error) {
        console.error('Không đọc được dữ liệu Timeline:', error);
        return [];
    }
}

function formatSweepDate(timestamp) {
    return new Date(timestamp * 1000).toLocaleString('vi-VN', {
        day: '2-digit', month: '2-digit', year: 'numeric',
        hour: '2-digit', minute: '2-digit', second: '2-digit'
    });
}

function getTimelinePosition(timestamp) {
    return ((timestamp - timelineStart) / TIMELINE_DAY) * timelinePixelsPerDay;
}

function classifyTimelineTask(task, cursorTime) {
    if (task.status === 'Đã hoàn thành') {
        return { key: 'completed', label: 'Đã hoàn thành' };
    }
    if (cursorTime > Number(task.end)) {
        return { key: 'expired', label: 'Quá hạn' };
    }
    if (cursorTime < Number(task.start)) {
        return { key: 'upcoming', label: 'Sắp tới' };
    }
    return { key: 'active', label: 'Đang thực hiện' };
}

function renderTimelineRuler() {
    timelineRuler.innerHTML = '';
    const config = window.timelineConfig || {};
    const tickDate = new Date(timelineStart * 1000);
    tickDate.setHours(0, 0, 0, 0);
    const stepDays = config.mode === 'year' ? 30 : (config.mode === 'month' ? 7 : 1);

    while (tickDate.getTime() / 1000 <= timelineEnd) {
        const timestamp = tickDate.getTime() / 1000;
        const tick = document.createElement('div');
        tick.className = 'timeline-tick';
        tick.style.left = getTimelinePosition(timestamp) + 'px';
        const label = document.createElement('span');
        label.textContent = config.mode === 'year'
            ? (tickDate.getMonth() + 1) + '/' + tickDate.getFullYear()
            : tickDate.getDate() + '/' + (tickDate.getMonth() + 1);
        tick.appendChild(label);
        timelineRuler.appendChild(tick);
        tickDate.setDate(tickDate.getDate() + stepDays);
    }
}

function renderTimelineTasks() {
    timelineLanes.innerHTML = '';
    const sortedTasks = [...timelineTasks].sort((a, b) =>
        Number(a.start) - Number(b.start) || Number(a.end) - Number(b.end)
    );
    const laneEndTimes = [];
    const assignedTasks = [];

    sortedTasks.forEach(task => {
        let lane = laneEndTimes.findIndex(end => end <= Number(task.start));
        if (lane === -1) {
            lane = laneEndTimes.length;
            laneEndTimes.push(Number(task.end));
        } else {
            laneEndTimes[lane] = Number(task.end);
        }
        assignedTasks.push({ ...task, lane });
    });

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

    assignedTasks.forEach(task => {
        const bar = document.createElement('a');
        bar.className = 'timeline-bar';
        bar.dataset.taskId = String(task.id);
        if (task.priority === 'Cao') bar.classList.add('priority-high');
        else if (task.priority === 'Trung bình') bar.classList.add('priority-medium');
        else bar.classList.add('priority-low');

        const left = getTimelinePosition(Number(task.start));
        const width = Math.max(5, getTimelinePosition(Number(task.end)) - left);
        bar.style.left = left + 'px';
        bar.style.width = width + 'px';
        bar.style.top = (task.lane * 42 + 8) + 'px';
        bar.href = 'suacongviec.php?id=' + encodeURIComponent(task.id);
        bar.textContent = task.title;
        timelineLanes.appendChild(bar);
    });
}

function renderTodayLine() {
    const oldMarker = timelineCanvas.querySelector('.timeline-today');
    if (oldMarker) oldMarker.remove();
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const timestamp = today.getTime() / 1000;
    if (timestamp < timelineStart || timestamp > timelineEnd) return;

    const marker = document.createElement('div');
    marker.className = 'timeline-today';
    marker.style.left = getTimelinePosition(timestamp) + 'px';
    const label = document.createElement('span');
    label.className = 'timeline-today-label';
    label.textContent = 'Hôm nay';
    marker.appendChild(label);
    timelineCanvas.appendChild(marker);
}

function getCurrentSweepTime() {
    return manualSweepTime !== null ? manualSweepTime : Date.now() / 1000;
}

function updateTimelineTaskStates(cursorTime) {
    const hidePast = Boolean(timelineHidePast && timelineHidePast.checked);
    document.querySelectorAll('.timeline-bar').forEach(bar => {
        const task = timelineTasks.find(item => Number(item.id) === Number(bar.dataset.taskId));
        if (!task) return;
        const state = classifyTimelineTask(task, cursorTime);
        bar.classList.remove('state-upcoming', 'state-active', 'state-completed', 'state-expired', 'is-past', 'is-hidden-past');
        bar.classList.add('state-' + state.key);
        const isPast = Number(task.end) < cursorTime;
        if (isPast) bar.classList.add('is-past');
        if (hidePast && isPast) bar.classList.add('is-hidden-past');
        bar.title = task.title + ' - ' + state.label;
    });
}

function updateTimelineSweep() {
    if (!timelineSweepLine) return;
    const currentTime = getCurrentSweepTime();
    const position = Math.max(0, Math.min(
        timelineCanvas.scrollWidth || timelineCanvas.clientWidth,
        getTimelinePosition(currentTime)
    ));
    timelineSweepLine.style.left = position + 'px';
    const label = timelineSweepLine.querySelector('.timeline-sweep-label');
    if (label) label.textContent = formatSweepDate(currentTime);
    updateTimelineTaskStates(currentTime);
}

function createTimelineSweepLine() {
    const oldLine = timelineCanvas.querySelector('.timeline-sweep-line');
    if (oldLine) oldLine.remove();
    timelineSweepLine = document.createElement('div');
    timelineSweepLine.className = 'timeline-sweep-line';
    timelineSweepLine.setAttribute('role', 'slider');
    timelineSweepLine.setAttribute('aria-label', 'Kéo đường quét thời gian');
    const label = document.createElement('span');
    label.className = 'timeline-sweep-label';
    timelineSweepLine.appendChild(label);
    timelineCanvas.appendChild(timelineSweepLine);

    timelineSweepLine.addEventListener('pointerdown', event => {
        event.preventDefault();
        draggingSweepLine = true;
        manualSweepTime = getCurrentSweepTime();
        timelineSweepLine.setPointerCapture(event.pointerId);
    });
    timelineSweepLine.addEventListener('pointermove', event => {
        if (!draggingSweepLine) return;
        const rect = timelineCanvas.getBoundingClientRect();
        const x = Math.max(0, Math.min(timelineCanvas.scrollWidth, event.clientX - rect.left));
        const ratio = timelineCanvas.scrollWidth > 0 ? x / timelineCanvas.scrollWidth : 0;
        manualSweepTime = timelineStart + ratio * (timelineEnd - timelineStart);
        updateTimelineSweep();
    });
    const stopDragging = () => { draggingSweepLine = false; };
    timelineSweepLine.addEventListener('pointerup', stopDragging);
    timelineSweepLine.addEventListener('pointercancel', stopDragging);
}

function updateTimelineSlider() {
    if (!timelineViewport || !timelineSlider) return;
    const maxScroll = Math.max(0, timelineViewport.scrollWidth - timelineViewport.clientWidth);
    timelineSlider.max = maxScroll;
    timelineSlider.value = timelineViewport.scrollLeft;
    timelineSlider.disabled = maxScroll <= 0;
}

function renderTimeline() {
    if (!timelineViewport || !timelineCanvas || !timelineRuler || !timelineLanes) return;
    const config = window.timelineConfig || {};
    timelineTasks = getTimelineData();
    const now = Date.now() / 1000;
    timelineStart = Number(config.min);
    timelineEnd = Number(config.max);
    if (!Number.isFinite(timelineStart) || !Number.isFinite(timelineEnd) || timelineEnd <= timelineStart) {
        timelineStart = now - 7 * TIMELINE_DAY;
        timelineEnd = now + 7 * TIMELINE_DAY;
    }
    timelinePixelsPerDay = config.mode === 'year' ? 12 : (config.mode === 'month' ? 28 : 75);
    const totalDays = Math.max(1, (timelineEnd - timelineStart) / TIMELINE_DAY);
    const canvasWidth = Math.max(timelineViewport.clientWidth, Math.ceil(totalDays * timelinePixelsPerDay));
    timelineCanvas.style.width = canvasWidth + 'px';
    renderTimelineRuler();
    renderTimelineTasks();
    renderTodayLine();
    createTimelineSweepLine();
    updateTimelineSweep();
    updateTimelineSlider();
}

if (timelineViewport && timelineSlider) {
    renderTimeline();
    timelineViewport.addEventListener('scroll', updateTimelineSlider);
    timelineSlider.addEventListener('input', () => {
        timelineViewport.scrollLeft = Number(timelineSlider.value);
    });
    timelineHidePast?.addEventListener('change', () => updateTimelineTaskStates(getCurrentSweepTime()));
    timelineLiveButton?.addEventListener('click', () => {
        manualSweepTime = null;
        draggingSweepLine = false;
        updateTimelineSweep();
    });
    window.addEventListener('resize', renderTimeline);
    setInterval(() => {
        if (manualSweepTime === null && !draggingSweepLine) updateTimelineSweep();
    }, 1000);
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
    const description = (reminder.description || '').trim();

    const message = 'Đã đến giờ thực hiện công việc: '
        + reminder.title
        + (description
            ? '. Mô tả công việc: ' + description
            : '');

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

/* Tự động cập nhật trạng thái khi công việc vừa quá hạn */
let automaticStatusChecking = false;

async function updateAutomaticStatus() {
    if (automaticStatusChecking) return;
    automaticStatusChecking = true;

    const formData = new FormData();
    formData.append('action', 'update_auto_status');

    try {
        const response = await fetch('index.php', {
            method: 'POST',
            body: formData,
            cache: 'no-store'
        });

        if (!response.ok) {
            throw new Error('Không thể cập nhật trạng thái tự động.');
        }

        const result = await response.json();

        // Chỉ tải lại giao diện khi có ít nhất một công việc được cập nhật.
        if (result.success && Number(result.updated) > 0) {
            window.location.reload();
            return;
        }
    } catch (error) {
        console.error('Không thể cập nhật trạng thái tự động:', error);
    } finally {
        automaticStatusChecking = false;
    }
}

updateAutomaticStatus();
setInterval(updateAutomaticStatus, 10000);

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

<style>
.taskflow-greeting {
    padding: 12px 18px;
    margin: 0 0 15px;
    border-radius: 12px;
    background: var(--surface, #ffffff);
    border: 1px solid var(--border, #e5e7eb);
    font-size: 17px;
    font-weight: 600;
}


        /* =====================================================
           TASKFLOW PASTEL UI - chỉ thay đổi giao diện
           Không thay đổi PHP, truy vấn SQL hoặc JavaScript.
        ====================================================== */
        :root {
            --bg: #f7f3ff;
            --surface: #ffffff;
            --text: #39354d;
            --muted: #858097;
            --border: #e9e2f3;
            --primary: #9a83cf;
            --shadow: 0 8px 24px rgba(117, 94, 158, .09);
            --pastel-lavender: #eee7fb;
            --pastel-mint: #e4f3eb;
            --pastel-peach: #fff0e9;
            --pastel-blue: #eaf3fc;
            --pastel-yellow: #fff5dc;
        }

        body {
            background:
                radial-gradient(ellipse at 8% 0%, rgba(225, 212, 248, .55), transparent 34%),
                radial-gradient(ellipse at 95% 12%, rgba(218, 239, 230, .48), transparent 30%),
                var(--bg);
            color: var(--text);
            font-family: Inter, "Segoe UI", Arial, sans-serif;
        }

        .sidebar {
            background: rgba(255, 255, 255, .94);
            border-right: 1px solid #e9e2f3;
            box-shadow: 5px 0 25px rgba(117, 94, 158, .045);
            backdrop-filter: blur(12px);
        }

        .brand {
            color: #9278c6;
            letter-spacing: 1.5px;
        }

        .nav-link-custom {
            color: #817a96;
            border-radius: 13px;
            font-weight: 600;
            padding-top: 13px;
            padding-bottom: 13px;
            transition: .2s ease;
        }

        .nav-link-custom:hover,
        .nav-link-custom.active {
            color: #755eaa;
            background: #f0eafb;
            transform: translateX(2px);
        }

        .nav-link-custom.active {
            box-shadow: inset 3px 0 0 #aa94d7;
        }

        .main {
            padding-top: 32px;
            padding-bottom: 42px;
        }

        .topbar h2 {
            color: #403956;
            font-weight: 800;
            letter-spacing: -.6px;
        }

        .surface,
        .stat-card,
        .search-box,
        .task-card {
            border: 1px solid var(--border);
            border-radius: 18px;
            box-shadow: var(--shadow);
        }

        .surface {
            background: rgba(255, 255, 255, .94);
        }

        .stat-card {
            background: linear-gradient(145deg, #fff 0%, #fbf9ff 100%);
            padding: 22px;
            transition: transform .2s ease, box-shadow .2s ease;
        }

        .stat-card:hover,
        .task-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 12px 28px rgba(117, 94, 158, .12);
        }

        .stat-label {
            color: #858097;
            font-weight: 650;
        }

        .stat-number {
            color: #51466d;
            font-size: 30px;
            font-weight: 800;
        }

        .search-box {
            background: rgba(255, 255, 255, .94);
            padding: 18px;
        }

        .form-control,
        .form-select {
            color: #49435c;
            background-color: #fff;
            border: 1px solid #e8e0f1;
            border-radius: 11px;
            min-height: 42px;
        }

        .form-control:focus,
        .form-select:focus {
            color: #49435c;
            background-color: #fff;
            border-color: #b6a2dc;
            box-shadow: 0 0 0 .2rem rgba(174, 151, 215, .17);
        }

        .btn {
            border-radius: 11px;
            font-weight: 650;
            transition: transform .18s ease, box-shadow .18s ease, background .18s ease;
        }

        .btn:hover {
            transform: translateY(-1px);
        }

        .btn-primary {
            color: #fff;
            background: #9a83cf;
            border-color: #9a83cf;
            box-shadow: 0 4px 12px rgba(154, 131, 207, .2);
        }

        .btn-primary:hover,
        .btn-primary:focus {
            color: #fff;
            background: #8870bf;
            border-color: #8870bf;
        }

        .btn-outline-primary {
            color: #826bb5;
            border-color: #cbbce5;
        }

        .btn-outline-primary:hover,
        .btn-outline-primary.active {
            color: #fff;
            background: #9a83cf;
            border-color: #9a83cf;
        }

        .btn-outline-secondary {
            color: #77718a;
            border-color: #ddd6e8;
        }

        .btn-outline-secondary:hover {
            color: #554b6d;
            background: #f0ebf8;
            border-color: #d8cdea;
        }

        .task-card {
            background: #fff;
            padding: 18px;
            transition: transform .2s ease, box-shadow .2s ease;
        }

        .task-title {
            color: #4c4266;
            font-size: 15px;
        }

        .task-title:hover {
            color: #9278c6;
        }

        .task-description,
        .task-meta,
        .muted {
            color: #89839b;
        }

        .priority-Cao {
            color: #c66d79;
            background: #fce8eb;
        }

        .priority-Trung-bình {
            color: #b28a42;
            background: #fff3d9;
        }

        .priority-Thấp {
            color: #579879;
            background: #e6f4ec;
        }

        .status-label {
            color: #806ab0;
            background: #f0eafb;
        }

        .view-tabs a {
            color: #817a96;
            background: rgba(255,255,255,.72);
            border-color: #e6deef;
            border-radius: 11px;
            padding: 9px 15px;
            font-weight: 650;
            transition: .18s ease;
        }

        .view-tabs a:hover {
            color: #806ab0;
            background: #f1ebfa;
        }

        .view-tabs a.active {
            color: #fff;
            background: #9a83cf;
            border-color: #9a83cf;
            box-shadow: 0 4px 10px rgba(154, 131, 207, .18);
        }

        .board-column {
            background: rgba(238, 231, 251, .55);
            border: 1px solid #e5dcf1;
            border-radius: 16px;
        }

        .board-column:nth-child(2) {
            background: rgba(255, 245, 220, .55);
        }

        .board-column:nth-child(3) {
            background: rgba(228, 243, 235, .65);
        }

        .board-column.drag-over {
            background: #eee7fb;
            border-color: #a891d3;
        }

        .calendar-cell {
            background: #fff;
            border-color: #e9e2f3;
            border-radius: 12px;
        }

        .calendar-cell[style*="border:2px"] {
            background: #f8f4ff;
        }

        .calendar-task {
            color: #675887;
            background: #f0eafb;
            border-radius: 7px;
            padding: 6px;
        }

        .calendar-task:hover {
            color: #554477;
            background: #e7def7;
        }

        .timeline-viewport {
            border-color: #e8e0f1;
            border-radius: 14px;
            box-shadow: inset 0 1px 3px rgba(117, 94, 158, .035);
        }

        .timeline-legend {
            background: #fbf9ff;
            border: 1px solid #e9e2f3;
            border-radius: 13px;
        }

        .timeline-sweep-label {
            background: #d9828c;
        }

        .timeline-sweep-line::before {
            border-left-color: #d9828c;
        }

        .empty-state {
            background: rgba(255,255,255,.8);
            border: 1px dashed #d9cde9;
            border-radius: 18px;
        }

        .form-check-input {
            border-color: #cfc4df;
        }

        .form-check-input:checked {
            background-color: #9a83cf;
            border-color: #9a83cf;
        }

        /* Giữ chế độ tối đang có, không làm mất tùy chọn của người dùng. */
        body.dark-mode {
            --bg: #191725;
            --surface: #252235;
            --text: #f0edf7;
            --muted: #b3acc5;
            --border: #3b354e;
            --primary: #b29bdf;
            --shadow: 0 8px 24px rgba(0, 0, 0, .2);
            background: #191725;
            color: var(--text);
        }

        body.dark-mode .sidebar,
        body.dark-mode .surface,
        body.dark-mode .search-box,
        body.dark-mode .task-card,
        body.dark-mode .calendar-cell {
            background: #252235;
            border-color: #3b354e;
        }

        body.dark-mode .topbar h2,
        body.dark-mode .stat-number,
        body.dark-mode .task-title {
            color: #f0edf7;
        }

        body.dark-mode .form-control,
        body.dark-mode .form-select {
            color: #f0edf7;
            background-color: #252235;
            border-color: #49415d;
        }

        body.dark-mode .view-tabs a {
            color: #c1b8d4;
            background: #252235;
            border-color: #49415d;
        }

        body.dark-mode .view-tabs a.active {
            color: #fff;
            background: #806ab0;
            border-color: #806ab0;
        }

        body.dark-mode .board-column,
        body.dark-mode .timeline-legend,
        body.dark-mode .empty-state {
            background: #211e30;
            border-color: #49415d;
        }

        body.dark-mode .calendar-task {
            color: #e4daf6;
            background: #39304e;
        }

        @media (max-width: 650px) {
            .main {
                padding: 18px 12px 30px;
            }

            .topbar {
                gap: 14px;
            }

            .topbar h2 {
                font-size: 23px;
            }

            .search-box {
                padding: 13px;
            }

            .task-card {
                padding: 14px;
            }

            .view-tabs {
                gap: 6px;
            }

            .view-tabs a {
                padding: 8px 10px;
                font-size: 12px;
            }
        }



        /* =====================================================
           TASKFLOW PASTEL MIX DECOR - trang trí giao diện
           Chỉ bổ sung CSS, không thay đổi chức năng.
        ====================================================== */

        body {
            position: relative;
            isolation: isolate;
            background-image:
                radial-gradient(circle at 7% 15%, rgba(226, 215, 250, .52) 0 2px, transparent 3px),
                radial-gradient(circle at 91% 28%, rgba(197, 229, 211, .58) 0 3px, transparent 4px),
                radial-gradient(circle at 83% 82%, rgba(255, 220, 213, .52) 0 2px, transparent 3px),
                radial-gradient(ellipse at 8% 0%, rgba(225, 212, 248, .55), transparent 34%),
                radial-gradient(ellipse at 95% 12%, rgba(218, 239, 230, .48), transparent 30%),
                #f7f3ff;
            background-attachment: fixed;
        }

        /* Họa tiết nhỏ ở hai góc, không chắn thao tác */
        body::before,
        body::after {
            position: fixed;
            z-index: -1;
            pointer-events: none;
            user-select: none;
            line-height: 1;
            opacity: .45;
        }

        body::before {
            content: "✿";
            top: 105px;
            right: 30px;
            color: #c7b4e8;
            font-size: 34px;
            transform: rotate(-14deg);
            text-shadow: 18px 35px 0 rgba(173, 211, 190, .7);
        }

        body::after {
            content: "✦";
            left: 27px;
            bottom: 35px;
            color: #e9c7a7;
            font-size: 28px;
            text-shadow: 22px -26px 0 rgba(190, 176, 222, .7);
        }

        .main {
            position: relative;
        }

        .topbar {
            position: relative;
        }

        .topbar h2 {
            position: relative;
            display: inline-block;
        }

        .topbar h2::after {
            content: "";
            display: block;
            width: 54px;
            height: 4px;
            margin-top: 7px;
            border-radius: 99px;
            background: linear-gradient(90deg, #b8a2e2, #b9dfca, #f3c9bd);
            opacity: .9;
        }

        .surface,
        .stat-card,
        .search-box,
        .task-card,
        .board-column,
        .timeline-legend,
        .empty-state {
            position: relative;
            overflow: hidden;
        }

        .surface::before,
        .stat-card::before,
        .search-box::before,
        .task-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 18px;
            right: 18px;
            height: 3px;
            border-radius: 0 0 99px 99px;
            background: linear-gradient(90deg, #d9cafa, #c8e8d5, #f7d7ce, #d5e7f7);
            opacity: .8;
            pointer-events: none;
        }

        .stat-card:nth-child(4n + 1) {
            background: linear-gradient(145deg, #fff 0%, #f5f0ff 100%);
        }

        .stat-card:nth-child(4n + 2) {
            background: linear-gradient(145deg, #fff 0%, #eff8f2 100%);
        }

        .stat-card:nth-child(4n + 3) {
            background: linear-gradient(145deg, #fff 0%, #fff3ef 100%);
        }

        .stat-card:nth-child(4n + 4) {
            background: linear-gradient(145deg, #fff 0%, #eff6fd 100%);
        }

        .task-card {
            background-image: linear-gradient(135deg, rgba(250, 247, 255, .55), rgba(255, 255, 255, 0) 48%);
        }

        .task-card::after {
            content: "✧";
            position: absolute;
            right: 13px;
            top: 9px;
            color: rgba(166, 145, 204, .38);
            font-size: 18px;
            pointer-events: none;
        }

        .btn-primary {
            background-image: linear-gradient(120deg, #a18bd2, #8e79c1);
        }

        .btn-success {
            background-image: linear-gradient(120deg, #9bcdb0, #7fb995);
            border-color: #91c5a5;
        }

        .btn-warning {
            background-image: linear-gradient(120deg, #f3d99f, #ebc77e);
            border-color: #ebd096;
        }

        .btn-danger {
            background-image: linear-gradient(120deg, #edaaa9, #df9298);
            border-color: #e5a0a1;
        }

        .view-tabs a,
        .nav-link-custom,
        .btn,
        .task-card,
        .stat-card {
            transition: transform .2s ease, box-shadow .2s ease, background-color .2s ease;
        }

        .view-tabs a:hover,
        .nav-link-custom:hover {
            transform: translateY(-1px);
        }

        .board-column {
            border-radius: 18px;
        }

        .board-column:nth-child(4n + 1) {
            background: linear-gradient(180deg, #f5f0ff, #fff 45%);
        }

        .board-column:nth-child(4n + 2) {
            background: linear-gradient(180deg, #eff8f2, #fff 45%);
        }

        .board-column:nth-child(4n + 3) {
            background: linear-gradient(180deg, #fff3ef, #fff 45%);
        }

        .board-column:nth-child(4n + 4) {
            background: linear-gradient(180deg, #eff6fd, #fff 45%);
        }

        .empty-state {
            background:
                radial-gradient(circle at 18% 22%, rgba(218, 205, 244, .32), transparent 22%),
                radial-gradient(circle at 82% 78%, rgba(207, 235, 216, .36), transparent 24%),
                #fff;
            border-radius: 20px;
        }

        .empty-state::before {
            content: "☁  ✧  ♡";
            display: block;
            margin-bottom: 10px;
            color: #b7a5d8;
            font-size: 23px;
            letter-spacing: 8px;
        }

        body.dark-mode {
            background-image:
                radial-gradient(circle at 7% 15%, rgba(135, 112, 180, .12) 0 2px, transparent 3px),
                radial-gradient(circle at 91% 28%, rgba(117, 166, 137, .12) 0 3px, transparent 4px),
                linear-gradient(135deg, #191725, #211e30);
        }

        body.dark-mode .stat-card:nth-child(n),
        body.dark-mode .board-column:nth-child(n),
        body.dark-mode .empty-state {
            background: #211e30;
        }

        body.dark-mode .task-card {
            background-image: linear-gradient(135deg, rgba(137, 115, 177, .10), transparent 55%);
        }

        body.dark-mode .topbar h2::after {
            opacity: .65;
        }

        @media (max-width: 650px) {
            body::before {
                top: 85px;
                right: 12px;
                font-size: 25px;
                opacity: .3;
            }

            body::after {
                left: 10px;
                bottom: 12px;
                font-size: 22px;
                opacity: .3;
            }

            .task-card::after {
                display: none;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .view-tabs a,
            .nav-link-custom,
            .btn,
            .task-card,
            .stat-card {
                transition: none !important;
            }
        }

    

/* ==========================================================
   TASKFLOW PASTEL BLOOM – nâng cấp giao diện
   Chỉ bổ sung CSS; giữ nguyên PHP, SQL và JavaScript.
========================================================== */
:root {
    --bloom-lavender: #e9ddff;
    --bloom-pink: #ffe1ed;
    --bloom-mint: #dff5e9;
    --bloom-blue: #e0efff;
    --bloom-peach: #ffeadb;
    --bloom-yellow: #fff3c9;
    --bloom-ink: #514666;
}

body {
    position: relative;
    isolation: isolate;
    background:
        radial-gradient(circle at 7% 8%, rgba(239, 218, 255, .72), transparent 24rem),
        radial-gradient(circle at 94% 15%, rgba(213, 244, 229, .68), transparent 25rem),
        radial-gradient(circle at 82% 88%, rgba(255, 226, 236, .58), transparent 24rem),
        var(--bg);
}

/* Hoa, lá, mây và sao trang trí nền – không cản thao tác */
body::before,
body::after {
    position: fixed;
    z-index: -1;
    pointer-events: none;
    white-space: pre;
    line-height: 2.3;
    opacity: .34;
    font-size: 23px;
}
body::before {
    content: "✿       ✦             ☁\A      ❀             ✧\A  ☘             ✿       ☁";
    top: 7%;
    left: 1.5%;
    color: #b59bdc;
}
body::after {
    content: "☁          ✧       ❀\A      ✿            ☘\A  ✦          ❀";
    right: 1.5%;
    bottom: 5%;
    color: #8ebfa7;
    text-align: right;
}

.brand {
    font-weight: 900;
    background: linear-gradient(100deg, #8c70c7, #e58eb1 55%, #6cae9b);
    -webkit-background-clip: text;
    background-clip: text;
    -webkit-text-fill-color: transparent;
    filter: drop-shadow(0 3px 7px rgba(164, 128, 201, .16));
}

.topbar h2 {
    background: linear-gradient(95deg, #7861b4, #d47fa7 55%, #69a995);
    -webkit-background-clip: text;
    background-clip: text;
    color: transparent;
    font-weight: 850;
}

.taskflow-greeting {
    position: relative;
    overflow: hidden;
    background: linear-gradient(110deg, #f0e8ff, #fff0f5 52%, #e8f7ef) !important;
    border: 1px solid #e8d9f4 !important;
    box-shadow: 0 9px 24px rgba(155, 125, 190, .13);
}
.taskflow-greeting::after {
    content: "✿  ✧";
    position: absolute;
    right: 17px;
    top: 50%;
    transform: translateY(-50%);
    color: #c39acb;
    font-size: 21px;
    opacity: .72;
}

.stat-card {
    position: relative;
    overflow: hidden;
    transition: transform .22s ease, box-shadow .22s ease, border-color .22s ease;
}
.stat-card:nth-child(4n+1) {
    background: linear-gradient(145deg, #fff, #f0eaff);
    border-color: #dfd1f5;
}
.stat-card:nth-child(4n+2) {
    background: linear-gradient(145deg, #fff, #e8f7ef);
    border-color: #ccebd9;
}
.stat-card:nth-child(4n+3) {
    background: linear-gradient(145deg, #fff, #fff0e8);
    border-color: #f5d9ca;
}
.stat-card:nth-child(4n) {
    background: linear-gradient(145deg, #fff, #eaf3ff);
    border-color: #d5e5f8;
}
.stat-card::after {
    content: "✦";
    position: absolute;
    right: 13px;
    top: 7px;
    color: rgba(151, 125, 190, .35);
    font-size: 23px;
}
.stat-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 15px 30px rgba(117, 94, 158, .16);
}

.surface,
.search-box,
.task-card,
.timeline-legend,
.kanban-column,
.calendar-container,
.card {
    border-radius: 18px;
    box-shadow: 0 8px 24px rgba(117, 94, 158, .09);
}

.task-card {
    position: relative;
    border: 1px solid #e9e2f3;
    border-left: 5px solid #b8a4df;
    background: var(--surface);
    transition: transform .2s ease, box-shadow .2s ease;
}
.task-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 14px 28px rgba(117, 94, 158, .15);
}
.task-card:has(.priority-high),
.task-card:has(.priority-cao),
.task-card:has(.badge-high) {
    border-left-color: #e58b9b;
}
.task-card:has(.priority-medium),
.task-card:has(.priority-trung-binh),
.task-card:has(.badge-medium) {
    border-left-color: #e6b45e;
}
.task-card:has(.priority-low),
.task-card:has(.priority-thap),
.task-card:has(.badge-low) {
    border-left-color: #75bd9a;
}

button,
.btn,
.nav-link-custom,
.view-tab,
a.btn {
    transition: transform .18s ease, box-shadow .18s ease, filter .18s ease;
}
.btn,
button.btn {
    border-radius: 12px;
    font-weight: 650;
}
.btn-primary,
button.btn-primary {
    border: 0;
    background: linear-gradient(110deg, #9b83d0, #c18fc8);
    box-shadow: 0 5px 13px rgba(151, 123, 197, .22);
}
.btn-primary:hover,
button.btn-primary:hover {
    filter: brightness(1.04);
    transform: translateY(-2px);
    box-shadow: 0 8px 17px rgba(151, 123, 197, .28);
}
.btn-success { box-shadow: 0 4px 12px rgba(91, 174, 129, .14); }
.btn-danger { box-shadow: 0 4px 12px rgba(219, 112, 132, .13); }

.nav-link-custom {
    border: 1px solid transparent;
}
.nav-link-custom:hover,
.nav-link-custom.active {
    box-shadow: 0 5px 14px rgba(151, 123, 197, .12);
}

.table {
    --bs-table-bg: transparent;
    border-color: #e9e2f3;
    border-radius: 14px;
    overflow: hidden;
}
.table thead th {
    background: #f0eafb;
    color: #665487;
    font-weight: 750;
}
.table tbody tr {
    transition: background .16s ease;
}
.table tbody tr:hover {
    background: rgba(239, 232, 251, .55);
}

.kanban-column {
    background: linear-gradient(180deg, rgba(245, 239, 255, .92), rgba(255,255,255,.9));
    border: 1px solid #e7def3;
    padding: 13px;
}
.kanban-column:nth-child(2n) {
    background: linear-gradient(180deg, rgba(232, 247, 239, .9), rgba(255,255,255,.92));
}
.calendar-day,
.calendar-cell {
    border-radius: 12px;
    transition: background .18s ease, box-shadow .18s ease;
}
.calendar-day:hover,
.calendar-cell:hover {
    background: #f2ebff;
    box-shadow: inset 0 0 0 1px #d9c9f1;
}
.timeline-viewport {
    border-radius: 16px;
    background: linear-gradient(180deg, rgba(246, 241, 255, .8), rgba(255,255,255,.92));
    border: 1px solid #e9e0f4;
}
.timeline-legend {
    background: linear-gradient(100deg, #f4efff, #fff1f5, #edf8f1);
    border: 1px solid #e7def2;
}

input.form-control,
select.form-select,
textarea.form-control {
    border-radius: 11px;
    border-color: #e3d9ef;
}
input.form-control:focus,
select.form-select:focus,
textarea.form-control:focus {
    border-color: #b69cde;
    box-shadow: 0 0 0 .2rem rgba(173, 148, 215, .16);
}

/* Chế độ tối: giữ nền tối, không để lớp pastel sáng ghi đè */
body.dark-mode {
    background:
        radial-gradient(circle at 7% 8%, rgba(93, 71, 128, .22), transparent 24rem),
        radial-gradient(circle at 94% 15%, rgba(54, 104, 83, .18), transparent 25rem),
        var(--bg);
}
body.dark-mode .taskflow-greeting,
body.dark-mode .stat-card,
body.dark-mode .surface,
body.dark-mode .search-box,
body.dark-mode .task-card,
body.dark-mode .kanban-column,
body.dark-mode .timeline-viewport,
body.dark-mode .timeline-legend {
    background: var(--surface) !important;
    color: var(--text);
    border-color: var(--border) !important;
}
body.dark-mode .stat-card:nth-child(4n+1) { box-shadow: inset 0 3px 0 #9278c6, var(--shadow); }
body.dark-mode .stat-card:nth-child(4n+2) { box-shadow: inset 0 3px 0 #70b995, var(--shadow); }
body.dark-mode .stat-card:nth-child(4n+3) { box-shadow: inset 0 3px 0 #d99a83, var(--shadow); }
body.dark-mode .stat-card:nth-child(4n) { box-shadow: inset 0 3px 0 #7da9d8, var(--shadow); }
body.dark-mode .topbar h2 {
    background: linear-gradient(95deg, #c6b3f2, #f0b4ce 55%, #9ed9bd);
    -webkit-background-clip: text;
    background-clip: text;
    color: transparent;
}
body.dark-mode .taskflow-greeting::after { color: #bba2e0; }
body.dark-mode .table thead th { background: #303047; color: #e8defb; }
body.dark-mode .table tbody tr:hover { background: rgba(155, 139, 195, .10); }
body.dark-mode input.form-control,
body.dark-mode select.form-select,
body.dark-mode textarea.form-control {
    background: #20283a;
    color: #edf0fa;
    border-color: #414b63;
}

@media (prefers-reduced-motion: reduce) {
    .stat-card, .task-card, .btn, button, .nav-link-custom,
    .calendar-day, .calendar-cell {
        transition: none !important;
    }
    .stat-card:hover, .task-card:hover, .btn:hover, button:hover {
        transform: none !important;
    }
}

</style>

<script>
(function () {
    const hour = new Date().getHours();

    let greeting = 'Chào buổi tối!';

    if (hour >= 5 && hour < 11) {
        greeting = 'Chào buổi sáng! Chúc bạn một ngày làm việc hiệu quả.';
    } else if (hour >= 11 && hour < 13) {
        greeting = 'Chào buổi trưa! Chúc bạn nghỉ ngơi vui vẻ.';
    } else if (hour >= 13 && hour < 18) {
        greeting = 'Chào buổi chiều! Chúc bạn hoàn thành tốt công việc.';
    } else {
        greeting = 'Chào buổi tối! Chúc bạn có một buổi tối thư giãn.';
    }

    const topbar = document.querySelector('.topbar');

    if (topbar && !document.querySelector('.taskflow-greeting')) {
        const element = document.createElement('div');
        element.className = 'taskflow-greeting';
        element.textContent = greeting;
        topbar.insertAdjacentElement('afterend', element);
    }
})();
</script>
<script>
/* Chọn tất cả / Bỏ chọn tất cả */
(function () {
    const selectAllButton = document.getElementById('selectAllTasks');
    if (!selectAllButton) return;

    function getTaskCheckboxes() {
        return Array.from(document.querySelectorAll(
            'input.task-checkbox[type="checkbox"]'
        ));
    }

    function updateSelectAllButton() {
        const checkboxes = getTaskCheckboxes();
        const allChecked = checkboxes.length > 0 &&
            checkboxes.every(function (checkbox) {
                return checkbox.checked;
            });

        selectAllButton.innerHTML = allChecked
            ? '<i class="bi bi-x-square"></i> Bỏ chọn tất cả'
            : '<i class="bi bi-check-all"></i> Chọn tất cả';

        selectAllButton.disabled = checkboxes.length === 0;
    }

    selectAllButton.addEventListener('click', function (event) {
        event.preventDefault();

        const checkboxes = getTaskCheckboxes();
        if (checkboxes.length === 0) {
            updateSelectAllButton();
            return;
        }

        const allChecked = checkboxes.every(function (checkbox) {
            return checkbox.checked;
        });

        // Nếu tất cả đã được chọn thì bỏ chọn toàn bộ;
        // nếu chưa thì chọn toàn bộ.
        checkboxes.forEach(function (checkbox) {
            checkbox.checked = !allChecked;
            checkbox.dispatchEvent(new Event('change', { bubbles: true }));
        });

        updateSelectAllButton();
    });

    // Cập nhật tên nút khi người dùng tự tích/bỏ tích từng công việc.
    document.querySelectorAll('.task-checkbox').forEach(function (checkbox) {
        checkbox.addEventListener('change', updateSelectAllButton);
    });

    updateSelectAllButton();
})();
</script>
</body>
</html>