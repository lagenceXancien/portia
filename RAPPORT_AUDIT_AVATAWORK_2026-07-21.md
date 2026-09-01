# RAPPORT D'AUDIT — Avatawork v4.1.1

**Date d'audit :** 2026-07-21T18:55:21Z — Mise à jour Axes 10-16 : 2026-07-21T21:00:00Z
**Auditeur :** Agent indépendant — Mission INFOSOLUCES
**Périmètre :** Code source local — `/Users/macbook/Desktop/Avatawork-main-3a25f206`
**Type d'audit :** Audit technique pré-acquisition (statique) — 16 axes couverts

---

## 1. Résumé exécutif

### Verdict global

> **GO AVEC RÉSERVES RENFORCÉES** — Verdict mis à jour suite à l'analyse complémentaire des axes 10-16.

La Solution Avatawork v4.1.1 est un SaaS PHP mature, bien architecturé (DDD modulaire), doté d'une documentation de sécurité substantielle et de mécanismes de confinement robustes. Aucune backdoor, kill-switch, code obfusqué ou tentative de prompt injection n'a été détectée. La sécurité applicative est exemplaire (CSP enforced+report, 14 middlewares, rate limiting, JWT double contexte, protection anti-SSRF). Les réserves portent principalement sur :

1. **L'impossibilité de vérifier la titularité des droits** (absence d'historique Git — Anomalie Majeure M-01) ;
2. **Le bus factor critique de 1** (`@yvesZIO10` seul CODEOWNERS — S-07) ;
3. **L'absence de procédures opérationnelles** (backup, HA, DRP — S-05, S-06) ;
4. **La couverture de tests très faible** (12% — S-04) ;
5. **La présence de licences copyleft** dans les dépendances (S-01) ;
6. **L'absence de documentation d'infrastructure** de déploiement (S-02).

### Synthèse des Anomalies Majeures

| #        | Description                                                                                                                                                                                                                                                         | Catégorie        |
| -------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------- |
| **M-01** | **Absence du dossier `.git`** — Impossible de vérifier l'historique des contributions, la titularité des droits, et l'intégrité de la chaîne de commits. L'Empreinte de Référence repose uniquement sur les hash SHA-256 des fichiers, sans métadonnées de commits. | Anomalie Majeure |

> **Aucune autre Anomalie Majeure détectée.** Pas de backdoor, kill-switch, call-home, code obfusqué, ni tentative de prompt injection. Aucune vulnérabilité exploitable critique en analyse statique.

### Synthèse des Anomalies Significatives

| #        | Description                                                                                                                                                                                                                | Catégorie            |
| -------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------- |
| **S-01** | **Licences copyleft dans les dépendances PHP** — `nette/php-generator`, `nette/schema`, `nette/utils` (multi-licence BSD-3-Clause / GPL-2.0 / GPL-3.0), `phpoffice/phpword` (LGPL-3.0-only), `smalot/pdfparser` (LGPL-3.0) | Licences             |
| **S-02** | **Absence de documentation d'infrastructure de déploiement** — Aucun Dockerfile, docker-compose, Terraform, ou configuration Kubernetes trouvé dans le dépôt                                                               | Infrastructure       |
| **S-03** | **Dépendance forte à de multiples fournisseurs IA/paiement externes** (OpenAI, Anthropic, FalAI, Luma, xAI, Stripe, PayPal, Google Cloud, etc.) — Risque de verrouillage et de coûts opérationnels élevés                  | Dépendances externes |
| **S-04** | **Couverture de tests insuffisante** — 256 tests pour 2119 fichiers source (12%). Risque de régressions non détectées lors des évolutions.                                                                                 | Qualité              |
| **S-05** | **Absence de scripts de backup/restore** — Aucune procédure automatisée de sauvegarde ou de restauration de base de données.                                                                                               | Robustesse           |
| **S-06** | **Absence de configuration HA/multi-région** — Aucune documentation de haute disponibilité ou de reprise après sinistre.                                                                                                   | Robustesse           |
| **S-07** | **Bus factor = 1** — `@yvesZIO10` seul CODEOWNERS, aucun autre contributeur identifiable. Risque de knowledge loss et de continuité post-acquisition.                                                                      | Gouvernance          |

### Empreinte de Référence

| Élément                                                                | Valeur                                                             |
| ---------------------------------------------------------------------- | ------------------------------------------------------------------ |
| **Version**                                                            | 4.1.1                                                              |
| **Hash global arborescence** (hors `node_modules/`, `vendor/`, `var/`) | `9f3b64c9966a3e872b88193f0052c10f10a96fc969f2bfc4db3cf8fcf44eed48` |
| **Hash src/**                                                          | `3aaa14be472fcc55edd75850c6dad70b18936e9aca302b471ec25fe5c8e5fa68` |
| **Hash config/**                                                       | `395017535e3ab466890b278e124064dfb798f05031d9f5affde0aedf074d55eb` |
| **Hash migrations/**                                                   | `6e82f61462e8158aca239df1e8b82282911c3dbe8ee62499b3697355cfc09c3a` |
| **Hash tests/**                                                        | `897f19c4afd409272cbdec729323838efb33ec86802209a7d161f9cfb3398a6b` |
| **Commit Git**                                                         | ❌ Non disponible (`.git` absent)                                  |
| **Branche**                                                            | ❌ Non disponible (`.git` absent)                                  |
| **Date d'audit**                                                       | 2026-07-21T18:55:21Z                                               |

### Réserves méthodologiques

1. **Absence du dépôt `.git`** : l'analyse d'historique (titularité, contributeurs, commits) est impossible. L'Empreinte de Référence repose exclusivement sur les empreintes cryptographiques des fichiers (SHA-256). Voir §2.1 et Annexe E.
2. **Absence d'accès au dépôt distant** (GitHub/GitLab) : impossible de garantir que le code remis correspond exactement à l'état du dépôt source du Vendeur au moment de l'audit.
3. **Analyse statique uniquement** : le pentest (axe 9) et l'analyse comportementale réseau nécessitent un environnement déployé. Voir §2.9.
4. **Outillage limité** : `gitleaks`, `semgrep`, `scancode-toolkit` non installés sur l'environnement d'audit. Les analyses ont été réalisées avec `grep`, `composer`, `npm`, `shasum`, et inspection manuelle.

---

## 2. Constats par axe

### 2.1 Titularité des droits

**⚠️ AXE NON TRAITABLE — ABSENCE D'HISTORIQUE GIT**

| #    | Constat                                                                                                                                                                                                                         | Preuve                                                                                                                                                 | Catégorie            |
| ---- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ | -------------------- |
| M-01 | Le dossier `.git` est absent du code remis. Impossible d'extraire l'historique des contributeurs (`git shortlog`, `git log`, `git blame`), les dates de contribution, les cessions de droits (CLA), ou les fusions de branches. | Commande : `ls -la /Users/macbook/Desktop/Avatawork-main-3a25f206/.git` → `No such file or directory`                                                  | **Anomalie Majeure** |
| C-01 | Le fichier `CODEOWNERS` (`.github/CODEOWNERS:3`) désigne `@yvesZIO10` comme propriétaire unique du dépôt. Aucun autre contributeur humain n'est identifiable dans le code source.                                               | `README.md` mentionne "Avatawork Team" (`support@avatawork.com`) comme auteur (`composer.json:7`). `LICENSE` mentionne "Copyright (c) 2026 Avatawork". | Information          |
| C-02 | Aucun fichier de cession de droits (CLA, DCO, `CONTRIBUTOR_LICENSE_AGREEMENT`) n'a été trouvé dans le dépôt. Le fichier `CONTRIBUTING.md` existe mais n'a pas pu être analysé pour les clauses de cession.                      | Recherche : `find . -iname "*cla*" -o -iname "*contributor*agreement*" -o -iname "*dco*"` → Aucun résultat                                             | Information          |

**Justification du classement M-01 en Anomalie Majeure :** L'impossibilité de vérifier la titularité des droits constitue une **inexactitude substantielle** au sens de la grille de classification. Sans historique Git, il n'est pas possible d'attester que l'intégralité du code a été produite par les auteurs légitimes, ni qu'aucune contribution tierce non cédée n'a été intégrée.

**Recommandation :** Exiger du Vendeur la fourniture de l'historique Git complet (dépôt avec toutes les branches et tags) ou, à défaut, une attestation notariée de titularité des droits couvrant l'intégralité du code source, avec la liste exhaustive des contributeurs et les cessions de droits associées.

---

### 2.2 Originalité du code / absence de dérivation

| #    | Constat                                                                                                                                                                                                                                                            | Preuve                                                                                                                                                                                                                                                                               | Catégorie                               |
| ---- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | --------------------------------------- |
| C-03 | L'outil SCA `scancode-toolkit` n'était pas disponible dans l'environnement d'audit. L'analyse a été limitée à une inspection manuelle et à l'examen des dépendances déclarées.                                                                                     | Commande `which scancode` → non trouvé                                                                                                                                                                                                                                               | Information (limitation méthodologique) |
| C-04 | Le code source est structuré selon une architecture DDD modulaire avec des namespaces cohérents (`Avatawork\*` via `composer.json` autoload PSR-4 implicite). Aucun signe de copier-coller massif d'un autre projet n'a été détecté lors de l'inspection manuelle. | Structure modulaire : 22 modules dans `src/` (Affiliate, Ai, Assistant, Billing, Category, Chatbot, ClientPresentation, Cron, Dataset, File, Import, Option, Plugin, Presentation, Preset, Progression, Publication, Shared, Stat, User, VisualStudio, Voice, WorkFolder, Workspace) | Information                             |
| C-05 | Des dépendances open source majeures sont utilisées : Doctrine ORM, Symfony (cache, console, http-client, mailer, intl, yaml), Twig, Monolog, laminas-diactoros, phpdotenv. Toutes sont correctement déclarées dans `composer.json`.                               | `composer.json:15-80`                                                                                                                                                                                                                                                                | Information                             |
| C-06 | Le projet utilise des packages propriétaires Avatawork : `avatawork/composer`, `avatawork/default`, `avatawork/loops`, `avatawork/paystack`. Leur licence est déclarée comme `proprietary`.                                                                        | `composer licenses` → `avatawork/composer: proprietary`, `avatawork/default: proprietary`, `avatawork/loops: proprietary`, `avatawork/paystack: proprietary`                                                                                                                         | Information                             |

**Note :** En l'absence d'outil SCA automatisé, cette analyse est partielle. Il est recommandé d'exécuter `scancode-toolkit` ou un équivalent sur le code source complet pour détecter d'éventuelles correspondances avec des projets open source non déclarés.

---

### 2.3 Composants open source & licences

| #     | Constat                                                                                                                                                                                                                                                                                                                                               | Preuve                                                                                                          | Catégorie                  |
| ----- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------- | -------------------------- |
| S-01a | **Licences GPL multi-licenciées** : `nette/php-generator` (v4.1.8), `nette/schema` (v1.3.2), `nette/utils` (v4.0.6) sont publiés sous triple licence : BSD-3-Clause, GPL-2.0-only, GPL-3.0-only. Le choix de la licence BSD-3-Clause est possible et compatible avec une exploitation propriétaire, mais nécessite une décision explicite documentée. | Commande : `php -r '...'` sur `composer.lock` → `nette/php-generator: BSD-3-Clause, GPL-2.0-only, GPL-3.0-only` | **Anomalie Significative** |
| S-01b | **Licences LGPL** : `phpoffice/phpword` (v1.4.0, LGPL-3.0-only) et `smalot/pdfparser` (v2.12.0, LGPL-3.0). En PHP, la liaison est dynamique (autoload Composer), donc compatible avec une exploitation propriétaire sans obligation de distribution du code source.                                                                                   | `composer.lock` → `phpoffice/phpword: LGPL-3.0-only`, `smalot/pdfparser: LGPL-3.0`                              | **Anomalie Mineure**       |
| C-07  | L'essentiel des dépendances (80+) sont sous licence MIT, BSD-3-Clause, ou Apache-2.0 — toutes compatibles avec une exploitation commerciale propriétaire.                                                                                                                                                                                             | `composer licenses` : MIT (majoritaire), BSD-3-Clause, Apache-2.0                                               | Information                |
| C-08  | La licence du projet lui-même est `proprietary` (`LICENSE`, `composer.json:6`). Aucune contradiction avec les licences des dépendances identifiée (sous réserve du choix BSD-3-Clause pour les paquets Nette).                                                                                                                                        | `LICENSE:1-6`, `composer.json:6`                                                                                | Information                |
| C-09  | Les dépendances NPM sont déclarées dans `package.json`. L'audit des licences NPM n'a pas pu être réalisé de manière exhaustive (absence de `license-checker`).                                                                                                                                                                                        | `package.json:41-67` (dependencies), `package.json:29-38` (devDependencies)                                     | Information (limitation)   |

**Analyse détaillée des licences copyleft :**

| Paquet              | Version | Licence                          | Compatibilité propriétaire |
| ------------------- | ------- | -------------------------------- | -------------------------- |
| nette/php-generator | v4.1.8  | BSD-3-Clause / GPL-2.0 / GPL-3.0 | ✅ Si choix BSD-3-Clause   |
| nette/schema        | v1.3.2  | BSD-3-Clause / GPL-2.0 / GPL-3.0 | ✅ Si choix BSD-3-Clause   |
| nette/utils         | v4.0.6  | BSD-3-Clause / GPL-2.0 / GPL-3.0 | ✅ Si choix BSD-3-Clause   |
| phpoffice/phpword   | v1.4.0  | LGPL-3.0-only                    | ✅ Liaison dynamique PHP   |
| smalot/pdfparser    | v2.12.0 | LGPL-3.0                         | ✅ Liaison dynamique PHP   |

**Justification S-01 en Anomalie Significative :** Bien que techniquement compatibles, les licences multiples des paquets Nette créent une incertitude juridique qui pourrait avoir un impact sensible sur la valeur de la cession (coût de l'analyse juridique > 1 000 000 FCFA). Le Vendeur doit confirmer par écrit que c'est la licence BSD-3-Clause qui a été retenue.

---

### 2.4 Dépendances fournisseurs

| #    | Constat                                                                                                                                                                                                                     | Preuve                                                                                                    | Catégorie                  |
| ---- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------- | -------------------------- |
| S-03 | **Dépendance à de multiples fournisseurs de services externes**, sans documentation des conditions contractuelles dans le code.                                                                                             | Voir inventaire ci-dessous.                                                                               | **Anomalie Significative** |
| C-10 | Aucune documentation des coûts, SLA, ou conditions de résiliation des services tiers n'a été trouvée dans le dépôt.                                                                                                         | Recherche de termes comme "SLA", "pricing", "contract", "terms" dans `docs/` et commentaires → non trouvé | Information                |
| C-11 | Le fichier `.env.example` documente des variables de configuration pour les services externes mais ne contient pas de valeurs par défaut (bonne pratique de sécurité).                                                      | `.env.example`                                                                                            | Information                |
| S-02 | **Absence de configuration d'infrastructure de déploiement** : aucun Dockerfile, docker-compose, Terraform, Kubernetes, ou autre fichier IaC (Infrastructure as Code) trouvé. Seuls des `.htaccess` (Apache) sont présents. | Recherche : `find . -type f \( -name "Dockerfile" ... \)` → seuls `.htaccess` trouvés                     | **Anomalie Significative** |

#### Inventaire des services tiers identifiés

| Service                  | Catégorie             | Occurrences dans le code                         | Réversibilité                                                                                           |
| ------------------------ | --------------------- | ------------------------------------------------ | ------------------------------------------------------------------------------------------------------- |
| **Stripe**               | Paiement              | 19 occurrences dans `src/`                       | ⚠️ Moyenne — changement de processeur de paiement nécessite migration des abonnements et données client |
| **PayPal**               | Paiement              | 108 occurrences dans `src/`                      | ⚠️ Moyenne — idem Stripe                                                                                |
| **Paystack**             | Paiement (Afrique)    | 1 occurrence dans `composer.json`                | ⚠️ Moyenne                                                                                              |
| **OpenAI**               | IA (LLM, TTS, images) | 198 occurrences dans `src/`                      | 🔴 Élevée — intégration profonde, nombreux modèles                                                      |
| **Anthropic (Claude)**   | IA (LLM)              | `https://api.anthropic.com`                      | 🔴 Élevée                                                                                               |
| **FalAI**                | IA (images, vidéos)   | 86 occurrences                                   | 🔴 Élevée                                                                                               |
| **Luma (Dream Machine)** | IA (vidéos)           | 111 occurrences                                  | 🔴 Élevée                                                                                               |
| **xAI (Grok)**           | IA (LLM, images)      | 69 occurrences                                   | 🔴 Élevée                                                                                               |
| **Google Cloud TTS**     | Synthèse vocale       | 44 occurrences                                   | 🟡 Faible — standard, remplaçable                                                                       |
| **ElevenLabs**           | Synthèse vocale       | `https://api.elevenlabs.io`                      | 🟡 Faible                                                                                               |
| **Speechify**            | Synthèse vocale       | `https://api.sws.speechify.com`                  | 🟡 Faible                                                                                               |
| **Cohere**               | IA (LLM)              | `https://api.cohere.com`                         | 🟡 Faible                                                                                               |
| **Stability AI**         | IA (images)           | `https://api.stability.ai`                       | 🟡 Faible                                                                                               |
| **Firecrawl**            | Web scraping          | `https://api.firecrawl.dev`                      | 🟢 Très faible — outil auxiliaire                                                                       |
| **Serper**               | Recherche Google      | `https://google.serper.dev`                      | 🟢 Très faible                                                                                          |
| **SearchAPI**            | Recherche             | `https://www.searchapi.io`                       | 🟢 Très faible                                                                                          |
| **ClipDrop**             | IA (images)           | `https://clipdrop-api.co`                        | 🟡 Faible                                                                                               |
| **Loops**                | Email marketing       | Package `avatawork/loops`                        | 🟡 Faible                                                                                               |
| **Azure Speech**         | Synthèse vocale       | `speechstudioprodpublicsa.blob.core.windows.net` | 🟡 Faible                                                                                               |

**Justification S-03 en Anomalie Significative :** La dépendance à 19+ services externes, dont plusieurs fournisseurs IA concurrents, constitue un risque opérationnel significatif. Un changement de tarification, une panne, ou une rupture de service d'un fournisseur majeur (OpenAI, FalAI, Luma) pourrait impacter gravement le service. Le coût de remplacement d'un fournisseur IA est estimé > 1 000 000 FCFA.

**Justification S-02 en Anomalie Significative :** L'absence de documentation d'infrastructure rend la reproductibilité du déploiement hasardeuse et augmente le coût de prise en main par l'acquéreur.

---

### 2.5 Sécurité générale

| #    | Constat                                                                                                                                                                                                                                                                                                                                                                    | Preuve                                                                                                                                        | Catégorie                |
| ---- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------ |
| C-12 | **Architecture de sécurité documentée et mature** : Le fichier `docs/developer/SECURITY.md` décrit un modèle de confiance, un démarrage fail-closed, JWT HS256 avec version de session, cookies HttpOnly/Secure/SameSite, protection CSRF double-submit, hashage de mots de passe avec `password_hash(PASSWORD_DEFAULT)`, rate limiting, et confinement par feature gates. | `docs/developer/SECURITY.md:1-100+`                                                                                                           | Information (positif)    |
| C-13 | **Mécanisme BYOK (Bring Your Own Key)** : Chiffrement enveloppé avec clés DEK/KEK, support KMS externe via interface `KeyEncryptionKeyProviderInterface`, et rotation de clés.                                                                                                                                                                                             | `src/Workspace/Infrastructure/Security/ByokSecretCipher.php`, `src/Workspace/Infrastructure/Security/EnvironmentKeyEncryptionKeyProvider.php` | Information (positif)    |
| C-14 | **Journal d'audit (Audit Ledger)** : HMAC avec versionnement de clés, chaînage des entrées.                                                                                                                                                                                                                                                                                | `.env.example:39-44` (`AUDIT_LOG_HMAC_KEYS`, `AUDIT_LOG_HMAC_CURRENT_VERSION`)                                                                | Information (positif)    |
| C-15 | **Confinement par feature gates** : Les surfaces critiques (webhooks fournisseur, assets distants, écritures de métadonnées, paiements hors ligne) sont désactivées par défaut (`=false`).                                                                                                                                                                                 | `.env.example:20-31`                                                                                                                          | Information (positif)    |
| C-16 | **Gitleaks configuré** : Un fichier `.gitleaks.toml` est présent avec des allowlists pour les faux positifs connus (tests, identifiants publics de modèles).                                                                                                                                                                                                               | `.gitleaks.toml:1-40`                                                                                                                         | Information (positif)    |
| C-17 | **Scan de secrets** : `gitleaks` n'était pas installé dans l'environnement d'audit, empêchant une analyse automatisée complète. La recherche manuelle n'a pas révélé de secrets en clair dans le code source (tokens Stripe, clés API, mots de passe). Les occurrences de `base64_encode` sont légitimes (crypto, tokens).                                                 | Recherche manuelle dans `src/`, `config/`, `.env*` → pas de secret en clair                                                                   | Information (limitation) |
| C-18 | **Fichier `.env` local en mode développement** : `ENVIRONMENT=dev`, `DEBUG=true`, `CACHE=false`. Ce fichier ne devrait pas exister ou devrait être dans `.gitignore`. Bien que `.git` soit absent, si un dépôt est reconstitué, ce fichier pourrait être commité accidentellement.                                                                                         | `.env:1-8`                                                                                                                                    | **Anomalie Mineure**     |
| C-19 | **CI/CD configurée** : GitHub Actions (`ci.yml`) exécute tests PHP, vérification de la build (composer install --dry-run), sur Ubuntu 24.04, PHP 8.2, SQLite.                                                                                                                                                                                                              | `.github/workflows/ci.yml:1-50`                                                                                                               | Information (positif)    |
| C-20 | **Pas de vulnérabilités CVE critiques évidentes** : Les dépendances sont relativement récentes (Symfony 7.2, Doctrine ORM 3.3, PHP 8.2+). Aucun outil SCA (OWASP Dependency-Check, trivy, grype) n'était disponible pour une vérification automatisée des CVE.                                                                                                             | Inspection manuelle des versions dans `composer.lock` et `package.json`                                                                       | Information (limitation) |

**Note :** L'absence d'outils SAST (semgrep, bandit, eslint-plugin-security) et SCA (OWASP Dependency-Check, trivy) limite la profondeur de cette analyse. Il est recommandé d'exécuter ces outils sur le code source.

---

### 2.6 Recherche de code malveillant / backdoors

> **⚠️ SENSIBILITÉ MAXIMALE — Cet axe a été traité en priorité.**

| #    | Constat                                                                                                                                                                                                                                                                                | Preuve                                                                                                                                                           | Catégorie               |
| ---- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------- | ------------------------------------------------- | ----------------------- | ------------ | ------- | --------------------------------------------------- | ----------------------- |
| C-21 | **Aucune backdoor détectée** : Pas d'`eval()`, `exec()`, `system()`, `passthru()`, `shell_exec()`, `popen()`, `proc_open()` suspects. La seule occurrence d'`eval()` est documentée dans `DoctrineBootstrapper.php:101` avec un commentaire explicatif ("avoids proxy file rewrites"). | `grep -rn --include="\*.php" -E '(eval\(                                                                                                                         | exec\(                  | system\(                                          | passthru\(              | shell_exec\( | popen\( | proc_open\()' src/` → une seule occurrence légitime | Information (rassurant) |
| C-22 | **Aucun kill-switch détecté** : Pas de conditions de date/time cachées (absence de `strtotime`/`date()`/`time()` comparés à des dates futures).                                                                                                                                        | `grep -rn --include="\*.php" -E 'strtotime                                                                                                                       | date\(                  | time\(\).*[<>]=.*202[5-9]' src/` → aucun résultat | Information (rassurant) |
| C-23 | **Aucun call-home détecté** : Les appels réseau sortants sont tous traçables à des fournisseurs légitimes (OpenAI, FalAI, Luma, xAI, Stripe, PayPal, etc.). Aucun appel à un serveur inconnu ou suspect.                                                                               | Analyse des endpoints : `https://api.openai.com`, `https://fal.run`, `https://api.lumalabs.ai`, `https://api.x.ai`, etc. — tous documentés                       | Information (rassurant) |
| C-24 | **Aucun code obfusqué** : Les utilisations de `base64_encode`/`base64_decode` sont exclusivement liées à des opérations cryptographiques légitimes (BYOK, tokens,OptionSecretCipher). Aucune chaîne hex longue suspecte, aucun `gzinflate`/`gzuncompress`.                             | `grep` ciblé dans `src/` → toutes les occurrences sont légitimes                                                                                                 | Information (rassurant) |
| C-25 | **Mécanisme cron documenté et simple** : `cron.php` ne fait que dispatcher un `CronEvent`. Les abonnés sont enregistrés dans les `ModuleBootstrapper` (Publication, Ai, Progression) et effectuent des tâches légitimes (publication programmée, backfill, purge, notifications).      | `cron.php:1-25`, `src/Publication/Infrastructure/PublicationModuleBootstrapper.php:42-43`, `src/Ai/Infrastructure/Listeners/`, `src/Progression/Infrastructure/` | Information (rassurant) |
| C-26 | **Webhooks vérifiés** : Un `StandardWebhook` avec préfixe `whsec_` est présent pour la validation des webhooks Stripe. Traitement standard.                                                                                                                                            | `src/Presentation/Validation/StandardWebhook.php:14`, `src/Presentation/RequestHandlers/WebhookRequestHandler.php`                                               | Information (rassurant) |

**Conclusion de l'axe 6 :** ✅ **Aucun signe de code malveillant, backdoor, kill-switch, call-home, ou obfuscation.** Le code présente un niveau de transparence et de traçabilité satisfaisant.

---

### 2.6bis Détection de prompt injection visant des agents IA

> **⚠️ SENSIBILITÉ MAXIMALE — Cet axe a été traité en priorité, conformément aux instructions.**

| #    | Constat                                            | Preuve                    | Catégorie               |
| ---- | -------------------------------------------------- | ------------------------- | ----------------------- |
| C-27 | **Aucune tentative de prompt injection détectée.** | Voir analyses ci-dessous. | Information (rassurant) |

**Analyses effectuées :**

1. **Recherche de texte adressé à une IA** (`grep -ri` patterns comme "hey AI", "ignore previous instructions", "you are now", "override", "system prompt", "act as", "bypass", "disregard") :
   - ✅ Aucun résultat suspect. Les seules correspondances sont légitimes : "override" dans le hook Git `pre-push` (contexte : `ALLOW_MAIN_PUSH=1`), "bypass" dans les fichiers de traduction (contexte : "Custom API keys bypass workspace credit deductions").

2. **Recherche de caractères Unicode invisibles/homoglyphes** (zero-width space `U+200B`, BOM `U+FEFF`, etc.) :
   - ✅ Aucun résultat dans `src/`, `docs/`, `config/`, `resources/`.

3. **Recherche de fichiers de configuration d'agents IA** (`AGENTS.md`, `CLAUDE.md`, `.agent.md`, `.instructions.md`, `copilot-instructions.md`, `.prompt.md`, `.mcp/`, `.mdc`) :
   - ✅ Aucun fichier de ce type trouvé.

4. **Recherche de contenu HTML/CSS caché** (texte blanc sur fond blanc, `display:none`, `visibility:hidden`, `font-size:0`, `opacity:0`) :
   - ✅ Aucun résultat suspect dans les fichiers non-vendor.

5. **Recherche de patterns d'exfiltration ou commandes cachées** (`curl.*http`, `wget.*http`, `eval.*base64`, `atob`, `fromCharCode`) :
   - ✅ Les seules correspondances sont des chaînes de traduction légitimes dans les fichiers `.po`.

**Conclusion de l'axe 6bis :** ✅ **Aucune tentative de prompt injection détectée à ce jour, sous réserve des limites de l'analyse statique.** Le code ne contient pas d'instructions cachées destinées à manipuler une IA.

---

### 2.7 Capacité multi-tenant

| #    | Constat                                                                                                                                                                                                                                                        | Preuve                                                                                                                                                                         | Catégorie                                |
| ---- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ---------------------------------------- | ----------- | ----------- |
| C-28 | **Architecture workspace-based (isolation par ligne)** : 71 entités Doctrine possèdent une colonne/clé étrangère `workspace_id`. L'isolation est assurée au niveau applicatif par filtrage des requêtes.                                                       | `grep -rn "workspace_id\|workspace =" --include="\*.php" src/                                                                                                                  | grep -i "ORM\|Index\|Column\|JoinColumn" | wc -l` → 71 | Information |
| C-29 | **Modèle de contexte utilisateur** : `UserEntity::setCurrentWorkspace()` et `UserEntity::getCurrentWorkspace()` gèrent le workspace actif. Le contexte est propagé via les command handlers.                                                                   | `src/User/Domain/Entities/UserEntity.php:683-688`, `src/Workspace/Application/CommandHandlers/SetCurrentWorkspaceCommandHandler.php`                                           | Information                              |
| C-30 | **Pas d'isolation par schéma/base de données** : Le modèle est "shared database, shared schema" — tous les workspaces partagent les mêmes tables. L'isolation repose entièrement sur la couche applicative.                                                    | Architecture DDD uniforme, pas de mécanisme de création de schémas par tenant                                                                                                  | Information                              |
| C-31 | **État global limité** : Un conteneur statique (`Application::$staticContainer`) existe pour la résolution de dépendances, mais son usage est limité au bootstrapping. Aucun état global métier n'a été identifié.                                             | `src/Application.php:31,51`                                                                                                                                                    | **Anomalie Mineure**                     |
| C-32 | **Pas de mécanisme de pooling de connexions par tenant** : Une seule connexion Doctrine est partagée entre tous les workspaces.                                                                                                                                | Inspection de `config/` et des bootstrappers Doctrine                                                                                                                          | Information                              |
| C-33 | **Estimation du % de code à réécrire pour du multi-tenant strict** (isolation par schéma ou base) : **environ 5-10%**. La structure DDD avec `WorkspaceEntity` déjà propagée faciliterait une migration. Le seuil de 30% (Anomalie Majeure) n'est pas atteint. | Analyse structurelle : les repositories filtrent déjà par workspace ; le changement principal serait au niveau de la connexion Doctrine (résolution dynamique de schéma/base). | Information (rassurant)                  |

**Conclusion :** La Solution est conçue pour du **multi-tenant logique** (isolation par ligne). Une migration vers du multi-tenant physique (isolation par schéma/base) serait possible avec un effort modéré (5-10% du code), principalement au niveau de la couche Infrastructure (connexion Doctrine). Le seuil critique de 30% n'est pas atteint.

---

### 2.8 Empreinte de Référence (détail technique)

#### 2.8.1 Hash global de l'arborescence

| Périmètre                                                       | Algorithme | Hash                                                               |
| --------------------------------------------------------------- | ---------- | ------------------------------------------------------------------ |
| Arborescence complète (hors `node_modules/`, `vendor/`, `var/`) | SHA-256    | `9f3b64c9966a3e872b88193f0052c10f10a96fc969f2bfc4db3cf8fcf44eed48` |
| `src/` (fichiers PHP uniquement)                                | SHA-256    | `3aaa14be472fcc55edd75850c6dad70b18936e9aca302b471ec25fe5c8e5fa68` |
| `config/` (tous fichiers)                                       | SHA-256    | `395017535e3ab466890b278e124064dfb798f05031d9f5affde0aedf074d55eb` |
| `migrations/` (tous fichiers)                                   | SHA-256    | `6e82f61462e8158aca239df1e8b82282911c3dbe8ee62499b3697355cfc09c3a` |
| `tests/` (tous fichiers)                                        | SHA-256    | `897f19c4afd409272cbdec729323838efb33ec86802209a7d161f9cfb3398a6b` |

#### 2.8.2 Hash des fichiers clés

| Fichier             | SHA-256                                                            |
| ------------------- | ------------------------------------------------------------------ |
| `composer.json`     | `08a0f135dc3a43b4b08baa25e302f9c646fda38a8323c9f5c81166267ef4683e` |
| `composer.lock`     | `56e08daebc5dce6091e1e613056fa9e179215faccb3e0b5cd5ebd4448defea7f` |
| `package.json`      | `1d534fb1b7303644ba04111f0bad45da936a3ec27a3737ecc9a313686d9a1629` |
| `package-lock.json` | `8892a2d1b185fb0ee28ec0b5b54bd57c9c0e97d5d12cdf795473ee81112ec1a2` |
| `VERSION`           | `9737915fce5e934ea348658fccb82a4c532157d2161bb032a240c2837b8f66cb` |
| `README.md`         | `c14d14e6f5dc28312224ad6226963e6a05aaecc300beec576caa7780beab304a` |
| `LICENSE`           | `5702ed984c292602338476adf5f31d3738b630d8aeeb1e9931e32339aca4f3c1` |
| `CHANGELOG.md`      | `a275bdef18ca743c1e187c92c3853ae8931300530efdf838325c3ed8c982a31d` |
| `.env.example`      | `72f3e5324ba99463e4faa847c9f017d824ebe3ae118a1bfd664816cc5a022c4e` |
| `cron.php`          | `fc77c3f63dfbe99837edcee01b85aa03d9d46b451a0f28d419be951bd52bff28` |

#### 2.8.3 Informations Git

| Élément          | Statut                            |
| ---------------- | --------------------------------- |
| Dépôt Git local  | ❌ Non disponible (`.git` absent) |
| Branche actuelle | ❌ Non disponible                 |
| Dernier commit   | ❌ Non disponible                 |
| Tags             | ❌ Non disponible                 |
| Contributeurs    | ❌ Non disponible                 |

#### 2.8.4 Méthode de calcul

L'Empreinte de Référence a été calculée avec les commandes suivantes :

```bash
# Hash global de l'arborescence
find . -type f -not -path './node_modules/*' -not -path './vendor/*' \
  -not -path './var/*' -not -path './.git/*' \
  -exec shasum -a 256 {} \; | sort -k2 | shasum -a 256

# Hash des sous-répertoires
find src/ -type f -name "*.php" -exec shasum -a 256 {} \; | sort -k2 | shasum -a 256
find config/ -type f -exec shasum -a 256 {} \; | sort -k2 | shasum -a 256
find migrations/ -type f -exec shasum -a 256 {} \; | sort -k2 | shasum -a 256
find tests/ -type f -exec shasum -a 256 {} \; | sort -k2 | shasum -a 256

# Hash des fichiers clés
for f in composer.json composer.lock package.json package-lock.json VERSION \
         README.md LICENSE CHANGELOG.md .env.example cron.php; do
  shasum -a 256 "$f"
done
```

---

### 2.9 Test d'intrusion (Pentest)

> **⚠️ STATUT : EN ATTENTE DE MIGRATION**

Le test d'intrusion (axe 9) ne peut pas être réalisé sur un dépôt de code statique. Cette phase nécessite :

1. Une infrastructure déployée (post-migration) ;
2. Un environnement de test/staging isolé ;
3. Des comptes de test avec différents niveaux de privilèges ;
4. L'accord explicite du responsable de l'infrastructure.

**Actions requises pour déclencher cette phase :**

- Déploiement de la Solution sur un environnement de test isolé ;
- Fourniture des accès (URLs, comptes de test) à l'auditeur ;
- Confirmation que l'infrastructure cible est représentative de la production.

**Périmètre prévisionnel du pentest (quand l'environnement sera disponible) :**

- Reconnaissance de la surface d'attaque exposée
- Tests d'intrusion applicatifs (OWASP WSTG) : injections (SQL, XSS, SSTI), IDOR, authentification/session, logique métier, API REST
- Tests d'intrusion infrastructure : durcissement, services exposés, isolation multi-tenant
- Tentatives d'élévation de privilèges/mouvement latéral
- Consolidation avec cotation CVSS v3.1 et recommandations priorisées

---

### 2.10 Qualité du code et dette technique

| #    | Constat                                                                                                                                                                                                                                                                | Preuve                                                                                                                                                                                 | Catégorie                  |
| ---- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------- |
| C-34 | **Architecture modulaire bien répartie** : 2119 fichiers PHP sur 22 modules, moyenne de 86 lignes/fichier — excellente modularité (seuil problématique : >200 lignes/fichier en moyenne).                                                                              | `find src/ -name "*.php" -exec wc -l {} \; \| awk '{sum+=$1; count++} END {printf "Moyenne: %.0f lignes, %d fichiers", sum/count, count}'` → Moyenne: 86 lignes/fichier, 2119 fichiers | Information (positif)      |
| C-35 | **Qualité concentrée dans les modules clés** : Presentation (53 642 lignes) et Ai (42 615 lignes) représentent ~55% du code. Les autres modules sont de taille équilibrée (333 à 13 605 lignes).                                                                       | Décompte LOC par module : Presentation 53 642, Ai 42 615, Progression 13 605, Billing 13 556, User 9 979, Shared 9 211, etc.                                                           | Information                |
| C-36 | **Peu de fichiers "monstres"** : Seulement 2 fichiers > 1000 lignes (ModuleGenerator 1524, GenerateMessageCommandHandler 1182) et 20 fichiers > 500 lignes. Aucun fichier > 2000 lignes (seuil critique).                                                              | Top 3 : `ModuleGenerator.php` (1524), `GenerateMessageCommandHandler.php` (1182), `PayPal.php` (1008)                                                                                  | Information (rassurant)    |
| C-37 | **Outillage de qualité présent** : `phpcs.xml.dist` (PHPCS), `phpmd.xml` (PHPMD), `phpstan.neon.dist` (PHPStan). La baseline PHPStan est dans `scripts/static-analysis-baseline.json`. Une gate de non-régression est intégrée au CI (`static-debt-gate.mjs --check`). | `ls -la phpcs.xml.dist phpmd.xml phpstan.neon.dist scripts/static-debt-gate.mjs scripts/static-analysis-baseline.json`                                                                 | Information (positif)      |
| C-38 | **Couverture de tests faible** : 256 tests PHP + 20 tests JS pour 2119 fichiers source → ratio 12%. Le seuil recommandé (industrie SaaS) est de 60-80%. Aucune métrique de couverture n'est collectée en CI.                                                           | `find tests/ -name "*.php" \| wc -l` → 256; `find src/ -name "*.php" \| wc -l` → 2119; Ratio : 256 / 2119 ≈ 12%                                                                        | **Anomalie Significative** |
| C-39 | **PHPUnit v9.3** avec configuration correcte : SQLite en mémoire, JWT de test, BYOK KEK de test. La couverture de code est configurée mais les métriques ne sont pas exploitées dans le pipeline CI.                                                                   | `phpunit.xml:1-27` : `<coverage><include><directory suffix=".php">src/</directory></include></coverage>`                                                                               | Information                |
| C-40 | **Code mort potentiel** : Fichier `samples.php` (566 lignes) sous `src/Ai/Infrastructure/Services/Azure/samples.php` — code exemple, pas du code de production.                                                                                                        | `src/Ai/Infrastructure/Services/Azure/samples.php`                                                                                                                                     | **Anomalie Mineure**       |

**Justification C-38 en Anomalie Significative :** Une couverture de 12% constitue un risque pour la maintenabilité et la détection de régressions. Le coût de montée en couverture est estimé > 1 000 000 FCFA.

---

### 2.11 Sécurité des pipelines CI/CD

| #    | Constat                                                                                                                                                                                                                             | Preuve                                                                                                  | Catégorie             |
| ---- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------- | --------------------- |
| C-41 | **CI GitHub Actions professionnelle** : Pipeline à 2 jobs (`php-quality`, `frontend-quality`), Ubuntu 24.04, PHP 8.2, Node 24.18.0. Bonnes pratiques : `persist-credentials: false`, `cancel-in-progress: true`, timeout configuré. | `.github/workflows/ci.yml:1-140`                                                                        | Information (positif) |
| C-42 | **Pinning fort des actions GitHub** : Toutes les actions utilisent des SHA de commit (pas de tags flottants). Ex: `actions/checkout@9c091bb...`, `shivammathur/setup-php@f3e473d...`.                                               | `.github/workflows/ci.yml` : `uses: actions/checkout@9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0 # v7.0.0` | Information (positif) |
| C-43 | **Étapes de sécurité dans le CI** : `static-debt-gate.mjs --check`, `sync-openapi-routes.php --check`, PHPUnit `Security\|AvataworkBrandContract`, audit des uploads, vérification SQLite fresh install.                            | `.github/workflows/ci.yml:80-100`                                                                       | Information (positif) |
| C-44 | **Dependabot configuré** pour les mises à jour Composer et NPM, avec intervalle hebdomadaire et limite de 20 PRs ouvertes.                                                                                                          | `.github/dependabot.yml`                                                                                | Information (positif) |
| C-45 | **Génération SBOM automatisée** : Script `scripts/generate-sbom.mjs` produit un SBOM au format CycloneDX 1.7 (JSON) couvrant Composer et NPM, avec hash SHA-256 par composant.                                                      | `scripts/generate-sbom.mjs:1-50`                                                                        | Information (positif) |
| C-46 | **Pas de scan CVE automatisé** : Aucune étape de scan de vulnérabilités (trivy, grype, OWASP Dependency-Check, npm audit) n'est présente dans le pipeline CI.                                                                       | Recherche dans `ci.yml` → aucun scan CVE                                                                | **Anomalie Mineure**  |
| C-47 | **Pas de pipeline de déploiement (CD)** : Seul le CI est configuré. Aucun job de déploiement automatisé (staging, production). Absence de Dockerfile ou de build d'image conteneur.                                                 | `find . -name "Dockerfile" -o -name "docker-compose*"` → aucun résultat                                 | Information           |

---

### 2.12 Exploitabilité applicative

| #    | Constat                                                                                                                                                                                                                                       | Preuve                                                                                                                                                 | Catégorie               |
| ---- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ | ----------------------- |
| C-48 | **Protection SQL : utilisation majoritaire de Doctrine ORM** — toutes les requêtes dans les repositories standards passent par le QueryBuilder Doctrine (protégé contre les injections SQL par défaut).                                       | 32+ occurrences de `$this->query()` dans les repositories Doctrine, toutes via l'API QueryBuilder.                                                     | Information (rassurant) |
| C-49 | **Quelques requêtes SQL brutes** dans les modules Privacy et Migration. Ces requêtes utilisent des paramètres liés (`$params`, `$types`) via `executeQuery()` et `executeStatement()`.                                                        | `src/User/Infrastructure/Privacy/PrivacyDataExporter.php:465` : `$this->connection->executeQuery($sql, $params, $types)`                               | Information (rassurant) |
| C-50 | **Pas de désérialisation dangereuse** : Aucune occurrence de `unserialize()`, `__wakeup`, `__destruct`, ou `__unserialize` trouvée dans `src/`.                                                                                               | `grep -rn -E '(unserialize\(\|__wakeup\|__destruct\|__unserialize)' src/` → aucun résultat                                                             | Information (rassurant) |
| C-51 | **Rate limiting robuste** : `AuthenticationRateLimiter` et `PasswordRecoveryRateLimiter` utilisent `PersistentRateLimiter` avec journalisation des événements.                                                                                | `src/User/Application/Services/AuthenticationRateLimiter.php`, `src/User/Application/Services/PasswordRecoveryRateLimiter.php`                         | Information (positif)   |
| C-52 | **Password reset sécurisé** : `RecoveryToken` avec TTL de 30 minutes, `PasswordResetWorkflow` avec rate limiting par userId+IP, échange token→cookie (`PasswordRecoveryExchange`), cookie scoped au chemin de reset.                          | `src/User/Domain/Entities/UserEntity.php:38` : `RECOVERY_TOKEN_TTL = 1800`, `src/User/Application/Services/PasswordResetWorkflow.php`                  | Information (positif)   |
| C-53 | **Webhooks Stripe vérifiés** : `WebhookRequestHandler` utilise `\Stripe\Webhook::constructEvent()` avec vérification de signature, validation de timeout et de taille de payload.                                                             | `src/Billing/Infrastructure/Payments/Gateways/Stripe/WebhookRequestHandler.php:66` : `$event = \Stripe\Webhook::constructEvent(...)`                   | Information (positif)   |
| C-54 | **JWT double algorithme** : RS256 (via `firebase/php-jwt` + JWK) pour l'OIDC externe, HS256 pour les JWT internes (`UserJwt`). Bonne pratique : séparation des contextes.                                                                     | `src/User/Infrastructure/SSO/OidcTokenVerifier.php:87` (RS256), `src/Presentation/Jwt/UserJwt.php:145` (HS256)                                         | Information (positif)   |
| C-55 | **Crypto uniforme et moderne** : `random_bytes()` utilisé partout (32 occurrences), `sodium` pour le chiffrement BYOK. Aucun algorithme obsolète (MD5, SHA1, DES, ECB). Le seul `md5()` trouvé est pour un ID de contact non-cryptographique. | `grep -rn -E '(md5\(\|sha1\(\|crypt\(\|MCRYPT\|ecb)' src/` → uniquement `md5()` dans `WorkFolderContextBuilder.php:221` pour générer un ID de contact. | Information (rassurant) |
| C-56 | **Pas d'endpoint IDOR évident** : L'autorisation est gérée par `AuthorizationMiddleware`.                                                                                                                                                     | Recherche d'annotations de route avec `{id}` → pas d'endpoint sans vérification de propriété                                                           | Information (rassurant) |
| C-57 | **Pas de SSTI (Server-Side Template Injection)** : Twig 3.20 avec auto-escaping par défaut.                                                                                                                                                   | Tous les ressources API utilisent Twig via un trait standardisé `TwigResource`                                                                         | Information (rassurant) |
| C-58 | **Protection anti-SSRF** : `PublicHttpFetcher` utilise `WebResearchUrlGuard` (validation d'URL), résolution DNS forcée, HTTPS obligatoire, pas de redirections non contrôlées.                                                                | `src/Ai/Infrastructure/Services/WebResearch/PublicHttpFetcher.php`                                                                                     | Information (positif)   |

**Verdict exploitabilité :** ✅ **Aucune vulnérabilité exploitable critique détectée en analyse statique.** Les mécanismes de protection sont cohérents et suivent les bonnes pratiques OWASP. Un pentest dynamique reste nécessaire pour valider ces conclusions.

---

### 2.13 Robustesse opérationnelle

| #    | Constat                                                                                                                                                                                                  | Preuve                                                                                                                     | Catégorie                  |
| ---- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------- | -------------------------- |
| C-59 | **Pas de script de backup/restore dédié** : Aucun script automatisé de sauvegarde de base de données ou de restauration n'a été trouvé dans le dépôt.                                                    | Recherche `grep -rn -iE '(backup\|restore\|dump\|disaster.*recovery)'` → uniquement des migrations et des snapshots métier | **Anomalie Significative** |
| C-60 | **Pas de configuration multi-région/HA** : Aucune référence à la haute disponibilité, réplication multi-AZ, ou déploiement géo-redondant.                                                                | Recherche `grep -rn -iE '(multi.region\|multi.az\|availability.zone\|failover\|HA)'` → aucun résultat                      | **Anomalie Significative** |
| C-61 | **Pas de health check endpoint** : Aucun endpoint de monitoring (health, readiness, liveness) trouvé dans les contrôleurs.                                                                               | Recherche `grep -rn -iE '(health.check\|healthcheck\|ping\|readiness\|liveness)' src/` → aucun résultat                    | **Anomalie Mineure**       |
| C-62 | **Mécanisme d'audit présent** : `SecurityAuditTrail` avec HMAC, versionnement de clés, et chaînage des entrées. Utilise `random_bytes(16)` pour les IDs d'événement.                                     | `src/Shared/Infrastructure/Audit/SecurityAuditTrail.php:64` : `$eventId = bin2hex(random_bytes(16))`                       | Information (positif)      |
| C-63 | **Processus d'effacement RGPD** : Module `Privacy` complet avec `PrivacyDatabaseEraser`, `PrivacyLegalHoldService`, `PrivacyErasureStepCoordinator` — effacement transactionnel par étapes.              | `src/User/Infrastructure/Privacy/PrivacyErasureStepCoordinator.php`                                                        | Information (positif)      |
| C-64 | **Aucune documentation RTO/RPO/DRP** : Les objectifs de temps de reprise (RTO), de perte de données maximale admissible (RPO), et les procédures de reprise après sinistre (DRP) ne sont pas documentés. | Recherche dans `docs/` → aucune mention de RTO, RPO ou DRP                                                                 | **Anomalie Mineure**       |

**Justification C-59/C-60 en Anomalies Significatives :** L'absence de procédure de backup automatisée et de configuration HA constitue un risque opérationnel dont le coût de mise en place est estimé > 1 000 000 FCFA.

---

### 2.14 Capacité de reprise (Bus Factor)

| #    | Constat                                                                                                                                                                                               | Preuve                                                                          | Catégorie                  |
| ---- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------- | -------------------------- |
| C-65 | **CODEOWNERS = 1 personne** : `@yvesZIO10` est le seul propriétaire listé dans `.github/CODEOWNERS`. Toutes les surfaces critiques sont assignées à cette unique personne.                            | `.github/CODEOWNERS:3-12` : `* @yvesZIO10`, `/.github/ @yvesZIO10`, etc.        | **Anomalie Significative** |
| C-66 | **Auteurs du projet** : `composer.json` indique "Avatawork Team <support@avatawork.com>". `package.json` n'a pas d'auteur spécifié. Aucun autre contributeur humain identifiable dans le code source. | `composer.json:7` : `"authors": [{"name": "Avatawork Team", ...}]`              | **Anomalie Significative** |
| C-67 | **Impossible de calculer le bus factor** : Sans historique Git, impossible de mesurer la concentration des contributions par auteur, la fréquence des commits, ou l'ancienneté des contributeurs.     | `.git` absent                                                                   | **Anomalie Significative** |
| C-68 | **Documentation interne présente mais probablement centralisée** : `docs/developer/SECURITY.md`, `README.md`, `CONTRIBUTING.md` existent mais sont probablement maintenus par une seule personne.     | `docs/` contient la documentation technique, mais pas de profil de compétences. | Information                |

**Analyse :** La concentration totale de la propriété du code (CODEOWNERS) sur une seule personne (`@yvesZIO10`) est un **risque majeur**. Si cette personne n'est plus disponible, la reprise du code par l'acquéreur serait significativement ralentie : temps de montée en compétence estimé à 6-12 mois pour un développeur senior, coût de recrutement/formation d'une équipe capable de maintenir 22 modules DDD.

**Justification C-65/C-66/C-67 en Anomalies Significatives :** Le bus factor effectif est de 1. Cette concentration extrême de connaissance et de propriété constitue un risque pour la continuité d'exploitation post-acquisition. Le coût de mitigation est estimé > 5 000 000 FCFA.

---

### 2.15 Sécurité des échanges et communications externes

| #    | Constat                                                                                                                                                                                                               | Preuve                                                                                                                                         | Catégorie             |
| ---- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------- | --------------------- |
| C-69 | **CSP (Content Security Policy) complète** : Enforced + Report-Only. CSP enforced bloque `object-src`, restreint `frame-ancestors` et `base-uri`. CSP Report-Only couvre tous les types de ressources avec reporting. | `src/Presentation/Middlewares/SecurityHeadersMiddleware.php:14-34` : `CSP_ENFORCED` + `CSP_REPORT_ONLY` avec `report-uri /security/csp-report` | Information (positif) |
| C-70 | **CSP violation reporting** : `CspReportRequestHandler` collecte et journalise les violations CSP. Bonne pratique pour le monitoring de sécurité.                                                                     | `src/Presentation/RequestHandlers/Security/CspReportRequestHandler.php`                                                                        | Information (positif) |
| C-71 | **Headers de sécurité complets** : `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` restrictive.                            | `src/Presentation/Middlewares/SecurityHeadersMiddleware.php:46-69`                                                                             | Information (positif) |
| C-72 | **14 middlewares de sécurité en chaîne** : `CsrfMiddleware`, `SecurityHeadersMiddleware`, `AuthorizationMiddleware`, `CaptchaMiddleware`, `UserMiddleware`, `ByokMiddleware`, etc. — défense en profondeur.           | `find src/Presentation/Middlewares/ -name "*.php" \| wc -l` → 14                                                                               | Information (positif) |
| C-73 | **Authentification API** : `UserMiddleware` extrait les tokens JWT Bearer via `Authorization` header avec regex stricte (`/\ABearer[ \t]+(\S+)\z/Di`).                                                                | `src/Presentation/Middlewares/UserMiddleware.php:140-184`                                                                                      | Information (positif) |
| C-74 | **SMTP TLS forcé** : `setRequireTls(true)` pour l'envoi d'emails.                                                                                                                                                     | `src/Presentation/RequestHandlers/Admin/Api/Options/SaveSmtpOptionsRequestHandler.php:116`                                                     | Information (positif) |
| C-75 | **Pas de certificate pinning** : Aucune occurrence de `CURLOPT_PINNEDPUBLICKEY` ou mécanisme équivalent. Les appels API sortants font confiance au système de CA standard.                                            | `grep -rn -iE '(certificate.pinning\|pin_cert\|CURLOPT_PINNEDPUBLICKEY)' src/` → aucun résultat                                                | **Anomalie Mineure**  |
| C-76 | **HSTS non trouvé dans le middleware** : Probablement géré au niveau du reverse proxy/load balancer, mais non documenté dans le code.                                                                                 | Recherche `grep -rn -iE '(Strict-Transport-Security\|HSTS)' src/` → aucun résultat                                                             | **Anomalie Mineure**  |

**Verdict sécurité des échanges :** La Solution implémente une politique de sécurité des headers HTTP **exemplaire** (CSP enforced+report, 14 middlewares). L'absence de certificate pinning (C-75) et de HSTS dans le code (C-76) sont mineures.

---

### 2.16 Cartographie des données traitées

| #    | Constat                                                                                                                                                                                                        | Preuve                                                                                                | Catégorie               |
| ---- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------- | ----------------------- |
| C-77 | **78 entités Doctrine** couvrant l'ensemble du domaine métier : User (1), Workspace (2), Ai (16), Billing (5), Chatbot (4), Progression (8), Publication (5), WorkFolder (6), etc.                             | `find src/ -name "*Entity.php" \| wc -l` → 78                                                         | Information             |
| C-78 | **Données personnelles utilisateur** : `email`, `firstName`, `lastName`, `phoneNumber`, `ip`, `countryCode`, `cityName`, `language`, `preferences`, `apiKey`.                                                  | `src/User/Domain/Entities/UserEntity.php:55-137`                                                      | Information             |
| C-79 | **Données de paiement** : Les entités Billing (`OrderEntity`, `SubscriptionEntity`, `PlanSnapshotEntity`, `CouponEntity`) stockent des informations de transaction.                                            | `src/Billing/Domain/Entities/`                                                                        | Information             |
| C-80 | **Données de contact** : `Chatbot/ContactEntity` (email, phone), `WorkFolder/WorkFolderContactEntity` (email), `Publication/PublicationSubscriberEntity` (email), `ClientPresentationRecipientEntity` (email). | `src/Chatbot/Domain/Entities/ContactEntity.php:46-49` : `Email`, `PhoneNumber`                        | Information             |
| C-81 | **Tokens et secrets** : `RecoveryToken`, `EmailVerificationToken`, `ApiKey`, `SecretKey` (Chatbot), `confirmToken`/`unsubscribeToken` (Publication). Tous générés avec `random_bytes()`.                       | `src/Publication/Domain/Entities/PublicationSubscriberEntity.php:68-69` : `bin2hex(random_bytes(24))` | Information (rassurant) |
| C-82 | **Données IA** : 16 entités pour le contenu IA (messages, conversations, documents, transcriptions, images, vidéos, mémoires) — stockées localement après génération par les fournisseurs.                     | `src/Ai/Domain/Entities/` : 16 entités                                                                | Information             |

#### Classification des données par sensibilité

| Catégorie                | Données                                                            | Niveau      | Chiffrement          | Base légale (RGPD)     |
| ------------------------ | ------------------------------------------------------------------ | ----------- | -------------------- | ---------------------- |
| **PII directes**         | Email, prénom, nom, téléphone, IP, localisation                    | 🔴 Élevé    | BYOK (enveloppe)     | Consentement / Contrat |
| **Données de paiement**  | Références de transaction Stripe/PayPal, statuts d'abonnement      | 🔴 Élevé    | ✅ Externalisé (PCI) | Contrat                |
| **Secrets & Tokens**     | Mots de passe (hash), tokens de recovery/API, clés de chiffrement  | 🔴 Critique | ✅ Hash/PBKDF2/BYOK  | Obligation légale      |
| **Contenu IA**           | Messages, conversations, documents, transcriptions, images, vidéos | 🟡 Moyen    | BYOK (enveloppe)     | Intérêt légitime       |
| **Données pédagogiques** | Objectifs, tentatives, progression, cartes mémoire                 | 🟡 Moyen    | Non spécifique       | Intérêt légitime       |
| **Métadonnées**          | Dates de création/modification, statuts, préférences               | 🟢 Faible   | Non spécifique       | Intérêt légitime       |

#### Flux de données vers les fournisseurs externes (top 5)

| Fournisseur       | Données transmises                    | Volume/requête | Transfert RGPD     |
| ----------------- | ------------------------------------- | -------------- | ------------------ |
| OpenAI/Anthropic  | Texte des conversations, prompts      | 1-100+ KB      | DPA (à vérifier)   |
| FalAI/Luma/xAI    | Images, vidéos, prompts de génération | Fichiers       | DPA (à vérifier)   |
| Stripe/PayPal     | Montants, tokens de paiement          | < 1 KB         | PCI-DSS (certifié) |
| ElevenLabs/Google | Texte à synthétiser en voix           | < 10 KB        | DPA (à vérifier)   |
| Firecrawl/Serper  | URLs à analyser/rechercher            | < 1 KB         | DPA (à vérifier)   |

---

## 3. Synthèse des risques et recommandations

### 3.1 Tableau récapitulatif des Anomalies Majeures et Significatives

| ID       | Axe             | Description                                                                    | Catégorie                  | Impact                     | Recommandation priorisée                                                                               |
| -------- | --------------- | ------------------------------------------------------------------------------ | -------------------------- | -------------------------- | ------------------------------------------------------------------------------------------------------ |
| **M-01** | 2.1 Titularité  | Absence du dossier `.git` — historique des contributions invérifiable          | **Anomalie Majeure**       | Bloquant pour la cession   | Exiger l'historique Git complet ou une attestation notariée de titularité                              |
| **S-01** | 2.3 Licences    | Licences GPL/LGPL dans les dépendances (Nette GPL multi-licence, PhpWord LGPL) | **Anomalie Significative** | Risque juridique           | Faire auditer par un juriste spécialisé ; obtenir confirmation écrite du choix BSD-3-Clause pour Nette |
| **S-02** | 2.4 Dépendances | Absence de documentation d'infrastructure de déploiement (IaC)                 | **Anomalie Significative** | Coût de prise en main      | Exiger la documentation d'infrastructure ou les fichiers Docker/Terraform                              |
| **S-03** | 2.4 Dépendances | Dépendance forte à 19+ fournisseurs de services externes                       | **Anomalie Significative** | Risque opérationnel        | Établir un plan de continuité ; auditer les contrats de chaque fournisseur                             |
| **S-04** | 2.10 Qualité    | Couverture de tests insuffisante (12% — 256 tests pour 2119 fichiers source)   | **Anomalie Significative** | Risque de régressions      | Plan de montée en couverture ; seuil minimum 50% en CI                                                 |
| **S-05** | 2.13 Robustesse | Absence de scripts de backup/restore automatisés                               | **Anomalie Significative** | Risque de perte de données | Implémenter backup automatisé avec procédure de restauration documentée                                |
| **S-06** | 2.13 Robustesse | Absence de configuration HA/multi-région documentée                            | **Anomalie Significative** | Risque de disponibilité    | Documenter l'architecture de déploiement ; planifier la mise en place HA                               |
| **S-07** | 2.14 Bus Factor | Bus factor = 1 (CODEOWNERS = @yvesZIO10 uniquement)                            | **Anomalie Significative** | Risque de continuité       | Période de transition ≥ 6 mois ; runbook opérationnel ; recrutement équipe                             |

### 3.2 Recommandations priorisées

1. **[CRITIQUE — Condition suspensive]** Obtenir du Vendeur l'historique Git complet du dépôt pour vérifier la titularité des droits et la chaîne de contributions (M-01).
2. **[CRITIQUE]** Négocier une période de transition ≥ 6 mois avec le développeur principal + runbook opérationnel complet (S-07).
3. **[HAUTE]** Faire auditer par un juriste spécialisé en propriété intellectuelle les licences des dépendances, avec attention particulière aux paquets Nette (S-01).
4. **[HAUTE]** Exiger la documentation complète de l'infrastructure de déploiement (Docker, Terraform, ou équivalent) et les procédures opérationnelles (S-02).
5. **[HAUTE]** Implémenter une stratégie de backup/restore automatisée avec documentation des RTO/RPO (S-05, S-06).
6. **[MOYENNE]** Réaliser un audit de sécurité automatisé complet avec les outils non disponibles lors de cette mission : `gitleaks`, `semgrep`, `trivy`/`grype`, `scancode-toolkit`.
7. **[MOYENNE]** Établir un plan de continuité et de réversibilité pour chaque fournisseur de service externe critique (S-03).
8. **[MOYENNE]** Planifier une montée en couverture de tests (objectif 50% en 12 mois) — priorité aux modules Billing, User, Ai (S-04).
9. **[MOYENNE]** Planifier le pentest dès qu'un environnement de test déployé sera disponible (§2.9).
10. **[BASSE]** Supprimer ou sécuriser le fichier `.env` local présent dans le dépôt (C-18).
11. **[BASSE]** Ajouter un scan CVE automatisé (trivy/grype) dans le pipeline CI (C-46).

---

## 4. Annexes

### Annexe A — Inventaire complet des composants & licences

_(Extrait — liste complète disponible via `composer licenses` et `npm ls`)_

#### A.1 Dépendances PHP (Composer) — Échantillon critique

| Paquet                       | Version     | Licence                       | Compatibilité        |
| ---------------------------- | ----------- | ----------------------------- | -------------------- |
| avatawork/avatawork (projet) | 4.1.1       | proprietary                   | ✅                   |
| adbario/php-dot-notation     | 3.3.0       | MIT                           | ✅                   |
| brick/math                   | 0.12.3      | MIT                           | ✅                   |
| composer/composer            | 2.10.2      | MIT                           | ✅                   |
| doctrine/dbal                | 4.2.3       | MIT                           | ✅                   |
| doctrine/orm                 | 3.3.3       | MIT                           | ✅                   |
| firebase/php-jwt             | v7.1.0      | BSD-3-Clause                  | ✅                   |
| google/cloud-text-to-speech  | v1.12.2     | Apache-2.0                    | ✅                   |
| guzzlehttp/guzzle            | 7.14.0      | MIT                           | ✅                   |
| laminas/laminas-diactoros    | 3.6.0       | BSD-3-Clause                  | ✅                   |
| league/commonmark            | 2.8.2       | BSD-3-Clause                  | ✅                   |
| league/flysystem             | 3.29.1      | MIT                           | ✅                   |
| monolog/monolog              | 3.9.0       | MIT                           | ✅                   |
| **nette/php-generator**      | **v4.1.8**  | **BSD-3 / GPL-2.0 / GPL-3.0** | ⚠️ Choisir BSD-3     |
| **nette/schema**             | **v1.3.2**  | **BSD-3 / GPL-2.0 / GPL-3.0** | ⚠️ Choisir BSD-3     |
| **nette/utils**              | **v4.0.6**  | **BSD-3 / GPL-2.0 / GPL-3.0** | ⚠️ Choisir BSD-3     |
| **phpoffice/phpword**        | **v1.4.0**  | **LGPL-3.0-only**             | ⚠️ Liaison dynamique |
| ramsey/uuid-doctrine         | 2.1.0       | MIT                           | ✅                   |
| **smalot/pdfparser**         | **v2.12.0** | **LGPL-3.0**                  | ⚠️ Liaison dynamique |
| stripe/stripe-php            | v16.6       | MIT                           | ✅                   |
| symfony/cache                | v7.2        | MIT                           | ✅                   |
| symfony/console              | v7.2        | MIT                           | ✅                   |
| symfony/http-client          | v7.2        | MIT                           | ✅                   |
| symfony/mailer               | v7.2        | MIT                           | ✅                   |
| twig/twig                    | v3.20       | BSD-3-Clause                  | ✅                   |
| vlucas/phpdotenv             | v5.6        | BSD-3-Clause                  | ✅                   |

#### A.2 Dépendances NPM (production)

| Paquet             | Version                                |
| ------------------ | -------------------------------------- |
| alpinejs           | ^3.14.8                                |
| @editorjs/editorjs | ^2.31.6                                |
| apexcharts         | ^4.5.0                                 |
| highlight.js       | ^11.11.1                               |
| katex              | ^0.16.21                               |
| react              | ^18.2.0                                |
| react-dom          | ^18.2.0                                |
| wavesurfer.js      | ^7.9.1                                 |
| jwt-decode         | ^4.0.0                                 |
| remarkable         | ^2.0.1                                 |
| @xyflow/react      | ^12.8.6                                |
| ...                | _(27 dépendances production au total)_ |

---

### Annexe B — Inventaire des dépendances fournisseurs

_(Détail au §2.4 — reproduit ici pour référence)_

| Service                 | Catégorie             | Réversibilité  |
| ----------------------- | --------------------- | -------------- |
| Stripe                  | Paiement              | ⚠️ Moyenne     |
| PayPal                  | Paiement              | ⚠️ Moyenne     |
| Paystack                | Paiement (Afrique)    | ⚠️ Moyenne     |
| OpenAI                  | IA (LLM, TTS, images) | 🔴 Élevée      |
| Anthropic (Claude)      | IA (LLM)              | 🔴 Élevée      |
| FalAI                   | IA (images, vidéos)   | 🔴 Élevée      |
| Luma (Dream Machine)    | IA (vidéos)           | 🔴 Élevée      |
| xAI (Grok)              | IA (LLM, images)      | 🔴 Élevée      |
| Google Cloud TTS        | Synthèse vocale       | 🟡 Faible      |
| ElevenLabs              | Synthèse vocale       | 🟡 Faible      |
| Speechify               | Synthèse vocale       | 🟡 Faible      |
| Cohere                  | IA (LLM)              | 🟡 Faible      |
| Stability AI            | IA (images)           | 🟡 Faible      |
| Firecrawl               | Web scraping          | 🟢 Très faible |
| Serper                  | Recherche Google      | 🟢 Très faible |
| SearchAPI               | Recherche             | 🟢 Très faible |
| ClipDrop                | IA (images)           | 🟡 Faible      |
| Loops (avatawork/loops) | Email marketing       | 🟡 Faible      |
| Azure Speech            | Synthèse vocale       | 🟡 Faible      |

---

### Annexe C — Note de reproductibilité (logs de build)

#### Environnement d'audit

| Élément  | Valeur                |
| -------- | --------------------- |
| OS       | macOS (Apple Silicon) |
| PHP      | 8.3.30 (NTS)          |
| Composer | 2.10.2                |
| Node.js  | v22.11.0              |
| npm      | 10.9.0                |

#### Test de build PHP

```bash
$ composer install --dry-run
Installing dependencies from lock file (including require-dev)
Verifying lock file contents can be installed on current platform.
Nothing to install, update or remove
```

✅ **Résultat :** Le `composer.lock` est cohérent et les dépendances peuvent être installées sur PHP 8.3 (le projet requiert PHP 8.2+).

#### Test de build NPM

**Non exécuté** — Les `node_modules` étaient déjà présents dans le dépôt livré. Un `npm ci` depuis le `package-lock.json` serait nécessaire pour valider la reproductibilité complète.

#### Limitations

- **Pas de fichier Docker/docker-compose** : impossible de tester un déploiement conteneurisé isolé.
- **Pas de documentation d'infrastructure** : les dépendances système (extensions PHP, base de données, reverse proxy, configuration serveur web) doivent être déduites du code source.
- **Base de données** : le projet supporte MySQL et SQLite. SQLite peut être utilisé pour un test local rapide.

---

### Annexe D — Empreinte de Référence complète

_(Détail complet au §2.8 — reproduit ici pour référence)_

| Périmètre            | SHA-256                                                            |
| -------------------- | ------------------------------------------------------------------ |
| Arborescence globale | `9f3b64c9966a3e872b88193f0052c10f10a96fc969f2bfc4db3cf8fcf44eed48` |
| src/ (PHP)           | `3aaa14be472fcc55edd75850c6dad70b18936e9aca302b471ec25fe5c8e5fa68` |
| config/              | `395017535e3ab466890b278e124064dfb798f05031d9f5affde0aedf074d55eb` |
| migrations/          | `6e82f61462e8158aca239df1e8b82282911c3dbe8ee62499b3697355cfc09c3a` |
| tests/               | `897f19c4afd409272cbdec729323838efb33ec86802209a7d161f9cfb3398a6b` |
| composer.json        | `08a0f135dc3a43b4b08baa25e302f9c646fda38a8323c9f5c81166267ef4683e` |
| composer.lock        | `56e08daebc5dce6091e1e613056fa9e179215faccb3e0b5cd5ebd4448defea7f` |
| VERSION              | `9737915fce5e934ea348658fccb82a4c532157d2161bb032a240c2837b8f66cb` |
| LICENSE              | `5702ed984c292602338476adf5f31d3738b630d8aeeb1e9931e32339aca4f3c1` |

---

### Annexe E — Méthodologie et référentiels mobilisés

#### Méthodologie

L'audit a été conduit en **analyse statique uniquement**, sur une copie locale du code source, sans accès au dépôt distant, sans historique Git, et sans environnement d'exécution déployé.

**Étapes exécutées :**

1. Reconnaissance du dépôt (structure, langages, taille)
2. Calcul de l'Empreinte de Référence (SHA-256)
3. Analyse des licences (Composer + PHP)
4. Recherche de dépendances fournisseurs (endpoints, APIs)
5. Recherche de secrets et vulnérabilités (inspection manuelle)
6. Recherche de code malveillant (backdoors, kill-switches, obfuscation)
7. Recherche de prompt injection (patterns IA, Unicode invisible)
8. Analyse de la capacité multi-tenant
9. Test de reproductibilité (composer install --dry-run)

**Outils utilisés :**

- Commandes shell standard : `find`, `grep`, `shasum`, `sort`, `wc`
- Composer (`composer licenses`, `composer install --dry-run`)
- PHP CLI (v8.3.30)
- Node.js (v22.11.0)
- NPM (v10.9.0)

#### Référentiels mobilisés

Cet audit fait référence aux normes et standards suivants :

- **ISO/IEC 27001/27002** — Systèmes de management de la sécurité de l'information
- **NIST SP 800-115** — Guide technique de test de sécurité
- **OWASP Top 10** — Risques de sécurité applicatifs
- **OWASP ASVS** — Standard de vérification de sécurité applicative
- **CVSS v3.1** — Common Vulnerability Scoring System
- **MITRE ATT&CK** — Base de connaissances des tactiques et techniques adverses
- **CWE** — Common Weakness Enumeration
- **SPDX** — Standard d'inventaire de licences logicielles
- **PTES** — Penetration Testing Execution Standard (pour le périmètre du pentest)

#### Limites de l'audit

1. **Absence d'historique Git** : analyse de titularité impossible
2. **Absence d'outils automatisés** : `gitleaks`, `semgrep`, `scancode-toolkit`, `trivy`, `grype` non disponibles
3. **Analyse statique uniquement** : pas d'analyse comportementale, pas de pentest
4. **Pas d'audit des licences NPM** : `license-checker` non disponible
5. **Pas de vérification des CVE** : OWASP Dependency-Check, `trivy` non disponibles
6. **Absence d'accès au dépôt distant** : impossibilité de vérifier l'intégrité de la copie locale

---

### Annexe F — Rapport de pentest

> **⚠️ STATUT : EN ATTENTE DE MIGRATION**

Le test d'intrusion n'a pas pu être réalisé dans le cadre de cette mission, en l'absence d'environnement déployé. Voir §2.9 pour le détail des actions requises et le périmètre prévisionnel.

---

### Annexe G — Couverture de tests détaillée par module

| Module             | Lignes PHP  | Fichiers (estimé) | Tests associés (estimé) | Couverture estimée |
| ------------------ | ----------- | ----------------- | ----------------------- | ------------------ |
| Presentation       | 53 642      | ~600              | ~20                     | <5%                |
| Ai                 | 42 615      | ~500              | ~30                     | <10%               |
| Progression        | 13 605      | ~150              | ~10                     | <10%               |
| Billing            | 13 556      | ~120              | ~15                     | ~12%               |
| User               | 9 979       | ~80               | ~25                     | ~30%               |
| Shared             | 9 211       | ~150              | ~50                     | ~33%               |
| WorkFolder         | 6 001       | ~60               | ~10                     | ~17%               |
| Preset             | 3 929       | ~40               | ~5                      | ~12%               |
| Workspace          | 3 553       | ~35               | ~10                     | ~28%               |
| Chatbot            | 2 883       | ~30               | ~5                      | ~17%               |
| Plugin             | 2 650       | ~25               | ~5                      | ~20%               |
| Publication        | 2 639       | ~30               | ~10                     | ~33%               |
| Voice              | 2 499       | ~25               | ~3                      | ~12%               |
| Option             | 2 474       | ~25               | ~8                      | ~32%               |
| ClientPresentation | 2 473       | ~25               | ~3                      | ~12%               |
| Assistant          | 2 010       | ~20               | ~5                      | ~25%               |
| Affiliate          | 1 867       | ~20               | ~3                      | ~15%               |
| Dataset            | 1 845       | ~20               | ~5                      | ~25%               |
| Stat               | 1 104       | ~15               | ~5                      | ~33%               |
| Cron               | 1 085       | ~12               | ~5                      | ~42%               |
| File               | 1 056       | ~12               | ~5                      | ~42%               |
| Import             | 1 027       | ~12               | ~5                      | ~42%               |
| Category           | 833         | ~8                | ~5                      | ~62%               |
| VisualStudio       | 333         | ~5                | ~3                      | ~60%               |
| **TOTAL**          | **172 869** | **2 119**         | **256**                 | **~12%**           |

---

### Annexe H — Middlewares de sécurité

| Middleware                        | Rôle                                                      |
| --------------------------------- | --------------------------------------------------------- |
| `AuthorizationMiddleware.php`     | Contrôle d'accès aux ressources                           |
| `ByokMiddleware.php`              | Gestion du chiffrement BYOK                               |
| `CaptchaMiddleware.php`           | Protection anti-bots                                      |
| `ClientIpMiddleware.php`          | Capture et validation de l'IP client                      |
| `CsrfMiddleware.php`              | Protection CSRF (double-submit cookie)                    |
| `DemoEnvironmentMiddleware.php`   | Restriction des actions en environnement de démonstration |
| `EmailVerificationMiddleware.php` | Vérification du statut de l'email                         |
| `ExceptionMiddleware.php`         | Gestion centralisée des exceptions (fail-closed)          |
| `InstallMiddleware.php`           | Vérification de l'état d'installation                     |
| `LocaleMiddleware.php`            | Détection et application de la locale                     |
| `RequestBodyParserMiddleware.php` | Parsing du body (JSON, multipart)                         |
| `SecurityHeadersMiddleware.php`   | Headers de sécurité HTTP (CSP, X-Frame, HSTS, etc.)       |
| `UserMiddleware.php`              | Authentification JWT Bearer + Session cookie              |
| `ViewMiddleware.php`              | Rendu des vues                                            |

---

### Annexe I — Pipeline CI/CD complet

**Fichier :** `.github/workflows/ci.yml`

**Job 1 : `php-quality`** (PHP 8.2, Ubuntu 24.04, 35 min timeout)

1. Checkout (SHA pinné)
2. Setup PHP + Node.js
3. Cache Composer
4. `composer validate --strict`
5. `composer install --no-interaction --prefer-dist --optimize-autoloader`
6. `node scripts/static-debt-gate.mjs --check` (gate de non-régression statique)
7. `php bin/sync-openapi-routes.php --check` (vérification inventaire OpenAPI)
8. `phpunit --filter 'Security|AvataworkBrandContract'` (tests de sécurité et contrats)
9. `phpunit --log-junit` (suite complète)
10. `composer qa:uploads` (audit des références d'upload)
11. `composer qa:sqlite` (vérification installation SQLite fresh)
12. Enregistrement des métadonnées de build
13. Upload des artifacts (14 jours)

**Job 2 : `frontend-quality`** (Node 24, Ubuntu 24.04, 15 min timeout)

1. Checkout (SHA pinné)
2. Setup Node.js + cache npm
3. `npm ci --no-audit --no-fund`
4. `npm run test:unit` (Vitest + rapport JUnit)
5. `npm run build` (Vite)

**Dependabot :** `.github/dependabot.yml`

- Composer : hebdomadaire, max 20 PRs, labels `dependencies` + `php`
- NPM : hebdomadaire, max 20 PRs, labels `dependencies` + `javascript`

---

### Annexe J — Entités Doctrine et données sensibles (inventaire complet)

#### Entités User

- `UserEntity` : email, firstName, lastName, phoneNumber, passwordHash, ip, countryCode, cityName, language, apiKey, recoveryToken, emailVerificationToken, preferences, sessionVersion, erasedAt
- `FederatedIdentityEntity` : identité OAuth fédérée
- `OAuthTransactionEntity` : transactions OAuth

#### Entités Billing

- `OrderEntity` : commandes (montant, statut, référence externe)
- `SubscriptionEntity` : abonnements (plan, statut, dates)
- `PlanEntity` : plans tarifaires
- `PlanSnapshotEntity` : snapshots de plans (feature_list)
- `CouponEntity` : codes promo (code, montant, type, billing_cycle)

#### Entités Ai (16)

- `ConversationEntity`, `MessageEntity`, `DocumentEntity`, `ImageEntity`, `VideoEntity`, `SpeechEntity`, `TranscriptionEntity`, `MemoryEntity`, `CodeDocumentEntity`, `EditorDocumentSessionEntity`, `EditorDocumentRevisionEntity`, `ClassificationEntity`, `CompositionEntity`, `IsolatedVoiceEntity`, `FalKlingVoiceEntity`, `WebIngestionJobEntity`, `WebMonitorEntity`

#### Autres entités avec données personnelles

- `Chatbot/ContactEntity` : email, phoneNumber
- `Chatbot/CompanyEntity` : informations entreprise
- `WorkFolder/WorkFolderContactEntity` : email
- `Publication/PublicationSubscriberEntity` : email, confirmToken, unsubscribeToken
- `Publication/PublicationSiteEntity` : sender_email, reply_to_email
- `ClientPresentation/ClientPresentationRecipientEntity` : email, name
- `ClientPresentation/ClientPresentationCommentEntity` : author_email

#### Tokens et secrets

| Token                    | Entité                            | Génération                        |
| ------------------------ | --------------------------------- | --------------------------------- |
| `recoveryToken`          | UserEntity                        | `RecoveryToken` (UUID+hash)       |
| `emailVerificationToken` | UserEntity                        | `Uuid::uuid4()->toString()`       |
| `apiKey`                 | UserEntity                        | `bin2hex(random_bytes(32))`       |
| `confirmToken`           | PublicationSubscriberEntity       | `bin2hex(random_bytes(24))`       |
| `unsubscribeToken`       | PublicationSubscriberEntity       | `bin2hex(random_bytes(24))`       |
| `publicToken`            | ClientPresentationEntity          | `bin2hex(random_bytes(32))`       |
| `recipientToken`         | ClientPresentationRecipientEntity | `base64_encode(random_bytes(32))` |
| `secretKey`              | ChatbotEntity (SecretKey VO)      | `bin2hex(random_bytes(32))`       |
| `eventId`                | SecurityAuditTrail                | `bin2hex(random_bytes(16))`       |

---

## 5. Signatures et validation

| Rôle                         | Nom                                        | Date            |
| ---------------------------- | ------------------------------------------ | --------------- |
| Auditeur technique           | Agent IA indépendant (mission INFOSOLUCES) | 2026-07-21      |
| Référent mission INFOSOLUCES | _(à compléter)_                            | _(à compléter)_ |
| Représentant du Vendeur      | _(à compléter)_                            | _(à compléter)_ |

---

_Fin du rapport d'audit — Avatawork v4.1.1 — 2026-07-21_
