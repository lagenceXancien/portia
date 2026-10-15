# Worker Linux Claude Managed Agents

Ce worker n'a pas été exécuté dans Docker sur le poste de développement : le daemon est indisponible. Les tests Python portent sur le journal, la collecte et la reprise avec doubles de test. Une recette réelle et la politique réseau de l'hôte sont obligatoires avant publication d'un profil.

## Préparer l'hôte

Utiliser un hôte Linux dédié, Docker, Git et Python 3.12 ou supérieur. Installer `requirements.txt` dans un environnement virtuel du lanceur. Construire `Dockerfile` et publier l'image dans votre registre ; `AVATAWORK_WORKER_IMAGE` doit référencer un digest `@sha256:…`.

L'hôte doit fournir :

- Un stockage privé persistant réservé au lanceur, accessible au compte de service, avec **quota disque par session** et sauvegardes conformes à la conservation Avatawork.
- Un réseau Docker dédié avec filtrage effectif des sorties et des accès à l'hôte/métadonnées/cloud. Les noms `host`, `bridge`, `default` et `none` sont refusés ; le nom seul ne prouve pas le filtrage. La recette doit prouver le refus des destinations non autorisées et l'isolation entre sessions. Ne pas publier le profil avant cette preuve.
- Une route HTTPS joignable vers `/agent-work/worker` et l'accès à `api.anthropic.com` pour le SDK. Les montages Git sont préparés par le lanceur depuis les seules références autorisées.
- Un gestionnaire de services qui relance `launcher.py` après un arrêt. Envoyer SIGTERM pour laisser jusqu'à 45 secondes aux conteneurs afin de synchroniser la mémoire.

La construction de l'image et le téléchargement des dépendances sont des opérations de déploiement. Le SDK est épinglé à `anthropic==1.7.0`. Les dépendances métier supplémentaires doivent être intégrées à une image approuvée ; ne pas exposer le socket Docker à un sandbox.

## Variables du lanceur

```text
ANTHROPIC_ENVIRONMENT_ID=identifiant de l'environnement self_hosted
ANTHROPIC_ENVIRONMENT_KEY=identifiant technique limité à cet environnement
AVATAWORK_WORKER_URL=https://votre-application/agent-work/worker
AVATAWORK_WORKER_TOKEN=secret de liaison serveur/worker
AVATAWORK_WORKER_IMAGE=registre/image@sha256:digest
AVATAWORK_WORKER_NETWORK=reseau-dedie-filtre
AVATAWORK_WORKER_STATE=/srv/avatawork/claude-sessions
```

Le lanceur et le sandbox refusent une clé applicative `ANTHROPIC_API_KEY` ou `AGENT_WORK_ANTHROPIC_API_KEY`. Le conteneur reçoit les références de travail du SDK et les identifiants de son environnement, jamais la clé applicative ni le jeton du pont Avatawork. Le jeton Git est utilisé dans l'environnement éphémère de Git et ne figure pas dans l'URL distante enregistrée.

Dans le fichier `AGENT_WORK_PROFILE` du serveur :

```json
{
  "anthropic_workers": {
    "ENVIRONMENT_ID": {
      "secret_env": "AGENT_WORK_WORKER_LINUX",
      "workspace_ids": ["WORKSPACE_ID"]
    }
  }
}
```

La capacité publiée doit inclure `environment.worker_image` avec ce même digest. Le lanceur refuse une image différente de cette version.

`AGENT_WORK_WORKER_LINUX` contient le même secret que `AVATAWORK_WORKER_TOKEN`, au moins 32 caractères. Ne le placer ni dans le profil JSON ni dans une image.

## Cycle de vie

Le SDK officiel poll les unités de travail. Le lanceur vérifie la mission Avatawork, prépare les fichiers, puis lance un conteneur non privilégié : utilisateur 10001, root filesystem en lecture seule, capacités Linux retirées, 2 CPU, 2 Go de RAM, 256 processus, espaces temporaires limités.

Chaque session possède un journal hors des volumes visibles par le sandbox. Un conteneur existant est réconcilié avant toute relance. Les livrables ne sont acquittés qu'après leur stockage par Avatawork ; un échec d'envoi garde le journal en attente. Après redémarrage, le lanceur reprend cette collecte. Le serveur attend cet acquittement avant de clôturer la mission.

Les skills de l'API et la mémoire sont gérés par `EnvironmentWorker`. Les livrables doivent être écrits sous `/mnt/session/outputs` ; limite de 50 Mo par fichier dans le pont intégré. Le dépôt d'un fichier plus grand reste en réconciliation et doit être traité par lots/extraction.

Lorsqu'Avatawork demande la purge, le lanceur arrête le conteneur, supprime le répertoire de session vérifié, puis acquitte l'effacement. Tant que le worker n'est pas disponible ou que l'acquittement échoue, le serveur conserve `self_hosted_cleanup_pending`. L'archivage de données ne doit pas être présenté comme un effacement.

```sh
python test_launcher.py
python launcher.py
```

La clé d'environnement n'autorise pas l'usage général de l'application. L'auto-hébergement déplace l'exécution des outils ; les entrées et résultats continuent de transiter vers Claude.
