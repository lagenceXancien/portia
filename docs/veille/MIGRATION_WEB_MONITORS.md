# Reprise des moniteurs web historiques

La migration `44720` reprend chaque ligne de `web_monitor` dans le domaine natif `watch` et conserve la table historique intacte.

## Correspondances

- `active` devient `status=active`, `health=healthy`.
- `paused` devient `status=paused`, `health=healthy`, sans prochaine exécution.
- `failed` devient `status=active`, `health=error`. L'erreur est conservée et la veille reste replanifiable.
- Le propriétaire, le Work Folder, la fréquence, les horodatages, l'empreinte et les métadonnées sont conservés.
- Un moniteur sans dossier est placé dans un projet déterministe `Veille migrée`, rattaché au même workspace et au même propriétaire.

`watch.legacy_web_monitor_id` garantit l'idempotence de la reprise. La source URL native reprend l'empreinte et le dernier contrôle connus.

## Compatibilité et ordonnanceur

Les routes `/api/work-folders/{folderId}/web-monitors` restent temporairement disponibles, mais lisent et écrivent désormais le domaine `Watch`. Les réponses exposent `watch_id`, `health` et `redirect_url` et signalent leur dépréciation dans `metadata.deprecated`.

Le listener cron `CheckWebMonitors` n'est plus enregistré. Seul l'ordonnanceur natif lance les exécutions, ce qui interdit une double planification pendant la transition. L'import web des Work Folders appelle directement `/watches`.

## Retour arrière

Le rollback de schéma retire uniquement la liaison `legacy_web_monitor_id`. Il ne supprime ni les anciennes lignes `web_monitor`, ni les `Watch` créées, afin d'éviter toute perte. Avant rollback applicatif, suspendre le worker Watch et vérifier l'absence de run en cours.
