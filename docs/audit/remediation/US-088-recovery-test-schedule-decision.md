# US-088 — Décision : calendrier des tests du plan de reprise

Décision attendue de l'acquéreur et de l'exploitation. Préparé le
2026-09-30.

Cette note ne fixe ni date ni responsable : ils appartiennent à
l'acquéreur. Elle décrit ce qui est déjà testable, ce qu'un test doit
prouver et ce qui doit être décidé.

## Ce qui est prêt

| Élément | État |
| --- | --- |
| Procédure de restauration sur environnement vierge | [BACKUP.md](../../infrastructure/BACKUP.md), paragraphes 9 et 10 ; exécutée le 30/09/2026 |
| Plan de reprise | [DISASTER_RECOVERY.md](../../infrastructure/DISASTER_RECOVERY.md), version de travail |
| Modèle de compte rendu | [US-084-restoration-test.md](US-084-restoration-test.md) peut servir de modèle |

## Ce qu'un test doit prouver

| Contrôle | Critère |
| --- | --- |
| La dernière sauvegarde hors site se restaure | `identical to the backup` |
| La clé privée de sauvegarde est retrouvée par son dépositaire | restitution effective, pas supposée |
| Les secrets de l'application sont restitués depuis leur coffre | l'application démarre, la chaîne d'audit est vérifiée |
| L'application fonctionne | `/health/ready`, connexion, ouverture d'un fichier |
| La durée tient dans le RTO | durée mesurée, comparée à la valeur de US-086 |
| La procédure est suivie par une personne qui ne l'a pas écrite | écarts notés et corrigés dans le document |

## Ce qui doit être décidé

| Décision | Valeur | Décideur |
| --- | --- | --- |
| Fréquence : annuelle ou semestrielle | à décider | acquéreur |
| Date du premier test | à décider | acquéreur et exploitation |
| Responsable du test | à désigner | acquéreur |
| Scénarios joués à chaque test | à décider ; la restauration complète au minimum | acquéreur |
| Environnement du test | à décider ; jamais la production | exploitation |
| Destinataire du compte rendu | à désigner | acquéreur |

## Ce qui attend d'autres stories

| Story | Lien |
| --- | --- |
| US-086 | le RTO auquel comparer la durée |
| US-087 | le plan à tester doit être validé |
| US-141 | le plan et ce calendrier sont à intégrer au runbook, qui n'existe pas encore |

## Validation

| | Nom | Date | Signature |
| --- | --- | --- | --- |
| Fréquence retenue : | | | |
| Premier test le : | | | |
| Responsable : | | | |
