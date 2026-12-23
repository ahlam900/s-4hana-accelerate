<?php
/**
 * CBS Finance Institute — socle commun des endpoints PHP.
 *
 * Ce fichier n'est jamais servi directement (bloqué par .htaccess et par la garde ci-dessous).
 * Les secrets ne sont PAS ici : ils sont lus depuis config.php, placé hors de la racine web.
 */

declare(strict_types=1);

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

/* -------------------------------------------------------------------------- */
/* Configuration                                                              */
/* -------------------------------------------------------------------------- */

function cbs_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $docroot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
    $candidates = array_filter([
        getenv('CBS_CONFIG_PATH') ?: null,
        $docroot !== '' ? dirname($docroot) . '/cbs-private/config.php' : null,
        $docroot !== '' ? dirname($docroot, 2) . '/cbs-private/config.php' : null,
    ]);

    foreach ($candidates as $path) {
        if (is_file($path)) {
            $loaded = require $path;
            if (is_array($loaded)) {
                return $config = $loaded;
            }
        }
    }

    error_log('[cbs] config.php introuvable (attendu hors racine web, dossier cbs-private/).');
    cbs_json(500, ['error' => 'Server configuration error']);
}

function cbs_cfg(string $section, string $key, mixed $default = null): mixed
{
    $config = cbs_config();
    return $config[$section][$key] ?? $default;
}

/* -------------------------------------------------------------------------- */
/* Réponses HTTP                                                              */
/* -------------------------------------------------------------------------- */

function cbs_json(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function cbs_require_method(string ...$allowed): string
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        cbs_json(405, ['error' => 'Method not allowed']);
    }
    return $method;
}

/**
 * Refuse les requêtes émises depuis un autre site (les navigateurs envoient
 * toujours Origin sur un POST fetch). Une requête sans Origin ni Referer
 * (curl, scripts) reste soumise à la validation et à la limitation de débit.
 */
function cbs_check_origin(): void
{
    $source = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($source === '') {
        $source = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    }
    if ($source === '') {
        return;
    }

    $host = strtolower((string) parse_url($source, PHP_URL_HOST));
    $allowed = array_map('strtolower', (array) cbs_cfg('site', 'allowed_hosts', []));
    $allowed[] = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));

    if ($host === '' || !in_array($host, $allowed, true)) {
        cbs_json(403, ['error' => 'Forbidden']);
    }
}

/** Lit un corps JSON (64 Ko max) et renvoie un tableau associatif. */
function cbs_json_body(): array
{
    $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (!str_starts_with($type, 'application/json')) {
        cbs_json(415, ['error' => 'Unsupported content type']);
    }

    $raw = file_get_contents('php://input', false, null, 0, 65537);
    if ($raw === false || strlen($raw) > 65536) {
        cbs_json(413, ['error' => 'Payload too large']);
    }

    $data = json_decode($raw, true, 8);
    if (!is_array($data)) {
        cbs_json(400, ['error' => 'Invalid JSON']);
    }
    return $data;
}

/* -------------------------------------------------------------------------- */
/* Validation et échappement                                                  */
/* -------------------------------------------------------------------------- */

/**
 * Nettoie un champ texte : scalaire uniquement, UTF-8 valide, caractères de
 * contrôle supprimés. Les retours à la ligne ne sont conservés que si $multiline.
 * Renvoie null si la valeur dépasse $max caractères.
 */
function cbs_text(mixed $value, int $max, bool $multiline = false): ?string
{
    if ($value === null) {
        return '';
    }
    if (!is_scalar($value)) {
        return null;
    }
    $text = (string) $value;
    if (!mb_check_encoding($text, 'UTF-8')) {
        return null;
    }
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $pattern = $multiline ? '/[^\P{C}\n\t]/u' : '/\p{C}/u';
    $text = (string) preg_replace($pattern, $multiline ? '' : ' ', $text);
    $text = trim($text);

    return mb_strlen($text) > $max ? null : $text;
}

function cbs_email(mixed $value): ?string
{
    $email = cbs_text($value, 255);
    if ($email === null || $email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return null;
    }
    return $email;
}

/** Échappement HTML systématique de toute donnée insérée dans un email. */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Champ piège : rempli uniquement par les robots. On répond « succès » sans rien faire. */
function cbs_honeypot(array $data): void
{
    $trap = $data['website'] ?? '';
    if (is_string($trap) && trim($trap) === '') {
        return;
    }
    cbs_json(200, ['success' => true]);
}

/* -------------------------------------------------------------------------- */
/* Base de données                                                            */
/* -------------------------------------------------------------------------- */

function cbs_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    try {
        $dsn = cbs_cfg('db', 'dsn') ?: sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            cbs_cfg('db', 'host', 'localhost'),
            (int) cbs_cfg('db', 'port', 3306),
            cbs_cfg('db', 'name', '')
        );
        $pdo = new PDO($dsn, cbs_cfg('db', 'user'), cbs_cfg('db', 'password'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (Throwable $ex) {
        error_log('[cbs] Connexion base impossible : ' . $ex->getMessage());
        cbs_json(500, ['error' => 'Server error']);
    }
    return $pdo;
}

/** Horodatage UTC, généré côté PHP pour ne pas dépendre du fuseau du serveur SQL. */
function cbs_now(int $offsetSeconds = 0): string
{
    return gmdate('Y-m-d H:i:s', time() + $offsetSeconds);
}

function cbs_uuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

/* -------------------------------------------------------------------------- */
/* Limitation de débit                                                        */
/* -------------------------------------------------------------------------- */

function cbs_client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/**
 * Limite par adresse IP et par endpoint, sur une fenêtre glissante.
 * L'IP n'est jamais stockée en clair : seule une empreinte salée est conservée.
 */
function cbs_rate_limit(string $endpoint, int $max, int $windowSeconds): void
{
    $pdo = cbs_db();
    $salt = (string) cbs_cfg('security', 'ip_salt', '');
    $hash = hash('sha256', $salt . '|' . cbs_client_ip());

    try {
        if (random_int(1, 50) === 1) {
            $pdo->prepare('DELETE FROM rate_limits WHERE created_at < ?')->execute([cbs_now(-86400)]);
        }

        $count = $pdo->prepare('SELECT COUNT(*) FROM rate_limits WHERE endpoint = ? AND ip_hash = ? AND created_at >= ?');
        $count->execute([$endpoint, $hash, cbs_now(-$windowSeconds)]);

        if ((int) $count->fetchColumn() >= $max) {
            header('Retry-After: ' . $windowSeconds);
            cbs_json(429, ['error' => 'Too many requests']);
        }

        $pdo->prepare('INSERT INTO rate_limits (endpoint, ip_hash, created_at) VALUES (?, ?, ?)')
            ->execute([$endpoint, $hash, cbs_now()]);
    } catch (PDOException $ex) {
        error_log('[cbs] rate_limit : ' . $ex->getMessage());
        cbs_json(500, ['error' => 'Server error']);
    }
}

/* -------------------------------------------------------------------------- */
/* Emails (Resend)                                                            */
/* -------------------------------------------------------------------------- */

/** Vrai si l'adresse figure dans la liste de suppression (désinscription, rebond, plainte). */
function cbs_is_suppressed(string $email): bool
{
    try {
        $stmt = cbs_db()->prepare('SELECT 1 FROM suppressed_emails WHERE email = ? LIMIT 1');
        $stmt->execute([mb_strtolower($email)]);
        return (bool) $stmt->fetchColumn();
    } catch (PDOException $ex) {
        error_log('[cbs] suppressed_emails : ' . $ex->getMessage());
        return false;
    }
}

/**
 * Envoie un email via l'API HTTP de Resend.
 * @return array{ok: bool, status: int, error: string}
 */
function cbs_send_email(string $to, string $subject, string $html, ?string $replyTo = null): array
{
    $payload = [
        'from' => (string) cbs_cfg('mail', 'from', 'CBS Institute <contact@cbs-institute.com>'),
        'to' => [$to],
        'subject' => $subject,
        'html' => $html,
    ];
    if ($replyTo !== null && $replyTo !== '') {
        $payload['reply_to'] = $replyTo;
    }

    // Mode test : rien n'est envoyé, le message est seulement journalisé.
    if (cbs_cfg('mail', 'dry_run', false)) {
        $line = json_encode(['to' => $to, 'subject' => $subject, 'reply_to' => $replyTo, 'html' => $html], JSON_UNESCAPED_UNICODE);
        $logFile = cbs_cfg('mail', 'dry_run_log');
        $logFile ? file_put_contents($logFile, $line . "\n", FILE_APPEND) : error_log('[cbs] dry_run email : ' . $line);
        return ['ok' => true, 'status' => 200, 'error' => ''];
    }

    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . cbs_cfg('resend', 'api_key', ''),
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    $ok = $body !== false && $status >= 200 && $status < 300;
    if (!$ok) {
        // Journalisé côté serveur uniquement : jamais renvoyé au navigateur.
        error_log(sprintf('[cbs] Resend erreur %d : %s', $status, $curlError ?: substr((string) $body, 0, 500)));
    }
    return ['ok' => $ok, 'status' => $status, 'error' => $ok ? '' : 'send_failed'];
}

/** Gabarit HTML commun des emails envoyés aux visiteurs (identique à l'existant). */
function cbs_email_layout(string $title, string $innerHtml): string
{
    return '
      <div style="font-family: Helvetica Neue, Arial, sans-serif; background:#f8fafc; padding:40px 0;">
        <div style="max-width:620px;margin:0 auto;background:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e5e7eb;">
          <div style="background:#0f172a;color:white;padding:28px 24px;">
            <h2 style="margin:0;font-size:22px;">CBS FINANCE INSTITUTE</h2>
            <p style="margin:4px 0 0;font-size:14px;color:#cbd5e1;">Expertise Finance SAP &amp; Transformation Digitale</p>
          </div>
          <div style="padding:30px 24px;color:#0f172a;">
            <h1 style="font-size:26px;margin-bottom:10px;">' . e($title) . '</h1>
            ' . $innerHtml . '
            <p style="margin-top:30px;">
              Bien cordialement,<br/>
              <strong>CBS Finance Institute</strong><br/>
              Conseil &amp; Formation SAP Finance
            </p>
          </div>
        </div>
      </div>';
}
