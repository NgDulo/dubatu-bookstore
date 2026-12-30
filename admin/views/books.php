<?php
// =============================================================================
// File: admin/views/books.php
// Vai trò: Giao diện Tab 3 — CRUD Kho sách (tìm kiếm, lọc danh mục 2 cấp, phân trang,
//          Modal thêm/sửa, xóa có kiểm tra ràng buộc order_items).
// Ánh xạ báo cáo: FR-09.
// =============================================================================
?>
<section class="space-y-5">
    <div class="bg-white border border-sand rounded-2xl p-5 sm:p-6 space-y-4 shadow-xs">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
            <div>
                <h2 class="font-serif-editorial text-lg font-bold text-ink">Kho sách &amp; sản phẩm (<?= number_format($bookTotalRows) ?>)</h2>
                <p class="text-xs text-stone-500">Thêm sách mới, cập nhật giá bán, tồn kho hoặc chỉnh sửa thông tin ấn bản.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <form method="GET" class="flex flex-wrap items-center gap-2">
                    <input type="hidden" name="tab" value="books">
                    <input type="text" name="bq" value="<?= htmlspecialchars($bookSearch) ?>" placeholder="Tìm tên, tác giả, ISBN..."
                           class="bg-paper border border-[#D4CBB9] rounded-lg px-3 py-1.5 text-ink focus:outline-none focus:border-forest w-48">
                    <select name="bcat" class="bg-paper border border-[#D4CBB9] rounded-lg px-2.5 py-1.5 text-ink">
                        <option value="0">Tất cả danh mục</option>
                        <?php foreach ($catTree as $p): ?>
                            <option value="<?= (int)$p['category_id'] ?>" <?= $bookCatId === (int)$p['category_id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
                            <?php foreach ($p['children'] as $ch): ?>
                                <option value="<?= (int)$ch['category_id'] ?>" <?= $bookCatId === (int)$ch['category_id'] ? 'selected' : '' ?>>— <?= htmlspecialchars($ch['name']) ?></option>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="bg-paper border border-[#D4CBB9] hover:border-forest px-3 py-1.5 rounded-lg font-semibold text-ink">Lọc</button>
                </form>
                <button type="button" onclick="openBookModal(null)"
                        class="bg-forest hover:bg-forest-hover text-white font-semibold px-4 py-1.5 rounded-lg inline-flex items-center gap-1.5 transition">
                    <i class="fa-solid fa-plus"></i> Thêm sách mới
                </button>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left border-collapse">
                <thead class="bg-linen/80 text-stone-600 border-y border-sand">
                    <tr>
                        <th class="py-3 px-3 font-semibold">Sản phẩm</th>
                        <th class="py-3 px-3 font-semibold">Danh mục / ISBN</th>
                        <th class="py-3 px-3 font-semibold text-right">Giá bìa / Giá bán</th>
                        <th class="py-3 px-3 font-semibold text-center">Tồn / Đã bán</th>
                        <th class="py-3 px-3 font-semibold text-right">Thao tác</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-sand/80">
                    <?php if (empty($adminBooks)): ?>
                        <tr><td colspan="5" class="py-10 text-center text-stone-500">Không tìm thấy sản phẩm nào.</td></tr>
                    <?php else: foreach ($adminBooks as $ab): ?>
                        <tr class="hover:bg-paper/70">
                            <td class="py-3 px-3">
                                <div class="flex items-center gap-3 min-w-[240px]">
                                    <div class="w-9 shrink-0 book-cover-frame bg-stone-200">
                                        <img src="<?= htmlspecialchars($ab['image_url']) ?>" alt="" class="w-full h-full object-cover">
                                    </div>
                                    <div class="min-w-0">
                                        <a href="book-detail.php?id=<?= (int)$ab['book_id'] ?>" target="_blank" rel="noopener"
                                           class="font-semibold text-ink hover:text-forest line-clamp-1">
                                            <?= htmlspecialchars($ab['title']) ?>
                                        </a>
                                        <div class="text-[11px] text-stone-500 truncate"><?= htmlspecialchars($ab['author']) ?> · <?= htmlspecialchars($ab['publisher']) ?></div>
                                    </div>
                                </div>
                            </td>
                            <td class="py-3 px-3 whitespace-nowrap">
                                <div class="text-ink font-medium"><?= htmlspecialchars($ab['category_name']) ?></div>
                                <div class="font-mono-code text-[11px] text-stone-500"><?= htmlspecialchars($ab['isbn']) ?></div>
                            </td>
                            <td class="py-3 px-3 text-right whitespace-nowrap">
                                <div class="font-bold text-terracotta"><?= formatVND($ab['discount_price']) ?></div>
                                <div class="text-[11px] text-stone-400 line-through"><?= formatVND($ab['price']) ?></div>
                            </td>
                            <td class="py-3 px-3 text-center whitespace-nowrap">
                                <span class="px-2 py-0.5 rounded font-semibold <?= (int)$ab['stock'] <= 10 ? 'bg-amber-50 text-amber-800 border border-amber-200' : 'bg-forest-soft text-forest' ?>">
                                    <?= (int)$ab['stock'] ?>
                                </span>
                                <span class="text-stone-400 mx-1">/</span>
                                <span class="text-stone-600"><?= number_format((int)$ab['sold_count']) ?></span>
                            </td>
                            <td class="py-3 px-3 text-right whitespace-nowrap">
                                <div class="inline-flex items-center gap-1.5">
                                    <button type="button"
                                            onclick='openBookModal(<?= json_encode($ab, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'
                                            class="px-2.5 py-1 rounded border border-sand hover:border-forest text-stone-700 hover:text-forest font-medium transition">
                                        Sửa
                                    </button>
                                    <form method="POST" class="inline" onsubmit="return confirm('Xác nhận xóa sách #<?= (int)$ab['book_id'] ?>?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="form_type" value="delete_book">
                                        <input type="hidden" name="book_id" value="<?= (int)$ab['book_id'] ?>">
                                        <button type="submit" class="px-2.5 py-1 rounded border border-rose-200 text-rose-700 hover:bg-rose-50 font-medium transition">
                                            Xóa
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($bookTotalPages > 1): ?>
            <div class="flex items-center justify-center gap-1.5 pt-2 flex-wrap text-xs">
                <?php for ($i = 1; $i <= $bookTotalPages; $i++): ?>
                    <a href="admin.php?tab=books&bq=<?= urlencode($bookSearch) ?>&bcat=<?= $bookCatId ?>&bpage=<?= $i ?>"
                       class="min-w-[32px] text-center px-2.5 py-1.5 rounded-lg border font-semibold <?= $i === $bookPage ? 'bg-forest text-white border-forest' : 'bg-white text-stone-700 border-sand hover:border-forest' ?>">
                        <?= $i ?>
                    </a>
                <?php endfor; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- Modal Thêm / Sửa sách -->
<div id="bookFormModal" onclick="if(event.target===this) closeBookModal()"
     class="hidden fixed inset-0 z-50 bg-ink/60 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white border border-sand rounded-2xl max-w-2xl w-full p-6 space-y-4 shadow-2xl my-auto">
        <div class="flex items-center justify-between pb-3 border-b border-sand">
            <h3 id="bookModalTitle" class="font-serif-editorial text-lg font-bold text-ink">Thêm sản phẩm mới</h3>
            <button type="button" onclick="closeBookModal()" class="w-8 h-8 rounded-lg hover:bg-linen text-stone-500 flex items-center justify-center">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <form method="POST" id="bookCrudForm" class="space-y-3 text-xs">
            <?= csrfField() ?>
            <input type="hidden" name="form_type" id="bfFormType" value="add_book">
            <input type="hidden" name="book_id" id="bfBookId" value="0">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Danh mục *</label>
                    <select name="category_id" id="bfCategoryId" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                        <?php foreach ($catTree as $p): ?>
                            <?php if (!empty($p['children'])): ?>
                                <optgroup label="<?= htmlspecialchars($p['name']) ?>">
                                    <?php foreach ($p['children'] as $ch): ?>
                                        <option value="<?= (int)$ch['category_id'] ?>"><?= htmlspecialchars($ch['name']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php else: ?>
                                <option value="<?= (int)$p['category_id'] ?>"><?= htmlspecialchars($p['name']) ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Mã ISBN / SKU *</label>
                    <input type="text" name="isbn" id="bfIsbn" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink font-mono-code">
                </div>
            </div>

            <div>
                <label class="block text-stone-700 font-semibold mb-1">Tên sách / sản phẩm *</label>
                <input type="text" name="title" id="bfTitle" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Tác giả / Thương hiệu *</label>
                    <input type="text" name="author" id="bfAuthor" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Nhà xuất bản *</label>
                    <input type="text" name="publisher" id="bfPublisher" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Năm xuất bản</label>
                    <input type="number" name="publish_year" id="bfYear" value="2026" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-5 gap-3">
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Giá bìa *</label>
                    <input type="number" name="price" id="bfPrice" required min="0" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Giá bán *</label>
                    <input type="number" name="discount_price" id="bfDiscountPrice" required min="0" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Tồn kho *</label>
                    <input type="number" name="stock" id="bfStock" required min="0" value="50" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Hình thức</label>
                    <input type="text" name="cover_type" id="bfCoverType" value="Bìa Mềm" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Số trang</label>
                    <input type="number" name="page_count" id="bfPageCount" value="300" min="1" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
            </div>

            <div>
                <label class="block text-stone-700 font-semibold mb-1">Đường dẫn ảnh bìa</label>
                <input type="text" name="image_url" id="bfImageUrl" placeholder="https://... (bỏ trống sẽ dùng ảnh mặc định)" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
            </div>

            <div>
                <label class="block text-stone-700 font-semibold mb-1">Mô tả / Tóm tắt nội dung *</label>
                <textarea name="description" id="bfDescription" rows="4" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink"></textarea>
            </div>

            <div class="pt-2 flex justify-end gap-2">
                <button type="button" onclick="closeBookModal()" class="px-4 py-2 rounded-lg border border-sand text-stone-600 font-semibold">Hủy</button>
                <button type="submit" id="bfSubmitBtn" class="px-5 py-2 rounded-lg bg-forest hover:bg-forest-hover text-white font-semibold">Lưu sản phẩm</button>
            </div>
        </form>
    </div>
</div>

<script>
    function openBookModal(book) {
        const modal = document.getElementById('bookFormModal');
        if (book) {
            document.getElementById('bookModalTitle').textContent = 'Chỉnh sửa sách #' + book.book_id;
            document.getElementById('bfFormType').value = 'edit_book';
            document.getElementById('bfBookId').value = book.book_id;
            document.getElementById('bfCategoryId').value = book.category_id;
            document.getElementById('bfIsbn').value = book.isbn || '';
            document.getElementById('bfTitle').value = book.title || '';
            document.getElementById('bfAuthor').value = book.author || '';
            document.getElementById('bfPublisher').value = book.publisher || '';
            document.getElementById('bfYear').value = book.publish_year || 2026;
            document.getElementById('bfPrice').value = book.price || 0;
            document.getElementById('bfDiscountPrice').value = book.discount_price || 0;
            document.getElementById('bfStock').value = book.stock || 0;
            document.getElementById('bfCoverType').value = book.cover_type || 'Bìa Mềm';
            document.getElementById('bfPageCount').value = book.page_count || 300;
            document.getElementById('bfImageUrl').value = book.image_url || '';
            document.getElementById('bfDescription').value = book.description || '';
            document.getElementById('bfSubmitBtn').textContent = 'Cập nhật thay đổi';
        } else {
            document.getElementById('bookModalTitle').textContent = 'Thêm sản phẩm mới';
            document.getElementById('bookCrudForm').reset();
            document.getElementById('bfFormType').value = 'add_book';
            document.getElementById('bfBookId').value = '0';
            document.getElementById('bfSubmitBtn').textContent = 'Thêm vào kho sách';
        }
        modal.classList.remove('hidden');
    }
    function closeBookModal() {
        document.getElementById('bookFormModal').classList.add('hidden');
    }
</script>
