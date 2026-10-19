# US-059 — Note de vérification du schéma MySQL et migration de données SQLite

Date : 2026-09-29. Schéma analysé : celui que produisent les 91 migrations
MySQL sur une base vide (MySQL 8.0.46 (exécuté sur 8.0 ; à rejouer sur 8.4)). Mesures de requêtes : recette
Docker, par `performance_schema`, pendant 120 appels authentifiés couvrant
28 routes d'API et 12 pages.

Cette note constate et recommande. Aucune recommandation n'a été appliquée
au schéma : chacune modifie des tables de production et relève d'une
décision.

## 1. Synthèse

| Sujet | Verdict | Détail |
| --- | --- | --- |
| Moteur, clés primaires | Conforme | 78 tables InnoDB, toutes avec clé primaire |
| Clés étrangères | Conforme, 8 colonnes à examiner | 154 clés, toutes indexées |
| Index | Conforme, 16 index redondants | 323 index dont 115 uniques |
| Jeu de caractères | Conforme | `utf8mb4` partout, sauf une table ASCII voulue |
| Collations | À unifier | deux collations `utf8mb4` coexistent |
| Compatibilité Doctrine | Écart connu et suivi | 55 instructions d'écart, dont 12 tables hors mapping |
| Transactions | Conforme | `REPEATABLE-READ`, verrous explicites là où il en faut |
| Performances | Non concluant à ce volume | aucune requête lente ; base de recette presque vide ; deux appels de confidentialité coûteux |
| Migration SQLite vers MySQL | Outillée et testée | script, procédure, 7 tests |

## 2. Index et contraintes

| Mesure | Valeur |
| --- | --- |
| Tables | 78 |
| Colonnes | 894 |
| Index | 323, dont 115 uniques |
| Clés étrangères | 154 : 112 `CASCADE`, 29 `SET NULL`, 13 `NO ACTION` |
| Déclencheurs | 2, sur `security_audit_log` |
| Contraintes `CHECK` | 1 |
| Colonnes de clé étrangère sans index | 0 |

**Index redondants.** Seize index sont le préfixe gauche d'un autre index
de la même table. Ils ne servent à aucune lecture et coûtent à chaque
écriture. Tables concernées : `assistant_data_unit`, `assistant_skill`,
`assistant_skill_data_unit`, `chatbot_data_unit`, `contact`,
`fal_kling_voice`, `federated_identity`, `message_file`,
`message_library_item`, `preset_data_unit`, `work_folder_contact`,
`work_folder_item`, `work_folder_link`, `work_folder_task`,
`work_folder_work`, `workspace_user`.

**Identifiants sans clé étrangère.** Huit colonnes binaires nommées `*_id`
n'ont pas de contrainte : cinq dans `conversation_generation_run`,
`credit_reservation.workspace_id`, `privacy_erasure_request.user_id` et
`work_folder_link.resource_id`. Pour les tables de confidentialité et
d'exécution, l'absence de contrainte peut être voulue, la ligne devant
survivre à la suppression de son parent. Ce choix n'est écrit nulle part.

## 3. Jeu de caractères et collations

| Collation | Tables | Colonnes |
| --- | --- | --- |
| `utf8mb4_unicode_ci` | 58 | 246 |
| `utf8mb4_0900_ai_ci` | 18 | 64 |
| `utf8mb4_bin` | 1 | 13 |
| `ascii_bin` | 1 | 2 |

Les 18 tables en `utf8mb4_0900_ai_ci` viennent de migrations qui ne
précisent pas de collation et prennent le défaut du serveur. Risque : une
jointure ou une comparaison entre deux colonnes texte de collations
différentes échoue avec l'erreur « Illegal mix of collations » ou ignore
l'index. Aucune jointure de ce type n'a été trouvée : les jointures passent
par des identifiants binaires. Le risque est donc latent, et dépend du
défaut du serveur cible.

## 4. Compatibilité Doctrine et MySQL

`orm:validate-schema` : mapping correct, schéma non synchronisé.
`orm:schema-tool:update --dump-sql` produit 55 instructions.

| Nature de l'écart | Nombre | Lecture |
| --- | --- | --- |
| `DROP TABLE` | 12 | tables gérées en SQL direct, inconnues du mapping |
| `DROP FOREIGN KEY` | 7 | clés de ces mêmes tables |
| `RENAME INDEX` | 24 | noms choisis dans les migrations, sans effet fonctionnel |
| `CHANGE`, commentaire de type | 8 | anciens commentaires `DC2Type`, ignorés par DBAL 4 |
| `CHANGE`, valeur par défaut ou collation | 3 | la base porte un défaut que le mapping n'a pas |
| Index unique contre index simple | 1 | `fal_kling_voice` : unique en base, simple dans le mapping |

**Risque principal.** Exécuter `orm:schema-tool:update --force` sur la
production supprimerait douze tables, dont le journal d'audit de sécurité,
les réservations de crédits et les demandes d'effacement. La documentation
l'interdit désormais explicitement, et l'écart est figé par un test : toute
nouvelle différence fait échouer la CI.

Tables hors mapping : `assistant_skill`, `assistant_skill_data_unit`,
`canvas_documents`, `conversation_generation_run`, `credit_reservation`,
`privacy_erasure_asset`, `privacy_erasure_outbox`,
`privacy_erasure_request`, `privacy_legal_hold`, `security_audit_head`,
`security_audit_log`, `security_rate_limit`.

**Écart entre SQLite et MySQL.** Quatre tables n'existent que dans MySQL :
`assistant_skill`, `assistant_skill_data_unit`, `canvas_documents`,
`security_rate_limit`. Les fonctions correspondantes ne peuvent pas
fonctionner sur une installation SQLite.

Le SQL écrit à la main pour les deux moteurs (`GREATEST` ou `MAX`,
`ON DUPLICATE KEY UPDATE` ou `ON CONFLICT`) est maintenant exécuté sur
MySQL par la suite d'intégration.

## 5. Transactions

| Élément | Constat |
| --- | --- |
| Isolation | `REPEATABLE-READ`, défaut InnoDB |
| Transactions explicites | 26 appels `transactional`, 2 `beginTransaction` |
| Verrous pessimistes | 3 `FOR UPDATE`, 11 usages de verrou Doctrine |
| Verrou optimiste | 2 entités versionnées |
| Annulation | vérifiée sur MySQL : une transaction annulée ne laisse aucune ligne |

Les opérations sensibles à la concurrence (réservation de crédits,
compteurs du limiteur de débit, consommation d'une transaction OAuth) sont
atomiques ; elles sont testées sur MySQL.

## 6. Performances

Mesure sur la recette, 120 appels authentifiés :

| Mesure | Valeur |
| --- | --- |
| Formes de requêtes distinctes | 107 |
| Exécutions | 4413 |
| Temps SQL total | 1,6 s |
| Requête la plus lente | 5,5 ms |
| Journal des requêtes lentes | désactivé, seuil par défaut 10 s |

**Limite de la mesure.** La base de recette contient moins de cent lignes.
À ce volume, MySQL préfère lire une table entière plutôt qu'un index : les
29 formes de requêtes « sans index » relevées ne prouvent rien. Aucune
conclusion sur les performances en production ne peut être tirée sans un
jeu de données représentatif.

**Constat exploitable.** 72 % du temps SQL mesuré vient de l'introspection
du schéma (`information_schema`), soit 1,15 s sur 1,6 s. Elle vient des
services de confidentialité, appelés à la demande par l'utilisateur :

| Appel | Requêtes SQL | Temps SQL | Temps de réponse |
| --- | --- | --- | --- |
| Page ordinaire de l'application ou de l'administration | 13 | 6 à 8 ms | 40 à 60 ms |
| `GET /api/account/export` | 415 | 121 ms | 184 ms |
| `GET /api/account/erasure` | 708 | 206 ms | 290 ms |

Ces deux appels relisent la structure des tables à chaque fois. Leur coût
croît avec le nombre de tables, pas avec les données. La tâche planifiée,
elle, reste légère : 74 requêtes et 59 ms en deux minutes.

**Formes à surveiller à fort volume**, relevées à la lecture :

- les comptages de quota avec `OR` entre `workspace_id` et `user_id`, que
  MySQL ne peut pas résoudre avec un seul index ;
- les listes paginées de Doctrine, qui imbriquent deux sous-requêtes
  `DISTINCT` ;
- la table `option`, lue en entier à chaque requête HTTP.

## 7. Migration de données SQLite vers MySQL

Procédure : [docs/infrastructure/DATABASE.md](../../infrastructure/DATABASE.md),
paragraphe 10. Outil : `scripts/migrate-sqlite-to-mysql.php`, qui s'appuie
sur `src/Shared/Infrastructure/Database/`.

Essai de bout en bout sur une installation SQLite fraîche, remplie par les
entités de l'application :

| Étape | Résultat |
| --- | --- |
| Source | 25 utilisateurs, 25 espaces, 25 affiliations, 200 contenus, 10 événements d'audit |
| Simulation | 6 tables à copier, 286 lignes, 0 table bloquée, rien d'écrit |
| Exécution | 286 lignes copiées en 1 s, comptes identiques des deux côtés |
| Clés étrangères | aucune ligne orpheline |
| Fichier source | empreinte SHA-256 identique avant et après |
| Seconde exécution | refusée : `the MySQL table is not empty`, code de sortie 1 |
| Relecture par l'application sur MySQL | utilisateurs et espaces chargés par Doctrine, titres avec accents, idéogrammes et emoji intacts |
| Chaîne d'audit | 10 événements vérifiés sur MySQL après copie |
| Identifiants | 25 sur 25 stockés sur 16 octets |

À ce jour, aucune installation SQLite contenant des données de production
n'est connue pour Portia. La procédure est prête si le cas se présente.

## 8. Recommandations

| N° | Recommandation | Priorité proposée |
| --- | --- | --- |
| R1 | Activer le journal des requêtes lentes en production, seuil 1 s, et refaire cette revue sur un volume représentatif | Haute |
| R2 | Empêcher l'outil de schéma Doctrine de voir les douze tables hors mapping (filtre de schéma), en plus de l'interdiction documentée | Haute |
| R3 | Unifier les collations par une migration, après choix de la collation cible | Moyenne |
| R4 | Aligner le mapping de `fal_kling_voice` sur l'index unique de la base | Moyenne |
| R5 | Écrire pourquoi les huit colonnes `*_id` n'ont pas de clé étrangère, ou ajouter les contraintes | Moyenne |
| R6 | Mémoriser la structure des tables dans les services de confidentialité, pour ramener l'export et l'effacement à quelques dizaines de requêtes | Basse |
| R7 | Supprimer les seize index redondants | Basse |
| R8 | Décider du chiffrement TLS vers MySQL avec l'architecture de production | À traiter avec US-054 et US-055 |
