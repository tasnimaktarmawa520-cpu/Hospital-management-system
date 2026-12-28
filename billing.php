<?php
date_default_timezone_set('Asia/Dhaka');

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
if (file_exists(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
} elseif (file_exists(__DIR__ . '/auth.php')) {
    require_once __DIR__ . '/auth.php';
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    die('Database connection failed.');
}

if (empty($_SESSION['user_id'])) {
    if (!headers_sent()) {
        header('Location: login.php');
        exit;
    }
    exit('Please login first.');
}

if (!function_exists('h')) {
    function h($v): string {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}

function hira_bill_clean_cash(string $text): string {
    $cleaned = preg_replace('/\bhand\s*cash\b/i', 'Cash', $text);
    return $cleaned !== null ? trim($cleaned) : trim($text);
}

function hira_bill_extract_patient(string $fallback, string $reply): string {
    if (preg_match('/\[Patient:\s*([^\]]+)\]/i', $reply, $m)) {
        $p = trim($m[1]);
        if ($p !== '') return $p;
    }
    return $fallback;
}

function hira_bill_extract_receiver(string $reply): string {
    if (preg_match('/Received by:\s*([^|\[\n]+)/i', $reply, $m)) {
        return trim($m[1]);
    }
    if (preg_match('/\bby\s+([A-Za-z0-9 ._-]+?)(?:\s*\[|\s*\(|\s*\||$)/i', $reply, $m2)) {
        return trim($m2[1]);
    }
    return '';
}

function hira_bill_table_exists(mysqli $conn, string $table): bool {
    $safe = mysqli_real_escape_string($conn, $table);
    $res = @mysqli_query($conn, "SHOW TABLES LIKE '{$safe}'");
    if (!$res) return false;
    $ok = mysqli_num_rows($res) > 0;
    mysqli_free_result($res);
    return $ok;
}

function hira_bill_columns_map(mysqli $conn, string $table): array {
    $cols = [];
    if (!hira_bill_table_exists($conn, $table)) return $cols;
    $res = @mysqli_query($conn, "SHOW COLUMNS FROM `{$table}`");
    if ($res) {
        while ($r = mysqli_fetch_assoc($res)) {
            $cols[strtolower((string) ($r['Field'] ?? ''))] = true;
        }
        mysqli_free_result($res);
    }
    return $cols;
}

$defaultTestCatalog = [
    '2HABF-01' => ['name' => '2 Hours After Breakfast / Glucose (2HABF)', 'fee' => 200.00],
    'BUN-02'   => ['name' => 'Blood Urea / BUN',                          'fee' => 400.00],
    'FBS-03'   => ['name' => 'Fasting Blood Sugar (FBS)',                 'fee' => 200.00],
    'HBA1C-04' => ['name' => 'HbA1c (3-Month Diabetes Average)',          'fee' => 900.00],
    'LIP-05'   => ['name' => 'Lipid Profile (Cholesterol, TG, HDL, LDL)', 'fee' => 600.00],
    'LFT-06'   => ['name' => 'Liver Function Test (LFT)',                 'fee' => 1100.00],
    'CBC-07'   => ['name' => 'Complete Blood Count (CBC) with ESR',       'fee' => 400.00],
    'RBS-08'   => ['name' => 'Random Blood Sugar (RBS)',                  'fee' => 200.00],
    'ECG-09'   => ['name' => '12-Lead ECG',                               'fee' => 350.00],
    'CXR-10'   => ['name' => 'Chest X-Ray (PA View)',                     'fee' => 500.00],
    'USG-11'   => ['name' => 'Ultrasonography Whole Abdomen',             'fee' => 1100.00],
    'DEN-12'   => ['name' => 'Dengue NS1 Antigen',                        'fee' => 700.00],
    'TSH-13'   => ['name' => 'TSH (Thyroid Stimulating Hormone)',         'fee' => 800.00],
];

$testCatalog = $defaultTestCatalog;
if (hira_bill_table_exists($conn, 'lab_tests_catalog')) {
    $tcRes = @mysqli_query($conn, "SELECT code, name, fee FROM lab_tests_catalog");
    if ($tcRes) {
        while ($tr = mysqli_fetch_assoc($tcRes)) {
            $code = strtoupper(trim((string) ($tr['code'] ?? '')));
            if ($code !== '') {
                $testCatalog[$code] = [
                    'name' => (string) ($tr['name'] ?? $code),
                    'fee'  => (float) ($tr['fee'] ?? 0),
                ];
            }
        }
        mysqli_free_result($tcRes);
    }
}

function hira_build_test_items(string $summary, array $catalog, float $fallbackTotal): array {
    $parts = array_values(array_filter(array_map('trim', explode(',', $summary))));
    $items = [];
    foreach ($parts as $raw) {
        $key = strtoupper($raw);
        if (isset($catalog[$key])) {
            $items[] = ['code' => $key, 'name' => $catalog[$key]['name'], 'fee' => (float) $catalog[$key]['fee']];
        } else {
            $items[] = ['code' => $raw, 'name' => $raw, 'fee' => null];
        }
    }
    if (empty($items)) {
        $items[] = ['code' => 'LAB', 'name' => 'Diagnostic Lab Tests', 'fee' => $fallbackTotal];
    }
    return $items;
}

$userId   = (int) ($_SESSION['user_id'] ?? 0);
$userName = (string) ($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['email'] ?? 'Billing Staff');
$role     = strtolower(trim((string) ($_SESSION['role'] ?? 'patient')));
if (in_array($role, ['super_admin', 'administrator'], true)) $role = 'admin';
if (in_array($role, ['billing', 'accountant'], true)) $role = 'billing_staff';

$isBillingOnly = ($role === 'billing_staff');
$isStaff       = in_array($role, ['admin', 'staff', 'billing_staff', 'receptionist'], true);

$ordCols = hira_bill_columns_map($conn, 'lab_orders');
$payCols = hira_bill_columns_map($conn, 'lab_payments');
$usrCols = hira_bill_columns_map($conn, 'users');

$hasOrders   = !empty($ordCols);
$hasPayments = !empty($payCols);
$hasUsers    = !empty($usrCols);
$hasRefCol   = isset($ordCols['merchant_ref']);
$hasPaidCol  = isset($ordCols['paid_amount']);
$hasTrxCol   = isset($ordCols['trx_id']);
$hasReplyCol = isset($ordCols['return_reply']);

function hira_sync_payment_row(mysqli $conn, array $payCols, bool $hasPayments, string $ref, float $totalBill, float $newPaid, float $newDue, string $status, string $trxId, string $paidAt, string $modeTag, string $method): void {
    if (!$hasPayments || $ref === '' || !isset($payCols['merchant_ref'])) return;
    $safeRef = mysqli_real_escape_string($conn, $ref);
    $payloadJson = mysqli_real_escape_string($conn, json_encode([
        'mode'         => $modeTag,
        'method'       => $method,
        'paid_at'      => $paidAt,
        'trx_id'       => $trxId,
        'total_amount' => $totalBill,
        'paid_amount'  => $newPaid,
        'due_amount'   => $newDue,
    ]));
    $pStatus = strtolower($status) === 'refunded' ? 'refunded' : ($newDue <= 0.009 && $totalBill > 0 ? 'paid' : ($newPaid > 0 ? 'partial' : 'initiated'));
    $pSets = [];
    if (isset($payCols['amount']))      $pSets[] = "amount = " . $newPaid;
    if (isset($payCols['status']))      $pSets[] = "status = '{$pStatus}'";
    if (isset($payCols['trx_id']))      $pSets[] = "trx_id = '" . mysqli_real_escape_string($conn, $trxId) . "'";
    if (isset($payCols['raw_payload'])) $pSets[] = "raw_payload = '{$payloadJson}'";
    if (!empty($pSets)) {
        @mysqli_query($conn, "UPDATE lab_payments SET " . implode(', ', $pSets) . " WHERE merchant_ref = '{$safeRef}'");
    }
}

// POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $userId > 0 && $hasOrders) {
    $act = (string) ($_POST['action'] ?? '');

    if ($act === 'delete_bill') {
        $oid = (int) ($_POST['order_id'] ?? 0);
        $ref = trim((string) ($_POST['ref'] ?? ''));

        $whereSql = '';
        if ($oid > 0) {
            $whereSql = "id = " . $oid . ($isStaff ? "" : " AND user_id = " . $userId);
        } elseif ($ref !== '' && $hasRefCol) {
            $safeRef = mysqli_real_escape_string($conn, $ref);
            $whereSql = "merchant_ref = '{$safeRef}'" . ($isStaff ? "" : " AND user_id = " . $userId);
        }

        if ($whereSql !== '') {
            if ($hasPayments && $ref !== '' && isset($payCols['merchant_ref'])) {
                $safeRef = mysqli_real_escape_string($conn, $ref);
                @mysqli_query($conn, "DELETE FROM lab_payments WHERE merchant_ref = '{$safeRef}'");
            }
            @mysqli_query($conn, "DELETE FROM lab_orders WHERE {$whereSql}");
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Bill deleted.'];
        }
        header('Location: billing.php');
        exit;
    }

    if ($act === 'clear_bills' && $isStaff) {
        if ($hasPayments) @mysqli_query($conn, "DELETE FROM lab_payments");
        @mysqli_query($conn, "DELETE FROM lab_orders");
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Billing history cleared.'];
        header('Location: billing.php');
        exit;
    }

    if ($act === 'collect_due' && $isStaff) {
        $oid        = (int) ($_POST['order_id'] ?? 0);
        $collectAmt = max(0.0, (float) ($_POST['collect_amount'] ?? 0));
        $methodIn   = trim((string) ($_POST['payment_method'] ?? 'Cash'));
        if (!in_array($methodIn, ['Cash', 'bKash', 'Nagad', 'Card / Visa'], true)) {
            $methodIn = 'Cash';
        }
        $noteIn = trim((string) ($_POST['billing_note'] ?? ''));

        $q = @mysqli_query($conn, "SELECT * FROM lab_orders WHERE id = {$oid} LIMIT 1");
        $ord = $q ? mysqli_fetch_assoc($q) : null;
        if ($q) mysqli_free_result($q);

        if ($ord) {
            $totalBill = round((float) ($ord['total_amount'] ?? 0), 2);
            $prevPaid  = $hasPaidCol ? round((float) ($ord['paid_amount'] ?? 0), 2) : 0.0;
            $prevDue   = round(max(0.0, $totalBill - $prevPaid), 2);
            $refVal    = (string) (($ord['merchant_ref'] ?? '') ?: ($ord['txn_ref'] ?? '') ?: ($ord['trx_id'] ?? ('ORD-' . $oid)));
            $trxId     = (strcasecmp($methodIn, 'Cash') === 0 ? 'CASH' : 'BILL') . date('ymd') . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            $paidAt    = date('Y-m-d h:i:s A');
            $services  = hira_bill_clean_cash((string) (($ord['tests_summary'] ?? '') ?: ($ord['test_codes'] ?? '') ?: ($ord['tests'] ?? 'Lab Tests')));
            $items     = hira_build_test_items($services, $testCatalog, $totalBill);

            $addAmt  = ($collectAmt > 0) ? min($prevDue, $collectAmt) : $prevDue;
            $newPaid = round(min($totalBill, $prevPaid + $addAmt), 2);
            $newDue  = round(max(0.0, $totalBill - $newPaid), 2);
            $dbSt    = ($newDue <= 0.009) ? 'Paid' : ($newPaid > 0 ? 'Partial' : 'Unpaid');

            $prevReply = (string) ($ord['return_reply'] ?? '');
            $entry     = "Collected BDT " . number_format($addAmt, 0) . " {$methodIn} | Received by: {$userName} ({$paidAt})";
            if ($noteIn !== '') $entry .= " [{$noteIn}]";
            $noteMsg   = $prevReply !== '' ? ($prevReply . " | " . $entry) : $entry;

            $sets = [];
            if (isset($ordCols['payment_status'])) $sets[] = "payment_status = '" . mysqli_real_escape_string($conn, $dbSt) . "'";
            if ($hasPaidCol) $sets[] = "paid_amount = " . $newPaid;
            if ($hasTrxCol)  $sets[] = "trx_id = '" . mysqli_real_escape_string($conn, $trxId) . "'";
            if (isset($ordCols['payment_method'])) $sets[] = "payment_method = '" . mysqli_real_escape_string($conn, $methodIn) . "'";
            if ($hasReplyCol) $sets[] = "return_reply = '" . mysqli_real_escape_string($conn, $noteMsg) . "'";
            if (!empty($sets)) @mysqli_query($conn, "UPDATE lab_orders SET " . implode(', ', $sets) . " WHERE id = {$oid}");

            hira_sync_payment_row($conn, $payCols, $hasPayments, (string) ($ord['merchant_ref'] ?? ''), $totalBill, $newPaid, $newDue, $dbSt, $trxId, $paidAt, 'collect_due', $methodIn);

            $ptName = hira_bill_extract_patient('User #' . (int) ($ord['user_id'] ?? 0), $noteMsg);
            $_SESSION['bill_last_receipt'] = [
                'id' => $oid, 'ref' => $refVal, 'patient' => $ptName, 'received_by' => $userName,
                'services' => $services, 'items' => $items, 'total' => $totalBill, 'paid' => $newPaid, 'due' => $newDue,
                'method' => $methodIn, 'trx_id' => $trxId, 'date' => $paidAt,
                'status' => ($dbSt === 'Paid' ? 'Full Payment' : 'Partial Due'), 'reply' => $entry,
            ];
            $_SESSION['flash'] = ['type' => 'success', 'msg' => "Added BDT " . number_format($addAmt, 2) . " ({$methodIn}) to {$refVal}. Paid: BDT " . number_format($newPaid, 2) . " | Due: BDT " . number_format($newDue, 2)];
        }
        header('Location: billing.php');
        exit;
    }

    if ($act === 'adjust_total' && $isStaff) {
        $oid     = (int) ($_POST['order_id'] ?? 0);
        $adjType = (string) ($_POST['adj_type'] ?? 'extra');
        $adjAmt  = max(0.0, (float) ($_POST['adj_amount'] ?? 0));
        $noteIn  = trim((string) ($_POST['adj_note'] ?? ''));

        $q = @mysqli_query($conn, "SELECT * FROM lab_orders WHERE id = {$oid} LIMIT 1");
        $ord = $q ? mysqli_fetch_assoc($q) : null;
        if ($q) mysqli_free_result($q);

        if ($ord && $adjAmt > 0) {
            $oldTotal = round((float) ($ord['total_amount'] ?? 0), 2);
            $prevPaid = $hasPaidCol ? round((float) ($ord['paid_amount'] ?? 0), 2) : 0.0;
            $refVal   = (string) (($ord['merchant_ref'] ?? '') ?: ($ord['txn_ref'] ?? '') ?: ($ord['trx_id'] ?? ('ORD-' . $oid)));
            $trxId    = (string) (($ord['trx_id'] ?? '') ?: ($ord['txn_ref'] ?? '') ?: ('ADJ' . date('ymd') . $oid));
            $paidAt   = date('Y-m-d h:i:s A');
            $services = hira_bill_clean_cash((string) (($ord['tests_summary'] ?? '') ?: ($ord['test_codes'] ?? '') ?: ($ord['tests'] ?? 'Lab Tests')));
            $methodIn = (string) ($ord['payment_method'] ?? 'Cash');

            if ($adjType === 'extra') {
                $newTotal = round($oldTotal + $adjAmt, 2);
                $label    = "Add +BDT " . number_format($adjAmt, 0);
            } else {
                $newTotal = round(max(0.0, $oldTotal - $adjAmt), 2);
                $label    = "Minus -BDT " . number_format($adjAmt, 0);
            }

            $items   = hira_build_test_items($services, $testCatalog, $newTotal);
            $newPaid = round(min($newTotal, $prevPaid), 2);
            $newDue  = round(max(0.0, $newTotal - $newPaid), 2);
            $dbSt    = ($newTotal > 0 && $newDue <= 0.009) ? 'Paid' : ($newPaid > 0 ? 'Partial' : 'Unpaid');

            $prevReply = (string) ($ord['return_reply'] ?? '');
            $entry     = "{$label} (Total " . number_format($oldTotal, 0) . " -> " . number_format($newTotal, 0) . ") | Received by: {$userName} ({$paidAt})";
            if ($noteIn !== '') $entry .= " [{$noteIn}]";
            $noteMsg   = $prevReply !== '' ? ($prevReply . " | " . $entry) : $entry;

            $sets = ["total_amount = " . $newTotal];
            if ($hasPaidCol) $sets[] = "paid_amount = " . $newPaid;
            if (isset($ordCols['payment_status'])) $sets[] = "payment_status = '" . mysqli_real_escape_string($conn, $dbSt) . "'";
            if ($hasReplyCol) $sets[] = "return_reply = '" . mysqli_real_escape_string($conn, $noteMsg) . "'";
            @mysqli_query($conn, "UPDATE lab_orders SET " . implode(', ', $sets) . " WHERE id = {$oid}");

            hira_sync_payment_row($conn, $payCols, $hasPayments, (string) ($ord['merchant_ref'] ?? ''), $newTotal, $newPaid, $newDue, $dbSt, $trxId, $paidAt, 'adjust_total', $methodIn);

            $ptName = hira_bill_extract_patient('User #' . (int) ($ord['user_id'] ?? 0), $noteMsg);
            $_SESSION['bill_last_receipt'] = [
                'id' => $oid, 'ref' => $refVal, 'patient' => $ptName, 'received_by' => $userName,
                'services' => $services, 'items' => $items, 'total' => $newTotal, 'paid' => $newPaid, 'due' => $newDue,
                'method' => $methodIn, 'trx_id' => $trxId, 'date' => $paidAt,
                'status' => ($dbSt === 'Paid' ? 'Full Payment' : 'Partial Due'), 'reply' => $entry,
            ];
            $_SESSION['flash'] = ['type' => 'success', 'msg' => "{$label} applied on {$refVal}. New Total: BDT " . number_format($newTotal, 2) . " | Due: BDT " . number_format($newDue, 2)];
        }
        header('Location: billing.php');
        exit;
    }

    if ($act === 'refund_bill' && $isStaff) {
        $oid    = (int) ($_POST['order_id'] ?? 0);
        $noteIn = trim((string) ($_POST['refund_note'] ?? ''));

        $q = @mysqli_query($conn, "SELECT * FROM lab_orders WHERE id = {$oid} LIMIT 1");
        $ord = $q ? mysqli_fetch_assoc($q) : null;
        if ($q) mysqli_free_result($q);

        if ($ord) {
            $totalBill = round((float) ($ord['total_amount'] ?? 0), 2);
            $prevPaid  = $hasPaidCol ? round((float) ($ord['paid_amount'] ?? 0), 2) : $totalBill;
            $refVal    = (string) (($ord['merchant_ref'] ?? '') ?: ($ord['txn_ref'] ?? '') ?: ('ORD-' . $oid));
            $trxId     = (string) (($ord['trx_id'] ?? '') ?: ($ord['txn_ref'] ?? '') ?: ('REF' . date('ymd') . $oid));
            $paidAt    = date('Y-m-d h:i:s A');
            $methodIn  = (string) ($ord['payment_method'] ?? 'Cash');

            $prevReply = (string) ($ord['return_reply'] ?? '');
            $entry     = "Refunded BDT " . number_format($prevPaid, 0) . " via {$methodIn} | Received by: {$userName} ({$paidAt})";
            if ($noteIn !== '') $entry .= " [{$noteIn}]";
            $noteMsg   = $prevReply !== '' ? ($prevReply . " | " . $entry) : $entry;

            $sets = ["payment_status = 'Refunded'"];
            if ($hasPaidCol) $sets[] = "paid_amount = 0.00";
            if ($hasReplyCol) $sets[] = "return_reply = '" . mysqli_real_escape_string($conn, $noteMsg) . "'";
            @mysqli_query($conn, "UPDATE lab_orders SET " . implode(', ', $sets) . " WHERE id = {$oid}");

            hira_sync_payment_row($conn, $payCols, $hasPayments, (string) ($ord['merchant_ref'] ?? ''), $totalBill, 0.0, 0.0, 'Refunded', $trxId, $paidAt, 'refund', $methodIn);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => "Bill {$refVal} refunded."];
        }
        header('Location: billing.php');
        exit;
    }
}

$flash = $_SESSION['flash'] ?? null;
$lastReceipt = $_SESSION['bill_last_receipt'] ?? null;
unset($_SESSION['flash'], $_SESSION['bill_last_receipt']);

$q          = trim((string) ($_GET['q'] ?? ''));
$statusFilt = strtolower(trim((string) ($_GET['status'] ?? '')));
$exportMode = strtolower(trim((string) ($_GET['export'] ?? '')));

$bills        = [];
$sumTotal     = 0.0;
$sumPaid      = 0.0;
$sumDue       = 0.0;
$methodTotals = ['bKash' => 0.0, 'Nagad' => 0.0, 'Card / Visa' => 0.0, 'Cash' => 0.0];

if ($hasOrders) {
    $joinSql = '';
    $nameExpr = "CONCAT('User #', o.user_id) AS patient_name";
    if ($hasUsers) {
        $joinSql = " LEFT JOIN users u ON u.id = o.user_id ";
        $parts = [];
        foreach (['full_name', 'name', 'patient_name', 'username', 'email'] as $c) {
            if (isset($usrCols[$c])) $parts[] = "NULLIF(u.`{$c}`, '')";
        }
        if (!empty($parts)) $nameExpr = "COALESCE(" . implode(', ', $parts) . ", CONCAT('User #', o.user_id)) AS patient_name";
    }

    $payJoin = '';
    $paySelect = ", NULL AS pay_amount, NULL AS pay_status, NULL AS raw_payload, NULL AS paid_updated_at";
    if ($hasPayments && $hasRefCol && isset($payCols['merchant_ref'])) {
        $payJoin = " LEFT JOIN lab_payments p ON p.id = (SELECT MAX(p2.id) FROM lab_payments p2 WHERE p2.merchant_ref = o.merchant_ref) ";
        $paySelect = ", p.amount AS pay_amount, p.status AS pay_status, p.raw_payload, p.updated_at AS paid_updated_at";
    }

    $sql = "SELECT o.*, {$nameExpr}{$paySelect} FROM lab_orders o{$joinSql}{$payJoin}";
    if (!$isStaff) $sql .= " WHERE o.user_id = " . $userId;
    $sql .= " ORDER BY o.id DESC LIMIT 500";

    $res = @mysqli_query($conn, $sql);
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $oid       = (int) ($row['id'] ?? 0);
            $ref       = (string) (($row['merchant_ref'] ?? '') ?: ($row['txn_ref'] ?? '') ?: ($row['trx_id'] ?? ('ORD-' . $oid)));
            $replyStr  = (string) ($row['return_reply'] ?? '');
            $patient   = hira_bill_clean_cash(hira_bill_extract_patient((string) ($row['patient_name'] ?? 'Patient'), $replyStr));
            $recBy     = hira_bill_clean_cash(hira_bill_extract_receiver($replyStr));
            $services  = hira_bill_clean_cash((string) (($row['tests_summary'] ?? '') ?: ($row['test_codes'] ?? '') ?: ($row['tests'] ?? 'Lab Tests')));
            $method    = hira_bill_clean_cash((string) ($row['payment_method'] ?? 'Cash'));
            $stRaw     = hira_bill_clean_cash((string) ($row['payment_status'] ?? 'Unpaid'));
            $stLow     = strtolower($stRaw);
            $totalBill = round((float) ($row['total_amount'] ?? 0), 2);
            $trxId     = (string) (($row['trx_id'] ?? '') ?: ($row['txn_ref'] ?? '-'));
            $items     = hira_build_test_items($services, $testCatalog, $totalBill);

            $payload = [];
            if (!empty($row['raw_payload'])) {
                $dec = json_decode((string) $row['raw_payload'], true);
                if (is_array($dec)) $payload = $dec;
            }

            if ($hasPaidCol && isset($row['paid_amount']) && $row['paid_amount'] !== null && $row['paid_amount'] !== '') {
                $paidAmt = (float) $row['paid_amount'];
            } elseif (isset($payload['paid_amount'])) {
                $paidAmt = (float) $payload['paid_amount'];
            } elseif ($stLow === 'paid') {
                $paidAmt = $totalBill;
            } elseif (isset($row['pay_amount']) && strtolower((string) ($row['pay_status'] ?? '')) !== 'initiated') {
                $paidAmt = (float) $row['pay_amount'];
            } else {
                $paidAmt = 0.0;
            }

            $paidAmt     = round(max(0.0, min($totalBill, $paidAmt)), 2);
            $isRefunded  = ($stLow === 'refunded');
            $dueAmt      = $isRefunded ? 0.0 : round(max(0.0, $totalBill - $paidAmt), 2);
            $isPaid      = ($stLow === 'paid') || (!$isRefunded && $dueAmt <= 0.009 && $totalBill > 0 && $paidAmt >= $totalBill);
            $statusBadge = $isRefunded ? 'Refunded' : ($isPaid ? 'Full Payment' : ($paidAmt > 0 ? 'Partial Due' : 'Unpaid'));
            $dateText    = (string) ($payload['paid_at'] ?? ($row['paid_updated_at'] ?? $row['created_at'] ?? '-'));

            if ($statusFilt !== '' && strtolower($statusBadge) !== $statusFilt) continue;
            if ($q !== '') {
                $hay = strtolower($ref . ' ' . $patient . ' ' . $recBy . ' ' . $services . ' ' . $method . ' ' . $trxId);
                if (!str_contains($hay, strtolower($q))) continue;
            }

            $sumTotal += $totalBill;
            if (!$isRefunded) {
                $sumPaid += $paidAmt;
                $mKey = 'Cash';
                if (stripos($method, 'bkash') !== false) $mKey = 'bKash';
                elseif (stripos($method, 'nagad') !== false) $mKey = 'Nagad';
                elseif (stripos($method, 'card') !== false || stripos($method, 'visa') !== false) $mKey = 'Card / Visa';
                $methodTotals[$mKey] += $paidAmt;
            }
            $sumDue += $dueAmt;

            $bills[] = [
                'id' => $oid, 'ref' => $ref, 'user_id' => (int) ($row['user_id'] ?? 0),
                'patient' => $patient, 'received_by' => $recBy, 'services' => $services,
                'items' => $items, 'method' => $method, 'trx_id' => $trxId,
                'date' => $dateText, 'total' => $totalBill, 'paid' => $paidAmt,
                'due' => $dueAmt, 'status' => $statusBadge, 'is_paid' => $isPaid,
                'is_ref' => $isRefunded, 'reply' => $replyStr,
            ];
        }
        mysqli_free_result($res);
    }
}

if ($exportMode === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="HIRA-Billing-Report-' . date('Y-m-d') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Order ID', 'Bill No', 'Patient', 'Received By', 'User ID', 'Services', 'Total (BDT)', 'Paid (BDT)', 'Due (BDT)', 'Method', 'TrxID', 'Status', 'Date', 'Note']);
    foreach ($bills as $b) {
        fputcsv($out, [
            $b['id'], $b['ref'], $b['patient'], $b['received_by'], $b['user_id'], $b['services'],
            number_format($b['total'], 2, '.', ''), number_format($b['paid'], 2, '.', ''), number_format($b['due'], 2, '.', ''),
            $b['method'], $b['trx_id'], $b['status'], $b['date'], $b['reply'],
        ]);
    }
    fclose($out);
    exit;
}

$csvUrl = 'billing.php?' . http_build_query(array_filter(['q' => $q, 'status' => $statusFilt, 'export' => 'csv']));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Billing &amp; Payments - HIRA General Hospital</title>
    <style>
        :root { --teal:#0d9488; --teal-dark:#0f766e; --slate:#0f172a; --bg:#eef4f6; --border:#e2e8f0; }
        * { box-sizing:border-box; font-family:"Segoe UI",Tahoma,Geneva,Verdana,sans-serif; }
        body { margin:0; background:var(--bg); color:var(--slate); }
        .topbar { background:var(--slate); color:#fff; padding:14px 24px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; }
        .brand { font-weight:800; font-size:18px; }
        .nav { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
        .nav a { color:#e2e8f0; text-decoration:none; padding:8px 14px; border-radius:8px; font-weight:600; font-size:14px; }
        .nav a.active { background:var(--teal); color:#fff; }
        .nav a.logout { background:#dc2626; color:#fff; }
        .role-pill { background:var(--teal); color:#fff; font-size:11px; font-weight:800; padding:3px 9px; border-radius:6px; }
        .wrap { max-width:1280px; margin:26px auto; padding:0 18px; }
        .head-row { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:18px; }
        h1 { margin:0; font-size:26px; }
        .flash { background:#dcfce7; color:#166534; border:1px solid #86efac; padding:12px 16px; border-radius:12px; margin-bottom:16px; font-weight:700; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
        .stats { display:grid; grid-template-columns:repeat(3,1fr); gap:14px; margin-bottom:14px; }
        .methods { display:grid; grid-template-columns:repeat(4,1fr); gap:10px; margin-bottom:18px; }
        .m-card { background:#fff; border:1px solid var(--border); border-radius:12px; padding:12px 14px; display:flex; justify-content:space-between; align-items:center; font-size:13.5px; }
        .stat { background:#fff; border:1px solid var(--border); border-radius:14px; padding:16px 18px; box-shadow:0 6px 18px rgba(15,23,42,.04); }
        .stat small { color:#64748b; font-weight:700; font-size:12px; text-transform:uppercase; }
        .stat strong { display:block; margin-top:6px; font-size:22px; color:var(--teal-dark); }
        .stat.due strong { color:#b45309; }
        .card { background:#fff; border:1px solid var(--border); border-radius:16px; padding:20px; box-shadow:0 8px 24px rgba(15,23,42,.05); }
        .toolbar { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px; }
        .filters { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
        .filters input, .filters select { padding:9px 12px; border:1.5px solid #cbd5e1; border-radius:10px; background:#fff; font-size:14px; }
        .btn { background:linear-gradient(135deg,var(--teal),var(--teal-dark)); color:#fff; border:none; padding:8px 13px; border-radius:9px; font-weight:700; cursor:pointer; font-size:13px; text-decoration:none; display:inline-block; }
        .btn-paid { background:#16a34a; color:#fff; }
        .btn-adj { background:#0284c7; color:#fff; }
        .btn-ref { background:#fef3c7; color:#92400e; border:1px solid #fcd34d; }
        .btn-light { background:#e2e8f0; color:#0f172a; }
        .btn-del { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; }
        .btn-clear { background:#dc2626; color:#fff; }
        table { width:100%; border-collapse:collapse; font-size:13.5px; }
        th, td { text-align:left; padding:12px 9px; border-bottom:1px solid var(--border); vertical-align:top; }
        th { color:#475569; font-weight:700; }
        .badge-ok { background:#dcfce7; color:#166534; padding:4px 10px; border-radius:999px; font-size:12px; font-weight:700; white-space:nowrap; }
        .badge-due { background:#fef3c7; color:#92400e; padding:4px 10px; border-radius:999px; font-size:12px; font-weight:700; white-space:nowrap; }
        .act-stack { display:flex; flex-direction:column; gap:7px; min-width:255px; }
        .act-row { display:flex; gap:6px; flex-wrap:wrap; align-items:center; }
        .mini-form { display:flex; gap:5px; flex-wrap:wrap; align-items:center; background:#f8fafc; border:1px solid #e2e8f0; padding:6px 8px; border-radius:9px; }
        .mini-form.cash-box { background:#f0fdf4; border-color:#bbf7d0; }
        .mini-form input, .mini-form select { padding:5px 7px; border:1px solid #cbd5e1; border-radius:7px; font-size:12px; background:#fff; }
        .patient-link { color:var(--slate); font-weight:700; text-decoration:none; }
        .rec-sub { font-size:12px; color:#0f766e; font-weight:600; margin-top:3px; }
        @media (max-width:820px) { .stats, .methods { grid-template-columns:1fr; } }
        @media print { .topbar, .filters, .no-print { display:none !important; } }
    </style>
</head>
<body>
<div class="topbar">
    <div class="brand">+ HIRA General Hospital</div>
    <div class="nav">
        <a href="index.php">Portal Home</a>
        <?php if (!$isBillingOnly): ?>
            <a href="doctors.php">Doctors</a>
            <a href="appointments.php">Appointments</a>
            <a href="lab_tests.php">Lab Tests</a>
        <?php endif; ?>
        <a href="billing.php" class="active">Billing</a>
        <a href="<?= $isStaff ? 'staff_profile.php' : 'patient_profile.php' ?>">Profile</a>
        <?php if ($role === 'admin'): ?><a href="dashboard.php">Dashboard</a><?php endif; ?>
        <?php if ($isStaff): ?><span class="role-pill"><?= h(strtoupper($role)) ?></span><?php endif; ?>
        <a href="logout.php" class="logout">Logout</a>
    </div>
</div>

<div class="wrap">
    <div class="head-row">
        <h1>Billing &amp; Payments</h1>
        <div class="no-print" style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="<?= h($csvUrl) ?>" class="btn">Download All CSV</a>
            <button type="button" onclick="window.print()" class="btn btn-light">Print Statement</button>
            <?php if (!$isBillingOnly): ?>
                <a href="lab_tests.php" class="btn">+ New Lab Order</a>
            <?php endif; ?>
            <?php if (!empty($bills) && $isStaff): ?>
                <form method="POST" onsubmit="return confirm('Delete all billing history?');" style="margin:0;">
                    <input type="hidden" name="action" value="clear_bills">
                    <button type="submit" class="btn btn-clear">Clear History</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flash): ?>
        <div class="flash">
            <span><?= h($flash['msg'] ?? '') ?></span>
            <?php if ($lastReceipt): ?>
                <button type="button" onclick='downloadBillPdf(<?= json_encode($lastReceipt, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)' class="btn">Download Receipt (PDF)</button>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="stats">
        <div class="stat"><small>Total Billed</small><strong><?= number_format($sumTotal, 2) ?> BDT</strong></div>
        <div class="stat"><small>Total Paid</small><strong><?= number_format($sumPaid, 2) ?> BDT</strong></div>
        <div class="stat due"><small>Total Due</small><strong><?= number_format($sumDue, 2) ?> BDT</strong></div>
    </div>

    <div class="methods">
        <?php foreach ($methodTotals as $mName => $mAmt): ?>
            <div class="m-card">
                <strong><?= h($mName) ?></strong>
                <span style="color:var(--teal-dark);font-weight:700;"><?= number_format($mAmt, 0) ?> BDT</span>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <div class="toolbar">
            <h2 style="margin:0;">Invoices &amp; Payment Status (<?= count($bills) ?>)</h2>
            <form method="GET" class="filters">
                <input type="text" name="q" value="<?= h($q) ?>" placeholder="Search ref, patient, test, TrxID...">
                <select name="status">
                    <option value="">All Status</option>
                    <option value="full payment" <?= $statusFilt === 'full payment' ? 'selected' : '' ?>>Full Payment</option>
                    <option value="partial due" <?= $statusFilt === 'partial due' ? 'selected' : '' ?>>Partial Due</option>
                    <option value="unpaid" <?= $statusFilt === 'unpaid' ? 'selected' : '' ?>>Unpaid</option>
                    <option value="refunded" <?= $statusFilt === 'refunded' ? 'selected' : '' ?>>Refunded</option>
                </select>
                <button type="submit" class="btn">Filter</button>
                <?php if ($q !== '' || $statusFilt !== ''): ?><a href="billing.php" class="btn btn-light">Reset</a><?php endif; ?>
            </form>
        </div>

        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr>
                        <th>Bill No</th>
                        <th>Patient</th>
                        <th>Services</th>
                        <th>Total / Paid / Due</th>
                        <th>Method / TrxID</th>
                        <th>Date / Paid At</th>
                        <th>Status</th>
                        <th class="no-print">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($bills)): ?>
                    <tr><td colspan="8">No bills found.</td></tr>
                <?php else: foreach ($bills as $b): ?>
                    <?php
                        $pdfPayload = [
                            'id' => $b['id'], 'ref' => $b['ref'], 'patient' => $b['patient'],
                            'received_by' => $b['received_by'], 'services' => $b['services'],
                            'items' => $b['items'], 'total' => $b['total'], 'paid' => $b['paid'],
                            'due' => $b['due'], 'method' => $b['method'], 'trx_id' => $b['trx_id'],
                            'date' => $b['date'], 'status' => $b['status'], 'reply' => $b['reply'],
                        ];
                    ?>
                    <tr>
                        <td><strong><?= h($b['ref']) ?></strong></td>
                        <td>
                            <a href="patient_profile.php?user_id=<?= (int) $b['user_id'] ?>" class="patient-link"><?= h($b['patient']) ?></a>
                            <?php if ($b['received_by'] !== ''): ?>
                                <div class="rec-sub">Received by: <?= h($b['received_by']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= h($b['services']) ?></td>
                        <td>
                            <div><strong>T:</strong> <?= number_format($b['total'], 2) ?></div>
                            <div><strong>P:</strong> <?= number_format($b['paid'], 2) ?></div>
                            <div style="color:<?= $b['due'] > 0 ? '#b45309' : '#166534' ?>;"><strong>D:</strong> <?= number_format($b['due'], 2) ?></div>
                        </td>
                        <td>
                            <div><strong><?= h($b['method']) ?></strong></div>
                            <div style="font-size:12px;color:#64748b;"><?= h($b['trx_id']) ?></div>
                        </td>
                        <td><?= h($b['date']) ?></td>
                        <td>
                            <span class="<?= $b['is_paid'] ? 'badge-ok' : 'badge-due' ?>"><?= h($b['status']) ?></span>
                            <?php if ($b['reply'] !== ''): ?>
                                <div style="font-size:11.5px;color:#475569;margin-top:4px;max-width:210px;"><?= h($b['reply']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="no-print">
                            <div class="act-stack">
                                <div class="act-row">
                                    <button type="button" onclick='downloadBillPdf(<?= json_encode($pdfPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)' class="btn btn-light">Download PDF</button>
                                    <?php if ($isStaff && !$b['is_ref'] && $b['paid'] > 0): ?>
                                        <form method="POST" onsubmit="return confirm('Refund paid amount for <?= h($b['ref']) ?>?');" style="margin:0;">
                                            <input type="hidden" name="action" value="refund_bill">
                                            <input type="hidden" name="order_id" value="<?= (int) $b['id'] ?>">
                                            <button type="submit" class="btn btn-ref">Refund</button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="POST" onsubmit="return confirm('Delete bill <?= h($b['ref']) ?>?');" style="margin:0;">
                                        <input type="hidden" name="action" value="delete_bill">
                                        <input type="hidden" name="order_id" value="<?= (int) $b['id'] ?>">
                                        <input type="hidden" name="ref" value="<?= h($b['ref']) ?>">
                                        <button type="submit" class="btn btn-del">Delete</button>
                                    </form>
                                </div>

                                <?php if ($isStaff && !$b['is_ref'] && $b['due'] > 0): ?>
                                    <form method="POST" class="mini-form cash-box" style="margin:0;">
                                        <input type="hidden" name="action" value="collect_due">
                                        <input type="hidden" name="order_id" value="<?= (int) $b['id'] ?>">
                                        <input type="number" name="collect_amount" value="<?= (int) ceil($b['due']) ?>" min="1" max="<?= (int) ceil($b['due']) ?>" step="1" style="width:74px;">
                                        <select name="payment_method">
                                            <option value="Cash" selected>Cash</option>
                                            <option value="bKash">bKash</option>
                                            <option value="Nagad">Nagad</option>
                                            <option value="Card / Visa">Card / Visa</option>
                                        </select>
                                        <input type="text" name="billing_note" placeholder="Cash note..." style="width:78px;">
                                        <button type="submit" class="btn btn-paid">Collect Cash</button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($isStaff && !$b['is_ref']): ?>
                                    <form method="POST" class="mini-form" style="margin:0;">
                                        <input type="hidden" name="action" value="adjust_total">
                                        <input type="hidden" name="order_id" value="<?= (int) $b['id'] ?>">
                                        <select name="adj_type">
                                            <option value="extra">Add (+)</option>
                                            <option value="discount">Minus (-)</option>
                                        </select>
                                        <input type="number" name="adj_amount" min="1" step="1" placeholder="BDT" style="width:68px;" required>
                                        <input type="text" name="adj_note" placeholder="Reason..." style="width:78px;">
                                        <button type="submit" class="btn btn-adj">Apply</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function pdfEscape(str) {
    return String(str ?? '')
        .replace(/[^\x20-\x7E]/g, '-')
        .replace(/\\/g, '\\\\')
        .replace(/\(/g, '\\(')
        .replace(/\)/g, '\\)');
}

function downloadBillPdf(d) {
    const billNo = d.ref || ('#' + (d.id || ''));
    const patient = d.patient || 'Patient';
    const recBy = d.received_by || '';
    const method = d.method || 'Cash';
    const status = d.status || '-';
    const trxId = d.trx_id || '-';
    const dateTxt = d.date || '-';

    let stream = '';
    stream += '0.05 0.46 0.43 RG 1.5 w\n54 732 m 558 732 l S\n';
    stream += '0.80 0.84 0.88 RG 0.8 w\n';

    stream += 'BT\n';
    stream += '/F2 18 Tf 1 0 0 1 54 752 Tm (HIRA General Hospital - Rajshahi) Tj\n';
    stream += '/F1 10.5 Tf 1 0 0 1 54 716 Tm (OFFICIAL PAYMENT RECEIPT   |   Bill No: ' + pdfEscape(billNo) + '   |   Status: ' + pdfEscape(status) + ') Tj\n';
    stream += '/F1 10.5 Tf 1 0 0 1 54 696 Tm (Patient: ' + pdfEscape(patient) + (recBy ? ('   |   Received by: ' + pdfEscape(recBy)) : '') + ') Tj\n';
    stream += '/F1 10 Tf 1 0 0 1 54 678 Tm (Method: ' + pdfEscape(method) + '   |   TrxID: ' + pdfEscape(trxId) + '   |   Date: ' + pdfEscape(dateTxt) + ') Tj\n';
    stream += '/F2 11 Tf 1 0 0 1 54 636 Tm (Lab Tests & Charges) Tj\n';
    stream += '/F2 10 Tf 1 0 0 1 54 616 Tm (Test Name) Tj\n';
    stream += '/F2 10 Tf 1 0 0 1 475 616 Tm (Amount) Tj\n';
    stream += 'ET\n';
    stream += '54 609 m 558 609 l S\n';

    let y = 592;
    const items = Array.isArray(d.items) ? d.items : [];
    if (items.length > 0) {
        for (const it of items) {
            const label = (it.name || it.code || 'Lab Test').toString().slice(0, 62);
            const feeTxt = (it.fee !== null && it.fee !== undefined)
                ? ('BDT ' + Number(it.fee).toFixed(2))
                : 'Included';
            stream += 'BT\n';
            stream += '/F1 10 Tf 1 0 0 1 54 ' + y + ' Tm (' + pdfEscape(label) + ') Tj\n';
            stream += '/F1 10 Tf 1 0 0 1 475 ' + y + ' Tm (' + pdfEscape(feeTxt) + ') Tj\n';
            stream += 'ET\n';
            stream += '54 ' + (y - 6) + ' m 558 ' + (y - 6) + ' l S\n';
            y -= 20;
        }
    } else {
        const svc = (d.services || 'Lab Tests').toString().slice(0, 62);
        stream += 'BT\n';
        stream += '/F1 10 Tf 1 0 0 1 54 ' + y + ' Tm (' + pdfEscape(svc) + ') Tj\n';
        stream += '/F1 10 Tf 1 0 0 1 475 ' + y + ' Tm (BDT ' + Number(d.total || 0).toFixed(2) + ') Tj\n';
        stream += 'ET\n';
        y -= 20;
    }

    y -= 14;
    stream += '360 ' + (y + 26) + ' m 558 ' + (y + 26) + ' l S\n';
    stream += 'BT\n';
    stream += '/F2 11.5 Tf 1 0 0 1 365 ' + (y + 8) + ' Tm (Total Bill:) Tj\n';
    stream += '/F2 11.5 Tf 1 0 0 1 475 ' + (y + 8) + ' Tm (BDT ' + Number(d.total || 0).toFixed(2) + ') Tj\n';
    stream += '/F2 11.5 Tf 1 0 0 1 365 ' + (y - 12) + ' Tm (Paid Amount:) Tj\n';
    stream += '/F2 11.5 Tf 1 0 0 1 475 ' + (y - 12) + ' Tm (BDT ' + Number(d.paid || 0).toFixed(2) + ') Tj\n';
    stream += '/F2 11.5 Tf 1 0 0 1 365 ' + (y - 32) + ' Tm (Due Amount:) Tj\n';
    stream += '/F2 11.5 Tf 1 0 0 1 475 ' + (y - 32) + ' Tm (BDT ' + Number(d.due || 0).toFixed(2) + ') Tj\n';
    stream += '/F1 9.5 Tf 1 0 0 1 54 90 Tm (Thank you for choosing HIRA General Hospital - Computer generated receipt.) Tj\n';
    stream += 'ET\n';

    const objects = [
        '1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n',
        '2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n',
        '3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> >>\nendobj\n',
        `4 0 obj\n<< /Length ${stream.length} >>\nstream\n${stream}endstream\nendobj\n`,
        '5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n',
        '6 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n'
    ];

    let pdf = '%PDF-1.4\n';
    const offsets = [0];
    for (const obj of objects) {
        offsets.push(pdf.length);
        pdf += obj;
    }
    const xrefStart = pdf.length;
    pdf += `xref\n0 ${objects.length + 1}\n`;
    pdf += '0000000000 65535 f \n';
    for (let i = 1; i < offsets.length; i++) {
        pdf += String(offsets[i]).padStart(10, '0') + ' 00000 n \n';
    }
    pdf += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xrefStart}\n%%EOF`;

    const blob = new Blob([pdf], { type: 'application/pdf' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `HIRA-Receipt-${(d.ref || d.id || 'cash').toString().replace(/[^A-Za-z0-9_-]/g, '')}.pdf`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1500);
}
</script>
</body>
</html>
