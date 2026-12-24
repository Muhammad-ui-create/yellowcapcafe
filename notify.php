<?php
/*
 * "Be first to know when we open" signup.
 *
 * Emails each signup to the cafe inbox and keeps a copy in a CSV that lives
 * one level ABOVE public_html, so it is never downloadable from the website.
 * Runs on Hostinger (PHP). The GitHub Pages copy cannot run PHP.
 */

const TO_ADDRESS   = 'info@yellowcapcafe.com';
const FROM_ADDRESS = 'info@yellowcapcafe.com';   // must be on our domain or it lands in spam
const MAX_PER_HOUR = 5;                           // per visitor IP, to stop bots flooding the inbox

$storeDir = dirname(__DIR__);                     // .../domains/yellowcapcafe.com (outside public_html)
$csvFile  = $storeDir . '/yellowcap-signups.csv';
$rateFile = $storeDir . '/yellowcap-signups-rate.json';

$wantsJson = stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;

function respond(bool $ok, string $message, bool $wantsJson): void {
    if ($wantsJson) {
        http_response_code($ok ? 200 : 400);
        header('Content-Type: application/json');
        echo json_encode(['ok' => $ok, 'message' => $message]);
    } else {
        // Without JavaScript the browser posted the form directly: send it back to the page.
        header('Location: ./?notified=' . ($ok ? '1' : '0') . '#notify', true, 303);
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

// Honeypot: a field hidden from people. Bots fill it in; pretend it worked.
if (!empty($_POST['website'])) {
    respond(true, 'Thanks!', $wantsJson);
}

$email = trim((string)($_POST['email'] ?? ''));
if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(false, 'Please enter a valid email address.', $wantsJson);
}

// Optional name + message, and which page the form was on (so franchise inquiries stand out).
function clean_text(string $s, int $max, bool $multiline): string {
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace($multiline ? '/[^\P{C}\n]/u' : '/\p{C}/u', ' ', $s) ?? '';
    return trim(mb_substr($s, 0, $max));
}
$name    = clean_text((string)($_POST['name'] ?? ''), 80, false);
$message = clean_text((string)($_POST['message'] ?? ''), 1000, true);
$pages   = ['Home', 'Menu', 'Locations', 'Shop', 'Our story', 'Franchise', 'Hyde Park', 'Rogers Park', 'Downers Grove'];
$page    = in_array($_POST['page'] ?? '', $pages, true) ? $_POST['page'] : 'Website';

// Rate limit by hashed IP (the raw IP is never stored).
$ipKey = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? 'unknown') . '|yellowcap');
$now   = time();
$rates = [];
if (is_readable($rateFile)) {
    $rates = json_decode((string)file_get_contents($rateFile), true) ?: [];
}
foreach ($rates as $k => $times) {
    $rates[$k] = array_values(array_filter($times, fn($t) => $t > $now - 3600));
    if (!$rates[$k]) unset($rates[$k]);
}
if (count($rates[$ipKey] ?? []) >= MAX_PER_HOUR) {
    respond(false, 'Too many tries. Please try again later.', $wantsJson);
}
$rates[$ipKey][] = $now;
@file_put_contents($rateFile, json_encode($rates), LOCK_EX);

// Keep a list for opening day, even if an email goes astray.
// Neutralise spreadsheet formulas in case the file is opened in Excel.
$csvSafe = fn(string $v) => preg_match('/^[=+\-@\t]/', $v) ? "'" . $v : $v;
$header  = ['date', 'email', 'name', 'page', 'message'];
if ($fh = @fopen($csvFile, 'c+')) {
    if (flock($fh, LOCK_EX)) {
        $existing = stream_get_contents($fh);
        if ($existing === '' || $existing === false) {
            fputcsv($fh, $header);
        } elseif (preg_match('/^date,email\r?\n/', $existing)) {
            // Older two-column list: upgrade its header in place, keep every row.
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, implode(',', $header) . "\n" . preg_replace('/^date,email\r?\n/', '', $existing));
        }
        fseek($fh, 0, SEEK_END);
        fputcsv($fh, [gmdate('Y-m-d H:i:s') . ' UTC', $csvSafe($email), $csvSafe($name), $page, $csvSafe($message)]);
        fflush($fh);
        flock($fh, LOCK_UN);
    }
    fclose($fh);
}

// FILTER_VALIDATE_EMAIL rejects line breaks, so the address is safe in a header. The subject is fixed text only.
if ($page === 'Franchise') {
    $subject = 'Franchise inquiry from the website';
} elseif ($message !== '') {
    $subject = 'New message from the website';
} else {
    $subject = 'New signup: notify me when Yellow Cap opens';
}
$body = ($page === 'Franchise' ? "Someone on the Franchise page got in touch.\r\n\r\n" : "Someone wants to hear when Yellow Cap Cafe opens.\r\n\r\n")
      . 'Name: ' . ($name !== '' ? $name : '(not given)') . "\r\n"
      . "Email: {$email}\r\n"
      . "Page: {$page}\r\n"
      . 'Signed up: ' . gmdate('j M Y, H:i') . " UTC\r\n\r\n"
      . 'Message:' . "\r\n" . ($message !== '' ? str_replace("\n", "\r\n", $message) : '(none)') . "\r\n\r\n"
      . "Reply to this email to answer them directly.\r\n";
$body = chunk_split(base64_encode($body));   // plain ASCII on the wire, so nothing on the way can alter it
$fields = [
    'From'                      => 'Yellow Cap website <' . FROM_ADDRESS . '>',
    'Reply-To'                  => $email,
    'Date'                      => gmdate('D, d M Y H:i:s') . ' +0000',
    'Message-ID'                => '<' . bin2hex(random_bytes(16)) . '@yellowcapcafe.com>',
    'MIME-Version'              => '1.0',
    'Content-Type'              => 'text/plain; charset=UTF-8',
    'Content-Transfer-Encoding' => 'base64',
];
$headers = implode("\r\n", array_map(fn($n, $v) => "$n: $v", array_keys($fields), $fields));

// Sign the email so Outlook can verify it. If anything goes wrong, still send it unsigned.
try {
    require_once __DIR__ . '/mail-sign.php';
    $signature = site_mail_signature(['To' => TO_ADDRESS, 'Subject' => $subject] + array_diff_key($fields, ['Message-ID' => 1]), $body, $storeDir);
    if ($signature) $headers = $signature . "\r\n" . $headers;
} catch (Throwable $e) {
}

$sent = @mail(TO_ADDRESS, $subject, $body, $headers, '-f' . FROM_ADDRESS);

$thanks = ($page === 'Franchise' || $message !== '') ? "Thanks! We got your message and we'll be in touch." : "Thanks! We'll let you know when we open.";
respond($sent, $sent ? $thanks : 'Something went wrong. Please try again later.', $wantsJson);
