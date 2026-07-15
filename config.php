<?php
/**
 * KnowledgeGathering — standalone kennis-verzamel-app (OKF).
 *
 * Slaat verzamelde kennis op als Open Knowledge Format (OKF v0.1): markdown +
 * YAML-frontmatter in een mapstructuur per project. Verwerkt foto's, tekst en
 * documenten met Claude tot OKF-concepten.
 *
 * Alle configuratie (API-key, wachtwoord) komt uit een .env-bestand naast dit
 * bestand. Zie .env.example en de README voor de installatie.
 */

// ---------------------------------------------------------------------------
// .env laden
// ---------------------------------------------------------------------------

function kgLoadEnv(): void {
    $path = __DIR__ . '/.env';
    if (!is_file($path)) return;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim(trim($v), "\"'");
        if (getenv($k) === false || getenv($k) === '') {
            putenv("$k=$v");
            $_ENV[$k] = $v;
        }
    }
}
kgLoadEnv();

// ---------------------------------------------------------------------------
// Configuratie
// ---------------------------------------------------------------------------

define('KG_PASSWORD', (string)(getenv('APP_PASSWORD') ?: ''));   // login-wachtwoord uit .env
define('KG_MODEL', (string)(getenv('CLAUDE_MODEL') ?: 'claude-opus-4-8'));
const KG_MAX_TOKENS = 16000;
const KG_SESSION_TTL = 16 * 3600;               // 16 uur ingelogd blijven (een hele dag)

define('KG_DATA_DIR', __DIR__ . '/data');
define('KG_PROJECTS_DIR', KG_DATA_DIR . '/projects');
define('KG_PROJECTS_INDEX', KG_DATA_DIR . '/projects.json');

function kgApiKey(): string {
    return (string)(getenv('ANTHROPIC_API_KEY') ?: '');
}

// ---------------------------------------------------------------------------
// Sessie — lang ingelogd blijven
// ---------------------------------------------------------------------------

function kgStartSession(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    ini_set('session.gc_maxlifetime', (string)KG_SESSION_TTL);
    session_set_cookie_params([
        'lifetime' => KG_SESSION_TTL,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('KGSESSID');
    session_start();
}

function kgIsLoggedIn(): bool {
    if (empty($_SESSION['kg_auth']) || empty($_SESSION['kg_login_ts'])) return false;
    if (time() - (int)$_SESSION['kg_login_ts'] > KG_SESSION_TTL) {
        $_SESSION = [];
        return false;
    }
    return true;
}

function kgCsrfToken(): string {
    if (empty($_SESSION['kg_csrf'])) {
        $_SESSION['kg_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['kg_csrf'];
}

// ---------------------------------------------------------------------------
// JSON helpers (atomisch schrijven)
// ---------------------------------------------------------------------------

function kgLoadJson(string $path, $default = []) {
    if (!is_file($path)) return $default;
    $data = json_decode((string)file_get_contents($path), true);
    return is_array($data) ? $data : $default;
}

function kgSaveJson(string $path, $data): bool {
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false) return false;
    $tmp = $path . '.tmp.' . uniqid('', true);
    if (file_put_contents($tmp, $json, LOCK_EX) === false) { @unlink($tmp); return false; }
    if (!rename($tmp, $path)) { @unlink($tmp); return false; }
    return true;
}

/**
 * Globale schrijf-lock. Parallelle captures verwerken (Claude) gelijktijdig,
 * maar het wegschrijven naar de gedeelde JSON-bestanden moet geserialiseerd
 * zodat read-modify-write geen concepten verliest.
 */
function kgLock() {
    if (!is_dir(KG_DATA_DIR)) @mkdir(KG_DATA_DIR, 0775, true);
    $fp = @fopen(KG_DATA_DIR . '/.write.lock', 'c');
    if ($fp) @flock($fp, LOCK_EX);
    return $fp;
}

function kgUnlock($fp): void {
    if ($fp) { @flock($fp, LOCK_UN); @fclose($fp); }
}

function kgJson($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function kgSlug(string $s): string {
    $s = strtolower(trim($s));
    $s = strtr($s, [
        'á'=>'a','à'=>'a','ä'=>'a','â'=>'a','ã'=>'a','å'=>'a',
        'é'=>'e','è'=>'e','ë'=>'e','ê'=>'e',
        'í'=>'i','ì'=>'i','ï'=>'i','î'=>'i',
        'ó'=>'o','ò'=>'o','ö'=>'o','ô'=>'o','õ'=>'o',
        'ú'=>'u','ù'=>'u','ü'=>'u','û'=>'u',
        'ç'=>'c','ñ'=>'n','ß'=>'ss',
    ]);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    $s = trim($s, '-');
    return $s !== '' ? $s : 'concept';
}

// ---------------------------------------------------------------------------
// API-guards voor de endpoints
// ---------------------------------------------------------------------------

function kgRequireLogin(): void {
    kgStartSession();
    if (!kgIsLoggedIn()) kgJson(['error' => 'Niet ingelogd'], 401);
}

function kgRequirePost(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') kgJson(['error' => 'Alleen POST'], 405);
}

function kgRequireCsrf(): void {
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!$sent || !hash_equals($_SESSION['kg_csrf'] ?? '', $sent)) {
        kgJson(['error' => 'Ongeldig of ontbrekend CSRF-token'], 403);
    }
}

function kgReadJsonBody(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

// ---------------------------------------------------------------------------
// Anthropic — multimodale call (tekst + afbeeldingen + documenten)
// ---------------------------------------------------------------------------

/**
 * @param array $content  Anthropic content-blokken (text/image/document)
 * @param array $tools    Optionele tool-definities (bv. web_search)
 * @return array{response:?string,error:?string,tokens:?array}
 */
function kgCallClaude(string $systemPrompt, array $content, int $maxTokens = KG_MAX_TOKENS, array $tools = []): array {
    $apiKey = kgApiKey();
    if ($apiKey === '') {
        return ['response' => null, 'error' => 'Anthropic API-key niet geconfigureerd (.env)', 'tokens' => null];
    }

    $data = [
        'model'      => KG_MODEL,
        'max_tokens' => $maxTokens,
        'messages'   => [['role' => 'user', 'content' => $content]],
    ];
    if ($systemPrompt !== '') $data['system'] = $systemPrompt;
    if ($tools) $data['tools'] = $tools;

    $body = json_encode($data, JSON_UNESCAPED_UNICODE);
    if ($body === false) {
        return ['response' => null, 'error' => 'json_encode mislukt: ' . json_last_error_msg(), 'tokens' => null];
    }

    // Tot 3 pogingen bij tijdelijke fouten (overloaded/rate-limit/5xx/cURL).
    $response = false; $httpCode = 0; $curlError = ''; $result = null;
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'x-api-key: ' . $apiKey,
                'anthropic-version: 2023-06-01',
            ],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_TIMEOUT    => 300,
        ]);
        $response  = curl_exec($ch);
        $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        $transient = $curlError !== '' || $httpCode === 429 || $httpCode === 529 || $httpCode >= 500;
        if (!$transient) break;
        if ($attempt < 3) sleep($attempt * 2); // 2s, dan 4s
    }

    if ($curlError) {
        return ['response' => null, 'error' => 'cURL: ' . $curlError, 'tokens' => null];
    }

    $result = json_decode($response, true);
    if ($httpCode !== 200) {
        $msg = $result['error']['message'] ?? ('HTTP ' . $httpCode);
        return ['response' => null, 'error' => 'Anthropic: ' . $msg, 'tokens' => null];
    }

    $text = '';
    foreach (($result['content'] ?? []) as $block) {
        if (($block['type'] ?? '') === 'text') $text .= $block['text'];
    }
    return ['response' => $text, 'error' => null, 'tokens' => $result['usage'] ?? null];
}
