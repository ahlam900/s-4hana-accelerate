<?php
/**
 * POST /api/lead — formulaires contact, formation, entreprise et téléchargement de kit.
 * Remplace la fonction Vercel api/lead.ts : enregistre le prospect, notifie CBS,
 * puis envoie l'accusé de réception (avec le lien du kit le cas échéant).
 */

declare(strict_types=1);

require __DIR__ . '/_lib.php';

cbs_require_method('POST');
cbs_check_origin();
$data = cbs_json_body();
cbs_honeypot($data);

/* ----- Validation serveur (mêmes limites que les formulaires) ----- */

const CBS_FORMS = ['contact', 'formation', 'entreprise', 'kit_download'];

// Kits gratuits : titre envoyé par le site => fichier dans /kits/
const CBS_KITS = [
    'General Ledger Configuration Kit' => 'GL_Configuration_Kit.zip',
    'Accounts Payable Configuration Kit' => 'AP_Configuration_Kit.zip',
    'Automatic Payment Program F110 Kit' => 'F110_Payment_Program_Kit.zip',
    'Bank Accounting Configuration Kit' => 'Bank_Accounting_Kit.zip',
    'Accounts Receivable Configuration Kit' => 'AR_Configuration_Kit.zip',
];

$formulaire = cbs_text($data['formulaire'] ?? 'contact', 40) ?: 'contact';
if (!in_array($formulaire, CBS_FORMS, true)) {
    cbs_json(400, ['error' => 'Invalid form']);
}

$lead = [
    'prenom' => cbs_text($data['prenom'] ?? '', 80),
    'nom' => cbs_text($data['nom'] ?? '', 80),
    'email' => cbs_email($data['email'] ?? ''),
    'telephone' => cbs_text($data['telephone'] ?? '', 40),
    'societe' => cbs_text($data['societe'] ?? '', 120),
    'type_demande' => cbs_text($data['type_demande'] ?? ($data['type'] ?? ''), 160),
    'message' => cbs_text($data['message'] ?? '', 2000, true),
    'source' => cbs_text($data['source'] ?? 'website', 60) ?: 'website',
    'niveau' => cbs_text($data['niveau'] ?? '', 120),
    'objectif' => cbs_text($data['objectif'] ?? '', 500, true),
    'fonction' => cbs_text($data['fonction'] ?? '', 120),
    'besoin' => cbs_text($data['besoin'] ?? '', 500, true),
];

foreach ($lead as $field => $value) {
    if ($value === null) {
        cbs_json(400, ['error' => 'Invalid field', 'field' => $field]);
    }
}
if ($lead['prenom'] === '' || $lead['type_demande'] === '') {
    cbs_json(400, ['error' => 'Missing required field']);
}
if ($formulaire !== 'kit_download' && $lead['nom'] === '') {
    cbs_json(400, ['error' => 'Missing required field']);
}
if (!preg_match('/^[a-z0-9_-]+$/i', $lead['source'])) {
    cbs_json(400, ['error' => 'Invalid field', 'field' => 'source']);
}

$kitFile = null;
if ($formulaire === 'kit_download') {
    $kitFile = CBS_KITS[$lead['type_demande']] ?? null;
    if ($kitFile === null) {
        cbs_json(400, ['error' => 'Unknown kit']);
    }
}

cbs_rate_limit('lead', 10, 600);

/* ----- Enregistrement ----- */

try {
    cbs_db()->prepare(
        'INSERT INTO leads (prenom, nom, email, telephone, societe, type_demande, message, source, statut,
                            formulaire, niveau, objectif, fonction, besoin, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $lead['prenom'], $lead['nom'], $lead['email'], $lead['telephone'], $lead['societe'],
        $lead['type_demande'], $lead['message'], $lead['source'], 'new',
        $formulaire, $lead['niveau'], $lead['objectif'], $lead['fonction'], $lead['besoin'], cbs_now(),
    ]);
} catch (PDOException $ex) {
    error_log('[cbs] lead insert : ' . $ex->getMessage());
    cbs_json(500, ['error' => 'Server error']);
}

/* ----- Email interne ----- */

$type = mb_strtolower($lead['type_demande']);
$prefix = '[AUTRE]';
if ($formulaire === 'formation') {
    $prefix = '[FORMATION]';
} elseif ($formulaire === 'entreprise') {
    $prefix = str_contains($type, 'key users') ? '[KEY USERS]' : '[PROJET]';
} elseif ($formulaire === 'contact') {
    // « transformation » contient « formation » : le test projet doit passer en premier.
    if (str_contains($type, 'transformation') || str_contains($type, 'projet')) {
        $prefix = '[PROJET]';
    } elseif (str_contains($type, 'formation')) {
        $prefix = '[FORMATION]';
    } elseif (str_contains($type, 'key user')) {
        $prefix = '[KEY USERS]';
    }
} elseif ($formulaire === 'kit_download') {
    $prefix = '[KIT DOWNLOAD]';
}

$dash = static fn (string $v): string => $v === '' ? '-' : nl2br(e($v));
$fullName = trim($lead['prenom'] . ' ' . $lead['nom']);

$internalHtml = '
  <h2>Nouveau lead reçu</h2>
  <p><strong>Formulaire :</strong> ' . e($formulaire) . '</p>
  <p><strong>Nom :</strong> ' . e($fullName) . '</p>
  <p><strong>Email :</strong> ' . e($lead['email']) . '</p>
  <p><strong>Téléphone :</strong> ' . $dash($lead['telephone']) . '</p>
  <p><strong>Société :</strong> ' . $dash($lead['societe']) . '</p>
  <p><strong>Type :</strong> ' . $dash($lead['type_demande']) . '</p>
  <p><strong>Niveau :</strong> ' . $dash($lead['niveau']) . '</p>
  <p><strong>Objectif :</strong> ' . $dash($lead['objectif']) . '</p>
  <p><strong>Fonction :</strong> ' . $dash($lead['fonction']) . '</p>
  <p><strong>Besoin :</strong> ' . $dash($lead['besoin']) . '</p>
  <p><strong>Message :</strong></p>
  <p>' . $dash($lead['message']) . '</p>';

$notifyTo = (string) cbs_cfg('mail', 'lead_notification_to', 'contact@cbs-institute.com');

$internal = cbs_send_email($notifyTo, "$prefix {$lead['type_demande']} - $fullName", $internalHtml, $lead['email']);
if (!$internal['ok']) {
    // Comportement identique à l'existant : le visiteur est invité à réessayer.
    cbs_json(500, ['error' => 'Internal email send failed']);
}

/* ----- Accusé de réception au visiteur ----- */

if (!cbs_is_suppressed($lead['email'])) {
    $siteUrl = rtrim((string) cbs_cfg('site', 'url', 'https://www.cbs-institute.com'), '/');

    if ($kitFile !== null) {
        $kitUrl = e($siteUrl . '/kits/' . $kitFile);
        $block = '
          <p>Nous avons bien reçu votre demande de téléchargement pour :
            <strong>' . e($lead['type_demande']) . '</strong>.</p>
          <p>Votre ressource SAP Finance est prête. Cliquez ci-dessous pour la télécharger.</p>
          <div style="margin:25px 0;text-align:center;">
            <a href="' . $kitUrl . '" target="_blank"
              style="display:inline-block;padding:14px 22px;background:#0f172a;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:600;">
              Télécharger le kit
            </a>
          </div>
          <p style="margin-top:25px;text-align:center;font-size:15px;">
            Vous souhaitez aller plus loin sur <strong>SAP Finance</strong> ?
          </p>
          <div style="text-align:center;margin:15px 0;">
            <a href="' . e($siteUrl) . '/formations" target="_blank"
              style="display:inline-block;padding:12px 20px;background:#0f172a;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:600;">
              Découvrir les formations CBS
            </a>
          </div>
          <p style="font-size:13px;color:#475569;text-align:center;margin-top:10px;">
            Accès immédiat · Sans engagement · Utilisé par des consultants SAP
          </p>
          <p style="font-size:12px;color:#64748b;text-align:center;margin-top:18px;">
            Si le bouton ne fonctionne pas,<br/>
            <a href="' . $kitUrl . '" target="_blank" style="color:#0f172a;font-weight:600;text-decoration:underline;">
              cliquez ici pour télécharger le kit
            </a>
          </p>';
        $subject = 'Votre kit SAP Finance est prêt - ' . $lead['type_demande'];
    } else {
        $block = '
          <p>Nous avons bien reçu votre demande concernant :
            <strong>' . e($lead['type_demande']) . '</strong>.</p>
          <p>Un expert CBS vous contactera sous <strong>24 à 48 heures</strong> afin d’analyser votre besoin
            et vous proposer un accompagnement adapté.</p>';
        $subject = 'CBS Institute – Nous avons bien reçu votre demande';
    }

    $clientHtml = cbs_email_layout('Merci pour votre demande', '
        <p>Bonjour <strong>' . e($lead['prenom']) . '</strong>,</p>
        ' . $block . '
        <div style="margin:30px 0;padding:20px;border:1px solid #0f172a;border-radius:10px;">
          <p style="margin:0 0 10px;"><strong>Résumé de votre demande</strong></p>
          <p style="margin:0;"><strong>Nom :</strong> ' . e($fullName) . '</p>
          <p style="margin:0;"><strong>Email :</strong> ' . e($lead['email']) . '</p>
          <p style="margin:0;"><strong>Société :</strong> ' . $dash($lead['societe']) . '</p>
          <p style="margin:0;"><strong>Type :</strong> ' . $dash($lead['type_demande']) . '</p>
        </div>');

    // Un échec ici est journalisé mais ne fait pas échouer la demande (comme l'existant).
    cbs_send_email($lead['email'], $subject, $clientHtml, $notifyTo);
}

cbs_json(200, ['success' => true]);
