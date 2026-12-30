<?php
// =============================================================================
// File: footer.php
// Vai trò: Chân trang DÀNH RIÊNG cho cửa hàng khách hàng (Storefront).
// =============================================================================
?>
    <!-- Chân trang nhà sách -->
    <footer class="bg-[#1C2520] text-[#D2CCC0] mt-20 border-t border-black/10">
        <div class="max-w-7xl mx-auto px-4 pt-14 pb-10">
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-12 gap-10 pb-10 border-b border-white/10">

                <!-- Thương hiệu -->
                <div class="lg:col-span-4 space-y-4">
                    <a href="index.php" class="inline-flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-lg bg-[#E8C58E] text-[#1C2520] flex items-center justify-center">
                            <i class="fa-solid fa-book-open text-sm"></i>
                        </div>
                        <div>
                            <div class="text-xl font-bold font-serif-editorial text-white tracking-tight">DUBATU</div>
                            <div class="text-[10px] uppercase tracking-[0.16em] text-[#B8B0A0] -mt-0.5">Nhà sách trực tuyến</div>
                        </div>
                    </a>
                    <p class="text-xs leading-relaxed text-[#B8B0A0] max-w-sm">
                        Nhà sách trực tuyến chọn lọc sách văn học, kinh tế, kỹ năng, ngoại văn, truyện tranh và văn phòng phẩm chính hãng. Tích hợp thanh toán QR 24/7 và giao hàng toàn quốc.
                    </p>
                    <div class="flex items-center gap-2 text-xs text-[#E8C58E]">
                        <i class="fa-solid fa-location-dot"></i>
                        <span>Số 150 đường B, Quận Lê Chân, TP. Hải Phòng</span>
                    </div>
                </div>

                <!-- Danh mục -->
                <div class="lg:col-span-3 space-y-3">
                    <h5 class="text-white font-serif-editorial font-semibold text-sm">Tủ sách nổi bật</h5>
                    <ul class="space-y-2 text-xs text-[#B8B0A0]">
                        <li><a href="category.php?slug=van-hoc-hien-dai" class="hover:text-white transition">Văn học hiện đại</a></li>
                        <li><a href="category.php?slug=kinh-te-khoi-nghiep" class="hover:text-white transition">Kinh tế — Khởi nghiệp</a></li>
                        <li><a href="category.php?slug=tam-ly-ky-nang" class="hover:text-white transition">Tâm lý — Kỹ năng sống</a></li>
                        <li><a href="category.php?slug=foreign-books" class="hover:text-white transition">Sách ngoại văn (Foreign Books)</a></li>
                        <li><a href="category.php?slug=manga-comic" class="hover:text-white transition">Manga &amp; Comic</a></li>
                        <li><a href="category.php?slug=van-phong-pham" class="hover:text-white transition">Văn phòng phẩm &amp; Sổ tay</a></li>
                    </ul>
                </div>

                <!-- Hỗ trợ khách hàng -->
                <div class="lg:col-span-2 space-y-3">
                    <h5 class="text-white font-serif-editorial font-semibold text-sm">Hỗ trợ độc giả</h5>
                    <ul class="space-y-2 text-xs text-[#B8B0A0]">
                        <li><a href="orders.php" class="hover:text-white transition">Tra cứu đơn hàng</a></li>
                        <li><a href="index.php#voucherSection" class="hover:text-white transition">Ưu đãi &amp; Mã giảm giá</a></li>
                        <li><a href="cart.php" class="hover:text-white transition">Giỏ hàng của bạn</a></li>
                        <li><a href="register.php" class="hover:text-white transition">Đăng ký thành viên</a></li>
                    </ul>
                </div>

                <!-- Liên hệ & Thanh toán -->
                <div class="lg:col-span-3 space-y-4">
                    <h5 class="text-white font-serif-editorial font-semibold text-sm">Liên hệ &amp; Thanh toán</h5>
                    <div class="space-y-1.5 text-xs text-[#B8B0A0]">
                        <div>Hotline đặt sách: <strong class="text-white">1900 6868</strong> (8:00 – 21:00)</div>
                        <div>Email: <strong class="text-white">hotro@dubatu.vn</strong></div>
                    </div>
                    <div class="space-y-2 pt-1">
                        <div class="text-[11px] uppercase tracking-wider text-[#9A9282] font-semibold">Phương thức chấp nhận</div>
                        <div class="flex flex-wrap gap-2 text-[11px]">
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded bg-white/10 text-white font-medium border border-white/10">
                                <i class="fa-solid fa-qrcode text-[#E8C58E]"></i> Chuyển khoản QR
                            </span>
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded bg-white/10 text-[#E6E0D5] border border-white/10">
                                <i class="fa-solid fa-money-bill-wave text-[#E8C58E]"></i> Thanh toán COD
                            </span>
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded bg-white/10 text-[#E6E0D5] border border-white/10">
                                <i class="fa-solid fa-building-columns text-[#E8C58E]"></i> Vietcombank
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="pt-6 flex flex-col sm:flex-row items-center justify-between gap-3 text-[11px] text-[#9A9282]">
                <div>© 2026 Nhà Sách DUBATU. Bảo lưu mọi quyền.</div>
                <div>Hệ thống nhà sách trực tuyến tích hợp thanh toán QR &amp; đối soát tự động.</div>
            </div>
        </div>
    </footer>
</body>
</html>
