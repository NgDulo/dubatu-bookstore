<?php
// =============================================================================
// File: register.php
// Vai trò: Đăng ký tài khoản Độc giả (validate regex/email/SĐT, băm bcrypt,
//          chặn trùng username/email & đổi Session ID chống Session Fixation).
// Ánh xạ báo cáo: FR-08, NFR-02.
// =============================================================================
require_once __DIR__ . '/config/db.php';

if (isLoggedIn()) {
    header("Location: index.php");
    exit;
}

$error = '';
$form = [
    'username'  => '',
    'full_name' => '',
    'email'     => '',
    'phone'     => '',
    'address'   => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['username']  = trim($_POST['username'] ?? '');
    $form['full_name'] = trim($_POST['full_name'] ?? '');
    $form['email']     = trim($_POST['email'] ?? '');
    $form['phone']     = trim($_POST['phone'] ?? '');
    $form['address']   = trim($_POST['address'] ?? '');
    $password          = $_POST['password'] ?? '';
    $passwordConfirm   = $_POST['password_confirm'] ?? '';

    if (!verifyCsrfToken()) {
        $error = "Phiên làm việc đã hết hạn. Vui lòng thử lại.";
    } elseif ($form['username'] === '' || $form['full_name'] === '' || $form['email'] === '' || $form['phone'] === '') {
        $error = "Vui lòng điền đầy đủ các trường bắt buộc (*).";
    } elseif (!preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $form['username'])) {
        $error = "Tên đăng nhập từ 3–50 ký tự, chỉ gồm chữ cái, số, dấu chấm hoặc gạch dưới.";
    } elseif (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $error = "Địa chỉ email không đúng định dạng.";
    } elseif (!preg_match('/^[0-9+\-\s]{8,15}$/', $form['phone'])) {
        $error = "Số điện thoại chưa hợp lệ (cần từ 8–15 chữ số).";
    } elseif (strlen($password) < 6) {
        $error = "Mật khẩu cần tối thiểu 6 ký tự.";
    } elseif ($password !== $passwordConfirm) {
        $error = "Mật khẩu nhập lại không khớp.";
    } else {
        $check = $conn->prepare("SELECT user_id FROM users WHERE username = ? OR email = ? LIMIT 1");
        $check->execute([$form['username'], $form['email']]);
        if ($check->fetch()) {
            $error = "Tên đăng nhập hoặc email này đã được đăng ký.";
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare("
                INSERT INTO users (username, full_name, email, phone, address, password_hash, role)
                VALUES (?, ?, ?, ?, ?, ?, 'customer')
            ");
            $stmt->execute([
                $form['username'],
                $form['full_name'],
                $form['email'],
                $form['phone'],
                $form['address'],
                $hash
            ]);
            $newId = (int)$conn->lastInsertId();

            session_regenerate_id(true);
            $_SESSION['user'] = [
                'user_id'   => $newId,
                'username'  => $form['username'],
                'full_name' => $form['full_name'],
                'email'     => $form['email'],
                'phone'     => $form['phone'],
                'address'   => $form['address'],
                'role'      => 'customer'
            ];
            $_SESSION['cart_loaded'] = true;
            syncCartToDb($conn);

            header("Location: index.php");
            exit;
        }
    }
}

$pageTitle = 'Đăng ký thành viên';
require_once __DIR__ . '/header.php';
?>

<main class="max-w-lg mx-auto px-4 py-10 w-full">
    <div class="bg-white border border-sand rounded-2xl p-7 sm:p-8 shadow-sm space-y-6">
        <div class="text-center space-y-2">
            <h1 class="font-serif-editorial text-2xl font-bold text-ink">Tạo tài khoản độc giả</h1>
            <div class="inline-flex items-center gap-1.5 text-xs text-terracotta bg-terracotta-soft px-3 py-1 rounded-full font-medium">
                <i class="fa-solid fa-ticket text-[11px]"></i>
                <span>Tặng mã <strong class="font-mono-code">WELCOME20</strong> giảm 20% cho đơn đầu tiên</span>
            </div>
        </div>

        <?php if ($error): ?>
            <div class="bg-rose-50 border border-rose-200 text-rose-800 text-xs px-4 py-3 rounded-xl flex items-center gap-2">
                <i class="fa-solid fa-circle-exclamation text-rose-600 shrink-0"></i>
                <span><?= htmlspecialchars($error) ?></span>
            </div>
        <?php endif; ?>

        <form method="POST" class="space-y-4 text-xs">
            <?= csrfField() ?>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                    <label class="block text-stone-700 font-semibold mb-1.5">Họ và tên *</label>
                    <input type="text" name="full_name" required value="<?= htmlspecialchars($form['full_name']) ?>"
                           placeholder="Nguyễn Minh Anh"
                           class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1.5">Tên đăng nhập *</label>
                    <input type="text" name="username" required value="<?= htmlspecialchars($form['username']) ?>"
                           placeholder="minhanh2026"
                           class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                    <label class="block text-stone-700 font-semibold mb-1.5">Email *</label>
                    <input type="email" name="email" required value="<?= htmlspecialchars($form['email']) ?>"
                           placeholder="ban@example.com"
                           class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1.5">Số điện thoại *</label>
                    <input type="tel" name="phone" required value="<?= htmlspecialchars($form['phone']) ?>"
                           placeholder="0912345678"
                           class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                </div>
            </div>

            <div>
                <label class="block text-stone-700 font-semibold mb-1.5">Địa chỉ giao hàng mặc định</label>
                <input type="text" name="address" value="<?= htmlspecialchars($form['address']) ?>"
                       placeholder="Số nhà, đường, quận/huyện, thành phố..."
                       class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                    <label class="block text-stone-700 font-semibold mb-1.5">Mật khẩu (≥ 6 ký tự) *</label>
                    <input type="password" name="password" required minlength="6" placeholder="••••••••"
                           class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1.5">Nhập lại mật khẩu *</label>
                    <input type="password" name="password_confirm" required minlength="6" placeholder="••••••••"
                           class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                </div>
            </div>

            <button type="submit"
                    class="w-full bg-forest hover:bg-forest-hover text-white font-semibold py-3 rounded-xl text-sm transition shadow-sm">
                Tạo tài khoản ngay
            </button>
        </form>

        <div class="pt-4 border-t border-sand text-center text-xs text-stone-500">
            Đã có tài khoản?
            <a href="login.php" class="text-forest font-semibold hover:underline">Đăng nhập tại đây</a>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/footer.php'; ?>
