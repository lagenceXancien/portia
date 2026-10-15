# Exploitation locale : conservation, surveillance et restauration

Ces mécanismes ne constituent pas une qualification de production. Les durées commerciales et les seuils restent à faire valider. Les preuves locales sont détaillées dans `closure-status.md`.

## Conservation

Le profil expose `retention.version`, puis les règles `platform`, `offers.<identifiant>`, `workspaces.<identifiant>`. Chaque niveau peut préciser les catégories `traces`, `provider`, `accounting`, `deliverables` avec `days`, `minimum_days`, `maximum_days`. La plateforme doit autoriser explicitement `workspace_override_allowed` pour accepter un réglage d’espace. Les contraintes descendantes ne peuvent pas élargir celles de la plateforme ; un conflit est refusé.

Une durée absente reste inconnue et bloque la tâche correspondante. Les nouveaux départs de production exigent les quatre durées et une version. Le champ historique `trace_retention_days` n’est plus utilisé pour décider des effacements ; il ne remplit pas une politique manquante.

À la fin d’une tentative, quatre tâches persistées distinctes sont créées atomiquement. Elles revérifient échéance et obligations de conservation avant exécution. Les traces peuvent être supprimées alors que la consommation fournisseur reste inconnue ; les éléments comptables restent séparés. L’échéance des livrables les place en revue Privacy : elle ne vaut pas autorisation de suppression ou de republication.

Le propriétaire d’espace fournit son avis sur une version précise. La plateforme approuve ou refuse avec justification. Une modification de la version invalide l’examen. Les incidents, reprises de nettoyage, politiques versionnées et adoptions justifiées des anciennes ressources sont accessibles dans l’administration Missions.

## Surveillance

### Supervision Windows locale

`powershell -NoProfile -File scripts/install-temporal-local-supervisor.ps1` installe la tâche utilisateur **Avatawork Temporal local**. Elle lance les workers à l'ouverture de session et vérifie le dispatch chaque minute. Une demande nouvelle attend le prochain passage (environ une minute, plus les contrôles de santé et le démarrage éventuel des workers). Le compte Windows doit rester connecté.

Le script `scripts/ensure-temporal-local.ps1` vérifie le worker Missions avant le dispatch et contrôle le code de sortie de la commande. Un défaut de pollers sur la file Veille est signalé comme dégradation sans bloquer les Missions. Un worker RoadRunner garde le PHP chargé à son démarrage : quand un fichier `src/**/*.php` ou `config/**/*.yaml` a changé depuis le passage précédent (`var/temporal/workers-code-stamp.txt`), les workers Missions et Veille sont rechargés (`rr reset`, sortie dans `var/temporal/workers-reload.*`). Une correction s'applique donc aux demandes au plus une minute après l'enregistrement ; pour ne pas attendre, `.rr/rr.exe reset -c config/temporal/missions-rr.yaml`. Consulter `var/temporal/supervisor-status.json`, `var/temporal/missions-dispatch.log` et le résultat de la tâche Windows pour diagnostiquer un arrêt.

Le coût réglé d'une mission liée au chat est reporté par delta dans le coût de la conversation, dans la même transaction que sa révision. Les rejeux n'ajoutent pas une seconde fois le coût, et cette projection ne modifie pas le portefeuille. Pour une conversation historique précise, vérifier avec `php scripts/reconcile-agent-conversation-costs.php --conversation=<uuid>`, puis ajouter `--apply` pour réparer son compteur. L'application exige un identifiant explicite et ne permet pas de réparation globale en écriture.

### Mesures

`AGENT_WORK_OTEL_ENDPOINT` active l’envoi des métriques par le transport OTLP existant. Le dispatcher enregistre aussi un battement local. Configurer `dispatcher_max_staleness_seconds` avec un seuil d’exploitation validé ; sans ce seuil, une intégration activée ne satisfait pas la sonde de disponibilité du dispatcher.

Les mesures comptent les états des tentatives, opérations, transferts, notifications et nettoyages, les missions sans suivi et le retard des travaux. Elles ne contiennent ni consigne, ni document, ni nom de fichier, ni identifiant personnel. Les seuils et alertes du collecteur restent une configuration d’exploitation ; les mesures simulées n’établissent aucune capacité du VPS.

## Sauvegarde SQLite et fichiers privés locaux

Prérequis : mettre l’application en maintenance, empêcher toutes les écritures HTTP et les synchronisations, suspendre les déclenchements et arrêter les workers après résolution des opérations en cours. Désactiver seulement les nouveaux départs de Missions ne suffit pas : d’autres services peuvent écrire dans la bibliothèque. Le drapeau `--writers-paused` est l’attestation de l’opérateur, pas un verrou automatique de l’application.

Depuis la racine du dépôt, utiliser des chemins absolus vers la base SQLite et le répertoire privé effectifs de cet environnement :

```powershell
php bin/missions-backup.php --database="C:/recette/database.sqlite" --private="C:/recette/private" --bundle="C:/backups/avatawork-2026-09-12" --writers-paused
php bin/missions-backup.php --bundle="C:/backups/avatawork-2026-09-12" --restore-to="C:/restores/avatawork-validation"
```

Le répertoire de destination doit être nouveau. La copie comprend un instantané SQLite, les fichiers privés et un manifeste de tailles/empreintes SHA-256. La restauration vérifie les empreintes, refuse les chemins sortant de la copie et contrôle l’intégrité SQLite. Elle n’écrase pas un environnement existant. L’application doit rester arrêtée pendant la réaffectation conjointe de la base restaurée et du répertoire `private` restauré, puis les permissions et téléchargements doivent être vérifiés avant reprise des écritures.

Ne pas démarrer un clone restauré avec les identifiants fournisseur de l’environnement d’origine : ses sessions et commandes pourraient être encore actives. Isoler ses secrets et rapprocher les effets externes avant réactivation. La copie contient des données privées ; la conserver dans le stockage de sauvegarde autorisé avec ses contrôles d’accès.

Le test `MissionBackupTest` exerce la restauration conjointe après modification de la base et des fichiers, puis le refus d’une copie corrompue. Le banc MySQL produit un dump transactionnel et restaure conjointement base et fichiers privés. Le banc S3 isolé vérifie écriture, lecture, suppression, sauvegarde et restauration par l’adaptateur Flysystem existant.

## Banc MySQL jetable

Après démarrage de Docker Desktop et avec `pdo_mysql` disponible dans le PHP local :

```powershell
node scripts/qa-agents-mysql.mjs
```

Le script crée un projet Compose unique, un serveur MySQL 8.4 lié uniquement à `127.0.0.1` sur un port aléatoire, des mots de passe temporaires et un répertoire applicatif isolé. Il refuse une base non vide ou un autre nom de base. Il applique les migrations historiques, ajoute une mission et une opération anciennes de test, puis vérifie leur mise à niveau et le rejeu des migrations. Les connexions sont renouvelées après les changements de schéma MySQL, dont les validations implicites ne doivent pas être réutilisées comme transaction métier.

La migration historique du journal d’audit crée des triggers. Le conteneur active `log_bin_trust_function_creators` pour son utilisateur limité à la base de test. En recette et en production, l’administrateur devra définir les droits et paramètres nécessaires à cette migration ; ce script ne modifie aucun serveur existant.

Les contrôles Billing utilisent les services et le portefeuille réels sur des comptes fictifs : règlement, surcoût absorbé, restitution, rejeu, archive comptable. Deux processus PHP indépendants tentent ensuite de consommer une même enveloppe, puis de restituer les mêmes crédits. Le résultat attendu est une seule mission admise et une seule écriture de restitution. Les coûts fournisseur sont simulés ; aucun appel payant n’est effectué.

Le bloc de nettoyage supprime uniquement le projet Compose créé par cette exécution et son répertoire temporaire. Le rapport `var/reports/agents-api-mysql-tests.txt` consigne la campagne locale du 12 septembre, réussie sur MySQL 8.4.11. Ce banc ne couvre pas encore les courses entre toutes les variantes de lancement, extension, annulation et règlement, ni les sauvegardes MySQL ou le stockage S3.
