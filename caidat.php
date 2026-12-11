
<?php
require_once "config.php";
kiemTraDangNhap();

$userId = currentUserId();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cài đặt - TASKFLOW</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <style>
        body {
            min-height: 100vh;
            background:
                radial-gradient(circle at 10% 10%, #f0e8ff, transparent 28rem),
                radial-gradient(circle at 90% 85%, #e4f6ed, transparent 28rem),
                #f8f7fc;
            color: #514666;
        }

        .setting-card {
            background: rgba(255,255,255,.92);
            border: 1px solid #e9e0f4;
            border-radius: 20px;
            padding: 24px;
            box-shadow: 0 8px 24px rgba(117,94,158,.09);
            height: 100%;
        }

        .setting-card h5 {
            color: #8068b5;
            font-weight: 750;
            margin-bottom: 18px;
        }

        .btn {
            border-radius: 11px;
            font-weight: 600;
        }

        .page-title {
            font-weight: 850;
            background: linear-gradient(95deg,#7861b4,#d47fa7 55%,#69a995);
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
        }

        body.dark-mode {
            background: #171d2b;
            color: #edf0fa;
        }

        body.dark-mode .setting-card {
            background: #222b3d;
            color: #edf0fa;
            border-color: #414b63;
        }

        body.dark-mode .setting-card h5 {
            color: #c6b3f2;
        }
    </style>
</head>

<body>
<div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <h3 class="page-title mb-0">⚙️ Tùy chỉnh TASKFLOW</h3>
        <a href="index.php" class="btn btn-outline-primary">← Quay lại</a>
    </div>

    <?php hienThongBao(); ?>

    <div class="row g-4">

        <!-- Cài đặt giao diện và âm thanh -->
        <div class="col-md-6">
            <div class="setting-card">
                <h5>🎨 Giao diện</h5>

                <button type="button"
                        class="btn btn-outline-secondary mb-4"
                        id="darkModeButton">
                    Đổi giao diện sáng/tối
                </button>

                <hr>

                <h5>🔊 Âm thanh nhắc nhở</h5>

                <button type="button"
                        class="btn btn-outline-primary mb-2"
                        id="voiceButton">
                    Bật/tắt âm thanh
                </button>

                <button type="button"
                        class="btn btn-outline-secondary d-block mt-2"
                        id="testVoice">
                    Nghe thử giọng đọc
                </button>

                <p class="small text-muted mt-3 mb-0"
                   id="voiceStatus"></p>
            </div>
        </div>

        <!-- Cài đặt tài khoản -->
        <div class="col-md-6">
            <div class="setting-card">
                <h5>👤 Tài khoản</h5>

                <a href="taikhoan.php"
                   class="btn btn-outline-primary d-block mb-3">
                    Thông tin tài khoản
                </a>

                <a href="xoataikhoan.php"
                   class="btn btn-outline-danger d-block">
                    Xóa tài khoản
                </a>
            </div>
        </div>

    </div>
</div>

<script>
const voiceButton = document.getElementById('voiceButton');
const statusText = document.getElementById('voiceStatus');

function updateVoiceSetting() {
    const enabled = localStorage.getItem('voiceReminder') !== 'off';

    voiceButton.textContent = enabled
        ? '🔊 Đang bật âm thanh'
        : '🔇 Đang tắt âm thanh';

    statusText.textContent = enabled
        ? 'Nhắc nhở bằng giọng nói đang bật.'
        : 'Nhắc nhở bằng giọng nói đang tắt.';
}

voiceButton.addEventListener('click', () => {
    const enabled = localStorage.getItem('voiceReminder') !== 'off';

    localStorage.setItem(
        'voiceReminder',
        enabled ? 'off' : 'on'
    );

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

    const vietnameseVoice = voices.find(
        v => v.lang.toLowerCase().startsWith('vi')
    );

    if (vietnameseVoice) {
        utterance.voice = vietnameseVoice;
    }

    speechSynthesis.cancel();
    speechSynthesis.speak(utterance);
});

document.getElementById('darkModeButton').addEventListener('click', () => {
    const enabled = localStorage.getItem('darkMode') === 'on';

    localStorage.setItem('darkMode', enabled ? 'off' : 'on');

    document.body.classList.toggle('dark-mode', !enabled);
});

if (localStorage.getItem('darkMode') === 'on') {
    document.body.classList.add('dark-mode');
}

updateVoiceSetting();
</script>

</body>
</html>