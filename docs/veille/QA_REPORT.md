# Rapport QA C13 - Agent IA de veille

Date : 22 juillet 2026
Branche : `codex/veille-agent`
Environnement : Windows local, PHP 8.2.12, Node.js 25.5.0, MySQL local et
SQLite ephemere.

## Verdict

Le perimetre local et substitue de la V1 est conforme. Aucun defaut critique
ou majeur n'est ouvert dans le module Veille. Le deploiement staging et la
mesure reelle sur fournisseurs restent soumis au portail C14 ; le present
rapport ne les assimile pas a une validation Cloud.

## Portes obligatoires

| Controle | Resultat |
|---|---|
| PHPUnit complet | 1 482 tests, 40 208 assertions, 2 ignores, vert |
| Vitest complet | 133 fichiers, 648 tests, vert |
| Build Vite production | vert ; avertissements CSS/chunk de baseline C0 |
| Tests Watch cibles | vert, y compris API, fournisseurs, IA, emails, securite, migration et replay |
| Pipeline URL/sujet/hybride | 3 cas, vrais adaptateurs avec HTTP et fournisseurs substitues |
| Chromium mobile/desktop/clavier | 3 cas, vert apres prechauffage du serveur Vite |
| SQLite neuve | migrations `44700`, `44710`, `44720`, `44730`, `44740` presentes |
| MySQL existant | migration locale au niveau `44740` |
| Doctrine et OpenAPI | mapping et inventaires public/admin valides |
| Analyse statique du diff Veille | PHPStan sans erreur |
| Diagnostic SRE reel | conteneur, handlers Admin et agregations SQL resolus |

Le premier chargement Chromium a froid a depasse 30 secondes pendant la
compilation a la demande de Vite. Une requete de prechauffage, equivalente au
build deja realise en staging, ramene la campagne a 7,1 secondes et les trois
cas passent. Aucun timeout n'apparait sur les assets construits.

## Charge et latence

La sonde versionnee `tests/Performance/Watch/WatchScaleTest.php` utilise le
vrai `WatchScheduler`, les entites, la politique critique, les dix etapes du
runner local et la livraison idempotente :

- 10 000 veilles actives planifiees par lots indexes de 1 000 ;
- 10 000 workflows et runs uniques ; second passage : zero veille due ;
- temps local final observe : **131,43 ms** pour la planification des 10 000 ;
- 1 000 parcours critiques simules, 2 000 livraisons par canal ;
- replay de chaque alerte : zero nouvel envoi ;
- p95 local orchestration + decision + livraison : **0,39 ms**.

Le seuil automatise local est 250 ms, tres inferieur au SLO de 300 000 ms.
Le SLO staging de cinq minutes inclut les temps Firecrawl, Serper, IA,
Temporal Cloud et SMTP ; sa preuve finale appartient au pilote C15.

## Matrice d'acceptation

| Scenario | Preuve automatisee |
|---|---|
| Veille URL | pipeline collecte URL et run manuel/API |
| Sujet Serper vers Firecrawl | pipeline d'integration `topic` |
| Hybride | URL imposee + decouverte, deduplication a deux URL |
| URL existante modifiee | tests d'ingestion : meme DataUnit, empreinte et embedding actualises |
| Critique corrobore | corpus IA + sonde de livraison immediate |
| Critique non corrobore | corpus IA : disposition `review` |
| Digest sans urgent repete | synthese et repository `digest` uniquement |
| Pause/reprise/archive/run | domaine, handlers et UX |
| Panne fournisseur | circuit breaker, Serper hybride partiel et echec terminal persiste |
| Crash/replay | reprise Temporal C6 + idempotence et replay de livraison C13 |
| Acces autre workspace | refus par Work Folder |
| Migration active/error | donnees representatives et idempotence 44720 |
| Retention | preuve 90 jours et manifestes de reprise 24 mois, sans rupture de l'audit |
| Flag desactive | navigation masquee et API rejetee sans suppression de donnees |

## Baseline non bloquante

L'appel PHPStan monolithique depasse 180 secondes. Les partitions confirment
des erreurs historiques dans des domaines non modifies (notamment anciens
providers IA, Billing, Affiliate et Cron). Tous les fichiers Veille et leurs
points d'integration modifies sont analyses sans erreur. Les profils PHPCS et
PHPMD du depot signalent aussi des conventions compactes et seuils de
complexite non appliques comme portes C0 ; aucune reecriture mecanique massive
n'a ete faite au lot QA afin de ne pas meler du style aux preuves fonctionnelles.

## Conclusion

C13 est ferme localement. Les seules preuves encore absentes exigent des
ressources externes autorisees : Temporal Cloud, S3, Langfuse prive, SMTP et
staging. Elles sont regroupees au portail unique C14.
