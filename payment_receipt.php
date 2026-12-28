<?php
ob_start();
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

function hira_clean_cash_label(string $text): string {
    $cleaned = preg_replace('/\bhand\s*cash\b/i', 'Cash', $text);
    return $cleaned !== null ? trim($cleaned) : trim($text);
}

$role = strtolower(trim((string) ($_SESSION['role'] ?? 'patient')));
if (in_array($role, ['super_admin', 'administrator'], true)) {
    $role = 'admin';
}
if (in_array($role, ['billing', 'accountant'], true)) {
    $role = 'billing_staff';
}
$canMarkPaid = in_array($role, ['admin', 'staff', 'billing_staff', 'receptionist'], true);

$ref = trim((string) ($_GET['ref'] ?? $_POST['ref'] ?? ''));
if ($ref === '') {
    $latest = @mysqli_query($conn, "SELECT merchant_ref FROM lab_orders ORDER BY id DESC LIMIT 1");
    if ($latest && ($r = mysqli_fetch_assoc($latest))) {
        $ref = (string) ($r['merchant_ref'] ?? '');
    }
    if ($latest) mysqli_free_result($latest);
}
if ($ref === '') die('Missing order reference.');

$stmt = mysqli_prepare($conn, "SELECT * FROM lab_orders WHERE merchant_ref = ? LIMIT 1");
if (!$stmt) die('Query failed: ' . mysqli_error($conn));
mysqli_stmt_bind_param($stmt, "s", $ref);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$order = $res ? mysqli_fetch_assoc($res) : null;
mysqli_stmt_close($stmt);

if (!$order) die('Payment receipt not found.');

$payment = null;
$pStmt = mysqli_prepare($conn, "SELECT id, gateway, trx_id, status, amount, raw_payload, updated_at FROM lab_payments WHERE merchant_ref = ? ORDER BY id DESC LIMIT 1");
if ($pStmt) {
    mysqli_stmt_bind_param($pStmt, "s", $ref);
    mysqli_stmt_execute($pStmt);
    $pRes = mysqli_stmt_get_result($pStmt);
    $payment = $pRes ? mysqli_fetch_assoc($pRes) : null;
    mysqli_stmt_close($pStmt);
}

$payload = [];
if (!empty($payment['raw_payload'])) {
    $decoded = json_decode((string) $payment['raw_payload'], true);
    if (is_array($decoded)) $payload = $decoded;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_paid' && $canMarkPaid) {
    $totalBill  = (float) ($order['total_amount'] ?? 0);
    $paidAt     = date('Y-m-d h:i:s A');
    $trxId      = (string) ($order['trx_id'] ?: ('CASH' . date('ymd') . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6))));

    $payload['mode']         = $payload['mode'] ?? 'counter_settle';
    $payload['paid_by']      = (int) $_SESSION['user_id'];
    $payload['paid_at']      = $paidAt;
    $payload['trx_id']       = $trxId;
    $payload['total_amount'] = $totalBill;
    $payload['paid_amount']  = $totalBill;
    $payload['due_amount']   = 0.00;
    $payloadJson             = json_encode($payload);

    $uOrd = mysqli_prepare($conn, "UPDATE lab_orders SET payment_status = 'Paid', trx_id = ? WHERE merchant_ref = ?");
    if ($uOrd) {
        mysqli_stmt_bind_param($uOrd, "ss", $trxId, $ref);
        mysqli_stmt_execute($uOrd);
        mysqli_stmt_close($uOrd);
    }

    if ($payment && !empty($payment['id'])) {
        $pid = (int) $payment['id'];
        $uPay = mysqli_prepare($conn, "UPDATE lab_payments SET amount = ?, status = 'paid', trx_id = ?, raw_payload = ? WHERE id = ?");
        if ($uPay) {
            mysqli_stmt_bind_param($uPay, "dssi", $totalBill, $trxId, $payloadJson, $pid);
            mysqli_stmt_execute($uPay);
            mysqli_stmt_close($uPay);
        }
    } else {
        $uPay = mysqli_prepare($conn, "UPDATE lab_payments SET amount = ?, status = 'paid', trx_id = ?, raw_payload = ? WHERE merchant_ref = ?");
        if ($uPay) {
            mysqli_stmt_bind_param($uPay, "dsss", $totalBill, $trxId, $payloadJson, $ref);
            mysqli_stmt_execute($uPay);
            mysqli_stmt_close($uPay);
        }
    }

    header('Location: payment_receipt.php?ref=' . urlencode($ref));
    exit;
}

$statusRaw  = hira_clean_cash_label((string) ($order['payment_status'] ?? 'Cash Due'));
$methodDisp = hira_clean_cash_label((string) ($order['payment_method'] ?? 'CASH'));
$totalBill  = (float) ($order['total_amount'] ?? 0);
$statusLow  = strtolower(trim($statusRaw));

if (isset($payload['paid_amount'])) {
    $paidAmount = (float) $payload['paid_amount'];
} elseif ($statusLow === 'paid') {
    $paidAmount = $totalBill;
} elseif (isset($payment['amount']) && strtolower((string) ($payment['status'] ?? '')) !== 'initiated') {
    $paidAmount = (float) $payment['amount'];
} else {
    $paidAmount = 0.0;
}

$paidAmount = round(max(0.0, min($totalBill, $paidAmount)), 2);
$dueAmount  = isset($payload['due_amount'])
    ? round(max(0.0, (float) $payload['due_amount']), 2)
    : round(max(0.0, $totalBill - $paidAmount), 2);

if ($statusLow === 'paid' && $dueAmount <= 0.01) {
    $paidAmount = $totalBill;
    $dueAmount  = 0.00;
}

$isPaid    = ($statusLow === 'paid') || ($dueAmount <= 0.009 && $totalBill > 0 && $paidAmount >= $totalBill);
$badgeText = $isPaid ? 'Paid' : ($paidAmount > 0 ? 'Partial Due' : 'Due');

$paidAt      = (string) ($payload['paid_at'] ?? ($isPaid ? ($payment['updated_at'] ?? $order['created_at']) : ($paidAmount > 0 ? ($payment['updated_at'] ?? $order['created_at']) : 'Due (Counter)')));
$phoneRaw    = (string) ($payload['phone'] ?? (stripos($methodDisp, 'CASH') !== false ? 'Cash (Counter)' : 'N/A'));
$phoneMasked = hira_clean_cash_label($phoneRaw);
$receiptNo   = 'RCP-' . str_pad((string) ($payment['id'] ?? $order['id'] ?? 1), 6, '0', STR_PAD_LEFT);
$safeRef     = preg_replace('/[^A-Za-z0-9_-]/', '', $ref);
$labBackHref = file_exists(__DIR__ . '/lab_tests.php') ? 'lab_tests.php' : 'Lab_tests.php';
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Receipt <?= h($receiptNo) ?> - HIRA General Hospital</title>
    <style>
        body { margin:0; font-family:"Segoe UI",sans-serif; background:#eef4f6; padding:30px 14px; color:#0f172a; }
        .slip { max-width:650px; margin:0 auto; background:#fff; border-radius:18px; padding:28px; border:1px solid #e2e8f0; box-shadow:0 16px 40px rgba(15,23,42,.08); }
        .head { display:flex; justify-content:space-between; align-items:flex-start; border-bottom:2px dashed #cbd5e1; padding-bottom:16px; margin-bottom:18px; gap:12px; }
        .badge { padding:6px 14px; border-radius:999px; font-size:12.5px; font-weight:800; }
        .ok { background:#dcfce7; color:#166534; }
        .due { background:#fef3c7; color:#92400e; }
        .row { display:flex; justify-content:space-between; padding:9px 0; border-bottom:1px solid #f1f5f9; font-size:14px; gap:12px; }
        .total { display:flex; justify-content:space-between; padding-top:14px; margin-top:6px; font-size:20px; font-weight:800; color:#0f766e; }
        .due-txt { color:#b45309; }
        .foot-note { margin-top:16px; font-size:12.5px; color:#64748b; text-align:center; }
        .actions { margin-top:22px; display:flex; gap:10px; flex-wrap:wrap; align-items:center; }
        .btn { background:#0d9488; color:#fff; border:none; padding:11px 18px; border-radius:10px; font-weight:700; cursor:pointer; text-decoration:none; font-size:14px; }
        .btn-paid { background:#16a34a; color:#fff; }
        .btn-light { background:#e2e8f0; color:#0f172a; }
        @media print {
            body { background:#fff; padding:0; }
            .slip { box-shadow:none; border:none; }
            .actions, #receiptActions { display:none !important; }
        }
    </style>
</head>
<body>
<div class="slip">
    <div class="head">
        <div>
            <h2 style="margin:0;">HIRA General Hospital</h2>
            <div style="color:#64748b;font-size:13px;">Rajshahi • Official Lab Payment Receipt</div>
            <div style="margin-top:6px;font-size:12.5px;font-weight:700;color:#0f766e;">Receipt No: <?= h($receiptNo) ?></div>
        </div>
        <span class="badge <?= $isPaid ? 'ok' : 'due' ?>"><?= h($badgeText) ?></span>
    </div>

    <div class="row"><span>Invoice Ref</span><strong><?= h($order['merchant_ref']) ?></strong></div>
    <div class="row"><span>Payment Method</span><strong><?= h($methodDisp) ?></strong></div>
    <div class="row"><span>Account / Counter</span><strong><?= h($phoneMasked) ?></strong></div>
    <div class="row"><span>Transaction ID</span><strong><?= h($order['trx_id'] ?: 'Pending Counter') ?></strong></div>
    <div class="row"><span>Diagnostic Tests</span><span><?= h($order['tests_summary']) ?></span></div>
    <div class="row"><span>Order Created</span><span><?= h($order['created_at']) ?></span></div>
    <div class="row"><span>Paid At (BD Time)</span><strong><?= h($paidAt) ?></strong></div>

    <div class="row"><span>Total Bill</span><strong><?= number_format($totalBill, 2) ?> BDT</strong></div>
    <div class="row"><span>Paid Amount</span><strong><?= number_format($paidAmount, 2) ?> BDT</strong></div>
    <div class="total <?= $dueAmount > 0 ? 'due-txt' : '' ?>">
        <span>Due Amount</span>
        <span><?= number_format($dueAmount, 2) ?> BDT</span>
    </div>

    <div class="foot-note">Computer-generated payment receipt. Keep this copy for sample collection &amp; report delivery.</div>

    <div class="actions" id="receiptActions" data-html2canvas-ignore="true">
        <button type="button" onclick="downloadReceiptPdf()" class="btn">Download PDF</button>
        <?php if (!$isPaid && $canMarkPaid): ?>
            <form method="POST" style="margin:0;">
                <input type="hidden" name="action" value="mark_paid">
                <input type="hidden" name="ref" value="<?= h($order['merchant_ref']) ?>">
                <button type="submit" class="btn btn-paid">Mark as Paid</button>
            </form>
        <?php endif; ?>
        <a href="<?= h($labBackHref) ?>" class="btn btn-light">Back to Lab Tests</a>
    </div>
</div>

<script>
(function loadHtml2Pdf() {
    if (window.html2pdf) return;
    const sources = [
        'https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js',
        'https://cdn.jsdelivr.net/npm/html2pdf.js@0.10.1/dist/html2pdf.bundle.min.js',
        'https://unpkg.com/html2pdf.js@0.10.1/dist/html2pdf.bundle.min.js'
    ];
    let i = 0;
    function tryNext() {
        if (i >= sources.length) return;
        const s = document.createElement('script');
        s.src = sources[i++];
        s.async = true;
        s.onerror = tryNext;
        document.body.appendChild(s);
    }
    tryNext();
})();

async function downloadReceiptPdf() {
    const slip = document.querySelector('.slip');
    if (!slip) return;

    if (!window.html2pdf) {
        window.print();
        return;
    }

    const clone = slip.cloneNode(true);
    clone.querySelectorAll('.actions, #receiptActions, [data-html2canvas-ignore="true"]').forEach(n => n.remove());
    clone.style.boxShadow = 'none';
    clone.style.margin = '0 auto';

    const host = document.createElement('div');
    host.style.position = 'fixed';
    host.style.left = '-99999px';
    host.style.top = '0';
    host.style.background = '#ffffff';
    host.appendChild(clone);
    document.body.appendChild(host);

    try {
        await html2pdf().set({
            margin: 10,
            filename: 'payment-receipt-<?= h($safeRef) ?>.pdf',
            image: { type: 'jpeg', quality: 0.98 },
            html2canvas: {
                scale: 2,
                useCORS: true,
                backgroundColor: '#ffffff',
                ignoreElements: (node) => Boolean(
                    node && node.closest && (
                        node.matches('.actions, #receiptActions, [data-html2canvas-ignore="true"]') ||
                        node.closest('.actions, #receiptActions, [data-html2canvas-ignore="true"]')
                    )
                )
            },
            jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
        }).from(clone).save();
    } catch (e) {
        window.print();
    } finally {
        host.remove();
    }
}
</script>
</body>
</html>
