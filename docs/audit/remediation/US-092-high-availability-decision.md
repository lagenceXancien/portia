# US-092 — Décision : mise en œuvre de la haute disponibilité

Décision attendue de l'acquéreur, avec le développement. Préparé le
2026-09-30.

La fiche demande un plan de migration chiffré et une décision go / no-go.
Cette note prépare la décision. Elle **ne contient aucun chiffrage** : le
coût dépend de l'hébergeur (US-070, US-054), du volume réel et des
objectifs de reprise (US-086), qui ne sont pas décidés. Aucun tarif n'a
été relevé.

## La question

La production exige-t-elle que le service survive à la perte d'un serveur
ou d'une zone sans restauration manuelle ? La fiche précise que ce
chantier n'est à déclencher que si la production l'exige.

## Les paliers

Détail dans
[TARGET_ARCHITECTURE.md](../../infrastructure/TARGET_ARCHITECTURE.md) et
[HIGH_AVAILABILITY.md](../../infrastructure/HIGH_AVAILABILITY.md).

| Palier | Ce qu'il protège | Interruption sur perte du serveur | Perte de données |
| --- | --- | --- | --- |
| 1. Une instance, sauvegardes hors site | sinistre, par restauration | le temps de restaurer sur un nouveau serveur | depuis la dernière sauvegarde |
| 2. Plusieurs instances, un site, base managée | panne d'une instance ou de la base | bascule de la base, selon le fournisseur | selon la réplication |
| 3. Plusieurs zones | perte d'une zone | bascule entre zones | selon la réplication |

Le palier 1 est l'état livré. Il répond à un RTO et à un RPO de l'ordre de
l'heure à la journée, sous réserve de mesure sur le volume réel.

## Travail pour atteindre le palier 2

| Lot | Contenu | Nature |
| --- | --- | --- |
| A. Application | sept écarts listés dans TARGET_ARCHITECTURE.md, paragraphe 5 : cache, limite de débit des commentaires, journaux, registre des modèles, extensions, témoin Luma, migrations au démarrage | développement |
| B. Infrastructure | répartiteur TLS, base managée répliquée, stockage objet, secrets et journaux centralisés | exploitation, dépend de l'hébergeur |
| C. Déploiement | mise à jour instance par instance, migrations compatibles avec la version précédente | développement et exploitation |
| D. Essais | bascule de la base, perte d'une instance, charge | exploitation |
| E. Supervision | outil, alertes, astreinte | exploitation |

Déjà fait : les tâches planifiées ne s'exécutent qu'une fois quel que soit
le nombre d'instances (US-090), et le stockage objet partagé est livré
(EP-05).

Le palier 3 ajoute la réplication de la base et du stockage entre zones.
Il ne demande pas d'autre développement que le palier 2.

## Postes de coût à chiffrer

| Poste | Récurrent | Dépend de |
| --- | --- | --- |
| Instances applicatives supplémentaires | oui | hébergeur |
| Répartiteur de charge | oui | hébergeur |
| Base managée avec réplica | oui | hébergeur, volume |
| Stockage objet et réplication | oui | fournisseur, volume |
| Gestionnaire de secrets, collecte des journaux, supervision | oui | outils retenus |
| Astreinte | oui | niveau de service visé |
| Développement des lots A et C | non | à estimer après décision |
| Mise en place et essais, lots B, D et E | non | hébergeur |

## Décisions attendues

| Décision | Valeur | Décideur |
| --- | --- | --- |
| Palier visé | à décider | acquéreur |
| Go / no-go pour le palier 2 | à décider | acquéreur |
| Hébergeur et outil d'infrastructure | à décider | acquéreur, US-054 et US-070 |
| Chiffrage des postes ci-dessus | à produire une fois l'hébergeur choisi | développement et acquéreur |

## Ce qui conditionne la décision

| Story | Apport |
| --- | --- |
| US-086 | RTO et RPO : si le palier 1 les tient, le palier 2 n'est pas nécessaire |
| US-070, US-054 | hébergeur, donc les tarifs |
| US-090, US-091 | prérequis et documentation, livrés |

## Validation

| | Nom | Date | Signature |
| --- | --- | --- | --- |
| Palier retenu : | | | |
| Go / no-go : | | | |
