# Données et persistance

## 1. Vue d'ensemble

Avatawork utilise Doctrine ORM 3 et Doctrine DBAL 4. Les entités sont mappées avec des attributs PHP. MySQL constitue le chemin de production ; SQLite est utilisé pour les tests, le développement léger et le scénario d'installation fraîche.

```mermaid
flowchart TD
    Domain["Entités et value objects"] --> Repo["Interfaces de repository"]
    Repo --> Doctrine["Implémentations Doctrine"]
    Doctrine --> UnitOfWork["EntityManager / Unit of Work"]
    UnitOfWork --> MySQL[("MySQL production")]
    UnitOfWork --> SQLite[("SQLite local/tests")]
    Domain --> FileMeta["Métadonnées de fichiers"]
    FileMeta --> Public["public/ : fichiers publics autorisés"]
    FileMeta --> Private["var/private/ : données privées"]
```

## 2. Cycle de persistance

Les repositories enregistrent les changements dans l'Unit of Work Doctrine. Dans le chemin HTTP, `ResponsePersistenceFinalizer` coordonne la finalisation après que le handler a produit sa réponse. Dans `bin/console` et `cron.php`, le processus effectue explicitement le `flush` avant de terminer.

Conséquences pour le développement :

- ne pas multiplier les `flush` locaux dans des services sans justification transactionnelle ;
- ne pas supposer qu'un `persist` a déjà écrit en base ;
- ne pas envoyer un événement externe irréversible avant que la persistance dont il dépend soit garantie ;
- traiter les handlers de webhook comme idempotents ;
- prévoir rollback ou compensation pour les réservations de crédit et jobs fournisseurs.

Les identifiants sont majoritairement des UUID. Un type Doctrine personnalisé permet leur stockage binaire ; ne pas comparer une représentation texte directement à une colonne binaire dans du SQL ad hoc.

## 3. Agrégats par domaine

L'inventaire suivant décrit les entités observées dans la version 4.1.1. Les noms fonctionnels sont volontairement conservés pour faciliter les recherches dans `src/<Module>/Domain/Entities`.

### Workspace

- `Workspace` : tenant et unité d'isolation principale.
- `Invitation` : invitation à rejoindre un espace.
- associations de membres, rôles, crédits et configuration BYOK.

Les ressources d'espace ne sont pas publiques par défaut. L'appartenance doit être vérifiée dans l'AccessControl du module, même lorsque l'identifiant est difficile à deviner.

### User

- `User` : compte, statut, rôles et hash de mot de passe.
- `FederatedIdentity` : identité rattachée à un fournisseur SSO.
- `OAuthTransaction` : état temporaire et consommable du flux OAuth.

Le mot de passe est stocké avec `password_hash(..., PASSWORD_DEFAULT)` et vérifié avec `password_verify`. Aucune valeur en clair ne doit entrer dans les options, logs ou événements d'audit.

### Ai : bibliothèque et conversations

Une hiérarchie de `LibraryItem` représente les productions :

- `Classification` ;
- `CodeDocument` ;
- `Composition` ;
- `Conversation` ;
- `Document` ;
- `EditorDocumentRevision` et `EditorDocumentSession` ;
- `FalKlingVoice` ;
- `Image` ;
- `IsolatedVoice` ;
- `Memory` ;
- `Message` et parties de message ;
- `Speech` ;
- `Transcription` ;
- `Video` ;
- `WebIngestionJob` ;
- `WebMonitor`.

Le type d'un item détermine sa représentation, son fichier éventuel et ses métadonnées. Le contenu binaire n'a pas vocation à être dupliqué dans une colonne JSON si un stockage de fichier est déjà associé.

### Assistant, Dataset et File

- `Assistant` : configuration d'assistant et relations à ses données/presets.
- `DataUnit` abstrait, spécialisé en unité `File` ou `Link`.
- `File` abstrait et `ImageFile` pour les métadonnées et variantes.

Une source de connaissance, un fichier physique et un contenu généré sont trois notions différentes : Dataset référence une source exploitable ; File décrit le stockage ; Ai/Library décrit le résultat métier.

### WorkFolder

- `WorkFolder` : dossier projet.
- contacts, blocs de contexte, items, liens, tâches et travaux rattachés.

Le dossier agrège des objets provenant de plusieurs modules. Les relations affichées par l'UI ne remplacent pas l'autorisation dans chaque module d'origine.

### ClientPresentation

- `ClientPresentation` : document de présentation et métadonnées de partage.
- `Recipient` : destinataire.
- `Comment` : commentaire/revue.

Le contenu éditorial est structuré. Les secrets ou hashes de partage sont retirés des resources API. Un mot de passe de partage est hashé avec `PASSWORD_DEFAULT`, jamais chiffré de manière réversible.

### Progression

Le module possède neuf entités couvrant notamment objectifs, activités, mémoires, maîtrise et feedback. Ces données servent de contexte réutilisable aux expériences d'accompagnement. Elles doivent conserver la frontière utilisateur/espace lors de toute recherche sémantique.

### Billing

- `Plan` et `PlanSnapshot` ;
- `Subscription` ;
- `Order` ;
- `Coupon` ;
- écritures ou réservations liées aux crédits.

Les montants sont des données financières : éviter les flottants binaires dans les calculs, préserver la devise et l'état de passerelle, et assurer l'idempotence des webhooks de paiement.

### Publication

- sites ;
- posts/publications ;
- abonnés ;
- envois ;
- destinataires.

### Autres domaines

- `Preset` et `PresetOutputTemplate` : prompts et contrats de sortie.
- `Chatbot`, `Company`, `Contact`, `Conversation`, `Message` : agrégat chatbot embarqué distinct de la conversation IA principale.
- `Affiliate`, `Payout` : affiliation et paiements.
- `ImportJob` : import et suivi d'exécution.
- `Option` : configuration persistée.
- `VisualStudioProject` : état d'un projet visuel.
- `Voice`, `Category` et entités de statistiques.

## 4. Migrations

Les migrations sont séparées :

- `migrations/mysql/` pour le schéma de production ;
- `migrations/sqlite/` pour les scénarios SQLite.

La convention de version est chronologique/croissante. À la date de l'audit, l'historique va jusqu'à une série `Version44400`. Toujours examiner la dernière migration des deux drivers avant d'en créer une nouvelle.

### Exécution

```bash
php bin/console migrations:status
php bin/console migrations:migrate --no-interaction
```

Pour une nouvelle installation SQLite vide, l'installateur peut créer le schéma ORM, enregistrer les migrations historiques comme déjà appliquées, puis exécuter les migrations récentes. Ce chemin accéléré ne dispense pas de vérifier une vraie migration incrémentale depuis une version supportée.

### Règles d'évolution

1. Modifier l'entité et son mapping.
2. Produire une migration MySQL explicite et réversible lorsque raisonnable.
3. Produire l'équivalent SQLite si le domaine est supporté par ce driver.
4. Tester une base fraîche.
5. Tester l'upgrade d'un snapshot représentatif.
6. Vérifier index, contraintes, nullabilité et valeurs par défaut.
7. Éviter une migration qui réécrit une table volumineuse sans stratégie de fenêtre/rollback.

Ne jamais utiliser `orm:schema-tool:update --force` en production : l'historique de migrations est le contrat de déploiement. Douze tables sont gérées en SQL direct et ne sont pas connues du mapping Doctrine ; cet outil les supprimerait, journal d'audit compris. L'écart connu entre le mapping et le schéma est suivi par `tests/Integration/MySql/schema-drift-baseline.sql`.

## 5. Options et données de configuration

Les options administrables sont persistées en base et résolues par `OptionResolver`. Elles peuvent être injectées comme configuration imbriquée (`option.*`). Elles couvrent à la fois des préférences inoffensives et des secrets d'intégration.

Les champs reconnus comme sensibles — clé API, secret, mot de passe, token, clé privée — passent par `OptionStorageCodec`/`OptionSecretCipher` lorsque le chiffrement est configuré. L'interface d'administration reçoit une sentinelle masquée et ne doit pas réécrire le secret lorsqu'il n'a pas été changé.

Ne jamais :

- lire directement la ligne d'option pour afficher sa valeur ;
- contourner le codec lors d'un import ;
- sérialiser l'ensemble des options dans un diagnostic ;
- confondre option secrète et variable d'environnement de bootstrap.

Les secrets nécessaires avant l'accès à la base — JWT, trousseaux de chiffrement, clé HMAC d'audit — restent dans le secret store de l'environnement.

## 6. Stockage de fichiers

### Espaces de stockage

| Emplacement | Usage |
| --- | --- |
| `public/` | Assets compilés et fichiers explicitement publics. |
| `public/generated/` ou équivalent | Générations destinées à être servies publiquement selon la politique produit. |
| `var/private/uploads/` | Uploads privés hors document root. |
| `var/private/embeddings/` | Index/artefacts d'embeddings privés. |
| `var/cache/` | Cache reconstruisible. |
| `var/log/` | Journaux applicatifs. |
| `var/reports/` | Rapports locaux, couverture et SBOM générés. |

Le stockage utilise Flysystem. Par défaut il est local (seul mode de la version fusionnée avant l'ouverture du 28/10) ; avec `STORAGE_DRIVER=s3`, les trois espaces de fichiers (`public/uploads`, `var/private/uploads`, `var/private/embeddings`) deviennent trois préfixes d'un bucket privé, voir [docs/infrastructure/STORAGE.md](../infrastructure/STORAGE.md). Des plugins peuvent fournir un CDN ou un moteur vectoriel. La base conserve les métadonnées et références ; le backend de stockage conserve les octets.

Les répertoires privés sont créés avec des permissions restrictives, typiquement `0700`, et les fichiers `0600` lorsque le système le permet. Les migrations de fichiers évitent de suivre les liens symboliques.

### Politique d'upload

La validation combine taille, extension, MIME détecté et signatures de fichier. Les archives Office font l'objet de plafonds anti-zip-bomb : nombre d'entrées et volume décompressé. Les SVG provenant de fournisseurs sont assainis avant usage.

Lors de l'ajout d'un format :

1. définir extensions et MIME autorisés ;
2. vérifier la signature réelle, pas seulement le nom ;
3. borner la taille brute et décompressée ;
4. choisir public ou privé explicitement ;
5. neutraliser les formats actifs ;
6. ajouter les tests d'accès et de traversal ;
7. vérifier la suppression et la politique de rétention.

## 7. Embeddings et recherche

Avatawork peut stocker des embeddings via son vector store fichier intégré et via des adaptateurs d'extension. Les embeddings restent des données potentiellement sensibles : ils héritent de la classification et du tenant du document source.

Une recherche sémantique doit appliquer le filtre d'espace/ressource avant de retourner le contenu. Un index vectoriel partagé sans namespace tenant est insuffisant même si les identifiants sont opaques.

## 8. Sauvegarde et restauration

Une sauvegarde cohérente comprend au minimum :

- la base de données ;
- `var/private/` ou le backend objet équivalent ;
- les trousseaux actifs et anciens du secret store ;
- la configuration d'infrastructure et les métadonnées de version ;
- les extensions/thèmes exacts ou la capacité de les reconstruire depuis Git/Composer.

`var/cache`, bundles Vite et dépendances peuvent être reconstruits. Les journaux suivent leur propre politique de rétention et peuvent relever des obligations d'audit.

Une restauration n'est validée que si :

1. les fichiers et lignes de base correspondent ;
2. les anciennes données chiffrées restent déchiffrables avec les versions de clés conservées ;
3. la chaîne HMAC d'audit est vérifiable ;
4. les migrations peuvent reprendre ;
5. les webhooks/jobs ne sont pas rejoués de façon non contrôlée ;
6. un test applicatif authentifié et multi-tenant réussit.

## 9. Confidentialité et effacement

Le dépôt contient un workflow d'effacement avec dry-run, legal hold, traitement périodique et attestations externes. L'exécution irréversible est désactivée tant que les trois gardes ne sont pas installées : activation, version de politique de rétention approuvée et attestation externe avec SHA-256.

L'effacement applicatif ne garantit pas à lui seul l'effacement des sauvegardes, journaux et sous-traitants. La procédure opérateur doit couvrir ces systèmes et conserver la preuve sans enregistrer l'identité du sujet dans un emplacement exposé.

## 10. Contrôles avant modification du modèle

- Identifier l'agrégat propriétaire de la donnée.
- Vérifier si le champ contient un secret, une donnée personnelle ou financière.
- Cartographier toutes les lectures cross-tenant et exports.
- Examiner MySQL **et** SQLite.
- Prévoir index et volumétrie.
- Définir cascade, rétention, suppression et restauration.
- Mettre à jour ressources API et OpenAPI sans exposer de champ interne.
- Ajouter tests de repository, accès, migration fraîche et migration incrémentale.
