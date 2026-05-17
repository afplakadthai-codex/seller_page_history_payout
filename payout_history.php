<?php
/**
 * Seller Payout History
 * Read-only seller balance, payout, and ledger history page.
 */

declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$rootDir = dirname(__DIR__, 2);
$includeCandidates = [
    $rootDir . '/includes/config.php',
    $rootDir . '/includes/db.php',
    $rootDir . '/include/config.php',
    $rootDir . '/config.php',
    $rootDir . '/db.php',
    dirname(__DIR__) . '/includes/config.php',
    dirname(__DIR__) . '/includes/db.php',
];

foreach ($includeCandidates as $includeFile) {
    if (is_file($includeFile)) {
        require_once $includeFile;
    }
}

function e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function money_fmt($value): string
{
    return '$' . number_format((float)$value, 2);
}

function normalise_status(string $value): string
{
    $value = strtolower(trim($value));
    if ($value === '') {
        return 'unknown';
    }
    return preg_replace('/[^a-z0-9_\- ]/', '', $value) ?: 'unknown';
}

function badge_class(string $status): string
{
    $status = normalise_status($status);
    if (in_array($status, ['pending', 'hold', 'held', 'processing', 'requested', 'pending_release', 'awaiting_release'], true)) {
        return 'badge badge-yellow';
    }
    if (in_array($status, ['available', 'released', 'release', 'auto_release', 'completed', 'success'], true)) {
        return 'badge badge-green';
    }
    if (in_array($status, ['payout', 'paid', 'paid_out', 'sent', 'settled', 'approved'], true)) {
        return 'badge badge-blue';
    }
    if (in_array($status, ['refunded', 'refund', 'reversed', 'reverse', 'blocked', 'failed', 'cancelled', 'canceled', 'denied', 'rejected', 'chargeback'], true)) {
        return 'badge badge-red';
    }
    return 'badge badge-muted';
}

function current_seller_id(): int
{
    $keys = [
        'seller_id',
        'sellerId',
        'vendor_id',
        'vendorId',
        'member_id',
        'memberId',
        'user_id',
        'userId',
        'id',
    ];

    foreach ($keys as $key) {
        if (isset($_SESSION[$key]) && is_numeric($_SESSION[$key]) && (int)$_SESSION[$key] > 0) {
            return (int)$_SESSION[$key];
        }
    }

    foreach (['seller', 'user', 'member', 'auth'] as $bucket) {
        if (!empty($_SESSION[$bucket]) && is_array($_SESSION[$bucket])) {
            foreach ($keys as $key) {
                if (isset($_SESSION[$bucket][$key]) && is_numeric($_SESSION[$bucket][$key]) && (int)$_SESSION[$bucket][$key] > 0) {
                    return (int)$_SESSION[$bucket][$key];
                }
            }
        }
    }

    return 0;
}

function redirect_to_login(): void
{
    $targets = ['/seller/login.php', '/member/login.php', '/login.php'];
    foreach ($targets as $target) {
        if (is_file($_SERVER['DOCUMENT_ROOT'] . $target)) {
            header('Location: ' . $target);
            exit;
        }
    }
    header('Location: /member/login.php');
    exit;
}

function db_handle()
{
    foreach (['pdo', 'dbh', 'database'] as $name) {
        if (isset($GLOBALS[$name]) && $GLOBALS[$name] instanceof PDO) {
            return ['type' => 'pdo', 'handle' => $GLOBALS[$name]];
        }
    }

    foreach (['mysqli', 'conn', 'db', 'link'] as $name) {
        if (isset($GLOBALS[$name]) && $GLOBALS[$name] instanceof mysqli) {
            return ['type' => 'mysqli', 'handle' => $GLOBALS[$name]];
        }
    }

    if (defined('DB_HOST') && defined('DB_NAME') && defined('DB_USER')) {
        try {
            $password = defined('DB_PASS') ? DB_PASS : (defined('DB_PASSWORD') ? DB_PASSWORD : '');
            $charset = defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4';
            $pdo = new PDO(
                'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . $charset,
                DB_USER,
                $password,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]
            );
            return ['type' => 'pdo', 'handle' => $pdo];
        } catch (Throwable $ignored) {
            return null;
        }
    }

    return null;
}

function db_query(?array $db, string $sql, array $params = []): array
{
    if (!$db) {
        return [];
    }

    try {
        if ($db['type'] === 'pdo') {
            $stmt = $db['handle']->prepare($sql);
            foreach ($params as $key => $value) {
                $paramKey = is_int($key) ? $key + 1 : ':' . ltrim((string)$key, ':');
                $type = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
                $stmt->bindValue($paramKey, $value, $type);
            }
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        $mysqli = $db['handle'];
        $stmt = $mysqli->prepare($sql);
        if (!$stmt) {
            return [];
        }
        if ($params) {
            $types = '';
            $values = [];
            foreach ($params as $value) {
                $types .= is_int($value) ? 'i' : (is_float($value) ? 'd' : 's');
                $values[] = $value;
            }
            $stmt->bind_param($types, ...$values);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        if (!$result) {
            $stmt->close();
            return [];
        }
        $rows = $result->fetch_all(MYSQLI_ASSOC) ?: [];
        $stmt->close();
        return $rows;
    } catch (Throwable $ignored) {
        return [];
    }
}

function db_scalar(?array $db, string $sql, array $params = [], $default = null)
{
    $rows = db_query($db, $sql, $params);
    if (!$rows) {
        return $default;
    }
    $row = reset($rows);
    if (!$row) {
        return $default;
    }
    $value = reset($row);
    return $value === null ? $default : $value;
}

function db_name(?array $db): ?string
{
    $name = db_scalar($db, 'SELECT DATABASE()');
    return $name ? (string)$name : null;
}

function table_exists(?array $db, string $table): bool
{
    static $cache = [];
    $database = db_name($db);
    if (!$db || !$database || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return false;
    }
    $key = $database . '.' . $table;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $count = (int)db_scalar(
        $db,
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
        [$database, $table],
        0
    );
    $cache[$key] = $count > 0;
    return $cache[$key];
}

function column_exists(?array $db, string $table, string $column): bool
{
    static $cache = [];
    $database = db_name($db);
    if (!$db || !$database || !preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
        return false;
    }
    $key = $database . '.' . $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $count = (int)db_scalar(
        $db,
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$database, $table, $column],
        0
    );
    $cache[$key] = $count > 0;
    return $cache[$key];
}

function first_column(?array $db, string $table, array $columns): ?string
{
    foreach ($columns as $column) {
        if (column_exists($db, $table, $column)) {
            return $column;
        }
    }
    return null;
}

function row_value(array $row, array $keys, $default = null)
{
    foreach ($keys as $key) {
        if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
            return $row[$key];
        }
    }
    return $default;
}

function add_filter_conditions(array &$where, array &$params, string $dateSql, string $statusSql, string $referenceSql, string $noteSql, string $filterStatus, string $dateFrom, string $dateTo, string $keyword): void
{
    if ($filterStatus !== '') {
        if ($statusSql !== '') {
            $where[] = $statusSql . ' LIKE ?';
            $params[] = '%' . $filterStatus . '%';
        } elseif ($noteSql !== '') {
            $where[] = $noteSql . ' LIKE ?';
            $params[] = '%' . $filterStatus . '%';
        }
    }

    if ($dateFrom !== '' && $dateSql !== '') {
        $where[] = $dateSql . ' >= ?';
        $params[] = $dateFrom . ' 00:00:00';
    }

    if ($dateTo !== '' && $dateSql !== '') {
        $where[] = $dateSql . ' <= ?';
        $params[] = $dateTo . ' 23:59:59';
    }

    if ($keyword !== '') {
        $parts = [];
        if ($referenceSql !== '') {
            $parts[] = $referenceSql . ' LIKE ?';
            $params[] = '%' . $keyword . '%';
        }
        if ($noteSql !== '') {
            $parts[] = $noteSql . ' LIKE ?';
            $params[] = '%' . $keyword . '%';
        }
        if ($statusSql !== '') {
            $parts[] = $statusSql . ' LIKE ?';
            $params[] = '%' . $keyword . '%';
        }
        if ($parts) {
            $where[] = '(' . implode(' OR ', $parts) . ')';
        }
    }
}

function add_history_row(array &$history, array $row): void
{
    $amount = (float)row_value($row, ['amount', 'net_amount', 'gross_amount', 'payout_amount', 'value'], 0);
    $type = (string)row_value($row, ['entry_type', 'type', 'kind', 'transaction_type', 'source'], 'ledger');
    $status = (string)row_value($row, ['status', 'state'], $type);

    $history[] = [
        'date' => (string)row_value($row, ['created_at', 'updated_at', 'paid_at', 'requested_at', 'release_at', 'released_at', 'date'], ''),
        'type' => $type,
        'reference' => (string)row_value($row, ['reference', 'reference_id', 'order_reference', 'order_number', 'order_id', 'id'], ''),
        'amount' => $amount,
        'balance_after' => row_value($row, ['balance_after', 'running_balance', 'available_balance_after'], null),
        'status' => $status,
        'note' => (string)row_value($row, ['note', 'notes', 'description', 'memo', 'reason'], ''),
    ];
}

$sellerId = current_seller_id();
if ($sellerId <= 0) {
    redirect_to_login();
}

$db = db_handle();
$filterStatus = normalise_status((string)($_GET['status'] ?? ''));
$filterStatus = $filterStatus === 'unknown' ? '' : $filterStatus;
$dateFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date_from'] ?? '')) ? (string)$_GET['date_from'] : '';
$dateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date_to'] ?? '')) ? (string)$_GET['date_to'] : '';
$keyword = trim((string)($_GET['keyword'] ?? ''));
if (strlen($keyword) > 100) {
    $keyword = substr($keyword, 0, 100);
}

$history = [];
$summary = [
    'available' => 0.0,
    'pending_release' => 0.0,
    'paid_out' => 0.0,
    'pending_requests' => 0.0,
];
$hasDataSource = false;

if ($db) {
    if (table_exists($db, 'seller_balance_entries') && column_exists($db, 'seller_balance_entries', 'seller_id')) {
        $hasDataSource = true;
        $amountCol = first_column($db, 'seller_balance_entries', ['amount', 'net_amount', 'gross_amount', 'value']);
        $statusCol = first_column($db, 'seller_balance_entries', ['status', 'state']);
        $typeCol = first_column($db, 'seller_balance_entries', ['entry_type', 'type', 'kind', 'transaction_type', 'source']);
        $dateCol = first_column($db, 'seller_balance_entries', ['created_at', 'updated_at', 'released_at', 'release_at', 'date']);
        $referenceCol = first_column($db, 'seller_balance_entries', ['reference', 'reference_id', 'order_reference', 'order_number', 'order_id']);
        $noteCol = first_column($db, 'seller_balance_entries', ['note', 'notes', 'description', 'memo', 'reason']);
        $balanceAfterCol = first_column($db, 'seller_balance_entries', ['balance_after', 'running_balance', 'available_balance_after']);

        if ($amountCol) {
            $statusSql = $statusCol ? '`' . $statusCol . '`' : "''";
            $typeSql = $typeCol ? '`' . $typeCol . '`' : "''";
            $availableWhere = [];
            $pendingWhere = [];
            if ($statusCol) {
                $availableWhere[] = "LOWER(`$statusCol`) IN ('available','released','release','auto_release','completed','success')";
                $pendingWhere[] = "LOWER(`$statusCol`) IN ('pending','hold','held','pending_release','awaiting_release')";
            }
            if ($typeCol) {
                $availableWhere[] = "LOWER(`$typeCol`) IN ('available','release','released','auto_release','credit')";
                $pendingWhere[] = "LOWER(`$typeCol`) IN ('pending','hold','pending_release')";
            }
            $badWhere = [];
            if ($statusCol) {
                $badWhere[] = "LOWER(`$statusCol`) IN ('refunded','refund','reversed','reverse','blocked','failed','cancelled','canceled','chargeback')";
            }
            if ($typeCol) {
                $badWhere[] = "LOWER(`$typeCol`) IN ('refunded','refund','reversed','reverse','blocked','chargeback')";
            }
            $availableCondition = $availableWhere ? '(' . implode(' OR ', $availableWhere) . ')' : '1=0';
            $pendingCondition = $pendingWhere ? '(' . implode(' OR ', $pendingWhere) . ')' : '1=0';
            $badCondition = $badWhere ? '(' . implode(' OR ', $badWhere) . ')' : '0=1';

            $summary['available'] += (float)db_scalar(
                $db,
                "SELECT COALESCE(SUM(CASE WHEN $availableCondition THEN `$amountCol` WHEN $badCondition THEN `$amountCol` ELSE 0 END), 0) FROM seller_balance_entries WHERE seller_id = ?",
                [$sellerId],
                0
            );
            $summary['pending_release'] += (float)db_scalar(
                $db,
                "SELECT COALESCE(SUM(CASE WHEN $pendingCondition THEN `$amountCol` ELSE 0 END), 0) FROM seller_balance_entries WHERE seller_id = ?",
                [$sellerId],
                0
            );
        }

        $select = ['*'];
        $where = ['seller_id = ?'];
        $params = [$sellerId];
        add_filter_conditions(
            $where,
            $params,
            $dateCol ? '`' . $dateCol . '`' : '',
            $statusCol ? '`' . $statusCol . '`' : ($typeCol ? '`' . $typeCol . '`' : ''),
            $referenceCol ? 'CAST(`' . $referenceCol . '` AS CHAR)' : '',
            $noteCol ? '`' . $noteCol . '`' : '',
            $filterStatus,
            $dateFrom,
            $dateTo,
            $keyword
        );
        $orderSql = $dateCol ? '`' . $dateCol . '` DESC' : (column_exists($db, 'seller_balance_entries', 'id') ? '`id` DESC' : 'seller_id DESC');
        $rows = db_query($db, 'SELECT ' . implode(', ', $select) . ' FROM seller_balance_entries WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $orderSql . ' LIMIT 250', $params);
        foreach ($rows as $row) {
            if ($balanceAfterCol && !array_key_exists('balance_after', $row)) {
                $row['balance_after'] = $row[$balanceAfterCol] ?? null;
            }
            add_history_row($history, $row);
        }
    }

    foreach (['seller_payouts', 'seller_payout_requests'] as $payoutTable) {
        if (!table_exists($db, $payoutTable) || !column_exists($db, $payoutTable, 'seller_id')) {
            continue;
        }

        $hasDataSource = true;
        $amountCol = first_column($db, $payoutTable, ['amount', 'payout_amount', 'net_amount', 'total', 'value']);
        $statusCol = first_column($db, $payoutTable, ['status', 'state']);
        $dateCol = first_column($db, $payoutTable, ['created_at', 'requested_at', 'paid_at', 'updated_at', 'date']);
        $referenceCol = first_column($db, $payoutTable, ['reference', 'reference_id', 'payout_reference', 'transaction_id', 'id']);
        $noteCol = first_column($db, $payoutTable, ['note', 'notes', 'description', 'memo', 'failure_reason']);

        if ($amountCol) {
            $statusSql = $statusCol ? "LOWER(`$statusCol`)" : "''";
            $summary['paid_out'] += (float)db_scalar(
                $db,
                "SELECT COALESCE(SUM(`$amountCol`), 0) FROM `$payoutTable` WHERE seller_id = ? AND $statusSql IN ('paid','paid_out','sent','settled','completed','success','approved')",
                [$sellerId],
                0
            );
            $summary['pending_requests'] += (float)db_scalar(
                $db,
                "SELECT COALESCE(SUM(`$amountCol`), 0) FROM `$payoutTable` WHERE seller_id = ? AND $statusSql IN ('pending','requested','processing','approved')",
                [$sellerId],
                0
            );
        }

        $where = ['seller_id = ?'];
        $params = [$sellerId];
        add_filter_conditions(
            $where,
            $params,
            $dateCol ? '`' . $dateCol . '`' : '',
            $statusCol ? '`' . $statusCol . '`' : '',
            $referenceCol ? 'CAST(`' . $referenceCol . '` AS CHAR)' : '',
            $noteCol ? '`' . $noteCol . '`' : '',
            $filterStatus,
            $dateFrom,
            $dateTo,
            $keyword
        );
        $orderSql = $dateCol ? '`' . $dateCol . '` DESC' : (column_exists($db, $payoutTable, 'id') ? '`id` DESC' : 'seller_id DESC');
        $rows = db_query($db, 'SELECT * FROM `' . $payoutTable . '` WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $orderSql . ' LIMIT 250', $params);
        foreach ($rows as $row) {
            $row['entry_type'] = $payoutTable === 'seller_payout_requests' ? 'payout requested' : 'payout';
            add_history_row($history, $row);
        }
    }

    if (!$history && table_exists($db, 'order_items') && table_exists($db, 'listings') && column_exists($db, 'listings', 'seller_id')) {
        $listingIdCol = first_column($db, 'order_items', ['listing_id', 'product_id', 'item_id']);
        $listingPkCol = first_column($db, 'listings', ['id', 'listing_id']);
        $orderIdCol = first_column($db, 'order_items', ['order_id']);
        $orderItemAmountCol = first_column($db, 'order_items', ['seller_amount', 'payout_amount', 'total', 'price', 'amount']);
        if ($listingIdCol && $listingPkCol && $orderIdCol && $orderItemAmountCol) {
            $hasDataSource = true;
            $orderDateCol = table_exists($db, 'orders') ? first_column($db, 'orders', ['created_at', 'updated_at', 'date']) : null;
            $orderRefCol = table_exists($db, 'orders') ? first_column($db, 'orders', ['order_number', 'reference', 'id']) : null;
            $orderStatusCol = table_exists($db, 'orders') ? first_column($db, 'orders', ['status', 'payment_status', 'state']) : null;
            $dateSql = $orderDateCol ? 'o.`' . $orderDateCol . '`' : 'oi.`' . (first_column($db, 'order_items', ['created_at', 'updated_at']) ?: $orderIdCol) . '`';
            $statusSql = $orderStatusCol ? 'o.`' . $orderStatusCol . '`' : "'order'";
            $referenceSql = $orderRefCol ? 'CAST(o.`' . $orderRefCol . '` AS CHAR)' : 'CAST(oi.`' . $orderIdCol . '` AS CHAR)';
            $where = ['l.seller_id = ?'];
            $params = [$sellerId];
            add_filter_conditions($where, $params, $dateSql, $statusSql, $referenceSql, '', $filterStatus, $dateFrom, $dateTo, $keyword);
            $joinOrders = table_exists($db, 'orders') ? ' LEFT JOIN orders o ON o.id = oi.`' . $orderIdCol . '`' : '';
            $rows = db_query(
                $db,
                'SELECT ' . $dateSql . ' AS created_at, ' . $statusSql . ' AS status, ' . $referenceSql . ' AS reference, oi.`' . $orderItemAmountCol . '` AS amount, oi.`' . $orderIdCol . '` AS order_id, ' . "'order ledger'" . ' AS entry_type ' .
                'FROM order_items oi INNER JOIN listings l ON l.`' . $listingPkCol . '` = oi.`' . $listingIdCol . '`' . $joinOrders .
                ' WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $dateSql . ' DESC LIMIT 250',
                $params
            );
            foreach ($rows as $row) {
                $row['note'] = 'Order item ledger reference';
                add_history_row($history, $row);
            }
        }
    }
}

usort($history, static function (array $a, array $b): int {
    return strtotime($b['date'] ?: '1970-01-01') <=> strtotime($a['date'] ?: '1970-01-01');
});
$history = array_slice($history, 0, 250);

$balanceBack = is_file($_SERVER['DOCUMENT_ROOT'] . '/seller/balance.php') ? '/seller/balance.php' : '';
$dashboardBack = is_file($_SERVER['DOCUMENT_ROOT'] . '/seller/dashboard.php') ? '/seller/dashboard.php' : '/member/index.php';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Seller Payout History | Bettavaro</title>
    <style>
        :root {
            --bg: #080b14;
            --panel: #111827;
            --panel-2: #151f32;
            --panel-3: #1d293d;
            --border: rgba(148, 163, 184, .18);
            --text: #eef2ff;
            --muted: #a7b0c4;
            --gold: #f4c95d;
            --green: #34d399;
            --blue: #60a5fa;
            --red: #f87171;
            --yellow: #fbbf24;
            --shadow: 0 24px 60px rgba(0, 0, 0, .35);
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            background:
                radial-gradient(circle at top left, rgba(244, 201, 93, .16), transparent 34rem),
                radial-gradient(circle at top right, rgba(96, 165, 250, .12), transparent 30rem),
                var(--bg);
            color: var(--text);
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
        }
        a { color: inherit; text-decoration: none; }
        .wrap { width: min(1180px, calc(100% - 32px)); margin: 0 auto; padding: 34px 0 48px; }
        .topbar { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 24px; }
        .eyebrow { color: var(--gold); font-size: .78rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; margin-bottom: 8px; }
        h1 { margin: 0; font-size: clamp(2rem, 5vw, 3.25rem); line-height: 1.05; letter-spacing: -.05em; }
        .subtitle { margin: 10px 0 0; max-width: 680px; color: var(--muted); line-height: 1.6; }
        .actions { display: flex; flex-wrap: wrap; gap: 10px; justify-content: flex-end; }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 42px;
            padding: 0 16px;
            border: 1px solid var(--border);
            border-radius: 999px;
            background: rgba(17, 24, 39, .78);
            color: var(--text);
            font-weight: 700;
            transition: transform .18s ease, border-color .18s ease, background .18s ease;
        }
        .btn:hover { transform: translateY(-1px); border-color: rgba(244, 201, 93, .55); background: rgba(29, 41, 61, .88); }
        .cards { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin-bottom: 18px; }
        .card {
            background: linear-gradient(180deg, rgba(21, 31, 50, .94), rgba(17, 24, 39, .94));
            border: 1px solid var(--border);
            border-radius: 22px;
            padding: 20px;
            box-shadow: var(--shadow);
        }
        .card-label { color: var(--muted); font-size: .82rem; font-weight: 800; text-transform: uppercase; letter-spacing: .08em; }
        .card-value { margin-top: 12px; font-size: clamp(1.55rem, 3vw, 2.15rem); font-weight: 900; letter-spacing: -.04em; }
        .card.available .card-value { color: var(--green); }
        .card.pending .card-value { color: var(--yellow); }
        .card.paid .card-value { color: var(--blue); }
        .filter-panel, .table-panel {
            background: rgba(17, 24, 39, .9);
            border: 1px solid var(--border);
            border-radius: 24px;
            box-shadow: var(--shadow);
        }
        .filter-panel { padding: 18px; margin-bottom: 18px; }
        .filters { display: grid; grid-template-columns: 1fr 160px 160px 1.25fr auto; gap: 12px; align-items: end; }
        label { display: block; color: var(--muted); font-size: .78rem; font-weight: 800; text-transform: uppercase; letter-spacing: .08em; margin-bottom: 8px; }
        input, select {
            width: 100%;
            min-height: 44px;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: rgba(8, 11, 20, .72);
            color: var(--text);
            padding: 0 13px;
            outline: none;
        }
        input:focus, select:focus { border-color: rgba(244, 201, 93, .65); box-shadow: 0 0 0 3px rgba(244, 201, 93, .12); }
        .submit { border: 0; background: linear-gradient(135deg, #f4c95d, #d59b2f); color: #15110a; font-weight: 900; cursor: pointer; min-height: 44px; padding: 0 20px; border-radius: 14px; }
        .table-panel { overflow: hidden; }
        .table-head { display: flex; justify-content: space-between; gap: 12px; padding: 18px 20px; border-bottom: 1px solid var(--border); }
        .table-title { font-weight: 900; font-size: 1.05rem; }
        .table-meta { color: var(--muted); font-size: .92rem; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; min-width: 900px; }
        th, td { padding: 15px 18px; text-align: left; border-bottom: 1px solid rgba(148, 163, 184, .12); vertical-align: top; }
        th { color: var(--muted); font-size: .78rem; letter-spacing: .08em; text-transform: uppercase; background: rgba(8, 11, 20, .36); }
        td { color: #dce4f5; }
        tr:hover td { background: rgba(244, 201, 93, .035); }
        .amount { font-weight: 900; white-space: nowrap; }
        .amount.negative { color: var(--red); }
        .amount.positive { color: var(--green); }
        .muted { color: var(--muted); }
        .reference { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", monospace; font-size: .9rem; color: #cbd5e1; }
        .badge { display: inline-flex; align-items: center; min-height: 26px; padding: 0 10px; border-radius: 999px; font-size: .78rem; font-weight: 900; text-transform: capitalize; white-space: nowrap; }
        .badge-yellow { background: rgba(251, 191, 36, .14); color: #fde68a; border: 1px solid rgba(251, 191, 36, .32); }
        .badge-green { background: rgba(52, 211, 153, .13); color: #a7f3d0; border: 1px solid rgba(52, 211, 153, .3); }
        .badge-blue { background: rgba(96, 165, 250, .14); color: #bfdbfe; border: 1px solid rgba(96, 165, 250, .33); }
        .badge-red { background: rgba(248, 113, 113, .14); color: #fecaca; border: 1px solid rgba(248, 113, 113, .33); }
        .badge-muted { background: rgba(148, 163, 184, .12); color: #cbd5e1; border: 1px solid rgba(148, 163, 184, .22); }
        .empty { padding: 46px 22px; text-align: center; }
        .empty-icon { width: 62px; height: 62px; display: inline-grid; place-items: center; border-radius: 20px; background: rgba(244, 201, 93, .12); color: var(--gold); font-size: 1.8rem; margin-bottom: 16px; }
        .empty h2 { margin: 0 0 8px; }
        .empty p { margin: 0 auto; color: var(--muted); max-width: 560px; line-height: 1.6; }
        .notice { margin-bottom: 18px; padding: 14px 16px; border: 1px solid rgba(251, 191, 36, .28); border-radius: 18px; background: rgba(251, 191, 36, .08); color: #fde68a; }
        @media (max-width: 980px) {
            .topbar { align-items: flex-start; flex-direction: column; }
            .actions { justify-content: flex-start; }
            .cards { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .filters { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .filter-submit { grid-column: 1 / -1; }
            .submit { width: 100%; }
        }
        @media (max-width: 620px) {
            .wrap { width: min(100% - 22px, 1180px); padding-top: 22px; }
            .cards, .filters { grid-template-columns: 1fr; }
            .table-head { flex-direction: column; }
            th, td { padding: 13px 14px; }
        }
    </style>
</head>
<body>
    <main class="wrap">
        <header class="topbar">
            <div>
                <div class="eyebrow">Bettavaro Seller</div>
                <h1>Payout History</h1>
                <p class="subtitle">Review your seller ledger, pending releases, available balance, payout requests, paid payouts, refunds, reversals, and order references.</p>
            </div>
            <nav class="actions" aria-label="Seller navigation">
                <?php if ($balanceBack !== ''): ?>
                    <a class="btn" href="<?= e($balanceBack) ?>">Back to Balance</a>
                <?php endif; ?>
                <a class="btn" href="<?= e($dashboardBack) ?>">Back to Dashboard</a>
            </nav>
        </header>

        <?php if (!$db || !$hasDataSource): ?>
            <div class="notice">Payout history is not available right now. Please check back later or contact support if this continues.</div>
        <?php endif; ?>

        <section class="cards" aria-label="Payout summary">
            <article class="card available">
                <div class="card-label">Available Balance</div>
                <div class="card-value"><?= e(money_fmt($summary['available'])) ?></div>
            </article>
            <article class="card pending">
                <div class="card-label">Pending Release</div>
                <div class="card-value"><?= e(money_fmt($summary['pending_release'])) ?></div>
            </article>
            <article class="card paid">
                <div class="card-label">Total Paid Out</div>
                <div class="card-value"><?= e(money_fmt($summary['paid_out'])) ?></div>
            </article>
            <article class="card pending">
                <div class="card-label">Pending Payout Requests</div>
                <div class="card-value"><?= e(money_fmt($summary['pending_requests'])) ?></div>
            </article>
        </section>

        <section class="filter-panel" aria-label="History filters">
            <form class="filters" method="get" action="">
                <div>
                    <label for="status">Status / Type</label>
                    <select id="status" name="status">
                        <option value=""<?= $filterStatus === '' ? ' selected' : '' ?>>All activity</option>
                        <?php foreach (['pending', 'available', 'released', 'payout', 'paid', 'refunded', 'reversed', 'blocked'] as $option): ?>
                            <option value="<?= e($option) ?>"<?= $filterStatus === $option ? ' selected' : '' ?>><?= e(ucwords(str_replace('_', ' ', $option))) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="date_from">From</label>
                    <input id="date_from" type="date" name="date_from" value="<?= e($dateFrom) ?>">
                </div>
                <div>
                    <label for="date_to">To</label>
                    <input id="date_to" type="date" name="date_to" value="<?= e($dateTo) ?>">
                </div>
                <div>
                    <label for="keyword">Keyword / Order Ref</label>
                    <input id="keyword" type="search" name="keyword" value="<?= e($keyword) ?>" placeholder="Order, payout, note, status">
                </div>
                <div class="filter-submit">
                    <label aria-hidden="true">&nbsp;</label>
                    <button class="submit" type="submit">Filter</button>
                </div>
            </form>
        </section>

        <section class="table-panel" aria-label="Payout history table">
            <div class="table-head">
                <div class="table-title">History</div>
                <div class="table-meta"><?= e((string)count($history)) ?> record<?= count($history) === 1 ? '' : 's' ?></div>
            </div>
            <?php if ($history): ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Type</th>
                                <th>Reference</th>
                                <th>Amount</th>
                                <th>Balance After</th>
                                <th>Status</th>
                                <th>Note</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($history as $item): ?>
                                <?php
                                $amount = (float)$item['amount'];
                                $dateText = $item['date'] !== '' ? date('M j, Y g:i A', strtotime($item['date'])) : '—';
                                $statusText = normalise_status((string)$item['status']);
                                $typeText = trim((string)$item['type']) !== '' ? ucwords(str_replace(['_', '-'], ' ', (string)$item['type'])) : 'Ledger';
                                ?>
                                <tr>
                                    <td><?= e($dateText) ?></td>
                                    <td><?= e($typeText) ?></td>
                                    <td class="reference"><?= e($item['reference'] !== '' ? $item['reference'] : '—') ?></td>
                                    <td class="amount <?= $amount < 0 ? 'negative' : 'positive' ?>"><?= e(money_fmt($amount)) ?></td>
                                    <td><?= $item['balance_after'] !== null && $item['balance_after'] !== '' ? e(money_fmt((float)$item['balance_after'])) : '<span class="muted">—</span>' ?></td>
                                    <td><span class="<?= e(badge_class($statusText)) ?>"><?= e(ucwords(str_replace(['_', '-'], ' ', $statusText))) ?></span></td>
                                    <td><?= e($item['note'] !== '' ? $item['note'] : '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty">
                    <div class="empty-icon">$</div>
                    <h2>No payout history yet</h2>
                    <p>When eligible orders release, payout requests are submitted, payouts are paid, or refunds and reversals affect your seller balance, those read-only ledger records will appear here.</p>
                </div>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
