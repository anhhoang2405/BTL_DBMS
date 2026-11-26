-- ============================================================================
-- S06: BACKUP & RECOVERY (SAO LƯU VÀ PHỤC HỒI DỮ LIỆU)
-- 01: KỊCH BẢN MÔ PHỎNG SỰ CỐ & KHÔI PHỤC THỦ CÔNG TRÊN MYSQL (5.000 BẢN GHI)
--
-- Hướng dẫn: Chạy lần lượt từng khối từ 1 đến 5 trên phpMyAdmin (tab SQL),
-- MySQL Workbench hoặc MySQL CLI để quan sát và chụp ảnh đối chứng với Neo4j.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1. KHỞI TẠO DATABASE THỬ NGHIỆM ĐỘC LẬP & NẠP 5.000 BẢN GHI
-- ----------------------------------------------------------------------------
DROP DATABASE IF EXISTS greenmart_s06_recovery_demo;
CREATE DATABASE greenmart_s06_recovery_demo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE greenmart_s06_recovery_demo;

CREATE TABLE s06_products (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    price INT NOT NULL,
    stock_quantity INT NOT NULL DEFAULT 50,
    KEY idx_price (price)
) ENGINE=InnoDB;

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

-- Kiểm tra Checksum trước khi Backup (Kỳ vọng: 5000 dòng, 547.500.000 VND)
SELECT COUNT(*) AS total_rows, SUM(price) AS total_value FROM s06_products;


-- ----------------------------------------------------------------------------
-- 2. THỰC HIỆN LOGICAL BACKUP (CHẠY NGOÀI TERMINAL HOẶC PHPMYADMIN EXPORT)
--    - Cách 1 (Terminal CMD - dùng đúng bin của MySQL Server đang chạy):       ///SELECT @@basedir;
--        mysqldump --single-transaction --quick -h 127.0.0.1 -u root greenmart_s06_recovery_demo --result-file=C:\backup\mysql_s06.sql
--        .\mysqldump --single-transaction --quick -h 127.0.0.1 -u root -p greenmart_s06_recovery_demo --result-file=C:\backup\mysql_s06.sql
--      (Lưu ý: MySQL chạy ONLINE bình thường, KHÔNG cần tắt server như Neo4j)
--    - Cách 2 (phpMyAdmin): Chọn DB `greenmart_s06_recovery_demo` -> tab Export -> Go.
-- ----------------------------------------------------------------------------


-- ----------------------------------------------------------------------------
-- 3. MÔ PHỎNG SỰ CỐ THẢM HỌA: XÓA NHẦM TOÀN BỘ BẢNG DỮ LIỆU
-- ----------------------------------------------------------------------------
DROP TABLE s06_products;

-- Kiểm tra sau sự cố (Kết quả = Empty set / 0 bảng)
SHOW TABLES;


-- ----------------------------------------------------------------------------
-- 4. THỰC HIỆN KHÔI PHỤC DỮ LIỆU TỪ FILE BACKUP (NGOÀI TERMINAL HOẶC IMPORT)
--    - Cách 1 (Terminal CMD):
--        mysql -h 127.0.0.1 -u root greenmart_s06_recovery_demo < C:\backup\mysql_s06.sql
--        .\mysql -h 127.0.0.1 -u root -p greenmart_s06_recovery_demo -e "SOURCE C:/backup/mysql_s06.sql"
--    - Cách 2 (phpMyAdmin): Chọn DB `greenmart_s06_recovery_demo` -> tab Import -> Chọn file `mysql_s06.sql` -> Go.
-- ----------------------------------------------------------------------------


-- ----------------------------------------------------------------------------
-- 5. KIỂM CHỨNG TOÀN VẸN DỮ LIỆU SAU KHI RESTORE (Kỳ vọng: khớp 100% Bước 1)
-- ----------------------------------------------------------------------------
SELECT COUNT(*) AS restored_rows, SUM(price) AS restored_value FROM s06_products;

-- Dọn dẹp sau demo (tùy chọn)
-- DROP DATABASE IF EXISTS greenmart_s06_recovery_demo;
