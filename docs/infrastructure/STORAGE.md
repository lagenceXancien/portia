# Stockage objet des fichiers

**Statut dans la version fusionnée (branche `fusion/v51`) : reporté après l'ouverture du 28/10.** La version fusionnée garde les fichiers sur le disque du serveur (stockage local seulement) : le code S3 de la remédiation n'y est pas repris et la sonde du stockage objet a été retirée des contrôles de santé. Ce qui suit décrit la branche du lot 2. Voir [FUSION-V51.md](../audit/remediation/FUSION-V51.md).

Comment les fichiers des utilisateurs sont stockés, protégés, migrés et
supprimés (US-071 à US-076). Les comportements décrits ont été vérifiés le
29/09/2026 sur un serveur S3 réel ; les preuves sont dans le
[dossier de remédiation](../audit/remediation/US-071-object-storage.md).

Documents liés : [déploiement](DEPLOYMENT.md),
[environnement d'exécution](README.md),
[sécurité](../developer/SECURITY.md).

## 1. Deux modes de stockage

| | `STORAGE_DRIVER=local` | `STORAGE_DRIVER=s3` |
| --- | --- | --- |
| Emplacement | disque du serveur | bucket privé compatible S3 |
| Fichiers générés et téléversés | `public/uploads`, servis par le serveur web | préfixe `uploads/` du bucket |
| Fichiers privés | `var/private/uploads` | préfixe `private/uploads/` |
| Embeddings | `var/private/embeddings` | préfixe `private/embeddings/` |
| Accès à un fichier par son URL | sans contrôle | contrôle d'accès par l'application, puis URL signée |
| Chiffrement au repos | celui du disque | celui du stockage, vérifié |
| Plusieurs instances applicatives | non : le disque n'est pas partagé | oui |

Le mode `local` reste le défaut. Il convient au développement et à une
installation sur une seule machine. La production vise `s3`.

## 2. Configuration

| Variable | Rôle |
| --- | --- |
| `STORAGE_DRIVER` | `local` ou `s3` |
| `S3_BUCKET`, `S3_REGION` | bucket et région |
| `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY` | identifiants ; le secret vient du gestionnaire de secrets |
| `S3_ENDPOINT` | adresse du fournisseur ; vide pour Amazon S3 |
| `S3_PUBLIC_ENDPOINT` | adresse vue par les navigateurs, si elle diffère |
| `S3_USE_PATH_STYLE_ENDPOINT` | `true` pour un fournisseur qui adresse le bucket par chemin |
| `S3_SERVER_SIDE_ENCRYPTION` | `AES256` ou `aws:kms`, obligatoire en production (C2-06) ; vide toléré hors production si le fournisseur chiffre tout par défaut |
| `S3_SIGNED_URL_TTL` | durée de validité d'une URL signée, 30 à 3600 secondes, 300 par défaut |
| `S3_INSECURE_ENDPOINT_ALLOWED` | accepte `http` en production ; recette locale seulement |

L'application refuse de démarrer si `STORAGE_DRIVER=s3` et que le bucket,
la région ou les identifiants manquent, si la durée de validité est hors
bornes, ou si une adresse est en `http` avec `ENVIRONMENT=prod`.

Le compte utilisé n'a besoin que de lire, écrire, lister et supprimer les
objets de ce bucket. Il n'a besoin d'aucun droit sur la configuration du
bucket, sauf pour la commande de vérification, qui lit le versionnement et
les règles de cycle de vie.

Aucune liste de contrôle d'accès n'est envoyée avec un objet : le bucket est
privé et sa politique décide. Les buckets dont les ACL sont désactivées, cas
par défaut chez la plupart des fournisseurs, sont donc compatibles.

### Vérifier le bucket

```bash
php bin/console app:storage:check
```

| Contrôle | Attendu |
| --- | --- |
| `bucket` | le bucket existe et répond |
| `anonymous read` | lecture sans signature refusée |
| `signed read` | lecture avec une URL signée acceptée |
| `encryption at rest` | algorithme de chiffrement rapporté par le stockage |
| `versioning` | état du versionnement |
| `lifecycle rules` | nombre de règles de cycle de vie |

Code de sortie différent de zéro si un contrôle échoue.

## 3. Accès aux fichiers

### L'adresse d'un fichier ne change pas

Un fichier garde l'adresse `https://<domaine>/uploads/<clé>`, dans les deux
modes. Les adresses déjà enregistrées en base, dans les projets et dans les
présentations restent valables après la migration.

### Ce qui se passe à chaque demande

```
navigateur ──► /uploads/<clé> ──► application : contrôle d'accès
                                      │ refus ou fichier absent : 404
                                      ▼
                          redirection 302 vers le stockage,
                          URL signée valable S3_SIGNED_URL_TTL secondes
```

Le serveur web envoie à l'application toute demande `/uploads/` à laquelle
il ne peut pas répondre depuis le disque. Un refus et un fichier absent
donnent la même réponse.

### Qui peut lire quoi

| Fichier | Lecture autorisée |
| --- | --- |
| Rattaché à un élément de bibliothèque, à un message, à une source, à un modèle ou à un import | utilisateur qui a le droit de lire cet élément ; administrateur |
| Sans enregistrement en base, image à la racine du stockage : logo, image de couverture, avatar | tout le monde : ce sont des ressources du site |
| Sans enregistrement en base, tout autre objet | personne sans adresse signée (C2-05) |
| Entrée temporaire envoyée à un fournisseur d'IA (`provider-input/`) | porteur d'une URL signée uniquement |
| Zones privées `private/` | jamais par URL ; lecture par l'application seulement |

Un fichier n'a pas de propriétaire propre. Le droit vient de l'élément qui
le référence : les règles existantes de la bibliothèque, des sources et des
modèles s'appliquent sans changement.

### URL signées par l'application

L'API remet à un appelant déjà autorisé une adresse signée, du type
`/uploads/<clé>?expires=…&signature=…`. Elle ouvre ce fichier, et lui seul,
jusqu'à son expiration, sans session. Elle sert aux clients d'API, aux
pages publiques de partage et aux fournisseurs d'IA qui doivent lire un
fichier.

| Usage | Durée de validité |
| --- | --- |
| Réponse d'API | `S3_SIGNED_URL_TTL` |
| Page publique de partage | 3600 secondes |
| Entrée envoyée à un fournisseur d'IA | 3600 secondes |

### Contenu actif

Les fichiers `.php`, `.html`, `.svg`, `.js` et assimilés ne sont jamais
affichés ni exécutés depuis `/uploads/`. Le serveur web les refuse ; le
stockage objet les remet en téléchargement seulement.

## 4. Rétention, suppression et versionnement

Les durées de conservation sont une décision du délégué à la protection
des données. Elles ne sont pas fixées dans le code. Voir la note
[US-073](../audit/remediation/US-073-storage-retention-decision.md).

Ce que fait l'application aujourd'hui :

- la suppression d'un élément supprime son fichier dans le stockage qui le
  contient ;
- l'effacement d'un compte (`app:privacy:erasure`) supprime ses fichiers et
  ses embeddings, y compris ceux écrits avant un changement de stockage ;
- les entrées temporaires de fournisseur sont balayées par
  `app:security:sweep-luma-inputs`.

Ce qui dépend du bucket, et donc de la décision : règles de cycle de vie,
versionnement, verrouillage d'objets. Si le versionnement est activé, une
suppression laisse les anciennes versions : l'effacement demandé par une
personne n'est alors complet qu'avec une règle qui purge ces versions.

## 5. Migrer les fichiers existants

La commande copie les trois zones du disque vers le bucket. Chaque fichier
est copié, relu et comparé (taille et empreinte SHA-256) avant que son
enregistrement en base ne change.

| Étape | Commande | Effet |
| --- | --- | --- |
| 1. Configurer | variables `S3_*`, `STORAGE_DRIVER=s3`, redémarrage | les nouveaux fichiers vont au bucket ; les anciens restent lisibles sur le disque |
| 2. Vérifier le bucket | `php bin/console app:storage:check` | tous les contrôles à `OK` |
| 3. Simuler | `php bin/console app:storage:migrate` | liste ce qui sera copié, n'écrit rien |
| 4. Copier | `php bin/console app:storage:migrate --execute` | copie, vérifie, met à jour la base ; les sources sont gardées |
| 5. Contrôler | relire le journal, tester l'application | |
| 6. Libérer le disque | `php bin/console app:storage:migrate --execute --delete-source` | supprime chaque source dont la copie est prouvée |

Tant que l'étape 6 n'est pas faite, les fichiers restent aussi sur le disque
et le serveur web continue de les servir sans contrôle. Le contrôle d'accès
ne s'applique à un fichier qu'une fois sa source supprimée.

Propriétés de la commande :

| Propriété | Comportement |
| --- | --- |
| Simulation | mode par défaut ; rien n'est écrit sans `--execute` |
| Reprise | relançable à tout moment ; un fichier déjà copié est seulement vérifié |
| Lots | `--limit=N` traite au plus N fichiers par zone |
| Conflit | un fichier différent déjà présent dans la cible n'est jamais écrasé |
| Zones | `--area=uploads`, `private-uploads`, `private-embeddings` ou `all` |
| Journal | une ligne JSON par fichier dans `var/log/storage-migration-*.jsonl`, droits `600` |
| Code de sortie | différent de zéro en cas d'échec, de conflit ou d'enregistrement sans fichier |

Le journal contient la clé, la taille, l'empreinte, le type et le résultat
de chaque fichier. Il ne contient jamais le contenu d'un fichier.

## 6. Retour arrière

```bash
php bin/console app:storage:migrate --direction=to-local --execute
# puis STORAGE_DRIVER=local et redémarrage
```

Les fichiers reviennent sur le disque avec les mêmes vérifications, et les
enregistrements pointent de nouveau vers le stockage local. Les objets du
bucket sont gardés tant que `--delete-source` n'est pas demandé.

## 7. Supervision

- `/health/ready` interroge le bucket : il répond 503 si le stockage est
  injoignable. `/health/live` n'en dépend pas.
- Le client S3 abandonne une connexion au bout de 5 secondes et fait deux
  tentatives : une sonde ne reste pas bloquée.
- Les pages de l'application restent disponibles pendant une panne du
  stockage ; seuls les fichiers ne le sont plus.

## 8. Recette locale

Le fichier `docker-compose.override.yml` fournit un stockage compatible S3,
SeaweedFS, démarré seulement sur demande. Dans `.env` :

```dotenv
STORAGE_DRIVER=s3
S3_BUCKET=avatawork
S3_REGION=us-east-1
S3_ENDPOINT=http://storage:8333
S3_PUBLIC_ENDPOINT=http://127.0.0.1:8333
S3_ACCESS_KEY_ID=<openssl rand -hex 8>
S3_SECRET_ACCESS_KEY=<openssl rand -hex 24>
S3_USE_PATH_STYLE_ENDPOINT=true
S3_SERVER_SIDE_ENCRYPTION=AES256
S3_INSECURE_ENDPOINT_ALLOWED=true
STORAGE_ENCRYPTION_KEY=<openssl rand -hex 32>
```

```bash
docker compose --profile s3 up -d --build
docker compose exec -u www-data app php bin/console app:storage:check --create-bucket
```

Ce conteneur ne sert qu'à la recette. La production utilise le fournisseur
retenu dans la note
[US-070](../audit/remediation/US-070-object-storage-provider-decision.md).

MinIO, cité par le plan de remédiation, n'est plus utilisable : ses images
ont été retirées des registres publics en octobre 2025 et son dépôt est
archivé depuis avril 2026.

## 9. Tests

```bash
php vendor/bin/phpunit --configuration phpunit.s3.xml
```

La suite `tests/Integration/S3` demande un serveur S3 décrit par les
variables `S3_*`. La CI de la branche du lot 2 l'exécutait dans le job
`object-storage-integration`, sur la même image que la recette ; ce job est
absent de la CI fusionnée.

## 10. Limites connues

- **Avant suppression des sources**, les fichiers migrés restent servis par
  le serveur web sans contrôle.
- **Objets sans enregistrement en base** : refusés par défaut (C2-05). Seule
  une image à la racine du stockage, nommée par l'application, est servie
  sans enregistrement : ce sont les ressources du site (logo, couverture,
  avatar). Un objet dont l'enregistrement a été supprimé sans que l'objet le
  soit ne devient donc pas lisible par qui connaît sa clé.
- **Fichiers privés** : ils sont lus par l'application et transmis au
  navigateur par elle, en mémoire. Un fichier très volumineux coûte de la
  mémoire et du temps.
- **Adresse du stockage** : la redirection révèle le nom du bucket et
  l'adresse du fournisseur à la personne autorisée.
