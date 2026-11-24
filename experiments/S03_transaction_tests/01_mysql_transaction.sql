-- ============================================================================
-- CHUYÊN ĐỀ S03: XỬ LÝ GIAO DỊCH (TRANSACTION MANAGEMENT - ACID)
-- ============================================================================

-- BƯỚC 1: CHUẨN BỊ MÔI TRƯỜNG THỰC NGHIỆM DEMO
CREATE DATABASE IF NOT EXISTS greenmart_n3_transaction_demo;
USE greenmart_n3_transaction_demo;

DROP TABLE IF EXISTS n3_demo_order_details;
DROP TABLE IF EXISTS n3_demo_orders;
DROP TABLE IF EXISTS n3_demo_products;

-- Tạo bảng sản phẩm
CREATE TABLE n3_demo_products (
    id INT NOT NULL PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    price INT NOT NULL,
    stock_quantity INT NOT NULL
) ENGINE = InnoDB;

-- Tạo bảng đơn hàng
CREATE TABLE n3_demo_orders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    total_money INT NOT NULL,
    status ENUM('pending', 'completed', 'cancelled') DEFAULT 'pending',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE = InnoDB;

-- Tạo bảng chi tiết đơn hàng (Có ràng buộc khóa ngoại tới sản phẩm)
CREATE TABLE n3_demo_order_details (
    id INT AUTO_INCREMENT PRIMARY KEY,
    order_id INT NOT NULL,
    product_id INT NOT NULL,
    price INT NOT NULL,
    quantity INT NOT NULL,
    CONSTRAINT fk_n3_product FOREIGN KEY (product_id) REFERENCES n3_demo_products(id) ON DELETE CASCADE,
    CONSTRAINT fk_n3_order FOREIGN KEY (order_id) REFERENCES n3_demo_orders(id) ON DELETE CASCADE
) ENGINE = InnoDB;

-- Khởi tạo dữ liệu mẫu: Sản phẩm có 10 cái trong kho
INSERT INTO n3_demo_products (id, name, price, stock_quantity) 
VALUES (1, 'Ống hút tre thân thiện', 10000, 10);

-- Kiểm tra trạng thái ban đầu: Kho = 10
SELECT * FROM n3_demo_products;

-- ============================================================================
-- THỰC NGHIỆM 1: GIAO DỊCH THÀNH CÔNG (COMMIT - TÍNH BỀN VỮNG & NHẤT QUÁN)
-- Mô phỏng: Khách hàng đặt mua 3 ống hút tre.
-- ============================================================================

START TRANSACTION;

-- 1.1 Tạo đơn hàng mới
INSERT INTO n3_demo_orders (user_id, total_money) VALUES (101, 30000);
SET @new_order_id = LAST_INSERT_ID();

-- 1.2 Thêm chi tiết đơn hàng
INSERT INTO n3_demo_order_details (order_id, product_id, price, quantity)
VALUES (@new_order_id, 1, 10000, 3);

-- 1.3 Trừ tồn kho trong cùng transaction
UPDATE n3_demo_products 
SET stock_quantity = stock_quantity - 3 
WHERE id = 1 AND stock_quantity >= 3;

-- 1.4 Xác nhận giao dịch vĩnh viễn (COMMIT)
COMMIT;

-- Kiểm tra kết quả sau Thực nghiệm 1: 
-- Tồn kho phải giảm từ 10 xuống còn 7, và đơn hàng #1 đã được ghi nhận.
SELECT * FROM n3_demo_products WHERE id = 1;
SELECT * FROM n3_demo_orders WHERE id = @new_order_id;
SELECT * FROM n3_demo_order_details WHERE order_id = @new_order_id;


-- ============================================================================
-- THỰC NGHIỆM 2: GIAO DỊCH THẤT BÀI VÀ PHỤC HỒI (ROLLBACK - TÍNH NGUYÊN TỬ ATOMICITY)
-- Mô phỏng: Đang thực hiện đơn hàng thì gặp lỗi ở bước 2 (product_id = 9999 không tồn tại)
-- Toàn bộ giao dịch phải bị hủy, không có đơn hàng rác và kho không bị trừ.
-- ============================================================================

START TRANSACTION;

-- 2.1 Tạo đơn hàng mới
INSERT INTO n3_demo_orders (user_id, total_money) VALUES (102, 50000);
SET @fail_order_id = LAST_INSERT_ID();

-- 2.2 Giả lập thao tác trừ kho trước
UPDATE n3_demo_products 
SET stock_quantity = stock_quantity - 5 
WHERE id = 1;

-- 2.3 Gặp lỗi ở bước chèn chi tiết đơn hàng (Ví dụ: Chèn mã SP 9999 vi phạm Foreign Key)
-- Thao tác dưới đây nếu chạy trong ứng dụng sẽ ném ra ngoại lệ PDOException!
-- Ở đây ta thực thi ROLLBACK để minh chứng tính All-or-Nothing:
ROLLBACK;

-- Kiểm tra kết quả sau Thực nghiệm 2:
-- Tồn kho VẪN PHẢI LÀ 7 (không bị trừ 5), và đơn hàng @fail_order_id KHÔNG TỒN TẠI!
SELECT * FROM n3_demo_products WHERE id = 1;
SELECT * FROM n3_demo_orders WHERE id = @fail_order_id;


-- ============================================================================
-- THỰC NGHIỆM 3: HỦY ĐƠN HÀNG VÀ HOÀN TỒN KHO BẰNG TRANSACTION
-- Mô phỏng: Đơn hàng @new_order_id (mua 3 cái) bị khách hàng hủy.
-- ============================================================================

START TRANSACTION;

-- 3.1 Đổi trạng thái đơn hàng sang cancelled
UPDATE n3_demo_orders SET status = 'cancelled' WHERE id = @new_order_id;

-- 3.2 Hoàn lại 3 sản phẩm vào kho
UPDATE n3_demo_products SET stock_quantity = stock_quantity + 3 WHERE id = 1;

COMMIT;

-- Kiểm tra kết quả sau Thực nghiệm 3:
-- Trạng thái đơn = cancelled, tồn kho được phục hồi chính xác từ 7 về lại 10!
SELECT * FROM n3_demo_products WHERE id = 1;
SELECT * FROM n3_demo_orders WHERE id = @new_order_id;

-- Dọn dẹp sau demo:
-- DROP DATABASE IF EXISTS greenmart_n3_transaction_demo;
