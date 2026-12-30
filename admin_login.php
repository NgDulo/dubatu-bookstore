<?php
// =============================================================================
// File: admin_login.php
// Vai trò: Cổng đăng nhập ĐỘC LẬP dành riêng cho Quản trị viên (Admin Portal).
// Điểm tách biệt: KHÔNG nạp header.php/footer.php của cửa hàng khách hàng.
// Ánh xạ báo cáo: FR-08, FR-09, NFR-02 (CSRF + bcrypt + session_regenerate_id).
// =============================================================================
require_once __DIR__ . '/config/db.php';

if (isAdmin()) {
    header('Location: admin.php');
    exit;
}

$error      = '';
$loginInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $loginInput = trim($_POST['username'] ?? '');
    $password   = $_POST['password'] ?? '';

    if (!verifyCsrfToken()) {
        $error = 'Phiên làm việc đã hết hạn. Vui lòng tải lại trang.';
    } elseif ($loginInput === '' || $password === '') {
        $error = 'Vui lòng nhập đầy đủ tên đăng nhập/email và mật khẩu.';
    } else {
        // Chỉ tìm tài khoản theo username hoặc email bằng Prepared Statement
        $stmt = $conn->prepare('SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1');
        $stmt->execute([$loginInput, $loginInput]);
        $u = $stmt->fetch();

        if (!$u || !password_verify($password, $u['password_hash'])) {
            $error = 'Tên đăng nhập hoặc mật khẩu không chính xác.';
        } elseif (($u['role'] ?? '') !== 'admin') {
            $error = 'Tài khoản này không có quyền quản trị viên.';
        } else {
            // Đổi Session ID chống Session Fixation và xóa giỏ tạm để tách biệt phiên
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'user_id'   => (int)$u['user_id'],
                'username'  => $u['username'],
                'full_name' => $u['full_name'],
                'email'     => $u['email'],
                'phone'     => $u['phone'],
                'address'   => $u['address'],
                'role'      => 'admin',
            ];
            $_SESSION['cart']        = [];
            $_SESSION['cart_loaded'] = true;
            unset($_SESSION['applied_voucher']);

            header('Location: admin.php');
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Đăng nhập Quản trị | DUBATU Admin Portal</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        paper: '#FBF9F5',
                        sand: '#E6DFD3',
                        ink: '#1F1D1A',
                        forest: { DEFAULT: '#1B4332', hover: '#143326', soft: '#EDF4F0' },
                        terracotta: { DEFAULT: '#B83B2A', hover: '#962E20' }
                    },
                    fontFamily: {
                        sans: ['"Be Vietnam Pro"', 'system-ui', 'sans-serif'],
                        serif: ['"Lora"', 'Georgia', 'serif'],
                        mono: ['"JetBrains Mono"', 'ui-monospace', 'monospace']
                    }
                }
            }
        }
    </script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;600;700&family=JetBrains+Mono:wght@500;600&family=Lora:wght@600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=20261230">
</head>
<body class="min-h-screen bg-[#0F291E] text-ink flex items-center justify-center p-4">

    <div class="w-full max-w-md space-y-5">
        <!-- Nhận diện riêng cho Cổng quản trị -->
        <div class="text-center space-y-2">
            <div class="w-14 h-14 mx-auto rounded-2xl bg-[#E8C58E] text-[#0F291E] flex items-center justify-center text-2xl shadow-lg">
                <i class="fa-solid fa-shield-halved"></i>
            </div>
            <div class="text-[11px] font-mono-code font-semibold uppercase tracking-[0.22em] text-[#E8C58E]">
                DUBATU ADMIN PORTAL
            </div>
            <h1 class="font-serif-editorial text-2xl font-bold text-white">Cổng quản trị hệ thống</h1>
            <p class="text-xs text-[#C7D3CC]">Khu vực tách biệt dành riêng cho Quản trị viên vận hành</p>
        </div>

        <!-- Thẻ đăng nhập -->
        <div class="bg-white rounded-2xl p-7 sm:p-8 shadow-2xl border border-white/10 space-y-5">
            <?php if ($error): ?>
                <div class="bg-rose-50 border border-rose-200 text-rose-800 text-xs px-4 py-3 rounded-xl flex items-center gap-2">
                    <i class="fa-solid fa-circle-exclamation text-rose-600 shrink-0"></i>
                    <span><?= htmlspecialchars($error) ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" class="space-y-4 text-xs">
                <?= csrfField() ?>

                <div>
                    <label class="block text-stone-700 font-semibold mb-1.5">Tài khoản quản trị hoặc Email</label>
                    <div class="relative">
                        <i class="fa-solid fa-user-shield text-stone-400 absolute left-3.5 top-1/2 -translate-y-1/2 text-xs"></i>
                        <input type="text" name="username" required autofocus value="<?= htmlspecialchars($loginInput) ?>"
                               placeholder="admin"
                               class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg pl-9 pr-3.5 py-2.5 text-sm text-ink focus:outline-none">
                    </div>
                </div>

                <div>
                    <label class="block text-stone-700 font-semibold mb-1.5">Mật khẩu</label>
                    <div class="relative">
                        <i class="fa-solid fa-lock text-stone-400 absolute left-3.5 top-1/2 -translate-y-1/2 text-xs"></i>
                        <input id="adminPassword" type="password" name="password" required placeholder="••••••••"
                               class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg pl-9 pr-10 py-2.5 text-sm text-ink focus:outline-none">
                        <button type="button" onclick="toggleAdminPwd(this)"
                                class="absolute right-3 top-1/2 -translate-y-1/2 text-stone-400 hover:text-ink" title="Hiện/ẩn mật khẩu">
                            <i class="fa-regular fa-eye text-xs"></i>
                        </button>
                    </div>
                </div>

                <button type="submit"
                        class="w-full bg-forest hover:bg-forest-hover text-white font-semibold py-3 rounded-xl text-sm transition shadow-sm">
                    Đăng nhập quản trị
                </button>
            </form>

            <div class="pt-4 border-t border-sand text-center">
                <a href="index.php" class="text-xs text-stone-500 hover:text-forest font-medium inline-flex items-center gap-1.5 transition">
                    <i class="fa-solid fa-arrow-left text-[10px]"></i>
                    <span>Quay lại trang cửa hàng</span>
                </a>
            </div>
        </div>
    </div>

    <script>
        function toggleAdminPwd(btn) {
            const input = document.getElementById('adminPassword');
            const icon  = btn.querySelector('i');
            if (input.type === 'password') {
                input.type = 'text';
                icon.className = 'fa-regular fa-eye-slash text-xs';
            } else {
                input.type = 'password';
                icon.className = 'fa-regular fa-eye text-xs';
            }
        }
    </script>
</body>
</html>
