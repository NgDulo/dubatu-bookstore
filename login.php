<?php
// =============================================================================
// File: login.php
// Vai trò: Đăng nhập dành cho Khách hàng (Độc giả DUBATU).
// Lưu ý: Quản trị viên có cổng đăng nhập tách biệt tại admin_login.php.
// Ánh xạ báo cáo: FR-08, NFR-02 (bcrypt + CSRF + session_regenerate_id).
// =============================================================================
require_once __DIR__ . '/config/db.php';

if (isLoggedIn()) {
    header("Location: " . (isAdmin() ? "admin.php" : "index.php"));
    exit;
}

$error      = '';
$loginInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $loginInput = trim($_POST['username'] ?? '');
    $password   = $_POST['password'] ?? '';

    if (!verifyCsrfToken()) {
        $error = "Phiên làm việc đã hết hạn. Vui lòng thử lại.";
    } elseif ($loginInput === '' || $password === '') {
        $error = "Vui lòng nhập đầy đủ tên đăng nhập/email và mật khẩu.";
    } else {
        $stmt = $conn->prepare("SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1");
        $stmt->execute([$loginInput, $loginInput]);
        $u = $stmt->fetch();

        if ($u && password_verify($password, $u['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'user_id'   => (int)$u['user_id'],
                'username'  => $u['username'],
                'full_name' => $u['full_name'],
                'email'     => $u['email'],
                'phone'     => $u['phone'],
                'address'   => $u['address'],
                'role'      => $u['role']
            ];
            $_SESSION['cart_loaded'] = false;
            loadCartFromDb($conn);

            header("Location: " . ($u['role'] === 'admin' ? "admin.php" : "index.php"));
            exit;
        } else {
            $error = "Tên đăng nhập/email hoặc mật khẩu chưa chính xác.";
        }
    }
}

$pageTitle = 'Đăng nhập';
require_once __DIR__ . '/header.php';
?>

<main class="max-w-md mx-auto px-4 py-12 w-full">
    <div class="bg-white border border-sand rounded-2xl p-7 sm:p-8 shadow-sm space-y-6">
        <div class="text-center space-y-2">
            <div class="w-12 h-12 mx-auto rounded-xl bg-forest text-paper flex items-center justify-center text-lg shadow-xs">
                <i class="fa-solid fa-book-open"></i>
            </div>
            <h1 class="font-serif-editorial text-2xl font-bold text-ink">Đăng nhập DUBATU</h1>
            <p class="text-xs text-stone-500">Đăng nhập tài khoản Độc giả để theo dõi đơn hàng &amp; lưu giỏ sách</p>
        </div>

        <?php if ($error): ?>
            <div class="bg-rose-50 border border-rose-200 text-rose-800 text-xs px-4 py-3 rounded-xl flex items-center gap-2">
                <i class="fa-solid fa-circle-exclamation text-rose-600 shrink-0"></i>
                <span><?= htmlspecialchars($error) ?></span>
            </div>
        <?php endif; ?>

        <form method="POST" class="space-y-4 text-xs">
            <?= csrfField() ?>
            <div>
                <label class="block text-stone-700 font-semibold mb-1.5">Tên đăng nhập hoặc Email</label>
                <input type="text" name="username" required value="<?= htmlspecialchars($loginInput) ?>"
                       placeholder="Nhập username hoặc email..."
                       class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
            </div>

            <div>
                <label class="block text-stone-700 font-semibold mb-1.5">Mật khẩu</label>
                <div class="relative">
                    <input id="loginPassword" type="password" name="password" required placeholder="Nhập mật khẩu..."
                           class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg pl-3.5 pr-10 py-2.5 text-sm text-ink focus:outline-none">
                    <button type="button" onclick="togglePwd('loginPassword', this)"
                            class="absolute right-3 top-1/2 -translate-y-1/2 text-stone-400 hover:text-ink" title="Hiện/ẩn mật khẩu">
                        <i class="fa-regular fa-eye text-xs"></i>
                    </button>
                </div>
            </div>

            <button type="submit"
                    class="w-full bg-forest hover:bg-forest-hover text-white font-semibold py-3 rounded-xl text-sm transition shadow-sm">
                Đăng nhập
            </button>
        </form>

        <div class="pt-4 border-t border-sand text-center space-y-2 text-xs text-stone-500">
            <div>
                Chưa có tài khoản?
                <a href="register.php" class="text-forest font-semibold hover:underline">Đăng ký thành viên mới</a>
            </div>
            <div>
                <a href="admin_login.php" class="text-[11px] text-stone-400 hover:text-forest transition">
                    Quản trị viên? Đăng nhập Cổng quản trị →
                </a>
            </div>
        </div>
    </div>
</main>

<script>
    function togglePwd(id, btn) {
        const input = document.getElementById(id);
        const icon = btn.querySelector('i');
        if (input.type === 'password') {
            input.type = 'text';
            icon.className = 'fa-regular fa-eye-slash text-xs';
        } else {
            input.type = 'password';
            icon.className = 'fa-regular fa-eye text-xs';
        }
    }
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
