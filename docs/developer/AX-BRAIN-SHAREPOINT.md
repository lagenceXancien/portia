# AX Brain et SharePoint

Chaque client relie son propre SharePoint. Portia reprend son rangement,
respecte ses droits et y range le travail fait dans Portia, sans rien
copier. Cadrage d'Yves du 26/10/2026, huit lots, une PR par lot. Il
remplace la PR #41 (import d'arborescence par fichier JSON), mise en pause
le même jour ; son moteur est repris au lot 3.

## Les deux interrupteurs

| Interrupteur | Qui | Où | Ce qu'il dit |
| --- | --- | --- | --- |
| SharePoint | l'administration | Paramètres › Microsoft Entra & SharePoint, option `microsoft.graph.is_enabled` | la plateforme autorise SharePoint |
| AX Brain | le propriétaire de l'espace | AX Brain › Réglages, connexion RAG de l'espace (`PUT /api/workspaces/{id}/rag`) | l'espace s'en sert |

`Rag/Application/Services/AxBrainSwitch` lit les deux. `platform()` tient
aussi compte du module AX Brain installé et de la politique de connaissance
(`WorkspaceKnowledgePolicyService` : désactivation globale, plan sans
l'outil). `ViewMiddleware` pose `ax_brain` dans chaque vue de
l'application : `platform`, `reason`, `workspace`, `active`. Les gabarits
masquent les écrans et boutons SharePoint quand `active` est faux :
l'entrée « SharePoint » du menu d'ajout de Sources, le sélecteur et la
section des sources SharePoint. À leur place, une carte dit pourquoi et
mène aux réglages.

## La page AX Brain › Réglages (lot 1)

| Objet | Où |
| --- | --- |
| Page `/app/workspace/ax-brain`, propriétaire seulement | `RequestHandlers/App/Workspace/AxBrainSettingsView`, gabarit `templates/app/workspace/ax-brain.twig`, script `resources/assets/js/app/ax-brain.js` |
| Ancienne page `/app/workspace/microsoft` | redirige vers la nouvelle en gardant la chaîne de requête : les retours Microsoft (`?error=…`, `?microsoft=…`) arrivent au bon endroit |
| Connexion de l'organisation | `snippets/workspace/microsoft-connection.twig`, l'ancienne page telle quelle |
| API `GET /api/workspaces/{id}/microsoft/ax-brain` | `RequestHandlers/Api/Microsoft/ReadAxBrainOverviewRequestHandler`, assemblée par `Microsoft/Application/Governance/AxBrainOverview` |
| État d'un site en un mot | `Microsoft/Application/Governance/AxBrainSiteStates` |

La page a trois parties : l'interrupteur de l'espace (ou la raison pour
laquelle la plateforme ne le permet pas), la connexion Microsoft, et les
sites SharePoint. Chaque site porte un état :

| État | Règle |
| --- | --- |
| `waiting_consent` | un des « grants » du site, Delegated ou Service, n'est pas `verified` : absent, en attente ou révoqué. `missing` nomme les apps |
| `read_only` | les deux lectures vérifiées, pas d'écriture demandée |
| `ready` | la lecture vérifiée et le grant Delegated en écriture vérifié |
| `error` | organisation plus active, ou site `stale`, `suspended`, `revoked`, `deleted` ; `reason` reprend la raison de santé du site |

Rien n'est demandé à Microsoft pour calculer l'état : il vient des grants
enregistrés. Les actions appellent les routes existantes :

- **Vérifier maintenant** rejoue `POST …/grants/{id}/test` sur chaque grant
  non vérifié. Un grant en écriture demande d'abord confirmation
  (`confirmation: VERIFY_WRITE`), car la preuve crée puis supprime un
  dossier vide à la racine du site.
- **Demander l'accès en écriture** appelle `POST …/grants/{id}/enable-write`
  (`confirmation: ENABLE_DELEGATED_WRITE`) : le grant Delegated passe en
  `write`, état `pending`, et le site revient en attente de l'accord.
- **Copier les instructions** compose, comme le sélecteur de Sources, les
  commandes PnP PowerShell pour l'administrateur Microsoft, en lecture ou en
  écriture selon le besoin.

## Plusieurs bibliothèques par site (lot 2)

Un site SharePoint a souvent plusieurs bibliothèques de documents. Le
propriétaire suit celles qu'il veut, depuis le sélecteur de Sources :
les bibliothèques suivies s'affichent en tête de l'étape « Documents »,
on en parcourt une à la fois, on en ajoute une autre, on cesse d'en
suivre une.

| Objet | Où |
| --- | --- |
| Unicité : du site au couple site + bibliothèque | `migrations/*/Version46850`, contrainte `UNIQ_SP_DRIVE_SITE_DRIVE` sur `sharepoint_drive_selection` |
| Suivre une bibliothèque, sans doublon | `PUT …/sites/{id}/drive`, `SharePointConnectionService::selectDrive()` rend la sélection existante si la bibliothèque est déjà suivie |
| Cesser de suivre | `DELETE …/sites/{id}/drives/{drive}`, `SharePointConnectionService::unselectDrive()` ; 409 `LIBRARY_IN_USE` tant qu'un dossier de l'espace y est lié |
| Les listes | `SharePointDriveSelectionRepositoryInterface::listForWorkspaceSite()` ; les API `/microsoft` et `/sources/sharepoint` rendent `drives`, et gardent `drive` (la première) pour les anciens lecteurs |

Une liaison de dossier référence sa bibliothèque : la retirer emporterait
les documents du dossier. D'où le refus tant qu'une liaison existe.

## Associer l'arborescence (lot 3)

Le propriétaire ouvre `/app/workspace/ax-brain/tree?drive=<bibliothèque>`
depuis la page AX Brain (un bouton par bibliothèque suivie d'un site prêt
ou en lecture seule). Portia lit les dossiers de la bibliothèque, le
propriétaire dit ce qu'est chaque niveau, fait ses exceptions dossier par
dossier, ignore des branches, voit l'aperçu, puis valide. Rien n'est copié :
chaque dossier est relié à son dossier SharePoint sans ses sous-dossiers.

| Objet | Où |
| --- | --- |
| Page, propriétaire seulement | `RequestHandlers/App/Workspace/AxBrainTreeView`, gabarit `templates/app/workspace/ax-brain-tree.twig`, script `resources/assets/js/app/ax-brain-tree.js` |
| Lire les dossiers | `GET …/drives/{id}/tree?depth=3` (1 à 5 niveaux), `Microsoft/Application/TreeImport/SharePointTreeReader` : dossiers seulement, pages Graph suivies, 500 dossiers au plus (`truncated`) |
| Le choix de l'écran | `TreeChoice` : `levels` (type de chaque niveau, la dernière règle vaut en dessous), `overrides` par id de dossier (type ou `ignore`) ; `TreeChoiceApplier` en fait un `TreeDefinition` |
| Aperçu | `POST …/drives/{id}/tree/preview` avec le choix : rapport sans rien écrire |
| Création et liaison | `POST …/drives/{id}/tree/apply` avec le choix et `confirmation: CREATE_AND_BIND` |
| Le moteur, repris de la PR #41 | `TreeFolderResolver` (dossier trouvé par parent et nom sans casse, jamais renommé ni retypé), `TreeBindingPlanner` (liaison gardée, refusée si un autre dossier importe déjà le chemin, sinon faite), `WorkFolderTreeImporter` (parents d'abord, placement vérifié : une équipe en tête, un client en tête ou dans une équipe) |
| SharePoint | `SharePointTreeTargets` ouvre la bibliothèque avec l'identité Microsoft de la personne (`409 DELEGATED_IDENTITY_REQUIRED` sinon, `409 SITE_UNAVAILABLE` si le site n'est pas actif) ; `GraphSharePointTreeGateway` lie par `SharePointConnectionService::bind()` sans sous-dossiers |

Chaque ligne du rapport porte un état de dossier (`exists`, `to create`,
`created`, `error`) et un état de liaison (`already bound`, `to bind`,
`bound`, `blocked`, `error`). Une ligne en erreur n'arrête pas les autres ;
rien n'est créé sous un dossier refusé. L'arbre est relu à chaque passage :
ce qui existe n'est pas recréé, et un dossier apparu dans SharePoint depuis
se présente « à créer ». Le choix se fait par id de dossier, il survit à un
renommage.

## Les fichiers en direct dans le dossier (lot 5)

L'onglet Documents d'un dossier relié montre les fichiers de son dossier
SharePoint en direct : nom, dernière personne à l'avoir modifié, date,
taille, ouverture dans SharePoint (qui affiche l'aperçu Office). On
descend dans les sous-dossiers, on remonte par le fil d'Ariane. Rien n'est
copié ; les pages écrites dans Portia restent listées en dessous.

| Objet | Où |
| --- | --- |
| La liaison d'un dossier, et si la personne a relié son compte Microsoft | `GET …/microsoft/work-folders/{id}/binding`, `RequestHandlers/Api/Microsoft/ReadWorkFolderBindingRequestHandler` |
| Les fichiers | `GET …/bindings/{id}/children` (existant), qui rend maintenant `modified_by` et `mime_type` ; `SharePointItem::$modifiedBy` vient de `lastModifiedBy.user.displayName` |
| Ouverture | `GET …/bindings/{id}/items/{item}/open` (existant), redirection vers SharePoint |
| Écran | `templates/app/work-folder.twig`, bloc « SharePoint » de l'onglet Documents ; `work-folder.js` (`fetchSharePointBinding`, `browseSharePoint`) ; l'option `axBrainActive` vient de `ax_brain.active` |

Les fichiers sont lus avec l'identité Microsoft de la personne : sans
compte relié, le bloc le dit et renvoie vers AX Brain ; si SharePoint
refuse le dossier, le bloc le dit aussi. C'est déjà la règle du lot 4 pour
les fichiers ; le lot 4 l'étend à la visibilité du dossier lui-même.

## Ranger dans SharePoint (lot 6)

Un bouton **Ranger dans SharePoint** dans le menu « … » des Studios (image,
vidéo, voix, musique), de l'éditeur (la page part en Word), du montage (le
film fini) et des listes de la Bibliothèque. Le fichier arrive dans le
dossier SharePoint relié au dossier de travail de l'élément ; un élément
sans dossier demande dans quel dossier relié aller. Un fichier du même nom
devient une nouvelle version. SharePoint répond avec les droits de la
personne : refus affiché, jamais contourné.

| Objet | Où |
| --- | --- |
| L'envoi | `POST …/microsoft/library/{item}/file` (`work_folder_id` facultatif, `idempotency_key`), `RequestHandlers/Api/Microsoft/FileLibraryItemRequestHandler` → 202 avec l'opération ; l'écran suit `GET …/writes/{id}` |
| Les dossiers possibles | `GET …/microsoft/filing-targets` : les dossiers reliés que la personne peut modifier |
| Le service | `Microsoft/Application/Write/SharePointFiling` (liaison, identité Microsoft, source, envoi), `LibraryItemFiling` (fichier de sortie d'un Studio ; page de l'éditeur → `DocxGenerator`), `SharePointFileSource` |
| L'écriture | `SharePointWriteService::file()` : sans jeton de confirmation (l'écran a confirmé), à la racine du dossier relié, `SharePointWriteConflict::REPLACE` ; l'adaptateur Graph omet `If-None-Match` et passe `conflictBehavior=replace` |
| Un dossier créé sous un dossier relié | `SharePointFolderMirror`, appelé par `CreateWorkFolderRequestHandler` quand AX Brain est actif : création dans SharePoint (`mirrorFolder`, conflit = dossier existant retrouvé par son nom), puis liaison sans sous-dossiers ; la réponse porte `sharepoint: {state: bound|skipped}` |
| Agents et Routines | inchangés : ils rangent au nom du créateur (`MissionSharePoint`, propriétaire de la mission). Quand son accord Microsoft a expiré, l'étape s'arrête sur `microsoft_reconnect_required` au lieu d'un résultat incertain |
| Écran | `resources/assets/js/app/sharepoint-filing.js` (`window.fileIntoSharePoint`, modale `sharepoint-filing` montée par `layouts/main.twig` quand `ax_brain.active`) |

Les types envoyés : ce que font les Studios (png, jpg, webp, gif, mp4,
webm, mov, mp3, wav, m4a, ogg) et les documents (docx, pdf, md, txt). Les
envois approuvés des Agents gardent le comportement « refuser si le nom
existe ».

## Suivre les changements de SharePoint (lot 7)

Portia demande régulièrement à SharePoint ce qu'il est advenu de chaque
dossier relié, avec l'application Service (aucune session nécessaire).
Rien n'est supprimé ni renommé dans SharePoint, jamais.

| Ce que SharePoint a fait | Ce que Portia fait |
| --- | --- |
| Renommé le dossier | le dossier de l'espace prend le nouveau nom ; le chemin affiché suit |
| Déplacé le dossier sous un autre dossier relié | le dossier de l'espace passe sous le dossier correspondant, si le placement le permet (une équipe reste en tête, un client en tête ou dans une équipe) ; la table de fermeture est reconstruite |
| Déplacé le dossier ailleurs | seul le chemin affiché change ; le dossier reste à sa place |
| Supprimé le dossier (404), ou ce n'est plus un dossier | la liaison passe en `deleted` ou `stale` ; l'onglet Documents dit « introuvable dans SharePoint » et le propriétaire **vérifie à nouveau** (`POST …/bindings/{id}/revalidate`) ou **détache** (`DELETE …/bindings/{id}`) |
| Créé un nouveau dossier | il apparaît « à créer » à la prochaine passe de l'écran d'association (lot 3) |

| Objet | Où |
| --- | --- |
| Le service | `Microsoft/Application/SharePoint/SharePointBindingFollower` : `followBatch(limit, âge minimal)`, `follow(binding)` → `unchanged`, `renamed`, `moved`, `relocated`, `missing`, `skipped` ; journal `microsoft.sharepoint.binding_<résultat>` |
| Quand | `Infrastructure/Listeners/FollowSharePointChanges` à chaque tic du cron, `SHAREPOINT_FOLLOW_BATCH` liaisons (50 par défaut), chacune au plus une fois par heure ; `php bin/console app:sharepoint:follow [--limit=200] [--all]` pour la recette |
| La mémoire | colonne `sharepoint_binding.last_followed_at` (migration `Version46860`), `SharePointBindingRepositoryInterface::listToFollow()` et `findActiveForDriveItem()` |

Le renommage se détecte par rapport au dernier segment du chemin relié, pas
au nom du dossier Portia : renommer un dossier dans Portia ne le fait pas
revenir en arrière. Le déplacement se détecte par le parent SharePoint,
comparé à la liaison du dossier parent dans Portia.

## Les droits SharePoint décident (lot 4)

Un dossier relié n'est visible que pour ceux qui peuvent l'ouvrir dans
SharePoint, avec leur propre compte Microsoft. Tout ce qu'il contient dans
Portia suit la même règle. Un membre sans compte Microsoft relié ne voit
pas les dossiers reliés. Un dossier non relié garde le partage Portia.
Quand AX Brain est coupé pour l'espace, rien n'est caché.

| Objet | Où |
| --- | --- |
| La question à SharePoint | `Microsoft/Application/Governance/SharePointFolderGate` : `decision(personne, liaison)` = `allow`, `deny`, `unknown` ; identité Microsoft de la personne, puis `itemWithinRoot` sur le dossier relié (403/404 = refus) |
| La mémoire | PSR-16 (cache de fichiers), clé par espace, liaison et personne ; durée `SHAREPOINT_ACCESS_CACHE_TTL_SECONDS` (15 min), 30 s pour une réponse incertaine ; au plus `SHAREPOINT_FOLDER_ACCESS_BUDGET` questions vives par requête (40), au-delà la réponse est inconnue et le dossier reste caché jusqu'à la prochaine requête |
| Préparer les réponses | `Infrastructure/Listeners/WarmSharePointFolderAccess` à chaque tic du cron : `SHAREPOINT_FOLDER_WARMUP_BATCH` questions (40), les dossiers les plus ouverts d'abord, pour chaque identité reliée de l'espace |
| Le contrat | `Access/Domain/Services/FolderVisibilityGateInterface` (`allows`, `hiddenFolderIds`), lié à la porte dans `MicrosoftModuleBootstrapper` |
| Une ressource à la fois | `AccessDecisionService::decide()` : après les règles de partage, le rôle naturel tombe à rien si la porte refuse le dossier de la ressource ou un dossier au-dessus. Dossiers, éléments de la Bibliothèque, tâches, Agents (`MissionAccess`) passent par là |
| Les listes | `AccessQueryScope::ids()` exclut, par la table de fermeture, les dossiers cachés et tout ce qu'ils contiennent : listes de dossiers, enfants, chemins, aperçu, Bibliothèque, Canva, veilles |
| La recherche AX Brain | déjà filtrée document par document par les droits SharePoint (`SharePointEffectiveAccessService`), inchangée |
| L'écran | `AxBrainSwitch::flags()` porte `microsoft_linked` ; la page Dossiers propose « Relier mon compte Microsoft » (`/api/workspaces/{id}/microsoft/link/start`) quand il manque |

L'administrateur de la plateforme garde son passe-droit journalisé. Les
refus ne sont pas expliqués dossier par dossier : un dossier caché ne se
voit pas, c'est la règle de SharePoint.

## L'accord Microsoft, lecture et écriture

Microsoft n'a pas de page « Accepter » pour un accord par site. Avec
`Sites.Selected`, c'est un administrateur du tenant qui ouvre chaque site à
chaque application, par l'API Graph ou PnP PowerShell :

```
Grant-PnPEntraIDAppSitePermission -AppId <id> -DisplayName "<app>" -Site <url> -Permissions Read
```

**L'écriture demande une intervention de plus de l'administrateur.** Le
droit `Read` donné à la lecture ne suffit pas : il faut `Write` sur le site,
soit un nouvel accord, soit relever l'existant avec
`Set-PnPEntraIDAppSitePermission … -Permissions Write`. En mode délégué,
Portia écrit ensuite avec les droits de la personne, jamais au-delà. La
page d'accord Microsoft de l'application (consentement global) existe
toujours, mais elle ne remplace pas l'accord par site.

## Lots

| Lot | Contenu | État |
| --- | --- | --- |
| 1. Page AX Brain et accord Microsoft | page, interrupteurs, états par site, actions | livré |
| 2. Plusieurs bibliothèques par site | contrainte site + bibliothèque, listes, cesser de suivre | livré |
| 3. Associer l'arborescence | écran, règles par niveau, moteur de la PR #41 sans copie | livré |
| 4. Les droits SharePoint décident | `AccessDecisionService` et `AccessQueryScope` interrogent la porte SharePoint, mémoire par personne et dossier | livré, empilé sur le lot 7 ; à refusionner après la PR rôles #61 |
| 5. Fichiers en direct | onglet Documents sur les liaisons | livré |
| 6. Ranger dans SharePoint | Studios, éditeur, Agents et Routines | livré |
| 7. Suivre les changements SharePoint | renommages, déplacements, disparitions | livré |
| 8. Mise en route de L'Agence X | recette | à faire |

## Pièges

- Le module AX Brain (`packages/avatawork/ax-brain`, copié sous
  `extra/extensions`) ne peut pas déclarer de routes ni de gabarits : le
  routeur et Twig ne lisent que `src` et `resources/views`. Les écrans
  restent donc dans le cœur, et le module garde l'outil de recherche.
- La recherche d'AX Brain filtre déjà chaque document selon les droits
  SharePoint réels de la personne (`SharePointEffectiveAccessService`,
  preuve de 15 minutes, éligibilité 24 heures). Le lot 4 peut reprendre ce
  modèle pour les dossiers.
- Ne pas couper la connexion Microsoft sur la recette : L'Agence X y est
  branchée. Tester en local.
- Les textes sont en anglais dans le code et traduits à la main dans le
  `.po` ; ne jamais lancer `app:locale:extract`.
