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
    echo json_encode(['error' => "Faqat POST so'rov qabul qilinadi"]);
    exit;
}

$apiKey = load_anthropic_key();
if (empty($apiKey) || !str_starts_with($apiKey, 'sk-ant-')) {
    http_response_code(503);
    echo json_encode(['error' => "ANTHROPIC_API_KEY .env faylida topilmadi"]);
    exit;
}

$raw   = file_get_contents('php://input');
$input = json_decode($raw, true) ?? [];
$text  = trim($input['text'] ?? '');

if (empty($text)) {
    echo json_encode(['error' => "Matn bo'sh"]);
    exit;
}
if (mb_strlen($text) > 3000) {
    $text = mb_substr($text, 0, 3000);
}

// ── Claude API so'rovi ─────────────────────────────────────────────────────
$system = <<<'PROMPT'
Siz matn formatlash mutaxassisisiz. Vazifangiz: berilgan matnni faqat texnik jihatdan tartibga solish.

BAJARADIGAN VAZIFALAR:
1. Ko'p bo'shliqlarni bitta bo'shliqqa keltirish
2. Alohida gaplar orasiga to'g'ri tinish belgisi qo'yish (nuqta, undov, so'roq)
3. Tinish belgilaridan oldingi keraksiz bo'shliqlarni olib tashlash
4. Tinish belgilaridan keyin bitta bo'shliq bo'lishini ta'minlash
5. Har bir gapning bosh harfini to'g'rilash
6. Ko'p bo'sh qatorlarni birlashtirish (ikki va undan ortiq → bitta)

MUTLAQO TAQIQLANGAN:
— So'zlarni o'zgartirma
— Imlo yoki grammatik xatolarni tuzatma
— Mazmunni o'zgartirma yoki qo'shimcha so'z qo'shma
— Gap tartibini o'zgartirma

Javobni FAQAT quyidagi JSON formatida bering, boshqa hech narsa yozmang:
{"formatted": "formatlangan matn bu yerda"}
PROMPT;

$payload = json_encode([
    'model'      => 'claude-haiku-4-5-20251001',
    'max_tokens' => 2048,
    'system'     => $system,
    'messages'   => [
        ['role' => 'user', 'content' => $text]
    ],
], JSON_UNESCAPED_UNICODE);

$ctx = stream_context_create(['http' => [
    'method'        => 'POST',
    'header'        => implode("\r\n", [
        'Content-Type: application/json',
        'x-api-key: ' . $apiKey,
        'anthropic-version: 2023-06-01',
    ]),
    'content'       => $payload,
    'timeout'       => 30,
    'ignore_errors' => true,
]]);

$resp = @file_get_contents('https://api.anthropic.com/v1/messages', false, $ctx);
if ($resp === false) {
    http_response_code(503);
    echo json_encode(['error' => "Claude API ga ulanib bo'lmadi"]);
    exit;
}

$apiData = json_decode($resp, true);

if (isset($apiData['error'])) {
    $errMsg = $apiData['error']['message'] ?? "Noma'lum xato";
    http_response_code(502);
    echo json_encode(['error' => 'API xato: ' . $errMsg]);
    exit;
}

$rawText = $apiData['content'][0]['text'] ?? null;
if ($rawText === null) {
    http_response_code(502);
    echo json_encode(['error' => 'Claude javobida matn topilmadi']);
    exit;
}

// JSON ajratib olish
$jsonStr = $rawText;
if (preg_match('/```(?:json)?\s*([\s\S]+?)\s*```/', $rawText, $m)) {
    $jsonStr = $m[1];
} elseif (preg_match('/(\{[\s\S]+\})/u', $rawText, $m)) {
    $jsonStr = $m[1];
}

$result = json_decode($jsonStr, true);

// Natijani qaytarish
$formatted = $result['formatted'] ?? $rawText;
if (empty(trim($formatted))) {
    $formatted = $text;
}

echo json_encode([
    'formatted' => $formatted,
    'original'  => $text,
    'model'     => 'claude-haiku-4-5-20251001',
], JSON_UNESCAPED_UNICODE);