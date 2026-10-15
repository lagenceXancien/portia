# Rapport de qualification locale — 13 septembre 2026

## État contrôlé

- Commit de base : `10a7fdaa980beeb93b4a877688de2964c27f1e00`
- Manifeste détaillé : `var/reports/agents-api-code-state.json`

Les rapports générés et le script superviseur Temporal sans rapport avec cette livraison sont exclus de l’empreinte par le banc. Le dépôt était volontairement non validé dans Git pendant la campagne.

## Commandes et résultats

| Commande | Résultat observé |
|---|---|
| `php vendor/bin/phpunit` | Code 0 — 2 802 tests, 44 246 assertions, 2 ignorés. |
| `php vendor/bin/phpunit tests/Unit/AgentWork` | Code 0 — 111 tests, 424 assertions. |
| `npm run test:unit` | Code 0 — 78 fichiers, 607 tests. |
| `php vendor/bin/phpstan analyse --level=5 --no-progress …` | Code 0 — aucune erreur sur AgentWork et les services modifiés. |
| `npm run build` | Code 0 — 710 modules transformés ; avertissements connus pour `::highlight` et ApexCharts. |
| `composer qa:sqlite` | Code 0 — installation SQLite neuve vérifiée. |
| `node scripts/run-release-authenticated-e2e.mjs` | Code 0 — 12 contrôles Billing, 2 tests publics et 11 authentifiés. |
| `node scripts/qa-agents-mysql.mjs --authenticated` | Code 0 — MySQL 8.4, courses financières, 2 tests publics, 11 authentifiés, restauration de 60 enregistrements AgentWork et 1 fichier privé. |
| `node scripts/qa-agents-s3.mjs` | Code 0 — adaptation S3, 2 tests publics, 11 authentifiés, sauvegarde/restauration et empreinte d’un objet. |
| `node scripts/qa-agents-temporal.mjs` | Code 0 — serveur Temporal local réel, workflow unique, reprise après redémarrage worker, mission réussie, coût simulé de 0,003 crédit. |
| `php bin/sync-openapi-routes.php --check` | Code 0. |
| `git diff --check` | Code 0. |

## Portée

Les bancs authentifiés traversent les routes, sessions, protections CSRF, Access, ORM, Billing, fichiers privés, Privacy et écrans Avatawork. Les tests MySQL et S3 utilisent des conteneurs jetables. Le banc Temporal utilise un vrai serveur Temporal local et un vrai worker ; seul le fournisseur Agents y est simulé.

## Limites explicites

- Aucun appel Agents API payant n’a été exécuté.
- Aucun modèle, tarif, quota, vault, environnement, sous-agent ou webhook du compte OpenAI n’est déclaré qualifié.
- Aucun compte Microsoft ou Composio réel n’a été utilisé dans cette campagne.
- Les durées commerciales et les seuils d’exploitation restent non configurés.
- Le VPS Hostinger et le futur VPS de production ne sont pas mesurés.

Ces limites définissent la recette réelle. Elles ne correspondent plus à du développement local manquant.
