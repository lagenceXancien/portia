# Architecture de sécurité

## 1. Portée et modèle de confiance

Ce document décrit les contrôles présents dans le dépôt Avatawork 4.1.1. Il ne constitue ni un audit de pénétration, ni une certification, ni une garantie indépendante de la configuration d'hébergement.

Actifs principaux :

- comptes, sessions et rôles ;
- données et crédits des workspaces ;
- clés de fournisseurs IA, paiement, OAuth et mail ;
- documents, mémoires, conversations et fichiers ;
- données financières et événements de paiement ;
- registre de modèles et options administratives ;
- journaux d'audit et preuves de confidentialité.

Frontières hostiles ou semi-fiables :

- navigateur et clients API ;
- uploads et URLs fournis par l'utilisateur ;
- sorties, assets et webhooks de fournisseurs ;
- reverse proxy et en-têtes de forwarding ;
- plugins et thèmes installés ;
- callbacks OAuth/paiement ;
- sauvegardes, logs et systèmes externes.

```mermaid
flowchart TD
    Internet["Internet"] --> Edge["TLS / WAF / reverse proxy"]
    Edge --> App["Avatawork"]
    App --> DB[("Base tenant-scoped")]
    App --> Private["Stockage privé"]
    App --> Providers["Fournisseurs externes"]
    SecretStore["Secret manager / KMS"] --> App
    Scheduler["Planificateur de confiance"] --> Cron["cron.php"]
    Cron --> App
```

Le déploiement doit traiter le reverse proxy, le secret manager, le planificateur et les extensions comme des composants privilégiés.

## 2. Démarrage fail-closed

En `ENVIRONMENT=prod`, le bootstrap refuse une configuration dangereuse ou incomplète. Les invariants observés incluent :

- `DEBUG=false` ;
- `CACHE=true` ;
- `JWT_TOKEN` aléatoire d'au moins 32 caractères ;
- trousseau HMAC d'audit valide et version courante positive ;
- provider KEK BYOK disponible ;
- trousseau BYOK JSON valide, clés base64 strict de 32 octets et version courante ;
- extension `sodium` chargée.

Plusieurs surfaces à risque restent derrière des feature gates à valeur par défaut `false` : webhooks fournisseur, assets distants, écritures de métadonnées fournisseur, paiements hors ligne et sweeper Luma. Ce modèle de confinement limite l'exposition d'une installation fraîche.

Ne pas supprimer un garde pour « faire démarrer » la production. Corriger la configuration, installer le contrôle opérationnel requis et exécuter les tests négatifs associés.

## 3. Authentification navigateur

### 3.1 Jeton de session

`UserJwt` émet un JWT signé en HS256 avec des claims incluant :

- `sub` : identifiant utilisateur ;
- `iat` : date d'émission ;
- `jti` : identifiant unique ;
- `sv` : version de session ;
- `exp` : expiration.

La durée observée est courte par défaut, environ deux heures, ou prolongée à environ sept jours selon le mode de connexion. La version de session permet d'invalider les jetons existants lors d'un événement de sécurité, d'une récupération ou d'une déconnexion globale.

Le JWT peut être reçu dans le cookie d'authentification ou comme Bearer selon la surface. Le secret HS256 est un secret serveur global ; sa rotation invalide les sessions signées avec l'ancienne valeur.

### 3.2 Cookies

Le cookie d'authentification est :

- `HttpOnly` ;
- `Secure` lorsque le site/environnement est sécurisé ;
- `SameSite=Lax` ;
- limité par domaine/path selon configuration.

Le cookie CSRF est volontairement lisible par JavaScript dans le modèle double-submit. Élargir `COOKIE_DOMAIN` à tous les sous-domaines augmente la zone de confiance : un sous-domaine compromis peut alors affecter la sécurité des cookies.

### 3.3 Mot de passe

Les mots de passe utilisateur et de présentation sont hashés avec `password_hash(..., PASSWORD_DEFAULT)` et vérifiés avec `password_verify`. Le dépôt ne fixe donc pas un algorithme permanent : PHP choisit l'algorithme par défaut supporté. Prévoir `password_needs_rehash` dans une future stratégie d'évolution si les paramètres sont durcis.

Les chemins d'authentification utilisent un hash factice pour limiter les différences de timing lorsque l'utilisateur est inconnu.

### 3.4 Récupération et sessions

La récupération de compte est soumise à des échanges liés, fenêtres temporelles et rate limits. Un changement de sécurité met à jour la version de session afin de révoquer les anciens jetons. Les réponses publiques ne doivent pas révéler si une adresse existe.

## 4. Protection CSRF et origine

Pour une requête unsafe authentifiée par cookie, la protection combine :

- cookie CSRF double-submit ;
- hash/liaison dans le JWT ;
- en-tête `X-CSRF-Token` ;
- contrôle de `Origin` et/ou `Sec-Fetch-Site` ;
- `SameSite=Lax`.

Une requête API authentifiée exclusivement par `X-Api-Key` n'utilise pas le même modèle, mais doit toujours être protégée par TLS, autorisation et rate limiting.

Lors de l'ajout d'un POST/PATCH/PUT/DELETE, ne pas contourner le middleware CSRF parce que l'appel est « seulement AJAX ». Documenter explicitement toute route publique qui n'utilise pas de cookie et appliquer une preuve alternative : signature webhook, secret de partage ou token à usage limité.

## 5. Authentification API

Les clients programmatiques utilisent :

```http
X-Api-Key: <cle-avatawork>
X-Workspace-Id: <workspace-optionnel>
```

La clé identifie l'utilisateur. `X-Workspace-Id` sélectionne un workspace parmi ceux auxquels cet utilisateur appartient ; il ne confère pas l'appartenance. Les surfaces API et admin possèdent des contrôles d'activation et d'autorisation distincts.

Mesures opérateur :

- journaliser un identifiant ou un hash de clé, pas la clé brute ;
- permettre rotation et révocation ;
- ne jamais transmettre la clé en query string ;
- limiter l'API admin à des rôles et réseaux appropriés ;
- appliquer les mêmes AccessControls aux objets que dans l'interface web.

## 6. Autorisation et isolation multi-tenant

La couche Presentation vérifie compte actif et rôles. Les routes d'administration exigent le rôle `ADMIN`. Des AccessControls métier couvrent notamment workspaces, dossiers de travail, éléments de bibliothèque, assistants, presets, voix, progression et présentations.

Exemple WorkFolder : la lecture et l'édition reposent sur l'appartenance ; la suppression est restreinte au propriétaire ou à un administrateur selon le contrôle du module.

Règle fondamentale : **un UUID n'est pas une autorisation**. Toute requête sur une ressource doit lier :

1. identité authentifiée ;
2. workspace courant autorisé ;
3. ressource appartenant à ce workspace/utilisateur ;
4. action autorisée par rôle ou ownership.

Cette règle s'applique aussi aux recherches, exports, embeddings, commentaires publics, fichiers et jobs de fournisseurs.

Les fichiers sources d'une génération se désignent par leur id de Bibliothèque (`source_image_id`, `source_video_id`, `source_audio_id`, avec leur `*_target`). Les clés qui en dérivent (`source_*_object_key`, `source_*_url`, `source_*_filename`, `source_*_content_type`) sont réservées au serveur : seul `resolveSource*` les écrit, après le contrôle de l'id. `SourceParamPolicy` les écarte sans erreur quand elles viennent d'un client (`ImagesApi`, `VideoApi`), d'un préréglage, d'un brief du Studio ou de l'Agent.

### Tests d'autorisation minimaux

Pour toute nouvelle ressource tenant-scoped, tester :

- propriétaire autorisé ;
- autre membre selon son rôle ;
- utilisateur d'un autre workspace refusé ;
- identifiant inexistant ;
- workspace header falsifié ;
- admin selon le contrat réel, sans supposer un bypass universel ;
- accès après suppression/révocation.

## 7. Chiffrement des secrets

### 7.1 Chiffrement par enveloppe BYOK

Les clés fournisseurs de workspace utilisent un chiffrement par enveloppe :

1. une clé de données aléatoire chiffre le secret ;
2. la KEK versionnée enveloppe cette clé de données ;
3. l'enveloppe conserve la version nécessaire au déchiffrement ;
4. l'AAD lie le ciphertext à son contexte/version ;
5. les buffers sensibles sont effacés lorsque possible.

La primitive observée repose sur XChaCha20-Poly1305 via libsodium, fournissant confidentialité et authentification.

La KEK livrée peut venir de l'environnement ; l'interface permet un provider KMS/Vault de production. Les anciennes versions doivent rester disponibles jusqu'à ré-enveloppement complet et expiration des sauvegardes concernées.

### 7.2 Options et registre

`OptionSecretCipher`/`OptionStorageCodec` chiffrent les valeurs reconnues comme clés, secrets, mots de passe, tokens ou clés privées. L'interface masque ces valeurs et emploie une sentinelle pour « inchangé ».

Les secrets/headers du registre de modèles bénéficient d'un chemin comparable. Les flags de lecture legacy existent seulement pour une migration bornée du plaintext ; ils ne sont pas un mode de compatibilité durable.

### 7.3 Non-objectifs

Le chiffrement applicatif de secrets ne chiffre pas automatiquement :

- toutes les colonnes métier de la base ;
- les sauvegardes ;
- les journaux ;
- les fichiers privés ;
- le trafic réseau.

Il doit être complété par TLS, chiffrement disque/backup, IAM et politiques de logs.

## 8. Chaîne d'audit

Le journal d'audit de sécurité est protégé par une chaîne HMAC versionnée. Chaque nouvelle entrée dépend de la chaîne et de la version de clé active, rendant une modification ou suppression historique détectable lors de la vérification.

Propriétés opérationnelles :

- trousseau distinct du JWT et de BYOK ;
- versions retirées conservées pour la vérification historique ;
- démarrage production bloqué si le trousseau actif est invalide ;
- commande de vérification disponible dans la console ;
- rotation coordonnée avec sauvegardes et rétention.

Une chaîne HMAC rend l'altération détectable, mais n'empêche pas un attaquant ayant compromis simultanément application, base et clés de réécrire un historique. Exporter périodiquement un ancrage vers un système immuable indépendant améliore ce modèle.

## 9. Rate limiting et anti-abus

Le rate limiter est persistant et pseudonymise ses identités avec HMAC. Il protège notamment authentification et récupération. Un listener cron purge les entrées expirées.

Bonnes pratiques :

- combiner identité, IP fiable et opération selon la route ;
- ne faire confiance à `X-Forwarded-For` que depuis `TRUSTED_PROXY_IPS` ;
- ne pas inclure PII ou clé brute dans la clé de rate limit ;
- différencier limites de login, upload, génération coûteuse et webhook ;
- alerter sur les rafales sans journaliser les payloads sensibles.

Le rate limiting applicatif ne remplace pas la limitation edge/WAF pour les attaques volumétriques.

## 10. Reverse proxy, TLS et en-têtes

L'application n'accepte les en-têtes `Forwarded`/`X-Forwarded-*` que si le pair direct appartient à `TRUSTED_PROXY_IPS`. Une configuration vide signifie absence de confiance.

Le `.htaccess` ajoute notamment :

- `X-Content-Type-Options: nosniff` ;
- protection de framing de type same-origin ;
- politique de permissions ;
- politique de referrer ;
- règles CSP.

La CSP réellement appliquée verrouille certains axes de base (`base-uri`, objets, frames, cibles de formulaire). La politique plus large est actuellement en **Report-Only** et autorise encore `unsafe-inline`/`unsafe-eval` ainsi que des sources HTTPS larges pour compatibilité. Il ne faut donc pas présenter la CSP actuelle comme une défense XSS stricte.

La terminaison TLS relève de l'infrastructure. L'en-tête HSTS est en revanche
émis par l'application (`SecurityHeadersMiddleware`) sur toute réponse servie
en HTTPS : `Strict-Transport-Security: max-age=31536000; includeSubDomains`.
HTTPS est reconnu de deux façons seulement :

- la variable serveur `HTTPS` (TLS terminé par le serveur web lui-même) ;
- `X-Forwarded-Proto: https` ou `Forwarded: proto=https` envoyé par un pair
  dont l'adresse figure dans `TRUSTED_PROXY_IPS` ; c'est le jeton le plus à
  droite qui est lu, celui que le proxy ajoute, jamais celui que le client
  a pu écrire en tête (C2-17).

Les fichiers statiques et les téléversements ne passent pas par
l'application : nginx émet lui-même l'en-tête HSTS, avec la même valeur,
quand le proxy annonce HTTPS dans `X-Forwarded-Proto` (`docker/nginx-main.conf`,
C2-17). Il reste absent en HTTP simple.

Le schéma de l'URI de requête n'est pas utilisé pour cette décision. Derrière
un reverse proxy TLS, `TRUSTED_PROXY_IPS` doit donc contenir l'adresse ou le
réseau du proxy, sinon l'en-tête n'est pas envoyé (comportement fermé par
défaut). En HTTP simple l'en-tête est absent, ce que les navigateurs exigent de
toute façon. Le proxy ou le CDN peut aussi l'émettre avec la même valeur ; les
deux ne se contredisent pas. La directive `preload` n'est pas ajoutée tant que
l'acquéreur n'a pas tranché (US-032) : l'inscription en liste de préchargement
est quasi irréversible et suppose que tous les sous-domaines soient en HTTPS.

En production :

- forcer HTTPS avant l'application ;
- utiliser TLS moderne ;
- rediriger HTTP vers HTTPS ;
- protéger l'origine pour qu'elle ne soit pas accessible en contournant le proxy ;
- renseigner `TRUSTED_PROXY_IPS` avec le proxy réel.

### 10.1 Serveur d'événements

Éteint par défaut (`REALTIME_ENABLED`). Allumé, il ajoute une surface décrite
dans [REALTIME.md](../infrastructure/REALTIME.md) :

| Surface | Règle |
| --- | --- |
| `POST /connection/uni_sse` (public, derrière Nginx) | l'application décide de chaque connexion et de ses canaux ; aucun jeton Centrifugo, aucun canal choisi par l'abonné |
| API de Centrifugo (port interne 3701) | jamais routée de l'extérieur ; clé `REALTIME_API_KEY`, distincte de `JWT_TOKEN`, 32 caractères au moins ; santé et métriques y répondent sans clé |
| Port de RoadRunner (3702) | jamais publié ; boucle locale sur le VPS |
| Contenu d'un signal | aucune donnée : seulement la nature de ce qui a changé |
| Limite d'ouvertures | 10 par seconde et par adresse dans le Nginx du VPS seulement ; avec Docker, à poser dans le relais placé devant |
| Journaux | ni jeton ni message d'exception : la classe de l'erreur et l'endroit où elle s'est produite |

Un changement de droits d'un abonné doit appeler `SignalInterface::disconnect()` :
les canaux d'une connexion sont fixés à son ouverture.

## 11. Uploads et documents

La politique d'upload vérifie taille, extension, MIME détecté et signatures. Les archives Office sont inspectées avec des plafonds contre les zip bombs, observés à environ 10 000 entrées et 100 Mo décompressés. Les SVG venant de fournisseurs sont assainis.

Contrôles à préserver :

- stockage privé hors document root par défaut ;
- nom physique généré, jamais fourni directement par l'utilisateur ;
- blocage de traversal et liens symboliques ;
- détection de type par contenu ;
- limites avant et pendant décompression ;
- aucune exécution/interprétation d'un upload ;
- réponse `Content-Disposition`/`Content-Type` sûre ;
- AccessControl avant téléchargement ;
- suppression cohérente entre base et stockage.

Les répertoires privés visent `0700` et les fichiers `0600` lorsque la plateforme le supporte.

Le serveur web n'exécute que le contrôleur frontal et refuse le contenu actif sous `/uploads/` : ces règles sont dans `docker/nginx.conf` pour Nginx et dans `public/uploads/.htaccess` pour Apache. Le type d'un modèle de sortie téléversé est prouvé par son contenu (`OutputTemplateUploadPolicy`).

Reporté après l'ouverture du 28/10 dans la version fusionnée, qui garde les fichiers sur le disque local : avec `STORAGE_DRIVER=s3`, les fichiers sont dans un bucket privé et chiffré. Une demande `/uploads/<clé>` passe par un contrôle d'accès, puis par une URL du stockage signée pour une courte durée. Voir [docs/infrastructure/STORAGE.md](../infrastructure/STORAGE.md).

## 12. SSRF et ressources distantes

`WebResearchUrlGuard` limite les URLs de recherche :

- schémas HTTP/HTTPS ;
- ports 80/443 ;
- absence de credentials dans l'URL ;
- résolution DNS ;
- blocage des plages IPv4/IPv6 privées, loopback, link-local et réservées.

Les redirects doivent être revalidés à chaque saut. Les URLs du registre de modèles et les assets distants suivent aussi une politique d'URL/activation.

Risques à tester :

- IP sous forme décimale/hexadécimale ou IPv4-mapped IPv6 ;
- DNS rebinding ;
- redirect public vers réseau privé ;
- host avec point final, IDN et confusion de parser ;
- URL vers metadata cloud ;
- fichier sur partage interne ;
- payload trop volumineux ou type actif.

## 13. Webhooks et callbacks

Les intégrations OpenAI, FalAI, xAI, Stripe et PayPal ont des chemins de vérification adaptés à leur fournisseur. Les webhooks IA sont en plus derrière un garde global.

Une implémentation sûre :

1. lit le corps brut une seule fois ;
2. vérifie signature, timestamp et secret avant parsing métier ;
3. borne la taille ;
4. refuse l'événement inconnu ;
5. associe le job depuis une donnée authentifiée ;
6. vérifie workspace et état attendu ;
7. applique l'idempotence ;
8. répond rapidement, puis confie le travail long au mécanisme prévu ;
9. ne journalise ni secret ni contenu complet.

Pour les paiements, le statut du fournisseur est une entrée, pas une instruction de créditer arbitrairement un montant fourni par le payload.

## 14. OAuth et identité fédérée

Le flux OAuth utilise des transactions persistées à durée limitée avec état/nonce et consommation unique. Les redirects sont restreints ; en production, callback et redirect doivent utiliser HTTPS et un host configuré.

Google, GitHub et LinkedIn sont les fournisseurs opérationnels observés. Facebook reste fail-closed car son intégration ne satisfait pas le contrat de vérification d'e-mail requis.

À chaque provider :

- exiger un e-mail vérifié lorsque le produit s'appuie dessus ;
- ne pas fusionner deux comptes sur un e-mail non prouvé ;
- restreindre les scopes ;
- empêcher la réutilisation d'une transaction ;
- lier état, provider, session et redirect ;
- gérer explicitement compte désactivé ou identité déjà liée.

## 15. Plugins, thèmes et supply chain

Un plugin s'exécute dans le processus PHP avec les privilèges de l'application. Un thème peut livrer Twig et JavaScript. Ils appartiennent donc au périmètre de confiance du code, même si l'interface les présente comme extensions.

Contrôles versionnés :

- `composer.lock` et `package-lock.json` ;
- allowlist de plugins Composer ;
- installation locale des packages Avatawork ;
- audits Composer/npm en CI ;
- génération/validation déterministe d'un SBOM CycloneDX ;
- vérificateur de supply chain et actions CI épinglées ;
- scan Gitleaks sur l'historique complet ;
- allowlist Gitleaks limitée à des fixtures déterministes ;
- images des fichiers Compose et images utilisées par la CI seule
  (`docker/ci/Dockerfile`) suivies par Dependabot, tag PHP avec version de
  patch (C2-13).

La CI est aussi exécutée chaque lundi sans commit (`schedule`), car de
nouvelles CVE apparaissent sans que le code change. En cas d'échec de cette
exécution planifiée, le workflow `scheduled-scan-alert.yml` ouvre une issue GitHub
étiquetée `security-scan`, ou commente celle encore ouverte, et l'assigne aux
identifiants de la variable de dépôt `SCAN_ALERT_ASSIGNEES` (à renseigner avec
l'identifiant GitHub du propriétaire ; à défaut, le propriétaire du dépôt).
L'issue est fermée à la main une fois la cause traitée (C2-12).

Avant une extension tierce : examiner code, hooks de bootstrap, routes, accès au conteneur, migrations, network calls, assets, politique de mise à jour et licence.

## 16. Logs, données personnelles et effacement

Les logs ne doivent pas contenir :

- headers Authorization, `X-Api-Key` ou cookies ;
- clés providers, JWT, KEK ou HMAC ;
- mots de passe ou tokens CSRF ;
- corps complets de documents/conversations sans besoin approuvé ;
- coordonnées financières complètes ;
- contenu de comptes de service.

La fonctionnalité d'effacement possède dry-run, garde d'activation, politique de rétention et attestation externe. L'opérateur doit aussi couvrir sauvegardes, logs, CDN, moteurs vectoriels et sous-traitants.

Les preuves d'exécution doivent utiliser des identifiants pseudonymisés et être stockées dans un emplacement privé ; elles ne doivent pas être commitées dans `docs/`.

## 17. Sécurité des fournisseurs IA

Les sorties d'un modèle et d'un outil sont non fiables :

- ne pas exécuter du code ou HTML retourné sans sandbox/sanitisation ;
- ne pas laisser un prompt contourner l'autorisation de données ;
- filtrer les outils par capacité et contexte ;
- revalider les URLs et pièces jointes créées par un provider ;
- borner coûts, taille, durée et nombre d'appels ;
- associer chaque job au modèle, workspace, utilisateur et réservation de crédit ;
- traiter un statut webhook comme non authentifié tant que la signature n'est pas vérifiée.

Le BYOK réduit le partage d'une clé système, mais ne supprime pas l'exposition des données envoyées au fournisseur. Les conditions et politiques de rétention du fournisseur restent applicables.

## 18. Sauvegardes et gestion de clés

Une sauvegarde exploitable doit inclure base, stockage privé et versions de clés nécessaires. Elle doit être chiffrée, limitée par IAM, journalisée et testée périodiquement.

Séparer :

- accès à la sauvegarde ;
- accès au secret manager ;
- capacité de restaurer en production ;
- capacité de supprimer les sauvegardes.

Un test de restauration doit vérifier le déchiffrement d'une ancienne donnée et la chaîne d'audit. Ne jamais supprimer une version de KEK/HMAC sur la seule base de l'âge : vérifier l'absence de dépendance dans données actives **et** sauvegardes retenues.

## 19. Réponse à incident

Ordre recommandé :

1. contenir la surface avec le feature gate concerné ou l'edge ;
2. préserver logs et ancrages d'audit ;
3. identifier secret, workspace, fournisseur et fenêtre affectés ;
4. révoquer/rotater les credentials exposés ;
5. invalider les sessions via leur version si nécessaire ;
6. traiter jobs, webhooks et paiements en attente ;
7. vérifier base, stockage et extensions ;
8. restaurer seulement depuis un état dont les clés sont disponibles ;
9. documenter la chronologie et les actions ;
10. corriger le code/configuration via Git et tests négatifs.

Une rotation précipitée qui détruit l'ancienne clé peut aggraver l'incident en empêchant l'analyse ou la restauration.

## 20. Responsabilités hors application

Le dépôt ne peut pas garantir à lui seul :

- certificats TLS et WAF ;
- patching OS/PHP/MySQL/Node ;
- IAM du cloud, KMS et secret manager ;
- chiffrement disque et sauvegardes ;
- réseau privé et firewall de la base ;
- sécurité du compte GitHub et des registries ;
- supervision, alerting et astreinte ;
- revue des plugins ;
- conformité contractuelle des sous-traitants ;
- suppression externe après demande de confidentialité.

Ces responsabilités doivent être attribuées explicitement dans l'exploitation.

## 21. Checklist avant mise en production

- [ ] `ENVIRONMENT=prod`, `DEBUG=false`, `CACHE=true`.
- [ ] JWT, HMAC et BYOK indépendants, aléatoires et dans un secret manager.
- [ ] `ext-sodium` chargée dans PHP-FPM et CLI.
- [ ] Anciennes versions de clés sauvegardées et testées.
- [ ] Base et stockage privé hors accès public.
- [ ] TLS, redirect HTTPS et firewall configurés à l'edge ; HSTS émis par l'application dès que HTTPS est reconnu.
- [ ] `TRUSTED_PROXY_IPS` limité aux pairs réels.
- [ ] Cron surveillé ; heartbeat Luma valide si activé.
- [ ] Gardes sensibles désactivées sauf contrôle complet.
- [ ] Secrets provider saisis via les codecs, aucun plaintext historique.
- [ ] OAuth callbacks et webhooks limités aux hosts/environnements attendus.
- [ ] Stripe/PayPal test et live séparés.
- [ ] Backups chiffrés et restauration testée.
- [ ] Scan de secrets, audits dépendances, tests et build verts.
- [ ] CSP Report-Only analysée ; risque `unsafe-inline`/`unsafe-eval` accepté ou planifié.
- [ ] Politique de logs et d'effacement couvrant les systèmes externes.

## 22. Checklist d'une nouvelle fonctionnalité sensible

- Quel tenant possède la donnée ?
- Quel AccessControl couvre lecture, écriture, suppression et export ?
- La donnée est-elle un secret, une PII ou une donnée financière ?
- Quel chiffrement et quelle rotation ?
- L'entrée peut-elle déclencher SSRF, XSS, injection ou zip bomb ?
- Existe-t-il un webhook/callback ? Signature, anti-rejeu, idempotence ?
- Quelle limite de coût, taille, débit et durée ?
- Quel comportement si cron/provider/base échoue ?
- Que contiennent les logs et l'audit ?
- Comment sauvegarder, restaurer, retenir et effacer ?
- Quels tests négatifs cross-tenant et de configuration fail-closed ?
