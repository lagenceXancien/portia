# Temporal SharePoint local — mise en service du 5 septembre 2026

Temporal CLI 1.8.0 et RoadRunner 2025.1.15 étaient déjà installés. Le serveur a été démarré sur 127.0.0.1:7233 avec stockage persistant `var/temporal/sharepoint/temporal.db`. Worker RoadRunner configuré par `config/temporal/sharepoint-rr.yaml`, namespace default, queue avatawork-sharepoint-v1, activités et workflows réellement interrogés par des pollers. Aucun téléchargement ni changement de permissions SharePoint.

La première exécution réelle a révélé un TypeError : le proxy dynamique ActivityProxy ne peut pas être affecté à une propriété PHP typée SharePointImportActivityInterface. La propriété accepte désormais l’objet proxy, avec annotation de son contrat. Test de régression avec proxy dynamique, appel process et retour terminal : réussi. Worker rechargé par RoadRunner reset ; le workflow déjà enregistré a repris.

## Preuves

- Health serveur : SERVING.
- Pollers workflow et activity présents sur avatawork-sharepoint-v1 ; backlog nul à la vérification.
- Workflow `audit-sharepoint-proof-20260905` : activité exécutée, workflow Completed, résultat métier `succeeded`. Il référence le travail synthétique déjà importé et valide l’orchestration et la lecture de l’état final, sans réimporter le fichier.
- Deux travaux historiques ont été pris en charge et ont terminé : résultat métier failed, code applicatif IMPORT_POLICY_FAILED. Leur échec métier demeure à diagnostiquer ; Completed dans Temporal ne signifie pas réussite d’ingestion.
- Cron continue de terminer : cycle observé de 24,506 secondes pendant le fonctionnement du worker.
- Tests de contrat/proxy : 2 tests / 9 assertions ; tests de fiabilité SharePoint : 44 tests / 146 assertions. PHPStan du workflow, syntaxe PowerShell et diff-check : réussis.

## Relance locale

Exécuter `scripts/start-sharepoint-temporal-local.ps1`. Le script utilise les binaires déjà présents, démarre en arrière-plan avec fenêtres masquées, conserve la base et évite de redémarrer des services dont les ports locaux écoutent déjà. Il vérifie le health Temporal et affiche les pollers. Journaux dans `var/temporal/sharepoint/server.out`, `server.err`, `worker.out`, `worker.err`.

Les processus sont actuellement démarrés ; aucune tâche de démarrage automatique après reboot n’a été installée. Le serveur start-dev est exclusivement un environnement local de validation ; cette mise en service n’est pas une infrastructure Temporal de production. Pour la cible SaaS, prévoir le serveur/cluster supervisé, son stockage, sa sécurité et les workers supervisés, puis valider reprise après arrêt et charge.
### Diagnostic des deux imports historiques

Contrôle des téléchargements exacts (etag attendu), antivirus, signature MIME et extraction, sans nouvelle publication Pinecone :
- Premier travail : extension txt, MIME déclaré text/plain, 1 489 octets ; antivirus passé, signature réelle text/html. Refus justifié par discordance de format.
- Second travail : extension html, MIME déclaré et observé text/html, 1 624 octets ; antivirus et format passés, aucun texte exploitable renvoyé par le lecteur.

Le code générique IMPORT_POLICY_FAILED masquait ces deux causes. Nouveaux codes bornés IMPORT_MIME_MISMATCH et IMPORT_NO_EXTRACTABLE_TEXT, persistés par l’ingestion pour les prochaines exécutions. Aucune règle de format ou antivirus affaiblie. Les anciens travaux et leurs résultats historiques ne sont pas réécrits et aucune relance aveugle n’est faite ; corriger les fichiers sources pour produire de nouvelles versions avant reprise.

Tests : 46 tests de fiabilité SharePoint / 158 assertions réussis, dont les deux nouveaux cas vérifient le motif, l’absence de provenance publiée et la suppression de la quarantaine. Six tests de politique de format réussis. PHPStan des trois classes concernées réussi. Worker rechargé pour utiliser les nouveaux motifs.