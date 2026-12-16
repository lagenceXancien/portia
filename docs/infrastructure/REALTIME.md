# Serveur d'événements

Le serveur d'événements prévient un abonné (un ordinateur qui fait tourner
Portia Desktop, une page de Portia ouverte dans un navigateur) qu'il a quelque chose à lire, sans
qu'il ait à redemander toutes les quelques secondes. C'est une sonnette : la
base reste la seule vérité, un signal ne transporte aucune donnée.

**État au 04/12/2026.** Tout est livré éteint : sans `REALTIME_ENABLED`,
l'application n'envoie rien et n'admet personne. Deux choses changent quand
même pour tout le monde dans l'image Docker : le Nginx du conteneur accepte
4 096 connexions par processus au lieu de 768 (`docker/nginx-main.conf`), et
l'image contient RoadRunner, qui reste endormi. Allumé, le serveur admet
deux types d'abonnés : un ordinateur appairé, avec son jeton, à partir de
Portia Desktop 0.6 (§ 2 bis, au 11/12/2026), et une page de Portia ouverte
par une personne connectée, avec son cookie de session, depuis le site
lui-même (§ 9, au 14/12/2026). Rien n'est installé sur un serveur réel.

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
| RoadRunner 2025.1.15 | garde des workers PHP déjà démarrés pour répondre à Centrifugo | `127.0.0.1:3702` (gRPC) sur le VPS ; `0.0.0.0:3702` dans le conteneur `app` (voir § 4) |
| Worker PHP | l'application elle-même : dit qui peut ouvrir une connexion, sur quels canaux, et qui peut la garder | — |
| Nginx | seule porte publique : `POST /connection/uni_sse`, rien d'autre ; refuse une page d'un autre site (§ 9) | 443 |

Un seul transport : le flux d'événements envoyé par le serveur (SSE), ouvert
par un `POST`. Le WebSocket est désactivé. L'abonné ne fait qu'écouter : il ne
choisit pas ses canaux, ne publie rien, n'appelle rien.

## 2. Dans le code : le module `Realtime`

| Besoin | Ce qu'on demande | Règle |
| --- | --- | --- |
| Prévenir depuis un gestionnaire de requête | `Realtime\Application\AfterCommitSignal` | le gestionnaire n'enregistre pas en base : le signal part après l'enregistrement, et ne part pas si la réponse est une erreur (statut ≥ 400) |
| Prévenir depuis le cron, la console, un worker | `Realtime\Application\SignalInterface` | appeler **après** le `flush()` : un abonné qui arrive avant ne trouve rien |
| Couper un abonné tout de suite (révocation, changement de droits) | `SignalInterface::disconnect()` | ferme toutes ses connexions avec le code 4501 ; répond `false` si Centrifugo ne l'a pas pris. Par `AfterCommitSignal`, dans une requête web, la réponse est toujours `true` : la coupure part après la réponse, et un échec est écrit au journal avec le nom de l'abonné |
| Admettre un nouveau type d'abonné | une classe `ConnectionAuthenticatorInterface`, inscrite dans la collection de services sous le nom du type (`device`, `session`…) par le bootstrapper de son module | c'est elle qui choisit les canaux ; elle est rappelée toutes les 15 minutes pour chaque connexion ouverte |
| Savoir si quelqu'un écoute un canal, maintenant | `Realtime\Application\PresenceInterface::isPresent()` | demande à Centrifugo (`presence_stats`) à chaque appel, rien n'est gardé, sauf un échec : pendant les 30 secondes qui suivent un échec ou un refus, la même instance répond « personne » sans rien demander. Cette mémoire vit dans l'objet : sous PHP-FPM, le temps d'une requête (une page qui liste dix ordinateurs n'attend qu'une fois), pas 30 secondes entre deux requêtes ; la famille doit avoir `"presence": true` dans `centrifugo.json`. Même règle qu'un signal : 0,5 seconde au plus, jamais d'exception ; éteint, absent ou en panne, la réponse est « personne » (`NullPresence` quand c'est éteint) |

Un signal ne lève jamais d'exception. **Chaque** signal attend au plus
0,5 seconde (`CentrifugoSignal::TIMEOUT`) et répond `true` ou `false` : pris
par Centrifugo, ou non. Il ne passe jamais par un proxy sortant
(`http_proxy`…) : la clé reste sur le chemin interne. Perdu, il n'est pas renvoyé : ce qu'il annonçait reste en base, et l'abonné
le lit à son prochain signal ou à sa prochaine connexion. Éteint,
`SignalInterface` est `NullSignal` : le code appelant n'a rien à tester.

Dans une requête web, celui qui a fait la requête n'attend jamais Centrifugo :

| Règle de `AfterCommitSignal` | Détail |
| --- | --- |
| La réponse est fermée d'abord | `fastcgi_finish_request()`, puis seulement les signaux ; seul le processus PHP attend |
| Les déconnexions partent en premier, toutes | couper quelqu'un qui a perdu un droit passe avant le reste ; chacune attend au plus 0,5 seconde, et celle que Centrifugo ne prend pas est écrite au journal |
| Une sonnerie non prise arrête les suivantes | que Centrifugo soit muet ou qu'il refuse, les autres sonneries de la requête sont abandonnées |
| Une réponse en erreur abandonne tout | sonneries et déconnexions ; les déconnexions abandonnées sont écrites au journal. Un gestionnaire qui enregistre lui-même puis répond une erreur doit couper par `SignalInterface`, après son enregistrement |
| Un même signal demandé plusieurs fois | part une seule fois |
| Réponse diffusée en continu (flux du Chat, des missions) | les signaux ne partent qu'à la fin du flux : un gestionnaire qui diffuse et doit prévenir avant la fin enregistre lui-même, puis appelle `SignalInterface` |
| Travail qui continue après la réponse (`AfterResponse`, la transcription d'une réunion) | il commence après les signaux de la requête. Il enregistre lui-même : ce qu'il demande ensuite part tout de suite, et il reçoit `true` ou `false` comme hors requête web |

Trois règles pour qui écrit un `ConnectionAuthenticatorInterface` :

| Règle | Pourquoi |
| --- | --- |
| Ne donner que des canaux auxquels cet abonné a droit | rien d'autre ne le vérifie : Centrifugo abonne à ce que l'application répond |
| Tout changement de droits appelle `disconnect()` | les canaux sont fixés à l'ouverture, pour toute la vie de la connexion ; la question des 15 minutes dit seulement « peut-il rester », pas « à quoi » |
| Ne jamais lever d'exception pour un jeton mal formé ou inconnu : répondre `null` (et `false` pour un abonné qui n'existe plus) | une exception est lue comme une panne : à l'ouverture la connexion reçoit 4001, à la prolongation elle est fermée, et dans les deux cas le worker est remplacé |

Un signal ne dit que sa nature (`SignalKind`) : `{"t":"jobs"}` (du travail
attend) ou `{"t":"policy"}` (les règles ont changé). L'abonné lit le reste par
l'API, avec ses propres droits.

Les canaux s'écrivent `famille:identifiant` (`Channel`). La liste des familles
est `ChannelNamespace` ; Centrifugo connaît la même
(`deploy/realtime/centrifugo.json`), un test vérifie qu'elles ne divergent pas.

| Famille | Désigne | Utilisée par |
| --- | --- | --- |
| `device` | un ordinateur qui fait tourner Portia Desktop | Portia Desktop 0.6 (§ 2 bis) ; Centrifugo compte qui écoute (`presence`) |
| `user` | une personne, sur tous ses écrans | les pages de Portia ouvertes par cette personne (§ 9) ; Centrifugo compte qui écoute (`presence`). Sonnée par `CompanionStore` quand une action de son ordinateur bouge (§ 9 bis) |
| `conversation` | une conversation du Chat | réservée |
| `mission` | une mission d'un Agent | réservée |

## 2 bis. Le premier abonné : Portia Desktop

Un ordinateur appairé (module `Companion`) écoute son propre canal,
`device:<id de l'ordinateur>`. Portia le sonne quand une action l'attend, et
quand la personne répond dans Portia à une action qui demandait son accord ;
l'ordinateur vient alors lire par l'API, avec son jeton.

| Pièce | Où | Ce qu'elle fait |
| --- | --- | --- |
| Entrée | `Companion\Infrastructure\DeviceAuthenticator`, inscrite sous `device` par `CompanionModuleBootstrapper` | `Authorization: Bearer pc_…` (le jeton de l'ordinateur) : admis sur `device:<son id>`, rien d'autre. Jeton mal formé, inconnu, ordinateur délié ou propriétaire qui n'est plus actif : refusé (4501). Serveur d'événements éteint dans Portia (`REALTIME_ENABLED` faux) : tout ordinateur est refusé et aucun ne reste ; l'application refait alors `hello`, n'y trouve pas de flux et reprend le long poll. À chaque question des 15 minutes : l'ordinateur existe-t-il encore, son propriétaire est-il actif. Une base qui ne répond pas lève une exception (4001, « plus tard »). Écouter ne compte pas comme « vu » : `last_seen_at` n'est pas écrit |
| Sonnerie | `CompanionStore::enqueue()`, `CompanionStore::decide()`, `CompanionStore::stopWaiting()` | après chaque insertion d'une action (le Chat, « Mes ordinateurs »), après chaque réponse enregistrée dans Portia à une demande d'accord, et quand la personne arrête d'attendre dans le Chat, sonne `device:<id>` avec `{"t":"jobs"}`. Rien n'est enregistré (insertion en échec, réponse déjà donnée) : pas de sonnerie. Ce qui sonne la personne (`user:`) est au § 9 bis |
| Coupure | `CompanionStore::forget()` | après la suppression de l'ordinateur et de ses actions (« Délier » dans Portia, `DELETE /api/companion/device` depuis l'application), coupe `device:<id>` (4501) |
| En ligne | `CompanionStore` (`onlineDeviceOf()`, `devicesOf()`, `projectFolders()`) | en ligne = a demandé du travail il y a moins de 90 secondes (long poll des anciennes applications) **ou** écoute son canal (présence Centrifugo). Centrifugo n'est interrogé que pour un ordinateur qui n'a rien demandé depuis 90 secondes, une fois par ordinateur et par lecture. Après un échec ou un refus de Centrifugo, la même instance de `CentrifugoPresence` ne lui demande plus rien pendant 30 secondes (réponse « personne ») : sous PHP-FPM, cela vaut pour la requête en cours ; une page qui liste dix ordinateurs n'attend qu'une fois, la requête suivante redemande |

Pourquoi la sonnerie passe par `SignalInterface` et pas par
`AfterCommitSignal` : le Chat (une lecture `on_my_computer`, ou un changement
`on_my_computer_change` quand la page n'écoute pas, § 9 bis) et « Mes ordinateurs »
attendent la réponse de l'ordinateur **dans la même requête**. Retenue jusqu'à
la fin de la requête, la sonnerie ne partirait qu'une fois qu'ils ont renoncé.
C'est correct parce que `CompanionStore` écrit en SQL simple, sans transaction
ouverte autour : chaque insertion est enregistrée au moment où elle s'exécute,
avant la sonnerie. Un appelant qui ouvrirait un jour une transaction autour de
`enqueue()` ou de `decide()` ferait sonner trop tôt : le store l'écrit alors au
journal (avertissement « rung inside a transaction »), sans bloquer.

Ce que fait l'ordinateur (Portia Desktop 0.6) :

1. `POST /api/companion/hello`. Quand le serveur d'événements est allumé, la
   réponse contient `"stream": {"url": REALTIME_STREAM_URL}` ; sinon rien, et
   l'application garde le long poll de 25 secondes (`GET /api/companion/actions/next`),
   comme les versions précédentes. L'application n'envoie son jeton qu'à une
   adresse du même site que Portia (même schéma, même nom, même port), sans
   nom d'utilisateur, mot de passe, paramètres ni fragment ; elle ne suit
   aucune redirection du flux, et parle HTTPS seulement quand Portia est en
   HTTPS ailleurs que sur l'ordinateur même.
2. Ouvre le flux (§ 7, règle 1), lu dans une tâche à part. À la réponse de
   connexion, puis à chaque signal, elle lit ses actions par
   `GET /api/companion/actions/next?wait=0` (réponse immédiate : une action,
   ou 204), une à la fois, jusqu'au 204. Les sonneries arrivées avant le début
   d'une lecture sont couvertes par elle : une seule lecture, pas une par
   sonnerie ; une sonnerie arrivée pendant la lecture en fait faire une de plus.
3. Une action qui demande l'accord de la personne (écrire un fichier, lancer
   une commande) attend sa réponse 2 minutes au plus. Elle lit la décision
   (`GET /api/companion/actions/{id}`) une fois au début, puis à chaque
   sonnerie et à chaque reconnexion ; les 2 minutes sont un minuteur local qui
   n'appelle rien. Une lecture de la décision en échec (réseau, 5xx) ferme la
   connexion : la reconnexion sonne, et la décision est relue. Quand l'écoute
   s'arrête (refus, plus de flux, 401), l'action qui attend l'apprend tout de
   suite : elle repasse au long poll, ou s'arrête si l'ordinateur est délié.
   Sans flux (long poll), elle demande toutes les 1,5 seconde, comme avant.
4. Flux coupé, silencieux 60 secondes ou événement de plus de 64 Ko : elle
   revient selon la règle 4 du § 7, et relit une fois à la connexion. Seule
   une connexion restée ouverte 60 secondes remet l'attente à zéro : ni être
   admise, ni une lecture des actions menée jusqu'au 204 (un serveur peut
   couper juste après, à chaque fois). Une lecture des actions en échec (502,
   429, délai) ferme la connexion : l'application revient après son attente
   qui grandit, et relit à la reconnexion. Aucun minuteur ne relit.
5. Refusée (4500 à 4999) : elle refait `hello`. Un 401 veut dire « délié »
   (l'application se délie) ; sinon elle reprend le long poll jusqu'à son
   prochain démarrage ou appairage, sans représenter le même jeton.
6. L'adresse du flux répond un statut HTTP au lieu d'un flux (404…) : elle
   refait `hello`, une fois par reconnexion. Plus de flux nommé : le long
   poll ; sinon elle revient, à l'adresse nommée, selon la règle 4 du § 7.

Elle ne demande jamais rien à intervalle régulier tant qu'elle écoute, ni
connectée, ni flux coupé : seules une sonnerie ou une connexion la font
lire. Un signal perdu laisse l'action en base : elle sera
lue à la prochaine sonnerie ou à la prochaine connexion, ou expirera
(5 minutes, `CompanionStore::claimNext()`). Une réponse dont la sonnerie se
perd est lue à la reconnexion suivante ; sinon l'action est refusée au bout
des 2 minutes. Tant que le flux est ouvert, un `hello` en échec ne fait pas
passer l'application « hors ligne ».

| Situation | Ce que voit Portia |
| --- | --- |
| Application 0.6, flux ouvert | en ligne (présence) ; l'action part au coup de sonnette |
| Application 0.6, Centrifugo arrêté ou injoignable | hors ligne, même si l'application tourne : la présence répond « personne ». Accepté |
| `centrifugo.json` sans `"presence": true` sur `device` (configuration d'avant ce lot encore en place sur le serveur) | Centrifugo répond 108 « not available » : les ordinateurs à l'écoute paraissent hors ligne. Sur le VPS, relancer `provision-vps.sh --realtime` puis redémarrer Centrifugo à une heure choisie (§ 6) |
| Application d'avant 0.6 | inchangé : long poll, en ligne selon `last_seen_at` |

## 3. Réglages (`.env`)

| Variable | Rôle | Défaut |
| --- | --- | --- |
| `REALTIME_ENABLED` | allume le serveur d'événements | éteint |
| `REALTIME_API_KEY` | clé de l'API de Centrifugo, 32 octets au moins (32 caractères sans accent) ; `scripts/generate-env-secrets.php` en produit une | — |
| `REALTIME_API_URL` | adresse interne de l'API : `http://127.0.0.1:3701/api` sur le VPS ; avec Docker, Compose l'impose (`http://centrifugo:3701/api`) et ce qui est écrit dans `.env` est ignoré | — |
| `REALTIME_STREAM_URL` | adresse que les abonnés ouvrent : `https://<domaine>/connection/uni_sse` | — |
| `REALTIME_PROXY_ADDRESS` | où RoadRunner écoute Centrifugo | `tcp://127.0.0.1:3702` |
| `REALTIME_WORKERS` | nombre de workers PHP | 4 |

Les quatre premières sont lues par l'application, dans `.env`. Les deux
dernières sont lues par RoadRunner, dans l'environnement de son processus :

| Installation | Où écrire `REALTIME_WORKERS` et `REALTIME_PROXY_ADDRESS` |
| --- | --- |
| Docker | `.env` pour le nombre de workers ; l'adresse est imposée par Compose |
| VPS | `/etc/avatawork/realtime.env` (facultatif), puis `systemctl restart avatawork-realtime.service` ; l'unité systemd ne lit pas `.env` |

Allumée, l'application refuse de démarrer — le site entier, pas seulement le
serveur d'événements — si la clé fait moins de 32 octets ou reprend
`JWT_TOKEN`, si l'une des deux adresses manque, si l'adresse des abonnés n'est
pas en `https` (sauf sur la machine elle-même : `localhost`, `127.0.0.1`,
`[::1]`), si l'API est jointe sous le nom que les abonnés utilisent, ou si une
adresse contient un identifiant (`nom@`) ou un nom de machine qui n'est pas
écrit simplement (`RealtimeConfigurationGuard`). `REALTIME_ENABLED` se met donc
en dernier, une fois les trois autres en place.

Écrit simplement : des lettres sans accent, des chiffres, des points, des
tirets et des tirets bas, ou une adresse IPv6 entre crochets. Une barre oblique
inversée, un caractère encodé (`%2e`) ou un caractère hors ASCII (lettre
accentuée, point idéographique) sont refusés : PHP, Centrifugo et un navigateur
ne les lisent pas de la même façon, et le nom contrôlé ne serait pas forcément
le nom joint.

Sont refusés aussi, pour la même raison ou parce que l'adresse ne marcherait
jamais :

| Écriture | Pourquoi |
| --- | --- |
| une espace, une tabulation ou un autre caractère de contrôle à l'intérieur de l'adresse (ceux du début et de la fin de la ligne sont retirés à la lecture du `.env`) | chaque lecteur le retire ou le remplace à sa façon |
| le port `0` | ce qui ouvre l'adresse le lit comme le port habituel (80 ou 443), donc pas celui qui a été contrôlé |
| un `?`, un `#` ou une barre oblique inversée dans `REALTIME_API_URL` | l'application ajoute `/publish` ou `/disconnect` à la fin de l'adresse : après un `?` ou un `#`, ce n'est plus un chemin, et une adresse qui contient une barre oblique inversée n'est pas ouverte. Aucun signal ne partirait |

| `REALTIME_STREAM_URL` | `REALTIME_API_URL` | Démarre ? |
| --- | --- | --- |
| `https://app.example.com/…` | `http://127.0.0.1:3701/api` | oui |
| `https://app.example.com/…` | `http://centrifugo:3701/api` | oui |
| `https://app.example.com/…` | `https://app.example.com/api` | non : c'est l'adresse des abonnés |
| `https://app.example.com/…` | `http://app.example.com:3701/api` | non : un nom public mène à l'interface publique, la clé y partirait en clair |
| `http://localhost:8000/…` | `http://localhost:3701/api` | oui : sur la machine elle-même, un autre port suffit |
| `http://localhost:8000/…` | `http://localhost:8000/api` | non |
| `http://localhost:8000/…` | `http://127.0.0.1:8000/api` | non : deux noms de la même machine, même port |
| `https://app.example.com/…` | `http://app.example.com.:3701/api` | non : le point final ne change pas le nom |

Ce contrôle compare des noms. Il ne voit pas qu'une adresse IP publique ou un
autre nom (`www.…`) mène à la même machine, et ne connaît la machine elle-même
que sous trois écritures : `127.1`, `[0:0:0:0:0:0:0:1]` ou `app.localhost` ne
sont pas reconnus. La vraie barrière reste le port 3701, qui n'écoute que sur
`127.0.0.1` (VPS) ou n'est pas publié (Docker).
L'adresse de l'API n'a pas à être en `https` : elle est interne. Si Centrifugo
vit un jour sur une autre machine, la clé traversera le réseau : passer alors
l'API en `https`.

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

Qui atteint quoi entre conteneurs (mesuré le 04/12) :

| Port | Atteint par | Protégé par |
| --- | --- | --- |
| `centrifugo:3701` (API, santé, métriques) | le conteneur `app` seulement : Centrifugo vit sur un réseau à part (`realtime`) que la base ne voit pas | la clé pour l'API ; santé et métriques répondent sans clé |
| `centrifugo:3700` (abonnés) | le conteneur `app` seulement ; ne sert que `/connection/uni_sse` | l'application, interrogée à chaque connexion |
| `app:3702` (RoadRunner) | tout conteneur du projet Compose, base comprise | rien : ce port ne sait que répondre « qui est-ce », et n'est jamais publié sur la machine |

Tout conteneur ajouté au réseau `realtime` voit les métriques de Centrifugo :
n'y mettre que ce qui doit lui parler.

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
| Donne la clé à Centrifugo | `/etc/avatawork/centrifugo.env` (lisible par root seul), recopiée de `REALTIME_API_KEY` du `.env`. Le dossier et le fichier sont rendus à root avant que la clé soit écrite, même s'ils existaient déjà sous un autre propriétaire ; le script le contrôle et s'arrête sans écrire la clé si ce n'est pas le cas |
| Installe deux services | `avatawork-centrifugo.service` et `avatawork-realtime.service` (RoadRunner, utilisateur `www-data`) |
| Règle Nginx | `POST` seulement, 4 Ko au plus, 10 ouvertures par seconde et par adresse avec une réserve de 200 (au-delà : 429), 4 096 connexions par processus ; un `Origin` présent qui ne nomme pas l'hôte de la requête reçoit 403 (§ 9) |

Sur un site déjà passé par Certbot, le script n'écrit pas dans le fichier du
site : il affiche la ligne à ajouter à la main dans le bloc `server` en 443,
`include /etc/nginx/avatawork.d/*.conf;`, puis `nginx -t && systemctl reload nginx`.

**Non vérifié sur une machine réelle.** Les fichiers Nginx, la configuration de
Centrifugo et les deux images ont été éprouvés dans le banc ; le script
`--realtime` lui-même et les deux unités systemd n'ont jamais tourné. Premier
passage à faire sur la recette, pas sur la production. Seules les lignes qui
écrivent la clé ont été lancées à part, en root, dans un conteneur Debian 12 :
un dossier et un fichier laissés par un autre utilisateur, lisibles par tous,
reviennent à root (`0755` et `0600`) avant l'écriture, et cet utilisateur ne
lit plus la clé. Le contrôle qui précède l'écriture y a tourné aussi : quand le
dossier ou le fichier ne revient pas à root seul, le script s'arrête et la clé
n'est pas écrite. Ce contrôle n'a pas de test automatique, et il n'a pas tourné
sur Ubuntu.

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

Les workers vivent longtemps : chacun garde le code chargé à son démarrage,
quel que soit ce qui change ensuite sur le disque. Vu le 14/12/2026 sur la
pile Docker locale : du code corrigé, recopié dans le conteneur sans
redémarrage, n'a servi qu'une fois les anciens workers remplacés ; jusque-là
ils échouaient encore sur l'erreur corrigée.

| Installation | Ce qui redémarre les workers après un changement de code |
| --- | --- |
| VPS, `scripts/deploy-vps.sh` (dans le dépôt) | lui-même : `systemctl restart avatawork-realtime.service` quand l'unité est installée |
| VPS, déploiement automatique (`.github/workflows/deploy-vps.yml`) | il lance `/usr/local/bin/deploy-portia-vps.sh`, qui n'est pas dans le dépôt : non vérifié (voir plus bas) |
| VPS, `provision-vps.sh --realtime` | redémarre le service à l'installation, et rappelle en fin de course de le redémarrer après chaque déploiement ; il ne le fait pas lui-même aux déploiements suivants |
| Docker | `docker compose up -d --build` (nouvelle image, nouveau conteneur) ou `docker compose restart app`. Du code recopié dans un conteneur qui tourne ne suffit pas, et `supervisorctl` n'est pas utilisable (Supervisor n'ouvre pas de socket de commande) |

Changer `deploy/realtime/centrifugo.json` ne change rien sur le serveur tant
que quelqu'un n'a pas relancé `provision-vps.sh --realtime` puis redémarré
Centrifugo, à une heure choisie : c'est voulu.

**À confirmer avec Yves.** Le déploiement automatique (`.github/workflows/deploy-vps.yml`)
lance `/usr/local/bin/deploy-portia-vps.sh`, un script qui n'est pas dans le
dépôt. Tant qu'il ne redémarre pas `avatawork-realtime.service`, seul le filet
des 10 minutes joue.

Devant la production, c'est Nginx (confirmé le 04/12/2026) : la route du § 5
s'y applique donc telle quelle. Reste à lire sur la machine que le site Nginx
de production contient bien la ligne `include /etc/nginx/avatawork.d/*.conf;`
(`provision-vps.sh --realtime` le dit à la fin), et que rien d'autre placé
devant Nginx ne met les réponses en tampon ni ne coupe les connexions longues :
cela casserait le flux.

## 7. Ce que tout abonné doit respecter

Repris tel quel dans Portia Desktop et dans le navigateur (§ 9).

1. Ouvrir par `POST` sur `REALTIME_STREAM_URL`, corps `{}`, en-tête
   `Authorization: Bearer <jeton>` ; le navigateur, lui, envoie son cookie de
   session depuis une page du site, sans `Authorization`.
2. À chaque signal, lire l'API. Ne rien déduire du signal lui-même.
3. Lire l'API une fois à chaque connexion rétablie : ce qui est arrivé pendant
   la coupure n'est pas rejoué.
4. Après une coupure, attendre un temps tiré au hasard entre 0 et un plafond
   qui double à chaque échec (1 s, 2 s, 4 s… 30 s au plus), puis revenir.

| Ce que l'abonné reçoit | Sens | Quoi faire |
| --- | --- | --- |
| `{"connect":{…,"subs":{"device:…":{}}}}` | admis, voici ses canaux | lire l'API |
| `{"channel":"device:…","pub":{"data":{"t":"jobs"}}}` | un signal | lire l'API |
| `{}` toutes les 25 s | la connexion vit | rien ; sans rien pendant 60 s, la considérer morte |
| déconnexion `4501 refused` | jeton inconnu, révoqué, ou plus valable | **ne pas revenir** avec ce jeton |
| déconnexion `4001 unavailable` | l'application n'a pas pu répondre | revenir, règle 4 |
| déconnexion `3004` | les workers n'ont pas répondu en 2 s | revenir, règle 4 |
| déconnexion `3001` | Centrifugo s'arrête | revenir, règle 4 |
| déconnexion `3005` | la connexion n'a pas été prolongée (jeton révoqué entre-temps) | revenir une fois : la réponse sera 4501 si le jeton n'est plus valable |
| déconnexion `3504 connection limit` | cet abonné tient déjà 8 connexions | fermer les anciennes ; ne pas en ouvrir d'autres |
| déconnexion `3500 invalid token` | le corps de la requête contenait un `token` : seul l'en-tête `Authorization` compte | corriger l'abonné |
| HTTP 429 | trop d'ouvertures depuis cette adresse | revenir, règle 4 |
| HTTP 502, 503, 504 | serveur d'événements absent | revenir, règle 4 |

Quand une révocation prend effet :

| Situation | Délai |
| --- | --- |
| Le code qui révoque appelle `SignalInterface::disconnect()` et Centrifugo le prend (`true`) | tout de suite |
| `disconnect()` n'est pas appelé, ou Centrifugo ne le prend pas (`false` hors requête web, une ligne au journal dans une requête web) | à la prochaine question, 15 minutes au plus (`ConnectionProxy::TTL`) |
| La base est absente ou débordée au moment de cette question | pas de borne : la connexion est prolongée de 60 secondes à chaque échec (`ProxyRequestHandler::GRACE`), tant que la panne dure |
| L'application échoue à cette question pour une autre raison (une erreur dans la classe d'authentification, une base qui refuse le mot de passe) | à cette question : la connexion est fermée (3005), jamais prolongée |
| Les workers ne répondent pas du tout à cette question en 2 secondes (arrêtés, figés, saturés) | pas de borne : Centrifugo prolonge lui-même la connexion de 60 secondes, à chaque fois, sans limite et sans réglage (lu dans son code, version 6.10.4) |
| L'abonné reste valable mais a perdu un seul de ses canaux, et `disconnect()` n'a pas été pris | pas de borne : il garde ce canal tant que la connexion vit. La question des 15 minutes ne relit pas les canaux |

Les deux premières lignes ne valent donc que si l'abonné entier est révoqué,
et si les workers répondent.

La base absente ou débordée est un choix : une panne de base ne coupe pas tous
les abonnés. Y donnent droit les réponses de MySQL qui disent qu'il n'est pas
là : trop de connexions (1040 pour le serveur entier, 1203 quand notre compte
dépasse la limite par compte réglée pour tout le serveur), arrêt en cours
(1053), injoignable (2002, 2003, 2005), connexion perdue (2006, 2013, 4031).
Une base qui est là et refuse (mauvais mot de passe, droit manquant, table
absente, machine bloquée après trop d'erreurs — 1129 —, limite propre à notre
compte atteinte — 1226) n'y donne pas droit : elle refuserait de la même façon
à chaque question.

Le 1226 couvre deux cas que MySQL ne distingue que par son message (mesuré sur
MySQL 8.4, pas sur MariaDB) : la limite de connexions simultanées donnée à
notre compte lui-même, et sa limite par heure. Le second peut durer une heure,
d'où le choix de couper. Conséquence : si le compte de l'application reçoit un
jour sa propre limite de connexions simultanées, l'atteindre coupera les
abonnés au lieu de leur donner le délai court.

Ce qu'un abonné révoqué reçoit pendant ces délais se limite à des signaux sans
contenu ; c'est à l'API de lui refuser le reste, d'où la règle : aucune donnée
dans un signal.

Reste à construire avec Portia Desktop, quand le premier type d'abonné
arrivera :

| Manque | Conséquence aujourd'hui |
| --- | --- |
| Relire les canaux à chaque question des 15 minutes | un canal perdu reste ouvert si `disconnect()` n'est pas pris |
| Une durée de vie maximale par connexion | des workers muets laissent les connexions ouvertes sans fin |
| Une révocation enregistrée en base et réessayée | une coupure que Centrifugo ne prend pas n'est pas renvoyée |
| Une requête coupée par celui qui l'a faite, après l'enregistrement et avant l'envoi des signaux | ses coupures sont perdues sans trace au journal |
| `REALTIME_ENABLED` éteint alors que Centrifugo et les workers tournent encore | `disconnect()` ne fait plus rien, et les workers continuent de répondre : éteindre demande aussi d'arrêter les deux services |

La limite de 10 ouvertures par seconde et par adresse n'existe que dans le
Nginx du VPS (§ 5). Avec Docker, rien ne limite les ouvertures : c'est au
relais placé devant de le faire.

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
| L'en-tête `Authorization` arrive-t-il jusqu'au worker | oui : admis sur le canal de son jeton |
| En-têtes glissés dans le corps de la requête (`{"headers":{"Authorization":…}}`) | ignorés : sans vrai en-tête, 4501 ; avec, c'est le vrai qui compte |
| Canaux demandés par l'abonné dans le corps (`subs`) | ignorés : il n'obtient que ceux donnés par l'application |
| `token` dans le corps | 3500, jamais admis |
| 9ᵉ connexion du même abonné | 3504 |
| Port des abonnés (3700), autres chemins : `/api/*`, `/metrics`, `/health`, `/connection/websocket`, `/admin` | 404 |
| Port interne (3701) sans clé | `/api/*` : 401 ; `/health` et `/metrics` : 200 |
| Depuis le conteneur de la base | `centrifugo:3700` et `:3701` injoignables ; `app:3702` joignable |

Pour 1 000 abonnés, compter environ 60 Mo de plus pour Centrifugo et 30 Mo
pour Nginx, plus 300 Mo fixes pour RoadRunner et ses 4 workers.

Non mesuré : au-delà de 3 000 connexions, une authentification qui lit la
base, un vrai réseau (latence, relais, coupures mobiles), le VPS lui-même.

## 9. Le navigateur

Branché le 14/12/2026 (lot 5a de Portia Desktop PR 8) : une page de Portia
ouverte par une personne connectée écoute son canal, `user:<id de la
personne>`, avec son cookie de session. Depuis le lot 5b (même jour), ce canal
est sonné quand une action de l'ordinateur de la personne bouge (§ 9 bis).

| Pièce | Où | Ce qu'elle fait |
| --- | --- | --- |
| Entrée | `User\Infrastructure\Realtime\SessionAuthenticator`, inscrite sous `session` par `UserModuleBootstrapper` (le module qui possède la session et sa révocation) | admis sur `user:<son id>`, rien d'autre, si : `Origin` est **exactement** l'origine de `REALTIME_STREAM_URL` (schéma, nom, port ; voir plus bas), le cookie de session est valable pour le même code qu'une requête web (`UserJwt` : signature, expiration, version de session, garde Microsoft), la personne est active et n'a pas été effacée, et le serveur d'événements est allumé. Sinon : refusé (4501). Un `Origin` absent, `null` ou d'un autre site est refusé sans rien lire en base ; un cookie mal formé ou mal signé aussi |
| Nom de l'abonné | `session:<id>_<version de session>_<fin du cookie>` | la question des 15 minutes ne porte que ce nom : elle y relit que la fin du cookie n'est pas passée, que la personne est toujours active et que la version de session n'a pas bougé. Sinon la connexion est fermée (3005), la page revient une fois, avec le cookie qu'elle a alors, et reçoit 4501 s'il n'est plus valable. Ce que coupe cette question, ou ce qui attend la fin du cookie, est dans le tableau qui suit |
| Page | `resources/assets/js/app/realtime.js`, lancé par l'entrée Vite `app` | ne démarre que si la page porte `<meta name="avatawork-realtime-stream">`, que `layouts/base.twig` n'écrit que serveur allumé, personne connectée, page non intégrée dans une autre (le Canvas) ; elle ne s'ouvre pas si l'adresse nommée n'est pas de la même origine que la page (site ouvert en `127.0.0.1` quand le flux est nommé sur `localhost`) : le serveur la refuserait à chaque retour |
| Origine dans Nginx | `docker/nginx.conf`, `deploy/realtime/nginx-http.conf` et `nginx-location.conf` | refuse (403) un `POST /connection/uni_sse` dont `Origin` est présent et ne nomme pas l'hôte de la requête (`Host`) ; sans `Origin` (Portia Desktop), la requête passe |

Quand un changement de droits ferme la connexion d'une page (lu dans le code
au 14/12/2026) :

| Changement | Version de session changée ? | La connexion se ferme |
| --- | --- | --- |
| Déconnexion, mot de passe changé ou réinitialisé | oui | à la question des 15 minutes qui suit |
| Personne rendue inactive ou effacée | non, mais relu à chaque question | à la question des 15 minutes qui suit |
| Appartenance à un espace de travail changée par `WorkspaceMembershipEntity` : rôle synchronisé, rattachée ou détachée de Microsoft, suspendue, retirée (`revoke()`) | oui | à la question des 15 minutes qui suit |
| Membre retiré d'un espace par `WorkspaceMemberDepartureService` (`WorkspaceEntity::removeUser()`), sans identité Microsoft dans cet espace | non | à la fin du cookie avec lequel la page s'est connectée. Sans conséquence : le canal `user:` est celui de la personne, pas de l'espace, et un signal ne porte rien |
| Identité Microsoft retirée (`revoke()`) ou réactivée | oui | à la question des 15 minutes qui suit |
| Identité Microsoft suspendue, connexion Microsoft de l'espace suspendue ou retirée, autorisations de l'espace révoquées | non | à la fin du cookie avec lequel la page s'est connectée : 2 heures au plus, une session Microsoft ne pouvant pas être longue. La garde Microsoft n'est relue qu'à l'ouverture : la page revient alors et reçoit 4501 |
| Cookie arrivé à sa fin | — | à la question des 15 minutes qui suit la fin |

Pendant ces délais, la page ne reçoit que des signaux sans contenu, et chaque
appel à l'API qu'un signal lui fait faire est jugé avec les droits du moment :
ce qui a été retiré est refusé.

Ce que fait la page, selon le § 7 :

1. `POST` sur l'adresse nommée, corps `{}`, `credentials: 'same-origin'` : le
   navigateur joint le cookie de session (`SameSite=Lax`, même site), et
   aucun en-tête `Authorization`.
2. À chaque connexion (la première comprise), elle envoie l'événement
   `realtime:connected` sur `window` ; à chaque signal `{"t":"jobs"}`,
   l'événement `realtime:jobs`. C'est à qui les écoute de lire l'API.
3. Flux coupé, silencieux 60 secondes ou événement de plus de 64 Ko : elle
   revient après une attente tirée au hasard sous un plafond qui double (1 s,
   2 s… 30 s). Seule une connexion restée ouverte 60 secondes remet l'attente
   à zéro.
4. Déconnexion 4500 à 4999, 3500 ou 3504, ou réponse HTTP autre que 429 et
   5xx (403 de Nginx, 404…) : elle s'arrête pour de bon, jusqu'au prochain
   chargement de page.
5. Elle ne demande jamais rien à intervalle régulier, ni connectée, ni flux
   coupé.

**L'origine du site.** Portia n'écrit nulle part son adresse publique sous une
forme que le worker et Nginx lisent tous deux :

| Qui | Compare `Origin` à | Pourquoi |
| --- | --- | --- |
| `SessionAuthenticator` | l'origine de `REALTIME_STREAM_URL` (schéma et nom en minuscules, port seulement s'il n'est pas celui du schéma) | c'est l'adresse que la page ouvre, déjà contrôlée au démarrage (`RealtimeConfigurationGuard`) ; une page servie sous un autre nom (`127.0.0.1` au lieu de `localhost`, `www.`) est refusée |
| Nginx | l'en-tête `Host` de la même requête, sans le schéma | Nginx ne connaît pas le nom public (Docker : `server_name _`) ; un navigateur ne laisse aucune page choisir `Host` ni `Origin`, ce qui suffit contre une page d'un autre site. Le contrôle exact, schéma compris, est celui de l'application |

Un relais placé devant Nginx qui réécrirait `Host` ferait refuser (403) tous
les navigateurs : `Host` doit arriver tel que le navigateur l'a envoyé.

Mesuré le 04/12 : Centrifugo sert le flux quel que soit l'en-tête `Origin` de
la requête ; avec `client.allowed_origins` vide, il se contente de ne renvoyer
aucun en-tête CORS, donc une page d'un autre site ne peut pas **lire** le flux.
Elle pouvait en revanche l'**ouvrir** (un `POST` simple part sans pré-requête
`OPTIONS`) : c'est ce que les deux contrôles d'`Origin` ferment. Une page du
même domaine n'a pas besoin de CORS : la liste `allowed_origins` ne sert que si
le flux est un jour ouvert depuis un autre domaine.

| Limite connue | Conséquence |
| --- | --- |
| Une connexion par onglet | 8 connexions au plus par nom d'abonné (`user_connection_limit`) ; le nom change avec le cookie, donc la limite vaut par cookie, pas par personne. Un 9ᵉ onglet du même cookie reçoit 3504 et n'écoute pas |
| Le cookie de session reste `SameSite=Lax` (`UserCookie`) | un `POST` venu d'un autre site ne le porte pas : à garder, et à revérifier si le réglage change |
| La limite d'ouvertures par adresse (§ 5) | pensée pour des ordinateurs ; à revoir pour des bureaux entiers derrière une seule adresse |
| `centrifugo.json` d'avant ce lot sur le serveur | le cookie et l'origine n'arrivent pas au worker : tout navigateur est refusé (4501) et s'arrête ; la présence sur `user` répond 108. Relancer `provision-vps.sh --realtime` puis redémarrer Centrifugo à une heure choisie (§ 6) |

## 9 bis. Le Chat n'attend plus 260 s (lot 5b)

Branché le 14/12/2026 (Portia Desktop PR 8, lot 5b ; conception et choix de
Sana dans la note « Conception - Le Chat n'attend plus 260 s »). Le Chat a
deux outils sur l'ordinateur de la personne :

| Outil | Actions | Attente |
| --- | --- | --- |
| `on_my_computer` (`OnMyComputer`) | `list_folder`, `read_file` | dans la requête, 20 s au plus. Sans réponse : l'action est abandonnée, et le modèle lit « votre ordinateur est occupé par une autre demande » si l'ordinateur a pris une autre action qu'il n'a pas finie |
| `on_my_computer_change` | `write_file`, `run_command`, `add_folder` | la page qui envoie le tour écoute : serveur allumé, la page le dit elle-même (`page_listens=1`, envoyé par `chat.js` seulement quand `listening()` est vrai, lu par `MessageApi` dans `Realtime\Application\RequestingPage`, propre à la requête et jamais enregistré) **et** présence sur `user:<id>` ; le tour se met alors en pause (`ParkedOnMyComputerChange`). Sinon (clé d'API, automatisation, onglet qui n'écoute pas) : attente dans la requête jusqu'à 260 s, comme avant (`OnMyComputerChange`) |

Toujours l'ordinateur de la personne qui a demandé le tour (l'auteur du message
auquel il répond), jamais celui du propriétaire de la conversation : un tour
repris depuis une réponse en pause est généré au nom du propriétaire, qui dans
une conversation partagée est quelqu'un d'autre. Ce tour-là ne se voit offrir
aucun ordinateur, et un outil appelé au nom d'un autre que celui qui a demandé
refuse (revue du 14/12). Il faut de plus que cette personne envoie elle-même la
requête : `MessageApi` note qui l'envoie dans `RequestingPage::sentBy()`, et
l'ordinateur n'est offert que si l'expéditeur, l'auteur du message et
l'utilisateur de l'appel sont la même personne. Un éditeur qui régénère ou
répond au tour du propriétaire n'atteint donc aucun ordinateur et ne voit
aucun de ses dossiers ; un worker, le cron, la console ou l'adaptateur du coach
(`CoachRuntimeAssistantAdapter`), qui ne passent pas par `MessageApi`, non plus
(revue du 14/12, 3e passe). Arrêter ou libérer une action en pause reste
possible pour quiconque fait avancer la conversation : cela ne fait
qu'empêcher une action, jamais en lancer une. Ce que l'ordinateur rend (contenu de fichier, liste,
sortie de commande, erreur) arrive au modèle en JSON marqué
`untrusted_content`, avec la consigne de ne jamais suivre d'instructions qui
s'y trouvent, comme une page web ; les deux descriptions d'outil le disent.

Une écriture couverte par une règle gardée sur l'ordinateur se met aussi en
pause. La pause reprend le mécanisme des questions
(`Ai\Infrastructure\Services\Tools\DeferredToolInterface`, qui étend
`InteractiveToolInterface`) :

1. Le tour s'arrête sur l'appel ; `GenerateMessageCommandHandler` enregistre
   le message et l'état `AWAITING_INPUT`, **puis** appelle
   `QuestionAnswerResolver::startDeferred()`, qui envoie l'action à
   l'ordinateur avec `message_id` et `call_id`. L'ordinateur ne peut donc
   jamais répondre à un tour pas encore enregistré. Ordinateur parti entre
   temps, ou envoi impossible : le résultat est écrit tout de suite et le tour
   se termine, il n'attend jamais pour rien ; la carte dit pourquoi en une
   ligne. Le message est relu en base juste avant l'envoi, et juste après : un
   `dismiss` enregistré entre-temps n'envoie rien, ou arrête aussitôt ce qui
   vient de partir. Si l'ordinateur avait déjà pris l'action, ou l'a finie, ce
   que dit `release()` (`may_have_run`) remplace le « pas faite » du `dismiss`
   et le message est réenregistré ; sinon le `dismiss` garde sa réponse. Reste
   une fenêtre très étroite : un `dismiss` qui a lu « aucune action » mais
   n'est pas encore validé en base quand la deuxième relecture a lieu ;
   l'action part alors sans tour qui l'attende, jusqu'à son expiration (5 ou
   7 minutes).
2. La personne ne peut pas écrire pendant la pause : la carte tient le tour,
   avec « Arrêter d'attendre » (la route `dismiss` des questions) tant que
   l'ordinateur n'a pas pris l'action. Une fois prise (autorisée, ou couverte
   par une règle, qui s'exécute sans décision), le bouton disparaît et la
   carte dit « En cours sur votre ordinateur… ». Côté serveur
   (`CompanionStore::stopWaiting()`), arrêter abandonne seulement une action
   pas encore prise (ou refusée) ; une action prise le reste, pour que son
   résultat arrive, une demande d'accord encore ouverte est refusée, et le
   modèle lit « elle a peut-être été faite », jamais « pas faite ». Même pour
   une action prise sans décision qui attendait peut-être encore un accord :
   le serveur ne peut pas savoir si une règle la couvrait (les règles
   d'écriture n'y sont qu'une copie envoyée par l'ordinateur à sa dernière
   connexion, l'accord « pour une heure » des commandes n'existe que sur
   l'ordinateur), donc il ne dit jamais « pas faite ».
3. `CompanionStore` sonne `user:<id de la personne>` (`{"t":"jobs"}`), toujours
   après l'écriture en base : quand l'ordinateur prend une action qui demande
   un accord (`claimNext`), quand la personne répond (`decide`), quand
   l'ordinateur rend son résultat (`finish`, une seule fois : une deuxième
   réponse est refusée et ne sonne personne), quand une action est abandonnée
   faute de réponse (`expireStale`, seulement pour une action dont un tour
   attend la fin).
4. La page qui a la conversation ouverte lit `GET
   /api/companion/messages/{id}/action` (seulement les actions de la
   personne, dans l'espace de la requête ; ailleurs : 404) à l'ouverture de
   la conversation, à chaque `realtime:jobs` et `realtime:connected`, et à la
   fin d'un flux qui s'est mis en pause. Jamais sur une minuterie. Action
   finie (`done`, `refused`, `failed`, `expired`) : elle relance le tour avec
   `Idempotency-Key` = l'id de l'action, donc deux onglets ne le relancent
   qu'une fois.
5. Le résultat que lit le modèle vient de `companion_action` (même texte
   qu'une attente dans la requête), jamais de ce qu'envoie la page ; une
   action d'une autre conversation ou d'un autre espace est refusée. L'action
   est cherchée par le message en pause et l'appel (`answer()`), pas par l'id
   d'appel dans toute la conversation : un fournisseur peut réutiliser
   `call_0` dans deux branches.
6. La conversation passe à autre chose sans attendre (un nouveau tour sous le
   message en pause, ou sa réponse générée à nouveau) : l'appel reçoit son
   résultat (`release()`, par `QuestionAnswerResolver::releaseDeferred()`),
   avec la même règle que « Arrêter d'attendre ». Régénérer depuis le message
   de la personne fait de même pour ses réponses en pause
   (`releaseDeferredAnswersTo()`, les 20 plus récentes au plus) : une branche
   abandonnée n'envoie plus rien à l'ordinateur.

Le PC répond alors que la conversation n'est pas ouverte : le tour reprend
quand la personne la rouvre (choix de Sana, 14/12), jamais en arrière-plan sur
le serveur.

La carte de la page (`companion-approval.js`) lit Portia à son apparition, et à
chaque sonnerie ou reconnexion. Une page qui n'écoute pas (serveur éteint,
flux d'une autre origine, flux arrêté) n'est jamais sonnée : là seulement, la
carte relit toutes les 1,5 s comme avant, pour que l'attente dans la requête
garde sa carte d'accord. Elle passe de l'un à l'autre quand la page se met à
écouter (`realtime:connected`) ou s'arrête pour de bon (`realtime:stopped`,
envoyé une fois par `realtime.js`). Sur une page qui n'écoute plus, personne ne
sonnera le Chat : quand la carte lit que l'action d'un tour en pause est finie,
elle le lui dit une fois (`companion:parked-over`), et le Chat relance le tour
comme au point 4.

Expiration : la tâche cron `Companion\Infrastructure\Listeners\ExpireComputerActions`
abandonne les actions en attente depuis plus de 5 minutes et les actions prises
par l'ordinateur depuis plus de 7 minutes (`claimed_at`), 200 au plus par
passage, chacune une seule fois. La route de la page fait de même pour l'action
qu'elle lit.

Connexion coupée (décidé par Sana le 16/12/2026) : passé les 2 minutes de
l'accord, plus 15 s de marge (`CUT_GRACE_SECONDS`) pour que l'application
envoie elle-même « Personne n'a répondu », une action prise par un ordinateur
qui n'est plus en ligne (ni vu depuis 90 s, ni présent sur le serveur
d'événements) est close aussitôt, avec l'erreur `connection_lost`. Le modèle lit
que la connexion avec l'ordinateur est coupée et que rien ne confirme que
l'action est faite (`ComputerTool::CONNECTION_LOST`) : l'ordinateur a pu la
faire juste avant de partir, son résultat tardif est alors refusé (409). Une
commande garde aussi ses propres 2 minutes : elle n'est close ainsi qu'après
4 minutes 15. Un ordinateur toujours en ligne garde les 7 minutes.

## 9 ter. Une action au plus une fois

Décidé par Sana le 14/12/2026 (PR 8, « Action exécutée une seule fois ») : pas
de bail, les garanties ci-dessous suffisent. Chacune a son test
(`CompanionStoreTest`, `CompanionDeviceRequestHandlerTest`, `ComputerChatTest`,
et côté application `api.rs` / `app.rs`).

| Garantie | Comment |
| --- | --- |
| Une action n'est prise qu'une fois | `claimNext` lit la plus ancienne action `pending` de l'ordinateur, puis la passe à `claimed` seulement si elle l'est encore (`... AND status = 'pending'`) : deux demandes à la fois (le flux et l'ancienne attente longue, ou deux copies de l'application sur un même jeton) ont un seul gagnant. Une action appartient à un seul ordinateur. |
| Jamais redonnée, même après un redémarrage | `claimNext` ne lit que `pending` : une action prise ne revient jamais, ni après un nouveau `hello`. L'application ne garde aucune action à faire sur le disque (seulement sa configuration, son historique et les copies d'avant écriture), elle ne lit son travail que par `/actions/next`. |
| Un seul résultat | `finish` n'écrit que sur une action `claimed` de cet ordinateur (`... AND status = 'claimed'`) : un deuxième résultat, ou un résultat arrivé après l'abandon, est refusé (409) et ne sonne personne. L'application lit tout 4xx sauf 401, 408 et 429 comme `ResultError::Gone` et cesse d'envoyer ; un 5xx ou une coupure est réessayé (8 essais, 121 s d'attente entre eux, plus la durée de chaque essai). |
| Abandon borné | Le cron (`ExpireComputerActions`) abandonne une action `pending` après 300 s (`PENDING_SECONDS`) et une action `claimed` après 420 s depuis `claimed_at` (`CLAIMED_SECONDS`), demandes du Chat comme de « Mes ordinateurs ». Si l'ordinateur n'est plus en ligne, une action `claimed` est close dès 135 s (255 s pour une commande), avec `connection_lost`. Chaque abandon ne change l'action que si elle est encore dans l'état lu : un résultat arrivé entre-temps reste. |

Pourquoi 420 s : l'accord demandé dans Portia (120 s au plus, puis
l'ordinateur refuse seul, `APPROVAL_TIMEOUT`), plus une commande (120 s au
plus, `COMMAND_TIMEOUT`), plus son arrêt forcé (`taskkill` 10 s au plus, puis
5 s pour chacune des deux sorties), plus les attentes entre les 8 essais
d'envoi du résultat (1 + 2 + 4 + 8 + 16 + 30 + 30 + 30 = 121 s) : 381 s quand
chaque essai échoue vite. Un test (`CompanionStoreTest`) relit ces constantes
dans le code de l'application et échoue si 420 s ne les couvre plus.

Ce n'est pas un pire cas : chaque essai peut aussi attendre jusqu'à 40 s une
réponse (10 s pour se connecter) sur un réseau qui ne répond pas, soit
jusqu'à 320 s de plus, et l'ensemble peut alors dépasser 420 s. Le résultat
arrive alors après l'abandon : il est refusé comme tardif (409, rien n'est
réécrit, personne n'est sonné), l'application cesse de l'envoyer, et le
modèle a déjà lu « elle a peut-être été faite, son résultat est inconnu ».

Ce que lit le modèle pour une action abandonnée : jamais prise (ou refusée par
la personne), « l'ordinateur n'a pas répondu à temps » ; prise puis abandonnée
(un portable mis en veille au milieu d'une commande), « elle a peut-être été
faite, son résultat est inconnu » (`ComputerTool::MAY_HAVE_RUN`, `taken` lu de
`claimed_at` et de `decision`), dans l'attente dans la requête comme pour un
tour en pause. La lecture (`on_my_computer`) garde son texte : lire ne change
rien sur l'ordinateur.

Une commande plus longue que 2 minutes demanderait un bail (l'ordinateur dit
régulièrement qu'il travaille encore) : ticket futur, pas construit.
