# Modules majeurs

Pour chacun des onze modules cités par l'audit : rôle, flux principaux,
dépendances, données et points de vigilance (US-142). Établi par lecture du
code le 30/09/2026. Ce document complète
[ARCHITECTURE.md](ARCHITECTURE.md), qui décrit les couches et le cycle
d'une requête, et [DATA-AND-PERSISTENCE.md](DATA-AND-PERSISTENCE.md).

Les points de vigilance sont des constats, pas des corrections : aucun
n'a été traité ici. Ceux marqués « probable » sont déduits du code sans
avoir été reproduits.

## 0. Ce qui vaut pour tous les modules

| Règle | Conséquence |
| --- | --- |
| Les routes sont trouvées par lecture des attributs de tout `src/` | une route existe même si son module n'est pas activé |
| Les interfaces ne se résolvent que si le module est inscrit dans `config/bootstrappers.php` | une route d'un module non inscrit répond en erreur 500 |
| Les commandes de console sont celles de `config/commands.php` | une commande écrite mais non listée ne peut pas être lancée |
| Les tâches planifiées sont des écouteurs de `CronEvent`, exécutés l'un après l'autre par `cron.php`, avec un seul enregistrement en base à la fin | **un écouteur qui lève une exception arrête tous les suivants** ; les changements des précédents sont probablement perdus |
| Le verrou des tâches planifiées n'existe que sur MySQL | sur SQLite, rien n'empêche deux exécutions simultanées |
| Le contrôle d'accès à un objet se fait dans le gestionnaire de requête | un identifiant n'est pas une autorisation : tout nouveau gestionnaire doit vérifier l'espace de travail |

Code présent mais jamais branché :

| Élément | État |
| --- | --- |
| Module `Publication` | non inscrit ; ses 22 routes `/blog` et `/admin/blog` répondaient en erreur 500, elles sont retirées (C2-38 ; retrait fait sur proposition, décision du 04/10/2026 non tracée : décision attendue, approbateur à désigner) |
| `MigrateEmbeddings`, `ReconcileWorkspaceAllocations` | écouteurs inscrits nulle part ; le second effacerait des réservations de crédits s'il était rebranché, probable |
| Commande `app:sync:writer-preset-catalog` | absente de `config/commands.php` |
| Routes `/api/__removed_progression/...` | anciennes routes du coach, toujours joignables par un utilisateur connecté, non utilisées par l'interface |
| Événements du module `Chatbot`, `SubscriptionActivatedEvent`, `UserDeletedEvent` | jamais émis |

Aucun commentaire TODO, FIXME ou HACK n'existe dans ces modules.

## 1. Ai

**Rôle.** Toutes les générations : messages de chat avec outils, documents,
images, vidéos, voix, transcription, embeddings. Les résultats sont des
éléments de bibliothèque, et les crédits sont débités par Billing. Les
modules `Assistant`, `Voice`, `Dataset` et `VisualStudio` alimentent ces
flux.

| | |
| --- | --- |
| Taille | 349 fichiers, le plus gros module métier ; 181 dans `Infrastructure/Services`, un dossier par fournisseur |
| Données | `library_item`, table unique pour onze types d'éléments ; `message`, `web_monitor`, `web_ingestion_job`, `editor_document_*`, `assistant`, `voice`, `data_unit`, `visual_studio_project` |
| Écrit en SQL direct | `conversation_generation_run` |
| Embeddings | fichiers JSON dans le stockage privé, parcourus en entier à chaque recherche |
| Dépend de | File, Billing, Workspace, User, Voice, WorkFolder, Preset, Dataset, Assistant |
| Utilisé par | presque tout ; Ai et Billing dépendent l'un de l'autre |
| Fournisseurs | [EXTERNAL-SUPPLIERS.md](EXTERNAL-SUPPLIERS.md), paragraphes 2 à 4 |
| Tâches planifiées | veille web, purge de la bibliothèque, générations en échec après une heure, réservations expirées, balayage Luma |
| Tests | 65 fichiers, centrés sur la sécurité des fournisseurs et des webhooks ; couverture 41,7 % |

Flux principaux :

| Flux | Chemin |
| --- | --- |
| Message de chat | `POST /api/ai/conversations/{id}/messages` → `GenerateMessageCommandHandler`, qui diffuse la réponse → service du fournisseur choisi par `AiServiceFactory` → outils → suivi par `GenerationRunService` |
| Image, vidéo | `POST /api/ai/images`, `/videos` → gestionnaire de commande → fournisseur ; pour les fournisseurs asynchrones, réservation de crédits puis règlement par webhook ou par interrogation |
| Voix | `POST /api/ai/speeches` → contrôle d'accès à la voix → fournisseur → fichier stocké → débit |
| Base de connaissance | `POST /api/sources/` → lecture du document → embeddings → stockage ; recherche par les outils du chat |

Points de vigilance :

| Point | Où |
| --- | --- |
| **Deux mécanismes de réservation de crédits** : la table `credit_reservation` pour les messages et les outils, un champ de l'élément de bibliothèque pour l'image et la vidéo asynchrones, ce dernier sans verrou | `Billing/Domain/Services/BillingService.php:60-77` |
| Sept services débitent les crédits directement, sans passer par `BillingService` : ils ignorent l'exemption des clés d'espace et le mode par session | `WebIngestionService.php:419`, `DataUnitService.php:176`, `Presentation/Services/UtilityModelJson.php`, et quatre autres |
| Le contrôle de solde avant une image ou une voix ne réserve rien : deux appels simultanés passent tous les deux, probable | `GenerateImageCommandHandler.php:93` |
| Les clés d'espace ne sont chargées que pour une requête web ; les tâches planifiées et les webhooks tournent sans elles, probable | `Presentation/Middlewares/ByokMiddleware.php:35-62` |
| Une génération mise en échec après une heure ignore le webhook qui arrive ensuite | `Cron/Infrastructure/Listeners/EndFailedGenerations.php:28-43` |
| La recherche dans les embeddings ne passera pas à l'échelle | `Ai/Infrastructure/Services/VectorSearch.php` |
| Plus gros fichiers : `GenerateMessageCommandHandler.php` 1 182 lignes, `FalAi/VideoService.php` 1 002, `Custom/MessageService.php` 997 | |
| Non testé : arithmétique des réservations asynchrones, consommation concurrente, création des embeddings | |

## 2. Billing

**Rôle.** Plans et leurs instantanés, commandes, coupons, abonnements,
passerelles de paiement, devises, et comptabilité des crédits : réserver,
consommer, libérer.

| | |
| --- | --- |
| Taille | 195 fichiers ; 28 commandes et leurs gestionnaires |
| Données | `plan`, `plan_snapshot`, `subscription`, `order`, `coupon` ; crédits dans trois colonnes de `workspace` |
| Écrit en SQL direct | `credit_reservation` |
| Dépend de | Workspace, Ai, Affiliate, User, Option |
| Utilisé par | Ai, 98 fichiers, et la plupart des modules |
| Fournisseurs | Stripe, PayPal, Paystack par paquet interne, currencyapi |
| Tâches planifiées | renouvellement, fin des abonnements annulés, calcul du revenu récurrent, réservations expirées |
| Tests | 17 fichiers : machine à états du paiement, vérification des passerelles, webhooks ; couverture 40,6 % |

Flux principaux :

| Flux | Chemin |
| --- | --- |
| Achat | `POST /api/billing/checkout`, réservé au propriétaire de l'espace → commande, coupon, taxe → passerelle |
| Fin du paiement | `/payment-callback/{commande}/{passerelle}` → commande verrouillée → paiement → attribution : abonnement ou crédits |
| Renouvellement | tâche planifiée, 20 espaces par minute → `SubscriptionEntity::renew()` |
| Réservation de crédits | `CreditReservationService` : verrou de l'espace, expiration à une heure, règlement idempotent |
| Annulation | `DELETE /api/billing/subscription` → la passerelle d'abord, puis l'abonnement local |

Points de vigilance :

| Point | Où |
| --- | --- |
| **Le renouvellement n'est pas lié au paiement.** `renew()` remet les crédits tous les 30 jours, quels que soient le cycle et l'état du paiement. Les webhooks Stripe et PayPal ignorent les événements de facture et d'échec de paiement. Un abonnement impayé continue de recevoir ses crédits jusqu'à son annulation par le prestataire, probable | `SubscriptionEntity.php:405-445` ; `Stripe/WebhookRequestHandler.php:190-223` |
| **Crédits de l'espace sans verrou.** `WorkspaceEntity` n'a pas de colonne de version ; seule la réservation verrouille la ligne. Deux débits simultanés peuvent s'écraser, probable | `BillingService.php:95-135` ; `OrderFulfillmentService.php:54` |
| Les crédits sont stockés en décimal mais calculés en nombres flottants | `CreditCount.php:15-20` |
| Achat de crédits au montant libre : calcul en flottant, sans plafond | `CheckoutRequestHandler.php:74-80` |
| La limite d'usage d'un coupon compte aussi les commandes abandonnées | `CouponEntity.php:231-263` |
| Un appel réseau à la passerelle a lieu pendant que la commande est verrouillée | `OrderPaymentService.php:366-381` |
| Plus gros fichiers : `PayPal.php` 1 008 lignes, `Stripe.php` 822 | |
| Non testé : renouvellement, coupons, taxe, devises, arithmétique des crédits | |

## 3. User

**Rôle.** Comptes, connexion par mot de passe et par fournisseur
d'identité, sessions par jeton signé, clés d'API, vérification d'adresse,
récupération de mot de passe, limites de débit. Héberge aussi le code de
Privacy. Depuis le 22/10, les rôles du back-office : un compte entre dans
`/admin` avec un rôle (`admin_role`) qui dit ce qu'il voit et gère, voir
[ROLES-ADMIN.md](ROLES-ADMIN.md).

| | |
| --- | --- |
| Taille | 126 fichiers |
| Données | `user`, avec une version optimiste et une version de session ; `admin_role` ; `federated_identity`, `oauth_transaction` |
| Dépend de | Workspace, Affiliate, Billing, Ai |
| Utilisé par | tous les modules |
| Fournisseurs | Google, LinkedIn, GitHub, reCAPTCHA |
| Configuration | `JWT_TOKEN`, `ADMIN_*` ; options `option.{google,linkedin,github}.*`, `option.recaptcha.*`, `option.site.email_verification_policy` |
| Tests | 20 fichiers ; couverture 65,3 % |

Flux principaux :

| Flux | Chemin |
| --- | --- |
| Inscription | `POST /api/auth/signup`, captcha → création → abonnement d'accueil, courriels de bienvenue et de vérification |
| Connexion | `POST /api/auth/basic`, limite de débit → jeton dans un cookie ; `UserMiddleware` le relit à chaque requête |
| Connexion externe | `/oauth/start/{fournisseur}` → `/auth/{fournisseur}` → rattachement d'identité ; une adresse non vérifiée par le fournisseur est refusée |
| Récupération | `POST /api/auth/recovery` → courriel → `POST /api/auth/recovery/{id}` |
| Clé d'API | en-tête `X-Api-Key`, sur `/api/` et `/admin/api/` seulement |

Points de vigilance :

| Point | Où |
| --- | --- |
| La garde d'accès reconnaît `/auth/` et `/admin` n'importe où dans le chemin | `Presentation/Middlewares/AuthorizationMiddleware.php:32,44` |
| Charger un utilisateur peut créer un espace et un affilié par défaut : une lecture écrit en base | `UserEntity.php:642-657` |
| Une clé d'API donne tous les droits de son utilisateur, sans périmètre ; elle est stockée sous forme d'empreinte SHA-1 | `UserMiddleware.php:66-79` ; `ApiKey.php:30-36` |
| Facebook est présent dans le code mais volontairement jamais activé | `UserModuleBootstrapper.php:65-69` |
| Plus gros fichier : `UserEntity.php` 711 lignes | |
| Non testé : le gestionnaire d'inscription, la vérification d'adresse, les clés d'API | |

## 4. Workspace

**Rôle.** L'isolation entre clients. Un espace possède ses crédits, son
abonnement, ses membres, ses invitations et ses clés de fournisseur
chiffrées. Deux rôles seulement : propriétaire et membre.

| | |
| --- | --- |
| Taille | 54 fichiers |
| Données | `workspace`, `workspace_user`, `workspace_invitation` |
| Dépend de | User, Billing, Voice, Stat, Assistant, Ai |
| Utilisé par | tous les modules |
| Configuration | `BYOK_KEK_*` ; `option.site.workspace_cap` |
| Commande | `app:security:migrate-byok` |
| SharePoint et AX Brain | [AX-BRAIN-SHAREPOINT.md](AX-BRAIN-SHAREPOINT.md) : les deux interrupteurs, la page AX Brain › Réglages, les états des sites, l'accord Microsoft |
| Tests | 3 fichiers, tous sur les clés chiffrées ; couverture 58,2 % |

Flux principaux :

| Flux | Chemin |
| --- | --- |
| Création | `POST /api/workspaces/`, plafond par utilisateur |
| Invitation | `POST /api/workspaces/{id}/invitations`, propriétaire seulement → courriel → acceptation par un lien |
| Changement d'espace | `PUT /api/account/workspace` ; en-tête `X-Workspace-Id` honoré seulement si l'utilisateur est membre |
| Droits | tout membre lit ; seul le propriétaire gère, invite, achète et annule |

Points de vigilance :

| Point | Où |
| --- | --- |
| **Un gestionnaire qui prend un identifiant d'espace dans l'adresse doit vérifier lui-même l'appartenance** : l'attribut de la requête est vide pour un espace étranger | `UserMiddleware.php:89-97` |
| Une invitation s'accepte par une requête GET et n'expire jamais | `App/Workspace/InvitationView.php:20` |
| Le plafond de membres est vérifié à l'invitation, pas à l'acceptation | `WorkspaceEntity.php:494-500` |
| Les adresses électroniques sont comparées en tenant compte de la casse | `WorkspaceEntity.php:476-533` |
| Supprimer un espace ne résilie pas l'abonnement chez le prestataire et ne nettoie pas les fichiers, probable | `DeleteWorkspaceCommandHandler` |
| Plus gros fichier : `WorkspaceEntity.php` 737 lignes | |
| Non testé : invitation, plafonds, changement d'espace, suppression | |

## 5. Privacy

**Rôle.** Export des données personnelles, et effacement par étapes avec
garde-fous, suspension légale, journal d'audit et reçus. Ce n'est pas un
dossier : le code est dans `src/User/*/Privacy`.

| | |
| --- | --- |
| Taille | 22 fichiers, 3 638 lignes |
| Données | aucune entité ; tout en SQL direct : `privacy_erasure_request`, `privacy_erasure_outbox`, `privacy_erasure_asset`, `privacy_legal_hold` |
| Dépend de | User, Billing, stockage, journal d'audit |
| Configuration | `PRIVACY_ERASURE_ENABLED`, `PRIVACY_RETENTION_POLICY_VERSION`, attestation externe |
| Commandes | `app:privacy:erasure`, `app:privacy:legal-hold` |
| Tests | zone la mieux couverte, 83,9 % |

Flux principaux :

| Flux | Chemin |
| --- | --- |
| Export | `GET /api/account/export` → `PrivacyDataExporter` ; lignes de base seulement, ni fichiers ni secrets |
| Demande d'effacement | `DELETE /api/account/` → refus pour un administrateur ou si un espace possédé a des membres → demande idempotente |
| Étapes | tâche planifiée, une étape par minute : gouvernance, abonnements, embeddings, fichiers, données privées, anonymisation, clôture |
| Suspension légale | commande de console seulement |

Points de vigilance :

| Point | Où |
| --- | --- |
| **L'effacement supprime toute ligne de toute table qui a une colonne `workspace_id`**, pour les espaces possédés. Les tables sont découvertes dans le schéma ; seules cinq sont conservées. Une nouvelle table avec cette colonne sera purgée sans autre décision | `PrivacyDatabaseEraser.php:17-22,256-305` |
| Sans les trois variables de gouvernance, les demandes sont acceptées mais restent bloquées | `PrivacyGovernance.php:66-114` |
| La liste des fichiers à supprimer est figée à la demande ; un fichier créé ensuite peut être oublié, probable | `PrivacyErasureOrchestrator.php:54-55` |
| Les étapes sont irréversibles : une suspension posée en cours ne protège que les étapes restantes | |
| Non testé : l'effacement complet sur MySQL réel, la suppression effective sur S3 | |

## 6. Publication

**Rôle.** Un blog et une lettre d'information : articles, abonnés avec
double confirmation, envois par courriel.

**État : non activé.** Son module n'est pas inscrit dans
`config/bootstrappers.php` et ne l'a jamais été.

| | |
| --- | --- |
| Taille | 36 fichiers, plus 24 gestionnaires de requête |
| Données | `publication_site`, `publication_post`, `publication_subscriber`, `publication_send`, `publication_send_recipient`, créées par les migrations MySQL |
| Conséquence | les 22 routes `/blog/...` et `/admin/blog/...` répondaient en erreur 500 : leurs gestionnaires et gabarits sont retirés (C2-38), `BlogRoutesRemovedTest` vérifie qu'elles ne sont plus déclarées ; les deux tâches planifiées ne tournent pas |
| Tests | 2 tests ; couverture 2,1 % |

À savoir avant une activation :

| Point | Où |
| --- | --- |
| Un seul site pour toute l'installation, sans rattachement à un espace | `PublicationSiteManager.php:22` |
| L'inscription publique n'a ni captcha ni limite de débit, et chaque envoi déclenche un courriel | `BlogSubscribeView.php:19,38` |
| Un arrêt en cours d'envoi renvoie les mêmes courriels | `PublicationSendProcessor.php:40-59` |
| Chaque lecture d'un article écrit en base | `BlogPostView.php:39-40` |

Décision à prendre : activer et durcir, ou retirer les routes.

## 7. WorkFolder et ClientPresentation

**Rôle.** `WorkFolder` : dossiers de clients et de projets, avec
tâches, éléments liés, et un contexte indexé pour l'IA.
`ClientPresentation` : présentations construites depuis un dossier,
partagées par lien public avec mot de passe facultatif, commentaires et
validation.

| | |
| --- | --- |
| Taille | 52 et 19 fichiers ; 70 gestionnaires de requête |
| Données | `work_folder`, `_item`, `_link`, `_task`, `_work`, `_context_block` ; `client_presentation`, `_recipient`, `_comment` |
| Dépend de | Ai, fortement ; Workspace, User, Billing, Dataset, Assistant |
| Utilisé par | Ai, Progression |
| Commande | `app:work-folder:index-context` |
| Tests | 20 fichiers, dont 40 tests d'API |

Flux principaux :

| Flux | Chemin |
| --- | --- |
| Dossier | `POST /api/work-folders` → `WorkFolderService` |
| Contexte pour l'IA | outil `WorkFolderContext` → indexation en embeddings → recherche |
| Partage public | `GET /p/{jeton}` ; `POST /api/public/presentations/{jeton}/unlock`, `comments`, `events`, `review` |

Points de vigilance :

| Point | Où |
| --- | --- |
| **Les fichiers d'une présentation partagée ne vérifient pas le mot de passe.** L'adresse signée d'un fichier n'expire pas et reste valable après un changement de mot de passe | `ClientPresentationPublicAssetRequestHandler.php:47-63` |
| **Le mot de passe d'un partage peut être essayé sans limite** : ni limite de débit ni captcha sur le déverrouillage | `PublicClientPresentationUnlockRequestHandler.php:57-74` |
| Un commentaire ou une validation publics déclenchent des courriels sans authentification | `PublicClientPresentationCommentRequestHandler.php:196` |
| Le jeton de partage n'est jamais renouvelé : désactiver puis réactiver rend le même lien | `ClientPresentationEntity.php:189-191` |
| Une vue publique réécrit tout le champ qui contient aussi le mot de passe ; un réglage du propriétaire peut être écrasé, probable | `ClientPresentationPublicView.php:150-158` |
| Un embedding en échec n'est pas retenté tant que le contenu ne change pas | `WorkFolderContextIndexService.php:76-83` |
| La commande d'indexation charge tous les dossiers en mémoire et ne facture pas son coût | `IndexWorkFolderContextCommand.php:41-60` |
| `ClientPresentation` importe des classes de la couche de présentation : inversion de dépendance | `ClientPresentationPublicAccess.php:8` |

## 8. Chatbot

**Rôle.** Un modèle de données pour des chatbots à intégrer dans un site :
robot, conversations, contacts, sociétés.

**État : données seulement.** Aucune route, aucune interface, aucun
service ne l'utilise dans ce dépôt.

| | |
| --- | --- |
| Taille | 48 fichiers |
| Données | `chatbot`, `chatbot_conversation`, `chatbot_message`, `contact`, `company` |
| Seul code actif | une tâche planifiée du module Ai qui convertit d'anciens messages |
| Tests | aucun |

| Point | Où |
| --- | --- |
| La clé secrète d'un robot est stockée en clair, et sa sérialisation renvoie la valeur brute : toute future ressource qui expose l'entité la divulguerait | `SecretKey.php:24-31` |
| Douze événements, un contrôle de plafond et une vérification d'identité existent sans être utilisés | |

## 9. Progression

**Rôle.** Le coach : objectifs d'apprentissage, séances générées par l'IA
à partir de l'activité récente, exercices évalués, cartes de mémoire,
suivi de maîtrise, séance planifiée et courriel quotidien.

| | |
| --- | --- |
| Taille | 106 fichiers, 13 600 lignes : le plus gros des onze hors Ai |
| Données | `learning_goals`, `coach_sessions`, `coach_generation_attempts`, `learning_activities`, `learning_memory_cards`, et quatre autres |
| Dépend de | Ai, Workspace, User, Assistant, WorkFolder, Option |
| Configuration | `option.features.coach.is_enabled`, `option.progression.*` : un modèle par étape |
| Tâches planifiées | séances planifiées, courriel quotidien |
| Tests | 50 fichiers |

| Flux | Chemin |
| --- | --- |
| Séance | `POST /api/coach/programs/{id}/prepare` → collecte du contexte → plan → contrôles de qualité → génération par le module Ai |
| Exercice | `POST /api/coach/activities/{id}/attempts` → évaluation, remédiation, maîtrise |

Points de vigilance :

| Point | Où |
| --- | --- |
| **Les deux tâches planifiées ne traitent que les 25 objectifs les plus anciens** : au-delà, les objectifs ne sont jamais servis | `GenerateScheduledCoachSessions.php:25,42-49` |
| Le plafond mensuel de coût est vérifié sans verrou : des appels simultanés peuvent le dépasser, probable | `CoachGenerationService.php:188-203` |
| Le coach est actif par défaut quand aucun plan ne dit le contraire | `CoachGenerationService.php:185` |
| Le courriel quotidien peut partir deux fois après un arrêt | `SendDailyCoachNotification.php:86-98` |
| La résolution de l'assistant peut réécrire une option globale pendant une requête | `CoachRuntimeAssistantResolver.php:197-219` |
| D'anciennes routes restent montées sous `/api/__removed_progression` | `ProgressionApi.php:10` |

## 10. Import

**Rôle.** Importer des conversations exportées d'autres assistants, depuis
une archive déposée dans le stockage privé.

**État : un adaptateur, ChatGPT.** Les conversations exportées de ChatGPT
par l'extension ChatVault sont recréées dans l'historique du chat avec leurs
dates, leur chaînage et leurs images, par la commande
`app:import:conversations` et la tâche planifiée du module. Aucune route
ne crée de travail d'import : l'import est une opération d'exploitation,
décrite dans [IMPORT-CHATGPT.md](IMPORT-CHATGPT.md).

| | |
| --- | --- |
| Taille | 24 fichiers |
| Données | `import_job` |
| Tâche planifiée | `ProcessImportJobs`, inscrite ; traite les travaux par lots de 100 |
| Adaptateurs | `chatgpt` (`Infrastructure/Adapters/ChatGpt/`), inscrit dans la collection de services |
| Tests | `tests/Unit/Import/`, 12 tests : lecture et nettoyage de l'export, recréation, doublons, commande |

| Point | Où |
| --- | --- |
| La détection des doublons interprète toute erreur comme « pas de doublon » | `ProcessImportJobs.php:188-192` |
| Un travail interrompu reste à l'état « en cours » | |

## 11. Migration

**Rôle.** Faire évoluer le schéma et les données. Ce n'est pas un dossier
unique.

| Mécanisme | Où | Déclenchement |
| --- | --- | --- |
| Migrations de schéma | `migrations/mysql`, 91 versions ; `migrations/sqlite`, 55 versions | au démarrage du conteneur |
| Mises à niveau d'options | `migrations/update/`, cinq fichiers | **à l'ouverture de la page de mise à jour de l'administration** |
| Migrations de données | commandes de console | à la main, pendant une mise à niveau |
| Conversions à la volée | anciens messages convertis à la lecture et par une tâche planifiée | automatique |

Commandes de migration de données :

| Commande | Effet | Garde à activer pendant la fenêtre |
| --- | --- | --- |
| `app:security:migrate-byok` | chiffre les clés des espaces | `BYOK_LEGACY_READ_ENABLED` |
| `app:security:encrypt-option-secrets` | chiffre les secrets des options | `OPTION_SECRET_LEGACY_READ_ENABLED` |
| `app:security:encrypt-model-registry` | chiffre le registre des modèles | `MODEL_REGISTRY_LEGACY_READ_ENABLED` |
| `app:migrate:private-files` | déplace les fichiers vers le stockage privé | |
| `app:storage:migrate` | disque local vers stockage objet, et retour | |
| `scripts/migrate-sqlite-to-mysql.php` | copie une base SQLite vers MySQL | |

Toutes simulent par défaut. Les trois gardes doivent revenir à `false`
aussitôt la migration terminée.

Points de vigilance :

| Point | Où |
| --- | --- |
| **Les migrations MySQL s'exécutent dans l'ordre alphabétique, pas numérique** : `Version2100` passe entre `Version210` et `Version220`. Un nouveau numéro doit aussi se classer correctement comme texte | configuration par défaut de Doctrine Migrations |
| Une migration s'écrit deux fois, une par base ; un test échoue si une entité change sans migration MySQL | `tests/Integration/MySql/SchemaMappingDriftTest` |
| L'installation neuve sur SQLite contient une liste codée en dur des migrations à exécuter : toute nouvelle migration SQLite avec du SQL direct doit y être ajoutée, probable | `Installation/SchemeApi.php:94-126` |
| Les mises à niveau d'options s'exécutent sur une simple visite d'un administrateur et ignorent leurs erreurs | `Shared/Infrastructure/Migrations/MigrationManager.php:28-31` |
| 14 migrations ont un retour arrière vide | |
| Ne jamais lancer `orm:schema-tool:update` : douze tables écrites en SQL direct ne sont pas décrites par les entités | [DATABASE.md](../infrastructure/DATABASE.md) |
| Non testé : mises à niveau d'options, installation neuve sur SQLite, commande de mise à jour, retours arrière | |

## 12. Les constats les plus sérieux

À traiter en priorité par qui reprend le code. Aucun n'est corrigé.

| Constat | Module | Risque |
| --- | --- | --- |
| Un abonnement impayé continue de recevoir ses crédits | Billing | perte de revenu |
| Les crédits d'un espace sont modifiés sans verrou | Billing, Ai | soldes faux sous charge |
| Un écouteur en échec arrête toutes les tâches planifiées suivantes | tous | renouvellements et nettoyages silencieusement arrêtés |
| Les fichiers d'une présentation partagée ignorent le mot de passe ; le mot de passe peut être essayé sans limite | ClientPresentation | fuite de documents de clients |
| L'effacement purge toute table qui porte `workspace_id` | Privacy | suppression non voulue après l'ajout d'une table |
| Les routes du blog répondaient en erreur 500, retirées par C2-38 | Publication | code exposé et non fonctionnel |
| Les tâches du coach ignorent tout objectif au-delà des 25 plus anciens | Progression | fonction vendue non servie |
| L'ordre alphabétique des migrations MySQL | Migration | migration jouée au mauvais moment |
