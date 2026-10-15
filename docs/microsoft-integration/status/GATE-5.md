# Gate 5 — État d’implémentation

Décision : **HOLD pilote ; clôture technique locale du périmètre écriture démontrée**.

## Tickets terminés localement

- G5-A01 à A07 : politique create-folder/upload seulement, delegated obligatoire, `WORK_FOLDER_EDIT`, racine du binding, opération workspace-scoped et `UNKNOWN_OUTCOME` explicite.
- G5-B01 à B07 : double grant exact delegated `write` / service `read`, preuve de rôle avant écriture, feature gate `write` et aucun endpoint d’écriture app-only.
- G5-C01 à C07 : création dossier Graph v1.0, nom strict, parent revalidé, conflit `fail`, idempotence et aucune mutation retryée aveuglément.
- G5-D01 à D10 : source Avatawork du même workspace/WorkFolder, liste MIME/extension fermée, confirmation one-shot cinq minutes, upload simple sans overwrite et sessions multi-chunks.
- G5-E01 à E08 : clés d’idempotence, résultat stable, conflits, état ambigu, retries bornés, `Retry-After`, backoff+jitter, quotas et annulation.
- G5-F01 à F05 : preview puis confirmation explicite, destination/taille, suivi, annulation et aucune permission/delete/move/rename.
- G5-G01 à G06 : audit pseudonymisé, absence de nom/contenu/token/URL session dans l’audit et runbook d’incident.
- G5-H01/H02/H05/H06/H08/H09/H10/H11 : tests locaux de machine d’état, mode Service interdit, ambiguïté, racine, coffre et régression Gates 1–4.
- G5-I08 : runbooks préparés. G5-I06/I07 ont les mécanismes d’allowlist/capabilities et templates de seuil, sans valeurs inventées.

La session d’upload est chiffrée par enveloppe avec AAD workspace/tenant/opération, stockée uniquement côté serveur, reprise à l’offset déclaré par Microsoft, contrôlée avant chaque chunk et détruite à succès ou annulation. Elle n’est jamais exposée au navigateur.

## HOLD pilote et preuves externes

- G5-I01 à I05 et I09 à I13 : responsables formels, rétention, revue sécurité indépendante, acceptation des risques, questionnaire client, restauration, rotation réelle, contrats/support et dossier signé.
- G5-H03/H04/H07 : droits SharePoint réels, refresh token/grant retiré entre preview et écriture et ACL E2E sur tenant autorisé.
- Test réel d’upload interrompu/résumé/ambigu et collision de noms dans SharePoint.
- Migration MySQL réelle faute de serveur local.

## Preuves locales

- Suite Microsoft consolidée : 88 tests, 310 assertions, succès.
- Chiffrement/reprise : intégrité, liaison workspace et destruction couverts.
- SQLite fraîche avec `Version45300`, succès ; migration jumelle MySQL présente.
- PHPStan ciblé : aucune erreur ; OpenAPI synchronisé.

## Décision de sortie

**HOLD.** Le périmètre logiciel local est prêt à recevoir les preuves, mais le pilote externe ne doit pas commencer avant signature des éléments G5-I et exercice réel des scénarios tenant.
