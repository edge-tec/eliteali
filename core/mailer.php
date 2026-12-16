<?php

class Mailer {

    private static function getConfig(): array {
        return [
            'host'       => setting('smtp_host', ''),
            'port'       => (int)setting('smtp_port', 587),
            'user'       => setting('smtp_user', ''),
            'pass'       => setting('smtp_pass', ''),
            'from'       => setting('smtp_from', ''),
            'name'       => setting('smtp_name', setting('site_name', 'eliteali.com')),
            'encryption' => setting('smtp_encryption', 'tls'),
        ];
    }

    /**
     * Resolve a customisable email template.
     * Admin can override subject & body per $key via Settings → Email Templates.
     * {{placeholder}} tokens in both subject and body are replaced with $vars.
     */
    private static function resolveTemplate(string $key, string $defaultSubject, string $defaultBody, array $vars = []): array {
        $subject = setting('email_tpl_subject_' . $key, $defaultSubject);
        $body    = setting('email_tpl_body_'    . $key, $defaultBody);
        foreach ($vars as $k => $v) {
            $subject = str_replace('{{' . $k . '}}', (string)$v, $subject);
            $body    = str_replace('{{' . $k . '}}', (string)$v, $body);
        }
        return [$subject, $body];
    }

    private static function sanitizeHeaderValue(string $val): string {
        return trim(str_replace(["\r", "\n", "\0"], '', $val));
    }

    private static function smtpOk(string $resp, array $expectedPrefixes = ['2', '3']): bool {
        $code = substr(trim($resp), 0, 1);
        return $code !== '' && in_array($code, $expectedPrefixes, true);
    }

    public static function send(string $to, string $toName, string $subject, string $body, bool $isHtml = true): bool {
        $config = self::getConfig();
        if (!$config['host'] || !$config['user']) {
            error_log("Mailer: SMTP not configured");
            return false;
        }

        $safeTo       = self::sanitizeHeaderValue($to);
        $safeToName   = self::sanitizeHeaderValue($toName);
        $safeSubject  = self::sanitizeHeaderValue($subject);
        $safeFrom     = self::sanitizeHeaderValue((string)$config['from']);
        $safeFromName = self::sanitizeHeaderValue((string)$config['name']);
        if ($safeTo === '' || !filter_var($safeTo, FILTER_VALIDATE_EMAIL)) {
            error_log("Mailer: Invalid recipient email");
            return false;
        }

        $socket = null;
        try {
            $boundary   = bin2hex(random_bytes(16));
            $fromHeader = $safeFromName ? "{$safeFromName} <{$safeFrom}>" : $safeFrom;
            $toHeader   = $safeToName ? "{$safeToName} <{$safeTo}>" : $safeTo;
            $date       = date('r');

            $header  = "From: {$fromHeader}\r\n";
            $header .= "To: {$toHeader}\r\n";
            $header .= "Subject: {$safeSubject}\r\n";
            $header .= "Date: {$date}\r\n";
            $header .= "MIME-Version: 1.0\r\n";

            if ($isHtml) {
                $header  .= "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n";
                $msgBody  = "--{$boundary}\r\n";
                $msgBody .= "Content-Type: text/plain; charset=UTF-8\r\n\r\n";
                $msgBody .= strip_tags($body) . "\r\n\r\n";
                $msgBody .= "--{$boundary}\r\n";
                $msgBody .= "Content-Type: text/html; charset=UTF-8\r\n\r\n";
                $msgBody .= self::wrapTemplate($safeSubject, $body) . "\r\n\r\n";
                $msgBody .= "--{$boundary}--";
            } else {
                $header .= "Content-Type: text/plain; charset=UTF-8\r\n";
                $msgBody = $body;
            }
            // RFC 5321 dot-stuffing so lines starting with "." do not terminate DATA early
            $msgBody = (string)preg_replace('/^\./m', '..', $msgBody);

            $socket = self::connectSMTP($config, $boundary);
            if (!$socket) return false;

            $host = self::sanitizeHeaderValue($_SERVER['HTTP_HOST'] ?? 'localhost') ?: 'localhost';
            $r = self::smtpCommand($socket, "EHLO {$host}\r\n");
            if (!self::smtpOk($r, ['2'])) {
                error_log("Mailer: EHLO failed: " . trim($r));
                fclose($socket);
                return false;
            }

            if ($config['encryption'] === 'tls') {
                $r = self::smtpCommand($socket, "STARTTLS\r\n");
                if (!self::smtpOk($r, ['2']) || !@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    error_log("Mailer: STARTTLS failed: " . trim($r));
                    fclose($socket);
                    return false;
                }
                self::smtpCommand($socket, "EHLO {$host}\r\n");
            }

            $r = self::smtpCommand($socket, "AUTH LOGIN\r\n");
            if (!self::smtpOk($r, ['3'])) { error_log("Mailer: AUTH LOGIN rejected: " . trim($r)); fclose($socket); return false; }
            $r = self::smtpCommand($socket, base64_encode($config['user']) . "\r\n");
            if (!self::smtpOk($r, ['3'])) { error_log("Mailer: AUTH user rejected: " . trim($r)); fclose($socket); return false; }
            $r = self::smtpCommand($socket, base64_encode($config['pass']) . "\r\n");
            if (!self::smtpOk($r, ['2'])) { error_log("Mailer: AUTH pass rejected: " . trim($r)); fclose($socket); return false; }

            $r = self::smtpCommand($socket, "MAIL FROM:<{$safeFrom}>\r\n");
            if (!self::smtpOk($r, ['2'])) { error_log("Mailer: MAIL FROM rejected: " . trim($r)); fclose($socket); return false; }
            $r = self::smtpCommand($socket, "RCPT TO:<{$safeTo}>\r\n");
            if (!self::smtpOk($r, ['2'])) { error_log("Mailer: RCPT TO rejected: " . trim($r)); fclose($socket); return false; }
            $r = self::smtpCommand($socket, "DATA\r\n");
            if (!self::smtpOk($r, ['3'])) { error_log("Mailer: DATA rejected: " . trim($r)); fclose($socket); return false; }
            $r = self::smtpCommand($socket, $header . "\r\n" . $msgBody . "\r\n.\r\n");
            if (!self::smtpOk($r, ['2'])) { error_log("Mailer: Message rejected: " . trim($r)); fclose($socket); return false; }

            self::smtpCommand($socket, "QUIT\r\n");
            fclose($socket);
            return true;
        } catch (Throwable $e) {
            if (is_resource($socket)) @fclose($socket);
            error_log("Mailer error: " . $e->getMessage());
            return false;
        }
    }

    private static function connectSMTP(array $config, string $boundary) {
        $protocol = $config['encryption'] === 'ssl' ? 'ssl' : 'tcp';
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer'      => false,
                'verify_peer_name' => false,
                'allow_self_signed'=> true,
            ],
        ]);
        $socket = @stream_socket_client(
            "{$protocol}://{$config['host']}:{$config['port']}",
            $errno, $errstr, 5,
            STREAM_CLIENT_CONNECT,
            $ctx
        );
        if (!$socket) {
            error_log("Mailer: connect to {$config['host']}:{$config['port']} failed ({$errno}: {$errstr})");
            return null;
        }
        stream_context_set_option($socket, 'ssl', 'verify_peer',      false);
        stream_context_set_option($socket, 'ssl', 'verify_peer_name', false);
        stream_context_set_option($socket, 'ssl', 'allow_self_signed',true);
        // Bound every fread/fgets to 5s so a stalled SMTP server cannot block
        // the request long enough to trip Cloudflare's 100s gateway timeout.
        stream_set_timeout($socket, 5);
        $banner = fread($socket, 1024);
        if ($banner === false || (stream_get_meta_data($socket)['timed_out'] ?? false)) {
            error_log("Mailer: SMTP banner read timed out for {$config['host']}");
            fclose($socket);
            return null;
        }
        return $socket;
    }

    private static function smtpCommand($socket, string $cmd): string {
        fwrite($socket, $cmd);
        $response = '';
        while (($line = fgets($socket, 512)) !== false) {
            $response .= $line;
            // SMTP status lines end with " " on the final reply; "-" indicates a continuation.
            if (substr($line, 3, 1) === ' ') break;
            if (stream_get_meta_data($socket)['timed_out'] ?? false) {
                error_log('Mailer: SMTP read timed out mid-command');
                break;
            }
        }
        return $response;
    }

    /**
     * HTML email wrapper. Logo is rendered white (filter:brightness(0) invert(1))
     * so it is clearly visible on the dark email background — matching dark-mode behaviour.
     */
    private static function wrapTemplate(string $subject, string $body): string {
        $siteName = setting('site_name', 'eliteali.com');
        $siteUrl  = defined('SITE_URL') ? SITE_URL : setting('site_url', '');
        $logoPath = setting('logo_path', '');

        if ($logoPath) {
            $logoUrl   = rtrim($siteUrl, '/') . $logoPath;
            // Invert to white for dark background (matches dark-mode logo behaviour)
            $logoBlock = "<img src=\"{$logoUrl}\" alt=\"{$siteName}\" style=\"max-height:40px;max-width:180px;object-fit:contain;filter:brightness(0) invert(1);\">";
        } else {
            $logoBlock = "<h1 style=\"color:#fff;font-size:22px;margin:0;font-weight:700\">{$siteName}</h1>";
        }

        return <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"><style>
body{font-family:Inter,Arial,sans-serif;background:#0d1117;margin:0;padding:20px}
.container{max-width:600px;margin:0 auto;background:#161b27;border-radius:12px;overflow:hidden;border:1px solid #1e2a3a}
.header{background:linear-gradient(135deg,#7c3aed,#06b6d4);padding:28px 32px;text-align:center}
.body{padding:32px;color:#94a3b8;line-height:1.7;font-size:15px}
.body h2{color:#f1f5f9;font-size:18px}
.footer{padding:20px 32px;text-align:center;font-size:12px;color:#475569;border-top:1px solid #1e2a3a}
.btn{display:inline-block;padding:12px 28px;background:linear-gradient(135deg,#7c3aed,#06b6d4);color:#fff;border-radius:8px;text-decoration:none;font-weight:600;margin:16px 0}
</style></head>
<body>
<div class="container">
  <div class="header">{$logoBlock}</div>
  <div class="body">{$body}</div>
  <div class="footer">&copy; 2024 {$siteName}. All rights reserved.</div>
</div>
</body>
</html>
HTML;
    }

    // ═══════════════════════════════════════════════════════════════════════
    //  NOTIFICATION METHODS
    //  All use resolveTemplate() so the admin can customise subject & body
    //  from Settings → SMTP / Email → Email Templates.
    //  Available {{placeholders}} are documented per method.
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Affiliate or Advertiser just registered — account pending review.
     * Placeholders: {{username}} {{email}} {{role}} {{site_name}}
     */
    public static function sendRegistration(array $user): bool {
        $siteName = setting('site_name', 'eliteali.com');
        $role     = ucfirst($user['role'] ?? 'affiliate');
        [$subject, $body] = self::resolveTemplate(
            'registration',
            "Welcome to {$siteName} – Registration Received",
            "<h2>Registration Received</h2>
<p>Hi {{username}},</p>
<p>Thank you for registering as a <strong>{$role}</strong> on {$siteName}. Your account is currently under review.</p>
<p>We'll notify you once your account has been approved.</p>",
            ['username' => $user['username'], 'email' => $user['email'], 'site_name' => $siteName, 'role' => $role]
        );
        return self::send($user['email'], $user['username'], $subject, $body);
    }

    /**
     * Account approved by admin.
     * Placeholders: {{username}} {{email}} {{role}} {{site_name}} {{login_url}}
     */
    public static function sendAccountApproved(array $user): bool {
        $siteName = setting('site_name', 'eliteali.com');
        $siteUrl  = defined('SITE_URL') ? SITE_URL : setting('site_url', '');
        $loginUrl = rtrim($siteUrl, '/') . '/login';
        $role     = ucfirst($user['role'] ?? 'affiliate');
        [$subject, $body] = self::resolveTemplate(
            'account_approved',
            "Your {$siteName} Account Has Been Approved!",
            "<h2>Account Approved! 🎉</h2>
<p>Hi {{username}},</p>
<p>Great news! Your <strong>{$role}</strong> account on {$siteName} has been approved. You can now log in and get started.</p>
<a href=\"{{login_url}}\" class=\"btn\">Log In Now</a>",
            ['username' => $user['username'], 'email' => $user['email'], 'site_name' => $siteName, 'role' => $role, 'login_url' => $loginUrl]
        );
        return self::send($user['email'], $user['username'], $subject, $body);
    }

    /**
     * Affiliate submitted a request to join an offer.
     * Placeholders: {{username}} {{email}} {{offer_name}} {{offer_id}} {{site_name}}
     */
    public static function sendOfferApprovalRequest(array $user, array $offer): bool {
        $siteName = setting('site_name', 'eliteali.com');
        [$subject, $body] = self::resolveTemplate(
            'offer_approval_request',
            "Offer Access Request Submitted – {{offer_name}}",
            "<h2>Request Submitted</h2>
<p>Hi {{username}},</p>
<p>Your request to access the offer <strong>{{offer_name}}</strong> has been submitted and is awaiting admin approval.</p>
<p>We'll notify you once a decision has been made.</p>",
            [
                'username'   => $user['username'],
                'email'      => $user['email'],
                'site_name'  => $siteName,
                'offer_name' => $offer['name'] ?? 'Unknown Offer',
                'offer_id'   => (string)($offer['id'] ?? ''),
            ]
        );
        return self::send($user['email'], $user['username'], $subject, $body);
    }

    /**
     * Admin approved the affiliate's offer access.
     * Placeholders: {{username}} {{email}} {{offer_name}} {{offers_url}} {{site_name}}
     */
    public static function sendOfferApproved(array $user, array $offer): bool {
        $siteName  = setting('site_name', 'eliteali.com');
        $siteUrl   = defined('SITE_URL') ? SITE_URL : setting('site_url', '');
        $offersUrl = rtrim($siteUrl, '/') . '/affiliate/offers';
        [$subject, $body] = self::resolveTemplate(
            'offer_approved',
            "Offer Access Approved – {{offer_name}}",
            "<h2>Offer Access Approved! ✅</h2>
<p>Hi {{username}},</p>
<p>Your request to access <strong>{{offer_name}}</strong> has been approved. You can now start promoting this offer.</p>
<a href=\"{{offers_url}}\" class=\"btn\">View My Offers</a>",
            [
                'username'   => $user['username'],
                'email'      => $user['email'],
                'site_name'  => $siteName,
                'offer_name' => $offer['name'] ?? 'Unknown Offer',
                'offers_url' => $offersUrl,
            ]
        );
        return self::send($user['email'], $user['username'], $subject, $body);
    }

    /**
     * Admin rejected the affiliate's offer access.
     * Placeholders: {{username}} {{email}} {{offer_name}} {{site_name}}
     */
    public static function sendOfferRejected(array $user, array $offer): bool {
        $siteName = setting('site_name', 'eliteali.com');
        [$subject, $body] = self::resolveTemplate(
            'offer_rejected',
            "Offer Access Request Declined – {{offer_name}}",
            "<h2>Offer Access Declined</h2>
<p>Hi {{username}},</p>
<p>Unfortunately, your request to access <strong>{{offer_name}}</strong> has been declined.</p>
<p>If you have any questions, please contact your account manager.</p>",
            [
                'username'   => $user['username'],
                'email'      => $user['email'],
                'site_name'  => $siteName,
                'offer_name' => $offer['name'] ?? 'Unknown Offer',
            ]
        );
        return self::send($user['email'], $user['username'], $subject, $body);
    }

    /**
     * Invoice / e-view generated for an affiliate.
     * Placeholders: {{username}} {{email}} {{amount}} {{period}} {{site_name}}
     */
    public static function sendInvoiceGenerated(array $user, float $amount, string $periodStart = '', string $periodEnd = ''): bool {
        $siteName  = setting('site_name', 'eliteali.com');
        $amountFmt = function_exists('formatMoney') ? formatMoney($amount) : '$' . number_format($amount, 2);
        $period    = ($periodStart && $periodEnd) ? "{$periodStart} – {$periodEnd}" : date('Y-m');
        [$subject, $body] = self::resolveTemplate(
            'invoice_generated',
            "Invoice Generated – {{amount}}",
            "<h2>Invoice Generated</h2>
<p>Hi {{username}},</p>
<p>An invoice for <strong>{{amount}}</strong> has been generated for the period <strong>{{period}}</strong>.</p>
<p>Your payment will be processed according to your payment terms.</p>",
            [
                'username'  => $user['username'],
                'email'     => $user['email'],
                'site_name' => $siteName,
                'amount'    => $amountFmt,
                'period'    => $period,
            ]
        );
        return self::send($user['email'], $user['username'], $subject, $body);
    }

    /**
     * Invoice / payment marked as paid.
     * Placeholders: {{username}} {{email}} {{amount}} {{site_name}}
     */
    public static function sendInvoicePaid(array $user, float $amount): bool {
        $siteName  = setting('site_name', 'eliteali.com');
        $amountFmt = function_exists('formatMoney') ? formatMoney($amount) : '$' . number_format($amount, 2);
        [$subject, $body] = self::resolveTemplate(
            'invoice_paid',
            "Payment Sent – {{amount}}",
            "<h2>Payment Processed! 💸</h2>
<p>Hi {{username}},</p>
<p>Your payment of <strong>{{amount}}</strong> has been processed and is on its way to you.</p>
<p>Please allow 1–5 business days depending on your payment method.</p>",
            [
                'username'  => $user['username'],
                'email'     => $user['email'],
                'site_name' => $siteName,
                'amount'    => $amountFmt,
            ]
        );
        return self::send($user['email'], $user['username'], $subject, $body);
    }

    /**
     * A new offer advertisement is created/published — broadcast to all active affiliates.
     * Placeholders: {{username}} {{email}} {{offer_name}} {{payout}} {{payout_type}} {{offers_url}} {{site_name}}
     */
    public static function sendNewOfferAvailable(array $user, array $offer): bool {
        $siteName  = setting('site_name', 'eliteali.com');
        $siteUrl   = defined('SITE_URL') ? SITE_URL : setting('site_url', '');
        $offersUrl = rtrim($siteUrl, '/') . '/affiliate/offers';
        $payoutFmt = function_exists('formatMoney') ? formatMoney((float)($offer['payout'] ?? 0)) : '$' . number_format((float)($offer['payout'] ?? 0), 2);
        [$subject, $body] = self::resolveTemplate(
            'new_offer',
            "New Offer Available – {{offer_name}}",
            "<h2>New Offer Available! 🚀</h2>
<p>Hi {{username}},</p>
<p>A new offer has just been added to the network:</p>
<p><strong>{{offer_name}}</strong><br>
Payout: <strong>{{payout}}</strong> &nbsp;|&nbsp; Type: <strong>{{payout_type}}</strong></p>
<a href=\"{{offers_url}}\" class=\"btn\">View Offer</a>",
            [
                'username'    => $user['username'],
                'email'       => $user['email'],
                'site_name'   => $siteName,
                'offer_name'  => $offer['name'] ?? 'New Offer',
                'payout'      => $payoutFmt,
                'payout_type' => $offer['payout_type'] ?? 'CPA',
                'offers_url'  => $offersUrl,
            ]
        );
        return self::send($user['email'], $user['username'], $subject, $body);
    }

    // ── Legacy / unchanged methods ───────────────────────────────────────────

    public static function sendWelcome(array $user): bool {
        $siteName = setting('site_name', 'eliteali.com');
        $body = "<h2>Welcome to {$siteName}!</h2>
<p>Hi {$user['username']},</p>
<p>Your account has been created successfully. You can now log in and start using the platform.</p>
<p>If you have any questions, don't hesitate to reach out to our support team.</p>";
        return self::send($user['email'], $user['username'], "Welcome to {$siteName}", $body);
    }

    public static function sendEmailVerification(array $user, string $token): bool {
        $siteName = setting('site_name', 'eliteali.com');

        // Build the verification URL with a chain of fallbacks so the link in
        // the email is always reachable, even when the SITE_URL constant in
        // config.php was left blank by the installer.
        $base = defined('SITE_URL') ? trim((string)SITE_URL) : '';
        if ($base === '') {
            $base = trim((string)setting('site_url', ''));
        }
        if ($base === '' && !empty($_SERVER['HTTP_HOST'])) {
            $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base  = $proto . '://' . $_SERVER['HTTP_HOST'];
        }
        $link = rtrim($base, '/') . '/verify-email?token=' . urlencode($token);

        [$subject, $body] = self::resolveTemplate(
            'email_verification',
            "Verify your email – {$siteName}",
            "<h2>Verify your email address</h2>
<p>Hi {{username}},</p>
<p>Click the button below to verify your email address and activate your account.</p>
<p><a href=\"{{verify_link}}\" class=\"btn\">Verify Email</a></p>
<p style='font-size:12px;color:#64748b;margin-top:16px'>If the button doesn't work, copy and paste this link into your browser:<br>{{verify_link}}</p>
<p style='font-size:12px;color:#64748b'>If you did not register, you can safely ignore this email.</p>",
            [
                'username'    => $user['username'] ?? '',
                'email'       => $user['email']    ?? '',
                'site_name'   => $siteName,
                'verify_link' => $link,
            ]
        );
        return self::send($user['email'], $user['username'] ?? '', $subject, $body);
    }

    public static function sendPasswordReset(array $user, string $token): bool {
        $siteName = setting('site_name', 'eliteali.com');

        $base = defined('SITE_URL') ? trim((string)SITE_URL) : '';
        if ($base === '') {
            $base = trim((string)setting('site_url', ''));
        }
        if ($base === '' && !empty($_SERVER['HTTP_HOST'])) {
            $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base  = $proto . '://' . $_SERVER['HTTP_HOST'];
        }
        $link = rtrim($base, '/') . '/reset-password?token=' . urlencode($token);

        [$subject, $body] = self::resolveTemplate(
            'password_reset',
            "Reset your password – {$siteName}",
            "<h2>Reset your password</h2>
<p>Hi {{username}},</p>
<p>You recently requested to reset your password for your {$siteName} account. Click the button below to proceed.</p>
<p><a href=\"{{reset_link}}\" class=\"btn\">Reset Password</a></p>
<p style='font-size:12px;color:#64748b;margin-top:16px'>If the button doesn't work, copy and paste this link into your browser:<br>{{reset_link}}</p>
<p style='font-size:12px;color:#64748b'>If you did not request a password reset, please ignore this email. The link will expire in 1 hour.</p>",
            [
                'username'   => $user['username'] ?? '',
                'email'      => $user['email']    ?? '',
                'site_name'  => $siteName,
                'reset_link' => $link,
            ]
        );
        return self::send($user['email'], $user['username'] ?? '', $subject, $body);
    }

    public static function sendConversionNotice(array $user, array $conversion): bool {
        $amt  = function_exists('formatMoney') ? formatMoney($conversion['payout']) : '$' . number_format((float)$conversion['payout'], 2);
        $body = "<h2>New Conversion!</h2>
<p>Hi {$user['username']},</p>
<p>You have a new conversion worth <strong>{$amt}</strong>.</p>
<p>Status: <strong>{$conversion['status']}</strong></p>";
        return self::send($user['email'], $user['username'], "New Conversion - {$amt}", $body);
    }
}
