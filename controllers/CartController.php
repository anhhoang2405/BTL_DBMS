<?php
require_once './models/ProductModel.php';
require_once './models/OrderModel.php';

class CartController extends BaseController {
    private $productModel;
    private $orderModel;

    public function __construct() {
        $this->productModel = new ProductModel();
        $this->orderModel = new OrderModel();
    }

    // 1. Xem giỏ hàng
    public function index() {
        $cart = isset($_SESSION['cart']) ? $_SESSION['cart'] : [];
        
        // Cập nhật số lượng tồn kho mới nhất từ CSDL cho các sản phẩm trong giỏ
        foreach ($cart as $id => &$item) {
            $product = $this->productModel->find('products', $id);
            if ($product) {
                $item['stock_quantity'] = (int)($product['stock_quantity'] ?? 0);
            } else {
                $item['stock_quantity'] = 0;
            }
        }
        unset($item);
        $_SESSION['cart'] = $cart;

        $this->view('client/cart', ['cart' => $cart]);
    }

    // 2. Thêm sản phẩm vào giỏ
    public function add() {
        $id = (int)($_GET['id'] ?? 0);
        $product = $this->productModel->find('products', $id);

        if (!$product) {
            echo "<script>alert('Sản phẩm không tồn tại!'); window.history.back();</script>";
            return;
        }

        $stock = (int)($product['stock_quantity'] ?? 0);
        if ($stock <= 0) {
            echo "<script>alert('Sản phẩm \"" . addslashes($product['name']) . "\" tạm thời đã hết hàng!'); window.history.back();</script>";
            return;
        }

        if (!isset($_SESSION['cart'][$id])) {
            $_SESSION['cart'][$id] = [
                'id' => $product['id'],
                'name' => $product['name'],
                'image' => $product['image'],
                'price' => $product['price'],
                'quantity' => 1,
                'stock_quantity' => $stock
            ];
        } else {
            $_SESSION['cart'][$id]['quantity']++;
            $_SESSION['cart'][$id]['stock_quantity'] = $stock;
        }

        header("Location: index.php?controller=cart&action=index");
        exit();
    }

    // 3. Xóa sản phẩm khỏi giỏ
    public function delete() {
        $id = (int)($_GET['id'] ?? 0);
        if (isset($_SESSION['cart'][$id])) {
            unset($_SESSION['cart'][$id]);
        }
        header("Location: index.php?controller=cart&action=index");
        exit();
    }

    // 4. Cập nhật số lượng (Hỗ trợ cả bấm nút +/- và nhập số lượng trực tiếp)
    public function update() {
        $id = (int)($_REQUEST['id'] ?? 0);
        $type = $_REQUEST['type'] ?? null;
        $inputQty = isset($_REQUEST['quantity']) ? (int)$_REQUEST['quantity'] : null;

        if (isset($_SESSION['cart'][$id])) {
            $product = $this->productModel->find('products', $id);
            $stock = $product ? (int)($product['stock_quantity'] ?? 0) : 0;
            $_SESSION['cart'][$id]['stock_quantity'] = $stock;

            if ($type === 'set' || $inputQty !== null) {
                // Nhập số lượng trực tiếp trong ô input
                if ($inputQty <= 0) {
                    unset($_SESSION['cart'][$id]);
                } else {
                    // Giữ nguyên số lượng người dùng vừa nhập để trang giỏ hàng hiển thị cảnh báo nếu vượt tồn kho
                    $_SESSION['cart'][$id]['quantity'] = $inputQty;
                }
            } elseif ($type == 'increase') {
                $_SESSION['cart'][$id]['quantity']++;
            } elseif ($type == 'decrease') {
                if ($_SESSION['cart'][$id]['quantity'] > 1) {
                    $_SESSION['cart'][$id]['quantity']--;
                } else {
                    unset($_SESSION['cart'][$id]);
                }
            }
        }
        header("Location: index.php?controller=cart&action=index");
        exit();
    }

    // 5. Thanh toán (Checkout)
    public function checkout() {
        // Kiểm tra đăng nhập
        if (!isset($_SESSION['user'])) {
            echo "<script>alert('Bạn cần đăng nhập để thanh toán!'); window.location.href='index.php?controller=auth&action=login';</script>";
            return;
        }

        $cart = isset($_SESSION['cart']) ? $_SESSION['cart'] : [];
        if (empty($cart)) {
            header("Location: index.php");
            exit();
        }

        // Kiểm tra tồn kho và cập nhật giá mới nhất từ CSDL trước khi gửi đơn
        foreach ($cart as $id => $item) {
            $product = $this->productModel->find('products', $id);
            if (!$product) {
                echo "<script>alert('Sản phẩm \"" . addslashes($item['name']) . "\" không tồn tại!'); window.location.href='index.php?controller=cart&action=index';</script>";
                return;
            }

            // Đồng bộ lại giá mới nhất từ Database
            $cart[$id]['price'] = (int)$product['price'];

            $stock = (int)($product['stock_quantity'] ?? 0);
            if ($stock <= 0) {
                echo "<script>alert('Sản phẩm \"" . addslashes($item['name']) . "\" đã hết hàng! Vui lòng xóa hoặc chọn sản phẩm khác.'); window.location.href='index.php?controller=cart&action=index';</script>";
                return;
            }
            if ($item['quantity'] > $stock) {
                echo "<script>alert('Sản phẩm \"" . addslashes($item['name']) . "\" chỉ còn " . $stock . " cái trong kho (bạn đang đặt " . $item['quantity'] . " cái). Vui lòng điều chỉnh lại!'); window.location.href='index.php?controller=cart&action=index';</script>";
                return;
            }
        }
        $_SESSION['cart'] = $cart;

        // Tính tổng tiền
        $total_money = 0;
        foreach ($cart as $item) {
            $total_money += $item['price'] * $item['quantity'];
        }

        // Gọi Model để lưu đơn hàng
        $user_id = $_SESSION['user']['id'];
        $order_id = $this->orderModel->createOrder($user_id, $total_money, $cart);

        if ($order_id) {
            unset($_SESSION['cart']); // Xóa giỏ hàng sau khi mua thành công
            echo "<script>alert('Đặt hàng thành công! Mã đơn: #" . $order_id . "'); window.location.href='index.php?controller=order';</script>";
        } else {
            $errorMsg = $this->orderModel->getLastError() ?: 'Lỗi hệ thống hoặc tồn kho không đủ, vui lòng kiểm tra lại giỏ hàng!';
            echo "<script>alert('" . addslashes($errorMsg) . "'); window.location.href='index.php?controller=cart&action=index';</script>";
        }
    }
}
?>
