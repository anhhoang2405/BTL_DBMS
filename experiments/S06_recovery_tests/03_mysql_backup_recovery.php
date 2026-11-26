<?php
/**
 * ============================================================================
 * S06: BACKUP & RECOVERY (SAO LƯU VÀ PHỤC HỒI DỮ LIỆU)
 * 03: THỰC NGHIỆM LOGICAL BACKUP (MYSQLDUMP) & MÔ PHỎNG KHÔI PHỤC SAU SỰ CỐ
 *
 * [LỆNH CHẠY TERMINAL]:
 *   C:\xampp\php\php.exe experiments/S06_recovery_tests/03_mysql_backup_recovery.php
 *
 * [KỊCH BẢN THỰC NGHIỆM]:
 *   1. Tạo DB thử nghiệm độc lập `greenmart_s06_recovery_demo` với 5.000 sản phẩm.
 *   2. Thực hiện Logical Backup online bằng `mysqldump --single-transaction`.
 *   3. Mô phỏng sự cố nghiêm trọng: Lệnh `DROP TABLE` xóa mất toàn bộ dữ liệu.
 *   4. Phục hồi dữ liệu từ file `.sql` bằng `mysql` client.
 *   5. Đối chiếu Checksum (COUNT & SUM) trước và sau thảm họa -> Đảm bảo toàn vẹn 100%.
 * ============================================================================
 */

require_once file_exists(__DIR__ . '/../../config/database.php') ? __DIR__ . '/../../config/database.php' : __DIR__ . '/../config/database.php';

echo "\n" . str_repeat("=", 75) . "\n";
echo "  S06: THỰC NGHIỆM BACKUP (MYSQLDUMP) & RECOVERY SAU SỰ CỐ\n";
echo str_repeat("=", 75) . "\n\n";

$db = new Database();
$pdo = $db->getConnection();
if (!$pdo) {
    die("Lỗi: Không thể kết nối MySQL!\n");
}

$demoDb = 'greenmart_s06_recovery_demo';
$backupFile = __DIR__ . '/backup_s06_demo.sql';

// Tự động tìm mysqldump.exe & mysql.exe cùng phiên bản với MySQL Server đang chạy (tránh lỗi plugin caching_sha2_password)
$baseDir = rtrim((string)$pdo->query("SELECT @@basedir")->fetchColumn(), "\\/");
$serverDumpBin = $baseDir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'mysqldump.exe';
$serverMysqlBin = $baseDir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'mysql.exe';

$mysqldumpBin = file_exists($serverDumpBin) ? $serverDumpBin
    : (file_exists('C:\\xampp\\mysql\\bin\\mysqldump.exe') ? 'C:\\xampp\\mysql\\bin\\mysqldump.exe' : 'mysqldump');
$mysqlBin = file_exists($serverMysqlBin) ? $serverMysqlBin
    : (file_exists('C:\\xampp\\mysql\\bin\\mysql.exe') ? 'C:\\xampp\\mysql\\bin\\mysql.exe' : 'mysql');

$hostEnv = getenv('DB_HOST') ?: '127.0.0.1:3306';
$hostParts = explode(':', $hostEnv);
$mysqlHost = $hostParts[0];
$mysqlPort = $hostParts[1] ?? '3306';
$mysqlUser = getenv('DB_USER') ?: 'root';
$mysqlPass = (getenv('DB_PASS') !== false) ? getenv('DB_PASS') : '';
$passArg   = ($mysqlPass !== '') ? ('-p' . escapeshellarg($mysqlPass)) : '';

try {
    // -------------------------------------------------------------------------
    // BƯỚC 1: KHỞI TẠO DỮ LIỆU THỬ NGHIỆM (5.000 BẢN GHI)
    // -------------------------------------------------------------------------
    echo "--- BƯỚC 1: KHỞI TẠO DATABASE THỬ NGHIỆM ($demoDb) ---\n";
    $pdo->exec("DROP DATABASE IF EXISTS `$demoDb`");
    $pdo->exec("CREATE DATABASE `$demoDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `$demoDb`");

    $pdo->exec("
        CREATE TABLE s06_products (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            price INT NOT NULL,
            stock_quantity INT NOT NULL DEFAULT 50,
            KEY idx_price (price)
        ) ENGINE=InnoDB;
    ");

    // Nạp nhanh 5.000 dòng bằng CTE đệ quy / cross join
    $pdo->exec("
        INSERT INTO s06_products (name, price, stock_quantity)
        WITH digits AS (
            SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
            UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
        ),
        nums AS (
            SELECT a.d + 10*b.d + 100*c.d + 1000*d.d + 1 AS n
            FROM digits a CROSS JOIN digits b CROSS JOIN digits c CROSS JOIN digits d
            WHERE a.d + 10*b.d + 100*c.d + 1000*d.d < 5000
        )
        SELECT CONCAT('Sản phẩm hữu cơ #', n), 10000 + (n % 200) * 1000, 10 + (n % 90)
        FROM nums;
    ");

    $beforeStats = $pdo->query("SELECT COUNT(*) AS cnt, SUM(price) AS total_val FROM s06_products")->fetch(PDO::FETCH_ASSOC);
    echo "  -> Đã tạo {$beforeStats['cnt']} sản phẩm | Tổng giá trị: " . number_format($beforeStats['total_val']) . " VND\n\n";

    // -------------------------------------------------------------------------
    // BƯỚC 2: LOGICAL BACKUP BẰNG MYSQLDUMP (--single-transaction)
    // -------------------------------------------------------------------------
    echo "--- BƯỚC 2: SAO LƯU LOGICAL BACKUP (MYSQLDUMP --single-transaction) ---\n";
    $dumpCmd = sprintf(
        '%s --single-transaction --quick -h %s -P %s -u %s %s --result-file=%s %s 2>&1',
        escapeshellarg($mysqldumpBin),
        escapeshellarg($mysqlHost),
        escapeshellarg($mysqlPort),
        escapeshellarg($mysqlUser),
        $passArg,
        escapeshellarg($backupFile),
        escapeshellarg($demoDb)
    );

    $tStart = microtime(true);
    exec($dumpCmd, $dumpOutput, $dumpCode);
    $dumpTimeMs = round((microtime(true) - $tStart) * 1000, 2);

    if ($dumpCode !== 0 || !file_exists($backupFile)) {
        throw new Exception("mysqldump thất bại (code=$dumpCode): " . implode("\n", $dumpOutput));
    }

    $backupSizeKB = round(filesize($backupFile) / 1024, 2);
    echo "  [OK] Sao lưu thành công!\n";
    echo "  -> Thời gian Dump : {$dumpTimeMs} ms\n";
    echo "  -> Dung lượng file: {$backupSizeKB} KB (định dạng SQL text thuần)\n\n";

    // -------------------------------------------------------------------------
    // BƯỚC 3: MÔ PHỎNG SỰ CỐ (DISASTER SIMULATION - DROP TABLE)
    // -------------------------------------------------------------------------
    echo "--- BƯỚC 3: MÔ PHỎNG SỰ CỐ XÓA NHẦM BẢNG DỮ LIỆU ---\n";
    $pdo->exec("DROP TABLE s06_products");
    $tablesLeft = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    echo "  [SỰ CỐ] Đã thực thi DROP TABLE s06_products!\n";
    echo "  -> Số bảng còn lại trong `$demoDb`: " . count($tablesLeft) . "\n\n";

    // -------------------------------------------------------------------------
    // BƯỚC 4: PHỤC HỒI DỮ LIỆU TỪ FILE DUMP (RECOVERY)
    // -------------------------------------------------------------------------
    echo "--- BƯỚC 4: KHÔI PHỤC DỮ LIỆU TỪ FILE BACKUP ---\n";
    $restoreCmd = sprintf(
        '%s -h %s -P %s -u %s %s %s < %s 2>&1',
        escapeshellarg($mysqlBin),
        escapeshellarg($mysqlHost),
        escapeshellarg($mysqlPort),
        escapeshellarg($mysqlUser),
        $passArg,
        escapeshellarg($demoDb),
        escapeshellarg($backupFile)
    );

    $tStartRestore = microtime(true);
    exec($restoreCmd, $restoreOutput, $restoreCode);
    $restoreTimeMs = round((microtime(true) - $tStartRestore) * 1000, 2);

    if ($restoreCode !== 0) {
        throw new Exception("Restore thất bại (code=$restoreCode): " . implode("\n", $restoreOutput));
    }

    echo "  [OK] Đã nạp lại file dump vào MySQL!\n";
    echo "  -> Thời gian Restore: {$restoreTimeMs} ms\n\n";

    // -------------------------------------------------------------------------
    // BƯỚC 5: KIỂM CHỨNG TOÀN VẸN DỮ LIỆU SAU PHỤC HỒI
    // -------------------------------------------------------------------------
    echo "--- BƯỚC 5: KIỂM CHỨNG TOÀN VẸN DỮ LIỆU ---\n";
    $afterStats = $pdo->query("SELECT COUNT(*) AS cnt, SUM(price) AS total_val FROM s06_products")->fetch(PDO::FETCH_ASSOC);

    echo "  -> Số dòng khôi phục : {$afterStats['cnt']} / {$beforeStats['cnt']}\n";
    echo "  -> Tổng giá trị      : " . number_format($afterStats['total_val']) . " VND\n";

    if ($afterStats['cnt'] == $beforeStats['cnt'] && $afterStats['total_val'] == $beforeStats['total_val']) {
        echo "  [PASS] Dữ liệu được phục hồi toàn vẹn 100% sau sự cố!\n\n";
    } else {
        echo "  [FAIL] Dữ liệu sai lệch sau khi phục hồi!\n\n";
    }

    // Dọn dẹp môi trường thử nghiệm
    $pdo->exec("DROP DATABASE IF EXISTS `$demoDb`");
    if (file_exists($backupFile)) {
        unlink($backupFile);
    }

    echo str_repeat("=", 75) . "\n";
    echo "  NHẬN XÉT LOGICAL BACKUP (MYSQLDUMP):\n";
    echo "  - Backup ({$dumpTimeMs} ms) chạy online không khóa đọc InnoDB (--single-transaction).\n";
    echo "  - Restore ({$restoreTimeMs} ms) nạp lại toàn bộ SQL DDL/DML và dựng lại B+Tree Index.\n";
    echo str_repeat("=", 75) . "\n";

} catch (Exception $e) {
    echo "LỖI THỰC NGHIỆM: " . $e->getMessage() . "\n";
    if (file_exists($backupFile)) {
        unlink($backupFile);
    }
    $pdo->exec("DROP DATABASE IF EXISTS `$demoDb`");
}
?>
