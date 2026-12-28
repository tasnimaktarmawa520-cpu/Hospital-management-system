<?php
// HIRA General Hospital - Hospital Mail Config (XAMPP + InfinityFree safe)

if (file_exists(__DIR__ . '/ai_secrets.php')) {
    require_once __DIR__ . '/ai_secrets.php';
}

if (!defined('HOSPITAL_MAIL_FROM')) {
    $envFrom = getenv('HOSPITAL_MAIL_FROM');
    define('HOSPITAL_MAIL_FROM', (is_string($envFrom) && trim($envFrom) !== '') ? trim($envFrom) : 'noreply@hirahospital.com');
}

if (!defined('HOSPITAL_MAIL_NAME')) {
    $envName = getenv('HOSPITAL_MAIL_NAME');
    define('HOSPITAL_MAIL_NAME', (is_string($envName) && trim($envName) !== '') ? trim($envName) : 'HIRA General Hospital');
}

if (!defined('HOSPITAL_GMAIL_APP_PASS')) {
    $envPass = getenv('HOSPITAL_GMAIL_APP_PASS');
    define('HOSPITAL_GMAIL_APP_PASS', is_string($envPass) ? trim($envPass) : '');
}

function send_hospital_credentials_mail(
    string $toEmail,
    string $fullName,
    string $role,
    string $tempPass,
    string $loginUrl,
    bool $isReset = false
): array {
    $subject = $isReset
        ? 'HIRA General Hospital - Password Reset'
        : 'HIRA General Hospital - Your Login Credentials';

    $action   = $isReset ? 'reset' : 'created';
    $safeName = htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8');
    $safeRole = htmlspecialchars(strtoupper($role), ENT_QUOTES, 'UTF-8');
    $safeMail = htmlspecialchars($toEmail, ENT_QUOTES, 'UTF-8');
    $safePass = htmlspecialchars($tempPass, ENT_QUOTES, 'UTF-8');
    $safeUrl  = htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8');

    $htmlBody = "
        <div style='font-family:Segoe UI,Arial,sans-serif;color:#0f172a;line-height:1.6;'>
            <h2 style='color:#0f766e;margin-bottom:6px;'>HIRA General Hospital</h2>
            <p>Hello <strong>{$safeName}</strong>,</p>
            <p>Your <strong>{$safeRole}</strong> account has been {$action} by the hospital administrator.</p>
            <div style='background:#f0fdfa;border:1px solid #99f6e4;padding:14px 16px;border-radius:10px;margin:14px 0;'>
                <div><strong>Login URL:</strong> <a href='{$safeUrl}'>{$safeUrl}</a></div>
                <div><strong>Email:</strong> {$safeMail}</div>
                <div><strong>Temporary Password:</strong> <code>{$safePass}</code></div>
            </div>
            <p style='color:#b45309;font-size:13px;'>Please change your password after logging in. Only Admin can reset it later.</p>
        </div>
    ";

    $appPass  = str_replace(' ', '', (string) HOSPITAL_GMAIL_APP_PASS);
    $autoload = __DIR__ . '/vendor/autoload.php';

    if (file_exists($autoload) && $appPass !== '') {
        require_once $autoload;
        if (class_exists('\PHPMailer\PHPMailer\PHPMailer')) {
            try {
                $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
                $mail->isSMTP();
                $mail->Host       = 'smtp.gmail.com';
                $mail->SMTPAuth   = true;
                $mail->Username   = HOSPITAL_MAIL_FROM;
                $mail->Password   = $appPass;
                $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                $mail->Port       = 587;

                $mail->setFrom(HOSPITAL_MAIL_FROM, HOSPITAL_MAIL_NAME);
                $mail->addAddress($toEmail, $fullName);
                $mail->isHTML(true);
                $mail->Subject = $subject;
                $mail->Body    = $htmlBody;

                $mail->send();
                return ['ok' => true, 'msg' => "Sent via Gmail SMTP to {$toEmail}."];
            } catch (\Throwable $e) {
                return ['ok' => false, 'msg' => 'SMTP error: ' . $e->getMessage()];
            }
        }
    }

    if (function_exists('mail') && filter_var(HOSPITAL_MAIL_FROM, FILTER_VALIDATE_EMAIL)) {
        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-type: text/html; charset=UTF-8\r\n";
        $headers .= 'From: ' . HOSPITAL_MAIL_NAME . ' <' . HOSPITAL_MAIL_FROM . ">\r\n";

        $sent = @mail($toEmail, $subject, $htmlBody, $headers);
        if ($sent) {
            return ['ok' => true, 'msg' => "Sent via PHP mail() to {$toEmail}."];
        }
    }

    return ['ok' => false, 'msg' => 'Auto-send unavailable on this host; share credentials manually.'];
}
