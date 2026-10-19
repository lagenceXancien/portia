# Audit de livraison — Agent IA de veille

Date : 22 juillet 2026
Branche : `codex/veille-agent`
Périmètre : candidat local avant portail C14

## Verdict

Les lots C0 à C13 et la préparation locale C14 sont implémentés. Le candidat
est testable et migrable sur MySQL/SQLite. Il n'a été ni poussé ni déployé.
Les seules portes non franchissables localement sont le smoke staging réel et
le pilote de 72 heures C15.

## Revue de clôture

| Invariant | Preuve locale | Statut |
|---|---|---|
| États fonctionnel et technique séparés | domaine, API, migration legacy | Conforme |
| Échec terminal sans désactivation | activité `failure`, run `failed`, veille `active + error` | Conforme |
| Panne Serper hybride récupérable | URL imposée collectée, run partiel avec erreur sûre | Conforme |
| Reprise et replay idempotents | manifestes par étape, workflow/version, tests de replay | Conforme |
| Source officielle non auto-déclarée | `config.primary_urls`, garde SSRF, UI et politique IA | Conforme |
| Firecrawl/Serper bornés | URL finale, type, taille, délai, retry, circuit breaker | Conforme |
| Preuves 90 jours | purge blob avant oubli de la référence | Conforme |
| Métadonnées/manifestes 24 mois | migration `44740`, purge cron idempotente par run | Conforme |
| Droits Work Folder | policy commune et refus inter-workspace | Conforme |
| Notification sans doublon | état par canal et clé d'idempotence | Conforme |
| 10 000 veilles | sonde versionnée, second passage sans replanification | Conforme localement |
| p95 critique < 5 min | 0,39 ms sur runner local | À mesurer en staging |
| Temporal Cloud/S3/SMTP/Langfuse | preflight et adaptateurs prêts | Accès externe requis |
| Pilote 20 veilles/72 h | protocole et rapport automatisé prêts | C15 en attente |

## Portes exécutées

- PHPUnit : 1 482 tests, 40 208 assertions, 2 ignorés, vert.
- Vitest : 133 fichiers, 648 tests, vert.
- Build Vite de production : vert ; avertissements CSS/chunks historiques.
- PHPStan sur le module, ses API et `44740` : aucune erreur.
- SQLite neuve : migrations Watch jusqu'à `44740`, vert.
- MySQL local : version courante `44740`, aucune migration restante.
- Mapping Doctrine, inventaire OpenAPI et diagnostic Watch : verts.
- Charge : 10 000 planifications en 131,43 ms ; p95 critique local 0,39 ms ;
  2 000 livraisons uniques après replay.

## Portail externe restant

Le portail C14 doit fournir en une seule fois l'autorisation de push et de
déploiement staging, puis les accès Temporal Cloud, S3, Langfuse privé, SMTP,
staging et le jeu de 20 veilles autorisées. Après smoke réel, le pilote C15
doit observer 72 heures continues avant toute déclaration de livraison finale.
