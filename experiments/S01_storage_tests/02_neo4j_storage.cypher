// ============================================================================
// CHUYÊN ĐỀ S01: LƯU TRỮ VÀ QUẢN LÝ DỮ LIỆU (DATA STORAGE & MANAGEMENT)
// ============================================================================

// PHẦN 1: DỌN DẸP MÔ HÌNH DEMO CŨ NẾU CÓ
MATCH (p:N1StorageDemoProduct) DETACH DELETE p;
MATCH (c:N1StorageDemoCategory) DETACH DELETE c;
DROP CONSTRAINT n1_demo_product_id IF EXISTS;
DROP CONSTRAINT n1_demo_category_id IF EXISTS;

// PHẦN 2: TẠO RÀNG BUỘC ĐỊNH DANH (PRIMARY IDENTIFIER)
CREATE CONSTRAINT n1_demo_product_id IF NOT EXISTS
FOR (p:N1StorageDemoProduct) REQUIRE p.id IS UNIQUE;

CREATE CONSTRAINT n1_demo_category_id IF NOT EXISTS
FOR (c:N1StorageDemoCategory) REQUIRE c.id IS UNIQUE;

// PHẦN 3: TẠO 5 DANH MỤC VÀ 10.000 SẢN PHẨM CÙNG CÁC LIÊN KẾT ĐỒ THỊ
// Tạo 5 Node danh mục gốc
UNWIND [
  {id: 1, name: 'Đồ gia dụng xanh'},
  {id: 2, name: 'Ống hút & Cốc tre'},
  {id: 3, name: 'Túi vải Canvas'},
  {id: 4, name: 'Mỹ phẩm thuần chay'},
  {id: 5, name: 'Thực phẩm hữu cơ'}
] AS cat
CREATE (:N1StorageDemoCategory {id: cat.id, name: cat.name});

// Tạo 10.000 Node sản phẩm và tạo mối quan hệ [:BELONGS_TO] tới Category
UNWIND range(1, 10000) AS pid
MERGE (p:N1StorageDemoProduct {id: pid})
SET p.name = 'Sản phẩm thân thiện môi trường số #' + toString(pid),
    p.price = 10000 + ((pid * 7919) % 900000),
    p.stock_quantity = 10 + ((pid * 31) % 100),
    p.description = 'Mô tả chi tiết sản phẩm The Greenmart, bảo vệ môi trường, mã số #' + toString(pid)
WITH p, (1 + (pid % 5)) AS target_cat_id
MATCH (c:N1StorageDemoCategory {id: target_cat_id})
CREATE (p)-[:BELONGS_TO]->(c);

// PHẦN 4: ĐO ĐẠC VÀ KIỂM CHỨNG CẤU TRÚC LƯU TRỮ ĐỒ THỊ (NATIVE GRAPH STORE)

// 4.1. Thống kê số lượng node và quan hệ đồ thị vừa tạo
MATCH (p:N1StorageDemoProduct)
RETURN count(p) AS total_products;

MATCH (c:N1StorageDemoCategory)
RETURN count(c) AS total_categories;

MATCH ()-[r:BELONGS_TO]->()
RETURN count(r) AS total_belongs_to_relations;

// 4.2. Khảo sát nguyên lý Index-Free Adjacency (Kề cận không cần chỉ mục)
// Neo4j lưu trữ mỗi quan hệ bằng 34 bytes (neostore.relationshipstore.db) gồm con trỏ trực tiếp
// tới node bắt đầu, node kết thúc và con trỏ kép liên kết tới quan hệ kế tiếp.
// Khi duyệt qua 10.000 cạnh, Neo4j đi theo con trỏ vật lý mà không tốn chi phí quét bảng JOIN:
PROFILE
MATCH (c:N1StorageDemoCategory {id: 1})<-[:BELONGS_TO]-(p:N1StorageDemoProduct)
RETURN count(p) AS products_in_cat1;

// 4.3. Đối chiếu với truy vấn lọc thuộc tính không thông qua con trỏ quan hệ
PROFILE
MATCH (p:N1StorageDemoProduct)
WHERE p.name = 'Sản phẩm thân thiện môi trường số #5000'
RETURN p;

// PHẦN 5: DỌN DẸP DỮ LIỆU SAU THỰC NGHIỆM (Chỉ chạy khi muốn xóa toàn bộ demo)
// MATCH (p:N1StorageDemoProduct) DETACH DELETE p;
// MATCH (c:N1StorageDemoCategory) DETACH DELETE c;
// DROP CONSTRAINT n1_demo_product_id IF EXISTS;
// DROP CONSTRAINT n1_demo_category_id IF EXISTS;
