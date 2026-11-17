# Architecture complète d'Avatawork

## 1. Vue d'ensemble

Avatawork est un SaaS PHP multi-espace de travail orienté production assistée par IA. Le produit associe une application web rendue côté serveur, des îlots JavaScript riches, une API HTTP, des traitements de fond, un système de plugins et plusieurs fournisseurs IA, voix, recherche, identité et paiement.

La structure suit une architecture modulaire inspirée de DDD : chaque capacité métier possède généralement ses couches `Domain`, `Application` et `Infrastructure`. Le module `Presentation` constitue l'adaptateur HTTP et UI transversal.

```mermaid
flowchart LR
    Browser["Navigateur / client API"] --> Web["public/index.php"]
    Web --> Bootstrap["Bootstrap et conteneur DI"]
    Bootstrap --> Router["Routeur + middleware PSR-15"]
    Router --> Presentation["Presentation / RequestHandlers"]
    Presentation --> Application["Services Application"]
    Application --> Domain["Entités, valeurs et règles Domain"]
    Application --> Infrastructure["Repositories et adaptateurs Infrastructure"]
    Infrastructure --> DB[("MySQL / SQLite")]
    Infrastructure --> Files["Stockage public et privé"]
    Infrastructure --> Providers["IA, paiement, mail, OAuth, recherche"]
    Console["bin/console"] --> Bootstrap
    Cron["cron.php"] --> Bootstrap
```

## 2. Topologie du dépôt

| Chemin | Responsabilité |
| --- | --- |
| `public/` | Document root, front controller, ressources compilées et fichiers publics autorisés. |
| `bootstrap/` | Autoload, construction du conteneur et démarrage applicatif. |
| `config/` | Providers, bootstrappers, registres IA, Doctrine et configuration du framework. |
| `src/` | Modules métier et couche de présentation. |
| `resources/views/` | Templates Twig : layouts, sections, composants et pages. |
| `resources/assets/` | JavaScript et styles sources compilés par Vite. |
| `migrations/mysql/` | Historique Doctrine pour MySQL. |
| `migrations/sqlite/` | Historique Doctrine pour SQLite. |
| `packages/` | Sources des packages Avatawork développés dans le monorepo. |
| `extra/extensions/` | Extensions installées et consommées au runtime. |
| `extra/artifacts/` | Artefacts Composer locaux. |
| `tests/` | Tests PHP, JavaScript, support et E2E. |
| `scripts/` | Vérifications QA, supply chain, migrations opérationnelles et maintenance. |
| `bin/` | Commandes CLI et utilitaires de synchronisation. |
| `var/` | Cache, logs, rapports et données privées générées ; non source. |
| `docs/` | Contrats OpenAPI et documentation maintenue avec le code. |
| `locale/` | Catalogues de traduction. |

À la date de l'inventaire, `src/` contient environ 2 125 fichiers PHP, `resources/` 468 fichiers, `tests/` 277 fichiers et les deux arbres de migrations 153 fichiers. Ces nombres servent à apprécier la taille du système, pas de contrat d'architecture.

## 3. Démarrage et cycle d'une requête

### 3.1 Autoload

`bootstrap/autoload.php` charge l'autoloader Composer, puis l'autoloader `Easy\Autoloader`. Le namespace racine de l'application pointe vers `src/` et le namespace des migrations vers leur répertoire. Les fonctions de `helpers/helpers.php` sont également chargées par Composer.

### 3.2 Construction du conteneur

`bootstrap/container.php` :

1. charge `.env`, avec `.env.example` comme définition de référence ;
2. détermine l'environnement, les chemins, le document root et les options de cache ;
3. valide les invariants de sécurité ;
4. construit le conteneur d'injection de dépendances ;
5. expose la configuration nécessaire aux modules.

En production, cette phase est volontairement bloquante si `DEBUG` est actif, si le cache est désactivé, si `JWT_TOKEN` est trop court, si le trousseau HMAC d'audit est invalide ou si le chiffrement BYOK ne peut pas être initialisé.

`bootstrap/app.php` enregistre ensuite les fournisseurs de services, exécute les bootstrappers de modules, résout une éventuelle prévisualisation de thème et démarre l'`Application`.

### 3.3 Providers transverses

`config/providers.php` assemble les briques de framework :

- journalisation PSR-3/Monolog ;
- caches PSR ;
- dispatcher d'événements ;
- fabriques PSR-7 et client HTTP ;
- serveur et middleware PSR-15 ;
- collection de services ;
- moteur Twig.

### 3.4 Ordre des bootstrappers

L'ordre de `config/bootstrappers.php` est une dépendance opérationnelle. Les couches techniques sont initialisées avant les domaines qui en dépendent : système de fichiers, Doctrine, Workspace, Option, User, Dataset, Category, Preset, Billing, Voice, Ai, Import, Stat, WorkFolder, ClientPresentation, Progression, VisualStudio, Assistant, Affiliate, File et Chatbot. Les bootstrappers console, routage, mail, plugins et préférences terminent l'assemblage.

Ne pas considérer cet ordre comme cosmétique : déplacer un module peut rendre indisponible un repository, une option ou un service lors du bootstrap d'un autre module.

### 3.5 Front controller HTTP

`public/index.php` :

1. charge l'application ;
2. construit la requête serveur PSR-7 ;
3. la transmet au `Presentation\ServerRequestHandler` ;
4. laisse `ResponsePersistenceFinalizer` finaliser la persistance ;
5. émet la réponse PSR.

Ce finaliseur rend le cycle de persistance important : un handler prépare les changements, mais le `flush` lié à la requête est coordonné après production de la réponse. En CLI et dans le cron, le `flush` est explicite.

### 3.6 Routage et middleware

`RoutingBootstrapper` découvre les handlers utilisant des attributs de route. L'inventaire 4.1.1 comporte plus de 400 fichiers routés et environ 485 déclarations de méthodes : GET, POST, PATCH, PUT et DELETE. Une classe peut exposer plusieurs routes.

Le traitement suit le modèle PSR-15 : normalisation de requête, résolution de route, authentification, autorisation et handler. Les handlers se trouvent majoritairement dans `src/Presentation/RequestHandlers/`. Les représentations API dédiées sont sous `src/Presentation/Resources/Api/`.

Deux contrats OpenAPI sont versionnés :

- `docs/openapi.json` : API utilisateur, environ 180 chemins et 259 opérations ;
- `docs/admin-openapi.json` : API administration, environ 67 chemins et 104 opérations.

Le script `php bin/sync-openapi-routes.php --check` détecte les divergences entre routes et contrats.

## 4. Couches et règles de dépendance

### Domain

Contient les entités, agrégats, value objects, événements et interfaces de repository. Cette couche exprime le vocabulaire métier et évite autant que possible les détails HTTP ou UI.

### Application

Orchestre les cas d'usage, les commandes, les services et les transactions métier. Elle utilise les abstractions du domaine et coordonne les adaptateurs.

### Infrastructure

Implémente les repositories Doctrine, clients externes, stockage de fichiers, chiffrement, transport mail, indexation et autres dépendances techniques.

### Presentation

Traduit HTTP et UI en cas d'usage : routes, validation d'entrée, sessions, autorisations, réponses JSON/Twig, endpoints publics et administration. Cette couche est très volumineuse car elle agrège toutes les surfaces du produit.

La règle pratique est : Presentation appelle Application/Domain ; Infrastructure implémente des contrats ; Domain ne doit pas connaître les détails de Presentation.

## 5. Carte détaillée des modules

Le détail des onze modules majeurs, flux, dépendances, données et points de vigilance, est dans [MODULES.md](MODULES.md).

| Module | Responsabilités principales |
| --- | --- |
| `Shared` | Primitives transverses, base d'entités, utilitaires, stockage, sécurité et contrats communs. |
| `Workspace` | Tenant, membres, invitations, rôles, crédits et clés fournisseur BYOK. |
| `User` | Comptes, mots de passe, authentification, sessions, SSO/OAuth, présence et vie privée. |
| `Ai` | Catalogue de modèles, fournisseurs, conversations, messages, générations multimodales, bibliothèque, outils et recherche web. |
| `Assistant` | Assistants configurables, association de données et presets. |
| `Dataset` | Sources de connaissance de type fichier ou lien. |
| `File` | Métadonnées de fichiers, images et variantes. |
| `WorkFolder` | Dossiers projet, tâches, objets, contacts, contexte, travaux et éléments liés. |
| `ClientPresentation` | Éditeur Presenter, documents, partage, destinataires, commentaires et revue. |
| `Progression` | Coaching, objectifs, activités, mémoires, maîtrise et feedback. |
| `Billing` | Plans, snapshots, abonnements, commandes, coupons, crédits et passerelles de paiement. |
| `Publication` | Sites, publications, abonnés, envois et destinataires. **Non activé** : module absent de `config/bootstrappers.php`. |
| `Preset` | Modèles de prompts et contrats de sortie réutilisables. |
| `Chatbot` | Chatbots embarqués, sociétés, contacts et conversations dédiées. Modèle de données seulement : aucune route. |
| `Affiliate` | Affiliés, parrainages et paiements associés. |
| `Voice` | Voix et paramètres vocaux. |
| `Category` | Taxonomie partagée. |
| `Import` | Travaux d'import asynchrones et suivi d'état. Aucun adaptateur d'import dans le dépôt. |
| `Option` | Options persistées et résolution de configuration administrable. |
| `Plugin` | Découverte, chargement, navigation et options des extensions. |
| `Stat` | Statistiques agrégées. |
| `VisualStudio` | Projets de canvas/graphes visuels et routage de modèles. |
| `Cron` | Orchestration des tâches périodiques. |
| `Access` | Décision d'accès commune : partages, rôles et mode `ACCESS_POLICY_MODE`. |
| `AgentWork` | Agents et Routines : passages, outils, budgets, Temporal et répartiteur. |
| `Composio` | Outils reliés par Composio, avec les comptes connectés de chacun. |
| `Mcp` | Connexions MCP par espace et serveur MCP de Portia. |
| `Microsoft` | Connexion Entra, SharePoint, Graph et départs des personnes. |
| `Rag` | Recherche dans les documents (Pinecone) et droits SharePoint effectifs. |
| `Presentation` | Toutes les interfaces web, API, admin, authentification et rendus. |

### 5.1 Workspace et isolation multi-tenant

`Workspace` est la frontière de tenant. Les ressources de travail sont rattachées à un espace et les contrôles d'accès valident l'appartenance ou la propriété avant lecture/écriture. L'en-tête `X-Workspace-Id` permet à un appel API authentifié par clé de sélectionner explicitement un espace autorisé.

Les clés BYOK appartiennent à l'espace, sont chiffrées avant persistance et ne doivent pas être confondues avec les clés API utilisateur qui authentifient l'accès à Avatawork.

### 5.2 IA et contenus générés

`Ai` est le module le plus large après Presentation. Il contient :

- une fabrique de services qui associe capacités, fournisseurs et modèles ;
- un registre de modèles de base sous `config/registry/` ;
- les conversations, messages et parties multimodales ;
- une bibliothèque d'images, vidéos, voix, documents, code, transcriptions et mémoires ;
- des services de génération, embedding et ingestion web ;
- des outils de recherche web, lecture, extraction, crawl, sitemap, YouTube, génération de documents/PDF et recherche dans la base de connaissance ;
- le suivi de jobs asynchrones et de moniteurs web.

Les lecteurs de documents comprennent PDF, Word, HTML, XML, JSON, YAML, CSV et texte brut. Le registre généré `registry.json` est un artefact local ignoré ; sa base, ses imports et son schéma sont versionnés.

### 5.3 Dossiers de travail et Presenter

`WorkFolder` modélise le projet client : dossier, tâches, contacts, blocs de contexte, liens, travaux et éléments attachés. Il est consommé par les surfaces de chat, d'éditeur et de présentation.

`ClientPresentation` gère la composition d'une présentation, son partage public, les destinataires, mots de passe éventuels, commentaires et état de revue. Les contenus textuels compatibles peuvent être rendus nativement ; les objets non rendables restent représentés comme pièces jointes. Les endpoints publics sont isolés des endpoints authentifiés et vérifient le secret ou le mot de passe de partage lorsque configuré.

### 5.4 Facturation

`Billing` conserve les plans, snapshots de plan, abonnements, commandes, coupons et mouvements de crédits. Les snapshots évitent qu'une modification ultérieure d'un plan réécrive implicitement les conditions d'un abonnement existant. Stripe et PayPal sont des intégrations centrales ; Paystack est fourni comme package/plugin. Les paiements hors ligne sont derrière un garde de sécurité désactivé par défaut.

### 5.5 Progression et mémoire

`Progression` structure le contexte réutilisable produit par l'utilisateur : objectifs, activités, souvenirs/mémoires, feedback et niveaux de maîtrise. Le module expose ces informations aux expériences de coaching et aux contextes IA, sous réserve des contrôles d'espace et de ressource.

## 6. Architecture front-end

Avatawork n'est pas une SPA unique. L'architecture combine :

- Twig pour le rendu serveur des pages, layouts, sections et snippets ;
- Alpine.js pour les interactions locales et composants de page ;
- modules JavaScript chargés à la demande pour les surfaces lourdes ;
- React 18 pour certaines expériences riches, notamment Visual Studio/XYFlow ;
- Tiptap pour les documents structurés ;
- Tailwind CSS 4 pour le design system utilitaire ;
- Vite pour le développement, le bundling et le manifest d'assets.

```mermaid
flowchart TD
    Twig["Twig SSR"] --> HTML["HTML initial"]
    Vite["Vite manifest"] --> Assets["Bundles JS/CSS"]
    HTML --> Alpine["Alpine.js : interactions locales"]
    HTML --> WebComponents["Composants web / modules lazy"]
    HTML --> React["React : surfaces graphiques"]
    HTML --> Editor["Tiptap : documents structurés"]
```

`vite.config.js` possède plusieurs entrées : base, application, authentification, administration, Visual Studio partagé, présentation client publique, styles et icônes. La compilation écrit dans `public/`, conserve le reste du document root et produit un manifest. Les bundles générés ne constituent pas la source : une installation ou un déploiement doit exécuter `npm run build`.

Les dépendances spécialisées incluent XYFlow, ApexCharts, WaveSurfer, KaTeX, highlight.js, morphdom, les extensions Tiptap, parsing de flux d'événements et composants de validation.

## 7. Fournisseurs externes et ports d'adaptation

Les adaptateurs observés couvrent :

- IA texte/multimodale : OpenAI, Anthropic, xAI, Cohere, AI/ML API, OpenRouter et endpoints compatibles OpenAI ;
- image/vidéo : FalAI, Luma, Stability AI et Clipdrop ;
- voix : ElevenLabs, Speechify, Google Cloud Text-to-Speech et Azure Speech ;
- local : Ollama ;
- recherche/ingestion : Serper, SearchAPI, Firecrawl et services web internes ;
- identité : Google, GitHub et LinkedIn ;
- paiements : Stripe, PayPal et plugin Paystack ;
- transport : SMTP/Symfony Mailer ;
- services optionnels : reCAPTCHA, OneSignal, analytics, CDN et moteurs vectoriels via extensions.

Le domaine ne doit pas dépendre directement d'un SDK fournisseur. Les factories et interfaces d'infrastructure doivent rester la frontière afin de permettre le remplacement, les tests et la gestion BYOK.

## 8. Console et tâches périodiques

`bin/console` démarre le même conteneur que le web, enregistre les commandes Symfony/Doctrine, exécute la commande puis finalise Doctrine.

Les familles de commandes comprennent :

- migrations Doctrine et outils DBAL/ORM ;
- import de presets ;
- génération de squelette de module ;
- extraction des locales ;
- migration des fichiers privés ;
- demandes d'effacement, legal hold et vérifications de confidentialité ;
- migration/chiffrement des clés BYOK, secrets d'options et registre de modèles ;
- nettoyage des entrées temporaires Luma ;
- vérification de la chaîne d'audit ;
- mise à jour applicative et indexation du contexte de dossier.

`cron.php` dispatch l'événement central `CronEvent`. Les listeners renouvellent ou terminent les abonnements, calculent le MRR, exécutent les moniteurs web, ferment les générations échouées, libèrent les réservations de crédits, purgent caches et rate limits, traitent les politiques de confidentialité, nettoient la bibliothèque, réparent certaines parties de messages et balaient les entrées temporaires Luma.

Le système doit être déclenché régulièrement par le planificateur de l'hôte. Certaines tâches possèdent leur propre fenêtre interne, mais l'appel externe ne doit pas être omis.

## 9. Plugins, packages et thèmes

Composer déclare un repository `path` sur `packages/*/*` et un repository d'artefacts sur `extra/artifacts`. Le plugin d'installation `avatawork/composer` place les extensions dans `extra/extensions/`.

Trois packages de référence sont présents : thème par défaut, plugin Loops et plugin Paystack. Les sources sous `packages/` sont développées avec le dépôt ; les copies installées sous `extra/extensions/` représentent l'état runtime. Ne pas modifier une copie installée comme source d'une fonctionnalité.

Le bootstrap des plugins peut enregistrer une classe d'entrée, des options et de la navigation. Les thèmes fournissent leurs vues et assets ; la sélection courante vient d'une option et peut être temporairement remplacée par un cookie de prévisualisation.

## 10. Flux architecturaux de référence

### Requête web authentifiée

```mermaid
sequenceDiagram
    participant B as Navigateur
    participant F as Front controller
    participant M as Middleware
    participant H as RequestHandler
    participant S as Service métier
    participant R as Repository Doctrine
    participant P as PersistenceFinalizer
    B->>F: HTTP + cookie JWT/CSRF
    F->>M: PSR-7 Request
    M->>M: route, auth, CSRF, autorisation
    M->>H: requête validée
    H->>S: cas d'usage
    S->>R: lecture/écriture d'entités
    H-->>P: Response
    P->>R: flush coordonné
    P-->>B: réponse émise
```

### Appel API avec clé

Le client envoie `X-Api-Key` et, si nécessaire, `X-Workspace-Id`. La clé identifie l'utilisateur, le sélecteur d'espace est vérifié contre ses appartenances, puis les mêmes contrôles de ressource s'appliquent. Ce mécanisme est indépendant des clés de fournisseurs IA stockées par le système ou l'espace.

### Génération externe

Un handler valide l'entrée et la capacité demandée, la factory résout le modèle et le fournisseur, les crédits sont réservés, l'adaptateur envoie la requête, puis le résultat est normalisé en objet de bibliothèque ou message. Les providers asynchrones peuvent terminer via polling, cron ou webhook signé. Une erreur doit libérer ou ajuster la réservation conformément au cas d'usage.

## 11. Points de vigilance architecturaux

- `Presentation` est volontairement large : lors d'une évolution, garder la règle métier dans le module concerné plutôt que dans le handler.
- MySQL et SQLite ont des migrations distinctes ; toute évolution de schéma doit préserver les deux chemins si la fonctionnalité est supportée en test/local.
- Les objets sont souvent tenant-scoped : une recherche par identifiant seul n'est pas une autorisation.
- Les options administrables peuvent contenir des secrets. Utiliser le codec de secrets existant, jamais une lecture/écriture brute.
- Les callbacks et webhooks sont des frontières hostiles ; conserver validation de signature, anti-rejeu, garde globale et idempotence.
- Les fichiers privés appartiennent à `var/private/`, hors document root. Aucun raccourci de rendu ne doit exposer leur chemin physique.
- Les tâches asynchrones reposent en partie sur le cron ; une fonctionnalité n'est pas opérationnelle tant que son chemin de reprise/échec n'a pas été prévu.
- Le registre de modèles est une donnée structurée validée par schéma ; ne pas introduire un modèle seulement dans l'UI.

## 12. Où commencer selon le changement

| Changement | Lecture initiale |
| --- | --- |
| Route ou écran | Handler sous `src/Presentation`, template Twig, module métier appelé. |
| Règle métier | Entité/value object puis service Application du module. |
| Nouvelle donnée | Entité, repository, mappings Doctrine et migrations MySQL/SQLite. |
| Nouveau fournisseur IA | Interfaces/factory `Ai`, registre, secrets, capacités, tests de routage et garde webhooks. |
| Nouveau type de document | Lecteurs `Ai`, stockage `File/Dataset`, politique d'upload, rendu UI. |
| Extension | Package sous `packages/`, manifest/entrée plugin, installation Composer. |
| Sécurité | [SECURITY.md](SECURITY.md) puis contrôles existants du domaine concerné. |
| Déploiement | [INSTALLATION.md](INSTALLATION.md) et [CONFIGURATION-AND-INTEGRATIONS.md](CONFIGURATION-AND-INTEGRATIONS.md). |
