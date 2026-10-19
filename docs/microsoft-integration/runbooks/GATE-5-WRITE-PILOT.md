# Gate 5 — Écritures SharePoint et arrêt du pilote

## Périmètre immuable du pilote

Seules la création d’un dossier et le dépôt d’un fichier sont exposés. Toute écriture exige la voie déléguée, `WORK_FOLDER_EDIT`, un binding actif, le rôle Selected délégué `write`, le rôle Service `read`, un parent dans la racine et un token de confirmation opaque à usage unique. Il n’existe aucune route delete, move, rename, overwrite ou gestion d’ACL.

Le mode Service est refusé localement par le gate de capacité avant Graph. Une requête Graph déjà acceptée par Microsoft ne peut pas être annulée par une révocation locale.

## Upload

- Jusqu’à 10 MiB : upload simple, `If-None-Match: *`, aucun overwrite.
- Au-delà : session avec fragments de 5 MiB (multiple de 320 KiB), contrôle de révocation avant chaque fragment et conflit `fail`.
- L’URL de session préauthentifiée est chiffrée par enveloppe avec AAD workspace/tenant/opération, jamais renvoyée, auditée ou journalisée. Une reprise interroge `nextExpectedRanges`, repositionne la source et persiste l’avancement après chaque fragment.
- Annulation ou succès détruit le matériel de session local ; l’annulation tente aussi le `DELETE` de session Microsoft sans rendre cet appel nécessaire à la révocation locale.
- Une réponse perdue après une écriture produit `UNKNOWN_OUTCOME`, jamais un succès supposé ni un retry aveugle.

## Réconciliation d’un résultat inconnu

1. Désactiver temporairement la capacité `write` de la connexion si plusieurs anomalies apparaissent.
2. Rechercher manuellement le résultat dans le drive et parent exacts avec le nom, la taille et le hash attendus.
3. Ne jamais relancer une création tant que l’existence ne peut être conclue.
4. Documenter l’item ID/eTag observé et faire approuver la résolution par l’opérateur du workspace.
5. Ne jamais compenser par une suppression SharePoint automatique.

## Arrêt d’urgence

Désactiver indépendamment `write`, puis suspendre/révoquer la connexion si nécessaire. Révoquer les credentials délégués, arrêter les nouvelles opérations au checkpoint suivant et conserver les `UNKNOWN_OUTCOME` pour réconciliation.

Le pilote externe reste **HOLD** sans responsables Sécurité, Produit, Architecture et DPO nommés, politique de rétention, revue indépendante, allowlist client, seuils d’arrêt approuvés, exercice de restauration/rotation et validation juridique.
