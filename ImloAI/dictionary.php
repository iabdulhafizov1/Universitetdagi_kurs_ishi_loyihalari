<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

$apiKey = load_anthropic_key();
if (empty($apiKey) || !str_starts_with($apiKey, 'sk-ant-')) {
    http_response_code(503);
    echo json_encode(['found' => false, 'hint' => "ANTHROPIC_API_KEY .env faylida topilmadi"]);
    exit;
}

$word = trim($_GET['word'] ?? '');
if (empty($word)) {
    echo json_encode(['found' => false, 'hint' => "So'z kiritilmadi"]);
    exit;
}
if (mb_strlen($word) > 100) {
    echo json_encode(['found' => false, 'hint' => "So'z juda uzun"]);
    exit;
}

// ── Kesh tekshiruvi ──────────────────────────────────────────────────────
$cacheDir  = __DIR__ . '/cache';
$cacheTtl  = 30 * 24 * 3600; // 30 kun
$cacheKey  = md5(mb_strtolower($word, 'UTF-8'));
$cacheFile = $cacheDir . '/dict_' . $cacheKey . '.json';

if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}

if (is_file($cacheFile) && time() - filemtime($cacheFile) < $cacheTtl) {
    $cached = @file_get_contents($cacheFile);
    if ($cached !== false && $cached !== '') {
        echo $cached;
        exit;
    }
}

// ── Claude API so'rovi ───────────────────────────────────────────────────
$system = <<<'PROMPT'
Siz o'zbek tili lug'at mutaxassisisiz. Foydalanuvchi so'z beradi.

So'z bir nechta turli ma'noga ega bo'lishi mumkin (omonim, shakldosh). Har bir ma'noni ALOHIDA ko'rsating.

Agar so'z o'zbek tilida mavjud bo'lsa, quyidagi JSON formatida javob bering:
{
  "found": true,
  "title": "so'zning asosiy shakli",
  "meanings": [
    {
      "pos": "so'z turkumi (ot, fe'l, sifat, ravish, yukl...)",
      "extract": "bu ma'nodagi to'liq izoh",
      "examples": ["misol gap 1", "misol gap 2"],
      "synonyms": ["sinonim1", "sinonim2"],
      "antonyms": ["antonim1", "antonim2"]
    }
  ]
}

Misol: "olma" so'zi uchun:
- 1-ma'no: ot — meva turi
- 2-ma'no: fe'l — "olmoq" fe'lining buyruq mayli (ol + ma = olma, inkor)

Agar so'z o'zbek tilida mavjud bo'lmasa:
{"found": false, "hint": "Bu so'z o'zbek tilida topilmadi"}

Faqat JSON qaytaring, boshqa hech narsa yozmang.
PROMPT;

$payload = json_encode([
    'model'       => 'claude-haiku-4-5-20251001',
    'max_tokens'  => 1024,
    'temperature' => 0,
    'system'      => $system,
    'messages'    => [
        ['role' => 'user', 'content' => $word]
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
    'timeout'       => 20,
    'ignore_errors' => true,
]]);

$resp = @file_get_contents('https://api.anthropic.com/v1/messages', false, $ctx);
if ($resp === false) {
    http_response_code(503);
    echo json_encode(['found' => false, 'hint' => "Claude API ga ulanib bo'lmadi"]);
    exit;
}

$apiData = json_decode($resp, true);

if (isset($apiData['error'])) {
    $errMsg = $apiData['error']['message'] ?? "Noma'lum xato";
    http_response_code(502);
    echo json_encode(['found' => false, 'hint' => 'API xato: ' . $errMsg]);
    exit;
}

$rawText = $apiData['content'][0]['text'] ?? null;
if ($rawText === null) {
    echo json_encode(['found' => false, 'hint' => 'Claude javobida matn topilmadi']);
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
if (!is_array($result)) {
    echo json_encode(['found' => false, 'hint' => "Javobni parse qilib bo'lmadi"]);
    exit;
}

// Natijani tayyorlash
if (!empty($result['found'])) {
    $meanings = $result['meanings'] ?? [];
    if (empty($meanings) && !empty($result['extract'])) {
        $meanings = [[
            'pos'      => $result['pos']      ?? '',
            'extract'  => $result['extract']  ?? '',
            'examples' => $result['examples'] ?? [],
            'synonyms' => $result['synonyms'] ?? [],
            'antonyms' => $result['antonyms'] ?? [],
        ]];
    }
    $response = json_encode([
        'found'    => true,
        'title'    => $result['title'] ?? $word,
        'meanings' => $meanings,
        'model'    => 'claude-haiku-4-5-20251001',
    ], JSON_UNESCAPED_UNICODE);
} else {
    $response = json_encode([
        'found' => false,
        'hint'  => $result['hint'] ?? "Bu so'z topilmadi",
    ], JSON_UNESCAPED_UNICODE);
}

// Keshga saqlash va natijani qaytarish
@file_put_contents($cacheFile, $response, LOCK_EX);
echo $response;
