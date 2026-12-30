<?php
// =============================================================================
// File: profile.php
// Vai trò: Quản lý hồ sơ giao hàng mặc định & đổi mật khẩu (yêu cầu mật khẩu cũ).
// Ánh xạ báo cáo: FR-08, NFR-02 (CSRF + password_verify/bcrypt).
// =============================================================================
require_once __DIR__ . '/config/db.php';

if (!isLoggedIn()) {
    header("Location: login.php");
    exit;
}

$userId = (int)$_SESSION['user']['user_id'];
$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $err = "Phiên làm việc đã hết hạn. Vui lòng thử lại.";
    } else {
        $formType = $_POST['form_type'] ?? '';

        if ($formType === 'update_profile') {
            $fullName = trim($_POST['full_name'] ?? '');
            $phone    = trim($_POST['phone'] ?? '');
            $address  = trim($_POST['address'] ?? '');

            if ($fullName === '') {
                $err = "Họ và tên không được để trống.";
            } elseif ($phone !== '' && !preg_match('/^[0-9+\-\s]{8,15}$/', $phone)) {
                $err = "Số điện thoại chưa đúng định dạng (8–15 chữ số).";
            } else {
                $stmt = $conn->prepare("UPDATE users SET full_name = ?, phone = ?, address = ? WHERE user_id = ?");
                $stmt->execute([$fullName, $phone, $address, $userId]);
                $_SESSION['user']['full_name'] = $fullName;
                $_SESSION['user']['phone']     = $phone;
                $_SESSION['user']['address']   = $address;
                $msg = "Đã cập nhật thông tin tài khoản thành công.";
            }
        } elseif ($formType === 'change_password') {
            $currentPwd = $_POST['current_password'] ?? '';
            $newPwd     = $_POST['new_password'] ?? '';
            $confirmPwd = $_POST['confirm_password'] ?? '';

            $stmt = $conn->prepare("SELECT password_hash FROM users WHERE user_id = ?");
            $stmt->execute([$userId]);
            $hash = $stmt->fetchColumn();

            if (!$hash || !password_verify($currentPwd, $hash)) {
                $err = "Mật khẩu hiện tại chưa chính xác.";
            } elseif (strlen($newPwd) < 6) {
                $err = "Mật khẩu mới phải từ 6 ký tự trở lên.";
            } elseif ($newPwd !== $confirmPwd) {
                $err = "Mật khẩu mới nhập lại không khớp.";
            } else {
                $newHash = password_hash($newPwd, PASSWORD_DEFAULT);
                $conn->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?")->execute([$newHash, $userId]);
                $msg = "Đã đổi mật khẩu thành công.";
            }
        }
    }
}

$uStmt = $conn->prepare("SELECT user_id, username, full_name, email, phone, address, role, created_at FROM users WHERE user_id = ?");
$uStmt->execute([$userId]);
$profile = $uStmt->fetch();

$orderCountStmt = $conn->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ?");
$orderCountStmt->execute([$userId]);
$myOrderCount = (int)$orderCountStmt->fetchColumn();

$pageTitle = 'Thông tin tài khoản';
require_once __DIR__ . '/header.php';
?>

<main class="max-w-5xl mx-auto px-4 py-8 space-y-6 w-full">
    <div class="flex flex-wrap items-end justify-between gap-4 pb-4 border-b border-sand">
        <div>
            <h1 class="font-serif-editorial text-2xl sm:text-3xl font-bold text-ink">Thông tin tài khoản</h1>
            <p class="text-xs sm:text-sm text-stone-500 mt-1">Cập nhật thông tin giao hàng mặc định để đặt sách nhanh hơn.</p>
        </div>
        <a href="orders.php" class="text-xs font-semibold text-forest hover:underline">
            Xem lịch sử đơn hàng (<?= $myOrderCount ?>) <i class="fa-solid fa-arrow-right text-[10px] ml-1"></i>
        </a>
    </div>

    <?php if ($msg): ?>
        <div class="bg-forest-soft border border-[#C6DDD0] text-forest px-4 py-3 rounded-xl text-xs font-medium flex items-center gap-2">
            <i class="fa-solid fa-circle-check"></i><span><?= htmlspecialchars($msg) ?></span>
        </div>
    <?php endif; ?>
    <?php if ($err): ?>
        <div class="bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 rounded-xl text-xs font-medium flex items-center gap-2">
            <i class="fa-solid fa-circle-exclamation"></i><span><?= htmlspecialchars($err) ?></span>
        </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
        <!-- Tóm tắt thành viên -->
        <aside class="lg:col-span-4 bg-white border border-sand rounded-2xl p-6 space-y-4">
            <div class="flex items-center gap-3.5">
                <div class="w-12 h-12 rounded-full bg-forest text-white font-serif-editorial font-bold text-lg flex items-center justify-center">
                    <?= mb_strtoupper(mb_substr($profile['full_name'], 0, 1, 'UTF-8'), 'UTF-8') ?>
                </div>
                <div class="min-w-0">
                    <div class="font-semibold text-ink truncate"><?= htmlspecialchars($profile['full_name']) ?></div>
                    <div class="text-xs text-stone-500 truncate">@<?= htmlspecialchars($profile['username']) ?></div>
                </div>
            </div>

            <div class="pt-3 border-t border-sand space-y-2 text-xs text-stone-600">
                <div class="flex justify-between"><span>Email:</span><strong class="text-ink"><?= htmlspecialchars($profile['email']) ?></strong></div>
                <div class="flex justify-between"><span>Vai trò:</span><strong class="text-forest"><?= $profile['role'] === 'admin' ? 'Quản trị viên' : 'Độc giả thành viên' ?></strong></div>
                <div class="flex justify-between"><span>Tham gia từ:</span><span><?= htmlspecialchars(date('d/m/Y', strtotime($profile['created_at']))) ?></span></div>
                <div class="flex justify-between"><span>Số đơn đã đặt:</span><strong class="text-ink"><?= $myOrderCount ?></strong></div>
            </div>
        </aside>

        <!-- Form cập nhật hồ sơ & đổi mật khẩu -->
        <div class="lg:col-span-8 space-y-6">
            <section class="bg-white border border-sand rounded-2xl p-6 space-y-4">
                <h2 class="font-serif-editorial text-lg font-bold text-ink pb-2 border-b border-sand">Thông tin giao hàng mặc định</h2>
                <form method="POST" class="space-y-4 text-xs">
                    <?= csrfField() ?>
                    <input type="hidden" name="form_type" value="update_profile">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-stone-700 font-semibold mb-1.5">Họ và tên *</label>
                            <input type="text" name="full_name" required value="<?= htmlspecialchars($profile['full_name']) ?>"
                                   class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-stone-700 font-semibold mb-1.5">Số điện thoại</label>
                            <input type="tel" name="phone" value="<?= htmlspecialchars($profile['phone']) ?>"
                                   class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                        </div>
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1.5">Địa chỉ giao hàng</label>
                        <input type="text" name="address" value="<?= htmlspecialchars($profile['address']) ?>"
                               class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                    </div>
                    <button type="submit" class="bg-forest hover:bg-forest-hover text-white font-semibold px-5 py-2.5 rounded-lg text-xs transition">
                        Lưu thay đổi
                    </button>
                </form>
            </section>

            <section class="bg-white border border-sand rounded-2xl p-6 space-y-4">
                <h2 class="font-serif-editorial text-lg font-bold text-ink pb-2 border-b border-sand">Đổi mật khẩu</h2>
                <form method="POST" class="space-y-4 text-xs">
                    <?= csrfField() ?>
                    <input type="hidden" name="form_type" value="change_password">
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1.5">Mật khẩu hiện tại *</label>
                        <input type="password" name="current_password" required
                               class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-stone-700 font-semibold mb-1.5">Mật khẩu mới (≥ 6 ký tự) *</label>
                            <input type="password" name="new_password" required minlength="6"
                                   class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-stone-700 font-semibold mb-1.5">Nhập lại mật khẩu mới *</label>
                            <input type="password" name="confirm_password" required minlength="6"
                                   class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                        </div>
                    </div>
                    <button type="submit" class="bg-ink hover:bg-stone-800 text-white font-semibold px-5 py-2.5 rounded-lg text-xs transition">
                        Cập nhật mật khẩu
                    </button>
                </form>
            </section>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/footer.php'; ?>
