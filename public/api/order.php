<?php
/**
 * POST /api/order — checkout en mode démonstration.
 * Remplace l'insertion Supabase directe : enregistre la commande (statut « pending »)
 * et envoie l'email de confirmation. Aucun paiement n'est effectué.
 */

declare(strict_types=1);

require __DIR__ . '/_lib.php';

cbs_require_method('POST');
cbs_check_origin();
$data = cbs_json_body();
cbs_honeypot($data);

/* ----- Validation serveur ----- */

$prenom = cbs_text($data['prenom'] ?? '', 80);
$nom = cbs_text($data['nom'] ?? '', 80);
$email = cbs_email($data['email'] ?? '');
$societe = cbs_text($data['societe'] ?? '', 120);

if ($prenom === null || $prenom === '' || $nom === null || $nom === '' || $email === null || $societe === null) {
    cbs_json(400, ['error' => 'Invalid field']);
}

$rawItems = $data['items'] ?? null;
if (!is_array($rawItems) || !array_is_list($rawItems) || count($rawItems) < 1 || count($rawItems) > 50) {
    cbs_json(400, ['error' => 'Invalid items']);
}

$items = [];
$total = 0.0;
foreach ($rawItems as $raw) {
    if (!is_array($raw)) {
        cbs_json(400, ['error' => 'Invalid items']);
    }
    $id = cbs_text($raw['id'] ?? '', 120);
    $title = cbs_text($raw['title'] ?? '', 200);
    $price = $raw['price'] ?? null;
    $quantity = $raw['quantity'] ?? null;

    if (
        $id === null || $id === '' || $title === null || $title === ''
        || !(is_int($price) || is_float($price)) || $price < 0 || $price > 100000
        || !is_int($quantity) || $quantity < 1 || $quantity > 999
    ) {
        cbs_json(400, ['error' => 'Invalid items']);
    }

    $items[] = ['id' => $id, 'title' => $title, 'price' => $price, 'quantity' => $quantity];
    $total += $price * $quantity;
}
// Le total est recalculé côté serveur : celui envoyé par le navigateur est ignoré.
$total = round($total, 2);

cbs_rate_limit('order', 5, 600);

/* ----- Enregistrement ----- */

try {
    cbs_db()->prepare(
        'INSERT INTO digital_orders (id, prenom, nom, email, societe, items, total_eur, status, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        cbs_uuid(), $prenom, $nom, $email, $societe === '' ? null : $societe,
        json_encode($items, JSON_UNESCAPED_UNICODE), $total, 'pending', cbs_now(),
    ]);
} catch (PDOException $ex) {
    error_log('[cbs] order insert : ' . $ex->getMessage());
    cbs_json(500, ['error' => 'Server error']);
}

/* ----- Email de confirmation (mode démonstration) ----- */

if (!cbs_is_suppressed($email)) {
    $euro = static fn (float|int $v): string => number_format((float) $v, 0, ',', ' ') . ' €';

    $rows = '';
    foreach ($items as $item) {
        $rows .= '<p style="margin:0 0 6px;">' . e($item['title']) . ' × ' . $item['quantity']
            . ' — <strong>' . $euro($item['price'] * $item['quantity']) . '</strong></p>';
    }

    $html = cbs_email_layout('Votre commande est enregistrée', '
        <p>Bonjour <strong>' . e($prenom) . '</strong>,</p>
        <p>Nous avons bien enregistré votre commande de produits digitaux.</p>
        <div style="margin:20px 0;padding:16px 20px;background:#fef9c3;border:1px solid #facc15;border-radius:10px;">
          <p style="margin:0;"><strong>Commande en mode démonstration</strong></p>
          <p style="margin:6px 0 0;font-size:14px;">
            Le paiement en ligne n’est pas encore activé : <strong>aucun paiement n’a été effectué
            et aucun montant n’a été débité</strong>. Cet email confirme uniquement l’enregistrement
            de votre demande, et non un paiement.
          </p>
        </div>
        <div style="margin:30px 0;padding:20px;border:1px solid #0f172a;border-radius:10px;">
          <p style="margin:0 0 10px;"><strong>Récapitulatif</strong></p>
          ' . $rows . '
          <p style="margin:12px 0 0;"><strong>Total TTC (indicatif) :</strong> ' . $euro($total) . '</p>
        </div>
        <p>Notre équipe reviendra vers vous pour la suite à donner à votre commande.</p>');

    $replyTo = (string) cbs_cfg('mail', 'lead_notification_to', 'contact@cbs-institute.com');
    // Un échec d'envoi est journalisé mais ne bloque pas la commande (elle est déjà enregistrée).
    cbs_send_email($email, 'CBS Institute – Commande enregistrée (mode démonstration)', $html, $replyTo);
}

cbs_json(200, ['success' => true]);
