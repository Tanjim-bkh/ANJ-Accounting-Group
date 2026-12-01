<?php
/* Sends the homepage quote form to the firm's inbox.

   The form posts here (index.html: data-endpoint="send-quote.php"). system.js sends it with fetch and
   Accept: application/json and shows its own "sent" / "not sent" line from the status code; a browser
   without JavaScript posts the form normally and is sent back to the form.

   GoDaddy shared (cPanel) hosting blocks connections to outside mail servers, so this uses PHP's mail(),
   which hands the message to GoDaddy's own relay on the server. No mailbox password is needed. For it to
   land in the inbox rather than spam, the domain's SPF record must include GoDaddy's servers, and cPanel's
   Email Routing must be set to "Remote Mail Exchanger" when the inbox is hosted elsewhere (Microsoft 365,
   GoDaddy Professional Email): see the setup notes given with this file. */

declare(strict_types=1);

const MAIL_TO    = 'accounts@anjaccountinggroup.com.au';
const MAIL_FROM  = 'website@anjaccountinggroup.com.au';   // must be an address on the site's own domain
const FROM_NAME  = 'ANJ website';
const RATE_MAX   = 5;     // submissions allowed from one IP address ...
const RATE_SPAN  = 600;   // ... per this many seconds

/* the form's fields, in the order the email lists them: name => [label, max length] */
const FIELDS = [
    'name'             => ['Name', 120],
    'email'            => ['Email', 200],
    'business'         => ['Type of business', 200],
    'transactions'     => ['Transactions a month', 50],
    'book_appointment' => ['Book an appointment', 10],
    'preferred_date'   => ['Preferred date', 60],
    'preferred_time'   => ['Preferred time', 60],
    'message'          => ['What they need', 5000],
];

$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

// never let a PHP error reach the visitor as a "200 OK" (the page would then say the request went through)
ini_set('display_errors', '0');
set_error_handler(function (int $no, string $msg, string $file, int $line): bool {
    if (!(error_reporting() & $no)) return false;   // a warning silenced with @ stays silent
    throw new ErrorException($msg, 0, $no, $file, $line);
});
set_exception_handler(function (Throwable $e): void {
    error_log('send-quote.php: ' . $e->getMessage());
    finish(500, 'The message could not be sent.');
});

function finish(int $status, string $error = ''): never
{
    global $wantsJson;
    if ($wantsJson) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($error === '' ? ['ok' => true] : ['ok' => false, 'error' => $error]);
    } else {
        // a browser without JavaScript: back to the form, with the outcome in the address
        header('Location: ./?quote=' . ($status < 300 ? 'sent' : 'failed') . '#quote', true, 303);
    }
    exit;
}

/* the first $max characters of UTF-8 text (no mbstring needed; invalid UTF-8 becomes empty) */
function cut(string $v, int $max): string
{
    return preg_match('/^.{0,' . $max . '}/su', $v, $m) ? $m[0] : '';
}

/* one line of text: no line breaks (they would let someone add email headers), trimmed, capped */
function line(string $v, int $max): string
{
    return cut(trim(preg_replace('/[\r\n\t]+/', ' ', $v) ?? ''), $max);
}

/* text for an email header: plain ASCII as is, anything else as RFC 2047 UTF-8 words of at most 45 bytes */
function enc(string $v): string
{
    if (!preg_match('/[^\x20-\x7E]/', $v)) return $v;
    $words = []; $chunk = '';
    foreach (preg_split('//u', $v, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
        if (strlen($chunk . $ch) > 45) { $words[] = $chunk; $chunk = ''; }
        $chunk .= $ch;
    }
    if ($chunk !== '') $words[] = $chunk;
    return implode("\r\n ", array_map(fn ($w) => '=?UTF-8?B?' . base64_encode($w) . '?=', $words));
}

/* a display name for From/Reply-To: encoded when not ASCII, otherwise a quoted string */
function displayName(string $v): string
{
    return preg_match('/[^\x20-\x7E]/', $v) ? enc($v) : '"' . addcslashes($v, '"\\') . '"';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    finish(405, 'Use POST.');
}

// honeypot: a field people never see. Bots fill it; pretend it worked so they move on
if (trim((string)($_POST['website'] ?? '')) !== '') {
    finish(200);
}

// read and tidy every field
$in = [];
foreach (FIELDS as $key => [, $max]) {
    $raw = is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
    $in[$key] = $key === 'message'
        ? cut(trim(str_replace("\r\n", "\n", $raw)), $max)
        : line($raw, $max);
}

if ($in['name'] === '' || $in['message'] === '') {
    finish(422, 'Name and message are required.');
}
if (!filter_var($in['email'], FILTER_VALIDATE_EMAIL)) {
    finish(422, 'The email address is not valid.');
}

// a simple limit per IP address, kept in the server's temp folder
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$stamp = sys_get_temp_dir() . '/anj-quote-' . hash('sha256', $ip);
$now = time();
$recent = array_filter(
    is_file($stamp) ? array_map('intval', explode(',', (string)file_get_contents($stamp))) : [],
    fn (int $t) => $t > $now - RATE_SPAN
);
if (count($recent) >= RATE_MAX) {
    finish(429, 'Too many requests. Please try again in a few minutes.');
}

// the email
$rows = [];
foreach (FIELDS as $key => [$label]) {
    if ($key === 'message' || $in[$key] === '') continue;
    $rows[] = str_pad($label . ':', 22) . $in[$key];
}
$body = "New quote request from the website.\n\n"
      . implode("\n", $rows)
      . "\n\nWhat they need:\n" . $in['message']
      . "\n\n--\nReply to this email to answer " . $in['name'] . " directly.\n"
      . 'Sent ' . (new DateTimeImmutable('now', new DateTimeZone('Australia/Sydney')))->format('j M Y, g:i a') . " (Sydney time)\n";

$subject = 'Quote request: ' . $in['name'] . ($in['book_appointment'] === 'Yes' ? ' (wants an appointment)' : '');

$headers = implode("\r\n", [
    'From: ' . displayName(FROM_NAME) . ' <' . MAIL_FROM . '>',
    'Reply-To: ' . displayName($in['name']) . ' <' . $in['email'] . '>',
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    'X-Mailer: ANJ website form',
]);

// -f sets the envelope sender to the domain's own address, which SPF checks
$sent = mail(MAIL_TO, enc($subject), $body, $headers, '-f' . MAIL_FROM);

if (!$sent) {
    error_log('send-quote.php: mail() returned false');
    finish(500, 'The message could not be sent.');
}

$recent[] = $now;
@file_put_contents($stamp, implode(',', $recent), LOCK_EX);
finish(200);
