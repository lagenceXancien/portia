# Registre des preuves et matrice de capacités

Vérification : 2026-09-08. Portée locale : commit `bb704ca20f91ca96edb3238c927806bf8943631a`, CLI Windows `0.153.4`. Chaque ligne est matérielle. Responsable des sources externes : OpenAI ; sources internes : mainteneurs Avatawork, observation par l'auteur. Confiance élevée dans la transcription ; aucune extrapolation à la production.

## Sources externes

| ID | Affirmation vérifiée [FAIT EXTERNE] | Source primaire et emplacement | Statut / impact |
|---|---|---|---|
| E01 | Avertissement de support production concernant la commande App Server et WebSocket. Portée à clarifier. | [App Server](https://learn.chatgpt.com/docs/app-server), « Connect a remote Code Mode host », lignes observées 834–850 | Vérifié ; HOLD production |
| E02 | `plugin/list/read/install/uninstall` déconseillés aux clients production ; outils dynamiques expérimentaux. | Même page, « API overview » / « Dynamic tool calls » | Vérifié ; exclus du socle |
| E03 | Connexion API documentée ; `account/usage/read` indisponible en API-key-only. | Même page, « Authentication endpoints » / « Token usage (ChatGPT) » | Vérifié ; comptabilité Avatawork obligatoire |
| E04 | Initialisation, sessions, tours, steering, interruption, événements et approbations documentés. | Même page, « Core primitives », « Approvals » | Vérifié documentaire ; recette runtime requise |
| E05 | `thread/shellCommand` contourne la sandbox du thread. | Même page, « API overview » | Vérifié ; refus dans notre adaptateur |
| E06 | Certains plugins exigent un OAuth indisponible avec clé API ; installation et connexion restent distinctes. | [Plugins](https://learn.chatgpt.com/docs/plugins#api-key-availability) | Vérifié ; compatibilité par intégration |
| E07 | MCP configurable en STDIO ou Streamable HTTP, avec mécanismes d'authentification et filtres d'outils. | [MCP](https://learn.chatgpt.com/docs/extend/mcp), configuration | Vérifié ; API métier proposée à construire |
| E08 | Sandbox OS et approbations sont distinctes ; Linux utilise notamment bubblewrap/user namespaces. | [Sandbox](https://learn.chatgpt.com/docs/sandboxing) | Vérifié ; qualification Linux nécessaire |
| E09 | SDK TypeScript orienté tâches serveur ; SDK Python décrit comme stable et pilotant App Server. | [Codex SDK](https://learn.chatgpt.com/docs/codex-sdk) | Vérifié ; ne résout pas automatiquement E01 |
| E10 | Rétention API et exceptions dépendent des endpoints/outils ; services tiers ont leur propre rétention. | [Data controls](https://developers.openai.com/api/docs/guides/your-data) | Vérifié ; paramètres et contrat Avatawork à déterminer |
| E11 | Identifiants Codex mis en cache localement ; fichier d'authentification sensible. | [Authentication](https://learn.chatgpt.com/docs/auth#credential-storage) | Vérifié ; coffre et séparation indispensables |

Les restrictions E01/E02 priment sur E04. La notion de surface non expérimentale du protocole ne vaut pas engagement de support de toute la commande. Sources invalidées pour décision lors d'une modification de documentation, contrat, runtime ou modèle ; pas de date d'expiration inventée.

## Preuves locales [DONNÉE INTERNE]

| ID | Observation et méthode | Source du dépôt | Conséquence |
|---|---|---|---|
| L01 | CLI `0.153.4`, aide avec marqueur expérimental ; commandes exécutées hors ligne | [résultat reproductible](evidence/offline-verification.json) | Ni tests API ni support production prouvés |
| L02 | Génération des schémas par défaut et expérimentaux ; certaines méthodes déconseillées apparaissent par défaut | Même preuve, méthodes et différences de propriétés | Allowlist manuelle reliée aux docs, pas exposition automatique |
| L03 | `TurnStartParams` sans plafond monétaire direct ; usage avec `total/last` et catégories de tokens | Même preuve | Facturation et bornage à qualifier, pas de promesse automatique |
| L04 | Garde persistante, concurrence par conversation, plafond dix générations par workspace, délais 5 minutes/1 heure | [GenerationRunService](../../src/Ai/Application/Services/GenerationRunService.php) | Ne pas utiliser comme orchestrateur longue durée |
| L05 | Déconnexion client déclenche `GenerationCancelledException` ; IDs SSE générés à l'envoi | [Streamer](../../src/Presentation/EventStream/Streamer.php) | Flux de tâches distinct avec journal et curseur durables |
| L06 | Admission atomique et empreinte de requête ; régularisation réelle peut dépasser l'estimation | [réservations](../../src/Billing/Domain/Services/CreditReservationService.php), [admission](../../src/Billing/Domain/Services/CreditReservationAdmissionService.php), [settlement](../../src/Billing/Domain/Services/CreditReservationSettlementService.php) | Réutiliser ledger ; ajouter contrat de plafond, ne pas confondre réservation et limite |
| L07 | Expiration par défaut +1 heure ; nettoyage des générations et régularisation estimée des opérations expirées en exécution | [runtime](../../src/Billing/Domain/Services/CreditReservationRuntime.php), [cron](../../src/Cron/Infrastructure/Listeners/ReleaseExpiredCreditReservations.php) | Cycle AgentWork et durée d'attente à isoler |
| L08 | Filtrage du contexte par appartenance workspace et autorisation ressource | [AiContextAccessService](../../src/Ai/Application/Services/AiContextAccessService.php) | Réutiliser le service au moment de chaque accès |
| L09 | Registre d'outils et sélection dépendant du message/assistant | [ToolCollection](../../src/Ai/Infrastructure/Services/Tools/ToolCollection.php) | Écrire un adaptateur explicite ; ne pas réexposer le registre brut |
| L10 | Lanceur Temporal avec ID de workflow et traitement du doublon ; signal d'annulation | [TemporalWatchWorkflowLauncher](../../src/Watch/Infrastructure/Temporal/TemporalWatchWorkflowLauncher.php) | Patterns réutilisables, workflow AgentWork nouveau |
| L11 | Stockage privé et audit HMAC ; méthode d'audit best-effort qui absorbe un échec | [PrivateStorageInterface](../../src/Shared/Infrastructure/FileSystem/PrivateStorageInterface.php), [SecurityAuditTrail](../../src/Shared/Infrastructure/Audit/SecurityAuditTrail.php) | Ne pas considérer best-effort comme preuve durable avant écriture |
| L12 | Calculateur utilise des flottants et peut retourner zéro pour un tarif non résolu | [CostCalculator](../../src/Ai/Infrastructure/Services/CostCalculator.php) | Prix agentiques validés et arithmétique décimale ; refus si tarif inconnu |
| L13 | PHP, Doctrine, Temporal, bibliothèques documents ; front Twig/Alpine et îlots React | [composer.json](../../composer.json), [package.json](../../package.json), [architecture](../developer/ARCHITECTURE.md) | Aucun runtime Node de production établi par ces manifests |
| L14 | Contrats de sortie DOCX/XLSX/HTML/PPTX et rendus présents | [modèles de sortie](../PRESET_OUTPUT_TEMPLATES.md), [renderers](../../src/Shared/Infrastructure/Documents/Templates) | Rendre via services déterministes existants ; QA par format |

La présence des adaptateurs Microsoft d'écriture a été repérée, mais leurs contrats n'ont pas été audités intégralement ici. Leur disponibilité opérationnelle reste U08. Le code, contrairement aux anciens rapports d'audit, est le point de référence pour L04–L14. Aucun défaut nouveau n'est déclaré reproduit en live.

## Matrice de réalisation

| Capacité Avatawork | Preuve / état | Traitement de livraison |
|---|---|---|
| Conversation agentique, progression | E04, L02 ; documenté et schéma | Adaptateur + tests avec clé API |
| Reprise / variantes | E04, schémas ; pas de preuve après crash | Persistance locale + protocole de récupération ; aucune duplication automatique |
| Steering | Schéma `expectedTurnId` requis | Gestion explicite du conflit avec tour terminé |
| Annulation | E04 | Demande puis confirmation ; réconciliation des actions déjà parties |
| Travail navigateur fermé | L05 insuffisant actuellement | Worker autonome + flux consultatif |
| Questions asynchrones | Interfaces documentées/schéma avec évolutions de noms | Action métier persistée puis nouveau tour ; pas dépendance à une API expérimentale |
| Approbations | E04 et contrôle métier nécessaire | Distinguer requête RPC éphémère et validation métier durable |
| Plafond facturé client | L06 ne le garantit pas | Garantie contractuelle à implémenter dans Billing |
| Plafond exact dépense fournisseur | Non démontré, L03 | Bloquant financier U03 ; borne ou risque chiffré avant ouverture |
| Plugins universels installables depuis Avatawork | E02/E06 | Non livrable en l'état ; catalogue de connecteurs maîtrisé |
| Outils Avatawork via MCP | E07 ; serveur Avatawork à construire | API de capacités restreintes et auditée |
| Documents et exports | L14 | Intégration, versions, aperçu, téléchargement |
| Voix temps réel, contrôle Desktop, Sites | Non vérifié pour cette intégration | Hors offre ; aucun bouton ou promesse |
| Multi-agent avec budgets fiables | Schémas partiellement expérimentaux, comptage non vérifié | Non activé ; extension conditionnée à qualification dédiée |
| SSO/droits, mémoire/RAG | L08 ; pas de transfert automatique | Rester sous l'autorité Avatawork |
