# US-087 à US-092 — Architecture cible, plusieurs instances, haute disponibilité, plan de reprise

Date : 2026-09-30. Journal de l'essai :
[US-090-cron-single-run-log.txt](US-090-cron-single-run-log.txt).

## État des stories

| Story | Sujet | État |
| --- | --- | --- |
| US-087 | Plan de reprise | [version de travail](../../infrastructure/DISASTER_RECOVERY.md) ; **ne peut pas être validé** sans US-086 ni US-132 |
| US-088 | Calendrier des tests | [note de décision](US-088-recovery-test-schedule-decision.md) prête, **décision de l'acquéreur attendue** ; l'intégration au runbook attend US-141 |
| US-089 | Architecture cible | [faite](../../infrastructure/TARGET_ARCHITECTURE.md) |
| US-090 | Prêt pour plusieurs instances | tâches planifiées corrigées et prouvées ; liste des prérequis livrée ; **sept écarts applicatifs restent à traiter** avant d'ajouter une instance |
| US-091 | Documentation haute disponibilité | [faite](../../infrastructure/HIGH_AVAILABILITY.md) |
| US-092 | Plan de mise en œuvre | [note de décision](US-092-high-availability-decision.md) prête, sans chiffrage, **décision de l'acquéreur attendue** |

## US-089 — Critères

| Critère | Emplacement |
| --- | --- |
| Schéma d'architecture cible | TARGET_ARCHITECTURE.md, paragraphe 1 |
| Composants avec et sans état : application, base, fichiers, sessions, cache | paragraphe 2 |

## US-090 — Critères

Le livrable de la fiche est une liste de prérequis d'infrastructure.

| Critère | Résultat |
| --- | --- |
| Répartiteur, plusieurs instances | prérequis listés, TARGET_ARCHITECTURE.md paragraphe 5 ; non déployé, aucun hébergeur n'est choisi |
| Stockage objet partagé | livré par EP-05 |
| Sessions partagées | déjà sans état : JWT signé, révocation en base |
| Cache partagé | **non** : cache sur le disque de chaque instance, écart listé |
| Tâches planifiées exécutées une seule fois | **corrigé et prouvé**, voir ci-dessous |
| Base managée, secrets et journaux centralisés | prérequis listés ; à fournir par l'hébergement |

### Tâches planifiées

Constat de la fiche confirmé : `docker/supervisord.conf` lance
`cron-runner.sh` dans chaque conteneur. `cron.php` demande désormais
l'exécution à la base par `CronRunGuard` : verrou nommé MySQL, plus un
intervalle minimal de 45 s entre deux exécutions. Aucune instance n'est
désignée : si celle qui exécutait tombe, une autre prend le relais.

Essai avec trois conteneurs PHP 8.2 sur la même base MySQL 8.0.46 (exécuté sur 8.0 ; à rejouer sur 8.4), boucles
décalées de 20 s, 175 s d'observation :

| | Exécutions des tâches |
| --- | --- |
| Avant, `cron.php` du commit précédent | 9 |
| Après | 3 |

| Test automatisé | Ce qu'il prouve |
| --- | --- |
| `testOnlyOneInstanceRunsAtATime` | deux sessions de base : la seconde est refusée tant que la première exécute |
| `testRunIsRefusedWhenAnotherInstanceJustRan` | refus si la dernière exécution a moins de 45 s ; le verrou est rendu |
| `testRunIsGrantedOnceTheIntervalHasPassed` | exécution accordée une fois l'intervalle écoulé |
| `testInstanceThatDiesFreesTheRun` | une session coupée sans libération rend l'exécution |
| `testSingleMachineAlwaysRuns` | sur SQLite, l'exécution est toujours accordée |

| Suite | Résultat |
| --- | --- |
| Suite MySQL d'intégration | 39 tests réussis, dont 5 nouveaux |
| Suite PHPUnit complète | 1 533 tests réussis |
| Barrière de dette statique, Semgrep | aucune régression, aucun constat |

Limite : le verrou ne couvre que `cron.php`. Une tâche lancée par un autre
chemin n'est pas protégée. Plusieurs tâches n'ont toujours pas de
protection propre contre une exécution concurrente ; elles sont désormais
protégées par le verrou global.

### Écarts applicatifs restants

Relevés par lecture du code, détaillés dans TARGET_ARCHITECTURE.md,
paragraphe 5. Aucun n'a été corrigé ici.

| Écart | Gravité avec plusieurs instances |
| --- | --- |
| Limite de débit des commentaires publics dans le cache local | contrôle de sécurité affaibli |
| Registre des modèles IA écrit dans l'image | réglages incohérents entre instances |
| Extensions, thèmes et mise à jour écrits dans l'image | code différent entre instances |
| Témoin du balayage Luma sur le disque local | contrôle de santé en échec sur les instances qui n'exécutent pas les tâches |
| Cache sur le disque local | vidage partiel, chiffres décalés |
| Journaux dans `var/log` | dispersés |
| Migrations au démarrage sans verrou | à lancer une seule fois par le déploiement |

### Périmètre confirmé le 10/11/2026 (C-076)

Le registre des modèles n'est plus écrit dans l'image : il vit dans
`var/registry/registry.json`. Les quatre travaux applicatifs qui restent
avant une seconde instance, avec leur test d'acceptation, sont dans
[HIGH_AVAILABILITY.md, paragraphe 9](../../infrastructure/HIGH_AVAILABILITY.md) :
stockage objet partagé (C-103), cache partagé, migrations hors de
l'entrypoint, essai multi-instances de bout en bout.

### Constat hors périmètre

Vérifié dans le conteneur de recette : l'utilisateur web ne peut écrire ni
dans `extra/extensions`, ni dans `config/registry`, ni dans `vendor/`.
L'installation d'une extension et la modification du registre des modèles
depuis l'administration ne peuvent donc pas aboutir dans l'image Docker,
même avec une seule instance. Existait avant la remédiation ; à traiter
comme une story à part.

## US-091 — Critères

| Critère | Emplacement dans HIGH_AVAILABILITY.md |
| --- | --- |
| Failover de la base | paragraphe 2 |
| Réplication | paragraphes 2 et 3 |
| Sauvegardes | paragraphe 4 |
| Supervision | paragraphe 5 |
| Alertes | paragraphe 6 |
| Déploiement multi-environnements | paragraphe 7 |

Le document décrit l'existant et ce qui reste à fournir. Aucune bascule de
base n'a été essayée : il n'existe pas d'infrastructure répliquée.

## US-087 — Critères

| Critère | État |
| --- | --- |
| Sept scénarios : serveur, base, fichiers, compromission, déploiement, fournisseur IA, paiement | décrits |
| Restauration, redéploiement, vérification de santé, retour à la normale | décrits pour chacun |
| Communication aux utilisateurs | **à définir par l'acquéreur** |
| Repli en cas de panne d'un fournisseur | **attend US-132** |
| Délais à tenir | **attendent US-086** |
