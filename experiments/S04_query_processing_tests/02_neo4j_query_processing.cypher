// ============================================================================
// CHUYÊN ĐỀ S04: XỬ LÝ VÀ TỐI ƯU HÓA TRUY VẤN (QUERY PROCESSING & OPTIMIZATION)
// BÀI TOÁN: THUẬT TOÁN GỢI Ý ĐỒ THỊ (GRAPH-BASED COLLABORATIVE FILTERING)
// MÔ HÌNH ĐỒ THỊ CHUẨN: (User)-[:PLACED]->(Order)-[:CONTAINS]->(Product)
// ============================================================================

// BƯỚC 1: DỌN DẸP DỮ LIỆU CŨ VÀ TẠO RÀNG BUỘC ĐỊNH DANH
MATCH (n) WHERE n:N4DemoUser OR n:N4DemoProduct OR n:N4DemoOrder DETACH DELETE n;
DROP CONSTRAINT n4_user_id IF EXISTS;
DROP CONSTRAINT n4_product_id IF EXISTS;
DROP CONSTRAINT n4_order_id IF EXISTS;

CREATE CONSTRAINT n4_user_id IF NOT EXISTS
FOR (u:N4DemoUser) REQUIRE u.id IS UNIQUE;

CREATE CONSTRAINT n4_product_id IF NOT EXISTS
FOR (p:N4DemoProduct) REQUIRE p.id IS UNIQUE;

CREATE CONSTRAINT n4_order_id IF NOT EXISTS
FOR (o:N4DemoOrder) REQUIRE o.id IS UNIQUE;

// BƯỚC 2: TẠO 50 NGƯỜI DÙNG VÀ 30 SẢN PHẨM TRÊN ĐỒ THỊ
UNWIND range(1, 50) AS uid
CREATE (:N4DemoUser {id: uid, name: 'Khách hàng #' + toString(uid)});

UNWIND range(1, 30) AS pid
CREATE (:N4DemoProduct {id: pid, name: 'Sản phẩm Greenmart #' + toString(pid), price: 10000 + (pid * 5000)});

// BƯỚC 3: TẠO 500 ĐƠN HÀNG VÀ 1.500 CHI TIẾT ĐƠN HÀNG [:CONTAINS]
// Mô phỏng đối xứng 1-1 với dữ liệu 500 orders và 1.500 order_details bên MySQL
UNWIND range(1, 500) AS oid
WITH oid, 1 + ((oid * 7) % 50) AS uid
MATCH (u:N4DemoUser {id: uid})
MATCH (p1:N4DemoProduct {id: 1 + (oid % 30)})
MATCH (p2:N4DemoProduct {id: 1 + ((oid + 1) % 30)})
MATCH (p3:N4DemoProduct {id: 1 + ((oid + 2) % 30)})
CREATE (o:N4DemoOrder {id: oid})
CREATE (u)-[:PLACED]->(o)
CREATE (o)-[:CONTAINS {quantity: 1}]->(p1)
CREATE (o)-[:CONTAINS {quantity: 2}]->(p2)
CREATE (o)-[:CONTAINS {quantity: 1}]->(p3);

// Kiểm tra đối chứng số lượng node và quan hệ đồ thị (50 users, 30 products, 500 orders, 1.500 details)
MATCH (u:N4DemoUser) RETURN count(u) AS total_users;
MATCH (p:N4DemoProduct) RETURN count(p) AS total_products;
MATCH (o:N4DemoOrder) RETURN count(o) AS total_orders;
MATCH ()-[r:CONTAINS]->() RETURN count(r) AS total_order_details;

// ============================================================================
// BƯỚC 4: TRUY VẤN GỢI Ý ĐỒ THỊ (GRAPH RECOMMENDATION / COLLABORATIVE FILTERING)
// Thu thập tập sản phẩm User #1 đã mua vào bộ nhớ (boughtProducts) để tránh lặp,
// sau đó duyệt qua các đơn hàng cùng mua và loại trừ các món đã sở hữu.
// ============================================================================

// 4.1. Thực thi câu truy vấn gợi ý và xem top 5 sản phẩm gợi ý cho User #1
MATCH (target:N4DemoUser {id: 1})-[:PLACED]->(:N4DemoOrder)-[:CONTAINS]->(p:N4DemoProduct)
WITH target, collect(DISTINCT p) AS boughtProducts
UNWIND boughtProducts AS p
MATCH (p)<-[:CONTAINS]-(otherOrder:N4DemoOrder)<-[:PLACED]-(other:N4DemoUser)
WHERE other <> target
MATCH (otherOrder)-[:CONTAINS]->(recommended:N4DemoProduct)
WHERE NOT recommended IN boughtProducts
WITH recommended, count(DISTINCT other) AS co_buyer_count
RETURN 
    recommended.id AS recommended_product_id,
    recommended.name AS recommended_product_name,
    recommended.price AS price,
    co_buyer_count
ORDER BY co_buyer_count DESC, price ASC
LIMIT 5;

// ============================================================================
// BƯỚC 5: PHÂN TÍCH KẾ HOẠCH THỰC THI (EXECUTION PLAN) VỚI PROFILE
// Quan sát: Neo4j duyệt tuyến tính theo con trỏ cạnh kề (Expand(All))
// Bộ lọc NOT recommended IN boughtProducts thực hiện ngay trên RAM (0 DB Hits)
// ============================================================================

PROFILE
MATCH (target:N4DemoUser {id: 1})-[:PLACED]->(:N4DemoOrder)-[:CONTAINS]->(p:N4DemoProduct)
WITH target, collect(DISTINCT p) AS boughtProducts
UNWIND boughtProducts AS p
MATCH (p)<-[:CONTAINS]-(otherOrder:N4DemoOrder)<-[:PLACED]-(other:N4DemoUser)
WHERE other <> target
MATCH (otherOrder)-[:CONTAINS]->(recommended:N4DemoProduct)
WHERE NOT recommended IN boughtProducts
WITH recommended, count(DISTINCT other) AS co_buyer_count
RETURN 
    recommended.id AS recommended_product_id,
    recommended.name AS recommended_product_name,
    recommended.price AS price,
    co_buyer_count
ORDER BY co_buyer_count DESC, price ASC
LIMIT 5;

// Dọn dẹp sau demo:
// MATCH (n) WHERE n:N4DemoUser OR n:N4DemoProduct OR n:N4DemoOrder DETACH DELETE n;
// DROP CONSTRAINT n4_user_id IF EXISTS;
// DROP CONSTRAINT n4_product_id IF EXISTS;
// DROP CONSTRAINT n4_order_id IF EXISTS;
