# Contrats d'intégration proposés

Les noms Avatawork ci-dessous sont nouveaux et proposés `[HYPOTHÈSE]`. Les noms Codex ont été recoupés avec L02/L03. Présence schéma ≠ support production. Ne pas générer le domaine métier à partir de l'ensemble du protocole externe.

## API publique Avatawork

Le « profil métier » est une sélection de capacités du catalogue, pas le nom d'un agent distinct. Le client transmet des identifiants de capacités et des entrées typées ; le serveur résout versions, dépendances et permissions dans le manifeste décrit par [ADR 002](adrs/002-shared-engine-capabilities.md). Aucun skill, script ou droit arbitraire ne peut être fourni comme configuration exécutable.

Contrat de catalogue à implémenter : lister les capacités visibles avec leur disponibilité et les dépendances manquantes ; consulter les paramètres autorisés ; activer une version qualifiée pour un workspace ; publier/retirer une version via les droits d'administration dédiés. Les opérations de publication sont distinctes de la conversation. Les noms précis des routes et schémas seront fixés en D01 dans les conventions existantes.

Préfixe proposé : `/api/agent-tasks`. Authentification, CSRF pour cookies, autorisation et workspace suivent les conventions existantes ; audit des middlewares dans D01.

| Méthode/route proposée | Contrat |
|---|---|
| `POST /api/agent-tasks` | objectif, références autorisées, profil métier, plafond client ; `Idempotency-Key` obligatoire ; 202 + tâche/état/liens |
| `GET /api/agent-tasks` | liste paginée et filtrée par droits ; aucune liste brute de threads Codex |
| `GET /api/agent-tasks/{id}` | snapshot d'état, version, interactions, artefacts, coût et statut du rapprochement |
| `GET /api/agent-tasks/{id}/events?after=...` | pagination/long polling ou SSE ; cursor persistant ; repli snapshot si curseur purgé |
| `POST /api/agent-tasks/{id}/instructions` | texte, version tâche et tentative attendue ; instruction en cours distincte d'une tâche suivante |
| `POST /api/agent-tasks/{id}/cancel` | idempotent ; réponse « annulation demandée », puis confirmation dans l'état |
| `POST /api/agent-tasks/{id}/resume` | uniquement états éligibles, droits et budget revalidés ; aucune reprise implicite d'une écriture inconnue |
| `POST /api/agent-tasks/{id}/variants` | nouvelle tâche liée à un état/version autorisés ; nouveaux droits et budget |
| `POST /api/agent-tasks/{id}/interactions/{interactionId}/answer` | réponse ou décision, version/empreinte ; 409 si périmée/concurrente |
| `GET /api/agent-tasks/{id}/artifacts/{artifactId}` | téléchargement privé après autorisation, pas de chemin filesystem fourni par client |
| `POST /api/agent-tasks/{id}/archive` | organisation de l'historique ; distinct de suppression/rétention |

Erreurs normalisées : `capability_unavailable`, `budget_exhausted`, `capacity_exhausted`, `interaction_expired`, `stale_task_version`, `provider_unavailable`, `execution_unknown`, `access_revoked`, `artifact_rejected`. Aucun stack trace, credential ou path interne dans les réponses. Code HTTP adapté aux conventions API ; refus d'accès sans oracle inter-tenant.

## Interface privée du moteur

Contrat proposé `AgentEngine` : `start`, `inspect`, `appendInstruction`, `interrupt`, `resume`, `fork`, `answerRuntimeRequest`, `readCapabilities`. Les commandes sont typées et liées à `workspaceId/taskId/attemptId/fencingToken/commandId`. Le runner n'accepte pas de méthode RPC arbitraire ni de répertoire ou configuration venant du navigateur.

| Fonction | Mapping candidat Codex | Condition / traitement |
|---|---|---|
| Handshake | `initialize` puis `initialized` | `experimentalApi=false` ; cela ne garantit pas E01 |
| Authentification | `account/login/start` type `apiKey` | Secret du coffre, zéro journal de paramètres sensibles |
| Catalogue | `model/list` | Allowlist et qualification, pas exposition brute au client |
| Nouvelle session | `thread/start` | Répertoire et instructions sous contrôle serveur |
| Nouveau tour | `turn/start` | `input`, `threadId`, `outputSchema` si nécessaire ; déduplication applicative |
| Historique/reprise | `thread/read`, `thread/resume` | Bundle conservé, version compatible ; pas de garantie de rejeu des effets |
| Variante | `thread/fork` | Vérifier les champs admis dans le schéma épinglé ; ACL revalidées |
| Précision active | `turn/steer` | `expectedTurnId` obligatoire ; refus si le tour a fini ; proposer un tour suivant explicitement |
| Arrêt | `turn/interrupt` | Attendre état final ; résultat vide seul n'est pas une preuve d'arrêt des effets distants |
| Progression | notifications `turn/*`, `item/*` | Transformer en événements Avatawork versionnés ; ignorer champs inconnus non critiques |
| Usage | `thread/tokenUsage/updated` | Compteurs `total/last`, sémantique testée avant calcul ; pas `account/usage/read` en API-only |
| Approbations runtime | requêtes serveur reconnues | Associer connexion + ID RPC + tentative ; invalider à la perte de processus |

**Refus explicites :** `thread/shellCommand`, `process/*`, mutation libre de config, login/logout utilisateur, installation/suppression de plugin par le client, paramètres `dynamicTools`, `multiAgentMode` et champs expérimentaux. La doc et le schéma emploient parfois des noms différents pour les questions d'outil (`tool/requestUserInput` et `item/tool/requestUserInput`) : choisir la version du protocole, tester et ne jamais deviner le dispatch. Une requête serveur inconnue reçoit une réponse d'erreur/annulation contrôlée, jamais acceptation par défaut.

## Événements clients

Enveloppe proposée : `schemaVersion, taskId, attemptId, sequence, occurredAt, type, payload`. Types : `task.queued`, `task.started`, `step.started`, `step.finished`, `text.delta`, `source.available`, `interaction.required`, `interaction.resolved`, `artifact.available`, `usage.updated`, `task.reconciling`, `task.completed`, `task.failed`, `task.cancelled`.

Ne pas dédupliquer des deltas identiques par hash du texte : deux occurrences identiques peuvent être légitimes. Attribuer la séquence à l'ingestion dans le runner, conserver le numéro lors des retries de livraison, et traiter la perte entre réception externe et journal local comme une réconciliation. La lecture de l'état complet peut combler le texte ; elle ne prouve pas la complétude de la facture.

## Outils MCP Avatawork

Un serveur dédié, authentifié par identité d'exécution limitée. Chaque outil valide son schéma, le sujet serveur, ses grants, les droits actuels et sa limite économique. Les IDs fournis par le modèle ne peuvent pas changer le principal.

| Outil proposé | Effet et intégration |
|---|---|
| `search_project_context` | Réutilise récupération/ACL existantes ; extraits bornés avec sources |
| `read_authorized_document` | Lecture d'une version autorisée, sans URL libre arbitraire |
| `create_document_draft` | Données structurées vers service Document ; aucune publication |
| `render_document` | Modèle de sortie approuvé + format ; crée une version privée |
| `request_user_input` | Question persistante Avatawork ; le tour peut ensuite finir |
| `prepare_external_action` | Cible, paramètres et diff immuables ; produit une demande d'approbation |
| `get_action_result` | Lecture du résultat d'une opération backend déjà autorisée |
| `propose_memory_update` | Proposition de mémoire avec source/portée ; règles métier existantes |

Le serveur MCP ne reçoit pas la clé OpenAI. Les tokens d'exécution ont une durée limitée, un scope, une audience et une référence révocable ; leur renouvellement est qualifié avant une tâche longue. La configuration MCP vient de l'image/du contrôle de déploiement, pas des documents clients.

## Connexions tierces et skills

La première release complète possède une administration des intégrations : service, propriétaire, droits demandés, état de connexion, outils autorisés, révocation, historique. Une connexion par utilisateur et une connexion technique d'entreprise sont deux contrats différents. Les adaptateurs Microsoft déjà présents sont réutilisables seulement après audit de leur politique d'écriture, leur déduplication et leur liaison d'identité.

Chaque connecteur doit fournir sa fiche : source officielle API/OAuth, scopes exacts, actions supportées, limites, coûts, consentement, refresh/révocation, validation des cibles, idempotence ou procédure de rapprochement, rétention et tests. Aucun plugin nommé n'est déclaré compatible dans ce dossier sans cette fiche.

Les skills métier sont des ressources versionnées déployées par Avatawork, reliées à PromptKit et aux modèles de sortie. Toute ressource exécutable est revue dans la chaîne de build ; aucun téléchargement/exécution de skill arbitraire par un utilisateur. Une skill contient une méthode ; elle n'accorde aucun droit supplémentaire. Un package tiers n'est pas installé automatiquement parce qu'une réponse IA le suggère.
