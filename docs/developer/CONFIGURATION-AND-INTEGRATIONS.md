# Configuration, clés API et intégrations

## 1. Les trois niveaux de configuration

Avatawork possède trois sources à ne pas confondre :

1. **Variables d'environnement** : nécessaires avant l'accès à la base ou liées à l'infrastructure. Elles sont lues pendant le bootstrap.
2. **Options persistées** : réglages fonctionnels et credentials saisis dans l'administration, stockés en base et chiffrés lorsqu'ils sont sensibles.
3. **Clés BYOK d'espace** : credentials de fournisseurs appartenant à un workspace, chiffrés par enveloppe et utilisés selon la politique du fournisseur.

```mermaid
flowchart LR
    Secrets["Secret manager / .env local"] --> Bootstrap["Bootstrap : DB, JWT, keyrings, proxy"]
    DB[("Options en base")] --> Codec["OptionStorageCodec"]
    Codec --> App["Intégrations système"]
    Workspace[("Clés BYOK workspace")] --> Envelope["Chiffrement par enveloppe"]
    Envelope --> App
```

Une clé `X-Api-Key` créée par un utilisateur authentifie un client auprès d'Avatawork. Elle n'est ni une clé OpenAI, ni une clé BYOK, ni le `JWT_TOKEN` interne.

## 2. Variables d'environnement

`.env.example` est la liste de référence : chaque variable y est décrite et marquée `[REQUIRED]` ou `[optional]`. Un test de contrat (`tests/Unit/Shared/EnvironmentVariableContractTest.php`) fait échouer la CI si le code lit une variable qui n'y figure pas. `.env` est local et ne doit jamais être commité.

### 2.1 Runtime

| Variable | Rôle | Production |
| --- | --- | --- |
| `ENVIRONMENT` | `prod`, `dev`, `install` ou `demo`. | `prod` |
| `DEBUG` | Diagnostic détaillé. | Obligatoirement `false` |
| `CACHE` | Active le cache applicatif. | Obligatoirement `true` |
| `LOG_MAX_FILES` | Rétention des journaux ordinaires. | À définir selon politique |
| `LOG_ERROR_MAX_FILES` | Rétention des journaux d'erreur. | À définir selon politique |
| `PUBLIC_DIR` | `public` ou miroir `public_html`. | `public` sauf packaging explicite |
| `COMPOSER_HOME` | Répertoire Composer runtime. | Écrire hors document root |

### 2.2 Base de données

| Variable | MySQL | SQLite |
| --- | --- | --- |
| `DB_DRIVER` | `mysql` | `sqlite` |
| `DB_HOST`, `DB_PORT` | Hôte et port | — |
| `DB_NAME` | Base | — |
| `DB_USER`, `DB_PASSWORD` | Compte dédié | — |
| `DB_CHARSET` | `utf8mb4` | — |
| `DB_UNIX_SOCKET` | Alternative à host/port | — |
| `SQLITE_PATH` | — | Chemin absolu hors document root |
| `PRODUCTION_SQLITE_EXCEPTION` | — | Exception datée et approuvée, seule façon d'utiliser SQLite avec `ENVIRONMENT=prod` |

Le compte de production doit avoir les droits nécessaires aux migrations sur sa base, sans privilège global serveur.

En production, l'application refuse de démarrer si `DB_DRIVER` n'est pas `mysql`. Le détail de la connexion, la liste minimale de privilèges et la procédure de migration SQLite vers MySQL sont dans [docs/infrastructure/DATABASE.md](../infrastructure/DATABASE.md).

### 2.3 Authentification et cookies

| Variable | Rôle |
| --- | --- |
| `JWT_TOKEN` | Secret HS256 interne, aléatoire, au moins 32 caractères. |
| `COOKIE_DOMAIN` | Étend éventuellement les cookies à un domaine ; vide est plus restrictif. |
| `COOKIE_PREFIX` | Évite les collisions entre installations. |

Une modification de `JWT_TOKEN` invalide les tokens existants. Planifier la rotation comme une coupure de sessions, sauf mécanisme de double validation ajouté ultérieurement.

### 2.4 Stockage des fichiers

| Variable | Rôle |
| --- | --- |
| `STORAGE_DRIVER` | `local` (défaut) ou `s3`. |
| `S3_BUCKET`, `S3_REGION`, `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY` | Obligatoires avec `s3`. |
| `S3_ENDPOINT`, `S3_PUBLIC_ENDPOINT`, `S3_USE_PATH_STYLE_ENDPOINT` | Fournisseur compatible S3 autre qu'Amazon. |
| `S3_SERVER_SIDE_ENCRYPTION` | Chiffrement au repos demandé pour chaque objet. |
| `S3_SIGNED_URL_TTL` | Durée de validité d'une URL signée, en secondes. |
| `S3_INSECURE_ENDPOINT_ALLOWED` | Accepte `http` en production ; recette locale seulement. |

Détail, contrôle d'accès et migration : [docs/infrastructure/STORAGE.md](../infrastructure/STORAGE.md).

### 2.5 Reverse proxy et assets

| Variable | Rôle |
| --- | --- |
| `TRUSTED_PROXY_IPS` | Liste exacte d'IP/CIDR autorisées à fournir les en-têtes de forwarding. |
| `HMR` | Active la résolution d'assets de développement. |
| `ASSETS_SERVER` | Serveur Vite/HMR principal. |
| `THEME_ASSETS_SERVER` | Assets d'un thème développé séparément. |
| `GOOGLE_TTS_SAMPLE_BASE_URL` | Base optionnelle des échantillons de voix Google. |

Ne pas activer un serveur d'assets distant en production sans CSP, intégrité, disponibilité et contrôle de domaine adaptés.

### 2.6 Gardes de sécurité

Ces capacités sont désactivées par défaut :

| Variable | Surface protégée |
| --- | --- |
| `SECURITY_PROVIDER_REMOTE_ASSETS_ENABLED` | Téléchargement/usage d'assets distants de providers. |
| `SECURITY_PROVIDER_WEBHOOKS_ENABLED` | Webhooks distants IA. |
| `SECURITY_PROVIDER_METADATA_WRITES_ENABLED` | Écritures de métadonnées venant de providers. |
| `SECURITY_OFFLINE_PAYMENTS_ENABLED` | Paiements manuels/hors ligne. |
| `SECURITY_LUMA_TEMP_INPUT_SWEEPER_ENABLED` | Suppression planifiée des entrées temporaires Luma. |
| `SECURITY_LUMA_TEMP_INPUT_SWEEPER_MAX_STALENESS` | Âge maximal acceptable du heartbeat de sweep. |

L'activation d'assets distants Luma exige un sweep récent et réussi. Activer un garde ne remplace pas la validation de signature, MIME, URL et autorisation propre à la fonctionnalité.

### 2.7 Audit HMAC

| Variable | Rôle |
| --- | --- |
| `AUDIT_LOG_HMAC_KEYS` | JSON `version -> base64` ; chaque clé décodée fait au moins 32 octets. |
| `AUDIT_LOG_HMAC_CURRENT_VERSION` | Version positive utilisée pour les nouvelles entrées. |

Exemple fictif :

```dotenv
AUDIT_LOG_HMAC_KEYS='{"1":"<base64-aleatoire>"}'
AUDIT_LOG_HMAC_CURRENT_VERSION=1
```

Conserver les versions retirées aussi longtemps qu'une entrée historique ou une sauvegarde peut en dépendre.

### 2.8 Chiffrement BYOK et secrets

| Variable | Rôle |
| --- | --- |
| `BYOK_KEK_PROVIDER_CLASS` | Implémentation du fournisseur de clé de chiffrement. |
| `BYOK_KEK_KEYRING` | JSON `version -> base64 strict de 32 octets`. |
| `BYOK_KEK_CURRENT_VERSION` | Version KEK courante. |
| `BYOK_LEGACY_READ_ENABLED` | Lecture temporaire des anciennes clés BYOK en clair pendant migration. |
| `MODEL_REGISTRY_LEGACY_READ_ENABLED` | Fenêtre temporaire de migration du registre. |
| `OPTION_SECRET_LEGACY_READ_ENABLED` | Fenêtre temporaire de migration des options secrètes. |

Le provider livré, basé sur l'environnement, convient au local/staging. En production, l'interface `KeyEncryptionKeyProviderInterface` permet de brancher un KMS/Vault. Quelle que soit l'implémentation, `ext-sodium` reste nécessaire au chiffrement de données.

Les trois flags `LEGACY_READ` doivent revenir à `false` immédiatement après migration et vérification de l'absence de plaintext.

### 2.9 Effacement de données personnelles

| Variable | Rôle |
| --- | --- |
| `PRIVACY_ERASURE_ENABLED` | Autorise l'étape irréversible. |
| `PRIVACY_RETENTION_POLICY_VERSION` | Identifiant immuable de politique approuvée. |
| `PRIVACY_EXTERNAL_ERASURE_ATTESTATION_FILE` | Preuve externe signée. |
| `PRIVACY_EXTERNAL_ERASURE_ATTESTATION_SHA256` | Intégrité de la preuve. |

Laisser l'effacement désactivé tant que sauvegardes, logs et sous-traitants ne sont pas couverts par la procédure.

## 3. Intégrations IA

Le tableau complet des fournisseurs, vérifié contre le code, avec leur criticité et leur repli, est dans [EXTERNAL-SUPPLIERS.md](EXTERNAL-SUPPLIERS.md).

Les noms de champs ci-dessous décrivent les credentials attendus par l'intégration. Ils sont saisis via l'administration/options ou comme BYOK lorsque cette possibilité existe. L'écran peut présenter une variante de libellé ; rechercher le bootstrap du provider concerné pour le namespace exact.

| Fournisseur | Credentials / paramètres | Notes |
| --- | --- | --- |
| OpenAI | clé secrète API ; secret webhook ; option BYOK workspace | Texte, multimodal, génération et callbacks selon modèles activés. |
| Anthropic | clé API ; option BYOK | Modèles Claude et capacités déclarées dans le registre. |
| xAI | clé API ; secret webhook | Vérifier signature et garde globale avant webhooks. |
| Cohere | clé API | Texte/embeddings selon registre. |
| AI/ML API | clé API | Endpoint agrégateur. |
| OpenRouter | clé API/headers personnalisés | Configuré via registre/endpoints compatibles. |
| Custom/OpenAI-compatible | URL de base, headers/secrets, modèles | URL soumise à politique ; ne pas accepter une URL interne arbitraire. |
| Ollama | URL du serveur | Souvent sans clé ; réseau local à protéger. |
| FalAI | clé API | Image/vidéo/voix et modèles déclarés. |
| Luma | clé API | Les entrées distantes temporaires exigent sweeper et heartbeat. |
| Stability AI | clé API | Génération d'image. |
| Clipdrop | clé API | Traitement/génération d'image. |
| ElevenLabs | clé API/secret API | Voix et synthèse. |
| Speechify | clé API | Synthèse vocale. |
| Google Cloud TTS | JSON de compte de service | Stocker le JSON comme secret, appliquer IAM minimal. |
| Azure Speech | clé API et région | Région requise pour construire l'endpoint. |

### Registre de modèles

`config/registry/base.json` décrit les fournisseurs, modèles et capacités. Des imports et un schéma complètent cette base. Le fichier consolidé `registry.json` est généré et ignoré.

Une nouvelle configuration de modèle doit rester cohérente sur quatre axes :

1. provider réellement enregistré par `AiServiceFactory` ;
2. capacité déclarée (chat, image, vidéo, voix, embedding, etc.) ;
3. secret/endpoint disponible ;
4. routage UI et tests QA.

Les headers et secrets du registre peuvent être chiffrés. Ne pas commiter une clé dans le JSON de base.

## 4. Recherche, ingestion et services de données

| Service | Credential | Usage |
| --- | --- | --- |
| Serper | clé API | Recherche web. |
| SearchAPI | clé API | Recherche web alternative. |
| Firecrawl | clé API | Crawl/extraction/ingestion. |
| YouTube / Google API | clé ou compte Google selon configuration | Métadonnées et ingestion YouTube. |
| Currency API | clé API | Conversion ou données de devise. |

Les URLs fournies par l'utilisateur passent par une garde SSRF. Un connecteur personnalisé doit conserver la résolution DNS, le blocage des réseaux privés/réservés, les ports autorisés et la revalidation des redirections.

## 5. Identité et OAuth

| Fournisseur | Credentials | Routes |
| --- | --- | --- |
| Google | `client_id`, `client_secret` | départ `/oauth/start/google`, callback `/auth/google` |
| GitHub | `client_id`, `client_secret` | départ `/oauth/start/github`, callback `/auth/github` |
| LinkedIn | `client_id`, `client_secret` | départ `/oauth/start/linkedin`, callback `/auth/linkedin` |
| Facebook | UI/configuration historique possible | bootstrap volontairement fail-closed dans cette version |

Facebook n'est pas considéré opérationnel : le fournisseur ne satisfait pas le contrat attendu de vérification d'e-mail. Ne pas le réactiver seulement en ajoutant des clés.

Dans la console de chaque fournisseur :

- utiliser l'URL HTTPS exacte de production ;
- déclarer le callback sous le même host configuré ;
- limiter les scopes ;
- séparer applications local/staging/production ;
- surveiller expiration et rotation du secret.

Les transactions OAuth sont temporaires, à usage unique et liées à l'état du flux. Une redirection finale doit rester sur un host autorisé.

## 6. Paiements

### Stripe

Credentials :

- clé publiable test et live ;
- clé secrète test et live ;
- secret de signature du webhook pour chaque environnement.

Webhook : `/webhooks/stripe`. Configurer uniquement les événements effectivement traités, vérifier la signature sur le corps brut et conserver l'idempotence métier.

### PayPal

Credentials :

- client ID et secret sandbox ;
- client ID et secret live ;
- webhook ID pour chaque environnement.

Webhook : `/webhooks/paypal`. Le webhook ID participe à la vérification, il ne remplace pas le secret client.

### Paystack

Les credentials du plugin sont configurés dans ses options. Vérifier la version réellement installée sous `extra/extensions/`, les callbacks et la devise avant activation.

### Paiement hors ligne

Les coordonnées bancaires ne sont pas nécessairement des clés API mais restent sensibles. Cette surface exige `SECURITY_OFFLINE_PAYMENTS_ENABLED=true` et une procédure de validation financière. Ne jamais inclure ces coordonnées dans des logs ou réponses publiques non destinées au client.

## 7. Mail, notifications et anti-abus

### SMTP

Configurer via les options prévues :

- host et port ;
- mode TLS/STARTTLS ;
- utilisateur et mot de passe ;
- expéditeur, adresse de réponse et nom ;
- éventuel transport local en développement.

Tester délivrabilité, SPF, DKIM et DMARC au niveau du domaine. Un succès SMTP ne garantit pas la livraison.

### reCAPTCHA

Deux valeurs distinctes : clé de site publique et clé secrète serveur. Vérifier le token côté serveur, le host attendu et la fenêtre temporelle. L'absence de configuration ne doit pas donner une fausse impression de protection ; les rate limits restent nécessaires.

### OneSignal et analytics

OneSignal utilise au minimum un identifiant d'application, éventuellement des credentials supplémentaires selon la surface. Les outils analytics/tag manager/intercom utilisent des identifiants publics ou tokens selon leur SDK. Les classifier selon leur vraie capacité : une clé dite « publique » peut quand même autoriser une injection ou une facturation si mal restreinte.

## 8. Webhooks IA

Routes observées :

- `/webhooks/openai` ;
- routes provider correspondantes pour FalAI/xAI et autres intégrations enregistrées ;
- `/webhooks/stripe` ;
- `/webhooks/paypal`.

Les webhooks de providers IA sont bloqués globalement tant que `SECURITY_PROVIDER_WEBHOOKS_ENABLED` reste faux. Pour activer :

1. installer un secret distinct par environnement ;
2. vérifier signature et timestamp sur le corps brut ;
3. refuser les événements inconnus ;
4. retrouver le job et son tenant sans faire confiance à une métadonnée non authentifiée ;
5. rendre le traitement idempotent ;
6. journaliser un identifiant technique, jamais le secret ou le payload complet sensible ;
7. tester replay, signature absente, signature invalide et job appartenant à un autre espace.

## 9. API Avatawork

L'API utilise un schéma `apiKey` OpenAPI dans l'en-tête :

```http
X-Api-Key: <cle-utilisateur-avatawork>
X-Workspace-Id: <uuid-optionnel-et-autorise>
```

Les contrats se trouvent dans `docs/openapi.json` et `docs/admin-openapi.json`. Les surfaces API et admin peuvent être soumises à des options/gardes d'activation. Une clé utilisateur ne donne pas automatiquement des privilèges d'administration.

Recommandations client :

- stocker la clé dans un secret manager ;
- ne jamais l'inclure dans une URL ;
- utiliser TLS ;
- sélectionner explicitement le workspace dans les automatisations multi-tenant ;
- faire tourner la clé en cas de fuite ;
- traiter 401 et 403 différemment.

## 10. Rotation des secrets

### Secret simple de provider

1. Créer une seconde clé chez le fournisseur.
2. Installer la nouvelle valeur via le codec d'options.
3. Vérifier une opération réelle.
4. Révoquer l'ancienne.
5. Vérifier logs et jobs en attente.

### Trousseau versionné

1. Ajouter une nouvelle version sans supprimer l'ancienne.
2. Définir la nouvelle version courante.
3. Redémarrer et tester chiffrement/déchiffrement.
4. Ré-envelopper ou migrer les données avec la commande dédiée.
5. Tester une restauration de sauvegarde.
6. Retirer une ancienne version seulement lorsque plus aucune donnée ni sauvegarde retenue n'en dépend.

### Webhook

Lorsque le fournisseur permet deux secrets, accepter temporairement les deux. Sinon planifier une fenêtre courte et coordonner modification fournisseur/application. Rejouer uniquement les événements dont l'idempotence est garantie.

## 11. Inventaire à maintenir hors Git

L'exploitation doit posséder un registre secret indiquant :

- propriétaire de chaque intégration ;
- environnement et projet fournisseur ;
- identifiant de secret dans le coffre, jamais sa valeur ;
- scopes et restrictions IP/host ;
- date de création/expiration/dernière rotation ;
- plafond de facturation et alertes ;
- webhook/callback associé ;
- procédure de révocation et impact.

Ce registre ne doit pas être remplacé par des commentaires dans `.env` ou des captures d'écran.
