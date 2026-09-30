# US-086 — Décision : objectifs de reprise RTO et RPO

Décision attendue de l'acquéreur. Préparé le 2026-09-30.

Cette note ne propose aucune valeur. La durée d'interruption acceptable et
la perte de données acceptable sont des décisions métier : elles engagent un
coût et un niveau de service. La note décrit ce qui existe, ce qui a été
mesuré, ce qui doit être décidé et ce que chaque choix entraîne.

## Les deux objectifs

| Objectif | Question posée à l'acquéreur |
| --- | --- |
| RPO, perte de données acceptable | Après un sinistre, combien de temps de travail des utilisateurs peut être perdu ? |
| RTO, durée d'interruption acceptable | Combien de temps le service peut-il rester indisponible ? |

## Ce qui existe

| Mécanisme | État |
| --- | --- |
| Sauvegarde chiffrée de la base et des fichiers | livrée, testée (US-080, US-081) |
| Copie hors du serveur | livrée, testée |
| Planification et alerte | livrées, testées ; fréquence à régler (US-082) |
| Restauration sur environnement vierge | livrée, testée (US-083, US-084) |
| Restauration à un instant précis | absente |
| Second site, bascule automatique | absents (US-090 à US-092) |

## Ce qui a été mesuré

Essai du 30/09/2026 sur un poste de développement, avec 78 tables,
1 056 lignes et 281 fichiers pour 12,6 Mo.

| Opération | Durée |
| --- | --- |
| Sauvegarde complète, copie hors site comprise | 23 s |
| Reconstruction d'une pile vierge, image comprise | 113 s |
| Restauration depuis la copie hors site | 32 s |
| Total, serveur déjà disponible | 151 s |

Ces durées ne valent pas pour la production. Elles ne comptent ni la
détection de l'incident, ni la décision de restaurer, ni la mise à
disposition d'un serveur, ni la restitution des secrets et de la clé privée
de sauvegarde, ni le volume réel. La durée de restauration croît avec le
volume de la base et des fichiers : elle doit être mesurée de nouveau sur
des données de production avant d'être comparée au RTO retenu.

## Ce que chaque niveau de RPO entraîne

Avec le dispositif livré, la perte maximale est l'intervalle entre deux
sauvegardes.

| RPO visé | Moyen nécessaire | Existe aujourd'hui | Conséquence |
| --- | --- | --- | --- |
| De l'ordre de la journée | sauvegarde planifiée | oui | réglage du minuteur, stockage des jeux |
| De l'ordre de l'heure | sauvegardes rapprochées | oui, à valider en charge | volume de stockage multiplié ; durée de sauvegarde à mesurer sur le volume réel |
| De l'ordre de la minute | journaux binaires MySQL ou base managée avec restauration à un instant | non | travail supplémentaire ou service managé, coût récurrent |
| Proche de zéro | réplication synchrone de la base | non | architecture à plusieurs sites, US-090 à US-092 |

## Ce que chaque niveau de RTO entraîne

| RTO visé | Moyen nécessaire | Existe aujourd'hui | Conséquence |
| --- | --- | --- | --- |
| De l'ordre de la journée | restauration manuelle sur un serveur à provisionner | oui | procédure de BACKUP.md, astreinte en heures ouvrées |
| De l'ordre de l'heure | serveur de secours prêt, procédure répétée, astreinte | procédure oui, serveur et astreinte non | coût d'un serveur en attente et d'une astreinte |
| De l'ordre de la minute | plusieurs instances, base répliquée, bascule | non | haute disponibilité, US-090 à US-092 |

Le coût de chaque ligne dépend du fournisseur (US-070) et du volume réel.
Il n'est pas chiffré ici : aucun tarif n'a été relevé pour cette note.

## Décisions attendues

| Décision | Valeur | Décideur |
| --- | --- | --- |
| RPO | à décider | acquéreur |
| RTO | à décider | acquéreur |
| Durée de conservation des sauvegardes | à décider | acquéreur et DPO, avec US-073 |
| Fournisseur et région du bucket hors site | à décider | acquéreur, avec US-070 |
| Canal d'alerte et destinataires | à décider | acquéreur et exploitation |
| Dépositaires de la clé privée de sauvegarde | à décider | acquéreur |
| Secrets de `.env` dans la sauvegarde, ou dans le seul gestionnaire de secrets | à décider | acquéreur |

Point d'attention pour la conservation : une sauvegarde contient des données
personnelles. Une personne effacée de l'application subsiste dans les
sauvegardes jusqu'à leur purge. La durée de conservation est donc aussi une
durée de traitement, à inscrire au registre.

## Ce que la décision règle dans le produit

| Décision | Réglage |
| --- | --- |
| RPO | `OnCalendar` de `avatawork-backup.timer` ; `BACKUP_MAX_AGE_HOURS` |
| Conservation | `BACKUP_RETENTION_DAYS` ; règle de cycle de vie du bucket hors site |
| RTO | seuil auquel comparer chaque test de restauration (US-084, US-088) |

Tant que ces valeurs manquent, aucune sauvegarde n'est purgée et la
surveillance refuse de démarrer sans âge maximal.

## Stories qui attendent cette décision

| Story | Ce qui est bloqué |
| --- | --- |
| US-080 | valeur de la rétention |
| US-082 | fréquence de la planification |
| US-084 | comparaison de la durée mesurée au RTO |
| US-085 | RPO et RTO cibles dans la documentation |
| US-087 | plan de reprise |
| US-092 | plan de haute disponibilité, s'il est nécessaire |

## Validation

| | Nom | Date | Signature |
| --- | --- | --- | --- |
| RPO retenu : | | | |
| RTO retenu : | | | |
| Conservation retenue : | | | |
