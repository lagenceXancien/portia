# US-060 / US-061 — Endpoints de santé, HEALTHCHECK et load balancer

Date : 2026-09-28. Environnement : recette Docker (`docker compose up -d --build`,
`ENVIRONMENT=prod`), image reconstruite avec le nouveau `HEALTHCHECK`.

## État constaté avant

Le plan indiquait « aucune route health » ; en réalité `/health/live`,
`/health/ready` et `/health/version` existaient déjà. Écarts par rapport à la
fiche : pas de route `/health` racine, contrôles de readiness incomplets
(ni cache, ni uploads publics, ni secrets), `/health/version` exposait la
version et le SHA de build à tout appelant, et le `HEALTHCHECK` Docker
interrogeait `/` (page d'accueil complète, sans valeur diagnostique).

## Ce qui a été livré

- `GET /health` et `GET /healthz` : résumé `healthy`/`degraded`, `live` plus
  chaque composant de readiness, 200 ou 503 avec `Retry-After`.
- `GET /health/ready` : base de données, secrets obligatoires (JWT, trousseaux
  d'audit et BYOK, sous forme booléenne uniquement), `var/private/uploads`,
  `var/private/embeddings`, `var/cache`, `public/uploads`, balayeur Luma si
  activé.
- `GET /health/version` : 404 pour tout appel anonyme ou non administrateur,
  200 pour un administrateur actif.
- `HEALTHCHECK` de l'image sur `/health/live` (30 s, délai initial 30 s,
  3 échecs) ; le load balancer doit utiliser `/health/ready`
  (documentation : README et `docs/developer/INSTALLATION.md` §15).
- Purge de `var/cache` à chaque démarrage du conteneur : la table des routes
  est mise en cache PSR-6 dans un volume persistant et survivait aux
  redéploiements (les nouvelles routes répondaient 404 jusqu'à ce correctif).

## Preuves (recette Docker, 28/09/2026)

| Appel | Résultat |
| --- | --- |
| `GET /health` | `200 {"status":"healthy","checks":{"live":true,"database":true,"configuration":true,"private_uploads":true,"private_embeddings":true,"cache":true,"public_uploads":true}}` |
| `GET /healthz` | 200, même corps |
| `GET /health/live` | `200 {"status":"alive"}` |
| `GET /health/ready` | 200, six composants à `true` |
| `GET /health/version` anonyme | `404 {"message":"Not found."}` |
| `GET /health/version` administrateur connecté | `200 {"product":"Avatawork","version":"4.1.1","sha":"unknown"}` |
| `docker inspect avatawork_app` | `HEALTHCHECK = curl -fsS http://localhost/health/live`, état `healthy`, dernière sonde code 0 |

Tests automatisés : `tests/Unit/Presentation/HealthRequestHandlersTest.php`
(18 tests avec les contrats d'audit) : readiness verte, échec fermé sans
répertoire, sans base, sans chaque secret (aucune fuite de clé dans le corps),
résumé `/health` sain et dégradé sans version ni chemin ni hôte, version
cachée aux anonymes, membres et administrateurs inactifs.

Note : le SHA de build vaut `unknown` dans la recette car l'image n'est pas
construite avec `BUILD_SHA` ; à renseigner dans la procédure de déploiement
(US-053).
