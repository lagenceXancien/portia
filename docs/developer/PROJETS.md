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
| 1 (18/11) | Statuts des dossiers et vue en colonnes : pastille, « Parcours du client », menu et fenêtre des statuts, export du tableau, charge de travail, réglage « statut du dossier » des workflows, geste d'Agent `folder_set_stage`, routes `/work-folders/stages`, `/work-folders/statuses`, `/work-folders/{id}/stage` | lignes `agent_work_record` de sortes `folder_stage` et `folder_status_list` ; champs `stage` dans les workflows enregistrés, ignorés à la lecture |

## Encore là, en attendant leur lot

- Les liens posés tout seuls par l'Éditeur (média créé dans un document) et
  par le Visual Studio (« Enregistrer dans la bibliothèque ») : ils lient sans
  ranger. Le canvas lui-même est rangé dans son projet.
- « Lier » depuis la page d'un dossier (sources, assistants, modèles…) : avec
  la nouvelle page du projet (lot 3).
- L'onglet Processus d'un dossier : il part quand le Chat porte les gestes des
  workflows (lancer, remplir, répartir, noter une réponse, passer ou ajouter
  une étape, arrêter).
- Le module `ClientPresentation` lui-même (éditeur des présentations existantes,
  pages publiques, revues) : avec la migration de données du lot 10.

## Tests à lancer

- `npx vitest run`
- `php vendor/bin/phpunit tests/Unit` (échecs connus sous Windows : liens
  symboliques, scripts de sauvegarde et de livraison)
- `tests/e2e/processes.spec.ts` pour les workflows
