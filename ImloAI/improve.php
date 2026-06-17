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

$apiKey = load_anthropic_key();
if (empty($apiKey) || !str_starts_with($apiKey, 'sk-ant-')) {
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => "ANTHROPIC_API_KEY .env faylida topilmadi yoki noto'g'ri"]);
    exit;
}

$raw   = file_get_contents('php://input');
$input = json_decode($raw, true) ?? [];
$text  = trim($input['text'] ?? '');

if (empty($text)) {
    echo json_encode(['success' => false, 'error' => "Matn bo'sh"]);
    exit;
}
if (mb_strlen($text) > 3000) {
    $text = mb_substr($text, 0, 3000);
}

// ── System prompt ──────────────────────────────────────────────────────────
$system = <<<'PROMPT'
Siz o'zbek tili imlo mutaxassisisiz. Faqat quyida keltirilgan ANIQ xato turlarini aniqlaysiz.

RUXSAT ETILGAN XATO TURLARI (faqat shu 3 tur):

A) IMLO XATOLARI — so'z noto'g'ri harflar bilan yozilgan:
   Misol: "chunke" → "chunki", "albata" → "albatta", "mehn" → "men"

B) SHAXS-SON XATOLARI — olmosh va fe'l shaxsi mos kelmaydi:
   Misol: "men bordi" → "men bordim", "u bordim" → "u bordi", "ular bordi" → "ular bordilar"

C) KELISHIK XATOLARI — qo'shimcha aniq noto'g'ri:
   Misol: "maktab bordi" → "maktabga bordi", "kitob o'qidi" → "kitobni o'qidi"

MUTLAQO TAQIQLANGAN (bu holatlarda xato belgilama):

— "bormaganlar edi", "bormagan edi", "bormagan ekan" → barchasi to'g'ri o'zbek grammatikasi
— "kela olmayman", "kela olmayapman", "kelolmayman" → barchasi to'g'ri
— "ertaga kelaman", "ertaga boraman" → to'g'ri (niyat bildirish)
— "bugun qoldirdim", "kecha bordim" → to'g'ri (vaqt + o'tgan zamon)
— "dars qoldirmoq", "darsga kelmadim" → ikkalasi ham to'g'ri, sinonim
— Turli gaplarda turli zamon → xato emas, har bir gap mustaqil
— Bir xil ma'noni ifodalovchi ikki to'g'ri variant → xato emas
— Uslubiy farqlar, sinonimlar, alternativ iboralar → xato emas

QAROR QOIDASI:
Xato ekanligiga 100% ishonchingiz bo'lmasa → xato deb belgilama.

Javobni FAQAT quyidagi JSON formatida bering:

{
  "suggestions": [
    {
      "original": "matndan aynan ko'chirilgan xato qism",
      "suggestion": "to'g'ri variant",
      "message": "xato sababi (qisqacha)",
      "offset": 0,
      "length": 0
    }
  ],
  "improved": "xatolar tuzatilgan, mazmun o'zgarmagan to'liq matn"
}

Xato topilmasa: {"suggestions": [], "improved": "<asl matn>"}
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
    echo json_encode(['success' => false, 'error' => "Claude API ga ulanib bo'lmadi"]);
    exit;
}

$apiData = json_decode($resp, true);

if (isset($apiData['error'])) {
    $errMsg = $apiData['error']['message'] ?? "Noma'lum xato";
    http_response_code(502);
    echo json_encode(['success' => false, 'error' => 'API xato: ' . $errMsg]);
    exit;
}

$rawText = $apiData['content'][0]['text'] ?? null;
if ($rawText === null) {
    http_response_code(502);
    echo json_encode(['success' => false, 'error' => 'Claude javobida matn topilmadi']);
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
if (!is_array($result) || !isset($result['suggestions'])) {
    http_response_code(502);
    echo json_encode(['success' => false, 'error' => "Claude javobini parse qilib bo'lmadi"]);
    exit;
}

// Offset/length tekshiruvi
$suggestions = [];
foreach ($result['suggestions'] as $s) {
    $orig = (string)($s['original']   ?? '');
    $sug  = (string)($s['suggestion'] ?? '');
    if ($orig === '' || $sug === '' || $orig === $sug) continue;

    $offset = (isset($s['offset']) && is_int($s['offset']) && $s['offset'] >= 0)
        ? $s['offset']
        : mb_strpos($text, $orig);

    if ($offset === false) continue;

    if (mb_substr($text, $offset, mb_strlen($orig)) !== $orig) {
        $fallback = mb_strpos($text, $orig);
        if ($fallback === false) continue;
        $offset = $fallback;
    }

    $suggestions[] = [
        'original'   => $orig,
        'suggestion' => $sug,
        'message'    => (string)($s['message'] ?? "Taklif: «{$sug}»"),
        'offset'     => (int)$offset,
        'length'     => mb_strlen($orig),
        'score'      => 0.99,
    ];
}

// Improved matnni qayta qurish
$improved = (isset($result['improved']) && $result['improved'] !== $text)
    ? $result['improved']
    : null;

if ($improved === null && count($suggestions) > 0) {
    $sorted = $suggestions;
    usort($sorted, fn($a, $b) => $b['offset'] <=> $a['offset']);
    $improved = $text;
    foreach ($sorted as $s) {
        $improved = mb_substr($improved, 0, $s['offset'])
                  . $s['suggestion']
                  . mb_substr($improved, $s['offset'] + $s['length']);
    }
} elseif ($improved === null) {
    $improved = $text;
}

echo json_encode([
    'success'           => true,
    'original'          => $text,
    'improved'          => $improved,
    'suggestions'       => $suggestions,
    'suggestions_count' => count($suggestions),
    'model'             => 'claude-haiku-4-5-20251001',
    'stats'             => [
        'words_checked'     => preg_match_all('/[\p{L}\p{M}]+/u', $text),
        'suggestions_count' => count($suggestions),
        'chars'             => mb_strlen($text),
        'words_limited'     => false,
    ],
], JSON_UNESCAPED_UNICODE);
