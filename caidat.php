
<?php
require_once "config.php";
kiemTraDangNhap();

$userId = currentUserId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_project') {
        $name = trim($_POST['project_name'] ?? '');

        if ($name !== '') {
            $s = $conn->prepare("INSERT INTO projects(user_id, name) VALUES(?, ?)");
            $s->bind_param("is", $userId, $name);
            $s->execute();
            $s->close();
            thongBao('success', 'Đã thêm dự án.');
        }
    }

    if ($action === 'add_tag') {
        $name = trim($_POST['tag_name'] ?? '');

        if ($name !== '') {
            $s = $conn->prepare("INSERT INTO tags(user_id, name) VALUES(?, ?)");
            $s->bind_param("is", $userId, $name);
            $s->execute();
            $s->close();
            thongBao('success', 'Đã thêm nhãn.');
        }
    }

    if ($action === 'delete_project') {
        $id = (int)($_POST['id'] ?? 0);
        $s = $conn->prepare("DELETE FROM projects WHERE id=? AND user_id=?");
        $s->bind_param("ii", $id, $userId);
        $s->execute();
        $s->close();
        thongBao('success', 'Đã xóa dự án.');
    }

    if ($action === 'delete_tag') {
        $id = (int)($_POST['id'] ?? 0);
        $s = $conn->prepare("DELETE FROM tags WHERE id=? AND user_id=?");
        $s->bind_param("ii", $id, $userId);
        $s->execute();
        $s->close();
        thongBao('success', 'Đã xóa nhãn.');
    }

    header("Location: caidat.php");
    exit;
}

$p = $conn->prepare("SELECT * FROM projects WHERE user_id=? ORDER BY name");
$p->bind_param("i", $userId);
$p->execute();
$projects = $p->get_result()->fetch_all(MYSQLI_ASSOC);
$p->close();

$t = $conn->prepare("SELECT * FROM tags WHERE user_id=? ORDER BY name");
$t->bind_param("i", $userId);
$t->execute();
$tags = $t->get_result()->fetch_all(MYSQLI_ASSOC);
$t->close();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Cài đặt TASKFLOW</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background: #f5f7fb;
    color: #172033;
    font-family: Arial, sans-serif;
}
.wrap {
    max-width: 900px;
    margin: 30px auto;
    padding: 0 15px;
}
.panel {
    background: white;
    border-radius: 16px;
    padding: 24px;
    margin-bottom: 18px;
    box-shadow: 0 3px 15px #00000008;
}
.dark {
    background: #111827;
    color: #e5e7eb;
}
.dark .panel {
    background: #1f2937;
    color: #e5e7eb;
}
.dark .form-control {
    background: #374151;
    color: white;
    border-color: #4b5563;
}
.dark .form-control::placeholder {
    color: #cbd5e1;
}
.account-link {
    display: block;
    padding: 12px 0;
    text-decoration: none;
    border-bottom: 1px solid #e5e7eb;
}
.account-link:last-child {
    border-bottom: none;
}
.delete-account {
    color: #dc2626;
    font-weight: bold;
}
</style>
</head>

<body>
<main class="wrap">

    <div class="d-flex justify-content-between align-items-center mb-3">
        <h3>Cài đặt</h3>
        <a href="index.php" class="btn btn-light">← Trang chủ</a>
    </div>

    <?php hienThongBao(); ?>

    <section class="panel">
        <h5>Giao diện và giọng đọc</h5>

        <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" id="darkToggle">
            <label class="form-check-label" for="darkToggle">
                Chế độ tối
            </label>
        </div>

        <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" id="voiceToggle">
            <label class="form-check-label" for="voiceToggle">
                Bật nhắc nhở bằng giọng nói
            </label>
        </div>

        <button type="button" class="btn btn-success" id="testVoice">
            🔊 Nghe thử giọng nói
        </button>

        <p class="small text-muted mt-3 mb-0">
            Nếu chưa nghe được, hãy bấm nút nghe thử để cho phép trình duyệt phát âm thanh.
        </p>
    </section>

    <section class="panel">
        <h5>Quản lý dự án</h5>

        <form method="post" class="d-flex gap-2 mb-3">
            <input type="hidden" name="action" value="add_project">
            <input class="form-control" name="project_name"
                   placeholder="Tên dự án mới" required>
            <button class="btn btn-primary">Thêm</button>
        </form>

        <?php foreach ($projects as $x): ?>
            <div class="d-flex justify-content-between border-bottom py-2">
                <?= e($x['name']) ?>

                <form method="post">
                    <input type="hidden" name="action" value="delete_project">
                    <input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger"
                            onclick="return confirm('Xóa dự án này?')">
                        Xóa
                    </button>
                </form>
            </div>
        <?php endforeach; ?>
    </section>

    <section class="panel">
        <h5>Quản lý nhãn</h5>

        <form method="post" class="d-flex gap-2 mb-3">
            <input type="hidden" name="action" value="add_tag">
            <input class="form-control" name="tag_name"
                   placeholder="Tên nhãn mới" required>
            <button class="btn btn-primary">Thêm</button>
        </form>

        <?php foreach ($tags as $x): ?>
            <div class="d-flex justify-content-between border-bottom py-2">
                <?= e($x['name']) ?>

                <form method="post">
                    <input type="hidden" name="action" value="delete_tag">
                    <input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger"
                            onclick="return confirm('Xóa nhãn này?')">
                        Xóa
                    </button>
                </form>
            </div>
        <?php endforeach; ?>
    </section>

    <section class="panel">
        <h5>Quản lý tài khoản</h5>

        <a href="taikhoan.php" class="account-link">
            👤 Quản lý tài khoản
        </a>

        <a href="dangxuat.php" class="account-link">
            🚪 Đăng xuất
        </a>

        <a href="xoataikhoan.php" class="account-link delete-account"
           onclick="return confirm('Bạn muốn chuyển đến trang xóa tài khoản?')">
            🗑️ Xóa tài khoản
        </a>
    </section>

</main>

<script>
const voiceToggle = document.getElementById('voiceToggle');
const darkToggle = document.getElementById('darkToggle');
const testVoice = document.getElementById('testVoice');

voiceToggle.checked = localStorage.getItem('voiceReminder') === 'on';
darkToggle.checked = localStorage.getItem('darkMode') === 'on';

if (darkToggle.checked) {
    document.body.classList.add('dark');
}

voiceToggle.addEventListener('change', () => {
    localStorage.setItem(
        'voiceReminder',
        voiceToggle.checked ? 'on' : 'off'
    );

    if (!voiceToggle.checked && 'speechSynthesis' in window) {
        window.speechSynthesis.cancel();
    }
});

testVoice.addEventListener('click', () => {
    if (!('speechSynthesis' in window)) {
        alert('Trình duyệt không hỗ trợ giọng nói.');
        return;
    }

    localStorage.setItem('voiceUnlocked', 'on');

    const speech = new SpeechSynthesisUtterance(
        'Xin chào. Hệ thống TASKFLOW đã sẵn sàng nhắc nhở công việc cho bạn.'
    );

    speech.lang = 'vi-VN';
    speech.rate = 0.9;

    const voices = window.speechSynthesis.getVoices();
    const vietnameseVoice = voices.find(v =>
        v.lang.toLowerCase().startsWith('vi')
    );

    if (vietnameseVoice) {
        speech.voice = vietnameseVoice;
    }

    window.speechSynthesis.cancel();
    window.speechSynthesis.speak(speech);
});

darkToggle.addEventListener('change', () => {
    localStorage.setItem(
        'darkMode',
        darkToggle.checked ? 'on' : 'off'
    );

    document.body.classList.toggle('dark', darkToggle.checked);
});
</script>

</body>
</html>
