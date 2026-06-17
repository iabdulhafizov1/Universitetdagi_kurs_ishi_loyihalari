<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => "Faqat POST so'rov qabul qilinadi"]);
    exit;
}

$raw   = file_get_contents('php://input');
$input = json_decode($raw, true) ?? [];

$name    = trim((string)($input['name']    ?? ''));
$email   = trim((string)($input['email']   ?? ''));
$type    = trim((string)($input['type']    ?? 'boshqa'));
$message = trim((string)($input['message'] ?? ''));
$imageB64 = (string)($input['image'] ?? '');

// ── Validatsiya ──────────────────────────────────────────────────────────
if (empty($name)) {
    echo json_encode(['success' => false, 'error' => "Ism kiritilishi shart"]);
    exit;
}
if (empty($email)) {
    echo json_encode(['success' => false, 'error' => "Gmail manzili kiritilishi shart"]);
    exit;
}
if (!preg_match('/^[a-zA-Z0-9._%+-]+@gmail\.com$/i', $email)) {
    echo json_encode(['success' => false, 'error' => "Faqat @gmail.com manzili qabul qilinadi"]);
    exit;
}

$allowedTypes = ['taklif', 'xato', 'savol', 'boshqa'];
if (!in_array($type, $allowedTypes, true)) {
    $type = 'boshqa';
}

$imagePath = null;
$ext       = 'png';

if ($type === 'xato') {
    if (empty($imageB64) || !preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,/i', $imageB64)) {
        echo json_encode(['success' => false, 'error' => "Ekran nusxasi shart (faqat xato bildirish uchun)"]);
        exit;
    }
    if (strlen($imageB64) > 8 * 1024 * 1024) { // ~6 MB rasm cheklovi
        echo json_encode(['success' => false, 'error' => "Rasm hajmi juda katta (maksimum 6 MB)"]);
        exit;
    }
    $message = ''; // xato turida xabar tanasi yo'q
} else {
    if (empty($message)) {
        echo json_encode(['success' => false, 'error' => "Xabar bo'sh bo'lmasligi kerak"]);
        exit;
    }
    if (mb_strlen($message) > 5000) {
        echo json_encode(['success' => false, 'error' => "Xabar juda uzun (maksimum 5000 belgi)"]);
        exit;
    }
    $imageB64 = '';
}

// ── Yozuv yaratish ───────────────────────────────────────────────────────
$entryId = uniqid('fb_', true);

if ($type === 'xato' && !empty($imageB64)) {
    $uploadsDir = __DIR__ . '/uploads';
    if (!is_dir($uploadsDir)) @mkdir($uploadsDir, 0755, true);

    [$meta, $data] = explode(',', $imageB64, 2);
    $ext = preg_match('/image\/(png|jpeg|jpg|webp)/i', $meta, $m) ? strtolower($m[1]) : 'png';
    if ($ext === 'jpeg') $ext = 'jpg';
    $decoded = base64_decode($data, true);
    if ($decoded !== false) {
        $imagePath = $uploadsDir . '/' . $entryId . '.' . $ext;
        @file_put_contents($imagePath, $decoded, LOCK_EX);
    }
}

$entry = [
    'id'        => $entryId,
    'timestamp' => date('Y-m-d H:i:s'),
    'ip'        => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
    'name'      => mb_substr($name,  0, 100),
    'email'     => mb_substr($email, 0, 100),
    'type'      => $type,
    'message'   => $message,
    'image'     => $imagePath ? basename($imagePath) : null,
];

// ── Mahalliy JSON ga saqlash (zaxira) ────────────────────────────────────
$file    = __DIR__ . '/feedback.json';
$entries = [];

if (file_exists($file)) {
    $existing = @file_get_contents($file);
    if ($existing !== false && $existing !== '') {
        $decoded = json_decode($existing, true);
        if (is_array($decoded)) $entries = $decoded;
    }
}
$entries[] = $entry;
@file_put_contents(
    $file,
    json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
    LOCK_EX
);

// ── Email yuborish (PHPMailer + Gmail SMTP) ──────────────────────────────
$emailSent  = false;
$emailError = '';

$phpmailerAutoload = __DIR__ . '/lib/PHPMailer/PHPMailer.php';
if (file_exists($phpmailerAutoload)) {
    require_once __DIR__ . '/lib/PHPMailer/Exception.php';
    require_once __DIR__ . '/lib/PHPMailer/PHPMailer.php';
    require_once __DIR__ . '/lib/PHPMailer/SMTP.php';

    $smtpUser = load_env('SMTP_USER');
    $smtpPass = load_env('SMTP_PASS');
    $smtpTo   = load_env('SMTP_TO') ?: 'ibrohimabdulhafizov33@gmail.com';

    $mailerClass = '\\PHPMailer\\PHPMailer\\PHPMailer';
    if (!empty($smtpUser) && !empty($smtpPass) && class_exists($mailerClass)) {
        $mail = new $mailerClass(true);
        try {
            $mail->isSMTP();
            $mail->Host       = 'smtp.gmail.com';
            $mail->SMTPAuth   = true;
            $mail->Username   = $smtpUser;
            $mail->Password   = $smtpPass;
            $mail->SMTPSecure = 'ssl';
            $mail->Port       = 465;
            $mail->CharSet    = 'UTF-8';

            $mail->setFrom($smtpUser, 'ImloAI Fikr-mulohaza');
            $mail->addAddress($smtpTo);
            $mail->addReplyTo($email, $name);

            $typeLabel = [
                'taklif' => 'Taklif',
                'xato'   => 'Xato bildirish',
                'savol'  => 'Savol',
                'boshqa' => 'Boshqa',
            ][$type] ?? $type;

            $mail->isHTML(true);
            $mail->Subject = "[ImloAI] {$typeLabel} — {$name}";

            $safeName    = htmlspecialchars($name,    ENT_QUOTES, 'UTF-8');
            $safeEmail   = htmlspecialchars($email,   ENT_QUOTES, 'UTF-8');
            $safeTypeLbl = htmlspecialchars($typeLabel,ENT_QUOTES, 'UTF-8');
            $safeMsg     = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));

            $body  = "<div style='font-family:Arial,sans-serif;max-width:600px'>";
            $body .= "<h2 style='color:#0B7285;border-bottom:2px solid #CBF0F7;padding-bottom:8px'>Yangi fikr-mulohaza</h2>";
            $body .= "<table style='width:100%;border-collapse:collapse'>";
            $body .= "<tr><td style='padding:6px 10px;background:#F5F1EB;font-weight:600;width:120px'>Ism</td><td style='padding:6px 10px'>{$safeName}</td></tr>";
            $body .= "<tr><td style='padding:6px 10px;background:#F5F1EB;font-weight:600'>Email</td><td style='padding:6px 10px'>{$safeEmail}</td></tr>";
            $body .= "<tr><td style='padding:6px 10px;background:#F5F1EB;font-weight:600'>Turi</td><td style='padding:6px 10px'>{$safeTypeLbl}</td></tr>";
            $body .= "<tr><td style='padding:6px 10px;background:#F5F1EB;font-weight:600'>Vaqti</td><td style='padding:6px 10px'>{$entry['timestamp']}</td></tr>";
            $body .= "</table>";

            if ($type === 'xato') {
                $body .= "<p style='margin-top:18px;color:#71717A;font-style:italic'>Ekran nusxasi xat oxiriga biriktirilgan.</p>";
                if ($imagePath && file_exists($imagePath)) {
                    $mail->addAttachment($imagePath, 'screenshot.' . $ext);
                }
            } else {
                $body .= "<h3 style='margin-top:18px;color:#3F3F46'>Xabar</h3>";
                $body .= "<div style='padding:14px 18px;background:#FDFBF8;border-left:3px solid #0B7285;border-radius:4px;line-height:1.6'>{$safeMsg}</div>";
            }

            $body .= "<p style='margin-top:24px;font-size:12px;color:#A1A1AA'>Bu xat ImloAI Fikr-mulohaza shaklidan avtomatik yuborildi.</p>";
            $body .= "</div>";

            $mail->Body    = $body;
            $mail->AltBody = "Ism: {$name}\nEmail: {$email}\nTuri: {$typeLabel}\n\n" . ($type === 'xato' ? '[Ekran nusxasi biriktirilgan]' : $message);

            $mail->send();
            $emailSent = true;
        } catch (\Throwable $e) {
            $emailError = $mail->ErrorInfo ?: $e->getMessage();
            error_log("ImloAI feedback mail error: " . $emailError);
        }
    } else {
        $emailError = 'SMTP_USER yoki SMTP_PASS .env faylida sozlanmagan';
    }
} else {
    $emailError = 'PHPMailer kutubxonasi o\'rnatilmagan (lib/PHPMailer/)';
}

echo json_encode([
    'success'    => true,
    'message'    => "Fikr-mulohazangiz qabul qilindi",
    'id'         => $entry['id'],
    'email_sent' => $emailSent,
    'email_note' => $emailSent ? null : $emailError,
], JSON_UNESCAPED_UNICODE);
