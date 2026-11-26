# Lot 2 — Work Folder API

## Mesure avant/après

La mesure est faite sur le chemin critique du premier écran, indépendamment du
volume de données renvoyé.

| Écran | Avant | Après |
|---|---:|---:|
| Projet | 6 appels initiaux + 1 appel par tâche | 1 appel `overview` |
| Client | 3 appels initiaux + 1 appel par enfant | 1 appel `overview` |

Le nouveau chemin exécute une requête groupée pour les compteurs de tâches des
enfants et une lecture groupée pour les liens de toutes les tâches visibles.
L'ancien chemin à plusieurs appels et son interrupteur `WORK_FOLDER_OVERVIEW_ENABLED`
sont retirés avec le lot 3 des Projets (18/11) : la page n'a plus qu'un chemin.

## Contrôles automatisés

- `WorkFolderOverviewQueryTest` vérifie les compteurs groupés et interdit
  `filterByTask()` dans le chargement agrégé.
- `work-folder-overview.test.js` vérifie l'appel réseau unique, l'hydratation
  atomique et l'annulation d'une réponse devenue obsolète.
- `ListVisualStudioProjectsRequestHandlerTest` vérifie le filtre relationnel
  `work_folder_id`.
- Le build de ce lot produit un chunk Work Folder de 16,13 Ko gzip.

Les listes associées utilisent désormais une limite de 20 par défaut, 50 au
maximum, et exposent `has_more` ainsi qu'un curseur opaque `next_cursor`.
