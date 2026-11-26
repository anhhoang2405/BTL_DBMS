// ============================================================================
// S06: BACKUP & RECOVERY (SAO LƯU VÀ PHỤC HỒI DỮ LIỆU)
// 02: KỊCH BẢN MÔ PHỎNG SỰ CỐ & ĐỐI CHỨNG TRÊN NEO4J (5.000 NODES)
//
// Lưu ý kiến trúc:
//   - Neo4j Community Edition sử dụng `neo4j-admin database dump` (Physical/Store-level
//     Binary Snapshot) ở chế độ OFFLINE (phải STOP DBMS trước khi dump/load).
//   - Script Cypher này tạo 5.000 node đối xứng với MySQL, mô phỏng sự cố xóa đồ thị,
//     và đối chiếu kết quả trước/sau khi chạy lệnh `neo4j-admin database load`.
// ============================================================================

// 1. Dọn dữ liệu cũ (tránh nhân đôi nếu chạy lại nhiều lần) và tạo 5.000 node kiểm chứng
MATCH (p:S06_RecoveryProduct)
DETACH DELETE p;

UNWIND range(1, 5000) AS i
CREATE (:S06_RecoveryProduct {
    id: i,
    name: 'Sản phẩm Neo4j #' + i,
    price: 10000 + (i % 200) * 1000
});

// Kiểm tra Checksum trước khi Backup (Kỳ vọng: 5000 nodes)
MATCH (p:S06_RecoveryProduct)
RETURN count(p) AS total_nodes, sum(p.price) AS total_value;

// ----------------------------------------------------------------------------
// 2. THỰC THI BACKUP TỪ TERMINAL / NEO4J DESKTOP CLI (NGOÀI CYPHER BROWSER):
//    Bước A: STOP DBMS trên Neo4j Desktop (hoặc chạy `STOP DATABASE neo4j;` trên Enterprise).
//    Bước B: Chạy lệnh Physical Dump:
//       mkdir C:\backup\neo4j_s06
//       neo4j-admin database dump neo4j --to-path=C:\backup\neo4j_s06
//       -> Tạo ra file nhị phân nén: C:\backup\neo4j_s06\neo4j.dump
//    Bước C: START lại DBMS (hoặc `START DATABASE neo4j;`) để chuẩn bị chạy Bước 3.
// ----------------------------------------------------------------------------

// 3. Mô phỏng sự cố thảm họa (chạy khi DBMS đã Start lại): Xóa toàn bộ dữ liệu kiểm chứng
MATCH (p:S06_RecoveryProduct)
DETACH DELETE p;

// Kiểm tra sau sự cố (Kết quả = 0 node)
MATCH (p:S06_RecoveryProduct)
RETURN count(p) AS nodes_after_disaster;

// ----------------------------------------------------------------------------
// 4. THỰC THI KHÔI PHỤC TỪ TERMINAL / NEO4J DESKTOP CLI:
//    Bước A: BẮT BUỘC STOP DBMS trước khi load (nếu quên Stop sẽ báo lỗi file đang bị khóa).
//    Bước B: Chạy lệnh nạp lại file nhị phân `.dump`:
//       neo4j-admin database load neo4j --from-path=C:\backup\neo4j_s06 --overwrite-destination=true
//    Bước C: START lại DBMS để chuẩn bị kiểm chứng ở Bước 5.
// ----------------------------------------------------------------------------

// 5. Kiểm chứng lại Checksum sau khi Restore (Kỳ vọng: 5000 nodes, khớp hoàn toàn Bước 1)
MATCH (p:S06_RecoveryProduct)
RETURN count(p) AS restored_nodes, sum(p.price) AS restored_value;

// Dọn dẹp sau demo (tùy chọn)
// MATCH (p:S06_RecoveryProduct) DELETE p;
