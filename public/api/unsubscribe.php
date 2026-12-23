<?php
/**
 * GET  /api/unsubscribe?token=…  — vérifie un lien de désinscription.
 * POST /api/unsubscribe          — confirme la désinscription (JSON {token}).
 * Reprend à l'identique le contrat de l'Edge Function handle-email-unsubscribe.
 */

declare(strict_types=1);

require __DIR__ . '/_lib.php';

$method = cbs_require_method('GET', 'POST');

$token = $_GET['token'] ?? null;

if ($method === 'POST') {
    $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_starts_with($type, 'application/x-www-form-urlencoded')) {
        // Désinscription « one-click » (RFC 8058) : le jeton reste celui de l'URL.
        if (empty($_POST['List-Unsubscribe']) && !empty($_POST['token'])) {
            $token = $_POST['token'];
        }
    } else {
        cbs_check_origin();
        $body = json_decode((string) file_get_contents('php://input', false, null, 0, 4096), true);
        if (is_array($body) && !empty($body['token'])) {
            $token = $body['token'];
        }
    }
}

if (!is_string($token) || $token === '' || strlen($token) > 200 || !preg_match('/^[A-Za-z0-9_-]+$/', $token)) {
    cbs_json(400, ['error' => 'Token is required']);
}

cbs_rate_limit('unsubscribe', 30, 600);

$pdo = cbs_db();

try {
    $stmt = $pdo->prepare('SELECT email, used_at FROM email_unsubscribe_tokens WHERE token = ? LIMIT 1');
    $stmt->execute([$token]);
    $record = $stmt->fetch();

    if (!$record) {
        cbs_json(404, ['error' => 'Invalid or expired token']);
    }
    if ($record['used_at'] !== null) {
        cbs_json(200, ['valid' => false, 'reason' => 'already_unsubscribed']);
    }
    if ($method === 'GET') {
        cbs_json(200, ['valid' => true]);
    }

    // Mise à jour atomique : une seule requête concurrente peut consommer le jeton.
    $update = $pdo->prepare('UPDATE email_unsubscribe_tokens SET used_at = ? WHERE token = ? AND used_at IS NULL');
    $update->execute([cbs_now(), $token]);
    if ($update->rowCount() === 0) {
        cbs_json(200, ['success' => false, 'reason' => 'already_unsubscribed']);
    }

    $email = mb_strtolower((string) $record['email']);
    $exists = $pdo->prepare('SELECT 1 FROM suppressed_emails WHERE email = ? LIMIT 1');
    $exists->execute([$email]);
    if (!$exists->fetchColumn()) {
        $pdo->prepare('INSERT INTO suppressed_emails (id, email, reason, created_at) VALUES (?, ?, ?, ?)')
            ->execute([cbs_uuid(), $email, 'unsubscribe', cbs_now()]);
    }
} catch (PDOException $ex) {
    error_log('[cbs] unsubscribe : ' . $ex->getMessage());
    cbs_json(500, ['error' => 'Failed to process unsubscribe']);
}

cbs_json(200, ['success' => true]);
