<?php
/**
 * CBS Finance Institute — modèle de configuration serveur.
 *
 * 1. Copier ce fichier sous le nom config.php
 * 2. Le déposer sur Infomaniak HORS de la racine web, dans un dossier « cbs-private »
 *    situé à côté du dossier du site, par exemple :
 *        ~/sites/cbs-private/config.php      (site servi depuis ~/sites/www.cbs-institute.com)
 * 3. Renseigner les valeurs directement sur le serveur.
 *
 * Le vrai config.php ne doit JAMAIS être ajouté au dépôt GitHub (il est ignoré par .gitignore).
 */

return [
    'db' => [
        'host' => 'xxxx.myd.infomaniak.com',   // Manager Infomaniak > Bases de données
        'port' => 3306,
        'name' => 'NOM_DE_LA_BASE',
        'user' => 'UTILISATEUR',
        'password' => 'MOT_DE_PASSE',
    ],

    'resend' => [
        'api_key' => 'CLE_API_RESEND',          // resend.com > API Keys (droit « Sending access » suffisant)
    ],

    'mail' => [
        'from' => 'CBS Institute <contact@cbs-institute.com>',
        'lead_notification_to' => 'contact@cbs-institute.com',  // valeur de LEAD_NOTIFICATION_TO dans Vercel
        'dry_run' => false,                     // true = aucun envoi, emails seulement journalisés (tests)
    ],

    'site' => [
        'url' => 'https://www.cbs-institute.com',
        // Domaines autorisés à appeler l'API. L'hôte courant est toujours accepté.
        'allowed_hosts' => ['www.cbs-institute.com', 'cbs-institute.com'],
    ],

    'security' => [
        // Chaîne aléatoire longue (40 caractères ou plus), à générer une fois et à ne plus changer.
        'ip_salt' => 'CHAINE_ALEATOIRE_A_GENERER',
    ],
];
