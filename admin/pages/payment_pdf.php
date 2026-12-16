<?php
$db = db();
$id   = (int)($_GET['id'] ?? 0);
$type = ($_GET['type'] ?? 'affiliate') === 'manager' ? 'manager' : 'affiliate';

if ($type === 'manager') {
    $s = $db->prepare("SELECT pr.*, u.username, u.email, u.first_name, u.last_name FROM manager_payment_requests pr LEFT JOIN users u ON u.id=pr.manager_id WHERE pr.id=?");
} else {
    $s = $db->prepare("SELECT pr.*, u.username, u.email, u.first_name, u.last_name FROM payment_requests pr LEFT JOIN users u ON u.id=pr.affiliate_id WHERE pr.id=?");
}
$s->execute([$id]);
$payment = $s->fetch();

if (!$payment) { http_response_code(404); echo 'Payment not found.'; exit; }

$affiliate = ['username' => $payment['username'], 'email' => $payment['email']];
echo generatePaymentReceiptHtml($payment, $affiliate, $type);
exit;
