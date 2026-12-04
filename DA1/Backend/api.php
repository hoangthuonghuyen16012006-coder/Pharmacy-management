<?php
/**
 * BACKEND - API quản lý thuốc (PHP 8 + PDO + MySQL)
 *
 * Các endpoint (đều trả JSON):
 *   GET    api.php?action=stats                         Thống kê tổng quan
 *   GET    api.php?action=categories                    Danh sách nhóm thuốc (kèm số thuốc)
 *   POST   api.php?action=categories                    Thêm nhóm
 *   PUT    api.php?action=categories&id=1               Sửa nhóm
 *   DELETE api.php?action=categories&id=1               Xóa nhóm (chỉ khi nhóm không còn thuốc)
 *   GET    api.php?action=medicines&q=&category_id=&status=&sort=&page=&per_page=
 *                                                       Danh sách thuốc: tìm theo tên/mã, lọc nhóm, lọc trạng thái
 *   GET    api.php?action=medicines&id=5                Chi tiết 1 thuốc
 *   POST   api.php?action=medicines                     Thêm thuốc
 *   PUT    api.php?action=medicines&id=5                Sửa thuốc
 *   DELETE api.php?action=medicines&id=5                Xóa thuốc
 *
 *   POST   api.php?action=login                         Đăng nhập {username, password}
 *   POST   api.php?action=logout                        Đăng xuất
 *   GET    api.php?action=me                            Người dùng đang đăng nhập (401 nếu chưa đăng nhập)
 *   POST   api.php?action=change_password               Đổi mật khẩu {current_password, new_password}
 *
 * Mọi chức năng trừ login / logout / me đều yêu cầu đã đăng nhập.
 * Request POST/PUT/DELETE phải có header  X-Requested-With: fetch  (chống CSRF).
 *
 * Lần chạy đầu tiên: tự tạo database, bảng, dữ liệu mẫu và tài khoản admin (xem AUTH bên dưới).
 * Cấp tài khoản: chạy  php api.php  ở dòng lệnh để xem hướng dẫn (mục 9).
 */

declare(strict_types=1);

// ============================================================
// 1. CẤU HÌNH - sửa cho khớp với máy của bạn (XAMPP: root / mật khẩu rỗng)
// ============================================================
const CONFIG = [
    'driver'      => 'mysql',            // 'mysql' (mặc định) hoặc 'sqlite' (chỉ để chạy thử)
    'host'        => '127.0.0.1',
    'port'        => 3306,
    'database'    => 'medicine_db',
    'username'    => 'root',
    'password'    => '',
    'sqlite_path' => __DIR__ . '/medicine.sqlite',
    'expiring_days' => 30,               // còn <= 30 ngày => "sắp hết hạn"
    'debug'       => false,              // true: hiện chi tiết lỗi SQL (chỉ dùng khi phát triển)
];

const UNITS = ['Viên', 'Vỉ', 'Hộp', 'Chai', 'Lọ', 'Tuýp', 'Ống', 'Gói'];

// Đăng nhập
const AUTH = [
    'session_idle_minutes' => 120,       // không thao tác quá 120 phút -> tự đăng xuất
    'max_failed_attempts'  => 5,         // sai mật khẩu 5 lần liên tiếp ...
    'lock_minutes'         => 15,        // ... thì khóa tạm 15 phút
    'min_password_length'  => 6,
    // Tài khoản tạo tự động ở lần chạy đầu (khi chưa có tài khoản nào). ĐỔI MẬT KHẨU NGAY sau khi đăng nhập.
    'default_admin'        => ['username' => 'admin', 'password' => 'Admin@123', 'full_name' => 'Quản trị viên'],
];

date_default_timezone_set('Asia/Ho_Chi_Minh');

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

// ============================================================
// 2. HÀM TIỆN ÍCH
// ============================================================

/** Trả JSON và kết thúc request. */
function respond(mixed $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Lỗi nghiệp vụ: trả message + danh sách lỗi theo từng trường (nếu có). */
function fail(string $message, int $status = 400, array $errors = []): never
{
    respond(['success' => false, 'message' => $message, 'errors' => (object) $errors], $status);
}

/** Đọc dữ liệu gửi lên: ưu tiên JSON, sau đó form-urlencoded. */
function input(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $json = json_decode($raw, true);
    if (is_array($json)) {
        return $json;
    }
    if ($_POST) {
        return $_POST;
    }
    parse_str($raw, $parsed);
    return $parsed;
}

function config(string $key): mixed
{
    $driver = getenv('DB_DRIVER');               // cho phép ghi đè khi chạy thử: DB_DRIVER=sqlite
    if ($key === 'driver' && $driver) {
        return $driver;
    }
    return CONFIG[$key];
}

/** Lấy id hợp lệ từ query string. */
function requireId(): int
{
    $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) {
        fail('Thiếu hoặc sai id.', 400);
    }
    return $id;
}

function isValidDate(string $value): bool
{
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    return $d !== false && $d->format('Y-m-d') === $value;
}

// ============================================================
// 3. KẾT NỐI DATABASE + TỰ TẠO BẢNG
// ============================================================

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,   // prepared statement thật -> chống SQL Injection
    ];

    if (config('driver') === 'sqlite') {
        $pdo = new PDO('sqlite:' . config('sqlite_path'), null, null, $options);
        $pdo->exec('PRAGMA foreign_keys = ON');
    } else {
        $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', config('host'), config('port'));
        $pdo = new PDO($dsn, config('username'), config('password'), $options);
        $dbName = str_replace('`', '', config('database'));
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `$dbName`");
    }

    migrate($pdo);
    return $pdo;
}

function migrate(PDO $pdo): void
{
    if (config('driver') === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(100) NOT NULL UNIQUE,
            description VARCHAR(255) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS medicines (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code VARCHAR(20) NOT NULL UNIQUE,
            name VARCHAR(255) NOT NULL,
            category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE RESTRICT,
            unit VARCHAR(20) NOT NULL,
            active_ingredient VARCHAR(255) NULL,
            manufacturer VARCHAR(150) NULL,
            quantity INTEGER NOT NULL DEFAULT 0 CHECK (quantity >= 0),
            stock INTEGER NOT NULL DEFAULT 0 CHECK (stock >= 0),
            min_stock INTEGER NOT NULL DEFAULT 10 CHECK (min_stock >= 0),
            unit_price DECIMAL(15,2) NOT NULL DEFAULT 0 CHECK (unit_price >= 0),
            expiry_date DATE NOT NULL,
            description TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS categories (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            description VARCHAR(255) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_categories_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS medicines (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(20) NOT NULL,
            name VARCHAR(255) NOT NULL,
            category_id INT UNSIGNED NOT NULL,
            unit VARCHAR(20) NOT NULL,
            active_ingredient VARCHAR(255) NULL,
            manufacturer VARCHAR(150) NULL,
            quantity INT UNSIGNED NOT NULL DEFAULT 0,
            stock INT UNSIGNED NOT NULL DEFAULT 0,
            min_stock INT UNSIGNED NOT NULL DEFAULT 10,
            unit_price DECIMAL(15,2) NOT NULL DEFAULT 0,
            expiry_date DATE NOT NULL,
            description TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_medicines_code (code),
            KEY idx_medicines_name (name),
            KEY idx_medicines_expiry (expiry_date),
            CONSTRAINT fk_medicines_category FOREIGN KEY (category_id)
                REFERENCES categories(id) ON DELETE RESTRICT ON UPDATE CASCADE,
            CONSTRAINT chk_medicines_stock CHECK (stock <= quantity),
            CONSTRAINT chk_medicines_price CHECK (unit_price >= 0)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    // Bảng tài khoản đăng nhập
    if (config('driver') === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username VARCHAR(50) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            full_name VARCHAR(100) NOT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            failed_attempts INTEGER NOT NULL DEFAULT 0,
            locked_until DATETIME NULL,
            last_login_at DATETIME NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            full_name VARCHAR(100) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
            locked_until DATETIME NULL,
            last_login_at DATETIME NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_users_username (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    if ((int) $pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn() === 0) {
        seed($pdo);
    }
    if ((int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
        $admin = AUTH['default_admin'];
        $pdo->prepare('INSERT INTO users (username, password_hash, full_name) VALUES (?, ?, ?)')
            ->execute([$admin['username'], password_hash($admin['password'], PASSWORD_DEFAULT), $admin['full_name']]);
    }
}

/** Dữ liệu mẫu: hạn dùng tính theo ngày hiện tại để luôn có đủ các trạng thái. */
function seed(PDO $pdo): void
{
    $categories = [
        ['Giảm đau, hạ sốt', 'Thuốc giảm đau, hạ sốt, chống viêm không steroid'],
        ['Kháng sinh', 'Thuốc điều trị nhiễm khuẩn'],
        ['Tim mạch, huyết áp', 'Thuốc điều trị tăng huyết áp, tim mạch'],
        ['Tiêu hóa', 'Thuốc dạ dày, tiêu hóa'],
        ['Vitamin, khoáng chất', 'Thực phẩm bổ sung vitamin và khoáng chất'],
        ['Hô hấp', 'Thuốc ho, long đờm, chống dị ứng'],
    ];
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('INSERT INTO categories (name, description) VALUES (?, ?)');
    foreach ($categories as $c) {
        $stmt->execute($c);
    }

    $d = fn(string $modify) => (new DateTime('today'))->modify($modify)->format('Y-m-d');
    // code, name, category, unit, ingredient, manufacturer, quantity, stock, min, price, expiry
    $medicines = [
        ['PARA500', 'Paracetamol 500mg', 1, 'Viên', 'Paracetamol 500mg', 'DHG Pharma', 5000, 3200, 500, 500, $d('+14 months')],
        ['IBU400', 'Ibuprofen 400mg', 1, 'Viên', 'Ibuprofen 400mg', 'Stada', 2000, 150, 300, 1200, $d('+20 days')],
        ['EFF500', 'Efferalgan 500mg', 1, 'Viên', 'Paracetamol 500mg', 'UPSA', 1200, 900, 200, 2800, $d('+8 months')],
        ['AMOX500', 'Amoxicillin 500mg', 2, 'Viên', 'Amoxicillin 500mg', 'Imexpharm', 3000, 2100, 400, 1500, $d('+10 months')],
        ['AUG625', 'Augmentin 625mg', 2, 'Viên', 'Amoxicillin + Acid clavulanic', 'GSK', 800, 40, 100, 14500, $d('+5 months')],
        ['CEF200', 'Cefixime 200mg', 2, 'Viên', 'Cefixime 200mg', 'Pymepharco', 600, 80, 50, 6000, $d('-10 days')],
        ['AML5', 'Amlodipin 5mg', 3, 'Viên', 'Amlodipin 5mg', 'Domesco', 4000, 3500, 500, 700, $d('+2 years')],
        ['LOS50', 'Losartan 50mg', 3, 'Viên', 'Losartan kali 50mg', 'Stada', 1500, 1100, 300, 2200, $d('+25 days')],
        ['OME20', 'Omeprazol 20mg', 4, 'Viên', 'Omeprazol 20mg', 'DHG Pharma', 2500, 1800, 300, 900, $d('+1 year')],
        ['SMEC', 'Smecta 3g', 4, 'Gói', 'Diosmectit 3g', 'Ipsen', 1000, 90, 150, 4000, $d('+7 months')],
        ['VITC500', 'Vitamin C 500mg', 5, 'Viên', 'Acid ascorbic 500mg', 'Mekophar', 3000, 2600, 300, 300, $d('+18 months')],
        ['SIRO-HO', 'Siro ho Prospan 100ml', 6, 'Chai', 'Cao lá thường xuân', 'Engelhard', 300, 120, 50, 85000, $d('-2 months')],
    ];
    $stmt = $pdo->prepare('INSERT INTO medicines
        (code, name, category_id, unit, active_ingredient, manufacturer, quantity, stock, min_stock, unit_price, expiry_date)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($medicines as $m) {
        $stmt->execute($m);
    }
    $pdo->commit();
}

// ============================================================
// 4. LOGIC TRẠNG THÁI (tính khi đọc, không lưu cột trạng thái)
// ============================================================

function today(): string
{
    return (new DateTime('today'))->format('Y-m-d');
}

function expiringLimit(): string
{
    return (new DateTime('today'))->modify('+' . config('expiring_days') . ' days')->format('Y-m-d');
}

/** Bổ sung các trường tính toán cho 1 dòng thuốc trả về frontend. */
function presentMedicine(array $m): array
{
    $today = new DateTime('today');
    $expiry = new DateTime($m['expiry_date']);
    $days = (int) $today->diff($expiry)->format('%r%a');

    $m['id']          = (int) $m['id'];
    $m['category_id'] = (int) $m['category_id'];
    $m['quantity']    = (int) $m['quantity'];
    $m['stock']       = (int) $m['stock'];
    $m['min_stock']   = (int) $m['min_stock'];
    $m['unit_price']  = (float) $m['unit_price'];
    $m['stock_value'] = $m['stock'] * $m['unit_price'];
    $m['days_to_expiry'] = $days;
    $m['expiry_status'] = match (true) {
        $days < 0 => 'expired',
        $days <= config('expiring_days') => 'expiring',
        default => 'valid',
    };
    $m['low_stock'] = $m['stock'] < $m['min_stock'];
    return $m;
}

// ============================================================
// 5. VALIDATION
// ============================================================

function validateMedicine(array $in, ?int $ignoreId = null): array
{
    $errors = [];
    $data = [
        'code'              => strtoupper(trim((string) ($in['code'] ?? ''))),
        'name'              => trim((string) ($in['name'] ?? '')),
        'category_id'       => $in['category_id'] ?? null,
        'unit'              => trim((string) ($in['unit'] ?? '')),
        'active_ingredient' => trim((string) ($in['active_ingredient'] ?? '')),
        'manufacturer'      => trim((string) ($in['manufacturer'] ?? '')),
        'quantity'          => $in['quantity'] ?? null,
        'stock'             => $in['stock'] ?? null,
        'min_stock'         => $in['min_stock'] ?? 10,
        'unit_price'        => $in['unit_price'] ?? null,
        'expiry_date'       => trim((string) ($in['expiry_date'] ?? '')),
        'description'       => trim((string) ($in['description'] ?? '')),
    ];

    if ($data['code'] === '') {
        $errors['code'] = 'Vui lòng nhập mã thuốc.';
    } elseif (!preg_match('/^[A-Z0-9_-]{2,20}$/', $data['code'])) {
        $errors['code'] = 'Mã thuốc 2–20 ký tự, chỉ gồm chữ, số, dấu - hoặc _.';
    } else {
        $sql = 'SELECT id FROM medicines WHERE code = ?' . ($ignoreId ? ' AND id <> ?' : '');
        $stmt = db()->prepare($sql);
        $stmt->execute($ignoreId ? [$data['code'], $ignoreId] : [$data['code']]);
        if ($stmt->fetch()) {
            $errors['code'] = 'Mã thuốc đã tồn tại.';
        }
    }

    if ($data['name'] === '') {
        $errors['name'] = 'Vui lòng nhập tên thuốc.';
    } elseif (mb_strlen($data['name']) > 255) {
        $errors['name'] = 'Tên thuốc tối đa 255 ký tự.';
    }

    $categoryId = filter_var($data['category_id'], FILTER_VALIDATE_INT);
    if (!$categoryId) {
        $errors['category_id'] = 'Vui lòng chọn nhóm thuốc.';
    } else {
        $stmt = db()->prepare('SELECT id FROM categories WHERE id = ?');
        $stmt->execute([$categoryId]);
        if (!$stmt->fetch()) {
            $errors['category_id'] = 'Nhóm thuốc không tồn tại.';
        }
        $data['category_id'] = $categoryId;
    }

    if (!in_array($data['unit'], UNITS, true)) {
        $errors['unit'] = 'Đơn vị tính không hợp lệ.';
    }

    foreach (['quantity' => 'Số lượng', 'stock' => 'Tồn kho', 'min_stock' => 'Tồn tối thiểu'] as $field => $label) {
        $value = filter_var($data[$field], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000000]]);
        if ($value === false) {
            $errors[$field] = "$label phải là số nguyên ≥ 0.";
        } else {
            $data[$field] = $value;
        }
    }
    if (!isset($errors['quantity']) && !isset($errors['stock']) && $data['stock'] > $data['quantity']) {
        $errors['stock'] = 'Tồn kho không được lớn hơn số lượng đã nhập.';
    }

    $price = filter_var($data['unit_price'], FILTER_VALIDATE_FLOAT);
    if ($price === false || $price < 0 || $price > 1e12) {
        $errors['unit_price'] = 'Đơn giá phải là số ≥ 0.';
    } else {
        $data['unit_price'] = round($price, 2);
    }

    if (!isValidDate($data['expiry_date'])) {
        $errors['expiry_date'] = 'Hạn sử dụng không hợp lệ (yyyy-mm-dd).';
    }

    foreach (['active_ingredient' => 255, 'manufacturer' => 150, 'description' => 2000] as $field => $max) {
        if (mb_strlen($data[$field]) > $max) {
            $errors[$field] = "Tối đa $max ký tự.";
        }
        $data[$field] = $data[$field] === '' ? null : $data[$field];
    }

    if ($errors) {
        fail('Dữ liệu chưa hợp lệ, vui lòng kiểm tra lại.', 422, $errors);
    }
    return $data;
}

function validateCategory(array $in, ?int $ignoreId = null): array
{
    $name = trim((string) ($in['name'] ?? ''));
    $description = trim((string) ($in['description'] ?? ''));
    $errors = [];
    if ($name === '') {
        $errors['name'] = 'Vui lòng nhập tên nhóm.';
    } elseif (mb_strlen($name) > 100) {
        $errors['name'] = 'Tên nhóm tối đa 100 ký tự.';
    } else {
        $sql = 'SELECT id FROM categories WHERE name = ?' . ($ignoreId ? ' AND id <> ?' : '');
        $stmt = db()->prepare($sql);
        $stmt->execute($ignoreId ? [$name, $ignoreId] : [$name]);
        if ($stmt->fetch()) {
            $errors['name'] = 'Tên nhóm đã tồn tại.';
        }
    }
    if (mb_strlen($description) > 255) {
        $errors['description'] = 'Mô tả tối đa 255 ký tự.';
    }
    if ($errors) {
        fail('Dữ liệu chưa hợp lệ.', 422, $errors);
    }
    return ['name' => $name, 'description' => $description === '' ? null : $description];
}

// ============================================================
// 6. XỬ LÝ: NHÓM THUỐC
// ============================================================

function listCategories(): never
{
    $rows = db()->query('SELECT c.id, c.name, c.description, COUNT(m.id) AS medicine_count
        FROM categories c LEFT JOIN medicines m ON m.category_id = c.id
        GROUP BY c.id, c.name, c.description ORDER BY c.name')->fetchAll();
    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
        $r['medicine_count'] = (int) $r['medicine_count'];
    }
    respond(['success' => true, 'data' => $rows]);
}

function createCategory(): never
{
    $data = validateCategory(input());
    $stmt = db()->prepare('INSERT INTO categories (name, description) VALUES (?, ?)');
    $stmt->execute([$data['name'], $data['description']]);
    respond(['success' => true, 'message' => 'Đã thêm nhóm thuốc.', 'id' => (int) db()->lastInsertId()], 201);
}

function updateCategory(int $id): never
{
    findOrFail('categories', $id, 'Không tìm thấy nhóm thuốc.');
    $data = validateCategory(input(), $id);
    db()->prepare('UPDATE categories SET name = ?, description = ? WHERE id = ?')
        ->execute([$data['name'], $data['description'], $id]);
    respond(['success' => true, 'message' => 'Đã cập nhật nhóm thuốc.']);
}

function deleteCategory(int $id): never
{
    findOrFail('categories', $id, 'Không tìm thấy nhóm thuốc.');
    $stmt = db()->prepare('SELECT COUNT(*) FROM medicines WHERE category_id = ?');
    $stmt->execute([$id]);
    $count = (int) $stmt->fetchColumn();
    if ($count > 0) {
        fail("Không thể xóa: nhóm đang có $count thuốc. Hãy chuyển các thuốc sang nhóm khác trước.", 409);
    }
    db()->prepare('DELETE FROM categories WHERE id = ?')->execute([$id]);
    respond(['success' => true, 'message' => 'Đã xóa nhóm thuốc.']);
}

// ============================================================
// 7. XỬ LÝ: THUỐC
// ============================================================

function findOrFail(string $table, int $id, string $message): array
{
    $table = $table === 'categories' ? 'categories' : 'medicines';   // whitelist tên bảng
    $stmt = db()->prepare("SELECT * FROM $table WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        fail($message, 404);
    }
    return $row;
}

function showMedicine(int $id): never
{
    $stmt = db()->prepare('SELECT m.*, c.name AS category_name
        FROM medicines m JOIN categories c ON c.id = m.category_id WHERE m.id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        fail('Không tìm thấy thuốc.', 404);
    }
    respond(['success' => true, 'data' => presentMedicine($row)]);
}

function listMedicines(): never
{
    $where = [];
    $params = [];

    // Tìm kiếm theo tên hoặc mã thuốc
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
        $where[] = "(m.name LIKE ? ESCAPE '\\' OR m.code LIKE ? ESCAPE '\\')";
        array_push($params, $like, $like);
    }

    // Lọc theo nhóm
    $categoryId = filter_var($_GET['category_id'] ?? '', FILTER_VALIDATE_INT);
    if ($categoryId) {
        $where[] = 'm.category_id = ?';
        $params[] = $categoryId;
    }

    // Lọc theo trạng thái
    switch ($_GET['status'] ?? '') {
        case 'expired':
            $where[] = 'm.expiry_date < ?';
            $params[] = today();
            break;
        case 'expiring':
            $where[] = 'm.expiry_date >= ? AND m.expiry_date <= ?';
            array_push($params, today(), expiringLimit());
            break;
        case 'valid':
            $where[] = 'm.expiry_date > ?';
            $params[] = expiringLimit();
            break;
        case 'low_stock':
            $where[] = 'm.stock < m.min_stock';
            break;
    }

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    // Sắp xếp: chỉ nhận giá trị trong whitelist
    $sorts = [
        'name'        => 'm.name ASC',
        'code'        => 'm.code ASC',
        'expiry'      => 'm.expiry_date ASC',
        'stock'       => 'm.stock ASC',
        'price_desc'  => 'm.unit_price DESC',
        'newest'      => 'm.id DESC',
    ];
    $orderSql = $sorts[$_GET['sort'] ?? ''] ?? $sorts['name'];

    // Phân trang
    $perPage = filter_var($_GET['per_page'] ?? 10, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]) ?: 10;
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;

    $countStmt = db()->prepare("SELECT COUNT(*) FROM medicines m $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $totalPages);

    $sql = "SELECT m.*, c.name AS category_name
            FROM medicines m JOIN categories c ON c.id = m.category_id
            $whereSql ORDER BY $orderSql, m.id ASC LIMIT ? OFFSET ?";
    $stmt = db()->prepare($sql);
    $i = 1;
    foreach ($params as $p) {
        $stmt->bindValue($i++, $p, is_int($p) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue($i++, $perPage, PDO::PARAM_INT);
    $stmt->bindValue($i, ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();

    respond([
        'success'    => true,
        'data'       => array_map('presentMedicine', $stmt->fetchAll()),
        'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages],
    ]);
}

function createMedicine(): never
{
    $data = validateMedicine(input());
    $stmt = db()->prepare('INSERT INTO medicines
        (code, name, category_id, unit, active_ingredient, manufacturer, quantity, stock, min_stock, unit_price, expiry_date, description)
        VALUES (:code, :name, :category_id, :unit, :active_ingredient, :manufacturer, :quantity, :stock, :min_stock, :unit_price, :expiry_date, :description)');
    $stmt->execute($data);
    respond(['success' => true, 'message' => "Đã thêm thuốc {$data['code']}.", 'id' => (int) db()->lastInsertId()], 201);
}

function updateMedicine(int $id): never
{
    findOrFail('medicines', $id, 'Không tìm thấy thuốc.');
    $data = validateMedicine(input(), $id);
    $data['id'] = $id;
    $stmt = db()->prepare('UPDATE medicines SET
        code = :code, name = :name, category_id = :category_id, unit = :unit,
        active_ingredient = :active_ingredient, manufacturer = :manufacturer,
        quantity = :quantity, stock = :stock, min_stock = :min_stock, unit_price = :unit_price,
        expiry_date = :expiry_date, description = :description, updated_at = CURRENT_TIMESTAMP
        WHERE id = :id');
    $stmt->execute($data);
    respond(['success' => true, 'message' => "Đã cập nhật thuốc {$data['code']}."]);
}

function deleteMedicine(int $id): never
{
    $m = findOrFail('medicines', $id, 'Không tìm thấy thuốc.');
    db()->prepare('DELETE FROM medicines WHERE id = ?')->execute([$id]);
    respond(['success' => true, 'message' => "Đã xóa thuốc {$m['code']}."]);
}

function stats(): never
{
    $pdo = db();
    $row = $pdo->query('SELECT COUNT(*) AS total_medicines,
            COALESCE(SUM(stock), 0) AS total_stock,
            COALESCE(SUM(stock * unit_price), 0) AS stock_value,
            COALESCE(SUM(CASE WHEN stock < min_stock THEN 1 ELSE 0 END), 0) AS low_stock
        FROM medicines')->fetch();

    $stmt = $pdo->prepare('SELECT
            COALESCE(SUM(CASE WHEN expiry_date < ? THEN 1 ELSE 0 END), 0) AS expired,
            COALESCE(SUM(CASE WHEN expiry_date >= ? AND expiry_date <= ? THEN 1 ELSE 0 END), 0) AS expiring
        FROM medicines');
    $stmt->execute([today(), today(), expiringLimit()]);
    $exp = $stmt->fetch();

    respond(['success' => true, 'data' => [
        'total_medicines' => (int) $row['total_medicines'],
        'total_stock'     => (int) $row['total_stock'],
        'stock_value'     => (float) $row['stock_value'],
        'low_stock'       => (int) $row['low_stock'],
        'expiring'        => (int) $exp['expiring'],
        'expired'         => (int) $exp['expired'],
        'expiring_days'   => config('expiring_days'),
        'units'           => UNITS,
    ]]);
}

// ============================================================
// 8. ĐĂNG NHẬP / ĐĂNG XUẤT (session PHP)
// ============================================================

function now(): string
{
    return date('Y-m-d H:i:s');
}

function startSession(): void
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name('DA1_SESSION');
    session_set_cookie_params([
        'lifetime' => 0,          // hết phiên khi đóng trình duyệt
        'path'     => '/',
        'httponly' => true,       // JavaScript không đọc được cookie phiên
        'secure'   => $https,
        'samesite' => 'Lax',      // trang web khác không gửi kèm cookie khi POST sang
    ]);
    session_start();

    // Tự đăng xuất khi không thao tác quá lâu
    $idle = AUTH['session_idle_minutes'] * 60;
    if (isset($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > $idle) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_activity'] = time();
}

/** Thông tin người dùng đang đăng nhập (null nếu chưa đăng nhập hoặc tài khoản đã bị khóa). */
function currentUser(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $user = null;
    if (!empty($_SESSION['user_id'])) {
        $stmt = db()->prepare('SELECT id, username, full_name, last_login_at FROM users WHERE id = ? AND is_active = 1');
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch() ?: null;
        if ($user) {
            $user['id'] = (int) $user['id'];
        } else {
            unset($_SESSION['user_id']);
        }
    }
    return $user;
}

function requireAuth(): array
{
    $user = currentUser();
    if (!$user) {
        respond(['success' => false, 'code' => 'unauthenticated', 'message' => 'Vui lòng đăng nhập để tiếp tục.', 'errors' => (object) []], 401);
    }
    return $user;
}

function login(): never
{
    $in = input();
    $username = trim((string) ($in['username'] ?? ''));
    $password = (string) ($in['password'] ?? '');

    $errors = [];
    if ($username === '') {
        $errors['username'] = 'Vui lòng nhập tên đăng nhập.';
    }
    if ($password === '') {
        $errors['password'] = 'Vui lòng nhập mật khẩu.';
    }
    if ($errors) {
        fail('Vui lòng nhập đủ thông tin.', 422, $errors);
    }

    $stmt = db()->prepare('SELECT * FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if ($user && $user['locked_until'] && $user['locked_until'] > now()) {
        $minutes = max(1, (int) ceil((strtotime($user['locked_until']) - time()) / 60));
        fail("Tài khoản tạm khóa do nhập sai nhiều lần. Thử lại sau $minutes phút.", 429);
    }

    // Luôn chạy password_verify (kể cả khi không có tài khoản) để thời gian phản hồi như nhau
    $hash = $user['password_hash'] ?? password_hash('khong-co-tai-khoan', PASSWORD_DEFAULT);
    $ok = password_verify($password, $hash) && $user;

    if (!$ok) {
        if ($user) {
            $attempts = (int) $user['failed_attempts'] + 1;
            if ($attempts >= AUTH['max_failed_attempts']) {
                $lockUntil = date('Y-m-d H:i:s', time() + AUTH['lock_minutes'] * 60);
                db()->prepare('UPDATE users SET failed_attempts = 0, locked_until = ? WHERE id = ?')->execute([$lockUntil, $user['id']]);
                fail('Sai mật khẩu quá ' . AUTH['max_failed_attempts'] . ' lần. Tài khoản bị khóa tạm ' . AUTH['lock_minutes'] . ' phút.', 429);
            }
            db()->prepare('UPDATE users SET failed_attempts = ? WHERE id = ?')->execute([$attempts, $user['id']]);
        }
        fail('Tên đăng nhập hoặc mật khẩu không đúng.', 401);
    }

    if ((int) $user['is_active'] !== 1) {
        fail('Tài khoản đã bị vô hiệu hóa. Vui lòng liên hệ quản trị viên.', 403);
    }

    $newHash = password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)
        ? password_hash($password, PASSWORD_DEFAULT) : $user['password_hash'];
    db()->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login_at = ?, password_hash = ? WHERE id = ?')
        ->execute([now(), $newHash, $user['id']]);

    session_regenerate_id(true);   // chống chiếm phiên (session fixation)
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['last_activity'] = time();

    respond(['success' => true, 'message' => 'Đăng nhập thành công.', 'data' => [
        'id' => (int) $user['id'], 'username' => $user['username'], 'full_name' => $user['full_name'],
    ]]);
}

function logout(): never
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'],
            'httponly' => $p['httponly'], 'samesite' => $p['samesite']]);
    }
    session_destroy();
    respond(['success' => true, 'message' => 'Đã đăng xuất.']);
}

function me(): never
{
    respond(['success' => true, 'data' => requireAuth()]);
}

function changePassword(): never
{
    $user = requireAuth();
    $in = input();
    $current = (string) ($in['current_password'] ?? '');
    $new = (string) ($in['new_password'] ?? '');

    $stmt = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$user['id']]);
    $errors = [];
    if (!password_verify($current, (string) $stmt->fetchColumn())) {
        $errors['current_password'] = 'Mật khẩu hiện tại không đúng.';
    }
    if (($msg = passwordProblem($new)) !== null) {
        $errors['new_password'] = $msg;
    } elseif ($new === $current) {
        $errors['new_password'] = 'Mật khẩu mới phải khác mật khẩu hiện tại.';
    }
    if ($errors) {
        fail('Không đổi được mật khẩu.', 422, $errors);
    }
    db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
    session_regenerate_id(true);
    respond(['success' => true, 'message' => 'Đã đổi mật khẩu.']);
}

function passwordProblem(string $password): ?string
{
    $min = AUTH['min_password_length'];
    if (mb_strlen($password) < $min) {
        return "Mật khẩu tối thiểu $min ký tự.";
    }
    if (strlen($password) > 72) {
        return 'Mật khẩu tối đa 72 ký tự.';
    }
    return null;
}

// ============================================================
// 9. CẤP TÀI KHOẢN BẰNG DÒNG LỆNH (không có trang đăng ký trên web)
//    Ví dụ trên Windows + XAMPP:
//    C:\xampp\php\php.exe C:\xampp\htdocs\DA1\Backend\api.php user:add lan 123456 "Nguyễn Thị Lan"
// ============================================================

function runCli(array $argv): void
{
    $cmd = $argv[1] ?? 'help';
    $out = fn(string $s) => fwrite(STDOUT, $s . PHP_EOL);
    $err = function (string $s): never { fwrite(STDERR, 'Lỗi: ' . $s . PHP_EOL); exit(1); };
    $findUser = function (string $username) use ($err): array {
        $stmt = db()->prepare('SELECT * FROM users WHERE username = ?');
        $stmt->execute([$username]);
        return $stmt->fetch() ?: $err("không có tài khoản '$username'.");
    };

    switch ($cmd) {
        case 'user:add':
            [$username, $password, $fullName] = [$argv[2] ?? '', $argv[3] ?? '', $argv[4] ?? ($argv[2] ?? '')];
            if (!preg_match('/^[A-Za-z0-9_.]{3,50}$/', $username)) {
                $err('tên đăng nhập 3–50 ký tự, chỉ gồm chữ không dấu, số, dấu _ hoặc dấu chấm.');
            }
            if (($msg = passwordProblem($password)) !== null) {
                $err($msg);
            }
            $stmt = db()->prepare('SELECT id FROM users WHERE username = ?');
            $stmt->execute([$username]);
            if ($stmt->fetch()) {
                $err("tài khoản '$username' đã tồn tại. Dùng user:passwd để đặt lại mật khẩu.");
            }
            db()->prepare('INSERT INTO users (username, password_hash, full_name) VALUES (?, ?, ?)')
                ->execute([$username, password_hash($password, PASSWORD_DEFAULT), mb_substr($fullName, 0, 100)]);
            $out("Đã tạo tài khoản '$username' ($fullName).");
            break;

        case 'user:passwd':
            $user = $findUser($argv[2] ?? '');
            $password = $argv[3] ?? '';
            if (($msg = passwordProblem($password)) !== null) {
                $err($msg);
            }
            db()->prepare('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            $out("Đã đặt lại mật khẩu cho '{$user['username']}'.");
            break;

        case 'user:disable':
        case 'user:enable':
            $user = $findUser($argv[2] ?? '');
            $active = $cmd === 'user:enable' ? 1 : 0;
            db()->prepare('UPDATE users SET is_active = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?')->execute([$active, $user['id']]);
            $out(($active ? 'Đã mở khóa' : 'Đã vô hiệu hóa') . " tài khoản '{$user['username']}'.");
            break;

        case 'user:delete':
            $user = $findUser($argv[2] ?? '');
            db()->prepare('DELETE FROM users WHERE id = ?')->execute([$user['id']]);
            $out("Đã xóa tài khoản '{$user['username']}'.");
            break;

        case 'user:list':
            $rows = db()->query('SELECT username, full_name, is_active, last_login_at FROM users ORDER BY username')->fetchAll();
            $out(sprintf('%-20s %-28s %-12s %s', 'TÊN ĐĂNG NHẬP', 'HỌ TÊN', 'TRẠNG THÁI', 'ĐĂNG NHẬP GẦN NHẤT'));
            foreach ($rows as $r) {
                $out(sprintf('%-20s %-28s %-12s %s', $r['username'], $r['full_name'],
                    $r['is_active'] ? 'hoạt động' : 'đã khóa', $r['last_login_at'] ?? '-'));
            }
            break;

        default:
            $out('Quản lý tài khoản đăng nhập:');
            $out('  php api.php user:add <tên_đăng_nhập> <mật_khẩu> "<Họ tên>"   Tạo tài khoản');
            $out('  php api.php user:passwd <tên_đăng_nhập> <mật_khẩu_mới>      Đặt lại mật khẩu');
            $out('  php api.php user:disable <tên_đăng_nhập>                     Khóa tài khoản');
            $out('  php api.php user:enable <tên_đăng_nhập>                      Mở khóa tài khoản');
            $out('  php api.php user:delete <tên_đăng_nhập>                      Xóa tài khoản');
            $out('  php api.php user:list                                        Danh sách tài khoản');
    }
}

if (PHP_SAPI === 'cli') {
    try {
        runCli($argv);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Lỗi: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    exit(0);
}

// ============================================================
// 10. ROUTER
// ============================================================

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = $_GET['action'] ?? '';
    $hasId = isset($_GET['id']);

    startSession();

    // Chống CSRF: mọi request thay đổi dữ liệu phải do JavaScript của trang gửi (có header riêng).
    // Form của trang web khác không tự thêm được header này.
    if ($method !== 'GET' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') {
        fail('Yêu cầu không hợp lệ.', 403);
    }

    // Các chức năng không cần đăng nhập trước
    match ("$method $action") {
        'POST login'  => login(),
        'POST logout' => logout(),
        'GET me'      => me(),
        default       => null,
    };

    requireAuth();   // từ đây trở xuống: bắt buộc đã đăng nhập

    match ("$method $action") {
        'POST change_password' => changePassword(),
        'GET stats'          => stats(),
        'GET categories'     => listCategories(),
        'POST categories'    => createCategory(),
        'PUT categories'     => updateCategory(requireId()),
        'DELETE categories'  => deleteCategory(requireId()),
        'GET medicines'      => $hasId ? showMedicine(requireId()) : listMedicines(),
        'POST medicines'     => createMedicine(),
        'PUT medicines'      => updateMedicine(requireId()),
        'DELETE medicines'   => deleteMedicine(requireId()),
        default              => fail('Không tìm thấy chức năng yêu cầu.', 404),
    };
} catch (PDOException $e) {
    error_log('[medicine-api] ' . $e->getMessage());
    $message = $e->getCode() === '23000'
        ? 'Dữ liệu vi phạm ràng buộc (trùng mã hoặc đang được sử dụng).'
        : 'Lỗi cơ sở dữ liệu. Kiểm tra cấu hình kết nối trong api.php.';
    if (CONFIG['debug']) {
        $message .= ' ' . $e->getMessage();
    }
    fail($message, $e->getCode() === '23000' ? 409 : 500);
} catch (Throwable $e) {
    error_log('[medicine-api] ' . $e->getMessage());
    fail('Lỗi máy chủ.' . (CONFIG['debug'] ? ' ' . $e->getMessage() : ''), 500);
}
