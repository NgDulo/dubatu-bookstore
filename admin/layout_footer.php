<?php
// =============================================================================
// File: admin/layout_footer.php
// Vai trò: Phần đóng khung HTML, chân trang tối giản & tiện ích JS riêng của Admin Portal.
// =============================================================================
?>
            </main>

            <footer class="px-4 sm:px-7 py-4 border-t border-sand bg-white/70 text-[11px] text-stone-500 flex flex-wrap items-center justify-between gap-2">
                <div>DUBATU Admin Portal · Phân hệ quản trị tách biệt</div>
                <div>Đối soát tự động &amp; bảo mật CSRF/Prepared Statement</div>
            </footer>
        </div>
    </div>

    <!-- Khung thông báo nổi (Toast) riêng cho Admin -->
    <div id="adminToastContainer" class="fixed bottom-5 right-5 z-50 flex flex-col gap-2 max-w-sm pointer-events-none"></div>

    <script>
        function toggleAdminSidebar(open) {
            const sidebar = document.getElementById('adminSidebar');
            const overlay = document.getElementById('adminSidebarOverlay');
            if (!sidebar || !overlay) return;
            sidebar.classList.toggle('-translate-x-full', !open);
            overlay.classList.toggle('hidden', !open);
        }

        function showAdminToast(message, isError = false) {
            const container = document.getElementById('adminToastContainer');
            if (!container) return;
            const toast = document.createElement('div');
            toast.className = 'dubatu-toast pointer-events-auto flex items-center gap-2.5 px-4 py-3 rounded-xl shadow-lg border text-xs font-medium ' +
                (isError ? 'bg-rose-950 text-rose-50 border-rose-800' : 'bg-ink text-white border-stone-700');
            toast.innerHTML =
                '<i class="fa-solid ' + (isError ? 'fa-circle-exclamation text-rose-300' : 'fa-circle-check text-emerald-400') + ' shrink-0"></i>' +
                '<span></span>';
            toast.querySelector('span').textContent = message;
            container.appendChild(toast);
            setTimeout(() => {
                toast.style.opacity = '0';
                toast.style.transition = 'opacity 0.25s ease';
                setTimeout(() => toast.remove(), 260);
            }, 3000);
        }

        function copyTextValue(text, label) {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(() => {
                    showAdminToast('Đã sao chép ' + (label || text));
                });
            } else {
                const ta = document.createElement('textarea');
                ta.value = text;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                ta.remove();
                showAdminToast('Đã sao chép ' + (label || text));
            }
        }
    </script>
</body>
</html>
