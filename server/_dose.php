<?php
// dose/_dose.php - live link for Patrick's Dose Log phone app (built 17 Dec 2026, GROK PC copy in C:\Users\theho\PROJECTS\dose-log\server).
// The phone app (patrickharter624.github.io/dose-log) sends its whole log here each time it changes ("push", needs the
// write key the phone got when Live link was turned on). The view page (dose/view.html#<view code>) reads it ("read",
// needs the view code). Keys are kept only as SHA-256 hashes in /home/<account>/dose-log-private/ (outside every web folder).
// Requests are plain-text POSTs so the phone app can call this from another site with no extra browser check.
declare(strict_types=1);
ini_set('display_errors', '0');

function out(int $code, array $body): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    // Access-Control-Allow-Origin: * comes from the site's main .htaccess (adding it here too doubles it and breaks it).
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function store(): string
{
    $here = str_replace('\\', '/', __DIR__);
    $base = preg_match('~^(.+?)/(public_html|www|htdocs|httpdocs|html)(/|$)~', $here, $m) ? $m[1] : dirname($here, 2);
    $d = $base . '/dose-log-private';
    if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) out(503, ['ok' => false, 'error' => 'storage not available']);
    return $d;
}

function save_file(string $path, string $data): bool
{
    $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $data, LOCK_EX) === false) { @unlink($tmp); return false; }
    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    return true;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    header('Access-Control-Allow-Methods: POST');
    header('Access-Control-Allow-Headers: Content-Type');
    out(204, []);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(405, ['ok' => false, 'error' => 'POST only']);

$raw = file_get_contents('php://input', false, null, 0, 3000000);
$in = json_decode((string)$raw, true);
if (!is_array($in)) out(400, ['ok' => false, 'error' => 'bad request']);
$op = (string)($in['op'] ?? '');
$dir = store();
$keysFile = $dir . '/keys.json';
$dataFile = $dir . '/data.json';
$keys = is_file($keysFile) ? json_decode((string)file_get_contents($keysFile), true) : null;

if ($op === 'claim') {
    // First phone to turn on Live link gets the keys; after that it is locked (reset = remove keys.json on the server).
    if (is_array($keys)) out(409, ['ok' => false, 'error' => 'already set up']);
    $write = bin2hex(random_bytes(24));
    $view = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    $k = ['write' => hash('sha256', $write), 'view' => hash('sha256', $view), 'made' => time()];
    $fh = @fopen($keysFile, 'x');   // x = only if it does not exist yet (two phones at once cannot both win)
    if (!$fh) out(409, ['ok' => false, 'error' => 'already set up']);
    fwrite($fh, json_encode($k)); fclose($fh); @chmod($keysFile, 0600);
    out(200, ['ok' => true, 'write' => $write, 'view' => $view]);
}

if (!is_array($keys)) out(404, ['ok' => false, 'error' => 'not set up']);

if ($op === 'push') {
    if (!hash_equals($keys['write'], hash('sha256', (string)($in['k'] ?? '')))) out(403, ['ok' => false, 'error' => 'wrong key']);
    $d = $in['data'] ?? null;
    if (!is_array($d) || !is_array($d['entries'] ?? null)) out(400, ['ok' => false, 'error' => 'no log']);
    $entries = [];
    foreach ($d['entries'] as $e) {
        if (!is_array($e)) continue;
        $t = (float)($e['t'] ?? 0); $a = (float)($e['a'] ?? 0);
        if ($t > 0 && $a > 0) $entries[] = ['t' => $t, 'a' => $a];
        if (count($entries) >= 50000) break;
    }
    $clean = [
        'entries' => $entries,
        'unit' => mb_substr((string)($d['unit'] ?? 'mg'), 0, 12),
        'goal' => (float)($d['goal'] ?? 0),
        'sentAt' => (float)($in['sentAt'] ?? 0),
        'savedAt' => time(),
    ];
    if (!save_file($dataFile, json_encode($clean))) out(503, ['ok' => false, 'error' => 'could not save']);
    @chmod($dataFile, 0600);
    out(200, ['ok' => true, 'count' => count($entries), 'savedAt' => $clean['savedAt']]);
}

if ($op === 'read') {
    if (!hash_equals($keys['view'], hash('sha256', (string)($in['v'] ?? '')))) out(403, ['ok' => false, 'error' => 'wrong link']);
    $d = is_file($dataFile) ? json_decode((string)file_get_contents($dataFile), true) : null;
    out(200, ['ok' => true, 'now' => time(), 'log' => $d]);
}

out(400, ['ok' => false, 'error' => 'unknown op']);
