// ============================================================================
// CHUYÊN ĐỀ S04: XỬ LÝ VÀ TỐI ƯU HÓA TRUY VẤN (QUERY PROCESSING & OPTIMIZATION)
// BÀI TOÁN: THUẬT TOÁN GỢI Ý ĐỒ THỊ (GRAPH-BASED COLLABORATIVE FILTERING)
// ============================================================================

// BƯỚC 1: DỌN DẸP DỮ LIỆU CŨ VÀ TẠO RÀNG BUỘC ĐỊNH DANH
MATCH (u:N4DemoUser) DETACH DELETE u;
MATCH (p:N4DemoProduct) DETACH DELETE p;
DROP CONSTRAINT n4_user_id IF EXISTS;
DROP CONSTRAINT n4_product_id IF EXISTS;

CREATE CONSTRAINT n4_user_id IF NOT EXISTS
FOR (u:N4DemoUser) REQUIRE u.id IS UNIQUE;

CREATE CONSTRAINT n4_product_id IF NOT EXISTS
FOR (p:N4DemoProduct) REQUIRE p.id IS UNIQUE;

// BƯỚC 2: TẠO 50 NGƯỜI DÙNG VÀ 30 SẢN PHẨM TRÊN ĐỒ THỊ
UNWIND range(1, 50) AS uid
CREATE (:N4DemoUser {id: uid, name: 'Khách hàng #' + toString(uid)});

UNWIND range(1, 30) AS pid
CREATE (:N4DemoProduct {id: pid, name: 'Sản phẩm Greenmart #' + toString(pid), price: 10000 + (pid * 5000)});

// BƯỚC 3: MÔ PHỎNG 1.500 QUAN HỆ MUA HÀNG [:BOUGHT]
// Mô phỏng cùng tập dữ liệu với bên MySQL để so sánh đối chứng
UNWIND range(1, 500) AS oid
WITH oid, 1 + ((oid * 7) % 50) AS uid
MATCH (u:N4DemoUser {id: uid})
MATCH (p1:N4DemoProduct {id: 1 + ((oid * 3) % 30)})
MATCH (p2:N4DemoProduct {id: 1 + ((oid * 3 + 1) % 30)})
MATCH (p3:N4DemoProduct {id: 1 + ((oid * 3 + 2) % 30)})
MERGE (u)-[:BOUGHT]->(p1)
MERGE (u)-[:BOUGHT]->(p2)
MERGE (u)-[:BOUGHT]->(p3);

// Kiểm tra số lượng node và quan hệ đồ thị
MATCH (u:N4DemoUser) RETURN count(u) AS total_users;
MATCH (p:N4DemoProduct) RETURN count(p) AS total_products;
MATCH ()-[r:BOUGHT]->() RETURN count(r) AS total_bought_relations;

// ============================================================================
// BƯỚC 4: TRUY VẤN GỢI Ý ĐỒ THỊ (GRAPH RECOMMENDATION / COLLABORATIVE FILTERING)
// Mô hình khớp mẫu (Pattern Matching):
// (Target User) --[:BOUGHT]-> (Sản phẩm đã mua) <--[:BOUGHT]-- (Người dùng khác) --[:BOUGHT]-> (Sản phẩm gợi ý)
// ============================================================================

// 4.1. Thực thi câu truy vấn gợi ý và xem top 5 sản phẩm gợi ý cho User #1
MATCH (target:N4DemoUser {id: 1})-[:BOUGHT]->(p:N4DemoProduct)<-[:BOUGHT]-(other:N4DemoUser)-[:BOUGHT]->(recommended:N4DemoProduct)
WHERE other <> target
  AND NOT (target)-[:BOUGHT]->(recommended)
RETURN 
    recommended.id AS recommended_product_id,
    recommended.name AS recommended_product_name,
    recommended.price AS price,
    count(DISTINCT other) AS co_buyer_count
ORDER BY co_buyer_count DESC, price ASC
LIMIT 5;

// ============================================================================
// BƯỚC 5: PHÂN TÍCH KẾ HOẠCH THỰC THI (EXECUTION PLAN) VỚI PROFILE
// Quan sát: Neo4j duyệt qua các cạnh kề (Expand) cực nhanh nhờ con trỏ trực tiếp
// Không phải băm bảng băm hash hay quét toàn bộ CSDL
// ============================================================================

PROFILE
MATCH (target:N4DemoUser {id: 1})-[:BOUGHT]->(p:N4DemoProduct)<-[:BOUGHT]-(other:N4DemoUser)-[:BOUGHT]->(recommended:N4DemoProduct)
WHERE other <> target
  AND NOT (target)-[:BOUGHT]->(recommended)
RETURN 
    recommended.id AS recommended_product_id,
    recommended.name AS recommended_product_name,
    count(DISTINCT other) AS co_buyer_count
ORDER BY co_buyer_count DESC
LIMIT 5;

// Dọn dẹp sau demo:
// MATCH (u:N4DemoUser) DETACH DELETE u;
// MATCH (p:N4DemoProduct) DETACH DELETE p;
// DROP CONSTRAINT n4_user_id IF EXISTS;
// DROP CONSTRAINT n4_product_id IF EXISTS;
