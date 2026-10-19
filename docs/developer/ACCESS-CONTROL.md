# Contrôle d’accès unifié

Le module `src/Access` est la source de vérité pour les autorisations internes. Il couvre les dossiers, éléments de bibliothèque (documents, médias et conversations), assistants, PromptKit, Canvas, voix, sources, DataUnits et présentations client. La publication externe est volontairement indépendante des droits internes.

## Modèle fonctionnel

Une ressource possède une portée calculée :

- `PRIVATE` : propriétaire et Admin plateforme ;
- `RESTRICTED` : propriétaire, Admin et membres ayant un grant direct ;
- `WORKSPACE` : tous les membres du workspace selon le rôle du grant workspace.

Les états `UNPUBLISHED`, `PUBLIC`, `PUBLIC_LINK` et `SYSTEM` décrivent uniquement la publication. Une route publique ne crée jamais de rôle interne. Un dossier ne peut pas être publié.

Les rôles stockables sont `VIEWER`, `COMMENTER`, `EDITOR` et `MANAGER`. `OWNER` est dérivé du propriétaire de la ressource et `ADMIN` du rôle plateforme ; ils ne sont jamais stockés dans `resource_access_grant`. Le partage workspace est plafonné à `EDITOR`, un grant utilisateur à `MANAGER`. Le propriétaire du workspace devient `MANAGER` uniquement sur les ressources effectivement partagées au workspace.

| Capacité | Viewer | Commenter | Editor | Manager | Owner/Admin |
| --- | ---: | ---: | ---: | ---: | ---: |
| Découvrir, lire, télécharger, utiliser | oui | oui | oui | oui | oui |
| Commenter | non | oui | oui | oui | oui |
| Modifier, exécuter un Canvas, créer un enfant | non | non | oui | oui | oui |
| Déplacer, partager, publier, mettre à la corbeille | non | non | non | oui | oui |
| Restaurer, purger, transférer | non | non | non | non | oui |

`COMMENTER` est ramené à `VIEWER` lorsque le type ne prend pas en charge les commentaires. Pour un Canvas, `USE` exige `EDITOR`. Le droit effectif est toujours le droit le plus élevé entre propriété, grants directs, grant workspace et héritage ; il n’existe ni refus explicite ni rupture d’héritage.

## Types et contenance

| Type API | Entité métier |
| --- | --- |
| `WORK_FOLDER` | dossier Client ou Projet |
| `LIBRARY_ITEM` | document, média ou conversation |
| `ASSISTANT` | assistant |
| `PRESET` | PromptKit |
| `VISUAL_STUDIO_PROJECT` | Canvas |
| `VOICE` | voix |
| `SOURCE`, `DATA_UNIT` | source ou unité de données |
| `CLIENT_PRESENTATION` | présentation client |

`library_item.work_folder_id`, `visual_studio_project.work_folder_id` et `client_presentation.folder_id` représentent la contenance. La table de fermeture `work_folder_closure` conserve tous les couples ancêtre/descendant et permet un héritage à profondeur arbitraire. Sa maintenance est transactionnelle lors de la création et du déplacement d’un dossier.

Une ressource contenue garde son propriétaire et ses grants directs, mais hérite de tous ses ancêtres. Un enfant peut donc être plus visible que son parent. Dans ce cas, les réponses et les blocs de contexte ne révèlent ni le nom, ni le breadcrumb, ni les métadonnées du parent inaccessible.

## Liens de dossier

Un `WorkFolderLink` est une référence, pas une seconde contenance. Son `share_mode` vaut :

- `locked` : aucune propagation et aucune métadonnée de cible pour un lecteur non autorisé ;
- `viewer` : les principaux du dossier reçoivent `VIEWER` sur la cible ;
- `folder_role` : le rôle du dossier est reproduit et plafonné à `EDITOR`.

La propagation n’est possible que si l’auteur possède `SHARE` sur la cible. Les grants générés utilisent l’origine `work_folder_link:<uuid>`. Une suppression de lien supprime seulement cette origine ; les autres liens et les grants directs restent intacts. Toute modification d’un dossier synchronise transactionnellement les liens de son sous-arbre. Les liens privés inter-workspaces sont refusés ; seules les projections publiques ou système peuvent être référencées sans grant.

## Point de décision et filtrage SQL

`AccessDecisionService` est le seul moteur de décision. Les adapters de `AccessResourceDescriptorFactory` exposent le workspace, le propriétaire, le dossier, la publication, la corbeille et les capacités propres au type. La décision contient :

```json
{
  "scope": "PRIVATE|RESTRICTED|WORKSPACE",
  "workspace_role": "VIEWER|COMMENTER|EDITOR|null",
  "effective_role": "VIEWER|COMMENTER|EDITOR|MANAGER|OWNER|ADMIN|null",
  "inherited_from": [],
  "capabilities": {}
}
```

`AccessQueryScope` applique le même modèle dans les requêtes de listes et de recherche. Une requête HTTP charge les grants du workspace une fois puis les indexe en mémoire, afin d’éviter un N+1 d’autorisation. Les changements de grants invalident ce cache.

Les recherches RAG filtrent les sources avant la recherche vectorielle, le classement et l’assemblage du prompt. Chaque bloc transporte `source_type`, `source_id` et sa provenance. Une tâche sans utilisateur ne lit que le contenu partagé au workspace ; une tâche privée doit transmettre l’utilisateur propriétaire.

## API

- `GET /api/access/{type}/{id}` : résumé, héritage, rôle et capacités ; la liste détaillée des grants exige `SHARE`.
- `PUT|DELETE /api/access/{type}/{id}/workspace` : grant workspace.
- `PUT|DELETE /api/access/{type}/{id}/members/{user_id}` : grant membre du même workspace.
- `POST /api/access/{type}/{id}/transfer` : transfert de propriété.
- `POST /api/access/{type}/{id}/move-preview` puis `/move` : impact et confirmation d’un déplacement.
- `POST /api/work-folders/{id}/links/access-preview` : modes permis avant liaison.
- `POST /api/access/{type}/{id}/trash`, `/restore` et `DELETE .../permanent` : cycle de corbeille.

Une ressource non lisible retourne `404`. Une ressource lisible pour laquelle l’action dépasse le rôle retourne `403`. Les représentations utilisent `access` et `publication`; les anciens champs de visibilité restent servis pendant la dépréciation.

## Administration, audit et corbeille

L’Admin plateforme contourne l’appartenance, la visibilité et les rôles, mais pas les contraintes d’intégrité ni les frontières entre ressources. Tout override sur une ressource privée est journalisé dans `SecurityAuditTrail` avec une déduplication par requête.

Les suppressions placent les ressources dans une corbeille via `deleted_at`, `deleted_by_user_id` et `purge_at`. La rétention est de 30 jours. Un dossier supprimé masque son sous-arbre sans modifier les marqueurs individuels de ses descendants. La purge supprime explicitement les contenus, grants et origines de liens dans l’ordre métier.

Les événements audités incluent partage, propagation, déplacement, transfert, corbeille, restauration, purge et transfert au départ d’un membre. Les métriques structurées couvrent les écarts shadow, refus, overrides Admin, erreurs de propagation et purges.

## Tests de référence

La matrice et les règles centrales se trouvent dans `tests/Unit/Access/AccessDecisionServiceTest.php`. Les projections publiques sont couvertes par les tests ClientPresentation et VisualStudio. Une installation SQLite neuve, y compris `Version44500`, est vérifiée par `composer qa:sqlite`.
