<?php
require_once 'BaseModel.php';

class OrderModel extends BaseModel {
    private $lastError = null;

    public function getLastError() {
        return $this->lastError;
    }

    public const STATUS_LABELS = [
        'pending' => 'Chờ xử lý',
        'processing' => 'Đang xử lý',
        'completed' => 'Hoàn thành',
        'cancelled' => 'Đã hủy'
    ];

    public function getCustomerOrders($userId) {
        return $this->query(
            'SELECT id, total_money, status, created_at
             FROM orders WHERE user_id = :user_id ORDER BY created_at DESC, id DESC',
            ['user_id' => $userId]
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getCustomerOrder($userId, $orderId) {
        return $this->query(
            'SELECT id, total_money, status, created_at
             FROM orders WHERE id = :order_id AND user_id = :user_id',
            ['order_id' => $orderId, 'user_id' => $userId]
        )->fetch(PDO::FETCH_ASSOC);
    }

    public function getCustomerOrderItems($userId, $orderId) {
        return $this->query(
            'SELECT p.name, d.price, d.quantity
             FROM orders o
             JOIN order_details d ON d.order_id = o.id
             LEFT JOIN products p ON p.id = d.product_id
             WHERE o.id = :order_id AND o.user_id = :user_id ORDER BY d.id',
            ['order_id' => $orderId, 'user_id' => $userId]
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getSalesReport($fromDate, $toDate) {
        $where = "o.status = 'completed'";
        $params = [];
        if ($fromDate !== '') {
            $where .= ' AND o.created_at >= :from_date';
            $params['from_date'] = $fromDate;
        }
        if ($toDate !== '') {
            $where .= ' AND o.created_at <= :to_date';
            $params['to_date'] = $toDate . ' 23:59:59';
        }

        $summary = $this->query(
            "SELECT COALESCE(SUM(o.total_money), 0) AS revenue, COUNT(*) AS completed_orders
             FROM orders o WHERE $where",
            $params
        )->fetch(PDO::FETCH_ASSOC);
        $summary['best_sellers'] = $this->query(
            "SELECT p.id, p.name, SUM(d.quantity) AS units_sold, SUM(d.price * d.quantity) AS revenue
             FROM orders o
             JOIN order_details d ON d.order_id = o.id
             JOIN products p ON p.id = d.product_id
             WHERE $where
             GROUP BY p.id, p.name
             ORDER BY units_sold DESC, p.id ASC LIMIT 10",
            $params
        )->fetchAll(PDO::FETCH_ASSOC);

        return $summary;
    }

    /**
     * Lấy danh sách sản phẩm chưa từng có đơn hàng (Truy vấn Subquery NOT EXISTS - Chuẩn Q07)
     */
    public function getUnsoldProducts($limit = 10) {
        $sql = "SELECT p.id, p.name, p.price, p.stock_quantity, p.image
                FROM products p
                WHERE NOT EXISTS (
                    SELECT 1 
                    FROM order_details od 
                    WHERE od.product_id = p.id
                )
                ORDER BY p.id ASC 
                LIMIT :limit";
        $stmt = $this->conn->prepare($sql);
        $stmt->bindValue(':limit', (int)$limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function createOrder($user_id, $total_money, $cart_items) {
        try {
            // 1. Bắt đầu transaction (Khóa DB lại để xử lý)
            $this->conn->beginTransaction();

            // 2. Thêm vào bảng orders trước
            $sqlOrder = "INSERT INTO orders (user_id, total_money) VALUES (:user_id, :total_money)";
            $stmt = $this->conn->prepare($sqlOrder);
            $stmt->execute(['user_id' => $user_id, 'total_money' => $total_money]);
            
            // Lấy ID của đơn hàng vừa tạo
            $order_id = $this->conn->lastInsertId();

            // 3. Thêm từng sản phẩm vào bảng order_details
            $sqlDetail = "INSERT INTO order_details (order_id, product_id, price, quantity) 
                          VALUES (:order_id, :product_id, :price, :quantity)";
            $stmtDetail = $this->conn->prepare($sqlDetail);

            // Câu lệnh trừ tồn kho có ràng buộc kiểm tra số lượng
            $sqlDeductStock = "UPDATE products SET stock_quantity = stock_quantity - :quantity 
                               WHERE id = :product_id AND stock_quantity >= :quantity";
            $stmtDeductStock = $this->conn->prepare($sqlDeductStock);

            foreach ($cart_items as $item) {
                // 3.1 Trừ số lượng tồn kho
                $stmtDeductStock->execute([
                    'quantity'   => $item['quantity'],
                    'product_id' => $item['id']
                ]);

                // Nếu số dòng bị ảnh hưởng = 0 nghĩa là tồn kho không đủ!
                if ($stmtDeductStock->rowCount() === 0) {
                    $prodName = $item['name'] ?? ('ID #' . $item['id']);
                    throw new Exception("Sản phẩm '{$prodName}' đã hết hàng hoặc không đủ số lượng tồn kho để đặt!");
                }

                // 3.2 Lưu chi tiết đơn hàng
                $stmtDetail->execute([
                    'order_id'   => $order_id,
                    'product_id' => $item['id'],
                    'price'      => $item['price'],
                    'quantity'   => $item['quantity']
                ]);
            }

            // 4. Nếu mọi thứ OK -> Lưu chính thức (Commit)
            $this->conn->commit();
            return $order_id;

        } catch (Exception $e) {
            // 5. Nếu có lỗi -> Hủy toàn bộ (Rollback)
            $this->conn->rollBack();
            $this->lastError = $e->getMessage();
            return false;
        }
    }

    /**
     * Hủy đơn hàng và hoàn lại số lượng tồn kho (Transaction ACID - N3)
     */
    public function cancelOrder($orderId, $userId = null) {
        try {
            $this->conn->beginTransaction();

            // 1. Kiểm tra đơn hàng có tồn tại và đang ở trạng thái có thể hủy
            $sql = "SELECT id, user_id, status FROM orders WHERE id = :id FOR UPDATE";
            $stmt = $this->conn->prepare($sql);
            $stmt->execute(['id' => $orderId]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                throw new Exception("Đơn hàng không tồn tại!");
            }

            if ($userId !== null && $order['user_id'] != $userId) {
                throw new Exception("Bạn không có quyền hủy đơn hàng này!");
            }

            if ($order['status'] === 'cancelled') {
                throw new Exception("Đơn hàng này đã bị hủy trước đó!");
            }

            if ($order['status'] === 'completed') {
                throw new Exception("Đơn hàng đã hoàn thành, không thể hủy!");
            }

            // 2. Cập nhật trạng thái đơn hàng sang 'cancelled'
            $stmtUpdate = $this->conn->prepare("UPDATE orders SET status = 'cancelled' WHERE id = :id");
            $stmtUpdate->execute(['id' => $orderId]);

            // 3. Lấy danh sách sản phẩm trong đơn và hoàn tồn kho
            $stmtItems = $this->conn->prepare("SELECT product_id, quantity FROM order_details WHERE order_id = :id");
            $stmtItems->execute(['id' => $orderId]);
            $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

            $stmtRestock = $this->conn->prepare("UPDATE products SET stock_quantity = stock_quantity + :quantity WHERE id = :product_id");
            foreach ($items as $item) {
                $stmtRestock->execute([
                    'quantity'   => $item['quantity'],
                    'product_id' => $item['product_id']
                ]);
            }

            // 4. Commit transaction hoàn tất
            $this->conn->commit();
            return true;

        } catch (Exception $e) {
            $this->conn->rollBack();
            $this->lastError = $e->getMessage();
            return false;
        }
    }
}
?>
