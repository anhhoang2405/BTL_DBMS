// ============================================================================
// CHUYÊN ĐỀ S03: XỬ LÝ GIAO DỊCH (TRANSACTION MANAGEMENT - ACID)
// ============================================================================

// BƯỚC 1: DỌN DẸP DỮ LIỆU CŨ VÀ TẠO RÀNG BUỘC DUY NHẤT (UNIQUE CONSTRAINT)
MATCH (p:N3DemoProduct) DETACH DELETE p;
MATCH (o:N3DemoOrder) DETACH DELETE o;
DROP CONSTRAINT n3_order_code_unique IF EXISTS;

CREATE CONSTRAINT n3_order_code_unique IF NOT EXISTS
FOR (o:N3DemoOrder) REQUIRE o.code IS UNIQUE;

// Khởi tạo sản phẩm mẫu có 10 sản phẩm tồn kho
CREATE (:N3DemoProduct {id: 1, name: 'Ống hút tre thân thiện', stock_quantity: 10, price: 10000});

// Kiểm tra trạng thái ban đầu: Kho = 10
MATCH (p:N3DemoProduct {id: 1}) RETURN p.name, p.stock_quantity;

// ============================================================================
// THỰC NGHIỆM 1: GIAO DỊCH THÀNH CÔNG (COMMIT - TÍNH BỀN VỮNG & NHẤT QUÁN)
// Mô phỏng: Khách đặt đơn hàng mã 'ORD-001' mua 3 sản phẩm.
// Neo4j thực thi toàn bộ khối Cypher dưới đây trong 1 Transaction nguyên tử duy nhất.
// ============================================================================

MATCH (p:N3DemoProduct {id: 1})
WHERE p.stock_quantity >= 3
SET p.stock_quantity = p.stock_quantity - 3
CREATE (o:N3DemoOrder {
    code: 'ORD-001', 
    user_id: 101, 
    status: 'pending', 
    total_money: 30000, 
    created_at: datetime()
})
CREATE (o)-[:CONTAINS {quantity: 3, price: 10000}]->(p)
RETURN o.code AS order_code, o.status AS status, p.stock_quantity AS remaining_stock;

// Đối chiếu sau Thực nghiệm 1: 
// Đơn hàng ORD-001 đã tạo và tồn kho còn đúng 7.
MATCH (o:N3DemoOrder)-[r:CONTAINS]->(p:N3DemoProduct)
RETURN o.code, o.status, p.name, r.quantity, p.stock_quantity;


// ============================================================================
// THỰC NGHIỆM 2: GIAO DỊCH THẤT BÀI VÀ TỰ ĐỘNG ROLLBACK (ATOMICITY)
// Mô phỏng: Cố tình tạo đơn hàng bị trùng mã 'ORD-001' (Vi phạm Unique Constraint).
// Vì transaction là nguyên tử, câu lệnh dưới đây sẽ ném lỗi:
// "ConstraintValidationFailed: Node(...) already exists with label `N3DemoOrder` and property `code` = 'ORD-001'"
// Toàn bộ các thao tác ghi (kể cả việc trừ kho 5 cái) đều bị Neo4j hủy bỏ (Rollback)!
// ============================================================================

MATCH (p:N3DemoProduct {id: 1})
SET p.stock_quantity = p.stock_quantity - 5
CREATE (o:N3DemoOrder {code: 'ORD-001', user_id: 102, total_money: 50000})
CREATE (o)-[:CONTAINS {quantity: 5, price: 10000}]->(p);

// Đối chiếu sau Thực nghiệm 2:
// Kiểm tra lại sản phẩm: Tồn kho VẪN LÀ 7 (không hề bị trừ xuống 2)!
MATCH (p:N3DemoProduct {id: 1}) RETURN p.name, p.stock_quantity;


// ============================================================================
// THỰC NGHIỆM 3: HỦY ĐƠN HÀNG VÀ HOÀN LẠI TỒN KHO TRÊN GRAPH
// Mô phỏng: Đơn hàng 'ORD-001' bị hủy -> Cập nhật status='cancelled' và cộng lại 3 cái vào kho
// ============================================================================

MATCH (o:N3DemoOrder {code: 'ORD-001'})-[r:CONTAINS]->(p:N3DemoProduct)
WHERE o.status = 'pending'
SET o.status = 'cancelled'
SET p.stock_quantity = p.stock_quantity + r.quantity
RETURN o.code AS order_code, o.status AS new_status, p.stock_quantity AS restored_stock;

// Kiểm tra lại: Trạng thái đơn = 'cancelled', tồn kho đã được hoàn về 10!
MATCH (o:N3DemoOrder {code: 'ORD-001'})-[r:CONTAINS]->(p:N3DemoProduct)
RETURN o.code, o.status, p.stock_quantity;

// Dọn dẹp sau demo:
// MATCH (p:N3DemoProduct) DETACH DELETE p;
// MATCH (o:N3DemoOrder) DETACH DELETE o;
// DROP CONSTRAINT n3_order_code_unique IF EXISTS;
