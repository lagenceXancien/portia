# US-014 — Rejeu de la suite de tests après mise à jour des dépendances

Date : 2026-09-25, après les commits US-010, US-011 et US-013 (Composer et npm)
et la mise en place de la recette Docker (US-005).

| Vérification | Résultat | Environnement |
| --- | --- | --- |
| PHPUnit complet | **OK — 1335 tests, 38 335 assertions, 0 échec** | PHP 8.2.34 (conteneur identique à la CI), `variables_order=EGPCS` |
| Filtre CI `Security\|AvataworkBrandContract` | OK — 288 tests | idem |
| Vitest | OK — 18 fichiers, 81 tests | Node 22 local ; Node 24 en CI |
| Build Vite (`npm run build`) | OK | idem |
| Démarrage Docker (`docker compose up -d --build`) | OK — migrations exécutées, conteneur `healthy` | Docker Desktop, image `php:8.2-fpm-bookworm` |
| Connexion administrateur avec les identifiants du `.env` | OK — HTTP 200, cookies `Secure` et `HttpOnly` | mode `ENVIRONMENT=prod` |

Rapports JUnit archivés :

- Rapports JUnit PHPUnit et Vitest : retirés lors de la réunion avec la V5.1 (15/10/2026), ils portaient sur la version d'avant ; à régénérer sur la version réunie.

La CI produit les mêmes rapports à chaque exécution (`var/reports/phpunit.xml`
et `var/reports/vitest.xml` dans les artefacts `php-evidence-<sha>` et
`frontend-evidence-<sha>`).
