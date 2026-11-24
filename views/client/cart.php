<?php include './views/layouts/header_client.php'; ?>

<div class="container mt-5">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2><i class="fas fa-shopping-cart text-success me-2"></i>Giỏ hàng của bạn</h2>
        <a href="index.php?controller=product" class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-arrow-left me-1"></i> Tiếp tục mua sắm
        </a>
    </div>

    <?php if (empty($cart)): ?>
        <div class="alert alert-warning text-center py-5">
            <h4 class="alert-heading">Giỏ hàng của bạn đang trống!</h4>
            <p>Hãy khám phá thêm các sản phẩm thân thiện với môi trường của The Greenmart.</p>
            <a href="index.php?controller=product" class="btn btn-success mt-2">Mua sắm ngay</a>
        </div>
    <?php else: ?>
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 80px;">Ảnh</th>
                                <th>Tên sản phẩm</th>
                                <th style="width: 130px;">Giá</th>
                                <th style="width: 220px;" class="text-center">Số lượng</th>
                                <th style="width: 150px;" class="text-end">Thành tiền</th>
                                <th style="width: 80px;" class="text-center">Xóa</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $total = 0;
                            $hasOutOfStock = false;
                            foreach ($cart as $id => $item): 
                                $subtotal = $item['price'] * $item['quantity'];
                                $total += $subtotal;
                                $stock = $item['stock_quantity'] ?? 0;
                                $isOutOfStock = ($stock <= 0);
                                $isExceeded = ($item['quantity'] > $stock);
                                if ($isOutOfStock || $isExceeded) {
                                    $hasOutOfStock = true;
                                }
                            ?>
                            <tr class="<?php echo ($isOutOfStock || $isExceeded) ? 'table-danger' : ''; ?>">
                                <td>
                                    <img src="./assets/uploads/<?php echo htmlspecialchars($item['image']); ?>" width="60" height="60" class="rounded object-fit-cover" alt="<?php echo htmlspecialchars($item['name']); ?>">
                                </td>
                                <td>
                                    <a href="index.php?controller=product&action=detail&id=<?php echo $id; ?>" class="fw-bold text-dark text-decoration-none">
                                        <?php echo htmlspecialchars($item['name']); ?>
                                    </a>
                                    <?php if ($isOutOfStock): ?>
                                        <span class="badge bg-danger ms-2"><i class="fas fa-times-circle me-1"></i>Hết hàng</span>
                                    <?php elseif ($isExceeded): ?>
                                        <span class="badge bg-danger ms-2"><i class="fas fa-exclamation-triangle me-1"></i>Vượt quá tồn kho (Kho còn: <?php echo $stock; ?>)</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo number_format($item['price']); ?> đ</td>
                                <td class="text-center">
                                    <form action="index.php?controller=cart&action=update" method="POST" class="d-inline-flex align-items-center justify-content-center">
                                        <input type="hidden" name="id" value="<?php echo $id; ?>">
                                        <input type="hidden" name="type" value="set">
                                        
                                        <a href="index.php?controller=cart&action=update&id=<?php echo $id; ?>&type=decrease" class="btn btn-sm btn-outline-secondary" title="Giảm 1">-</a>
                                        
                                        <input type="number" name="quantity" value="<?php echo (int)$item['quantity']; ?>" 
                                               min="1" 
                                               class="form-control form-control-sm text-center mx-1 fw-bold <?php echo $isExceeded ? 'border-danger text-danger bg-white' : ''; ?>" style="width: 75px;"
                                               title="Gõ số lượng rồi nhấn Enter"
                                               onchange="this.form.submit()">
                                               
                                        <a href="index.php?controller=cart&action=update&id=<?php echo $id; ?>&type=increase" 
                                           class="btn btn-sm btn-outline-secondary" 
                                           title="Tăng 1">+</a>
                                    </form>
                                    <small class="d-block mt-1">
                                        <?php if ($stock > 0): ?>
                                            <span class="text-muted">(Kho còn: <strong class="<?php echo $isExceeded ? 'text-danger' : 'text-success'; ?>"><?php echo $stock; ?></strong> cái)</span>
                                        <?php else: ?>
                                            <span class="text-danger fw-bold">Kho: 0</span>
                                        <?php endif; ?>
                                    </small>
                                </td>
                                <td class="text-end fw-bold text-success">
                                    <?php echo number_format($subtotal); ?> đ
                                </td>
                                <td class="text-center">
                                    <a href="index.php?controller=cart&action=delete&id=<?php echo $id; ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Xóa sản phẩm này khỏi giỏ hàng?')" title="Xóa">
                                        <i class="fas fa-trash"></i>
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light">
                            <tr>
                                <td colspan="4" class="text-end fw-bold fs-5">Tổng cộng:</td>
                                <td colspan="2" class="fw-bold text-danger fs-5 text-end pe-4"><?php echo number_format($total); ?> đ</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <?php if ($hasOutOfStock): ?>
            <div class="alert alert-danger d-flex align-items-center mb-4 shadow-sm border-danger">
                <i class="fas fa-exclamation-triangle fa-2x me-3 text-danger"></i>
                <div>
                    <strong>Lưu ý:</strong> Một số sản phẩm bạn chọn vượt quá số lượng còn trong kho hoặc đã hết hàng. Vui lòng điều chỉnh lại số lượng trước khi thanh toán.
                </div>
            </div>
        <?php endif; ?>

        <div class="d-flex justify-content-between align-items-center mb-5">
            <a href="index.php?controller=product" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left me-1"></i> Tiếp tục mua sắm
            </a>
            <?php if ($hasOutOfStock): ?>
                <button type="button" class="btn btn-secondary btn-lg px-4" disabled title="Vui lòng điều chỉnh số lượng trước khi thanh toán">
                    <i class="fas fa-credit-card me-2"></i> Tiến hành Thanh Toán
                </button>
            <?php else: ?>
                <a href="index.php?controller=cart&action=checkout" class="btn btn-success btn-lg px-4">
                    <i class="fas fa-credit-card me-2"></i> Tiến hành Thanh Toán
                </a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?php include './views/layouts/footer_client.php'; ?>
