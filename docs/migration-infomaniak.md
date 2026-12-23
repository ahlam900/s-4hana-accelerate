# Migration vers Infomaniak — guide pas à pas

Ce guide décrit les actions manuelles pour faire passer le site de Vercel + Supabase à
Infomaniak (Apache, PHP 8.4, MariaDB). Le code correspondant est sur la branche
`migration-infomaniak`.

**Règle de sécurité :** aucun mot de passe ni clé d'API ne doit être écrit dans le dépôt,
dans une issue ou dans une conversation. Les secrets se saisissent uniquement dans le
Manager Infomaniak, dans `config.php` sur le serveur et dans les secrets GitHub.

Tant que l'étape 7 (DNS) n'est pas faite, le site en production reste celui de Vercel :
toutes les étapes précédentes sont sans effet pour les visiteurs.

## Ce qui change

| Avant | Après |
|---|---|
| Fonction Vercel `api/lead.ts` | `public/api/lead.php` |
| Insertion Supabase depuis le navigateur (checkout) | `public/api/order.php` |
| Edge Function Supabase de désinscription | `public/api/unsubscribe.php` |
| Bucket Supabase `kits-sap-finance` | dossier `/kits/` sur Infomaniak |
| `vercel.json` | `public/.htaccess` |
| Variables d'environnement Vercel | `config.php` hors racine web |
| Déploiement automatique Vercel | workflow GitHub Actions manuel |

Les URL du site, le sitemap, les balises SEO, les traductions et le design sont inchangés.

## Étape 1 — Récupérer les informations (Supabase et Vercel)

Rien n'est modifié à cette étape : uniquement de la lecture et des exports.

### Vercel (Settings > Environment Variables)

- [ ] Noter l'**hôte** de `NEXT_PUBLIC_SUPABASE_URL` (par exemple `xxxx.supabase.co`). Il indique
      dans quel projet Supabase se trouve la table `leads`. Ce n'est pas un secret.
- [ ] Noter la valeur de `LEAD_NOTIFICATION_TO` : c'est l'adresse qui reçoit les demandes.
      Elle ira dans `config.php`.
- [ ] Ne pas recopier `RESEND_API_KEY` : une nouvelle clé sera créée à l'étape 3.
- [ ] Settings > Domains : noter quel domaine est principal (`www`) et lequel redirige.

### Supabase — projet qui contient `leads`

Dans SQL Editor, exécuter puis conserver le résultat :

```sql
select column_name, data_type, is_nullable, column_default
from information_schema.columns
where table_schema = 'public' and table_name = 'leads'
order by ordinal_position;

select count(*) from public.leads;
```

- [ ] Comparer la liste des colonnes avec la table `leads` de `deploy/schema.sql`. S'il existe des
      colonnes en plus, les signaler avant l'import : le schéma du dépôt est **provisoire** sur ce point.
- [ ] Table Editor > `leads` > Export > CSV.
- [ ] Storage > bucket `kits-sap-finance` : télécharger les 5 fichiers ZIP, sans les renommer :
      `GL_Configuration_Kit.zip`, `AP_Configuration_Kit.zip`, `F110_Payment_Program_Kit.zip`,
      `Bank_Accounting_Kit.zip`, `AR_Configuration_Kit.zip`. Noter leur poids total.

### Supabase — projet Lovable Cloud (checkout et désinscription)

```sql
select 'digital_orders' t, count(*) from public.digital_orders
union all select 'suppressed_emails', count(*) from public.suppressed_emails
union all select 'email_unsubscribe_tokens', count(*) from public.email_unsubscribe_tokens
union all select 'contact_submissions', count(*) from public.contact_submissions
union all select 'training_inquiries', count(*) from public.training_inquiries
union all select 'corporate_inquiries', count(*) from public.corporate_inquiries;
```

- [ ] Exporter en CSV chaque table non vide.
- [ ] `suppressed_emails` et `email_unsubscribe_tokens` doivent être importées dans MariaDB (étape 2).
- [ ] `contact_submissions`, `training_inquiries` et `corporate_inquiries` ne sont plus utilisées par
      le site : conserver les CSV en archive suffit.

### DNS

- [ ] Identifier où est gérée la zone DNS de `cbs-institute.com`.
- [ ] Faire une copie de tous les enregistrements, en particulier ceux de Resend (DKIM
      `resend._domainkey`, SPF, MX du sous-domaine `send`). Ils ne doivent pas être modifiés.

## Étape 2 — Préparer la base MariaDB (Manager Infomaniak)

- [ ] Hébergement Web > Bases de données : créer une base et un utilisateur dédié. Noter l'hôte,
      le nom de la base et l'utilisateur.
- [ ] Ouvrir phpMyAdmin > Importer > `deploy/schema.sql`. Cinq tables sont créées :
      `leads`, `digital_orders`, `email_unsubscribe_tokens`, `suppressed_emails`, `rate_limits`.
- [ ] Importer les CSV de l'étape 1 dans les tables correspondantes (Importer > CSV, en faisant
      correspondre les colonnes). Les dates Supabase sont en UTC, comme attendu.
      Pour `leads`, placer l'ancien identifiant dans la colonne `legacy_id`.

## Étape 3 — Configurer le serveur

- [ ] Vérifier que le site utilise PHP 8.4 (Hébergement Web > site > Paramètres PHP).
- [ ] Activer l'accès SSH/SFTP et noter l'hôte, l'utilisateur et le chemin du dossier du site
      (de la forme `/home/clients/<id>/sites/www.cbs-institute.com`).
- [ ] Sur resend.com > API Keys, créer une nouvelle clé limitée à l'envoi.
- [ ] Copier `deploy/config.example.php` en `config.php`, renseigner les valeurs, puis déposer le
      fichier **à côté** du dossier du site et non dedans :
      `…/sites/cbs-private/config.php`.
      Pour `ip_salt`, utiliser une longue chaîne aléatoire.
- [ ] Créer le dossier `kits/` dans le dossier du site et y déposer les 5 ZIP par SFTP.
      Le déploiement ne touche jamais à ce dossier.

## Étape 4 — Configurer le déploiement GitHub

Générer une paire de clés SSH dédiée au déploiement, ajouter la clé publique dans
`~/.ssh/authorized_keys` sur Infomaniak, puis créer dans GitHub
(Settings > Secrets and variables > Actions) :

| Secret | Contenu |
|---|---|
| `INFOMANIAK_SSH_HOST` | hôte SSH Infomaniak |
| `INFOMANIAK_SSH_USER` | utilisateur SSH |
| `INFOMANIAK_SSH_KEY` | clé privée de déploiement |
| `INFOMANIAK_TARGET_DIR` | chemin absolu du dossier du site |

Le workflow `.github/workflows/deploy-infomaniak.yml` ne se lance que manuellement
(Actions > Déployer sur Infomaniak > Run workflow, puis saisir `DEPLOYER`). Il compile le site,
vérifie que les fichiers PHP et `.htaccess` sont dans le livrable, puis synchronise `dist/`.

Attention : la synchronisation supprime du dossier du site tout fichier absent du livrable,
à l'exception de `kits/`, `.well-known/` et `.user.ini`. Le dossier doit être réservé à ce site.

## Étape 5 — Premier déploiement, sans toucher au DNS

- [ ] Lancer le workflow depuis la branche `migration-infomaniak`.
- [ ] Ouvrir le site via l'URL de prévisualisation fournie par Infomaniak. Les redirections vers
      `https://www.cbs-institute.com` ne s'appliquent qu'au vrai domaine : la prévisualisation
      reste donc utilisable.

## Étape 6 — Recette

Mettre provisoirement `'dry_run' => true` dans `config.php` permet de tester sans envoyer d'email.
Le remettre à `false` pour tester l'envoi réel.

- [ ] `/formations` s'affiche **sans redirection** vers `/formations/` (point SEO le plus important).
      Les pages pré-générées sont pour cela rangées dans `_pages/` et non dans des dossiers au nom de l'URL.
- [ ] `/en/formations`, `/produits-digitaux/general-ledger-configuration-kit` et une URL inconnue
      s'affichent en accès direct.
- [ ] Code source de `/formations` : la balise canonical pointe vers
      `https://www.cbs-institute.com/formations`.
- [ ] `/sitemap.xml`, `/robots.txt` et `/googlead390c046179ca49.html` répondent.
- [ ] Les 3 formulaires (contact, formation, entreprise) : ligne créée dans `leads`, email interne
      reçu, accusé de réception reçu.
- [ ] Téléchargement d'un kit : email reçu, lien `/kits/….zip` fonctionnel, bouton du site fonctionnel.
- [ ] Checkout : ligne dans `digital_orders`, email « mode démonstration » reçu.
- [ ] `/api/_lib.php` répond 403 ou 404 ; `/assets/inexistant.js` répond 404.
- [ ] Les emails n'arrivent pas en indésirables.

## Étape 7 — Bascule DNS

- [ ] 48 h avant : abaisser le TTL des enregistrements `@` et `www` à 300 secondes.
- [ ] Rattacher `cbs-institute.com` et `www.cbs-institute.com` au site Infomaniak et activer le
      certificat SSL.
- [ ] Modifier uniquement les enregistrements web (`A`/`AAAA`/`CNAME` de `@` et `www`).
      Ne pas toucher aux enregistrements email ni à ceux de Resend.
- [ ] Refaire la recette de l'étape 6 sur le vrai domaine, puis vérifier les redirections :
      `http://cbs-institute.com/formations` doit aboutir en un saut à
      `https://www.cbs-institute.com/formations`.
- [ ] Faire un dernier export des leads Supabase arrivés pendant la propagation et les importer.
- [ ] Search Console : renvoyer le sitemap et surveiller la couverture pendant deux semaines.

Retour arrière : repointer le DNS vers Vercel. Rien n'y a été supprimé.

## Étape 8 — Nettoyage (deux à quatre semaines après)

- [ ] Fusionner `migration-infomaniak` dans `main`.
- [ ] Déconnecter Vercel du dépôt, puis supprimer le projet Vercel.
- [ ] Supprimer les deux projets Supabase après un dernier export.
- [ ] Révoquer l'ancienne clé Resend utilisée par Vercel.
- [ ] Supprimer les enregistrements DNS de `notify.cbs-institute.com` (ancien envoi Lovable).
- [ ] Ne plus publier depuis Lovable : son éditeur régénérerait les fichiers Supabase.

## Fonctionnement des endpoints

| Endpoint | Rôle | Limite par adresse IP |
|---|---|---|
| `POST /api/lead` | 4 formulaires de prospects | 10 par 10 minutes |
| `POST /api/order` | checkout en mode démonstration | 5 par 10 minutes |
| `GET` et `POST /api/unsubscribe` | page de désinscription | 30 par 10 minutes |

Protections communes : validation serveur de chaque champ, échappement HTML de toutes les données
insérées dans les emails, contrôle de l'origine de la requête, champ piège anti-robot, limitation
de débit, requêtes SQL préparées, aucune donnée interne renvoyée au navigateur. Les erreurs sont
écrites dans le journal d'erreurs PHP de l'hébergement.

Les adresses présentes dans `suppressed_emails` ne reçoivent plus d'email du site ; la demande
est tout de même enregistrée et notifiée en interne.
