<?php include './views/layouts/header_client.php'; ?>

<section class="container my-4">
    <h1 class="h3 mb-3">Đơn hàng của tôi</h1>
    <?php if (!$orders): ?>
        <p>Bạn chưa có đơn hàng.</p>
        <a class="btn btn-green" href="index.php?controller=product">Đến cửa hàng</a>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>Mã đơn</th>
                        <th>Ngày đặt</th>
                        <th>Trạng thái</th>
                        <th class="text-end">Tổng tiền</th>
                        <th class="text-center">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orders as $order): ?>
                    <tr>
                        <td><a href="index.php?controller=order&amp;action=detail&amp;id=<?= (int) $order['id'] ?>" class="fw-bold">#<?= (int) $order['id'] ?></a></td>
                        <td><?= htmlspecialchars($order['created_at']) ?></td>
                        <td>
                            <?php 
                                $statusClass = match($order['status']) {
                                    'completed' => 'bg-success',
                                    'cancelled' => 'bg-danger',
                                    'processing' => 'bg-info text-dark',
                                    default => 'bg-warning text-dark'
                                };
                            ?>
                            <span class="badge <?= $statusClass ?>"><?= htmlspecialchars($statusLabels[$order['status']] ?? 'Chưa xác định') ?></span>
                        </td>
                        <td class="text-end fw-bold text-success"><?= number_format($order['total_money'], 0, ',', '.') ?> đ</td>
                        <td class="text-center">
                            <a href="index.php?controller=order&amp;action=detail&amp;id=<?= (int) $order['id'] ?>" class="btn btn-sm btn-outline-secondary me-1">Chi tiết</a>
                            <?php if ($order['status'] === 'pending'): ?>
                                <a href="index.php?controller=order&amp;action=cancel&amp;id=<?= (int) $order['id'] ?>" 
                                   class="btn btn-sm btn-outline-danger" 
                                   onclick="return confirm('Bạn có chắc muốn hủy đơn hàng #<?= (int) $order['id'] ?>? Hàng sẽ được hoàn lại vào kho.')">
                                    Hủy đơn
                                </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php include './views/layouts/footer_client.php'; ?>
