# Projets : la carte du module

Le module « Dossiers » devient « Projets », un rangement grand public (plan :
document « Projets : le module repensé sur une page blanche », onglet « Plan de
mise en œuvre »). Cette carte est tenue à jour à chaque lot : ce qui existe, ce
qui a été retiré, et les règles à ne pas casser.

## Glossaire produit ↔ code

| À l'écran | Dans le code |
| --- | --- |
| Projet | `WorkFolderEntity` de type `project` à la racine ou sous une équipe |
| Dossier (dans un projet) | `WorkFolderEntity` de type `project` sous un projet |
| Équipe | `WorkFolderEntity` de type `team`, toujours à la racine |
| Personnel | le dossier `project` personnel de chacun (Mes tâches) |
| Workflow | un processus (`ProcessTemplates`, `ProcessRuns`) |

Les noms techniques restent : les renommer obligerait à migrer les données et
casserait l'API des Agents, le MCP et les liens déjà envoyés.

## Règles

- **Un projet ne démarre rien** (Yves, 17/11). Les Agents et les workflows se
  lancent, se suivent et se valident dans le Chat. Un projet ou un dossier ne
  porte aucun bouton qui lance un Agent ou un workflow. Une Routine réglée dans
  le Chat peut se déclencher sur un événement d'un projet, d'un dossier ou d'un
  sous-dossier.
- **Chaque lot retire ce qu'il remplace** : rien n'est gardé « au cas où ».
- Les textes sont écrits en anglais dans le code et traduits à la main dans
  `locale/fr-FR/LC_MESSAGES/messages.po`, puis `php scripts/build-locales.php`.
  Ne jamais lancer `app:locale:extract`.
- Une route ajoutée ou retirée : `php bin/sync-openapi-routes.php --sync`. Le
  script n'enlève pas les chemins disparus : les retirer de `docs/openapi.json`.

## Où une création est rangée

Un seul rangement (lot 2, 18/11) : la colonne `work_folder_id` d'un élément de
la Bibliothèque dit où il est. Les droits (`AccessResourceDescriptorFactory`),
les crédits (`CreditConsumption`) et la page du projet la lisent. Le lien
`WorkFolderLinkEntity` de type `library_item` ou `conversation` la suit, pour
ce qui lit encore les liens (contexte des Agents, kit de marque, Routines
« un document est ajouté »).

- Créer dans un Studio avec un projet choisi : le Studio envoie
  `work_folder_id`, vérifié avant la génération (droit d'ajouter au projet),
  retiré des réglages du modèle, puis `Presentation\Services\ProjectFiling::file()`
  pose la colonne et le lien (`ChatCreationFiler::fileIn()`, le même que le Chat).
- « Ranger dans un projet » (Bibliothèque, Studios, Réunions) : déplacement
  par `POST /access/library_item/{id}/move-preview` puis `/move`, qui dit
  avant qui gagne ou perd l'accès ; `ProjectFiling::moved()` déplace le lien.
- La page d'un projet lit `/library?work_folder=` en plus des liens : une
  conversation ou une création rangée sans lien y apparaît.
- Un Studio s'ouvre avec un projet choisi par `?work_folder_id=`.

## La page d'un projet

Lot 3 (18/11). `templates/app/work-folder.twig` montre trois onglets pour un
dossier `project`. Une équipe n'a plus de page (lot 10) : son adresse
`/app/work-folders/{id}` mène à sa section de la liste (`/app/work-folders#team-{id}`),
où s'ouvre « Gérer l'équipe ».
Le script des onglets est `resources/assets/js/app/project-page.js`
(`projectPage()`, mêlé à `workFolderDetail`), les gabarits sont sous
`resources/views/snippets/project/`.

- **Tout** : les dossiers du projet, puis tout ce qu'il contient, le plus
  récent d'abord : ce qui est rangé (`/library?work_folder=`, conversations et
  documents compris, mémoires exclues), les canvas, puis ce qui est seulement
  lié (sources, assistants, créations rangées ailleurs). Filtres Images, Vidéos,
  Textes, Sons. Glisser une création sur un dossier (ou sur un dossier du fil
  d'Ariane) la range par le déplacement d'accès, avec confirmation si l'accès
  change. « Nouveau » : dossier, page web (import du web), élément déjà dans
  Portia (fenêtre de lien).
- **À faire** : une ligne ajoute une tâche (date et priorité lues dans les
  mots, la tâche est à son auteur) ; les tâches ouvertes par date (en retard,
  aujourd'hui, cette semaine, plus tard, sans date), les faites repliées. La
  fiche de droite édite le reste. Les processus en cours s'y annoncent.
- **À savoir** : « De quoi il s'agit » (le `summary` du projet, modifiable sur
  place) et les notes (`WorkFolderItemEntity`, notes et sorties de l'IA).
- **Créer** : le Chat (`/app/chat?work_folder_id=`), l'Éditeur
  (`/app/editor?folder=`), puis les Studios que la plateforme et le forfait
  ouvrent (`?work_folder_id=`).
- Un dossier dans un projet a la même page : en-tête et « Tout » à lui,
  « À faire » et « À savoir » mènent au projet (`root_project`).
- Le panneau Processus reste, ouvert depuis « À faire » ou le menu « … ».

## La liste des projets

Lot 4 (18/11). `templates/app/work-folders.twig` et `resources/assets/js/app/projects-list.js`
(`projectsList`, enregistré par `workFolderView()`) : « À moi », « Partagés avec moi »,
puis une section par équipe, en cartes (gabarits `snippets/projects/`) ou en lignes
(vue Liste, et toujours sur téléphone). Une carte lit trois créations récentes
(`/library?work_folder=`), leur nombre (`/library/count?work_folder=`) et ses
crédits (`/work-folders/{id}/consumption?period=all`). « Personnel » est masqué (ses
noms : `personalNames()`), ses tâches restent dans Mes tâches. « N créations sans
projet » : `/library/count?work_folder=none`. « Nouveau projet » : un nom, « Pour »
(moi ou une équipe), « De quoi s'agit-il ? » ; « Nouvelle équipe » (propriétaire et
gestionnaires de l'espace, `can_create_team`) puis « Gérer l'équipe » (nom, membres
par la fenêtre « Partager », suppression). La corbeille : `?show=trash`, seul
le haut de ce qui est supprimé s'y montre.

Ce qu'on garde pour un projet va dans « À savoir » : « Garder pour le projet »
d'une réponse du Chat (une note `artifact`) et « Résumer pour le projet » d'une
réunion (une note `note`). Les mots « mémoire du dossier » ont quitté l'écran ;
le code garde ses noms (`memory`, `WorkFolderItemEntity`).

Adresses : `?tab=todo|know|processes`. Les anciennes (`?panel=tasks`, `memory`,
`documents`, `links`, `canvas`, `overview`, `activity`…) mènent à l'onglet qui
a repris leur contenu (`projectTabFromAddress`). Les avis de tâche ouvrent
`?tab=todo`.

## Partager

Lot 5 (18/11). Une seule fenêtre, `snippets/project/share-modal.twig` et
`resources/assets/js/app/project-share.js` (`projectShare`, ouverte par
`openProjectShare({ kind, id, name, project?, team? })`), pour trois cas :

- un projet (« Partager » de l'en-tête) : inviter des membres de l'espace qui
  peuvent voir (`viewer`) ou modifier (`editor`), changer ou retirer un accès
  (« Annuler » dans le message), « Confier à une équipe » (déplacement
  `/access/work_folder/{id}/move`), « Copier le lien » ;
- un dossier (« Partager » dans un dossier) : « Comme le projet » ou « Seulement
  certaines personnes » (décision n° 5, 18/11), et « Inviter à ce dossier
  seulement ». Réservé (`work_folder.restricted`, `Version46880`,
  `PUT /access/work_folder/{id}/restriction`), un dossier arrête ce qui est
  partagé au-dessus de lui : seuls ses propres invités et les propriétaires des
  dossiers au-dessus le voient, ses sous-dossiers et créations compris. La même
  règle dans `AccessDecisionService::decide()`, `AccessQueryScope` (SQL, par la
  profondeur de `work_folder_closure`), `ResourceMoveService::audience()` et
  `WorkFolderLinkAccessService::folderPrincipals()` ; cadenas dans « Tout » ;
- une équipe (« Ajouter des personnes » de « Gérer l'équipe ») : ses membres
  modifient tous ses projets, sans choix de rôle. Les membres ajoutés avant en
  lecture seule passent en `editor` (migration `Version46860`).

Elle lit et écrit `/access/work_folder/{id}` ; le panneau de partage générique
(`snippets/access/share-panel.twig`) reste pour les autres contenus. Une personne
hors de l'espace y est invitée depuis la fenêtre par son propriétaire ou un
gestionnaire : l'invitation promet le projet (`workspace_invitation.promised_access`),
accordé quand elle rejoint (`InvitationAcceptedEvent` → `GrantInvitedAccess`).
Le propriétaire peut transférer la propriété d'un projet ou d'une équipe.

Un dossier partagé seul apparaît dans « Partagés avec moi » : avec `root=1`, la
liste rend le haut de ce que chacun voit (`filterVisibleRoots()`, un dossier dont
le parent n'est pas visible). Sa page n'a que « Tout » (`sharedAlone()`, clé
`nested` de l'API) : son invité ne voit ni le projet au-dessus, ni ses tâches.

## Crédits utilisés

Lot 6 (18/11). Le total de l'en-tête d'un projet (« 380 crédits utilisés ») ouvre
la fenêtre `snippets/project/consumption-modal.twig` : le rapport de
`consumption.js` (`consumptionReport`, celui de la page de l'espace) sur
`/work-folders/{projet}/consumption`, sous-dossiers et conversations compris.
Périodes « 30 jours » (`days30`), « Ce mois » (`month`), « Depuis le début »
(`all`) ; sortes regroupées comme on les dit (`kindGroups()` : images, vidéos,
textes et conversations, voix et musique, Agents et Routines) ; par personne
pour le propriétaire du projet, celui de l'espace et les administrateurs
(décision 4) ; par mois (`by_month` de `CreditConsumption::summary()`) ;
« Télécharger le détail » (`?format=csv`). Le panneau Détails ne garde ce
rapport que pour une équipe.

## Gestes pratiques

Lot 7 (18/11). `resources/assets/js/app/palette.js` et `snippets/palette.twig`
(montée par `layouts/main.twig`) : ⌘K sur toutes les pages, et « Rechercher »
en haut de la barre latérale (téléphone compris), ouvrent la palette :
projets (`/work-folders?query=`, sans mot les plus récents), créations et
conversations (`/search`, sans `limit` : l'API le type en nombre), actions
(« Nouveau projet », et sur la page d'un projet ce que son menu « Créer »
propose, lu dans `#palette-project`). ↑↓ pour choisir, ↵ pour ouvrir. La barre
latérale montre les 4 projets récents (`navProjects`), l'accueil les 6
(« Projets récents »), « Personnel » à part (`recentProjects()`). Le menu
« Créer » a ses touches (D, T, I, V, O, M) quand il est ouvert ; N ouvre
« Nouveau projet » sur la liste. « Nouveau › Des créations déjà faites » de
« Tout » (`project-picker.js`, `snippets/project/picker-modal.twig`) range
plusieurs créations d'un coup (`/library?work_folder=none`, ou toutes), après
une phrase sur qui gagne ou perd l'accès.

## Style du projet

Lot 8 (18/11). Le style d'un projet est son kit de marque
(`WorkFolderBrandKit`, colonne `client_brand_kit`, posé sur le projet ; ses
dossiers lisent celui du projet). « À savoir » le montre (logo, couleurs, ton) ;
« Modifier le style » (`snippets/project/style-modal.twig`, état et méthodes
dans `work-folder.js` : `openStyle`, `uploadLogo`, `saveStyle`) l'édite, avec
« Plus de réglages » pour ce qu'un Agent suit aussi (polices, signature,
mentions légales, consignes, fichiers du kit, modèles entraînés). Le logo
importé passe par `POST /library/images` avec `work_folder_id` : rangé dans le
projet, il devient un fichier du kit au rôle `logo`.

Une règle partout : le style ne s'ajoute qu'à ce qui est créé avec « Avec le
style du projet » allumé, éteint à chaque visite.

| Où | Interrupteur | Ce qui part | Ce qui l'applique |
| --- | --- | --- | --- |
| Menu « Créer » | `snippets/project/style-switch.twig` (`withStyle`) | `&project_style=1` sur les liens | Studio, Chat ou Éditeur ouverts |
| Studios image et vidéo | ligne « Style du projet » du menu « + » de la barre, `snippets/studio-plus-menu.twig` (`$store.studioProject.withStyle`, #648) | `project_style` ; en image, le logo en image de référence si le modèle en prend (`projectStyleLogo()`) | `ProjectFiling::styledPrompt()` → `WorkFolderBrandKit::forPicture()` |
| Chat | même puce (`withProjectStyle`) | `project_style` → méta `project_style` du message | `WorkFolderContext::getSystemInstructions($message)` → `WorkFolderBrandKit::forWriting()` ; Agents : `AgentToolProvider` joint le kit |
| Éditeur | ouvert depuis « Créer » | `project_style` → méta du document | `DocumentInstructions` ; son Chat démarre allumé (`projectStyleOn`) |

`readProjectStyle()` (`studio-project.js`) lit le style d'un projet, ou celui
du projet au-dessus d'un dossier, pour les Studios et le Chat.

## Préparer avec l'IA

Lot 9 (19/11). « Préparer le projet avec l'IA » dans « Nouveau projet »
(maquette « Nouveau projet »), allumé quand il est proposé, avec son prix à
côté. Le prix est `ProjectPreparation::price()` : le plus qu'une réponse peut
coûter (`INPUT_TOKENS` lus, `OUTPUT_TOKENS` écrits au plus, au tarif du modèle
utilitaire `option.features.titler.model`), arrondi au crédit au-dessus, posé
par `WorkFoldersView` (`preparation_credits`, absent quand le forfait n'a pas ce
modèle). Une fois le projet créé, `POST /work-folders/{id}/preparation` met
dans le projet de 3 à 6 tâches (`CreateWorkFolderTaskRequestHandler::make()`,
comme « À faire ») et un premier texte (document rangé par
`ProjectFiling::file()`, qui porte le prix : le projet le compte dans ses
crédits) ; puis il débite exactement ce prix (`UtilityModelJson::quote()` ne
débite rien, `debit()` débite le prix). Une réponse sans texte ou illisible ne
coûte rien. La même fenêtre liste alors ce qui a été mis, coché ; « Ouvrir le
projet » retire ce qui est décoché (la tâche, ou le texte à la corbeille, où il
reste compté) et ouvre le projet. La fenêtre ne se ferme pas entre les deux.

## Les workflows dans le Chat (lot 11)

Règle d'Yves (17/11) : un projet ne lance rien, tout se lance, se suit et se valide dans le Chat (écrans 19 à 21 de
la maquette).

- 11.1 (19/11) : l'outil du Chat `workflow` (`AgentWork\Infrastructure\Chat\WorkflowTool`, offert par
  `WorkflowToolProvider` dans toute conversation) liste les workflows publiés que la personne peut lancer avec
  leurs questions de lancement, lance dans le projet de la conversation (mêmes droits que la page du projet), dit où
  en sont les workflows du projet et arrête un workflow. Le workflow retient sa conversation
  (`conversation_id` dans le `process_run`). La conversation montre sa carte (`snippets/chat/workflow-card.twig`,
  `workflowCard()`), relue toutes les 20 s tant qu'il avance, avec « … › Arrêter ».
- Le composant d'un workflow en cours (`folderProcesses`, ses étapes, leurs libellés et leurs gestes) vit dans
  `resources/assets/js/app/process-runs.js`, partagé par le panneau Processus du projet et la carte du Chat.
- 11.2 (19/11) : « À vous » sous la carte du workflow, une case par étape qui attend la personne qui lit
  (`actionable()`) : choisir, répartir, désigner, répondre aux questions, sauter une étape facultative, noter la
  réponse du client, approuver ou refuser avec un mot. Ces gestes vivent dans `snippets/process-step-actions.twig`,
  partagé avec le panneau. Une approbation qui porte un e-mail le montre à corriger, et « Envoyer » l'envoie avant
  d'approuver : la liste des workflows d'un projet porte cet e-mail sur l'étape, pour la seule personne qu'elle
  attend (`ProcessRuns::ofFolder($folder, $viewer)`).
- 11.3 (19/11) : l'accueil du Chat (`snippets/chat/home.twig`, écran 20) remplace l'accueil habituel dès que
  quelque chose attend ou avance : « Bonjour … », « À vous » (les décisions de « Mes tâches » : étape de workflow,
  accord d'Agent, choix, désignation, réglés sur place ; un e-mail à relire, une répartition, une question ouvrent
  leur conversation ou leur projet ; la réponse d'un client à noter), « En cours » avec la barre d'avancement, et
  « Lancer « … » » / « Créer un workflow » qui écrivent la demande. Le magasin `$store.waiting` (`chat-home.js`)
  lit `/work-folder-tasks/mine` et `GET /processes/runs/mine` (`ProcessRuns::mine()`), et fait le chiffre sur
  « Chat » dans la barre latérale.
- 11.4 (19/11) : le projet ne lance plus rien (écran 21). « À faire » dit « Le workflow … avance dans le Chat · n sur
  N · Voir la conversation » ; une étape à répondre d'un workflow qu'on a lancé porte « Répondre dans le Chat ». Un
  workflow lancé sans conversation (une Routine, un événement du projet, l'API) ouvre la sienne dans son projet, au
  nom de celui pour qui il tourne (`WorkflowThread`) ; celui qui en suit un autre poste sa carte dans la même. « Ajouter
  une étape avant » et « Demander cette étape » passent dans la carte (au survol d'une étape à venir,
  `snippets/process-step-plan.twig`). La route `POST /work-folders/{id}/processes` reste pour l'API et les tests.
- Suite (20/11, décisions d'Yves) : un seul mot à l'écran, « Processus » (« process » en anglais), dans le Chat, son
  accueil, la carte, « À faire » et le titre de la conversation qu'un processus ouvre ; l'outil du Chat garde sa clé
  `workflow` mais dit au modèle de ne jamais écrire « workflow ». Celui qui n'a pas lancé un processus le suit dans
  une conversation à lui : `GET /app/processes/runs/{id}/chat` (`ProcessRunChatView`, `ProcessRuns::threadFor()`)
  l'ouvre la première fois avec la carte et la garde (ligne `agent_work_record` de sorte `process_thread`, à côté
  du run, jamais dedans) ; l'accueil du Chat, « À faire » et « Répondre dans le Chat » y mènent (`runChatHref()` de
  `process-runs.js`). L'accueil ne suggère « Lancer « … » » que pour un processus que la personne peut lancer
  (`ProcessRuns::mayOffer()`, `ProcessSteps::names()`).
- Suite (22/11, décision d'Yves) : « À faire » montre une ligne par Agent au travail sur le projet, pour tous ceux
  qui lisent le projet : « L'Agent … travaille sur ce projet · n sur N · Voir la conversation », le décompte seulement s'il a écrit un plan (`MissionPlans::working()`,
  renvoyé par `GET /api/work-folders/{id}/processes` sous `agents`) ; son plan reste dans le Chat. Un Agent qu'un
  processus a lancé n'a pas la sienne : celle du processus suffit. `GET /app/agents/works/{id}/chat`
  (`AgentWorkChatView`) ramène celui qui l'a lancé à sa conversation ; les autres à une conversation à eux, dans le
  projet, où le Chat dit où en est l'Agent (ligne `agent_thread`), redit quand le plan a bougé.

## Retiré

| Lot | Quoi | Restes en base |
| --- | --- | --- |
| 0 (17/11, #405) | Code déjà mort : fonctions jamais appelées, « Travailler dans le Chat », l'outil « dessin de processus », 3 faux chemins d'API | aucun |
| 1 (18/11) | Type de dossier `client` : un ancien client devient un projet (migration `Version46840`), un projet à la racine ou dans une équipe est un Projet (`WorkFolderEntity::getRootProject()`, `isProjet()`, clé `root_project` de l'API au lieu de `root_client`). Le profil (`client_profile`, kit de marque) appartient au Projet ; les champs Activité, Site web et Besoin principal quittent les écrans. Workflows : « quand un dossier client est créé » se lit « quand un projet est créé » (`folder_type` `top`, `ProcessTemplates::folderType()`), sans réécrire les workflows enregistrés | colonnes `client_website`, `client_industry`, `client_primary_need` (plus affichées) |
| 1 (18/11) | Accès aux présentations client : bouton « Présenter » d'un dossier, « Présenter au client » de l'Éditeur, bloc « Présentation client » des workflows (menu, balises, guides de l'IA), choix de Routine « le client approuve / demande des changements », routes `POST /work-folders/{id}/presentations` et `POST /editor/documents/{id}/present`, chemin `/api/presentations` des Agents. Le module `ClientPresentation` reste : les présentations déjà envoyées et leurs pages publiques `/p/…` s'ouvrent toujours | tables `client_presentation*` ; blocs `present` des workflows enregistrés, encore lus |
| 1 (18/11) | Budget mensuel d'un dossier : champ de la fiche, barre du suivi et de la consommation, alerte à 80 % et 100 % (`CheckFolderBudgets`, e-mail `folder-budget`) | colonne `work_folder.monthly_credit_budget`, lignes `agent_work_record` `folder_budget_alert`, notifications `budget` |
| 1 (18/11) | Contacts d'un dossier client : section de la page, panneau Détails, aperçu de la liste, fenêtres, routes `/work-folders/{id}/contacts`, blocs `client_contact` du contexte de l'IA, choix d'un contact pour envoyer une présentation (on tape le nom et l'adresse) | table `work_folder_contact`, colonne `client_presentation_recipient.contact_id` (plus lue) |
| 1 (18/11) | Création d'un dossier client par l'IA : bouton « Créer avec l'IA », assistant en trois étapes, routes `/work-systems` et `/work-systems/drafts`, outil d'Agent `fill_work_folder` (un Agent enregistré avec lui ne l'a simplement plus). Le modèle utilitaire qui répond en JSON reste, pour dessiner un workflow d'une phrase : `Presentation\Services\UtilityModelJson` | aucun |
| 2 (18/11) | « Lier à un dossier » des 13 écrans (Bibliothèque, têtes des Studios, menu des créations, Réunions) : un lien sans colonne, qui ne comptait ni les crédits ni les droits. Remplacé par « Ranger dans un projet ». La fenêtre de lien propre aux Réunions (liste native) | liens `library_item` déjà posés sans colonne (lus comme avant) |
| 4 (18/11) | Ancienne liste des dossiers : vue arbre, filtres « À traiter / Récents / Partagés », type, colonnes processus et tâches, aperçu dans le panneau Détails (`details/work-folder-preview.twig`), fenêtre « Nouveau dossier » avec liste native du parent | aucun |
| 3 (18/11) | Ancienne page d'un projet : vue d'ensemble, onglets Contenus (documents, canvas, mémoire, liens) et Activité, liste des tâches avec filtres « Encore ouvertes / En attente / Faites », « Les miennes », la saisie détaillée (responsable, dates, priorité, élément joint) et « Monter / Descendre ». Le second chemin de chargement de la page et son interrupteur `WORK_FOLDER_OVERVIEW_ENABLED`. L'ancien élément « tâche » des notes : devient une note (migration `Version46850`) | colonne `sort_order` des tâches (plus modifiée depuis la page) ; colonnes `is_done` et `due_at` des notes (plus remplies) |
| 8 (18/11) | Le kit de marque dans « Modifier le contexte » (il passe dans « Modifier le style ») ; le kit suivi d'office par l'Éditeur et les Agents (il ne l'est plus qu'avec « Avec le style du projet ») | documents créés avant le lot 8 dans un projet : sans méta `project_style`, ils ne suivent plus le kit |
| 1 (18/11) | Statuts des dossiers et vue en colonnes : pastille, « Parcours du client », menu et fenêtre des statuts, export du tableau, charge de travail, réglage « statut du dossier » des workflows, geste d'Agent `folder_set_stage`, routes `/work-folders/stages`, `/work-folders/statuses`, `/work-folders/{id}/stage` | lignes `agent_work_record` de sortes `folder_stage` et `folder_status_list` ; champs `stage` dans les workflows enregistrés, ignorés à la lecture |
| 10 (19/11) | Page d'une équipe : en-tête, membres, onglets, vue d'ensemble et suivi (`snippets/tracking.twig`, route `GET /work-folders/{id}/tracking`), documents, liens et catégories de liens. L'adresse d'une équipe mène à sa section de la liste ; fil d'Ariane, recherche, récents et palette y renvoient. Site web, activité et besoin principal ne sont plus lus ni pré-remplis dans le contexte | colonnes `client_website`, `client_industry`, `client_primary_need` (plus lues) |
| 10 (19/11) | API « Works » des dossiers, jamais routée depuis les tâches : gestionnaires, entité, dépôt, ressource, export RGPD (migration `Version46890`) | aucun : table `work_folder_work` supprimée |
| 10 (19/11) | Nom « veille » des Routines dans le code : `RoutinesView`, `routines.twig/.js/.css`, `routinesApp` ; `/app/veille` renvoie toujours à `/app/routines`. Les tables de l'ancienne veille (`watch` et ses neuf tables) et le dossier d'une veille web (relation, rangement d'une page changée, `filterByFolder`) partent (migration `Version46900`) | aucun : tables `watch*` et colonne `web_monitor.folder_id` supprimées ; le migrateur `LegacyWebMonitorMigrator` reste pour les anciennes migrations |
| 10 (19/11) | Lien d'une présentation rangée dans un projet : il menait à `/app/work-folders/{dossier}/presentations/{id}`, jamais routée ; il mène à `/app/presentations/{id}` | aucun |
| suite (19/11) | Liens posés tout seuls par l'Éditeur (média, voix, réunion créés dans un document) et par le Visual Studio (« Enregistrer dans la bibliothèque ») : ils rangent maintenant, comme « Ranger » (`fileInProject()` de `studio-project.js` : aperçu puis déplacement). Une page web importée garde ce qu'elle a coûté à lire et à indexer (`WebIngestionPageService`), et compte dans les crédits de son projet (`CreditConsumption`, sorte `source`). « Déplacer » d'un projet ne propose que Moi ou une équipe | aucun |
| 11.4 (19/11) | Le panneau Processus d'un projet (`snippets/processes.twig`, son onglet, son entrée « … », l'adresse `?tab=processes` qui mène à « À faire »), son formulaire de lancement, ses blocs « Attentes » et « Plans » des Agents (`MissionWaits::ofFolder`, `MissionPlans::ofFolder`) et les workflows finis ou arrêtés repliés ; ce que la liste des workflows d'un projet n'envoie plus (processus lançables, attentes, plans) | aucun |

| suite (20/11) | Le chat latéral de la page Processus (retiré le 16/11, il s'ouvrait encore et promettait « Redessiner ») | aucun |
| suite (20/11) | Les trois champs des anciens dossiers client (secteur, site web, besoin principal) : l'IA et les Agents ne les lisent plus, l'API ne les écrit plus ; leur texte rejoint le résumé du projet (« Bon à savoir »), que l'IA lit (migration `Version46910`). Avec eux partent le budget mensuel d'un dossier, les contacts d'un dossier et le lien d'un destinataire de présentation à un contact, et les lignes des statuts et des alertes de budget | aucun : colonnes `client_website`, `client_industry`, `client_primary_need`, `monthly_credit_budget`, table `work_folder_contact` et colonne `client_presentation_recipient.contact_id` supprimées (sous SQLite, `contact_id` reste vide : une clé étrangère la tient) |

## Encore là, en attendant leur lot

- Les colonnes `is_done` et `due_at` des notes (`work_folder_item`) : plus remplies depuis le lot 3, encore lues par
  l'API des éléments (plus par les présentations depuis le 22/11).

## Présentation de projet (22/11, décisions d'Yves)

Le module `ClientPresentation` est gardé et adapté pour présenter un Projet :
- « Créer → Présentation » (touche P), pour qui peut modifier le projet, mène à `GET /app/presentations/new?folder=`
  (`PresentationStartView`, `templates/app/presentation-start.twig`, `presentationStart` de `work-folder.js`) : on
  choisit le but, « Faire le point », « Montrer nos créations », « Faire une proposition » ou « Page blanche ».
- `POST /api/work-folders/{id}/presentations` (`goal`) crée la présentation, son lien `client_presentation` dans le
  projet (elle apparaît dans « Tout ») et son 1er jet : `PresentationDraft` donne à l'IA le résumé, les tâches et les
  créations du projet, numérotées `[[M1]]`… ; chaque repère devient le bloc média de la création. Modèle : le premier
  modèle de texte de l'espace, comme l'IA des éditeurs ; crédits débités de l'espace. Sans IA (modèle, crédits), le
  modèle du but s'ouvre, et la présentation le dit (`?draft=template`).
- La présentation lit aussi les créations rangées dans le projet sans lien (`ClientPresentationAssetProvider`,
  droit de lecture de chacune), plus `is_done`/`due_at`.
- Forme : une page qui défile (pas de diapositives). Envoi direct, sans relecture interne. Textes : « la personne à
  qui vous présentez » au lieu de « client » / « contacts » ; trois modèles au lieu de cinq.
- Pas repris : le bloc « Présentation » des Processus et le déclencheur de Routine sur une validation.

## Tests à lancer

- `npx vitest run`
- `php vendor/bin/phpunit tests/Unit` (échecs connus sous Windows : liens
  symboliques, scripts de sauvegarde et de livraison)
- `tests/e2e/processes.spec.ts` pour les workflows
