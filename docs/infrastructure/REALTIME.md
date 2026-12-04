# Serveur d'événements

Le serveur d'événements prévient un abonné (un ordinateur qui fait tourner
Portia Desktop, plus tard un navigateur) qu'il a quelque chose à lire, sans
qu'il ait à redemander toutes les quelques secondes. C'est une sonnette : la
base reste la seule vérité, un signal ne transporte aucune donnée.

**État au 04/12/2026.** Tout est livré éteint : sans `REALTIME_ENABLED`,
l'application tourne exactement comme avant. Allumé, le serveur n'admet encore
personne : la première façon d'y entrer (le jeton d'un ordinateur appairé)
arrive avec Portia Desktop. Rien n'est installé sur un serveur réel.

## 1. Les pièces

```text
abonné ──POST /connection/uni_sse──► Nginx ──► Centrifugo :3700   (tient les connexions)
                                                  │  « qui est-ce ? peut-il rester ? »
                                                  ▼  gRPC :3702
                                               RoadRunner ──► workers PHP (bin/realtime-worker.php)

application (requête, cron, worker) ──POST :3701/api + clé──► Centrifugo ──signal──► abonné
```

| Pièce | Rôle | Écoute |
| --- | --- | --- |
| Centrifugo 6.10.4 | tient les connexions ouvertes et distribue les signaux ; ne connaît ni la base ni le code | `127.0.0.1:3700` (abonnés, derrière Nginx), `127.0.0.1:3701` (API, santé, métriques : jamais routé) |
| RoadRunner 2025.1.15 | garde des workers PHP déjà démarrés pour répondre à Centrifugo | `127.0.0.1:3702` (gRPC) |
| Worker PHP | l'application elle-même : dit qui peut ouvrir une connexion, sur quels canaux, et qui peut la garder | — |
| Nginx | seule porte publique : `POST /connection/uni_sse`, rien d'autre | 443 |

Un seul transport : le flux d'événements envoyé par le serveur (SSE), ouvert
par un `POST`. Le WebSocket est désactivé. L'abonné ne fait qu'écouter : il ne
choisit pas ses canaux, ne publie rien, n'appelle rien.

## 2. Dans le code : le module `Realtime`

| Besoin | Ce qu'on demande | Règle |
| --- | --- | --- |
| Prévenir depuis un gestionnaire de requête | `Realtime\Application\AfterCommitSignal` | le gestionnaire n'enregistre pas en base : le signal part après l'enregistrement, et ne part pas si la réponse est une erreur (statut ≥ 400) |
| Prévenir depuis le cron, la console, un worker | `Realtime\Application\SignalInterface` | appeler **après** le `flush()` : un abonné qui arrive avant ne trouve rien |
| Couper un abonné tout de suite (révocation) | `SignalInterface::disconnect()` | ferme toutes ses connexions avec le code 4501 |
| Admettre un nouveau type d'abonné | une classe `ConnectionAuthenticatorInterface`, inscrite dans la collection de services sous le nom du type (`device`, `session`…) par le bootstrapper de son module | c'est elle qui choisit les canaux ; elle est rappelée toutes les 15 minutes pour chaque connexion ouverte |

Un signal ne lève jamais d'exception et n'attend jamais plus de 0,5 seconde
(`CentrifugoSignal::TIMEOUT`). Perdu, il n'est pas renvoyé : **tout abonné
garde une vérification périodique** qui rattrape ce qu'il a manqué. Éteint,
`SignalInterface` est `NullSignal` : le code appelant n'a rien à tester.

Un signal ne dit que sa nature (`SignalKind`) : `{"t":"jobs"}` (du travail
attend) ou `{"t":"policy"}` (les règles ont changé). L'abonné lit le reste par
l'API, avec ses propres droits.

Les canaux s'écrivent `famille:identifiant` (`Channel`). La liste des familles
est `ChannelNamespace` ; Centrifugo connaît la même
(`deploy/realtime/centrifugo.json`), un test vérifie qu'elles ne divergent pas.

| Famille | Désigne | Utilisée par |
| --- | --- | --- |
| `device` | un ordinateur qui fait tourner Portia Desktop | Portia Desktop (à venir) |
| `user` | une personne, sur tous ses écrans | réservée |
| `conversation` | une conversation du Chat | réservée |
| `mission` | une mission d'un Agent | réservée |

## 3. Réglages (`.env`)

| Variable | Rôle | Défaut |
| --- | --- | --- |
| `REALTIME_ENABLED` | allume le serveur d'événements | éteint |
| `REALTIME_API_KEY` | clé de l'API de Centrifugo, 32 caractères au moins ; `scripts/generate-env-secrets.php` en produit une | — |
| `REALTIME_API_URL` | adresse interne de l'API : `http://127.0.0.1:3701/api` sur le VPS ; en local, Compose la fournit | — |
| `REALTIME_STREAM_URL` | adresse que les abonnés ouvrent : `https://<domaine>/connection/uni_sse` | — |
| `REALTIME_PROXY_ADDRESS` | où RoadRunner écoute Centrifugo | `tcp://127.0.0.1:3702` |
| `REALTIME_WORKERS` | nombre de workers PHP | 4 |

Allumée, l'application refuse de démarrer — le site entier, pas seulement le
serveur d'événements — si la clé fait moins de 32 caractères ou reprend
`JWT_TOKEN`, si l'une des deux adresses manque, si l'adresse des abonnés n'est
pas en `https` (sauf `localhost`), ou si l'API et les abonnés partagent la même
adresse (`RealtimeConfigurationGuard`). `REALTIME_ENABLED` se met donc en
dernier, une fois les trois autres en place.

## 4. En local (Docker)

```bash
php scripts/generate-env-secrets.php        # donne REALTIME_API_KEY
# dans .env : REALTIME_ENABLED=true, REALTIME_API_KEY=…,
#             REALTIME_STREAM_URL=http://localhost:8000/connection/uni_sse
docker compose --profile realtime up -d --build
```

RoadRunner tourne dans le conteneur `app`, sous Supervisor (programme
`realtime`) ; il ne démarre que si `REALTIME_ENABLED` est allumé. Centrifugo
est le service `centrifugo`, sans port publié, et refuse de démarrer sans clé
de 32 caractères. Sans le profil `realtime`, `/connection/uni_sse` répond 502.

Le banc de mesure et ses outils sont dans [`tests/realtime/`](../../tests/realtime/README.md).

## 5. Sur le VPS

```bash
# 1. REALTIME_API_KEY dans /var/www/avatawork/.env (php scripts/generate-env-secrets.php en donne une)
bash scripts/provision-vps.sh --realtime
# 2. puis dans le même .env : REALTIME_API_URL=http://127.0.0.1:3701/api,
#    REALTIME_STREAM_URL=https://<domaine>/connection/uni_sse, et en dernier REALTIME_ENABLED=true
```

À lancer en root, après un déploiement qui contient ce code. Peut être relancé.
Le script rappelle l'étape 2 en fin de course.

| Ce qu'il fait | Détail |
| --- | --- |
| Installe Centrifugo 6.10.4 | binaire officiel, somme SHA-256 vérifiée, utilisateur système `centrifugo` |
| Copie la configuration | `/etc/avatawork/centrifugo.json` : une copie, pour qu'un déploiement ne change jamais la configuration d'un Centrifugo qui tourne |
| Donne la clé à Centrifugo | `/etc/avatawork/centrifugo.env` (lisible par root seul), recopiée de `REALTIME_API_KEY` du `.env` |
| Installe deux services | `avatawork-centrifugo.service` et `avatawork-realtime.service` (RoadRunner, utilisateur `www-data`) |
| Règle Nginx | `POST` seulement, 4 Ko au plus, 10 ouvertures par seconde et par adresse avec une réserve de 200 (au-delà : 429), 4 096 connexions par processus |

Sur un site déjà passé par Certbot, le script n'écrit pas dans le fichier du
site : il affiche la ligne à ajouter à la main dans le bloc `server` en 443,
`include /etc/nginx/avatawork.d/*.conf;`, puis `nginx -t && systemctl reload nginx`.

**Non vérifié sur une machine réelle.** Les fichiers Nginx, la configuration de
Centrifugo et les deux images ont été éprouvés dans le banc ; le script
`--realtime` lui-même et les deux unités systemd n'ont jamais tourné. Premier
passage à faire sur la recette, pas sur la production.

## 6. À chaque déploiement

| Service | Au déploiement | Pourquoi |
| --- | --- | --- |
| `avatawork-realtime` (workers PHP) | **redémarré** | un worker garde en mémoire le code qu'il a chargé au démarrage |
| `avatawork-centrifugo` | **jamais redémarré** | chaque abonné connecté serait coupé au même instant |

`scripts/deploy-vps.sh` le fait. Redémarrer les workers ne coupe personne
(mesuré : 3 000 connexions ouvertes, aucune perdue) ; une connexion qui
s'ouvre pendant la seconde du redémarrage reçoit 3004 et revient.

Filet si le redémarrage est oublié : RoadRunner remplace chaque worker au bout
de 10 minutes ou de 1 000 réponses. Un ancien code ne répond donc jamais plus
de 10 minutes après un déploiement.

Changer `deploy/realtime/centrifugo.json` ne change rien sur le serveur tant
que quelqu'un n'a pas relancé `provision-vps.sh --realtime` puis redémarré
Centrifugo, à une heure choisie : c'est voulu.

**À confirmer avec Yves.** Le déploiement automatique (`.github/workflows/deploy-vps.yml`)
lance `/usr/local/bin/deploy-portia-vps.sh`, un script qui n'est pas dans le
dépôt. Tant qu'il ne redémarre pas `avatawork-realtime.service`, seul le filet
des 10 minutes joue. Ce qui se trouve devant le VPS de production (Nginx seul,
ou un autre relais) n'est pas non plus lisible depuis le dépôt : un relais qui
met les réponses en tampon ou coupe les connexions longues casserait le flux.

## 7. Ce que tout abonné doit respecter

À reprendre tel quel dans Portia Desktop, puis dans le navigateur.

1. Ouvrir par `POST` sur `REALTIME_STREAM_URL`, corps `{}`, en-tête
   `Authorization: Bearer <jeton>`.
2. À chaque signal, lire l'API. Ne rien déduire du signal lui-même.
3. Garder une vérification périodique même connecté : un signal peut se perdre.
4. Lire l'API une fois à chaque connexion rétablie : ce qui est arrivé pendant
   la coupure n'est pas rejoué.
5. Après une coupure, attendre un temps tiré au hasard entre 0 et un plafond
   qui double à chaque échec (1 s, 2 s, 4 s… 30 s au plus), puis revenir.

| Ce que l'abonné reçoit | Sens | Quoi faire |
| --- | --- | --- |
| `{"connect":{…,"subs":{"device:…":{}}}}` | admis, voici ses canaux | lire l'API |
| `{"channel":"device:…","pub":{"data":{"t":"jobs"}}}` | un signal | lire l'API |
| `{}` toutes les 25 s | la connexion vit | rien ; sans rien pendant 60 s, la considérer morte |
| déconnexion `4501 refused` | jeton inconnu, révoqué, ou plus valable | **ne pas revenir** avec ce jeton |
| déconnexion `4001 unavailable` | l'application n'a pas pu répondre | revenir, règle 5 |
| déconnexion `3004` | les workers n'ont pas répondu en 2 s | revenir, règle 5 |
| déconnexion `3001` | Centrifugo s'arrête | revenir, règle 5 |
| déconnexion `3005` | la connexion n'a pas été prolongée (jeton révoqué entre-temps) | revenir une fois : la réponse sera 4501 si le jeton n'est plus valable |
| HTTP 429 | trop d'ouvertures depuis cette adresse | revenir, règle 5 |
| HTTP 502, 503, 504 | serveur d'événements absent | revenir, règle 5 ; la vérification périodique suffit en attendant |

Une révocation prend effet tout de suite si le code qui révoque appelle
`SignalInterface::disconnect()`, au plus tard au bout de 15 minutes sinon
(`ConnectionProxy::TTL`).

## 8. Mesures (banc local, 04/12/2026)

Poste de développement, Docker Desktop, 24 processeurs logiques, 4 workers.
L'authentification du banc ne lit pas la base : celle de Portia Desktop la
lira, les temps d'ouverture seront à remesurer avec elle.

| Mesure | 1 000 connexions | 3 000 connexions |
| --- | --- | --- |
| Toutes ouvertes en | 4,1 s (250 par seconde) | 6,2 s (500 par seconde) |
| Temps d'ouverture, médiane / 95 % / pire | 273 / 534 / 645 ms | 473 / 905 / 1 090 ms |
| Délai d'un signal, médiane / 95 % / pire | 3 / 17 / 79 ms | 2 / 9 / 64 ms |
| Signaux perdus | 0 | 0 |
| Mémoire de Centrifugo | 91 Mo (32 à vide) | 194 Mo |
| Mémoire du conteneur de l'application (Nginx compris) | 362 Mo (331 à vide) | 416 Mo |

| Mesure | Résultat |
| --- | --- |
| Coût d'un signal pour l'application | 5 ms pour un seul ; 0,35 ms chacun en rafale (1 000 signaux en 378 ms) |
| Centrifugo injoignable | port fermé : 5 ms ; adresse muette : 505 ms, puis l'application continue |
| Redémarrage de Centrifugo, 3 000 abonnés coupés d'un coup | tous revenus en 5,2 s (médiane 2,8 s), 3 tentatives au plus, 162 réponses 502 pendant l'arrêt |
| Redémarrage des workers, 3 000 abonnés connectés | aucune coupure |
| Workers figés | 3004 au bout de 2,0 s, personne n'est admis |
| Prolongation des 15 minutes, deux connexions dont une révoquée entre-temps | à 900 s exactement, la révoquée reçoit 3005 ; l'autre reste ouverte |
| Centrifugo absent (profil `realtime` non lancé) | le site répond normalement ; `/connection/uni_sse` répond 502 |
| Démarrage d'un worker | 160 ms ; 61 Mo par worker, 56 Mo pour RoadRunner |
| Limite Nginx du VPS, 400 ouvertures au même instant | 204 passent, 196 reçoivent 429 |

Pour 1 000 abonnés, compter environ 60 Mo de plus pour Centrifugo et 30 Mo
pour Nginx, plus 300 Mo fixes pour RoadRunner et ses 4 workers.

Non mesuré : au-delà de 3 000 connexions, une authentification qui lit la
base, un vrai réseau (latence, relais, coupures mobiles), le VPS lui-même.

## 9. Le navigateur, plus tard

Prévu, pas branché. Il faudra : une classe `ConnectionAuthenticatorInterface`
pour la session ; dans `centrifugo.json`, les en-têtes `Cookie` et `Origin`
parmi ceux transmis au worker (`client.proxy.connect.http_headers`) ; un
redémarrage choisi de Centrifugo.

Cette classe devra vérifier l'origine elle-même. Mesuré le 04/12 : Centrifugo
sert le flux quel que soit l'en-tête `Origin` de la requête ; avec
`client.allowed_origins` vide, il se contente de ne renvoyer aucun en-tête
CORS (une page d'un autre site ne peut pas lire le flux, et Nginx refuse sa
pré-requête `OPTIONS`). Une page du même domaine n'a pas besoin de CORS : la
liste `allowed_origins` ne sert que si le flux est un jour ouvert depuis un
autre domaine.
