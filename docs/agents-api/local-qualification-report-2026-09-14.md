# Rapport de qualification locale — 14 septembre 2026

Ce rapport rejoue celui du 13 septembre sur le code d'aujourd'hui, après les
six corrections de la campagne (B19 à B24) et la fermeture de D25.

## État contrôlé

- Branche : `codex/recette-fiabilite-modules`
- Le banc exclut de l'empreinte les rapports générés et le script superviseur
  Temporal, sans rapport avec cette livraison.

## Commandes et résultats

| Commande | Résultat observé |
|---|---|
| `php vendor/bin/phpunit` | Code 0 — 2 868 tests, 44 626 assertions, 2 ignorés. |
| `npm run test:unit` | Code 0 — 81 fichiers, 635 tests. |
| `npm run build` | Code 0. |
| `php vendor/bin/phpstan analyse src/AgentWork src/Dataset …` | Code 0 sur le périmètre modifié ; trois erreurs subsistent dans des fichiers non touchés (`GenerateDocumentCommandHandler`, `SelectedSourceContextBuilder`). |
| `php bin/sync-openapi-routes.php --check` | Code 0. |
| `node scripts/run-release-authenticated-e2e.mjs` | Code 0 — 12 contrôles Billing, 2 publics, **3 mobiles**, 12 authentifiés. |
| Le même, `AVATAWORK_MYSQL_QUALIFICATION=1` sur MariaDB local | Code 0 — 12 contrôles de crédits persistés sur MySQL, deux courses de règlement, 2 + 3 + 12 scénarios. |
| `node scripts/qa-agents-mysql.mjs --authenticated` | Code 0 — MySQL jetable en conteneur, courses financières, restauration conjointe de 79 enregistrements AgentWork et de l'empreinte d'un fichier privé. |
| `node scripts/qa-agents-s3.mjs` | Code 0 — MinIO jetable, adaptateur S3 en écriture/lecture/effacement, 12 scénarios authentifiés avec stockage privé sur S3, sauvegarde et restauration de 3 objets. |
| `node scripts/qa-agents-temporal.mjs` | Code 0 — vrai serveur Temporal local, workflow unique, second envoi refusé, worker arrêté entre deux activités puis relancé, mission reprise et réglée (0,003 crédit sur 0,1). |

## Ce que le mobile a ajouté

Le banc a désormais un projet `release-authenticated-mobile` (Pixel 7). Il
passe avant les autres scénarios authentifiés, qui dépensent le crédit de
l'espace : un refus de crédits ne dirait rien de l'écran.

Il a trouvé un défaut du banc que rien ne pouvait voir autrement : le
fournisseur déterministe ne répondait pas pour la capacité que le banc
lui-même place en tête du catalogue de chat. Toute demande envoyée **depuis
l'écran** tombait donc sur un fournisseur absent — invisible tant que tous les
scénarios passaient par l'API avec un modèle explicite.

## Limites explicites

Inchangées depuis le 13 septembre, et ce sont elles qui définissent la recette
réelle :

- Aucun appel Agents API payant n'a été exécuté.
- Aucun modèle, tarif, quota, vault, environnement, sous-agent ou webhook du
  compte OpenAI n'est déclaré qualifié.
- Aucun compte Microsoft ou Composio réel n'a été utilisé.
- Les durées commerciales et les seuils d'exploitation restent non configurés.
- Le VPS Hostinger et le futur VPS de production ne sont pas mesurés.
- La production reste désactivée (`RuntimeProfile::admit`).
