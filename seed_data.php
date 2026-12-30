<?php
// File: seed_data.php — Chỉ cho phép chạy trên localhost hoặc khi bật biến môi trường ALLOW_SEED=1
$remoteIp = $_SERVER['REMOTE_ADDR'] ?? '';
$isLocal = in_array($remoteIp, ['127.0.0.1', '::1', 'localhost'], true) || PHP_SAPI === 'cli';
if (!$isLocal && getenv('ALLOW_SEED') !== '1') {
    http_response_code(403);
    die('403 Forbidden — Không cho phép chạy seed_data.php trên môi trường production.');
}
require_once __DIR__ . '/config/db.php';

try {
    // 1. Tạo bảng users (Admin & Khách hàng)
    $conn->exec("
        CREATE TABLE IF NOT EXISTS users (
            user_id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) UNIQUE NOT NULL,
            full_name VARCHAR(150) NOT NULL,
            email VARCHAR(150) UNIQUE NOT NULL,
            phone VARCHAR(20) DEFAULT '',
            address VARCHAR(300) DEFAULT '',
            password_hash VARCHAR(255) NOT NULL,
            role ENUM('customer', 'admin') DEFAULT 'customer',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 2. Bổ sung cột còn thiếu cho books, promotions, orders
    $alterStatements = [
        "ALTER TABLE books ADD COLUMN IF NOT EXISTS translator VARCHAR(150) DEFAULT NULL",
        "ALTER TABLE books ADD COLUMN IF NOT EXISTS cover_type VARCHAR(50) DEFAULT 'Bìa Mềm'",
        "ALTER TABLE books ADD COLUMN IF NOT EXISTS page_count INT DEFAULT 300",
        "ALTER TABLE books ADD COLUMN IF NOT EXISTS dimensions VARCHAR(50) DEFAULT '14 x 20.5 cm'",
        "ALTER TABLE books ADD COLUMN IF NOT EXISTS weight INT DEFAULT 350",
        "ALTER TABLE promotions ADD COLUMN IF NOT EXISTS first_order_only TINYINT(1) DEFAULT 0",
        "ALTER TABLE orders ADD COLUMN IF NOT EXISTS user_id INT NULL",
        "ALTER TABLE orders ADD COLUMN IF NOT EXISTS paid_amount DECIMAL(18,0) NOT NULL DEFAULT 0",
        "ALTER TABLE orders ADD COLUMN IF NOT EXISTS overpaid_amount DECIMAL(18,0) NOT NULL DEFAULT 0",
        "ALTER TABLE orders ADD COLUMN IF NOT EXISTS refund_status VARCHAR(30) NOT NULL DEFAULT 'NONE'",
        "ALTER TABLE orders ADD COLUMN IF NOT EXISTS refund_note VARCHAR(300) DEFAULT ''"
    ];
    foreach ($alterStatements as $sql) {
        try { $conn->exec($sql); } catch (PDOException $e) {}
    }

    // 3. Làm mới dữ liệu danh mục, sách, khuyến mãi
    $conn->exec("SET FOREIGN_KEY_CHECKS = 0");
    $conn->exec("TRUNCATE TABLE order_items");
    $conn->exec("TRUNCATE TABLE orders");
    $conn->exec("TRUNCATE TABLE books");
    $conn->exec("TRUNCATE TABLE categories");
    $conn->exec("TRUNCATE TABLE promotions");
    $conn->exec("SET FOREIGN_KEY_CHECKS = 1");

    // 4. Nạp tài khoản mẫu nếu chưa có
    $adminPass = password_hash('123456', PASSWORD_DEFAULT);
    $userPass  = password_hash('123456', PASSWORD_DEFAULT);
    $stmtUser  = $conn->prepare("
        INSERT IGNORE INTO users (username, full_name, email, phone, address, password_hash, role)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stmtUser->execute(['admin', 'Quản Trị Viên DUBATU', 'admin@dubatu.vn', '0901234567', 'Trạm Vũ Trụ DUBATU, Hải Phòng', $adminPass, 'admin']);
    $stmtUser->execute(['user1', 'Nguyễn Minh Anh', 'user1@dubatu.vn', '0912345678', '484 Lạch Tray, Ngô Quyền, Hải Phòng', $userPass, 'customer']);

    // 5. Nạp 10 danh mục (4 danh mục chính + 6 danh mục con)
    $categories = [
        [1, null, 'Sách Việt Nam', 'sach-viet-nam', 'fa-book-open'],
        [2, null, 'Foreign Books', 'foreign-books', 'fa-globe'],
        [3, null, 'Văn Phòng Phẩm', 'van-phong-pham', 'fa-pen-ruler'],
        [4, null, 'Manga & Comic', 'manga-comic', 'fa-mask'],
        [5, 1, 'Văn Học Hiện Đại', 'van-hoc-hien-dai', 'fa-feather'],
        [6, 1, 'Kinh Tế - Khởi Nghiệp', 'kinh-te-khoi-nghiep', 'fa-chart-line'],
        [7, 1, 'Tâm Lý - Kỹ Năng Sống', 'tam-ly-ky-nang', 'fa-brain'],
        [8, 1, 'Sách Thiếu Nhi', 'sach-thieu-nhi', 'fa-child-reaching'],
        [9, 2, 'English Bestsellers', 'english-bestsellers', 'fa-language'],
        [10, 3, 'Sổ Tay & Dụng Cụ Học Tập', 'so-tay-but-ky', 'fa-compass-drafting'],
    ];
    $stmtCat = $conn->prepare("INSERT INTO categories (category_id, parent_id, name, slug, icon) VALUES (?, ?, ?, ?, ?)");
    foreach ($categories as $c) {
        $stmtCat->execute($c);
    }

    // 6. Nạp 4 mã khuyến mãi (bao gồm mã cho người mua lần đầu)
    $promos = [
        ['WELCOME20', 'Ưu Đãi Đơn Đầu Tiên Giảm 20%', 'Dành riêng cho khách mua hàng lần đầu tại DUBATU: Giảm 20% (tối đa 50.000đ) cho đơn từ 100.000đ.', 20, 50000, 100000, '2026-12-31', 1, 1],
        ['DUBATU30', 'Giảm 15% Mừng Trạm Vũ Trụ 2026', 'Giảm 15% (tối đa 30.000đ) áp dụng cho đơn từ 150.000đ trở lên.', 15, 30000, 150000, '2026-12-31', 1, 0],
        ['COSMIC50', 'Ưu Đãi Du Hành Giảm 50.000Đ', 'Giảm 20% (tối đa 50.000đ) áp dụng cho đơn hàng từ 250.000đ.', 20, 50000, 250000, '2026-12-31', 1, 0],
        ['NEBULA100', 'Voucher Siêu Tân Tinh Giảm 100K', 'Giảm 25% (tối đa 100.000đ) áp dụng cho đơn hàng sách từ 400.000đ.', 25, 100000, 400000, '2026-12-31', 1, 0],
    ];
    $stmtPromo = $conn->prepare("
        INSERT INTO promotions (promo_code, title, description, discount_percent, max_discount, min_order_value, end_date, is_active, first_order_only)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    foreach ($promos as $p) {
        $stmtPromo->execute($p);
    }

    // Bộ ảnh bìa minh họa theo nhóm
    $images = [
        4 => [
            'https://images.unsplash.com/photo-1578632767115-351597cf2477?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1613376023733-0a73315d9b06?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1607604276583-eef5d076aa5f?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1560972550-aba3456b5564?auto=format&fit=crop&w=600&q=80'
        ],
        5 => [
            'https://images.unsplash.com/photo-1544947950-fa07a98d237f?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1512820790803-83ca734da794?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1476275466078-4007374efbbe?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1519682337058-a94d519337bc?auto=format&fit=crop&w=600&q=80'
        ],
        6 => [
            'https://images.unsplash.com/photo-1554244933-d876deb6b2ff?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1497633762265-9d179a990aa6?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1553729459-efe14ef6055d?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1454165804606-c3d57bc86b40?auto=format&fit=crop&w=600&q=80'
        ],
        7 => [
            'https://images.unsplash.com/photo-1589829085413-56de8ae18c73?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1495446815901-a7297e633e8d?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1506880018603-83d5b814b5a6?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1516979187457-637abb4f9353?auto=format&fit=crop&w=600&q=80'
        ],
        8 => [
            'https://images.unsplash.com/photo-1532012197267-da84d127e765?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1512820790803-83ca734da794?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1456513080510-7bf3a84b82f8?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1524995997946-a1c2e315a42f?auto=format&fit=crop&w=600&q=80'
        ],
        9 => [
            'https://images.unsplash.com/photo-1543002588-bfa74002ed7e?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1513001900722-370f803f498d?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1507842217343-583bb7270b66?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1491841550275-ad7854e35ca6?auto=format&fit=crop&w=600&q=80'
        ],
        10 => [
            'https://images.unsplash.com/photo-1531346878377-a5be20888e57?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1517842645767-c639042777db?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1455390582262-044cdead277a?auto=format&fit=crop&w=600&q=80',
            'https://images.unsplash.com/photo-1583485088034-697b5bc54ccd?auto=format&fit=crop&w=600&q=80'
        ],
    ];

    // 7. Danh sách 20 sản phẩm thực tế cho từng danh mục (7 x 20 = 140 sản phẩm)
    $catalog = [
        // Danh mục 5: Văn Học Hiện Đại (20 cuốn)
        5 => [
            ['Cây Cam Ngọt Của Tôi', 'José Mauro de Vasconcelos', 'NXB Hội Nhà Văn', 108000, 81000, 'Tô Hải Triều', 244, 'Câu chuyện cảm động về cậu bé Zezé 5 tuổi nhạy cảm, thông minh sớm tại một vùng quê nghèo Brazil và tình bạn kỳ diệu với ông Bồ.'],
            ['Nhà Giả Kim (Ấn Bản Kỷ Niệm)', 'Paulo Coelho', 'NXB Hội Nhà Văn', 95000, 72000, 'Lê Chu Cầu', 228, 'Hành trình vượt sa mạc Ai Cập của chàng chăn cừu Santiago nhằm theo đuổi vận mệnh và lắng nghe tiếng gọi trái tim.'],
            ['Rừng Na Uy', 'Haruki Murakami', 'NXB Hội Nhà Văn', 165000, 128000, 'Trịnh Lữ', 552, 'Bức tranh sâu lắng về tuổi trẻ, tình yêu, sự mất mát và nỗi cô đơn của chàng sinh viên Toru Watanabe tại Tokyo thập niên 1960.'],
            ['Hoàng Tử Bé (Bìa Cứng Minh Họa)', 'Antoine de Saint-Exupéry', 'NXB Hội Nhà Văn', 110000, 85000, 'Nguyễn Thành Long', 128, 'Cuốn sách dành cho mọi lứa tuổi chứa đựng triết lý nhân sinh dịu dàng về tình bạn, tình yêu và cách nhìn thế giới bằng trái tim.'],
            ['Mắt Biếc', 'Nguyễn Nhật Ánh', 'NXB Trẻ', 110000, 88000, null, 300, 'Mối tình đơn phương sâu nặng, trong trẻo nhưng đầy day dứt của chàng trai Ngạn dành cho cô bạn thuở nhỏ Hà Lan ở làng Đo Đo.'],
            ['Cho Tôi Xin Một Vé Đi Tuổi Thơ', 'Nguyễn Nhật Ánh', 'NXB Trẻ', 98000, 79000, null, 208, 'Chuyến du hành ngược thời gian đầy ắp tiếng cười hóm hỉnh và sự hồn nhiên, gợi nhớ những ký ức đẹp nhất của tuổi thơ.'],
            ['Giết Con Chim Nhại', 'Harper Lee', 'NXB Văn Học', 155000, 122000, 'Huỳnh Kim Oanh', 416, 'Tác phẩm đoạt giải Pulitzer kể qua ánh mắt trong sáng của bé Scout về lòng dũng cảm, công lý và sự thấu cảm giữa định kiến xã hội.'],
            ['Số Đỏ', 'Vũ Trọng Phụng', 'NXB Văn Học', 89000, 68000, null, 256, 'Tiểu thuyết trào phúng đỉnh cao của văn học hiện thực phê phán Việt Nam qua nhân vật Xuân Tóc Đỏ và bức tranh xã hội Âu hóa nửa mùa.'],
            ['Bố Già (The Godfather)', 'Mario Puzo', 'NXB Văn Học', 180000, 139000, 'Ngọc Thứ Lang', 540, 'Thiên sử thi về gia tộc Corleone với những bài học sắc bén về quyền lực, lòng trung thành, gia đình và nghệ thuật đàm phán.'],
            ['Không Gia Đình', 'Hector Malot', 'NXB Văn Học', 148000, 115000, 'Huỳnh Lý', 590, 'Hành trình phiêu bạt đầy nghị lực của cậu bé Rémi cùng gánh xiếc cụ Vitalis qua khắp nước Pháp để tìm lại mái ấm thực sự.'],
            ['Hai Số Phận', 'Jeffrey Archer', 'NXB Văn Học', 175000, 136000, 'Nguyễn Quỳnh Hương', 630, 'Cuộc đối đầu kéo dài suốt nửa thế kỷ giữa William Kane và Abel Rosnovski — hai con người sinh cùng ngày nhưng có xuất thân trái ngược.'],
            ['Suối Nguồn', 'Ayn Rand', 'NXB Trẻ', 295000, 232000, 'Trần Anh Dũng', 1120, 'Bản tuyên ngôn mạnh mẽ về bản sắc cá nhân và tinh thần sáng tạo không khuất phục của kiến trúc sư tài năng Howard Roark.'],
            ['Trăm Năm Cô Đơn', 'Gabriel García Márquez', 'NXB Văn Học', 195000, 152000, 'Nguyễn Trung Đức', 520, 'Kiệt tác chủ nghĩa hiện thực huyền ảo kể về bảy thế hệ gia đình Buendía tại ngôi làng huyền thoại Macondo.'],
            ['Đồi Gió Hú', 'Emily Brontë', 'NXB Văn Học', 145000, 112000, 'Dương Tường', 432, 'Bản tình ca dữ dội, mãnh liệt và ám ảnh giữa Heathcliff và Catherine trên vùng đồng hoang gió lộng nước Anh.'],
            ['Kiêu Hãnh Và Định Kiến', 'Jane Austen', 'NXB Văn Học', 138000, 108000, 'Thiên Lương', 460, 'Câu chuyện tình yêu duyên dáng, sâu sắc giữa nàng Elizabeth Bennet sắc sảo và quý ông Fitzwilliam Darcy.'],
            ['Phía Sau Nghi Can X', 'Higashino Keigo', 'NXB Hội Nhà Văn', 129000, 99000, 'Trương Thùy Lan', 396, 'Tiểu thuyết trinh thám xuất sắc bậc nhất Nhật Bản với cuộc đấu trí nghẹt thở giữa nhà toán học thiên tài và giáo sư vật lý Yukawa.'],
            ['Bạch Dạ Hành', 'Higashino Keigo', 'NXB Hội Nhà Văn', 198000, 154000, 'Diệp Anh', 632, 'Hành trình 19 năm truy tìm sự thật đằng sau một vụ án bí ẩn gắn chặt số phận của hai con người bước đi dưới mặt trời đêm trắng.'],
            ['Điều Kỳ Diệu Của Tiệm Tạp Hóa Namiya', 'Higashino Keigo', 'NXB Hội Nhà Văn', 135000, 104000, 'Lương Việt Dũng', 360, 'Những lá thư vượt thời gian gửi tới tiệm tạp hóa cũ kỹ mang theo lời khuyên ấm áp làm thay đổi cuộc đời nhiều người.'],
            ['Người Đua Diều', 'Khaled Hosseini', 'NXB Hội Nhà Văn', 142000, 110000, 'Hoàng Cường', 468, 'Câu chuyện xúc động về tình bạn tuổi thơ, sự phản bội và hành trình chuộc lỗi đầy nước mắt giữa bối cảnh Afghanistan biến động.'],
            ['Ngàn Mặt Trời Rực Rỡ', 'Khaled Hosseini', 'NXB Hội Nhà Văn', 149000, 116000, 'Trần Tiễn Cao Đăng', 480, 'Khúc tráng ca về nghị lực phi thường, tình mẫu tử và tình chị em gắn bó giữa hai người phụ nữ Mariam và Laila.'],
        ],

        // Danh mục 6: Kinh Tế - Khởi Nghiệp (20 cuốn)
        6 => [
            ['Tâm Lý Học Về Tiền (The Psychology of Money)', 'Morgan Housel', 'NXB Dân Trí', 189000, 142000, 'Hải Đăng', 384, '19 câu chuyện ngắn giải mã cách con người hành xử với tiền bạc, chứng minh thành công tài chính phụ thuộc vào hành vi hơn là kiến thức toán học.'],
            ['Nghĩ Giàu & Làm Giàu (Think and Grow Rich)', 'Napoleon Hill', 'NXB Trẻ', 135000, 105000, 'Thảo Trần', 396, 'Đúc kết 13 nguyên tắc vàng tạo lập sự thịnh vượng từ quá trình phỏng vấn hơn 500 nhân vật thành công nhất thế kỷ XX.'],
            ['Cha Giàu Cha Nghèo (Tập 1)', 'Robert T. Kiyosaki', 'NXB Trẻ', 155000, 122000, 'Thiên Kim', 336, 'Làm rõ sự khác biệt giữa tài sản và tiêu sản, giúp người đọc thay đổi tư duy về tiền bạc, đầu tư và tự do tài chính.'],
            ['Nhà Đầu Tư Thông Minh', 'Benjamin Graham', 'NXB Thế Giới', 260000, 205000, 'Trịnh Minh Quang', 640, 'Kinh thánh của trường phái đầu tư giá trị được Warren Buffett khuyên đọc, tập trung vào biên độ an toàn và quản trị rủi ro dài hạn.'],
            ['Từ Tốt Đến Vĩ Đại (Good to Great)', 'Jim Collins', 'NXB Trẻ', 179000, 140000, 'Trần Thị Ngân Tuyến', 410, 'Nghiên cứu thực chứng lý giải vì sao một số doanh nghiệp tạo được bước nhảy vọt bền vững trong khi các đối thủ cùng ngành lại giậm chân tại chỗ.'],
            ['Khởi Nghiệp Tinh Gọn (The Lean Startup)', 'Eric Ries', 'NXB Thế Giới', 165000, 129000, 'Ngọc Anh', 372, 'Phương pháp phát triển sản phẩm tối thiểu (MVP), đo lường và học hỏi liên tục giúp giảm thiểu rủi ro khi khởi nghiệp công nghệ.'],
            ['Không Đến Một (Zero to One)', 'Peter Thiel', 'NXB Thế Giới', 139000, 108000, 'Hoàng Minh', 280, 'Góc nhìn đột phá về đổi mới sáng tạo: thay vì cạnh tranh trong thị trường cũ, hãy tạo ra giá trị độc nhất đưa thế giới từ 0 lên 1.'],
            ['Chiến Tranh Tiền Tệ (Tập 1)', 'Song Hongbing', 'NXB Lao Động', 175000, 138000, 'Trần Đình Hiến', 512, 'Khám phá lịch sử hình thành hệ thống ngân hàng trung ương, dòng chảy tài chính toàn cầu và tác động của tiền tệ lên kinh tế thế giới.'],
            ['Quốc Gia Khởi Nghiệp', 'Dan Senor & Saul Singer', 'NXB Thế Giới', 149000, 118000, 'Trí Văn', 392, 'Lý giải bí quyết giúp Israel — quốc gia nhỏ bé khan hiếm tài nguyên — trở thành cường quốc công nghệ và khởi nghiệp hàng đầu thế giới.'],
            ['Thiên Nga Đen (The Black Swan)', 'Nassim Nicholas Taleb', 'NXB Thế Giới', 225000, 178000, 'Nguyễn Quang', 544, 'Phân tích tác động khổng lồ của những biến cố hiếm gặp, khó dự đoán trong tài chính và kinh tế, cùng cách xây dựng tư duy vững vàng.'],
            ['Tư Duy Nhanh Và Chậm', 'Daniel Kahneman', 'NXB Thế Giới', 249000, 196000, 'Hương Lan', 612, 'Tác phẩm kinh điển của chủ nhân giải Nobel Kinh tế giải mã hai hệ thống tư duy chi phối mọi quyết định đầu tư và đời sống.'],
            ['Kinh Tế Học Hài Hước (Freakonomics)', 'Steven D. Levitt', 'NXB Thế Giới', 138000, 109000, 'Lê Minh', 340, 'Dùng dữ liệu kinh tế học để phân tích những hiện tượng bất ngờ và thú vị ẩn sau cuộc sống thường ngày.'],
            ['Chiến Lược Đại Dương Xanh', 'W. Chan Kim & Renée Mauborgne', 'NXB Tổng Hợp TPHCM', 168000, 132000, 'Phương Thúy', 368, 'Hướng dẫn doanh nghiệp thoát khỏi cuộc chiến giá khốc liệt bằng cách kiến tạo khoảng trống thị trường mới chưa có đối thủ.'],
            ['Người Giàu Có Nhất Thành Babylon', 'George S. Clason', 'NXB Tổng Hợp TPHCM', 118000, 92000, 'Nguyễn Văn Phước', 224, 'Những nguyên tắc tiết kiệm, quản lý chi tiêu và đầu tư bất biến được kể qua các câu chuyện ngụ ngôn cổ đại dễ hiểu.'],
            ['Bí Mật Tư Duy Triệu Phú', 'T. Harv Eker', 'NXB Tổng Hợp TPHCM', 128000, 99000, 'Tâm Trí Lực', 272, '17 hồ sơ tư duy tài chính giúp bạn nhận diện và tái lập trình kế hoạch tiền bạc trong tâm thức.'],
            ['Đừng Bao Giờ Đi Ăn Một Mình', 'Keith Ferrazzi', 'NXB Trẻ', 152000, 119000, 'Trần Thị Minh Phương', 428, 'Nghệ thuật xây dựng mạng lưới quan hệ chân thành, đôi bên cùng có lợi để bứt phá trong sự nghiệp và kinh doanh.'],
            ['Nghệ Thuật Bán Hàng Bậc Cao', 'Zig Ziglar', 'NXB Tổng Hợp TPHCM', 165000, 129000, 'Minh Tâm', 404, 'Hệ thống kỹ năng thuyết phục, xử lý từ chối và tạo dựng niềm tin bền vững với khách hàng cho người làm kinh doanh.'],
            ['Tỷ Phú Bán Giày (Delivering Happiness)', 'Tony Hsieh', 'NXB Trẻ', 148000, 115000, 'Minh Thư', 356, 'Câu chuyện xây dựng văn hóa doanh nghiệp lấy hạnh phúc khách hàng làm trung tâm của nhà sáng lập Zappos.'],
            ['Thiết Kế Mô Hình Kinh Doanh', 'Alexander Osterwalder', 'NXB Thế Giới', 265000, 210000, 'Vũ Thanh', 288, 'Cẩm nang trực quan về Business Model Canvas giúp các nhà sáng lập và quản lý hoạch định mô hình kinh doanh chỉ trên một trang giấy.'],
            ['Tiền Làm Chủ Cuộc Chơi', 'Tony Robbins', 'NXB Lao Động', 245000, 192000, 'Quang Huy', 680, '7 bước đơn giản xây dựng lộ trình tự do tài chính tổng hợp từ lời khuyên của 50 chuyên gia tài chính hàng đầu thế giới.'],
        ],

        // Danh mục 7: Tâm Lý - Kỹ Năng Sống (20 cuốn)
        7 => [
            ['Thói Quen Nguyên Tử (Atomic Habits)', 'James Clear', 'NXB Thế Giới', 195000, 146000, 'Trần Thu Hà', 350, 'Hệ thống 4 quy luật khoa học giúp xây dựng thói quen tốt, loại bỏ thói quen xấu và tạo ra tiến bộ vượt bậc nhờ cải thiện 1% mỗi ngày.'],
            ['Hiểu Về Trái Tim', 'Minh Niệm', 'NXB Tổng Hợp TPHCM', 158000, 118000, null, 480, '50 bài viết sâu lắng về các cung bậc cảm xúc khổ đau, giận hờn, buông xả và yêu thương giúp người đọc chữa lành tâm hồn.'],
            ['Đắc Nhân Tâm', 'Dale Carnegie', 'NXB Tổng Hợp TPHCM', 96000, 76000, 'Nguyễn Hiến Lê', 320, 'Cuốn sách kinh điển mọi thời đại về nghệ thuật giao tiếp, lắng nghe và thu phục lòng người trong công việc lẫn cuộc sống.'],
            ['Quẳng Gánh Lo Đi Và Vui Sống', 'Dale Carnegie', 'NXB Tổng Hợp TPHCM', 105000, 82000, 'Nguyễn Văn Phước', 312, 'Những phương pháp thực tế giúp kiểm soát căng thẳng, vượt qua lo âu và tìm lại sự bình an trong tinh thần mỗi ngày.'],
            ['Tuổi Trẻ Đáng Giá Bao Nhiêu?', 'Rosie Nguyễn', 'NXB Hội Nhà Văn', 95000, 75000, null, 285, 'Cuốn cẩm nang truyền cảm hứng cho người trẻ Việt về việc tự học, đọc sách, trải nghiệm và định vị giá trị bản thân.'],
            ['Càng Kỷ Luật Càng Tự Do', 'Ca Tây', 'NXB Thế Giới', 119000, 92000, 'Hải Yến', 276, 'Thông điệp tỉnh táo giúp bạn quản trị thời gian, cảm xúc và tài chính để làm chủ cuộc sống thay vì bị cuốn theo thói quen trì hoãn.'],
            ['Thiên Tài Bên Trái, Kẻ Điên Bên Phải', 'Cao Minh', 'NXB Thế Giới', 179000, 139000, 'Thu Hương', 424, 'Tập hợp các cuộc đối thoại gây suy ngẫm sâu sắc về thế giới quan, thời gian và chiều sâu tâm lý con người.'],
            ['Đọc Vị Bất Kỳ Ai', 'David J. Lieberman', 'NXB Lao Động', 115000, 89000, 'Thiên Minh', 248, 'Các kỹ thuật tâm lý học ứng dụng giúp nhận diện ngôn ngữ cơ thể, cảm xúc thật và tăng hiệu quả giao tiếp.'],
            ['Nghệ Thuật Tinh Tế Của Việc Đếch Quan Tâm', 'Mark Manson', 'NXB Thế Giới', 115000, 88000, 'Nguyễn Thị Phương Lan', 260, 'Cách tiếp cận ngược dòng đầy hóm hỉnh giúp bạn chọn lọc giá trị thật sự quan trọng và bớt mệt mỏi vì những điều vụn vặt.'],
            ['Sức Mạnh Của Hiện Tại', 'Eckhart Tolle', 'NXB Tổng Hợp TPHCM', 138000, 108000, 'Xuân Hương', 312, 'Hướng dẫn thực hành tỉnh thức để thoát khỏi nỗi tiếc nuối quá khứ, lo âu tương lai và sống trọn vẹn trong khoảnh khắc hiện tại.'],
            ['Muôn Kiếp Nhân Sinh (Tập 1)', 'Nguyên Phong', 'NXB Tổng Hợp TPHCM', 168000, 132000, null, 408, 'Những câu chuyện trải nghiệm kỳ lạ về quy luật nhân quả và luân hồi, khơi mở suy ngẫm về cách sống thiện lương và thức tỉnh.'],
            ['Hành Trình Về Phương Đông', 'Baird T. Spalding', 'NXB Hồng Đức', 112000, 86000, 'Nguyên Phong', 280, 'Chuyến khảo cứu đầy cuốn hút của đoàn khoa học Anh tại Ấn Độ khám phá triết lý phương Đông và sức mạnh nội tâm con người.'],
            ['Bước Chậm Lại Giữa Thế Gian Vội Vã', 'Hae Min', 'NXB Thế Giới', 105000, 82000, 'Nguyễn Việt Tú', 256, 'Những lời nhắn nhủ dịu dàng như tách trà ấm giúp người đọc dừng lại nghỉ ngơi, yêu thương bản thân và tìm lại nhịp sống cân bằng.'],
            ['Nóng Giận Là Bản Năng, Tĩnh Lặng Là Bản Lĩnh', 'Tống Mặc', 'NXB Thế Giới', 129000, 99000, 'Thu Trang', 304, 'Rèn luyện trí tuệ cảm xúc (EQ) để giữ sự điềm tĩnh trước áp lực và giải quyết mâu thuẫn một cách khôn ngoan.'],
            ['Đi Tìm Lẽ Sống', 'Viktor E. Frankl', 'NXB Tổng Hợp TPHCM', 118000, 92000, 'Nguyễn Văn Phước', 236, 'Hồi ký đầy sức mạnh tinh thần của bác sĩ tâm thần học sống sót qua trại tập trung, khẳng định con người có thể vượt qua mọi nghịch cảnh khi có mục đích sống.'],
            ['Dám Bị Ghét', 'Kishimi Ichiro & Koga Fumitake', 'NXB Lao Động', 116000, 90000, 'Nguyễn Thanh Vân', 324, 'Cuộc đối thoại hấp dẫn ứng dụng tâm lý học Adler giúp bạn vượt qua mặc cảm, ngừng sống theo kỳ vọng của người khác để thật sự hạnh phúc.'],
            ['Sức Mạnh Tiềm Thức', 'Joseph Murphy', 'NXB Tổng Hợp TPHCM', 138000, 106000, 'Hoàng Anh', 340, 'Khám phá cơ chế vận hành của tiềm thức và cách nuôi dưỡng niềm tin tích cực để đạt được mục tiêu sức khỏe và công việc.'],
            ['Khéo Ăn Nói Sẽ Có Được Thiên Hạ', 'Trác Nhã', 'NXB Văn Học', 125000, 96000, 'Nguyễn Phương', 392, 'Cẩm nang giao tiếp toàn diện qua hàng loạt tình huống ứng xử thực tế trong gia đình, công sở và đàm phán.'],
            ['7 Thói Quen Hiệu Quả', 'Stephen R. Covey', 'NXB Tổng Hợp TPHCM', 198000, 155000, 'Vũ Tiến Phúc', 496, 'Hệ thống nguyên tắc phát triển năng lực cá nhân và lãnh đạo bền vững đã thay đổi hàng triệu người trên toàn thế giới.'],
            ['Làm Chủ Tư Duy, Thay Đổi Vận Mệnh', 'Adam Khoo', 'NXB Phụ Nữ', 145000, 112000, 'Trần Đăng Khoa', 368, 'Phương pháp lập trình ngôn ngữ tư duy (NLP) thực tiễn giúp bạn thiết lập mục tiêu rõ ràng và bứt phá giới hạn bản thân.'],
        ],

        // Danh mục 8: Sách Thiếu Nhi (20 cuốn)
        8 => [
            ['Dế Mèn Phiêu Lưu Ký (Bản Minh Họa Màu)', 'Tô Hoài', 'NXB Kim Đồng', 150000, 115000, null, 180, 'Ấn bản bìa cứng minh họa màu sống động về chuyến phiêu lưu trưởng thành đầy tính nhân văn của chú Dế Mèn.'],
            ['Kính Vạn Hoa (Tập 1)', 'Nguyễn Nhật Ánh', 'NXB Kim Đồng', 95000, 76000, null, 310, 'Thế giới học trò tinh nghịch, đầy ắp tình bạn và những tình huống hài hước xoay quanh bộ ba Quý Ròm, Tiểu Long và Hạnh.'],
            ['Đất Rừng Phương Nam', 'Đoàn Giỏi', 'NXB Kim Đồng', 110000, 86000, null, 296, 'Hành trình lưu lạc của cậu bé An khám phá thiên nhiên trù phú và tình người hào sảng miền Tây Nam Bộ.'],
            ['Totto-chan Bên Cửa Sổ', 'Kuroyanagi Tetsuko', 'NXB Hội Nhà Văn', 118000, 92000, 'Trương Thùy Lan', 368, 'Câu chuyện cảm động về ngôi trường tiểu học Tomoe đặc biệt với những toa tàu cũ, nơi mọi đứa trẻ đều được lắng nghe và tôn trọng.'],
            ['Harry Potter Và Hòn Đá Phù Thủy', 'J.K. Rowling', 'NXB Trẻ', 165000, 132000, 'Lý Lan', 366, 'Khởi đầu chuyến phiêu lưu kỳ ảo tại trường pháp thuật Hogwarts của cậu bé Harry Potter cùng hai người bạn Ron và Hermione.'],
            ['Chuyện Con Mèo Dạy Hải Âu Bay', 'Luis Sepúlveda', 'NXB Hội Nhà Văn', 65000, 52000, 'Phương Huyên', 144, 'Lời hứa danh dự đầy ấm áp của chú mèo mập Zorba khi nhận nuôi và dạy chú chim hải âu non Lucky tập bay.'],
            ['Charlie Và Nhà Máy Sôcôla', 'Roald Dahl', 'NXB Kim Đồng', 88000, 70000, 'Dương Tường', 216, 'Chuyến tham quan kỳ diệu vào nhà máy kẹo bí ẩn nhất thế giới của cậu bé nghèo giàu lòng nhân hậu Charlie Bucket.'],
            ['Pippi Tất Dài', 'Astrid Lindgren', 'NXB Kim Đồng', 85000, 68000, 'Vũ Hương Giang', 192, 'Những trò nghịch ngợm đầy trí tưởng tượng của cô bé mạnh nhất thế giới sống tự lập cùng chú khỉ và con ngựa đốm.'],
            ['Alice Ở Xứ Sở Diệu Kỳ', 'Lewis Carroll', 'NXB Kim Đồng', 92000, 74000, 'Trần Thu Hằng', 184, 'Cuộc lạc bước theo chú Thỏ Trắng vào thế giới phép thuật đầy nhân vật kỳ lạ và câu đố thông minh.'],
            ['Cuộc Phiêu Lưu Của Pinocchio', 'Carlo Collodi', 'NXB Kim Đồng', 96000, 76000, 'Thu Thủy', 240, 'Hành trình học cách sống trung thực, dũng cảm và biết yêu thương để trở thành cậu bé thật sự của chú người gỗ Pinocchio.'],
            ['Truyện Cổ Andersen Tuyển Chọn', 'Hans Christian Andersen', 'NXB Kim Đồng', 125000, 98000, 'Nguyễn Văn Hải', 340, 'Tuyển tập những câu chuyện cổ tích bất hủ như Cô Bé Bán Diêm, Nàng Tiên Cá, Vịt Con Xấu Xí với tranh minh họa tinh tế.'],
            ['Truyện Cổ Grimm Hay Nhất', 'Anh Em Nhà Grimm', 'NXB Kim Đồng', 120000, 95000, 'Lương Văn Hồng', 330, 'Kho tàng truyện cổ tích phương Tây giàu bài học đạo đức về lòng tốt, sự thông minh và tinh thần kiên trì.'],
            ['Thần Thoại Hy Lạp Dành Cho Thiếu Nhi', 'Menelaos Stephanides', 'NXB Kim Đồng', 115000, 90000, 'Hoàng Minh', 260, 'Tái hiện sinh động các vị thần đỉnh Olympus và những chiến công lẫy lừng của Heracles, Perseus bằng văn phong dễ hiểu.'],
            ['Chú Bé Rắc Rối', 'Nguyễn Nhật Ánh', 'NXB Trẻ', 82000, 65000, null, 204, 'Câu chuyện dí dỏm về tình bạn giữa cậu học trò giỏi giang Nghi và anh bạn ham chơi An với nhiều bài học trưởng thành.'],
            ['10 Vạn Câu Hỏi Vì Sao - Vũ Trụ & Trái Đất', 'Nhiều Tác Giả', 'NXB Thanh Niên', 98000, 78000, 'Minh Quân', 220, 'Giải đáp hàng trăm thắc mắc thú vị của trẻ nhỏ về các hành tinh, sao băng, hố đen và hiện tượng tự nhiên kỳ thú.'],
            ['Bách Khoa Tri Thức Vũ Trụ Cho Bé', 'DK Publishing', 'NXB Kim Đồng', 185000, 148000, 'Quốc Bảo', 160, 'Sách ảnh khoa học in màu khổ lớn giúp các bạn nhỏ khám phá Hệ Mặt Trời, tàu vũ trụ và công việc của phi hành gia.'],
            ['Đảo Giấu Vàng', 'Robert Louis Stevenson', 'NXB Văn Học', 105000, 82000, 'Huy Quang', 288, 'Cuộc hải trình nghẹt thở truy tìm kho báu của cậu bé Jim Hawkins cùng bản đồ bí ẩn và nhóm thủy thủ phiêu lưu.'],
            ['Peter Pan - Cậu Bé Không Bao Giờ Lớn', 'J.M. Barrie', 'NXB Kim Đồng', 89000, 71000, 'Thanh Loan', 228, 'Chuyến bay kỳ diệu tới vùng đất Neverland đầy tiên nữ, hải tặc và những giấc mơ tuổi thơ bất tận.'],
            ['Chuyện Con Ốc Sên Muốn Biết Tại Sao Nó Chậm Chạp', 'Luis Sepúlveda', 'NXB Hội Nhà Văn', 62000, 49000, 'Bảo Chân', 124, 'Hành trình dũng cảm đặt câu hỏi và tìm kiếm ý nghĩa của sự chậm rãi của chú ốc sên nhỏ Nổi Loạn.'],
            ['Cánh Đồng Bất Tận Của Trí Tưởng Tượng - Ehon Vũ Trụ', 'Taro Gomi', 'NXB Kim Đồng', 75000, 59000, 'Minh Hạnh', 64, 'Sách tranh Ehon Nhật Bản kích thích tư duy sáng tạo và khả năng quan sát cho thiếu nhi từ 4 đến 10 tuổi.'],
        ],

        // Danh mục 9: English Bestsellers / Foreign Books (20 cuốn)
        9 => [
            ['Ikigai: The Japanese Secret to a Long and Happy Life', 'Héctor García & Francesc Miralles', 'Penguin Books', 320000, 256000, 'English Original', 208, 'An inspiring international bestseller exploring the lifestyle, diet, and purposeful habits of Okinawa centenarians in Japan.'],
            ['Atomic Habits (English Paperback)', 'James Clear', 'Random House UK', 360000, 288000, 'English Original', 320, 'The original English edition presenting proven practical strategies to form good habits, break bad ones, and master tiny behaviors.'],
            ['The Alchemist (25th Anniversary Edition)', 'Paulo Coelho', 'HarperOne', 295000, 236000, 'English Original', 208, 'Paulo Coelho’s enchanting modern classic about following your dreams and discovering your Personal Legend across the desert.'],
            ['Sapiens: A Brief History of Humankind', 'Yuval Noah Harari', 'Vintage UK', 390000, 312000, 'English Original', 512, 'A groundbreaking narrative tracing how Homo sapiens evolved from an insignificant ape to the ruler of planet Earth.'],
            ['Deep Work: Rules for Focused Success', 'Cal Newport', 'Piatkus', 330000, 264000, 'English Original', 304, 'Essential guide to cultivating intense distraction-free concentration to produce elite-level work in a noisy digital economy.'],
            ['The Psychology of Money (English Edition)', 'Morgan Housel', 'Harriman House', 345000, 276000, 'English Original', 256, 'Timeless lessons on wealth, greed, and happiness told through nineteen short stories about how people think about money.'],
            ['Milk and Honey', 'Rupi Kaur', 'Andrews McMeel', 280000, 224000, 'English Original', 208, 'A celebrated collection of poetry and prose about survival, healing, love, loss, and finding sweetness in bitter moments.'],
            ['1984 (Penguin Modern Classics)', 'George Orwell', 'Penguin Books', 250000, 199000, 'English Original', 336, 'Orwell’s visionary dystopian masterpiece examining surveillance, truth, language, and individual freedom.'],
            ['The Great Gatsby', 'F. Scott Fitzgerald', 'Scribner', 235000, 188000, 'English Original', 192, 'The quintessential novel of the Jazz Age portraying ambition, illusion, and the American Dream through Jay Gatsby.'],
            ['To Kill a Mockingbird (English Edition)', 'Harper Lee', 'Arrow Books', 275000, 220000, 'English Original', 320, 'A deeply moving coming-of-age classic about empathy, courage, and racial justice in the American South.'],
            ['The Little Prince (English Hardcover)', 'Antoine de Saint-Exupéry', 'Wordsworth Editions', 210000, 168000, 'English Original', 112, 'The beloved poetic fable accompanied by the author’s original watercolor illustrations.'],
            ['Zero to One (English Edition)', 'Peter Thiel', 'Crown Currency', 340000, 272000, 'English Original', 224, 'Notes on startups and how to build the future by creating truly innovative products rather than copying existing models.'],
            ['Thinking, Fast and Slow (English)', 'Daniel Kahneman', 'Penguin Books', 385000, 308000, 'English Original', 512, 'Nobel laureate Daniel Kahneman’s tour of the human mind explaining the two systems that drive the way we think.'],
            ['The Subtle Art of Not Giving a F*ck', 'Mark Manson', 'Harper', 310000, 248000, 'English Original', 224, 'A refreshing counterintuitive self-help guide focused on embracing limitations and prioritizing what truly matters.'],
            ['Rich Dad Poor Dad (English)', 'Robert T. Kiyosaki', 'Plata Publishing', 290000, 232000, 'English Original', 336, 'Personal finance classic advocating financial literacy, investing in assets, and building passive income streams.'],
            ['Start With Why', 'Simon Sinek', 'Portfolio', 325000, 260000, 'English Original', 256, 'Explains the Golden Circle framework showing how great leaders inspire action by clarifying purpose before process.'],
            ['The 7 Habits of Highly Effective People', 'Stephen R. Covey', 'Simon & Schuster', 355000, 284000, 'English Original', 432, 'Principle-centered approach for solving personal and professional challenges with lasting integrity.'],
            ['Clean Code: A Handbook of Agile Software Craftsmanship', 'Robert C. Martin', 'Prentice Hall', 620000, 495000, 'English Original', 464, 'Must-read software engineering guide packed with case studies and best practices for writing readable, maintainable code.'],
            ['Dune (Sci-Fi Classic Paperback)', 'Frank Herbert', 'Ace Books', 370000, 296000, 'English Original', 688, 'The monumental science-fiction epic set on the desert planet Arrakis exploring ecology, politics, and human destiny.'],
            ['The Hobbit', 'J.R.R. Tolkien', 'HarperCollins UK', 295000, 236000, 'English Original', 384, 'Bilbo Baggins’ unforgettable quest across Middle-earth with Thorin’s company of dwarves to reclaim Erebor.'],
        ],

        // Danh mục 4: Manga & Comic (20 cuốn)
        4 => [
            ['Spy x Family - Tập 12 (Bản Đặc Biệt)', 'Tatsuya Endo', 'NXB Kim Đồng', 50000, 42000, 'Thảo Hiền', 192, 'Tiếp nối những phi vụ hài hước và kịch tính của điệp viên Hoàng Hôn, sát thủ Yor và cô bé ngoại cảm Anya Forger.'],
            ['One Piece - Tập 107', 'Eiichiro Oda', 'NXB Kim Đồng', 30000, 26000, 'Thùy Dung', 208, 'Băng Mũ Rơm đối mặt hàng loạt biến cố chấn động tại đảo tương lai Egghead trên hành trình tiến gần kho báu One Piece.'],
            ['Thám Tử Lừng Danh Conan - Tập 104', 'Gosho Aoyama', 'NXB Kim Đồng', 28000, 24000, 'Hương Giang', 184, 'Những vụ án hóc búa mới cùng manh mối quan trọng liên quan đến Tổ chức Áo Đen tại Tokyo.'],
            ['Doraemon Truyện Ngắn - Tập 1', 'Fujiko F. Fujio', 'NXB Kim Đồng', 25000, 22000, 'Nguyễn Thắng Vu', 192, 'Khởi đầu tình bạn huyền thoại giữa chú mèo máy đến từ tương lai Doraemon và cậu bé hậu đậu Nobita.'],
            ['Thanh Gươm Diệt Quỷ (Kimetsu no Yaiba) - Tập 23', 'Koyoharu Gotouge', 'NXB Kim Đồng', 35000, 30000, 'Minh Nhật', 216, 'Hồi kết giàu cảm xúc cho cuộc chiến sinh tử giữa Sát Quỷ Đoàn và chúa quỷ Muzan.'],
            ['Chú Thuật Hồi Chiến (Jujutsu Kaisen) - Tập 24', 'Gege Akutami', 'NXB Kim Đồng', 35000, 30000, 'Hoàng Nam', 192, 'Những màn đối đầu đỉnh cao giữa các chú thuật sư đặc cấp trong trò chơi Tử Diệt Hồi Du.'],
            ['Dragon Ball (Bản Đọc Ngược) - Tập 1', 'Akira Toriyama', 'NXB Kim Đồng', 32000, 27000, 'Quốc Tuấn', 192, 'Chuyến phiêu lưu tìm kiếm 7 viên Ngọc Rồng đầy tiếng cười của cậu bé có đuôi Son Goku và Bulma.'],
            ['Naruto - Tập 72 (Tập Cuối)', 'Masashi Kishimoto', 'NXB Kim Đồng', 32000, 27000, 'Thiên Ân', 208, 'Trận chiến định mệnh khép lại hành trình trưởng thành của Uzumaki Naruto và giấc mơ trở thành Hokage.'],
            ['Đại Chiến Titan (Attack on Titan) - Tập 34', 'Hajime Isayama', 'NXB Trẻ', 45000, 38000, 'Hải Đăng', 256, 'Cái kết gây chấn động toàn cầu của bộ manga hành động – giả tưởng xoay quanh Eren Yeager và nhân loại sau bức tường.'],
            ['Chainsaw Man - Tập 11', 'Tatsuki Fujimoto', 'NXB Trẻ', 45000, 38000, 'Anh Khoa', 192, 'Khép lại phần 1 bùng nổ với nhịp truyện táo bạo và nét vẽ giàu năng lượng của Tatsuki Fujimoto.'],
            ['Blue Lock - Tập 18', 'Muneyuki Kaneshiro', 'NXB Kim Đồng', 38000, 32000, 'Minh Triết', 192, 'Cuộc cạnh tranh rực lửa trong dự án đào tạo tiền đạo số 1 Nhật Bản với những pha bóng kịch tính nghẹt thở.'],
            ['Oshi no Ko - Tập 10', 'Aka Akasaka & Mengo Yokoyari', 'NXB Trẻ', 48000, 41000, 'Khánh Linh', 200, 'Góc nhìn sâu sắc đằng sau ánh hào quang ngành giải trí Nhật Bản cùng hành trình tìm kiếm sự thật của Aqua và Ruby.'],
            ['Slam Dunk Deluxe - Tập 1', 'Takehiko Inoue', 'NXB Kim Đồng', 65000, 55000, 'Tuấn Kiệt', 240, 'Ấn bản cao cấp của huyền thoại bóng rổ học đường với nhân vật tóc đỏ Hanamichi Sakuragi đầy nhiệt huyết.'],
            ['Death Note (Boxset Tập 1)', 'Tsugumi Ohba & Takeshi Obata', 'NXB Kim Đồng', 42000, 36000, 'Hồng Nhung', 200, 'Màn đấu trí căng thẳng bậc nhất lịch sử manga giữa thiên tài Light Yagami và thám tử bí ẩn L.'],
            ['Fullmetal Alchemist (Bản Đặc Biệt) - Tập 1', 'Hiromu Arakawa', 'NXB Kim Đồng', 75000, 64000, 'Thanh Tùng', 260, 'Hành trình đi tìm Hòn Đá Triết Gia của hai anh em giả kim thuật sư nhà Elric trong ấn bản giấy cao cấp.'],
            ['Haikyuu!! Chàng Khổng Lồ Tí Hon - Tập 45', 'Haruichi Furudate', 'NXB Kim Đồng', 32000, 27000, 'Gia Huy', 224, 'Khúc ca nhiệt huyết về bóng chuyền trung học, tinh thần đồng đội và ý chí vươn tới đỉnh cao của Hinata Shoyo.'],
            ['Frieren - Pháp Sư Tiễn Táng - Tập 10', 'Kanehito Yamada', 'NXB Kim Đồng', 45000, 38000, 'Bảo Ngọc', 192, 'Hành trình trầm lắng, thơ mộng của nữ pháp sư tinh linh Frieren sau khi đánh bại Ma Vương để thấu hiểu trái tim con người.'],
            ['Hunter x Hunter - Tập 37', 'Yoshihiro Togashi', 'NXB Kim Đồng', 35000, 30000, 'Đức Anh', 200, 'Cuộc chiến kế vị đầy mưu lược trên con tàu Cá Voi Đen hướng tới Lục Địa Tối.'],
            ['Your Name (Kimi no Na wa - Manga Tập 1)', 'Makoto Shinkai & Ranmaru Kotone', 'NXB Trẻ', 42000, 36000, 'Yến Nhi', 176, 'Chuyển thể manga giàu cảm xúc từ siêu phẩm anime về cuộc hoán đổi thân xác kỳ diệu giữa Taki và Mitsuha.'],
            ['Thần Đồng Đất Việt - Tập 1 (Ấn Bản Kỷ Niệm)', 'Lê Linh', 'NXB Phan Thị', 30000, 25000, null, 144, 'Bộ truyện tranh thuần Việt gắn liền tuổi thơ với trí thông minh lém lỉnh của Trạng Tí và nhóm bạn làng Phan Thị.'],
        ],

        // Danh mục 10: Văn Phòng Phẩm & Sổ Tay (20 sản phẩm)
        10 => [
            ['Sổ Tay Bìa Da Dot Grid A5 Vũ Trụ DUBATU', 'Campus DUBATU', 'Campus Việt Nam', 125000, 99000, null, 200, 'Sổ tay bìa da PU chống nước họa tiết tinh vân, giấy kem định lượng 100gsm chống thấm nhòe mực, lý tưởng viết Bullet Journal.'],
            ['Sổ Lò Xo Kép B5 200 Trang Chấm Bi', 'Campus Stationery', 'Campus Việt Nam', 68000, 54000, null, 200, 'Thiết kế lò xo kép chắc chắn dễ lật mở 360 độ, giấy trắng tự nhiên chống lóa mắt dành cho học sinh và sinh viên.'],
            ['Bút Máy Ngòi Kim Tinh Hợp Kim Cao Cấp', 'Thiên Long Bizner', 'Thiên Long', 185000, 148000, null, 1, 'Thân bút kim loại sơn tĩnh điện xanh midnight sang trọng, ngòi viết êm mượt ra mực đều, phù hợp ký tên và luyện chữ.'],
            ['Bộ 6 Bút Highlight Màu Pastel Dịu Mắt', 'Deli Stationery', 'Deli Việt Nam', 55000, 44000, null, 6, 'Bảng màu pastel hiện đại không gây chói khi ôn bài, đầu ngòi vát 2 nét tiện gạch chân và đánh dấu tài liệu.'],
            ['Hộp 12 Bút Gel Mực Đen 0.5mm Khô Nhanh', 'Thiên Long FlexOffice', 'Thiên Long', 78000, 62000, null, 12, 'Mực gel công nghệ khô nhanh chống lem tay, đệm cao su chống mỏi ngón tay khi ghi chép liên tục nhiều giờ.'],
            ['Combo 5 Quyển Vở Ô Ly 200 Trang Giấy Nhật', 'Hồng Hà', 'VPP Hồng Hà', 95000, 76000, null, 200, 'Giấy trắng mịn định lượng 70gsm bám mực tốt, bìa thiết kế chủ đề không gian trẻ trung bền đẹp.'],
            ['Sổ Kế Hoạch Weekly Planner 2026 Bìa Cứng', 'Crabit Notebuck', 'Crabit Việt Nam', 145000, 116000, null, 180, 'Bố cục quản lý mục tiêu theo năm, tháng, tuần khoa học giúp tối ưu hiệu suất học tập và làm việc mỗi ngày.'],
            ['Túi Đựng Bút Canvas Chống Nước Đa Ngăn', 'Klong Stationery', 'Klong', 85000, 68000, null, 1, 'Vải canvas dày dặn sức chứa lên tới 40 cây bút cùng máy tính bỏ túi, khóa kéo mượt mà bền bỉ.'],
            ['Bộ Thước Kẻ Hình Học Hợp Kim Nhôm 4 Món', 'Deli Stationery', 'Deli Việt Nam', 62000, 49000, null, 4, 'Gồm thước thẳng 15cm, 2 thước ê-ke và thước đo độ khắc vạch laser sắc nét không phai mờ theo thời gian.'],
            ['Hộp 24 Bút Chì Màu Cổ Điển Hộp Thiếc', 'Faber-Castell', 'Faber-Castell', 195000, 158000, null, 24, 'Ruột chì công nghệ SV chống gãy, màu sắc tươi sáng dễ pha trộn, thích hợp vẽ minh họa và phác thảo nghệ thuật.'],
            ['Bộ Giấy Note Dán Ghi Chú 5 Màu Neon (500 Tờ)', 'Pronoti', '3M / Pronoti', 45000, 36000, null, 500, 'Keo dán chắc chắn có thể bóc dán lại nhiều lần không để lại vết keo trên trang sách và màn hình máy tính.'],
            ['Bìa Còng Nhẫn Nhựa A4 Gáy 5cm', 'Thiên Long FlexOffice', 'Thiên Long', 65000, 52000, null, 1, 'Còng kim loại mạ chống gỉ lưu trữ gọn gàng tới 300 tờ tài liệu, báo cáo đồ án và hồ sơ học tập.'],
            ['Bút Bi Ký Tên Parker IM Đen Cài Bạc', 'Parker', 'Parker Official', 790000, 649000, null, 1, 'Quà tặng doanh nhân và tốt nghiệp đẳng cấp với hộp đựng chính hãng, nét mực trơn mượt chuẩn mực.'],
            ['Bộ 5 Gôm Tẩy Siêu Sạch Ít Bụi', 'Pentel Hi-Polymer', 'Pentel Japan', 50000, 40000, null, 5, 'Tẩy sạch nét chì đậm mà không làm rách hay sờn giấy, vụn tẩy gom thành sợi giúp bàn học luôn gọn gàng.'],
            ['Máy Tính Khoa Học Casio FX-580VN X Chính Hãng', 'Casio', 'Bitex Việt Nam', 820000, 715000, null, 1, '521 tính năng xử lý tốc độ cao, màn hình LCD độ phân giải cao hiển thị tiếng Việt, được phép mang vào phòng thi.'],
            ['Bộ 30 Bookmark Chủ Đề Ngân Hà Dát Nhũ', 'DUBATU Studio', 'DUBATU', 49000, 39000, null, 30, 'Giấy mỹ thuật dày 350gsm in hình tinh vân, hành tinh và câu trích dẫn truyền cảm hứng đọc sách.'],
            ['Giá Đỡ Đọc Sách Gỗ Thông Điều Chỉnh 5 Nấc', 'Mộc Decor', 'Việt Nam', 165000, 132000, null, 1, 'Giúp giữ tư thế ngồi đọc chuẩn chống mỏi cổ, kèm kẹp giữ trang inox chắc chắn cho cả sách dày và iPad.'],
            ['Đèn Kẹp Đọc Sách Ban Đêm LED 3 Chế Độ Sáng', 'Baseus', 'Baseus Việt Nam', 190000, 149000, null, 1, 'Ánh sáng ấm chống cận không nhấp nháy, pin sạc USB-C dùng liên tục 12 giờ, kẹp gọn trực tiếp lên bìa sách.'],
            ['Sổ Sketchbook Vẽ Chì & Màu Nước A4 160gsm', 'Canson', 'Canson France', 115000, 92000, null, 60, 'Giấy vân mịn acid-free không ố vàng, phù hợp ký họa chì, bút kim và màu nước nhẹ.'],
            ['Bút Chì Kim 0.5mm Thân Kim Loại Kèm Ngòi 2B', 'Pentel GraphGear', 'Pentel Japan', 135000, 108000, null, 1, 'Cân bằng trọng tâm tối ưu cho vẽ kỹ thuật và ghi chú nhanh, kèm sẵn 1 ống ngòi chì 2B chống gãy.'],
        ],
    ];

    $stmtBook = $conn->prepare("
        INSERT INTO books (
            category_id, isbn, title, author, publisher, publish_year,
            price, discount_price, stock, sold_count, image_url,
            translator, cover_type, page_count, dimensions, weight, description
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $totalInserted = 0;
    $isbnCounter = 1001;

    foreach ($catalog as $catId => $items) {
        $imgPool = $images[$catId];
        foreach ($items as $idx => $item) {
            [$title, $author, $publisher, $price, $discountPrice, $translator, $pages, $shortSummary] = $item;
            $isbn = '9786043' . str_pad((string)$isbnCounter, 6, '0', STR_PAD_LEFT);
            $isbnCounter++;

            $publishYear = 2024 + ($idx % 3);
            $stock       = 35 + (($idx * 13) % 140);
            $soldCount   = 180 + (($idx * 97 + $catId * 53) % 2400);
            $imageUrl    = $imgPool[$idx % count($imgPool)];
            $coverType   = ($catId == 10) ? 'Chính hãng cao cấp' : (($idx % 4 === 0) ? 'Bìa Cứng' : 'Bìa Mềm');
            $dimensions  = ($catId == 4) ? '11.3 x 17.6 cm' : (($catId == 10) ? 'Tiêu chuẩn A5 / Hộp chuẩn' : '14.5 x 20.5 cm');
            $weight      = ($catId == 10) ? 260 : (180 + ($pages % 350));

            // Tạo mô tả & tóm tắt đầy đủ nhiều phần cho từng sản phẩm
            $fullDescription =
                "1. Tóm tắt nội dung chính:\n"
                . $shortSummary . " Đây là một trong những lựa chọn nổi bật nhất thuộc tủ sách của {$publisher}, mang đến trải nghiệm trọn vẹn cả về giá trị nội dung lẫn hình thức trình bày.\n\n"
                . "2. Điểm nổi bật của ấn bản tại DUBATU:\n"
                . "- Bản in chính hãng mới nhất năm {$publishYear} do {$publisher} phát hành, giấy in chống lóa bảo vệ mắt khi đọc lâu.\n"
                . "- Trình bày khoa học, sắc nét, đi kèm mã QR định danh riêng để tra cứu nhanh mã ISBN ({$isbn}) và chia sẻ cho bạn bè.\n"
                . "- Hỗ trợ đổi trả miễn phí trong 7 ngày nếu sản phẩm có lỗi in ấn hoặc hư hại trong quá trình vận chuyển.\n\n"
                . "3. Đối tượng phù hợp:\n"
                . "Phù hợp dành cho độc giả yêu thích tác giả {$author}, học sinh – sinh viên, người đi làm đang tìm kiếm nguồn tri thức giá trị hoặc làm quà tặng ý nghĩa cho người thân và bạn bè.";

            $stmtBook->execute([
                $catId, $isbn, $title, $author, $publisher, $publishYear,
                $price, $discountPrice, $stock, $soldCount, $imageUrl,
                $translator, $coverType, $pages, $dimensions, $weight, $fullDescription
            ]);
            $totalInserted++;
        }
    }

    echo "<!DOCTYPE html><html lang='vi'><head><meta charset='UTF-8'><title>Nạp dữ liệu thành công</title></head>";
    echo "<body style='font-family:Segoe UI,sans-serif;background:#070B14;color:#E2E8F0;padding:40px;line-height:1.8'>";
    echo "<h2 style='color:#00F0FF'>✅ ĐÃ NẠP DỮ LIỆU THÀNH CÔNG!</h2>";
    echo "<ul>";
    echo "<li>Đã nạp <b>{$totalInserted} sản phẩm</b> (đủ 20 sản phẩm cho mỗi danh mục chi tiết, kèm mô tả đầy đủ).</li>";
    echo "<li>Đã thêm mã giảm giá cho người mua lần đầu: <b>WELCOME20</b> (Giảm 20% tối đa 50.000đ).</li>";
    echo "<li>Tài khoản Admin: <b>admin</b> / Mật khẩu: <b>123456</b></li>";
    echo "<li>Tài khoản Người dùng: <b>user1</b> / Mật khẩu: <b>123456</b></li>";
    echo "</ul>";
    echo "<a href='index.php' style='display:inline-block;margin-top:15px;padding:12px 24px;background:#00F0FF;color:#000;font-weight:bold;border-radius:10px;text-decoration:none'>Mở Trang Chủ DUBATU →</a>";
    echo "</body></html>";

} catch (Exception $e) {
    die("Lỗi nạp dữ liệu: " . $e->getMessage());
}
?>