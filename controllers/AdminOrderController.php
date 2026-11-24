<?php
require_once './models/OrderModel.php';

class AdminOrderController extends BaseController {
    private $model;
    private $orderModel;

    public function __construct() {
        $this->checkAdmin();
        $this->model = new BaseModel();
        $this->orderModel = new OrderModel();
    }

    // Danh sách đơn hàng
    public function index() {
        // Lấy đơn hàng kèm tên người mua (JOIN bảng users)
        $sql = "SELECT orders.*, users.full_name, users.email 
                FROM orders 
                JOIN users ON orders.user_id = users.id 
                ORDER BY orders.created_at DESC";
        $orders = $this->model->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        
        $this->view('admin/orders/index', ['orders' => $orders]);
    }

    // Xem chi tiết đơn hàng
    public function detail() {
        $id = $_GET['id'];
        
        // 1. Lấy thông tin chung đơn hàng
        $sqlOrder = "SELECT orders.*, users.full_name, users.email, users.id as user_id
                     FROM orders 
                     JOIN users ON orders.user_id = users.id 
                     WHERE orders.id = :id";
        $order = $this->model->query($sqlOrder, ['id' => $id])->fetch(PDO::FETCH_ASSOC);

        // 2. Lấy chi tiết sản phẩm trong đơn (JOIN products)
        $sqlDetails = "SELECT od.*, p.name, p.image 
                       FROM order_details od 
                       JOIN products p ON od.product_id = p.id 
                       WHERE od.order_id = :id";
        $details = $this->model->query($sqlDetails, ['id' => $id])->fetchAll(PDO::FETCH_ASSOC);

        $this->view('admin/orders/detail', ['order' => $order, 'details' => $details]);
    }

    // Cập nhật trạng thái (Pending -> Completed, Cancelled...)
    public function updateStatus() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            $id = (int)$_POST['order_id'];
            $newStatus = $_POST['status'] ?? '';
            
            // Lấy trạng thái hiện tại của đơn hàng
            $currentOrder = $this->model->query("SELECT status FROM orders WHERE id = :id", ['id' => $id])->fetch(PDO::FETCH_ASSOC);
            if (!$currentOrder) {
                echo "<script>alert('Đơn hàng không tồn tại!'); window.location.href='index.php?controller=adminOrder&action=index';</script>";
                return;
            }

            $currentStatus = $currentOrder['status'];

            // Chặn không cho đổi trạng thái đơn hàng một khi đã bị cancelled (vì tồn kho đã được hoàn)
            if ($currentStatus === 'cancelled') {
                echo "<script>alert('Đơn hàng đã bị hủy và hoàn tồn kho, không thể chuyển sang trạng thái khác!'); window.location.href='index.php?controller=adminOrder&action=detail&id=$id';</script>";
                return;
            }

            if ($newStatus === 'cancelled') {
                // Hủy đơn qua Transaction hoàn tồn kho và kiểm tra kết quả
                $success = $this->orderModel->cancelOrder($id);
                if (!$success) {
                    $err = $this->orderModel->getLastError() ?: 'Không thể hủy đơn hàng này!';
                    echo "<script>alert('Lỗi: " . addslashes($err) . "'); window.location.href='index.php?controller=adminOrder&action=detail&id=$id';</script>";
                    return;
                }
            } else {
                $sql = "UPDATE orders SET status = :status WHERE id = :id";
                $this->model->query($sql, ['status' => $newStatus, 'id' => $id]);
            }
            
            header("Location: index.php?controller=adminOrder&action=detail&id=$id");
            exit();
        }
    }
}
?>