# Backlog et tutoriel - test réel en production

Ce document remplace le passage staging par un test pilote directement en
production. Il ne constitue pas une autorisation de déploiement : une
autorisation explicite reste nécessaire avant toute commande distante.

Le code du module Veille est déjà intégré sur `main`. Les lots C0 à C13 sont
terminés. Le présent backlog couvre uniquement la préparation production (C14)
et le pilote réel de 72 heures (C15).

## Contexte détaillé pour le développeur

### Pourquoi ce projet existe

Avatawork doit aider une équipe à suivre des sujets importants sans lui
demander de consulter manuellement des dizaines de pages. Une veille n'est pas
un simple scraper et ce n'est pas une conversation avec un chatbot : c'est un
processus récurrent qui collecte des sources publiques, détecte ce qui a
réellement changé, transforme ce changement en affirmation vérifiable et le
livre au bon utilisateur avec ses preuves.

Le produit doit donc répondre à quatre questions à chaque exécution :

1. Quelles sources ont été consultées ?
2. Qu'est-ce qui est nouveau ou substantiellement différent ?
3. Pourquoi le système pense-t-il que ce changement est important ?
4. Quelle preuve permet à l'utilisateur de vérifier l'information lui-même ?

Une affirmation sans preuve ne doit jamais devenir un signal persistant ni une
alerte. L'IA aide à classer, résumer et comparer ; elle ne remplace pas la
source originale.

### Utilisateurs et périmètre d'accès

La Veille est une application native Avatawork disponible sous `/app/veille` et
contextualisée dans chaque Work Folder. Le Work Folder reste l'unique domaine
d'autorisation : la Veille ne crée pas de permission parallèle.

| Action | Permission requise |
|---|---|
| Voir une veille, un run, un signal, une alerte ou un digest | `WORK_FOLDER_READ` |
| Créer, modifier, lancer, revoir ou acquitter | `WORK_FOLDER_EDIT` |
| Archiver | `WORK_FOLDER_EDIT` |
| Purger | `WORK_FOLDER_DELETE` |

Chaque requête chargée par identifiant doit donc retrouver la veille, vérifier
son `folder_id`, son `workspace_id` et la permission de l'utilisateur avant de
retourner une réponse. Pour un autre workspace, la réponse attendue est `404`
afin de ne pas révéler l'existence de la ressource.

### Ce qu'une veille peut surveiller

| Mode | Entrée utilisateur | Traitement |
|---|---|---|
| URL | une ou plusieurs URL publiques | collecte Firecrawl, comparaison avec la version précédente |
| Sujet | question, termes inclus/exclus, domaines prioritaires | découverte Serper puis collecte Firecrawl |
| Hybride | URL imposées + sujet | collecte des URL imposées puis découverte complémentaire sans doublon |

La V1 couvre uniquement le web public HTTP/HTTPS. Elle ne contourne pas une
connexion, un paywall, un CAPTCHA ou un contrôle robots. Les URL passent par la
garde SSRF avant toute redirection ou collecte : IP privées, ports interdits,
types de contenu, taille, délais et redirections sont contrôlés.

### Modèle métier à retenir

- `Watch` : définition, mode, fréquence, seuils, fuseau, état fonctionnel et
  politique de notification.
- `WatchSource` : URL ou requête surveillée, état et fiabilité.
- `WatchRun` : une exécution, sa progression, son coût, son erreur et son
  identifiant d'idempotence.
- `WatchDocument` : contenu normalisé, empreinte, version, métadonnées et clé
  opaque de preuve brute.
- `WatchSignal` : affirmation, gravité, confiance, nouveauté, corroboration,
  clé sémantique et références de preuve.
- `WatchAlert` : décision d'alerte, déduplication, acquittement et livraisons.
- `WatchDigest` : synthèse d'une fenêtre temporelle.
- `WatchFeedback` : utile, non pertinent ou faux positif.

Ne pas confondre l'état fonctionnel et la santé technique :

- fonctionnel : `active`, `paused`, `archived` ;
- santé : `healthy`, `degraded`, `error`.

Un échec Firecrawl, Serper, IA ou Temporal ne doit jamais mettre une veille
active en pause ou l'archiver. Le run peut être `partial` ou `failed`, la santé
peut devenir `degraded` ou `error`, puis l'ordonnanceur doit reprendre avec
backoff.

### Cycle technique d'une exécution

Le workflow Temporal versionné `Avatawork.Watch.ExecuteV1` suit toujours cette
chaîne :

```text
planification
  -> découverte
  -> collecte
  -> normalisation
  -> déduplication
  -> analyse IA
  -> corroboration
  -> persistance
  -> décision d'alerte
  -> livraison
```

Les appels réseau et les accès Doctrine sont des activités Temporal, jamais du
code exécuté dans une requête HTTP ou directement dans le workflow. Toute
activité externe doit être idempotente, temporisée, observable et retryable.
Une reprise, un crash ou un replay ne doit produire ni document, ni alerte, ni
email en double.

Temporal Cloud est la cible de production et RoadRunner exécute le worker PHP.
L'orchestrateur local et Flysystem local ne servent qu'au développement et aux
tests substitués. Les preuves de production vont dans S3 privé ; MySQL reste
la source de vérité des métadonnées et de l'audit.

### Règles de décision IA et notifications

Chaque signal doit référencer au moins une preuve consultable. Une alerte
immédiate exige simultanément :

- gravité `critical` ;
- confiance `>= 0.85` ;
- nouveauté `>= 0.70` ;
- deux sources indépendantes, ou une source primaire officielle.

Un critique non corroboré va en revue et ne déclenche pas d'email immédiat.
Les autres signaux exploitables vont dans le digest quotidien à 08:00 selon le
fuseau de l'utilisateur. La clé sémantique déduplique les alertes équivalentes
pendant sept jours ; une évolution substantielle crée une nouvelle alerte.

### API et surfaces à vérifier

Le développeur doit vérifier les familles de routes suivantes :

- création et gestion : `/api/work-folders/{folderId}/watches`,
  `/api/watches/{watchId}` ;
- exécution : `/api/watches/{watchId}/run`, `/api/watches/{watchId}/runs`,
  `/api/watch-runs/{runId}` ;
- analyse : `/api/watches/{watchId}/signals`,
  `/api/watch-signals/{signalId}/review` ;
- notifications : `/api/watches/{watchId}/alerts`,
  `/api/watch-alerts/{alertId}/acknowledge`,
  `/api/watch-alerts/{alertId}/feedback` ;
- synthèses : `/api/watches/{watchId}/digests`.

Toutes les routes doivent réutiliser l'accès Work Folder, respecter le feature
flag et appliquer pagination, validation et redaction d'erreur.

### Migration et compatibilité historique

Les anciens `WebMonitorEntity` sont repris dans `Watch`. Le propriétaire et le
Work Folder sont conservés. Un ancien moniteur `failed` devient
`active + error`, pas une veille désactivée. La façade WebMonitor reste
temporairement disponible et l'ancienne UI redirige vers Veille.

Les migrations sont additives (`44700` à `44740`). Un rollback applicatif ne
doit jamais supprimer les tables Watch ni exécuter une migration `down`.

### Rétention, observabilité et confidentialité

- preuves brutes : 90 jours ;
- métadonnées, signaux et audit : 24 mois ;
- traces : aucun contenu brut, secret, prompt complet, URL privée ou donnée
  personnelle ;
- OpenTelemetry et Langfuse : export privé, désactivable localement ;
- S3 : bucket privé, chiffrement serveur, IAM à portée minimale.

### Ce qui est déjà fait et ce qui reste

Déjà livré localement et sur `main` : domaine Watch, migrations, sécurité
Work Folder/SSRF, fournisseurs, workflow Temporal, pipeline IA, API, UI,
notifications, migration WebMonitor, quotas, diagnostics et campagne QA.

Reste avant le premier test réel : profil de release production, allowlist de
rollout limitée à un pilote, secrets et accès externes, migration sur la base
de production, worker Temporal, preflight et smoke tests. Le pilote 72 heures
et son rapport viennent seulement après ces smokes.

### Ordre de lecture recommandé

1. `SPECIFICATION.md` pour les règles fonctionnelles ;
2. `ADR-001-ARCHITECTURE.md` pour les choix techniques ;
3. `API.md` pour les contrats HTTP ;
4. `SECURITY.md` pour SSRF, tenants et secrets ;
5. la présente section pour le contexte de reprise ;
6. les tâches C14-PROD et C15-PROD ci-dessous pour l'exécution.

## Definition de fini

La livraison est considérée comme terminée lorsque :

- le commit immuable est déployé sur la même version PHP-FPM et worker ;
- les migrations `44700` à `44740` sont validées sans perte de données ;
- Temporal Cloud, S3, Firecrawl, Serper, IA et SMTP répondent ;
- les smokes URL, sujet, hybride, migration, droits, reprise et notification
  sont verts ;
- le pilote couvre au moins 20 veilles pendant 72 heures ;
- le p95 d'une alerte critique est inférieur à 300 secondes ;
- aucun doublon, secret exposé, accès croisé ou perte de preuve n'est constaté ;
- le rapport pilote, la sauvegarde et la preuve de rollback sont archivés.

## Porte 0 - autorisations et informations à réunir

Ne pas démarrer l'installation sans réunir ces éléments dans le gestionnaire
de secrets ou le ticket de release :

| Élément | Valeur attendue |
|---|---|
| Commit | SHA complet de la release `d85242fc` |
| Hôte | accès SSH et mécanisme de release PHP-FPM |
| Base | accès de migration et procédure de dump/restauration |
| Temporal Cloud | adresse, namespace, task queue, certificat mTLS, clé, CA, server name |
| S3 | bucket privé de production, région, IAM minimal, chiffrement |
| Fournisseurs | clé Serper et clé Firecrawl |
| IA | fournisseur/modèle actif dans `AiServiceFactory` |
| Email | SMTP, expéditeur, deux boîtes de test |
| Pilote | un Work Folder, deux comptes de workspaces différents, 20 veilles autorisées |
| Observabilité | endpoint OpenTelemetry et Langfuse privé, facultatifs mais recommandés |

Les secrets ne doivent jamais être placés dans Git, le journal Codex, une
capture d'écran ou une trace.

## C14-PROD - backlog de préparation production

| ID | Tâche | Sortie attendue | Bloquant |
|---|---|---|---|
| P14.1 | Créer le profil `prod` Temporal/RoadRunner et retirer les références staging | `config/temporal/rr.prod.yaml`, service worker et preflight cohérents | Oui |
| P14.2 | Ajouter un rollout limité au pilote | allowlist workspace/folder vérifiée par l'API, l'UI et l'ordonnanceur | Oui |
| P14.3 | Créer le fichier d'environnement de production | fichier 0600 injecté par le secret manager, jamais commité | Oui |
| P14.4 | Préparer backup et rollback | dump horodaté, checksum, release précédente conservée | Oui |
| P14.5 | Exécuter les migrations additives | schéma `44740`, compte WebMonitor inchangé | Oui |
| P14.6 | Installer le worker Temporal | service actif, heartbeat sain, task queue correcte | Oui |
| P14.7 | Configurer les fournisseurs et notifications | clés enregistrées chiffrées, email de test reçu | Oui |
| P14.8 | Exécuter le preflight et les smokes techniques | aucun garde de sécurité en échec | Oui |

### Point de développement obligatoire : le rollout pilote

Le code actuel utilise le flag canonique global
`option.features.tools.web_monitor.is_enabled`. L'activer en production rend
la surface Veille visible pour tous les espaces. Avant un test réel, ajouter une
politique d'allowlist, par exemple `WatchRolloutPolicy`, qui autorise seulement
les `workspace_id` ou `folder_id` du pilote. Cette politique doit être appelée
par `WatchFeatureGate`, `WatchView`, les routes API et `ScheduleWatches`.

Tests à ajouter pour cette tâche :

1. flag global désactivé : routes invisibles et réponse `404` ;
2. folder pilote autorisé : UI, API et planification accessibles ;
3. autre folder du même workspace : accès refusé ;
4. autre workspace : `404` sans fuite d'existence ;
5. worker et cron : aucune planification hors allowlist.

Sans cette tâche, le test est possible uniquement sur une instance de
production isolée ou avec une activation globale assumée.

## Tutoriel P14 - installation contrôlée

Les commandes suivantes sont exécutées sur l'hôte de production, depuis la
release immuable. Adapter les chemins à l'infrastructure réelle.

### 1. Installer l'environnement secret

Créer `/etc/avatawork/watch-worker.env` avec le gestionnaire de secrets et le
protéger :

```bash
install -o avatawork -g avatawork -m 0600 /secure-injected/watch-worker.env \
  /etc/avatawork/watch-worker.env
```

Valeurs minimales :

```dotenv
ENVIRONMENT=prod
DEBUG=false
CACHE=true
WATCH_DEPLOYMENT_COMMIT=<SHA-40>
WATCH_ORCHESTRATOR=temporal
WATCH_EVIDENCE_STORAGE=s3

TEMPORAL_ADDRESS=<namespace.account>.tmprl.cloud:7233
TEMPORAL_NAMESPACE=<namespace.account>
TEMPORAL_TASK_QUEUE=avatawork-watch-v1
TEMPORAL_ACTIVITY_WORKERS=4
TEMPORAL_CACHE_SIZE=10000
TEMPORAL_STATUS_ADDRESS=127.0.0.1:2114
TEMPORAL_TLS_CERT_PATH=/etc/avatawork/secrets/temporal-client.pem
TEMPORAL_TLS_KEY_PATH=/etc/avatawork/secrets/temporal-client.key
TEMPORAL_TLS_CA_PATH=/etc/avatawork/secrets/temporal-ca.pem
TEMPORAL_TLS_SERVER_NAME=<namespace.account>.tmprl.cloud

WATCH_S3_BUCKET=avatawork-watch-prod
WATCH_S3_REGION=<region>
WATCH_S3_PREFIX=watch-evidence/prod
WATCH_S3_ENDPOINT=
WATCH_S3_USE_PATH_STYLE_ENDPOINT=false
WATCH_S3_ALLOW_INSECURE_ENDPOINT=false
WATCH_S3_USE_IAM_ROLE=true
WATCH_S3_SSE=aws:kms
WATCH_S3_KMS_KEY_ID=<kms-key-id>
```

Le rôle IAM doit limiter l'accès au bucket et au préfixe Veille. Le bucket doit
être privé, versionné et chiffré. Les preuves brutes suivent 90 jours de
rétention ; les métadonnées restent 24 mois en base.

### 2. Construire la release

```bash
git rev-parse HEAD
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
npm ci
npm run build
php bin/console app:cache:warm --clear
composer check-platform-reqs
```

Le SHA affiché par `git rev-parse HEAD` doit être celui de
`WATCH_DEPLOYMENT_COMMIT`.

### 3. Sauvegarder puis migrer

```bash
mysqldump --defaults-extra-file=/etc/avatawork/mysql-backup.cnf \
  --single-transaction --routines --triggers --events avatawork \
  | gzip > /srv/backups/avatawork-before-watch-$(date -u +%Y%m%d%H%M).sql.gz
sha256sum /srv/backups/avatawork-before-watch-*.sql.gz

php bin/console migrations:status
php bin/console migrations:migrate --no-interaction
php bin/console migrations:status
```

Vérifier la présence de `44740` et comparer les totaux `web_monitor` avant et
après. Ne jamais exécuter une migration `down` pour effectuer un rollback
applicatif.

### 4. Préparer les fournisseurs

Dans la configuration chiffrée Avatawork, renseigner :

- `option.serper.api_key` pour la découverte thématique ;
- `option.web_research.firecrawl.api_key` pour la collecte ;
- le modèle IA et sa clé via la configuration existante `AiServiceFactory` ;
- `option.smtp` avec une boîte d'envoi et deux destinataires de test.

Effectuer un test de connexion pour chaque fournisseur. Une clé absente doit
faire échouer le preflight, pas être écrite dans les logs.

### 5. Démarrer et vérifier le worker

```bash
systemctl daemon-reload
systemctl enable --now avatawork-watch-worker
systemctl is-active avatawork-watch-worker
php ops/production/watch-healthcheck.php --timeout=30
php ops/production/verify-watch-evidence.php --execute
php bin/console app:watch:schedule
```

La sonde S3 écrit, relit puis supprime un objet de test sans contenu métier.

### 6. Activer uniquement le pilote

1. Laisser le flag global désactivé pendant les vérifications techniques.
2. Activer l'allowlist du Work Folder pilote.
3. Vérifier que `/app/veille` est accessible uniquement pour le compte pilote et
   renvoie `404` pour un autre workspace.
4. Noter l'heure UTC `PILOT_STARTED_AT` et les identifiants anonymisés.

## C14-PROD - matrice de smoke test

| Test | Action | Résultat attendu |
|---|---|---|
| URL | créer puis lancer une veille URL | run Temporal hors requête HTTP |
| Sujet | lancer une veille thématique | Serper découvre, Firecrawl collecte |
| Hybride | imposer URL + sujet | aucune source en double |
| Version | modifier une URL connue | nouveau document, ancienne preuve conservée |
| Critique | source officielle autorisée | alerte interne + email, une fois par canal |
| Revue | signal critique non corroboré | file de revue, aucun email immédiat |
| Droits | ouvrir depuis un autre workspace | `404`, aucune fuite d'existence |
| Reprise | arrêter puis relancer le worker | reprise idempotente, aucun doublon |
| Migration | vérifier moniteur actif et `failed` | `active + healthy` et `active + error` |
| Rétention | lancer la purge contrôlée | preuves expirées supprimées, audit conservé |

Tout échec critique (isolation, SSRF, secret, perte, double livraison) arrête
le test et désactive immédiatement l'allowlist.

## C15-PROD - pilote de 72 heures

### Échantillon

Créer au moins 20 veilles autorisées : 3 URL stables, 3 URL évolutives, 3
publications fréquentes, 4 sujets Serper, 4 hybrides, 2 erreurs contrôlées et
1 scénario critique sur source primaire officielle.

### Points de contrôle

| Moment | Contrôle |
|---|---|
| H+1 | worker, runs, erreurs, coûts, emails, S3 |
| H+24 | runs partiels, revue, doublons, digest et quotas |
| H+48 | p95, consommation, santé Temporal, alertes échouées |
| H+72 | rapport final et décision de clôture |

Générer le rapport avec la version production du collecteur :

```bash
php ops/production/watch-pilot-report.php \
  --started-at=<PILOT_STARTED_AT> \
  --expected-watches=20 \
  --output=/var/lib/avatawork/reports/watch-pilot.json \
  --final
```

La clôture exige 72 heures, 20 veilles exécutées, p95 critique inférieur à
300 secondes, zéro doublon, zéro alerte immédiate sans preuve et un worker
sain.

## Rollback production

Déclencher le rollback si le preflight échoue, si le worker est instable, si une
migration modifie les totaux historiques, si une fuite inter-workspace est
observée ou si le p95 dépasse durablement cinq minutes.

```bash
# Désactiver l'allowlist/flag via la configuration de release.
systemctl stop avatawork-watch-worker
# Rebasculer PHP-FPM et les assets sur la release précédente.
systemctl start avatawork-watch-worker
php ops/production/watch-healthcheck.php --timeout=30
```

Conserver les tables Watch et les objets S3. Une restauration de base ou de
bucket n'est autorisée qu'après arrêt de toutes les écritures et validation
humaine d'un snapshot cohérent.

## Dossier de clôture

Archiver : commit, checksum du backup, sorties preflight, matrice de smoke,
rapport JSON C15, coûts Firecrawl/Serper/IA, anomalies, versions de prompts,
preuve de rollback et état final de l'allowlist. Ne jamais archiver de contenu
brut, URL privée, secret ou donnée personnelle.
