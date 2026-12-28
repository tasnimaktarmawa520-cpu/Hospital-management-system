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
if (file_exists(__DIR__ . '/ai_config.php')) {
    require_once __DIR__ . '/ai_config.php';
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    exit('DB connection error.');
}

function hira_ipn_redirect(string $url): void {
    if (!headers_sent()) {
        header('Location: ' . $url);
        exit;
    }
    echo '<script>window.location.href=' . json_encode($url) . ';</script>';
    echo '<noscript><meta http-equiv="refresh" content="0;url=' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"></noscript>';
    exit;
}

$tranId = trim((string) ($_POST['tran_id'] ?? $_GET['tran_id'] ?? ''));
$status = strtoupper(trim((string) ($_POST['status'] ?? $_GET['status'] ?? 'FAILED')));
$valId  = trim((string) ($_POST['val_id'] ?? ''));
$bankTx = trim((string) ($_POST['bank_tran_id'] ?? ''));

if ($tranId === '') {
    http_response_code(400);
    exit('Missing tran_id.');
}

$pStmt = mysqli_prepare($conn, "SELECT id, merchant_ref, gateway, amount, status FROM lab_payments WHERE merchant_ref = ? ORDER BY id DESC LIMIT 1");
if (!$pStmt) {
    http_response_code(500);
    exit('Query failed: ' . mysqli_error($conn));
}
mysqli_stmt_bind_param($pStmt, "s", $tranId);
mysqli_stmt_execute($pStmt);
$pRes = mysqli_stmt_get_result($pStmt);
$payment = $pRes ? mysqli_fetch_assoc($pRes) : null;
mysqli_stmt_close($pStmt);

if (!$payment) {
    http_response_code(404);
    exit('Payment record not found for ' . htmlspecialchars($tranId, ENT_QUOTES, 'UTF-8'));
}

$paymentId = (int) ($payment['id'] ?? 0);
$receiptTarget = 'payment_receipt.php?ref=' . urlencode($tranId);
$labBackTarget = file_exists(__DIR__ . '/lab_tests.php') ? 'lab_tests.php' : 'Lab_tests.php';

if (strtolower((string) $payment['status']) === 'paid') {
    hira_ipn_redirect($receiptTarget);
}

$storeId   = defined('SSLCOMMERZ_STORE_ID') ? SSLCOMMERZ_STORE_ID : '';
$storePw   = defined('SSLCOMMERZ_STORE_PASS') ? SSLCOMMERZ_STORE_PASS : '';
$isSandbox = defined('SSLCOMMERZ_SANDBOX') ? SSLCOMMERZ_SANDBOX : true;

if ($status === 'VALID' && $valId !== '' && $storeId !== '' && $storePw !== '') {
    $host = $isSandbox ? 'sandbox.sslcommerz.com' : 'securepay.sslcommerz.com';
    $url  = "https://{$host}/validator/api/validationserverAPI.php?val_id="
          . urlencode($valId) . '&store_id=' . urlencode($storeId) . '&store_passwd=' . urlencode($storePw) . '&format=json';
    $verify = json_decode((string) @file_get_contents($url), true);
    if (is_array($verify) && (($verify['status'] ?? '') !== 'VALID' || abs((float) ($verify['amount'] ?? 0) - (float) $payment['amount']) > 0.01)) {
        $status = 'FAILED';
    }
}

$payload = json_encode($_POST ?: $_GET);

if ($status === 'VALID' || $status === 'PAID') {
    $gwPrefix = strtoupper(substr((string) $payment['gateway'], 0, 3));
    $trxId    = $bankTx !== '' ? $bankTx : ($gwPrefix . date('ymd') . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)));

    if ($paymentId > 0) {
        $uPay = mysqli_prepare($conn, "UPDATE lab_payments SET status = 'paid', val_id = ?, trx_id = ?, raw_payload = ? WHERE id = ?");
        if ($uPay) {
            mysqli_stmt_bind_param($uPay, "sssi", $valId, $trxId, $payload, $paymentId);
            mysqli_stmt_execute($uPay);
            mysqli_stmt_close($uPay);
        }
    } else {
        $uPay = mysqli_prepare($conn, "UPDATE lab_payments SET status = 'paid', val_id = ?, trx_id = ?, raw_payload = ? WHERE merchant_ref = ?");
        if ($uPay) {
            mysqli_stmt_bind_param($uPay, "ssss", $valId, $trxId, $payload, $tranId);
            mysqli_stmt_execute($uPay);
            mysqli_stmt_close($uPay);
        }
    }

    $uOrd = mysqli_prepare($conn, "UPDATE lab_orders SET payment_status = 'Paid', trx_id = ? WHERE merchant_ref = ?");
    if ($uOrd) {
        mysqli_stmt_bind_param($uOrd, "ss", $trxId, $tranId);
        mysqli_stmt_execute($uOrd);
        mysqli_stmt_close($uOrd);
    }

    hira_ipn_redirect($receiptTarget);
}

if ($paymentId > 0) {
    $uPay = mysqli_prepare($conn, "UPDATE lab_payments SET status = 'failed', raw_payload = ? WHERE id = ?");
    if ($uPay) {
        mysqli_stmt_bind_param($uPay, "si", $payload, $paymentId);
        mysqli_stmt_execute($uPay);
        mysqli_stmt_close($uPay);
    }
} else {
    $uPay = mysqli_prepare($conn, "UPDATE lab_payments SET status = 'failed', raw_payload = ? WHERE merchant_ref = ?");
    if ($uPay) {
        mysqli_stmt_bind_param($uPay, "ss", $payload, $tranId);
        mysqli_stmt_execute($uPay);
        mysqli_stmt_close($uPay);
    }
}

$uOrd = mysqli_prepare($conn, "UPDATE lab_orders SET payment_status = 'Failed' WHERE merchant_ref = ?");
if ($uOrd) {
    mysqli_stmt_bind_param($uOrd, "s", $tranId);
    mysqli_stmt_execute($uOrd);
    mysqli_stmt_close($uOrd);
}

$_SESSION['flash'] = ['type' => 'error', 'msg' => "Payment failed or cancelled for {$tranId}."];
hira_ipn_redirect($labBackTarget);
```[cite: 49]

