-- ============================================================================
-- CHUYÊN ĐỀ S04: XỬ LÝ VÀ TỐI ƯU HÓA TRUY VẤN (QUERY PROCESSING & OPTIMIZATION)
-- BÀI TOÁN: THUẬT TOÁN GỢI Ý SẢN PHẨM CÙNG MUA (CO-PURCHASING RECOMMENDATION)
-- ============================================================================

-- PHẦN 1: KHỞI TẠO CSDL VÀ DỮ LIỆU MẪU MÔ PHỎNG HÀNH VI MUA HÀNG
CREATE DATABASE IF NOT EXISTS greenmart_n4_query_demo;
USE greenmart_n4_query_demo;

DROP TABLE IF EXISTS n4_order_details;
DROP TABLE IF EXISTS n4_orders;
DROP TABLE IF EXISTS n4_products;
DROP TABLE IF EXISTS n4_users;

-- 1. Bảng người dùng
CREATE TABLE n4_users (
    id INT NOT NULL PRIMARY KEY,
    name VARCHAR(100) NOT NULL
) ENGINE = InnoDB;

-- 2. Bảng sản phẩm
CREATE TABLE n4_products (
    id INT NOT NULL PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    price INT NOT NULL
) ENGINE = InnoDB;

-- 3. Bảng đơn hàng
CREATE TABLE n4_orders (
    id INT NOT NULL PRIMARY KEY,
    user_id INT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_n4_user FOREIGN KEY (user_id) REFERENCES n4_users(id) ON DELETE CASCADE
) ENGINE = InnoDB;

-- 4. Bảng chi tiết đơn hàng
CREATE TABLE n4_order_details (
    id INT AUTO_INCREMENT PRIMARY KEY,
    order_id INT NOT NULL,
    product_id INT NOT NULL,
    quantity INT NOT NULL DEFAULT 1,
    CONSTRAINT fk_n4_order FOREIGN KEY (order_id) REFERENCES n4_orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_n4_product FOREIGN KEY (product_id) REFERENCES n4_products(id) ON DELETE CASCADE
) ENGINE = InnoDB;

-- Nạp 50 người dùng
INSERT INTO n4_users (id, name)
WITH RECURSIVE seq AS (
    SELECT 1 AS n UNION ALL SELECT n + 1 FROM seq WHERE n < 50
)
SELECT n, CONCAT('Khách hàng #', n) FROM seq;

-- Nạp 30 sản phẩm The Greenmart
INSERT INTO n4_products (id, name, price)
WITH RECURSIVE seq AS (
    SELECT 1 AS n UNION ALL SELECT n + 1 FROM seq WHERE n < 30
)
SELECT n, CONCAT('Sản phẩm Greenmart #', n), 10000 + (n * 5000) FROM seq;

-- Nạp 500 đơn hàng từ 50 khách hàng
INSERT INTO n4_orders (id, user_id)
WITH RECURSIVE seq AS (
    SELECT 1 AS n UNION ALL SELECT n + 1 FROM seq WHERE n < 500
)
SELECT n, 1 + MOD(n * 7, 50) FROM seq;

-- Nạp 1.500 dòng chi tiết đơn hàng (Mô phỏng thói quen mua hàng cùng nhau: SP #1 hay mua cùng SP #2, #3, #4)
INSERT INTO n4_order_details (order_id, product_id, quantity)
WITH RECURSIVE seq AS (
    SELECT 1 AS n UNION ALL SELECT n + 1 FROM seq WHERE n < 500
)
SELECT n, 1 + MOD(n * 3, 30), 1 FROM seq
UNION ALL
SELECT n, 1 + MOD(n * 3 + 1, 30), 2 FROM seq
UNION ALL
SELECT n, 1 + MOD(n * 3 + 2, 30), 1 FROM seq;

ANALYZE TABLE n4_users, n4_products, n4_orders, n4_order_details;

-- ============================================================================
-- PHẦN 2: TRUY VẤN GỢI Ý BẰNG SQL PHỨC TẠP (COLLABORATIVE FILTERING)
-- Yêu cầu Q07: Dùng Subquery NOT EXISTS loại trừ sản phẩm User #1 đã từng mua
-- Nghiệp vụ: "Những người cùng mua sản phẩm với User #1 cũng đã mua sản phẩm nào khác nhiều nhất?"
-- ============================================================================

-- 2.1. Thực thi câu truy vấn gợi ý và xem kết quả top 5 sản phẩm gợi ý
SELECT 
    rec_p.id AS recommended_product_id,
    rec_p.name AS recommended_product_name,
    rec_p.price AS price,
    COUNT(DISTINCT other_orders.user_id) AS co_buyer_count
FROM n4_orders my_orders
JOIN n4_order_details my_details ON my_orders.id = my_details.order_id
-- Tìm các đơn hàng của những khách hàng khác có chứa cùng sản phẩm
JOIN n4_order_details other_details ON my_details.product_id = other_details.product_id
JOIN n4_orders other_orders ON other_details.order_id = other_orders.id
-- Lấy các sản phẩm khác mà những người đó cũng mua
JOIN n4_order_details rec_details ON other_orders.id = rec_details.order_id
JOIN n4_products rec_p ON rec_details.product_id = rec_p.id
WHERE my_orders.user_id = 1
  AND other_orders.user_id <> 1
  -- Yêu cầu Q07: Subquery NOT EXISTS loại bỏ các sản phẩm mà User #1 đã từng mua
  AND NOT EXISTS (
      SELECT 1 
      FROM n4_orders o2
      JOIN n4_order_details d2 ON o2.id = d2.order_id
      WHERE o2.user_id = 1 AND d2.product_id = rec_p.id
  )
GROUP BY rec_p.id, rec_p.name, rec_p.price
ORDER BY co_buyer_count DESC, rec_p.price ASC
LIMIT 5;

-- ============================================================================
-- PHẦN 3: PHÂN TÍCH KẾ HOẠCH THỰC THI (QUERY EXECUTION PLAN) VÀ CHI PHÍ (COST)
-- ============================================================================

-- Phân tích cây thực thi EXPLAIN ANALYZE
-- Quan sát: Chi phí Nested Loop Join qua 5 bảng, Temporary Table & Filesort cho GROUP BY/ORDER BY
EXPLAIN ANALYZE FORMAT=TREE
SELECT 
    rec_p.id, rec_p.name, COUNT(DISTINCT other_orders.user_id) AS co_buyer_count
FROM n4_orders my_orders
JOIN n4_order_details my_details ON my_orders.id = my_details.order_id
JOIN n4_order_details other_details ON my_details.product_id = other_details.product_id
JOIN n4_orders other_orders ON other_details.order_id = other_orders.id
JOIN n4_order_details rec_details ON other_orders.id = rec_details.order_id
JOIN n4_products rec_p ON rec_details.product_id = rec_p.id
WHERE my_orders.user_id = 1
  AND other_orders.user_id <> 1
  AND NOT EXISTS (
      SELECT 1 FROM n4_orders o2
      JOIN n4_order_details d2 ON o2.id = d2.order_id
      WHERE o2.user_id = 1 AND d2.product_id = rec_p.id
  )
GROUP BY rec_p.id, rec_p.name
ORDER BY co_buyer_count DESC
LIMIT 5;

-- ============================================================================
-- PHẦN 4: TỐI ƯU HÓA TRUY VẤN BẰNG CHỈ MỤC LIÊN HỢP (COMPOSITE INDEXES)
-- ============================================================================

CREATE INDEX idx_n4_order_details_pid_oid ON n4_order_details(product_id, order_id);
CREATE INDEX idx_n4_orders_uid_id ON n4_orders(user_id, id);
ANALYZE TABLE n4_orders, n4_order_details;

-- Chạy lại EXPLAIN ANALYZE sau khi tối ưu chỉ mục
EXPLAIN ANALYZE FORMAT=TREE
SELECT 
    rec_p.id, rec_p.name, COUNT(DISTINCT other_orders.user_id) AS co_buyer_count
FROM n4_orders my_orders
JOIN n4_order_details my_details ON my_orders.id = my_details.order_id
JOIN n4_order_details other_details ON my_details.product_id = other_details.product_id
JOIN n4_orders other_orders ON other_details.order_id = other_orders.id
JOIN n4_order_details rec_details ON other_orders.id = rec_details.order_id
JOIN n4_products rec_p ON rec_details.product_id = rec_p.id
WHERE my_orders.user_id = 1
  AND other_orders.user_id <> 1
  AND NOT EXISTS (
      SELECT 1 FROM n4_orders o2
      JOIN n4_order_details d2 ON o2.id = d2.order_id
      WHERE o2.user_id = 1 AND d2.product_id = rec_p.id
  )
GROUP BY rec_p.id, rec_p.name
ORDER BY co_buyer_count DESC
LIMIT 5;

-- Dọn dẹp sau demo:
-- DROP DATABASE IF EXISTS greenmart_n4_query_demo;
