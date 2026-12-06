
<?php
require_once "config.php";
kiemTraDangNhap();

$userId = currentUserId();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_project') {
        $name = trim($_POST['name'] ?? '');
        $color = $_POST['color'] ?? '#64748b';

        if ($name !== '') {
            $stmt = $conn->prepare(
                "INSERT INTO projects (user_id, name, color) VALUES (?, ?, ?)"
            );
            $stmt->bind_param("iss", $userId, $name, $color);
            $stmt->execute();
            $stmt->close();

            thongBao('success', 'Đã thêm dự án.');
            redirectHome();
        }
    }

    if ($action === 'add_tag') {
        $name = trim($_POST['name'] ?? '');
        $color = $_POST['color'] ?? '#0d6efd';

        if ($name !== '') {
            $stmt = $conn->prepare(
                "INSERT INTO tags (user_id, name, color) VALUES (?, ?, ?)"
            );
            $stmt->bind_param("iss", $userId, $name, $color);
            $stmt->execute();
            $stmt->close();

            thongBao('success', 'Đã thêm nhãn.');
            redirectHome();
        }
    }

    if ($action === 'delete_project') {
        $id = (int)($_POST['id'] ?? 0);

        $stmt = $conn->prepare(
            "DELETE tp FROM task_projects tp
             INNER JOIN projects p ON p.id = tp.project_id
             WHERE p.id = ? AND p.user_id = ?"
        );
        $stmt->bind_param("ii", $id, $userId);
        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare(
            "DELETE FROM projects WHERE id = ? AND user_id = ?"
        );
        $stmt->bind_param("ii", $id, $userId);
        $stmt->execute();
        $stmt->close();

        thongBao('success', 'Đã xóa dự án.');
        redirectHome();
    }

    if ($action === 'delete_tag') {
        $id = (int)($_POST['id'] ?? 0);

        $stmt = $conn->prepare(
            "DELETE tt FROM task_tags tt
             INNER JOIN tags t ON t.id = tt.tag_id
             WHERE t.id = ? AND t.user_id = ?"
        );
        $stmt->bind_param("ii", $id, $userId);
        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare(
            "DELETE FROM tags WHERE id = ? AND user_id = ?"
        );
        $stmt->bind_param("ii", $id, $userId);
        $stmt->execute();
        $stmt->close();

        thongBao('success', 'Đã xóa nhãn.');
        redirectHome();
    }
}

$stmt = $conn->prepare("SELECT * FROM projects WHERE user_id = ? ORDER BY name");
$stmt->bind_param("i", $userId);
$stmt->execute();
$projects = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$stmt = $conn->prepare("SELECT * FROM tags WHERE user_id = ? ORDER BY name");
$stmt->bind_param("i", $userId);
$stmt->execute();
$tags = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cài đặt - TASKFLOW</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
    <div class="d-flex justify-content-between mb-4">
        <h3>Tùy chỉnh TASKFLOW</h3>
        <a href="index.php" class="btn btn-outline-primary">Quay lại</a>
    </div>

    <?php hienThongBao(); ?>

    <div class="row g-4">
        <div class="col-md-6">
            <div class="card p-3">
                <h5>Giao diện</h5>
                <button type="button" class="btn btn-outline-secondary mb-3" id="darkModeButton">
                    Đổi giao diện sáng/tối
                </button>

                <h5>Âm thanh nhắc nhở</h5>
                <button type="button" class="btn btn-outline-primary" id="voiceButton">
                    Bật/tắt âm thanh
                </button>

                <button type="button" class="btn btn-outline-secondary mt-2" id="testVoice">
                    Nghe thử giọng đọc
                </button>
                <p class="small text-muted mt-2" id="voiceStatus"></p>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card p-3">
                <h5>Thêm dự án</h5>
                <form method="POST">
                    <input type="hidden" name="action" value="add_project">
                    <input class="form-control mb-2" name="name" placeholder="Tên dự án" required>
                    <input class="form-control form-control-color mb-2" type="color" name="color" value="#64748b">
                    <button class="btn btn-primary">Thêm dự án</button>
                </form>

                <hr>
                <?php foreach ($projects as $project): ?>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span>
                            <span style="color:<?= e($project['color']) ?>">●</span>
                            <?= e($project['name']) ?>
                        </span>
                        <form method="POST" onsubmit="return confirm('Xóa dự án này?')">
                            <input type="hidden" name="action" value="delete_project">
                            <input type="hidden" name="id" value="<?= (int)$project['id'] ?>">
                            <button class="btn btn-sm btn-outline-danger">Xóa</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card p-3">
                <h5>Thêm nhãn</h5>
                <form method="POST">
                    <input type="hidden" name="action" value="add_tag">
                    <input class="form-control mb-2" name="name" placeholder="Tên nhãn" required>
                    <input class="form-control form-control-color mb-2" type="color" name="color" value="#0d6efd">
                    <button class="btn btn-primary">Thêm nhãn</button>
                </form>

                <hr>
                <?php foreach ($tags as $tag): ?>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span>
                            <span style="color:<?= e($tag['color']) ?>">●</span>
                            <?= e($tag['name']) ?>
                        </span>
                        <form method="POST" onsubmit="return confirm('Xóa nhãn này?')">
                            <input type="hidden" name="action" value="delete_tag">
                            <input type="hidden" name="id" value="<?= (int)$tag['id'] ?>">
                            <button class="btn btn-sm btn-outline-danger">Xóa</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card p-3">
                <h5>Tài khoản</h5>
                <a href="taikhoan.php" class="btn btn-outline-primary mb-2">Thông tin tài khoản</a>
                <a href="xoataikhoan.php" class="btn btn-outline-danger">Xóa tài khoản</a>
            </div>
        </div>
    </div>
</div>

<script>
const voiceButton = document.getElementById('voiceButton');
const statusText = document.getElementById('voiceStatus');

function updateVoiceSetting() {
    const enabled = localStorage.getItem('voiceReminder') !== 'off';
    voiceButton.textContent = enabled ? '🔊 Đang bật âm thanh' : '🔇 Đang tắt âm thanh';
    statusText.textContent = enabled ? 'Nhắc nhở bằng giọng nói đang bật.' : 'Nhắc nhở bằng giọng nói đang tắt.';
}

voiceButton.addEventListener('click', () => {
    const enabled = localStorage.getItem('voiceReminder') !== 'off';
    localStorage.setItem('voiceReminder', enabled ? 'off' : 'on');
    updateVoiceSetting();
});

document.getElementById('testVoice').addEventListener('click', () => {
    if (!('speechSynthesis' in window)) {
        alert('Trình duyệt không hỗ trợ giọng đọc.');
        return;
    }

    localStorage.setItem('voiceReminder', 'on');
    updateVoiceSetting();

    const utterance = new SpeechSynthesisUtterance(
        'Xin chào! Đây là giọng đọc nhắc nhở của TASKFLOW.'
    );

    utterance.lang = 'vi-VN';
    utterance.volume = 1;
    utterance.rate = 0.9;

    const voices = speechSynthesis.getVoices();
    const vietnameseVoice = voices.find(v => v.lang.toLowerCase().startsWith('vi'));

    if (vietnameseVoice) utterance.voice = vietnameseVoice;

    speechSynthesis.cancel();
    speechSynthesis.speak(utterance);
});

document.getElementById('darkModeButton').addEventListener('click', () => {
    const enabled = localStorage.getItem('darkMode') === 'on';
    localStorage.setItem('darkMode', enabled ? 'off' : 'on');
    document.body.classList.toggle('bg-dark', !enabled);
    document.body.classList.toggle('text-white', !enabled);
});

updateVoiceSetting();
</script>
</body>
</html>
