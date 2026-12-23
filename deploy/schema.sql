-- CBS Finance Institute — schéma MariaDB (Infomaniak)
-- À importer une seule fois via phpMyAdmin dans la base créée pour le site.
-- Toutes les dates sont stockées en UTC.

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------
-- leads — prospects des 4 formulaires (contact, formation, entreprise, kit)
--
-- /!\ PROVISOIRE. Le schéma réel de la table Supabase « leads » n'est pas dans
-- le dépôt. Les colonnes ci-dessous sont celles que le code écrit aujourd'hui ;
-- elles suffisent au fonctionnement du site. Avant d'importer les anciens leads,
-- comparer avec l'export Supabase (voir docs/migration-infomaniak.md, étape 1)
-- et ajouter ici les éventuelles colonnes manquantes.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS leads (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  legacy_id     VARCHAR(64)  NULL COMMENT 'Identifiant d''origine Supabase (import uniquement)',
  prenom        VARCHAR(80)  NOT NULL DEFAULT '',
  nom           VARCHAR(80)  NOT NULL DEFAULT '',
  email         VARCHAR(255) NOT NULL DEFAULT '',
  telephone     VARCHAR(40)  NOT NULL DEFAULT '',
  societe       VARCHAR(120) NOT NULL DEFAULT '',
  type_demande  VARCHAR(160) NOT NULL DEFAULT '',
  message       TEXT         NULL,
  source        VARCHAR(60)  NOT NULL DEFAULT 'website',
  statut        VARCHAR(40)  NOT NULL DEFAULT 'new',
  formulaire    VARCHAR(40)  NOT NULL DEFAULT 'contact',
  niveau        VARCHAR(120) NOT NULL DEFAULT '',
  objectif      TEXT         NULL,
  fonction      VARCHAR(120) NOT NULL DEFAULT '',
  besoin        TEXT         NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_leads_created (created_at),
  KEY idx_leads_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- digital_orders — commandes du checkout (mode démonstration, aucun paiement)
-- Identique à la table Supabase d'origine.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS digital_orders (
  id          CHAR(36)      NOT NULL,
  prenom      VARCHAR(80)   NOT NULL,
  nom         VARCHAR(80)   NOT NULL,
  email       VARCHAR(255)  NOT NULL,
  societe     VARCHAR(120)  NULL,
  items       LONGTEXT      NOT NULL COMMENT 'JSON : [{id,title,price,quantity}]',
  total_eur   DECIMAL(10,2) NOT NULL,
  status      VARCHAR(40)   NOT NULL DEFAULT 'pending',
  created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_orders_created (created_at),
  CONSTRAINT chk_orders_items CHECK (JSON_VALID(items))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Désinscription — tables reprises de Supabase pour conserver les données
-- existantes (jetons de désinscription et adresses à ne plus contacter).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS email_unsubscribe_tokens (
  id          CHAR(36)     NOT NULL,
  token       VARCHAR(200) NOT NULL,
  email       VARCHAR(255) NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  used_at     DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_unsub_token (token),
  UNIQUE KEY uq_unsub_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS suppressed_emails (
  id          CHAR(36)     NOT NULL,
  email       VARCHAR(255) NOT NULL,
  reason      VARCHAR(20)  NOT NULL COMMENT 'unsubscribe | bounce | complaint',
  metadata    LONGTEXT     NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_suppressed_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- rate_limits — limitation de débit des endpoints PHP.
-- Aucune adresse IP en clair : uniquement une empreinte salée, purgée après 24 h.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rate_limits (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  endpoint    VARCHAR(40) NOT NULL,
  ip_hash     CHAR(64)    NOT NULL,
  created_at  DATETIME    NOT NULL,
  PRIMARY KEY (id),
  KEY idx_rate_lookup (endpoint, ip_hash, created_at),
  KEY idx_rate_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
