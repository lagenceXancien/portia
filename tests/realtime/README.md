# Banc du serveur d'événements

Un banc jetable pour éprouver le serveur d'événements
([docs/infrastructure/REALTIME.md](../../docs/infrastructure/REALTIME.md)) de
bout en bout : la pile Docker livrée, à côté de celle qui tourne peut-être
déjà sur le poste (autre projet Compose, autre port, autres volumes).

| Fichier | Rôle |
| --- | --- |
| `docker-compose.bench.yml` | la pile livrée, sans nom de conteneur fixe, sur `127.0.0.1:8190` |
| `docker-compose.bench-worker.yml` | remplace le worker par celui du banc et ajoute la machine qui ouvre les connexions |
| `worker.php` | le worker réel (la boucle livrée, `ProxyWorker`), plus une authentification qui n'existe qu'ici : `Bearer bench-<nom>` entre sur le canal `device:<nom>` ; un nom écrit dans `var/realtime-bench-revoked` n'est pas prolongé |
| `signal.php` | sonne par le point de publication de l'application (`SignalInterface`) |
| `load.mjs` | ouvre N connexions, mesure, et affiche une ligne par seconde |

Rien de tout cela n'entre dans une image : `tests/` n'y est pas copié.

## Monter le banc

Depuis la racine du dépôt, avec un `.env` qui contient `REALTIME_ENABLED=true`,
`REALTIME_API_KEY` (32 caractères au moins) et
`REALTIME_STREAM_URL=http://localhost:8190/connection/uni_sse` :

```bash
BENCH="docker compose -p portia-events-bench -f docker-compose.yml -f tests/realtime/docker-compose.bench.yml -f tests/realtime/docker-compose.bench-worker.yml --profile realtime"
$BENCH up -d --build
```

Sans le troisième fichier, c'est le worker livré qui répond : il n'admet que
les ordinateurs appairés, avec leur jeton `pc_…` (docs/infrastructure/REALTIME.md,
§ 2 bis) ; `Bearer bench-…` y reçoit `4501 refused`.

## Éprouver

```bash
# Écouter
curl -N -X POST -H 'Authorization: Bearer bench-alpha' -d '{}' http://127.0.0.1:8190/connection/uni_sse

# Sonner, puis couper
docker exec -u www-data portia-events-bench-app-1 php tests/realtime/signal.php ring alpha
docker exec -u www-data portia-events-bench-app-1 php tests/realtime/signal.php disconnect alpha

# Révoquer : la connexion est fermée à sa prochaine prolongation (15 minutes au plus)
docker exec portia-events-bench-app-1 sh -c 'echo alpha >> var/realtime-bench-revoked'
```

## Mesurer

```bash
$BENCH --profile load run --rm load --count 3000 --rate 500 --watch 150
```

Pendant les secondes de `--watch`, faire subir au serveur ce qu'on veut
mesurer ; les lignes `t=…` et le `SUMMARY` final le montrent.

| Geste | Commande |
| --- | --- |
| Sonner les N abonnés par l'application | `docker exec -u www-data portia-events-bench-app-1 php tests/realtime/signal.php burst load 3000` |
| Redémarrer les workers (ce que fait un déploiement) | `docker exec portia-events-bench-app-1 sh -c 'kill $(pidof rr)'` |
| Figer les workers, puis les relâcher | `kill -STOP $(pidof rr)`, `kill -CONT $(pidof rr)` de la même façon |
| Redémarrer Centrifugo (tous les abonnés coupés d'un coup) | `docker restart portia-events-bench-centrifugo-1` |
| Relever la mémoire | `docker stats --no-stream` |

## Démonter

```bash
$BENCH --profile load down -v --rmi local
```
