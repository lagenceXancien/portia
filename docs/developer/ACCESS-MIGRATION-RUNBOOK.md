# Runbook de migration des accès

Ce runbook accompagne `Version44500` pour MySQL et SQLite. La migration est additive : elle crée les grants, la fermeture des dossiers, le rapport d’anomalies, les relations de contenance formelles et les colonnes de corbeille. Ne supprimer aucun ancien champ de visibilité pendant ce déploiement.

> Depuis le 21/10/2026, `enforce` est la valeur par défaut : un serveur sans `ACCESS_POLICY_MODE`, ou avec une valeur vide ou mal écrite, applique les partages. `shadow` ne s’obtient qu’en l’écrivant explicitement, le temps d’une migration ou d’un retour arrière. En `shadow`, chaque membre d’un espace lit et modifie tous les dossiers de cet espace.

## 1. Préparation

1. Sauvegarder la base et vérifier une restauration sur un environnement isolé.
2. Déployer le code avec `ACCESS_POLICY_MODE=shadow`.
3. Appliquer les migrations Doctrine.
4. Vérifier que les workers et tâches de fond utilisent la même version du code avant toute écriture de partage.

Le backfill conserve le comportement existant : dossiers et LibraryItems workspace deviennent `EDITOR`; assistants, PromptKit, voix, sources et DataUnits workspace deviennent `VIEWER`; les publications sont séparées des droits internes. Les présentations héritent de leur dossier. Les Canvas et LibraryItems portant un `work_folder_id` valide sont rattachés. Une association invalide ou inter-workspaces reste non rattachée et produit une ligne dans `access_migration_issue`.

## 2. Contrôles après migration

Exécuter :

```shell
php bin/console app:access:rebuild-folder-closure
php bin/console app:access:reconcile-links
php bin/console app:access:audit --dry-run
```

L’audit doit retourner zéro pour :

- `invalid_grant_values` ;
- `missing_folder_self_closure` ;
- les trois compteurs `cross_workspace_*` ;
- `orphaned_grants`.

`Version44500` est compatible avec MySQL et MariaDB 10.4 : la génération et
la représentation des UUID binaires n’utilisent pas les fonctions MySQL 8
`UUID_TO_BIN` ou `BIN_TO_UUID`.

Ne jamais appliquer automatiquement `orm:schema-tool:update --force` pour
« réparer » cette migration. `work_folder_closure`,
`access_migration_issue` et plusieurs tables opérationnelles de sécurité sont
volontairement administrées par migrations/DBAL sans entité ORM ; l’outil de
synchronisation peut donc proposer leur suppression. Les critères de santé de
ce déploiement sont `migrations:up-to-date` et `app:access:audit --dry-run`.

`migration_issues` est un rapport à traiter, pas une correction automatique. Exporter les lignes, corriger la donnée source manuellement, reconstruire la fermeture si nécessaire, puis relancer l’audit. La migration et les commandes sont réexécutables sans inventer de grants membre.

## 3. Observation shadow

En mode `shadow`, l’ancienne décision reste appliquée et le moteur unifié calcule la décision en parallèle. Surveiller au minimum :

- `access_shadow_difference_total` et `access_shadow_error_total` ;
- `access_denial_total` ;
- `access_admin_override_total` ;
- `access_link_propagation_error_total` ;
- les événements `access.*` du journal de sécurité.

Classifier chaque écart par module et rôle. Les écarts attendus doivent être documentés ; tous les autres sont corrigés avant enforcement. Tester particulièrement les enfants accessibles sans parent, les Canvas, les conversations en lecture seule, les liens et les tâches RAG sans utilisateur.

## 4. Passage à enforcement

1. Rejouer `app:access:audit --dry-run` et `app:access:reconcile-links`.
2. Faire un snapshot des audiences et le comparer au snapshot pré-migration.
3. Passer `ACCESS_POLICY_MODE=enforce` sur un environnement à la fois.
4. Vider ou redémarrer les processus longs afin qu’ils relisent la variable.
5. Recalculer les index de contexte/RAG.
6. Vérifier les listes, recherches, exports, générations IA, présentations publiques et liens publics.

Pendant la fenêtre d’observation, revenir à `shadow` est le rollback applicatif recommandé. Les dual-writes continuent alors d’alimenter grants et anciens champs.

## 5. Exploitation courante

La tâche planifiée de l'application (`cron.php`) vide la corbeille à chaque passage. Pour un passage à la main :

```shell
php bin/console app:access:purge-trash
```

La purge supprime les ressources dont `purge_at` est atteint, après 30 jours par défaut. Les éléments de la Bibliothèque partent par leur commande de suppression, avec leurs fichiers et leurs vecteurs, 50 par passage. Elle journalise le total et nettoie grants, contenus de dossier et origines de liens.

Utiliser `app:access:reconcile-links` après toute réparation manuelle des grants et `app:access:rebuild-folder-closure [workspace_id]` après toute réparation manuelle de hiérarchie. Toujours finir par l’audit en lecture seule.

Lors du retrait d’un membre, l’application refuse le retrait du propriétaire du workspace, transfère ses ressources au propriétaire du workspace, supprime ses grants directs et conserve les grants workspace et propagés, dans une seule transaction auditée.

## 6. Rollback de schéma

Le retour applicatif à `shadow` ne nécessite aucun rollback SQL. Un `down` de `Version44500` ne doit être envisagé qu’après retour complet de tous les binaires et workers, sauvegarde récente et confirmation qu’aucune écriture nouvelle n’utilise les colonnes ou tables ajoutées. Il détruit les grants et les données de corbeille créés depuis la migration.

Après stabilisation en enforcement, retirer progressivement les contrôles historiques. Les champs API historiques restent disponibles pendant la fenêtre de dépréciation annoncée ; leur suppression exige une migration et une version d’API séparées.
