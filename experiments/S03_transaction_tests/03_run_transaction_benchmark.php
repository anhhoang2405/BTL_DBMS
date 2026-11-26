<?php
/**
 * ============================================================================
 * CHUYÊN ĐỀ S03: XỬ LÝ GIAO DỊCH (TRANSACTION MANAGEMENT - ACID)
 * SCRIPT CHẠY TỰ ĐỘNG KIỂM CHỨNG & ĐO HIỆU NĂNG ĐỐI CHỨNG: MySQL vs Neo4j
 *
 * [CÁCH CHẠY TERMINAL]:
 *   C:\xampp\php\php.exe experiments/S03_transaction_tests/03_run_transaction_benchmark.php
 *   C:\xampp\php\php.exe experiments/S03_transaction_tests/03_run_transaction_benchmark.php --runs=30

 */

// 1. Nạp cấu hình .env (giống chuẩn nhóm trong config/database.php & S05)
$envFile = __DIR__ . '/../../.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || strpos($trimmed, '#') === 0) continue;
        $parts = explode('=', $trimmed, 2);
        if (count($parts) === 2) {
            putenv(trim($parts[0]) . '=' . trim($parts[1]));
        }
    }
}

$runs = 30;
$warmup = 5;
foreach ($argv as $arg) {
    if (preg_match('/^--runs=(\d+)$/', $arg, $m)) {
        $runs = max(5, (int)$m[1]);
    } elseif (preg_match('/^--warmup=(\d+)$/', $arg, $m)) {
        $warmup = max(0, (int)$m[1]);
    }
}

$mysqlHost = getenv('DB_HOST') ?: '127.0.0.1:3306';
$mysqlUser = getenv('DB_USER') ?: 'root';
$mysqlPass = (getenv('DB_PASS') !== false) ? getenv('DB_PASS') : '';
$demoDb    = 'greenmart_n3_transaction_demo';

$neoHost = getenv('NEO4J_HOST') ?: '127.0.0.1';
$neoPort = getenv('NEO4J_PORT') ?: '7474';
$neoUser = getenv('NEO4J_USER') ?: 'neo4j';
$neoPass = (getenv('NEO4J_PASS') !== false) ? getenv('NEO4J_PASS') : 'password123';

// ============================================================================
// HÀM HỖ TRỢ THỐNG KÊ (MIN / AVG / MEDIAN / P95 / MAX)
// ============================================================================
function calcStats(array $samples): array {
    sort($samples, SORT_NUMERIC);
    $n = count($samples);
    if ($n === 0) {
        return ['runs' => 0, 'min' => 0, 'avg' => 0, 'median' => 0, 'p95' => 0, 'max' => 0];
    }
    $mid = intdiv($n, 2);
    $median = ($n % 2 === 0) ? (($samples[$mid - 1] + $samples[$mid]) / 2.0) : $samples[$mid];
    $p95Idx = (int)ceil(0.95 * $n) - 1;
    $p95Idx = max(0, min($n - 1, $p95Idx));

    return [
        'runs'   => $n,
        'min'    => round($samples[0], 3),
        'avg'    => round(array_sum($samples) / $n, 3),
        'median' => round($median, 3),
        'p95'    => round($samples[$p95Idx], 3),
        'max'    => round($samples[$n - 1], 3),
    ];
}

// ============================================================================
// CLIENT NEO4J HỖ TRỢ EXPLICIT HTTP TRANSACTION (/db/neo4j/tx)
// ============================================================================
class Neo4jHttpTxClient {
    private string $baseUrl;
    private string $authHeader;

    public function __construct(string $host, string $port, string $user, string $pass) {
        $this->baseUrl = "http://{$host}:{$port}/db/neo4j/tx";
        $this->authHeader = 'Basic ' . base64_encode("{$user}:{$pass}");
    }

    private function request(string $method, string $url, ?array $body = null): array {
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: ' . $this->authHeader,
        ];
        $opts = [
            'http' => [
                'method'        => $method,
                'header'        => implode("\r\n", $headers) . "\r\n",
                'timeout'       => 15,
                'ignore_errors' => true,
            ]
        ];
        if ($body !== null) {
            $opts['http']['content'] = json_encode($body);
        }
        $ctx = stream_context_create($opts);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) {
            return ['ok' => false, 'status' => 0, 'body' => null, 'headers' => [], 'error' => 'Không thể kết nối Neo4j HTTP API'];
        }
        $respHeaders = $http_response_header ?? [];
        $statusCode = 0;
        if (isset($respHeaders[0]) && preg_match('/\s(\d{3})\s/', $respHeaders[0], $m)) {
            $statusCode = (int)$m[1];
        }
        $decoded = json_decode($raw, true);
        $errors = $decoded['errors'] ?? [];
        return [
            'ok'      => ($statusCode >= 200 && $statusCode < 300) && empty($errors),
            'status'  => $statusCode,
            'body'    => $decoded,
            'headers' => $respHeaders,
            'error'   => !empty($errors) ? ($errors[0]['code'] . ': ' . $errors[0]['message']) : '',
        ];
    }

    public function ping(): array {
        return $this->commitSingle('RETURN 1 AS ok');
    }

    public function commitSingle(string $statement, array $params = []): array {
        return $this->request('POST', $this->baseUrl . '/commit', [
            'statements' => [['statement' => $statement, 'parameters' => (object)$params]]
        ]);
    }

    public function begin(): ?string {
        $res = $this->request('POST', $this->baseUrl, ['statements' => []]);
        if (!$res['ok']) return null;
        if (!empty($res['body']['commit'])) {
            return preg_replace('#/commit$#', '', $res['body']['commit']);
        }
        foreach ($res['headers'] as $h) {
            if (stripos($h, 'Location:') === 0) {
                return trim(substr($h, 9));
            }
        }
        return null;
    }

    public function execInTx(string $txUrl, string $statement, array $params = []): array {
        return $this->request('POST', $txUrl, [
            'statements' => [['statement' => $statement, 'parameters' => (object)$params]]
        ]);
    }

    public function commitTx(string $txUrl): array {
        return $this->request('POST', $txUrl . '/commit', ['statements' => []]);
    }

    public function rollbackTx(string $txUrl): array {
        return $this->request('DELETE', $txUrl);
    }
}

// ============================================================================
// PHẦN A: THỰC NGHIỆM & BENCHMARK TRÊN MYSQL (PDO + InnoDB)
// ============================================================================
function runMySqlSuite(string $host, string $user, string $pass, string $demoDb, int $warmup, int $runs): array {
    $report = ['available' => false, 'version' => '', 'tests' => [], 'benchmarks' => []];
    try {
        $pdo = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    } catch (PDOException $e) {
        $report['error'] = $e->getMessage();
        return $report;
    }

    $report['available'] = true;
    $report['version'] = (string)$pdo->query('SELECT VERSION()')->fetchColumn();

    // Khởi tạo DB demo tách biệt
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$demoDb}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `{$demoDb}`");
    $pdo->exec("DROP TABLE IF EXISTS n3_demo_order_details");
    $pdo->exec("DROP TABLE IF EXISTS n3_demo_orders");
    $pdo->exec("DROP TABLE IF EXISTS n3_demo_products");

    $pdo->exec("CREATE TABLE n3_demo_products (
        id INT NOT NULL PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        price INT NOT NULL,
        stock_quantity INT NOT NULL
    ) ENGINE=InnoDB");

    $pdo->exec("CREATE TABLE n3_demo_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_code VARCHAR(64) NOT NULL UNIQUE,
        user_id INT NOT NULL,
        total_money INT NOT NULL,
        status ENUM('pending','processing','completed','cancelled') DEFAULT 'pending',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");

    $pdo->exec("CREATE TABLE n3_demo_order_details (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id INT NOT NULL,
        product_id INT NOT NULL,
        price INT NOT NULL,
        quantity INT NOT NULL,
        CONSTRAINT fk_n3_product FOREIGN KEY (product_id) REFERENCES n3_demo_products(id) ON DELETE CASCADE,
        CONSTRAINT fk_n3_order FOREIGN KEY (order_id) REFERENCES n3_demo_orders(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    $pdo->exec("INSERT INTO n3_demo_products (id, name, price, stock_quantity) VALUES
        (1, 'Ống hút tre thân thiện', 10000, 10),
        (2, 'Bình nước giữ nhiệt tre', 120000, 2)");

    // --- TEST 1: COMMIT ĐẶT HÀNG ---
    $pdo->beginTransaction();
    $p1 = $pdo->query("SELECT price, stock_quantity FROM n3_demo_products WHERE id = 1 FOR UPDATE")->fetch(PDO::FETCH_ASSOC);
    $stmtOrd = $pdo->prepare("INSERT INTO n3_demo_orders (order_code, user_id, total_money) VALUES (:code, :uid, :total)");
    $stmtOrd->execute(['code' => 'ORD-001', 'uid' => 101, 'total' => $p1['price'] * 3]);
    $ordId = $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO n3_demo_order_details (order_id, product_id, price, quantity) VALUES (?, 1, ?, 3)")
        ->execute([$ordId, $p1['price']]);
    $pdo->prepare("UPDATE n3_demo_products SET stock_quantity = stock_quantity - 3 WHERE id = 1 AND stock_quantity >= 3")->execute();
    $pdo->commit();

    $stockAfter1 = (int)$pdo->query("SELECT stock_quantity FROM n3_demo_products WHERE id = 1")->fetchColumn();
    $orderCount1 = (int)$pdo->query("SELECT COUNT(*) FROM n3_demo_orders WHERE order_code = 'ORD-001'")->fetchColumn();
    $report['tests']['case1_commit'] = [
        'pass'   => ($stockAfter1 === 7 && $orderCount1 === 1),
        'detail' => "Tồn kho SP #1: 10 -> {$stockAfter1}, đơn ORD-001 = {$orderCount1}",
    ];

    // --- TEST 2A: ROLLBACK KHI VI PHẠM KHÓA NGOẠI (LỖI THẬT) ---
    $fkError = '';
    try {
        $pdo->beginTransaction();
        $stmtOrd->execute(['code' => 'ORD-FK-FAIL', 'uid' => 102, 'total' => 50000]);
        $failId = $pdo->lastInsertId();
        $pdo->exec("UPDATE n3_demo_products SET stock_quantity = stock_quantity - 5 WHERE id = 1");
        // Cố tình chèn product_id = 9999 gây lỗi Foreign Key thật
        $pdo->prepare("INSERT INTO n3_demo_order_details (order_id, product_id, price, quantity) VALUES (?, 9999, 10000, 5)")
            ->execute([$failId]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $fkError = $e->getMessage();
    }
    $stockAfter2a = (int)$pdo->query("SELECT stock_quantity FROM n3_demo_products WHERE id = 1")->fetchColumn();
    $failOrdCount = (int)$pdo->query("SELECT COUNT(*) FROM n3_demo_orders WHERE order_code = 'ORD-FK-FAIL'")->fetchColumn();
    $report['tests']['case2a_rollback_fk'] = [
        'pass'   => ($stockAfter2a === 7 && $failOrdCount === 0 && $fkError !== ''),
        'detail' => "Tồn kho SP #1 giữ nguyên {$stockAfter2a}, đơn rác = {$failOrdCount}",
        'error'  => $fkError,
    ];

    // --- TEST 2B: ROLLBACK KHI MÓN THỨ 2 HẾT HÀNG (MULTI-ITEM ATOMICITY) ---
    $bizError = '';
    try {
        $pdo->beginTransaction();
        $stmtOrd->execute(['code' => 'ORD-OOS-FAIL', 'uid' => 103, 'total' => 1220000]);
        $failId2 = $pdo->lastInsertId();
        // Món 1 (SP #1, mua 2): đủ hàng -> trừ tạm
        $u1 = $pdo->prepare("UPDATE n3_demo_products SET stock_quantity = stock_quantity - 2 WHERE id = 1 AND stock_quantity >= 2");
        $u1->execute();
        $pdo->prepare("INSERT INTO n3_demo_order_details (order_id, product_id, price, quantity) VALUES (?, 1, 10000, 2)")
            ->execute([$failId2]);
        // Món 2 (SP #2, kho còn 2 nhưng mua 10): thiếu hàng -> throw Exception
        $u2 = $pdo->prepare("UPDATE n3_demo_products SET stock_quantity = stock_quantity - 10 WHERE id = 2 AND stock_quantity >= 10");
        $u2->execute();
        if ($u2->rowCount() === 0) {
            throw new Exception("SP #2 không đủ tồn kho (còn 2, đặt 10)");
        }
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $bizError = $e->getMessage();
    }
    $stock1After2b = (int)$pdo->query("SELECT stock_quantity FROM n3_demo_products WHERE id = 1")->fetchColumn();
    $stock2After2b = (int)$pdo->query("SELECT stock_quantity FROM n3_demo_products WHERE id = 2")->fetchColumn();
    $oosCount = (int)$pdo->query("SELECT COUNT(*) FROM n3_demo_orders WHERE order_code = 'ORD-OOS-FAIL'")->fetchColumn();
    $report['tests']['case2b_rollback_oos'] = [
        'pass'   => ($stock1After2b === 7 && $stock2After2b === 2 && $oosCount === 0),
        'detail' => "SP #1 vẫn = {$stock1After2b}, SP #2 vẫn = {$stock2After2b}, đơn rác = {$oosCount} ({$bizError})",
    ];

    // --- TEST 3: HỦY ĐƠN & HOÀN TỒN KHO ĐÚNG 1 LẦN ---
    $cancelFn = function (string $code) use ($pdo): bool {
        try {
            $pdo->beginTransaction();
            $st = $pdo->prepare("SELECT id, status FROM n3_demo_orders WHERE order_code = ? FOR UPDATE");
            $st->execute([$code]);
            $o = $st->fetch(PDO::FETCH_ASSOC);
            if (!$o || $o['status'] !== 'pending') {
                $pdo->rollBack();
                return false;
            }
            $pdo->prepare("UPDATE n3_demo_orders SET status = 'cancelled' WHERE id = ?")->execute([$o['id']]);
            $items = $pdo->prepare("SELECT product_id, quantity FROM n3_demo_order_details WHERE order_id = ? ORDER BY product_id ASC");
            $items->execute([$o['id']]);
            $restock = $pdo->prepare("UPDATE n3_demo_products SET stock_quantity = stock_quantity + ? WHERE id = ?");
            foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $it) {
                $restock->execute([$it['quantity'], $it['product_id']]);
            }
            $pdo->commit();
            return true;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            return false;
        }
    };

    $firstCancel  = $cancelFn('ORD-001');
    $secondCancel = $cancelFn('ORD-001'); // Lần 2 phải bị chặn!
    $stockAfter3  = (int)$pdo->query("SELECT stock_quantity FROM n3_demo_products WHERE id = 1")->fetchColumn();
    $statusAfter3 = (string)$pdo->query("SELECT status FROM n3_demo_orders WHERE order_code = 'ORD-001'")->fetchColumn();
    $report['tests']['case3_cancel_once'] = [
        'pass'   => ($firstCancel === true && $secondCancel === false && $stockAfter3 === 10 && $statusAfter3 === 'cancelled'),
        'detail' => "Hủy lần 1=" . ($firstCancel ? 'OK' : 'FAIL') . ", lần 2=" . ($secondCancel ? 'OK(LỖI)' : 'CHẶN') . ", status={$statusAfter3}, kho về {$stockAfter3}",
    ];

    // --- BENCHMARK (WARMUP + N RUNS) ---
    $pdo->exec("UPDATE n3_demo_products SET stock_quantity = 100000 WHERE id = 1");
    $commitTimes = [];
    $rollbackTimes = [];
    $cancelTimes = [];

    $totalIters = $warmup + $runs;
    for ($i = 1; $i <= $totalIters; $i++) {
        $code = "BM-ORD-{$i}";

        // 1) Benchmark TX-COMMIT
        $t0 = hrtime(true);
        $pdo->beginTransaction();
        $pdo->prepare("SELECT stock_quantity FROM n3_demo_products WHERE id = 1 FOR UPDATE")->execute();
        $stmtOrd->execute(['code' => $code, 'uid' => 200, 'total' => 10000]);
        $bmId = $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO n3_demo_order_details (order_id, product_id, price, quantity) VALUES (?, 1, 10000, 1)")
            ->execute([$bmId]);
        $pdo->prepare("UPDATE n3_demo_products SET stock_quantity = stock_quantity - 1 WHERE id = 1 AND stock_quantity >= 1")
            ->execute();
        $pdo->commit();
        $dtCommit = (hrtime(true) - $t0) / 1e6;

        // 2) Benchmark TX-ROLLBACK (lỗi FK thật)
        $t1 = hrtime(true);
        try {
            $pdo->beginTransaction();
            $stmtOrd->execute(['code' => "BM-FAIL-{$i}", 'uid' => 200, 'total' => 10000]);
            $bmFailId = $pdo->lastInsertId();
            $pdo->prepare("UPDATE n3_demo_products SET stock_quantity = stock_quantity - 1 WHERE id = 1")->execute();
            $pdo->prepare("INSERT INTO n3_demo_order_details (order_id, product_id, price, quantity) VALUES (?, 9999, 10000, 1)")
                ->execute([$bmFailId]);
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
        $dtRollback = (hrtime(true) - $t1) / 1e6;

        // 3) Benchmark TX-CANCEL
        $t2 = hrtime(true);
        $cancelFn($code);
        $dtCancel = (hrtime(true) - $t2) / 1e6;

        if ($i > $warmup) {
            $commitTimes[]   = $dtCommit;
            $rollbackTimes[] = $dtRollback;
            $cancelTimes[]   = $dtCancel;
        }
    }

    $report['benchmarks'] = [
        'tx_commit_ms'   => calcStats($commitTimes),
        'tx_rollback_ms' => calcStats($rollbackTimes),
        'tx_cancel_ms'   => calcStats($cancelTimes),
    ];

    return $report;
}

// ============================================================================
// PHẦN B: THỰC NGHIỆM & BENCHMARK TRÊN NEO4J (EXPLICIT HTTP TRANSACTIONS)
// ============================================================================
function runNeo4jSuite(string $host, string $port, string $user, string $pass, int $warmup, int $runs): array {
    $report = ['available' => false, 'version' => '', 'tests' => [], 'benchmarks' => []];
    $client = new Neo4jHttpTxClient($host, $port, $user, $pass);

    $ping = $client->ping();
    if (!$ping['ok']) {
        $report['error'] = $ping['error'] ?: 'Không kết nối được Neo4j tại http://' . $host . ':' . $port;
        return $report;
    }

    $report['available'] = true;
    $verRes = $client->commitSingle("CALL dbms.components() YIELD name, versions RETURN name, versions[0] AS ver LIMIT 1");
    $verRow = $verRes['body']['results'][0]['data'][0]['row'] ?? ['Neo4j', 'unknown'];
    $report['version'] = implode(' ', $verRow);

    // Khởi tạo dữ liệu demo tách biệt
    $client->commitSingle("MATCH (p:N3DemoProduct) DETACH DELETE p");
    $client->commitSingle("MATCH (o:N3DemoOrder) DETACH DELETE o");
    $client->commitSingle("DROP CONSTRAINT n3_order_code_unique IF EXISTS");
    $client->commitSingle("CREATE CONSTRAINT n3_order_code_unique IF NOT EXISTS FOR (o:N3DemoOrder) REQUIRE o.code IS UNIQUE");
    $client->commitSingle("CREATE (:N3DemoProduct {id: 1, name: 'Ống hút tre thân thiện', stock_quantity: 10, price: 10000})");
    $client->commitSingle("CREATE (:N3DemoProduct {id: 2, name: 'Bình nước giữ nhiệt tre', stock_quantity: 2, price: 120000})");

    $getStock = function (int $pid) use ($client): int {
        $r = $client->commitSingle("MATCH (p:N3DemoProduct {id: \$pid}) RETURN p.stock_quantity", ['pid' => $pid]);
        return (int)($r['body']['results'][0]['data'][0]['row'][0] ?? -999);
    };
    $getOrderCount = function (string $code) use ($client): int {
        $r = $client->commitSingle("MATCH (o:N3DemoOrder {code: \$code}) RETURN count(o)", ['code' => $code]);
        return (int)($r['body']['results'][0]['data'][0]['row'][0] ?? -1);
    };

    // --- TEST 1: EXPLICIT TRANSACTION COMMIT ĐẶT HÀNG ---
    $tx = $client->begin();
    $client->execInTx($tx, "MATCH (p:N3DemoProduct {id: 1}) WHERE p.stock_quantity >= 3 SET p.stock_quantity = p.stock_quantity - 3 RETURN p.stock_quantity");
    $client->execInTx($tx, "MATCH (p:N3DemoProduct {id: 1}) CREATE (o:N3DemoOrder {code: 'ORD-001', user_id: 101, status: 'pending', total_money: 30000, created_at: datetime()}) CREATE (o)-[:CONTAINS {quantity: 3, price: 10000}]->(p)");
    $commit1 = $client->commitTx($tx);

    $stockAfter1 = $getStock(1);
    $ordCount1   = $getOrderCount('ORD-001');
    $report['tests']['case1_commit'] = [
        'pass'   => ($commit1['ok'] && $stockAfter1 === 7 && $ordCount1 === 1),
        'detail' => "Tồn kho SP #1: 10 -> {$stockAfter1}, đơn ORD-001 = {$ordCount1}",
    ];

    // --- TEST 2A: EXPLICIT TRANSACTION ROLLBACK KHI VI PHẠM UNIQUE CONSTRAINT ---
    $tx2a = $client->begin();
    // Bước 1 trong tx: Trừ kho SP #1 đi 5 cái
    $client->execInTx($tx2a, "MATCH (p:N3DemoProduct {id: 1}) SET p.stock_quantity = p.stock_quantity - 5");
    // Bước 2 trong tx: Cố tình tạo đơn trùng code 'ORD-001' -> Neo4j ném lỗi Constraint & tự rollback!
    $resFail2a = $client->execInTx($tx2a, "CREATE (:N3DemoOrder {code: 'ORD-001', user_id: 102, status: 'pending', total_money: 50000})");
    if ($resFail2a['ok']) {
        $client->rollbackTx($tx2a);
    }
    $stockAfter2a = $getStock(1);
    $totalOrds2a  = (int)($client->commitSingle("MATCH (o:N3DemoOrder) RETURN count(o)")['body']['results'][0]['data'][0]['row'][0] ?? -1);
    $report['tests']['case2a_rollback_constraint'] = [
        'pass'   => (!$resFail2a['ok'] && $stockAfter2a === 7 && $totalOrds2a === 1),
        'detail' => "Tồn kho SP #1 giữ nguyên {$stockAfter2a}, tổng số đơn vẫn = {$totalOrds2a}",
        'error'  => $resFail2a['error'],
    ];

    // --- TEST 2B: EXPLICIT TRANSACTION ROLLBACK KHI MÓN THỨ 2 HẾT HÀNG ---
    $tx2b = $client->begin();
    $client->execInTx($tx2b, "CREATE (o:N3DemoOrder {code: 'ORD-OOS-FAIL', user_id: 103, status: 'pending', total_money: 1220000})");
    // Món 1 đủ hàng -> trừ tạm 2 cái
    $client->execInTx($tx2b, "MATCH (o:N3DemoOrder {code: 'ORD-OOS-FAIL'}), (p:N3DemoProduct {id: 1}) WHERE p.stock_quantity >= 2 SET p.stock_quantity = p.stock_quantity - 2 CREATE (o)-[:CONTAINS {quantity: 2, price: 10000}]->(p)");
    // Món 2 thiếu hàng (kho còn 2, đặt 10) -> trả về rỗng -> chủ động gọi ROLLBACK
    $resItem2 = $client->execInTx($tx2b, "MATCH (o:N3DemoOrder {code: 'ORD-OOS-FAIL'}), (p:N3DemoProduct {id: 2}) WHERE p.stock_quantity >= 10 SET p.stock_quantity = p.stock_quantity - 10 CREATE (o)-[:CONTAINS {quantity: 10, price: 120000}]->(p) RETURN p.stock_quantity");
    $rowsItem2 = $resItem2['body']['results'][0]['data'] ?? [];
    $rolledBack2b = false;
    if (empty($rowsItem2)) {
        $client->rollbackTx($tx2b);
        $rolledBack2b = true;
    } else {
        $client->commitTx($tx2b);
    }
    $stock1After2b = $getStock(1);
    $stock2After2b = $getStock(2);
    $oosCount = $getOrderCount('ORD-OOS-FAIL');
    $report['tests']['case2b_rollback_oos'] = [
        'pass'   => ($rolledBack2b && $stock1After2b === 7 && $stock2After2b === 2 && $oosCount === 0),
        'detail' => "SP #1 vẫn = {$stock1After2b}, SP #2 vẫn = {$stock2After2b}, đơn rác = {$oosCount}",
    ];

    // --- TEST 3: HỦY ĐƠN & HOÀN TỒN KHO ĐÚNG 1 LẦN ---
    $cancelFn = function (string $code) use ($client): bool {
        $tx = $client->begin();
        if (!$tx) return false;
        $r = $client->execInTx($tx, "
            MATCH (o:N3DemoOrder {code: \$code})-[r:CONTAINS]->(p:N3DemoProduct)
            WHERE o.status = 'pending'
            SET o.status = 'cancelled'
            SET p.stock_quantity = p.stock_quantity + r.quantity
            RETURN o.code
        ", ['code' => $code]);
        $rows = $r['body']['results'][0]['data'] ?? [];
        if (empty($rows)) {
            $client->rollbackTx($tx);
            return false;
        }
        $c = $client->commitTx($tx);
        return $c['ok'];
    };

    $firstCancel  = $cancelFn('ORD-001');
    $secondCancel = $cancelFn('ORD-001');
    $stockAfter3  = $getStock(1);
    $statusAfter3 = (string)($client->commitSingle("MATCH (o:N3DemoOrder {code: 'ORD-001'}) RETURN o.status")['body']['results'][0]['data'][0]['row'][0] ?? '');
    $report['tests']['case3_cancel_once'] = [
        'pass'   => ($firstCancel === true && $secondCancel === false && $stockAfter3 === 10 && $statusAfter3 === 'cancelled'),
        'detail' => "Hủy lần 1=" . ($firstCancel ? 'OK' : 'FAIL') . ", lần 2=" . ($secondCancel ? 'OK(LỖI)' : 'CHẶN') . ", status={$statusAfter3}, kho về {$stockAfter3}",
    ];

    // --- BENCHMARK (WARMUP + N RUNS) ---
    $client->commitSingle("MATCH (p:N3DemoProduct {id: 1}) SET p.stock_quantity = 100000");
    $commitTimes = [];
    $rollbackTimes = [];
    $cancelTimes = [];

    $totalIters = $warmup + $runs;
    for ($i = 1; $i <= $totalIters; $i++) {
        $code = "BM-ORD-{$i}";

        // 1) Benchmark TX-COMMIT (Explicit Transaction)
        $t0 = hrtime(true);
        $txC = $client->begin();
        $client->execInTx($txC, "
            MATCH (p:N3DemoProduct {id: 1})
            WHERE p.stock_quantity >= 1
            SET p.stock_quantity = p.stock_quantity - 1
            CREATE (o:N3DemoOrder {code: \$code, user_id: 200, status: 'pending', total_money: 10000, created_at: datetime()})
            CREATE (o)-[:CONTAINS {quantity: 1, price: 10000}]->(p)
        ", ['code' => $code]);
        $client->commitTx($txC);
        $dtCommit = (hrtime(true) - $t0) / 1e6;

        // 2) Benchmark TX-ROLLBACK (Explicit Transaction gặp lỗi Constraint thật)
        $t1 = hrtime(true);
        $txR = $client->begin();
        $client->execInTx($txR, "MATCH (p:N3DemoProduct {id: 1}) SET p.stock_quantity = p.stock_quantity - 1");
        $resR = $client->execInTx($txR, "CREATE (:N3DemoOrder {code: \$code, user_id: 200, status: 'pending', total_money: 10000})", ['code' => $code]);
        if ($resR['ok']) {
            $client->rollbackTx($txR);
        }
        $dtRollback = (hrtime(true) - $t1) / 1e6;

        // 3) Benchmark TX-CANCEL
        $t2 = hrtime(true);
        $cancelFn($code);
        $dtCancel = (hrtime(true) - $t2) / 1e6;

        if ($i > $warmup) {
            $commitTimes[]   = $dtCommit;
            $rollbackTimes[] = $dtRollback;
            $cancelTimes[]   = $dtCancel;
        }
    }

    $report['benchmarks'] = [
        'tx_commit_ms'   => calcStats($commitTimes),
        'tx_rollback_ms' => calcStats($rollbackTimes),
        'tx_cancel_ms'   => calcStats($cancelTimes),
    ];

    return $report;
}

// ============================================================================
// CHẠY TOÀN BỘ & IN BÁO CÁO ĐỐI CHIẾU
// ============================================================================
echo "========================================================================\n";
echo " CHUYÊN ĐỀ S03: KIỂM CHỨNG ACID & BENCHMARK TRANSACTION (MySQL vs Neo4j)\n";
echo " Tham số đo: warmup = {$warmup}, số lần lặp = {$runs}\n";
echo "========================================================================\n\n";

$mysql = runMySqlSuite($mysqlHost, $mysqlUser, $mysqlPass, $demoDb, $warmup, $runs);
$neo4j = runNeo4jSuite($neoHost, $neoPort, $neoUser, $neoPass, $warmup, $runs);

echo "[1] KẾT QUẢ KIỂM CHỨNG TÍNH ĐÚNG ĐẮN (ACID CORRECTNESS)\n";
echo "------------------------------------------------------------------------\n";

echo ">> MySQL ({$mysqlHost}): ";
if (!$mysql['available']) {
    echo "KHÔNG KẾT NỐI ĐƯỢC - {$mysql['error']}\n";
} else {
    echo "OK ({$mysql['version']})\n";
    foreach ($mysql['tests'] as $name => $t) {
        $badge = $t['pass'] ? 'PASS' : 'FAIL';
        echo "   [{$badge}] {$name}: {$t['detail']}\n";
        if (!empty($t['error'])) {
            echo "          -> Lỗi bắt được: {$t['error']}\n";
        }
    }
}

echo "\n>> Neo4j (http://{$neoHost}:{$neoPort}): ";
if (!$neo4j['available']) {
    echo "KHÔNG KẾT NỐI ĐƯỢC - {$neo4j['error']}\n";
} else {
    echo "OK ({$neo4j['version']})\n";
    foreach ($neo4j['tests'] as $name => $t) {
        $badge = $t['pass'] ? 'PASS' : 'FAIL';
        echo "   [{$badge}] {$name}: {$t['detail']}\n";
        if (!empty($t['error'])) {
            echo "          -> Lỗi bắt được: {$t['error']}\n";
        }
    }
}

echo "\n[2] BẢNG ĐO THỜI GIAN THỰC THI GIAO DỊCH (đơn vị: ms, N = {$runs})\n";
echo "------------------------------------------------------------------------\n";
printf("%-18s | %-8s | %8s | %8s | %8s | %8s | %8s\n", 'Kịch bản', 'DBMS', 'Min', 'Avg', 'Median', 'P95', 'Max');
echo "-------------------+----------+----------+----------+----------+----------+----------\n";

$metrics = [
    'tx_commit_ms'   => 'TX-COMMIT (Đặt)',
    'tx_rollback_ms' => 'TX-ROLLBACK (Lỗi)',
    'tx_cancel_ms'   => 'TX-CANCEL (Hủy)',
];

foreach ($metrics as $key => $label) {
    if ($mysql['available']) {
        $s = $mysql['benchmarks'][$key];
        printf("%-18s | %-8s | %8.3f | %8.3f | %8.3f | %8.3f | %8.3f\n", $label, 'MySQL', $s['min'], $s['avg'], $s['median'], $s['p95'], $s['max']);
    }
    if ($neo4j['available']) {
        $s = $neo4j['benchmarks'][$key];
        printf("%-18s | %-8s | %8.3f | %8.3f | %8.3f | %8.3f | %8.3f\n", $label, 'Neo4j', $s['min'], $s['avg'], $s['median'], $s['p95'], $s['max']);
    }
}
echo "========================================================================\n";

// Lưu kết quả JSON để tái sử dụng cho báo cáo LaTeX
$outputFile = __DIR__ . '/results_s03_benchmark.json';
file_put_contents($outputFile, json_encode([
    'timestamp' => date('c'),
    'warmup'    => $warmup,
    'runs'      => $runs,
    'mysql'     => $mysql,
    'neo4j'     => $neo4j,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

echo "Đã lưu dữ liệu đo chi tiết vào: {$outputFile}\n";
