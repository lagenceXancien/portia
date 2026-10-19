# Orchestration des veilles

## Contrat d'execution

`Avatawork.Watch.ExecuteV1` est le workflow durable de la V1. Il utilise la
task queue `avatawork-watch-v1` et appelle, dans l'ordre, les activites :

1. planification ;
2. decouverte ;
3. collecte ;
4. normalisation ;
5. deduplication ;
6. analyse IA ;
7. corroboration ;
8. persistance ;
9. decision d'alerte ;
10. livraison.

Une activite terminee n'est pas rejouee si son nom figure deja dans l'etat du
run. La cle `{runId}:{stage}` doit etre transmise a tout effet externe. Les
heartbeats et l'historique Temporal ne transportent jamais de contenu brut,
de secret ou de donnee personnelle : uniquement les identifiants opaques,
empreintes, et compteurs necessaires a la reprise.

## Modes

L'activation fonctionnelle suit le schema produit existant :
`Administration > Parametres > Fonctionnalites > Chat > Flux d'ingestion web >
Monitor`. La veille est ensuite planifiee uniquement par le `cron.php` central
d'Avatawork ; aucun ordonnanceur applicatif parallele ne doit etre lance.

- `WATCH_ORCHESTRATOR=local` execute le meme pipeline synchronement pour le
  developpement et les tests. Il n'est pas autorise en staging.
- `WATCH_ORCHESTRATOR=temporal` demarre un workflow puis rend la main. Cette
  valeur est obligatoire en staging.
- `WATCH_TEMPORAL_TEST_MODE=1` injecte l'executeur deterministe de test dans le
  worker sans demarrer l'application. Cette variable est interdite en staging.

Le cron `app:watch:schedule` ne collecte aucune page. Il selectionne les
veilles actives et dues, cree leurs runs de facon idempotente puis les remet a
l'orchestrateur. Un echec de remise degrade la sante et le run, mais ne met pas
la veille en pause et ne l'archive pas.

## Exploitation du worker

L'unite `ops/systemd/avatawork-watch-worker.service` demarre RoadRunner avec
`config/temporal/rr.staging.yaml`, qui transmet le certificat client mTLS et
verifie le nom du serveur Temporal Cloud. `config/temporal/rr.yaml` reste la
configuration locale sans TLS. Le service doit utiliser le meme commit et les
memes variables que PHP-FPM. Son preflight refuse le runner local, un stockage
de preuves local ou des secrets incomplets. Le redemarrage est automatique ;
Temporal restitue les activites non acquittees et conserve les timers.

Le healthcheck RoadRunner doit etre supervise independamment de PHP-FPM. Une
relance controlee consiste a arreter le service, attendre la fin du delai de
grace, deployer le nouveau code compatible avec les workflows V1, puis
redemarrer. Toute evolution non deterministe cree un workflow V2 au lieu de
modifier le comportement rejoue de V1.

La route RoadRunner `/health?plugin=temporal` ecoute uniquement sur loopback.
Le service l'interroge apres demarrage et echoue si le plugin Temporal n'est
pas pret dans les 30 secondes.

## Validation de reprise

Le 22 juillet 2026, un workflow V1 reel avec un delai injecte par activite a
ete demarre sur Temporal CLI 1.8.0 et RoadRunner 2025.1.15. Les cinq processus
worker ont ete arretes apres deux secondes puis redemarres. Le workflow a fini
en succes : 10 activites planifiees, 10 terminees, aucun echec de workflow et
aucun effet duplique.
