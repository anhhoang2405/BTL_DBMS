-- ============================================================================
-- CHUYÊN ĐỀ S01: LƯU TRỮ VÀ QUẢN LÝ DỮ LIỆU (DATA STORAGE & MANAGEMENT)
-- ============================================================================

-- PHẦN 1: KHỞI TẠO MÔI TRƯỜNG THỰC NGHIỆM ĐO ĐẠC LƯU TRỮ
CREATE DATABASE IF NOT EXISTS greenmart_n1_storage_demo;
USE greenmart_n1_storage_demo;

-- Xóa bảng cũ nếu tồn tại để kết quả đo đạt tính khách quan nhất
DROP TABLE IF EXISTS n1_demo_products;

-- Tạo bảng thực nghiệm có cấu trúc tương đương với bảng products của hệ thống Greenmart
CREATE TABLE n1_demo_products (
    id INT NOT NULL PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    price INT NOT NULL,
    stock_quantity INT NOT NULL DEFAULT 50,
    category_id INT NOT NULL DEFAULT 1,
    description TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE = InnoDB ROW_FORMAT = DYNAMIC;

-- PHẦN 2: CHÈN 10.000 BẢN GHI ĐỂ ĐO DUNG LƯỢNG VÀ PHÂN TRANG INNODB
-- Dùng kỹ thuật CROSS JOIN CTE để sinh nhanh 10.000 dòng dữ liệu
INSERT INTO n1_demo_products (id, name, price, stock_quantity, category_id, description)
WITH digits AS (
    SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
    UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
),
numbers AS (
    SELECT 1 + d1.d + 10 * d2.d + 100 * d3.d + 1000 * d4.d AS id
    FROM digits d1 CROSS JOIN digits d2 CROSS JOIN digits d3 CROSS JOIN digits d4
)
SELECT 
    id,
    CONCAT('Sản phẩm thân thiện môi trường số #', id) AS name,
    10000 + MOD(id * 7919, 900000) AS price,
    10 + MOD(id * 31, 100) AS stock_quantity,
    1 + MOD(id, 5) AS category_id,
    CONCAT('Mô tả chi tiết sản phẩm The Greenmart, bảo vệ môi trường, mã số kiểm định #', id, ' tiêu chuẩn ECO-friendly.') AS description
FROM numbers;

-- Cập nhật thống kê lưu trữ của InnoDB
ANALYZE TABLE n1_demo_products;

-- PHẦN 3: ĐO ĐẠC CẤU TRÚC VẬT LÝ VÀ PHÂN PHỐI LƯU TRỮ TRÊN ĐĨA

-- 3.1. Kiểm tra kích thước trang chuẩn của InnoDB (Mặc định 16KB = 16384 bytes)
SHOW VARIABLES LIKE 'innodb_page_size';

-- 3.2. Đo đạc dung lượng dữ liệu, chỉ mục và dung lượng trung bình từng bản ghi
SELECT 
    TABLE_NAME,
    TABLE_ROWS AS row_count,
    ROUND(DATA_LENGTH / 1024, 2) AS data_size_kb,
    ROUND(INDEX_LENGTH / 1024, 2) AS index_size_kb,
    ROUND((DATA_LENGTH + INDEX_LENGTH) / 1024, 2) AS total_size_kb,
    AVG_ROW_LENGTH AS avg_row_bytes,
    ROUND(DATA_FREE / 1024, 2) AS data_free_kb,
    ROUND(DATA_LENGTH / 16384, 1) AS estimated_pages
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'greenmart_n1_storage_demo' AND TABLE_NAME = 'n1_demo_products';

-- 3.3. Xem thông tin Tablespace (.ibd file) của bảng
SELECT 
    NAME, 
    SPACE_TYPE, 
    PAGE_SIZE, 
    ALLOCATED_SIZE / 1024 AS allocated_kb,
    FILE_SIZE / 1024 AS file_size_kb
FROM information_schema.INNODB_TABLESPACES
WHERE NAME LIKE '%n1_demo_products%';

-- PHẦN 4: THỰC NGHIỆM ĐẶC TÍNH LƯU TRỮ CLUSTERED INDEX (B+TREE)
-- Trong InnoDB, dữ liệu được lưu trực tiếp ngay tại các nốt lá (Leaf pages) của Primary Key.
-- Truy vấn theo khóa chính chỉ mất 1-2 I/O đọc trang đĩa:
EXPLAIN ANALYZE
SELECT * FROM n1_demo_products WHERE id = 5000;

-- Truy vấn không theo khóa chính (chưa đánh index name) buộc phải quét toàn bộ các trang dữ liệu (Full Table Scan):
EXPLAIN ANALYZE
SELECT * FROM n1_demo_products WHERE name = 'Sản phẩm thân thiện môi trường số #5000';

-- PHẦN 5: DỌN DẸP DỮ LIỆU SAU THỰC NGHIỆM (Chỉ chạy khi kết thúc kiểm thử)
-- DROP DATABASE IF EXISTS greenmart_n1_storage_demo;
