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
| Unicité : du site au couple site + bibliothèque | `migrations/*/Version47110`, contrainte `UNIQ_SP_DRIVE_SITE_DRIVE` sur `sharepoint_drive_selection` |
| Suivre une bibliothèque, sans doublon | `PUT …/sites/{id}/drive`, `SharePointConnectionService::selectDrive()` rend la sélection existante si la bibliothèque est déjà suivie |
| Cesser de suivre | `DELETE …/sites/{id}/drives/{drive}`, `SharePointConnectionService::unselectDrive()` ; 409 `LIBRARY_IN_USE` tant qu'un dossier de l'espace y est lié |
| Les listes | `SharePointDriveSelectionRepositoryInterface::listForWorkspaceSite()` ; les API `/microsoft` et `/sources/sharepoint` rendent `drives`, et gardent `drive` (la première) pour les anciens lecteurs |

Une liaison de dossier référence sa bibliothèque : la retirer emporterait
les documents du dossier. D'où le refus tant qu'une liaison existe.

## Ranger dans SharePoint (24/11)

Décision du 24/11 : on garde les lots 1, 2 et 6 ; pas de liaison entre un
Projet et un dossier SharePoint, pas d'import. Le SharePoint d'une agence
est souvent rangé par métier, pas par client : Portia ne copie pas ce
rangement, il range le travail où la personne le choisit.

« Ranger dans SharePoint » (Studios, éditeur en Word, montage, Bibliothèque)
ouvre un sélecteur : les bibliothèques connectées par le propriétaire sur
des sites qui permettent l'écriture, puis leurs dossiers, lus avec le compte
Microsoft de la personne. Elle ne voit et n'écrit que ce que SharePoint lui
permet. Un fichier du même nom devient une nouvelle version.

| Objet | Où |
| --- | --- |
| Bibliothèques utilisables et dossier par défaut du Projet | `GET …/microsoft/filing?work_folder_id=`, `SharePointFilingDestinations` |
| Dossiers d'une bibliothèque, avec le compte de la personne | `GET …/microsoft/filing/drives/{id}/folders?parent_id=` |
| Envoi | `POST …/microsoft/library/{item}/file` `{drive_id, folder_item_id, idempotency_key}`, `SharePointFiling` |
| Dossier par défaut d'un Projet | `PUT|DELETE …/microsoft/work-folders/{id}/filing-default`, table `sharepoint_filing_default` |
| Cible d'écriture | `SharePointWriteTarget` : dans une liaison (Agents, Sources) ou n'importe où dans une bibliothèque connectée ; `SharePointWritePolicy` vérifie le mode délégué, le site actif avec écriture déléguée et que le dossier est dans la cible |
| Migration | `migrations/*/Version47120` : l'écriture garde sa bibliothèque, la liaison devient facultative ; table du dossier par défaut |
| Écran | `snippets/sharepoint-filing-modal.twig`, `resources/assets/js/app/sharepoint-filing.js` |

Une écriture hors liaison ne se lit et ne s'annule que par la personne qui
l'a envoyée. Mis de côté : les lots 3 (arborescence → Projets), 4 (droits
SharePoint qui décident de la visibilité), 5 (fichiers en direct), 7 et 8.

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
| 3. Associer l'arborescence | écran, règles par niveau, moteur de la PR #41 sans copie | à faire |
| 4. Les droits SharePoint décident | `WorkFolderAccessControl` interroge SharePoint, mémoire par personne et dossier | à faire, après la fusion des rôles (#61) qui touche le même fichier |
| 5. Fichiers en direct | onglet Documents sur les liaisons | à faire |
| 6. Ranger dans SharePoint | Studios, éditeur, Agents et Routines | à faire |
| 7. Suivre les changements SharePoint | renommages, déplacements, disparitions | à faire |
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
