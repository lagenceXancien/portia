# Plan de reprise après sinistre

Scénarios de sinistre et procédure de reprise pour chacun (US-087).

**Statut : version de travail.** Le plan ne peut pas être validé tant que
deux éléments manquent :

| Élément manquant | Story | Ce qu'il bloque |
| --- | --- | --- |
| Objectifs RTO et RPO | US-086, acquéreur | les délais à tenir pour chaque scénario |
| Délais de remplacement par service | US-132, décisions de l'acquéreur | la partie technique est rédigée dans SERVICE_CONTINUITY.md ; les délais acceptables restent à fixer |

Les colonnes « communication » et les noms des responsables sont à remplir
par l'acquéreur : ni le canal, ni les délais d'information, ni les
personnes ne sont décidés.

Documents liés : [sauvegardes](BACKUP.md),
[déploiement](DEPLOYMENT.md), [haute disponibilité](HIGH_AVAILABILITY.md),
[sécurité](../developer/SECURITY.md).

## 1. Ce sur quoi le plan s'appuie

| Moyen | État |
| --- | --- |
| Sauvegarde chiffrée de la base et des fichiers, copie hors site | livrée, restauration prouvée le 30/09/2026 |
| Procédure de déploiement et de retour arrière | livrée, rejouée |
| Secrets de l'application dans un gestionnaire de secrets | **à mettre en place** ; sans eux, une base restaurée est en partie illisible |
| Clé privée des sauvegardes, en deux exemplaires | **à mettre en place** |
| Supervision et alertes | à mettre en place, voir HIGH_AVAILABILITY.md |
| Serveur de secours | non prévu ; dépend du RTO |

## 2. Rôles

| Rôle | Responsabilité | Titulaire |
| --- | --- | --- |
| Responsable de l'incident | décide de déclencher le plan, arbitre | à désigner |
| Exploitation | exécute les procédures techniques | à désigner |
| Communication | informe les utilisateurs et les clients | à désigner |
| Délégué à la protection des données | évalue l'obligation de notification | à désigner |

## 3. Étapes communes

Tout scénario suit les mêmes étapes. Les paragraphes suivants ne donnent
que ce qui est propre à chacun.

| Étape | Action | Contrôle |
| --- | --- | --- |
| 1. Qualifier | identifier le scénario, l'heure de début, l'étendue | |
| 2. Décider | déclencher le plan ; noter l'heure | |
| 3. Informer | premier message aux utilisateurs | à définir |
| 4. Restaurer ou redéployer | procédure du scénario | |
| 5. Vérifier la santé | `/health/ready` en 200 ; connexion ; ouverture d'un fichier ; `php bin/console app:security:verify-audit-log` | tous réussis |
| 6. Retour à la normale | relancer les minuteurs de sauvegarde ; lancer une sauvegarde ; `scripts/backup/check.sh` | réussi |
| 7. Clore | message de fin ; compte rendu : cause, durée, données perdues, actions | |

## 4. Scénarios

### 4.1 Panne du serveur

| | |
| --- | --- |
| Signes | site injoignable ; `/health/live` sans réponse |
| Restauration | si le serveur redémarre : les conteneurs repartent seuls, passer à l'étape 5. Sinon : nouveau serveur, puis procédure de BACKUP.md, paragraphe 9 |
| Redéploiement | même commit que celui du manifeste de la sauvegarde |
| Perte de données | depuis la dernière sauvegarde, si le disque est perdu |
| Durée mesurée | 151 s de la reconstruction à l'application saine, serveur déjà disponible, sur un petit volume |
| Communication | à définir |
| Retour à la normale | étape 6 ; faire pointer le nom de domaine sur le nouveau serveur |

### 4.2 Perte ou corruption de la base

| | |
| --- | --- |
| Signes | `/health/ready` : `database` en échec ; erreurs SQL dans `var/log/error-*.log` |
| Avant toute action | arrêter l'application ; conserver une copie du volume de la base pour l'analyse |
| Restauration | `scripts/backup/restore.sh --latest --yes --replace-existing`, ou `--offsite <date>` |
| Redéploiement | aucun si le code n'a pas changé |
| Perte de données | depuis la sauvegarde restaurée |
| Point d'attention | avec le stockage objet, les fichiers créés après la sauvegarde restent dans le bucket sans enregistrement ; ceux supprimés depuis sont à rétablir depuis leurs versions |
| Communication | à définir ; préciser la période dont les données sont perdues |
| Retour à la normale | étape 6 |

### 4.3 Perte de fichiers

| | |
| --- | --- |
| Signes | fichiers en erreur 404 ; `/health/ready` : contrôle du stockage en échec |
| Stockage local | restaurer le jeu complet, base comprise, pour garder base et fichiers cohérents |
| Stockage objet | rétablir les versions précédentes des objets, voir BACKUP.md, paragraphe 8 |
| Contrôle | `php bin/console app:storage:migrate` en simulation liste les enregistrements sans fichier |
| Communication | à définir |
| Retour à la normale | étape 6 |

### 4.4 Compromission

| | |
| --- | --- |
| Signes | alerte de sécurité ; chaîne d'audit rompue ; secret trouvé hors de son coffre ; comportement anormal |
| Avant toute action | isoler le serveur du réseau sans l'éteindre ; conserver disques et journaux ; ne pas détruire les anciennes clés avant la fin de l'analyse |
| Restauration | sur un **nouveau** serveur, depuis une sauvegarde antérieure à l'intrusion ; le serveur compromis n'est pas réutilisé |
| Secrets à renouveler | `JWT_TOKEN`, ce qui déconnecte tous les utilisateurs ; mots de passe de la base ; identifiants S3 de l'application et des sauvegardes ; clés des fournisseurs IA, de paiement et de courriel ; clé de chiffrement des sauvegardes si le serveur détenait une phrase secrète |
| Trousseaux | `BYOK_KEK_KEYRING` et `AUDIT_LOG_HMAC_KEYS` : ajouter une nouvelle version, garder les anciennes pour relire l'existant |
| Redéploiement | depuis le dépôt, à un commit vérifié |
| Obligations | évaluation par le délégué à la protection des données ; une violation de données personnelles peut devoir être notifiée à l'autorité de contrôle sous 72 heures |
| Communication | à définir, avec le conseil juridique |
| Retour à la normale | étape 6, après analyse de la cause et correction |

La sécurité applicative et la conduite d'incident sont détaillées dans
[SECURITY.md](../developer/SECURITY.md).

### 4.5 Erreur de déploiement

| | |
| --- | --- |
| Signes | `/health/ready` en échec après une mise à jour ; refus de démarrage ; erreurs nouvelles |
| Sans migration de schéma | retour au commit précédent, DEPLOYMENT.md, paragraphe 5 |
| Avec migration incompatible | restaurer la sauvegarde prise avant la mise à jour, puis redéployer le commit précédent |
| Prévention | `scripts/backup/backup.sh` est la première étape de la mise à jour, DEPLOYMENT.md, paragraphe 4 |
| Perte de données | aucune sans migration ; depuis la sauvegarde sinon |
| Communication | à définir |
| Retour à la normale | étape 6 ; la mise à jour est rejouée en recette avant une nouvelle tentative |

### 4.6 Panne d'un fournisseur d'IA

| | |
| --- | --- |
| Signes | générations en échec ; erreurs du fournisseur dans les journaux |
| Comportement actuel | la génération échoue ; les crédits réservés sont libérés par les tâches planifiées ; le reste de l'application fonctionne |
| Repli | [SERVICE_CONTINUITY.md](SERVICE_CONTINUITY.md), paragraphes 2 à 4 : réaffecter les modèles à un autre fournisseur ; délai acceptable à décider |
| Restauration, redéploiement | aucun |
| Communication | à définir |
| Retour à la normale | au rétablissement du fournisseur ; aucune action sur les données |

### 4.7 Panne du prestataire de paiement

| | |
| --- | --- |
| Signes | paiements en échec ; webhooks absents |
| Comportement actuel | les achats échouent ; les abonnements en cours restent actifs localement ; l'application n'est informée que des annulations |
| Repli | [SERVICE_CONTINUITY.md](SERVICE_CONTINUITY.md), paragraphe 5 : activer une autre passerelle pour les nouveaux achats ; les abonnements existants ne migrent pas |
| Restauration, redéploiement | aucun |
| Après la panne | rapprocher les paiements avec le prestataire : l'application ne rejoue pas d'elle-même un webhook perdu |
| Communication | à définir |

## 5. Ce qui reste à faire pour valider le plan

| Action | Responsable |
| --- | --- |
| Fixer RTO, RPO et rétention | acquéreur, US-086 |
| Fixer les délais de remplacement et les fournisseurs de secours | acquéreur, US-132 |
| Désigner les titulaires des rôles | acquéreur |
| Définir les messages et les canaux de communication | acquéreur |
| Mettre les secrets et la clé privée de sauvegarde en lieu sûr | acquéreur et exploitation |
| Planifier le premier test du plan | acquéreur et exploitation, US-088 |
| Intégrer le plan au runbook | développement, US-141 |
