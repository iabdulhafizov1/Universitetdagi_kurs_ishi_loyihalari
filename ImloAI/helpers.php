<?php
declare(strict_types=1);

/**
 * Byte offset (PREG_OFFSET_CAPTURE) ni character offset ga aylantirish.
 * UTF-8 matnlarda preg_* byte offset qaytaradi; mb_* char offset kutadi.
 */
function byte_to_char_offset(string $text, int $byteOff): int {
    if ($byteOff <= 0) return 0;
    $prefix = substr($text, 0, $byteOff);
    return ($prefix === false) ? 0 : mb_strlen($prefix, 'UTF-8');
}

/**
 * .env faylidan kalit qiymatini qaytaradi.
 * Avval loyiha papkasidagi .env, keyin yuqori papkani qidiradi.
 */
function _load_env_key(string $keyName): string {
    static $cache = [];
    if (isset($cache[$keyName])) return $cache[$keyName];

    $candidates = [__DIR__ . '/.env', __DIR__ . '/../.env'];
    foreach ($candidates as $file) {
        if (!file_exists($file)) continue;
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if (str_starts_with($line, '#') || !str_contains($line, '=')) continue;
            [$k, $v] = explode('=', $line, 2);
            if (trim($k) === $keyName) {
                $cache[$keyName] = trim($v);
                return $cache[$keyName];
            }
        }
        break;
    }

    $cache[$keyName] = getenv($keyName) ?: '';
    return $cache[$keyName];
}

function load_anthropic_key(): string {
    return _load_env_key('ANTHROPIC_API_KEY');
}
function load_hf_token(): string      { return _load_env_key('HF_TOKEN'); }

function load_env(string $key): string { return _load_env_key($key); }

function db_connect(): ?PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $host = _load_env_key('DB_HOST') ?: 'localhost';
    $name = _load_env_key('DB_NAME') ?: 'imloai_db';
    $user = _load_env_key('DB_USER') ?: 'root';
    $pass = _load_env_key('DB_PASS') ?: '';

    try {
        $pdo = new PDO(
            "mysql:host={$host};dbname={$name};charset=utf8mb4",
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    } catch (PDOException $e) {
        $pdo = null;
    }
    return $pdo;
}
