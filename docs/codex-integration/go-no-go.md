# Conditions de livraison

Statut : **HOLD production**. Dossier de planification livré ; aucune autorisation de production demandée ou donnée. Ce statut résulte de preuves manquantes réelles, notamment E01 et U03, et ne transforme pas la demande en pilote.

| Gate | Condition de sortie | État actuel |
|---|---|---|
| G0 — Contrat exécutable | Support fournisseur/portée connus, runtime cible, API-only, modèle/tarif, droits de données, infrastructure et objectifs | À compléter, U01–U07 |
| G1 — Fondations | D01–D05 ; domaine, runner, stockage, crédit et contrôle d'accès intégrés ; tests de frontières réussis | À développer |
| G2 — Parcours complet | D06–D08 ; questions/actions/livrables/skills/connexions qualifiées, centre de tâches et administration | À développer |
| G3 — Qualification | D09 ; sécurité, reprise, coûts, formats, charge, backup/restore, non-régression et revue indépendante | À exécuter |
| G4 — Exploitation | D10 ; monitoring, support, purge, rollback, responsables et décision de release | À préparer |

## Blocages fermes

- Pas d'accès inter-tenant ni de credential lisible par le code exécuté dans les cas de qualification.
- Pas de publication externe sans droits/validation requis et preuve durable.
- Pas de coût fournisseur présenté comme borné si son dépassement reste inconnu.
- Pas de catalogue plugin promis à partir d'API déconseillées en production.
- Pas de succès déclaré sur une exécution/action inconnue.
- Pas de garantie de support App Server déduite uniquement d'un test ou du schéma.

Si U01 reste négative pour le mode nécessaire, ne pas commercialiser une promesse de support contredite par le fournisseur. Soumettre une révision d'architecture au propriétaire ; le domaine et les contrôles Avatawork restent réutilisables.

## Décisions à nommer

Produit : périmètre, succès, tarification et expérience. Plateforme : capacité, SLO/RTO/RPO et astreinte. Sécurité : isolation et risque résiduel. Finance : marge et coût absorbé. Responsable données : flux et rétention. Relecteur indépendant : contestation des preuves. Date de revue : À définir par l'autorité.

La mise en production requiert ensuite une demande explicite et le workflow Git du dépôt. Aucun compte externe, abonnement ou ressource cloud n'a été créé dans la préparation de ce dossier.
