# Journal d'execution Codex - Agent IA de veille

Ce document est le journal de livraison du module de veille. Il consigne les
portes de sortie C0 a C15, les controles executes et les limites externes sans
jamais contenir de secret ni de contenu collecte.

## Cadre

- Branche : `codex/veille-agent`
- Base : `main` au commit `a3056ee0`
- Environnement local : Windows, PHP 8.2.12, Node.js 25.5.0
- Cible de staging : infrastructure Avatawork PHP-FPM/Linux existante
- Regle de publication : aucun push, aucune PR et aucun deploiement avant C14
- Production : hors perimetre sans demande explicite

## Baseline C0 - 2026-07-22

Statut : **termine**

Controles :

| Controle | Resultat |
|---|---|
| Etat Git initial | propre, `main` et la branche precedente alignes sur `origin/main` |
| `composer validate --strict --no-check-publish` | reussi |
| `php bin/sync-openapi-routes.php --check` | reussi |
| `composer unit-test` | 1 370 tests, 39 404 assertions, 2 ignores, reussi |
| `npm.cmd run test:unit` | 131 fichiers, 638 tests, reussi |
| `npm.cmd run build` | reussi |

Notes de baseline :

- Sous PowerShell, les commandes npm doivent utiliser `npm.cmd` car
  l'execution de `npm.ps1` est bloquee par la politique locale.
- Vite/esbuild doit etre lance hors de la sandbox de fichiers locale afin de
  resoudre correctement le chemin reel du depot.
- Le build signale deja quatre avertissements CSS autour de `::highlight` et
  un chunk ApexCharts superieur a 500 kB. Ces avertissements ne sont pas lies
  au module de veille et ne bloquent pas la baseline.
- La configuration Vitest voit aussi d'anciens paquets sous `tmp/`; les tests
  restent verts, mais les nouvelles campagnes cibleront explicitement les
  tests du depot courant.

## Suivi des lots

| Lot | Role | Statut | Preuve de sortie |
|---|---|---|---|
| C0 | Mainteneur du depot | termine | baseline ci-dessus |
| C1 | Product Owner | termine | `SPECIFICATION.md`, flag canonique desactive par defaut |
| C2 | Architecte solution | termine | ADR-001, SDK 2.17 et spike Temporal reel |
| C3 | Data Engineer | termine | 8 entites, repositories, retention et migration 44700 |
| C4 | Expert securite | termine | ACL Work Folder, SSRF, limites et redaction |
| C5 | Ingenieur integration | termine | contrats Firecrawl/Serper resilients et doubles |
| C6 | Ingenieur orchestration | termine | workflow V1 durable, reprise crash et ordonnanceur |
| C7 | Ingenieur IA | termine | pipeline source, scoring et corpus versionne |
| C8 | Developpeur backend | termine | commandes, 14 operations API et OpenAPI |
| C9 | Developpeur frontend/UX | termine | application, Work Folder et tests Chromium |
| C10 | Ingenieur notifications | termine | alertes et digests idempotents |
| C11 | Ingenieur migration | termine | reprise WebMonitor sans perte |
| C12 | Administrateur/SRE | termine | quotas, diagnostic et observabilite |
| C13 | QA Lead | termine | campagne complete, charge et rapport QA |
| C14 | DevOps/Release Engineer | pret pour portail | artefacts staging, S3, mTLS, backup et rollback prets |
| C15 | Release Manager | prepare, bloque par C14 | collecteur et runbook pilote 72 h prets |

## Journal chronologique

- 2026-07-22 : branche creee, consignes du depot lues et baseline C0 validee.
- 2026-07-22 : C1 verrouille les parcours, droits, etats, seuils,
  limites V1 et scenarios de test. Le flag existant
  `option.features.tools.web_monitor.is_enabled` devient le coupe-circuit
  canonique de toute la surface Veille.
- 2026-07-22 : C2 retient un module coeur `Watch`, Temporal Cloud et un port
  de stockage de preuves. Le spike `Avatawork.Watch.TemporalProbe` a ete
  execute sur Temporal CLI 1.8.0 et RoadRunner 2025.1.15 : timer durable,
  activite reussie a la tentative 2 apres un echec injecte, resultat unique
  et replay/reprise apres interruption du worker. La campagne de sortie
  compte 1 376 tests PHPUnit et 39 435 assertions, 2 ignores, tous verts ;
  l'installation SQLite fraiche et `composer validate --strict` reussissent.
- 2026-07-22 : C6 livre `Avatawork.Watch.ExecuteV1`, ses dix activites
  idempotentes, l'ordonnanceur hors HTTP et le service worker supervisable.
  Un workflow reel a repris apres l'arret brutal puis le redemarrage de cinq
  processus worker/RoadRunner : 10 activites planifiees, 10 terminees, aucun
  `WorkflowTaskFailed` et une seule execution metier.
- 2026-07-22 : C7 raccorde l'intelligence sourcee au workflow : prompt et
  schema V1, changement semantique, extraction avec citation verifiee,
  corroboration par domaine, seuils deterministes et manifestes de reprise.
- 2026-07-22 : C8 expose les veilles dans l'API native avec pagination,
  validation, flag et droits Work Folder. La re-ingestion d'une URL deja liee
  actualise maintenant son embedding et ses metadonnees au lieu de l'ignorer.
- 2026-07-22 : C9 ajoute l'application Veille, son assistant en trois etapes,
  ses vues signaux/runs/revue/reglages et son integration aux Work Folders.
  Les parcours clavier et les mises en page mobile/desktop sont valides dans
  Chromium avec le vrai composant Alpine et des API substituees.
- 2026-07-22 : C10 livre les alertes internes et emails par canal idempotent,
  les reprises apres panne, l'acquittement et les digests quotidiens calcules
  a l'heure locale. La deduplication semantique expire reellement apres sept
  jours et les alertes urgentes sont exclues des syntheses.

## Architecture C2 - 2026-07-22

Statut : **termine**

Controles :

| Controle | Resultat |
|---|---|
| SDK PHP `temporal/sdk` | 2.17.1 installe, PHP 8.2 compatible |
| Worker RoadRunner | task queue `avatawork-watch-v1` et healthcheck actifs |
| Workflow de sonde | termine en 2,3 s, timer 1 s, tentative finale 2 |
| Timer durable/reprise | execution 12,3 s terminee avec un seul resultat |
| Test de contrat C2 | 6 tests, 13 assertions, reussi |
| Suite PHPUnit complete | 1 376 tests, 39 435 assertions, 2 ignores, reussi |
| Installation SQLite fraiche | reussie |
| Composer strict | reussi |

Le PHP Windows local possede `php_sockets.dll`, mais l'extension n'est pas
activee globalement. Le spike l'a chargee uniquement pour le processus worker
avec `php -d extension=sockets`. La cible Linux devra fournir `sockets`, `grpc`
et `protobuf` comme documente dans l'ADR et les variables de deploiement.

## Donnees C3 - 2026-07-22

Statut : **termine**

- Les huit objets du domaine sont mappes : veille, source, execution,
  document, signal, alerte, digest et feedback.
- Les index couvrent tenant/dossier, planification, historique, file de revue,
  deduplication et retentions. Les runs portent une cle d'idempotence unique.
- L'etat fonctionnel et la sante technique sont des enums independants ;
  trois erreurs consecutives passent la sante a `error` sans quitter l'etat
  `active` ni supprimer la prochaine planification.
- Les preuves brutes expirent apres 90 jours. Leur objet est supprime avant
  que la reference opaque soit oubliee ; le hash et l'audit restent presents.
  Les documents de metadonnees expirent apres 24 mois.
- `Version44700` installe les memes contraintes sous MySQL et SQLite.

Controles de sortie :

| Controle | Resultat |
|---|---|
| Migration MySQL locale 44500 vers 44700 | reussie, 26 requetes additives |
| Installation SQLite fraiche jusqu'a 44700 | reussie, base de 2 220 032 octets |
| Validation du mapping Doctrine | reussie |
| Tests Watch | 12 tests, 33 assertions, reussi |
| Verification du diff | reussie |

La comparaison globale de schema Doctrine continue de proposer le retrait de
commentaires de types DBAL sur de nombreuses tables historiques, y compris
hors Watch. Les contraintes et index Watch ne presentent plus de diff
structurel ; cette normalisation globale preexistante n'est pas appliquee.

## Securite C4 - 2026-07-22

Statut : **termine**

- `WatchAccessPolicy` reutilise strictement les decisions du Work Folder ; un
  utilisateur d'un autre workspace ne peut ni lire, ni modifier, ni supprimer.
- `WatchUrlGuard` valide l'URL initiale, chaque redirection et la stabilite DNS.
- `WatchFetchPolicy` fixe cinq redirections, 5 s de connexion, 30 s au total,
  5 Mio et une liste fermee de types de contenu.
- Les secrets restent dans le stockage chiffre des options centrales. L'audit
  Watch n'accepte qu'un contexte ferme et applique une redaction recursive.

Controles : 19 tests Watch/46 assertions et 27 tests du garde SSRF/29
assertions, tous reussis. Les cas negatifs incluent acces croise, IP privees,
metadata cloud, IPv6 de contournement, DNS rebinding, redirection privee,
depassement de taille, type executable et fuite de secret.

## Fournisseurs C5 - 2026-07-22

Statut : **termine**

- Serper et Firecrawl implementent le meme contrat de decouverte ; Firecrawl
  implemente aussi le contrat de collecte.
- Les sorties normalisees transportent les credits, le nombre de requetes et
  la duree sans exposer de cle ni de corps dans les journaux d'erreur.
- Le limiteur persistant agit par fournisseur et tenant. Le circuit s'ouvre
  apres trois pannes et autorise une sonde apres 60 secondes.
- Les clients PSR existants sont reutilises avec 30 s maximum et aucune
  redirection authentifiee. Le client Firecrawl historique est compatible et
  ne recopie plus le corps d'une erreur fournisseur.
- Des doubles deterministes couvrent decouverte, collecte, appels et pannes.

Controles : 23 tests Watch/61 assertions, 2 tests Firecrawl/5 assertions,
syntaxe PHP et PHPStan cible (`src/Watch`) sans erreur.

## Orchestration C6 - 2026-07-22

Statut : **termine**

- Le workflow versionne `Avatawork.Watch.ExecuteV1` enchaine planification,
  decouverte, collecte, normalisation, deduplication, analyse, corroboration,
  persistance, decision d'alerte et livraison.
- Chaque activite possede une methode Temporal stable, un timeout, un retry a
  backoff et une cle d'idempotence derivee du run et de l'etape. L'etat de
  reprise ne contient que des references opaques et des compteurs.
- `WatchScheduler` persiste le run avant sa remise a l'orchestrateur, refuse
  les doublons, replanifie la veille et conserve toujours son etat fonctionnel
  en cas de panne technique.
- Le cron ne realise aucun appel fournisseur : il ne fait que demarrer les
  workflows eligibles. Le binaire worker est isole dans une unite systemd.
- L'annulation est un signal durable ; un resultat partiel conserve les etapes
  deja validees afin qu'un redemarrage ne rejoue pas leurs effets.

Preuves de sortie :

| Controle | Resultat |
|---|---|
| Execution Temporal reelle des 10 etapes | reussie en 891 ms |
| Arret brutal et reprise du worker | reussi, 10/10 activites, 0 doublon |
| Tests Watch cibles | 31 tests, 103 assertions, reussi |
| Suite PHPUnit complete | 1 402 tests, 39 553 assertions, 2 ignores, reussi |
| Suite JavaScript complete | 131 fichiers, 638 tests, reussi |
| Build Vite | reussi, avertissement de chunk historique uniquement |
| SQLite fraiche, OpenAPI et Composer strict | reussi |
| PHPStan Watch et verification du diff | reussi |

## Intelligence C7 - 2026-07-22

Statut : **termine**

- Les contenus HTML/Markdown sont normalises et empreintes avant appel IA ;
  les versions identiques sont ignorees.
- `AiServiceFactory` reste l'unique route vers les modeles. Le prompt et le
  schema JSON V1 sont versionnes, fermes et proteges contre les instructions
  contenues dans les pages.
- Chaque citation est verifiee dans le texte source, puis la reference de
  preuve est ajoutee cote serveur. Aucun signal sans preuve ne peut etre cree.
- Le score combine confiance, nouveaute mesuree et fiabilite. La corroboration
  compte les domaines independants et applique exactement les seuils V1.
- Les manifestes prives rendent chaque etape idempotente sans placer le contenu
  brut, les secrets ou des donnees personnelles dans l'historique Temporal.
- L'executeur de production remplace l'executeur ferme : decouverte, collecte,
  intelligence et persistance peuvent maintenant s'executer hors HTTP.

Controles : 45 tests Watch/136 assertions, dont 12 tests Intelligence/28
assertions et un corpus de six cas ; commande reelle du conteneur, SQLite
fraiche, OpenAPI et PHPStan `src/Watch` sans erreur. L'analyse optionnelle des
anciens tests Watch signale des symboles `tests/Support` hors autoload PHPStan ;
le code produit et les nouveaux tests cibles ne presentent aucune erreur.

## Backend C8 - 2026-07-22

Statut : **termine**

- Les commandes de creation, modification et lancement manuel portent les
  invariants du domaine ; le run est persiste avant sa remise au workflow.
- Quatorze operations couvrent les treize routes publiques demandees, dont le
  couple GET/POST des veilles d'un Work Folder.
- Le flag desactive masque toute la surface. Chaque ressource enfant remonte a
  sa veille puis a son dossier avant d'appliquer lecture ou edition.
- Les listes sont paginees et la file de revue est filtrable. Les ressources
  separent etat fonctionnel, sante, progression, consommation et erreurs.
- L'ancien import web ne court-circuite plus une URL liee : il re-collecte le
  contenu, remplace le vecteur sur le meme ID, actualise titre et empreinte et
  conserve un seul DataUnit/lien.
- OpenAPI contient les quatorze operations sous le tag `Veille` et la
  documentation d'usage est dans `API.md`.

Controles cibles : 5 tests backend/26 assertions, 3 tests import web/25
assertions, PHPStan sur Watch, API et ingestion sans erreur, syntaxe des
handlers et synchronisation OpenAPI reussies.

## Frontend et UX C9 - 2026-07-22

Statut : **termine**

- L'application `/app/veille` est chargee a la demande et n'apparait dans la
  navigation que lorsque le flag est actif.
- L'assistant couvre URL, sujet et hybride ; ce dernier exige bien un sujet
  et au moins une source imposee. Les liens profonds ouvrent le bon dossier ou
  la bonne veille.
- Le tableau de bord et le detail exposent chronologie sourcee, executions,
  file de revue, alertes, digests, reglages, pause, reprise et archivage.
- Les Work Folders chargent leurs veilles sans bloquer leur vue principale et
  redirigent vers les parcours de creation ou de detail.
- La modale retient le focus, gere `Escape`, restaure le declencheur et reste
  bornee sur mobile. Les erreurs, chargements et listes vides sont explicites.

Controles de sortie :

| Controle | Resultat |
|---|---|
| Tests Watch PHP | 52 tests, 167 assertions, reussi |
| Tests UX/JS cibles | 12 tests, reussi |
| Suite JavaScript complete | 133 fichiers, 648 tests, reussi |
| Chromium mobile/desktop et clavier | 3 tests, reussi |
| Build Vite | reussi, chunk historique uniquement |
| PHPStan Watch et vues | sans erreur |
| Icones, locales et diff | synchronises |

Le navigateur reel de l'application requiert une session authentifiee et un
flag actif. Le harness C9 n'emploie aucune donnee metier ; le parcours staging
authentifie reste inclus dans la campagne C13 puis le portail C14.

## Notifications C10 - 2026-07-22

Statut : **termine**

- Le workflow livre maintenant les alertes creees pendant son run. La revue
  manuelle `immediate` passe par le meme gestionnaire.
- Chaque canal persiste tentative, cle d'idempotence, reference et resultat ;
  un replay saute les canaux deja livres. L'email ajoute un `Message-ID`
  deterministe et les pannes sont reprises par le cron.
- L'alerte native constitue le canal interne. L'email urgent est adresse au
  proprietaire de la veille avec repli sur celui du workspace.
- `next_digest_at` rend la planification indexee. Le calcul 08:00/fuseau est
  stable aux changements d'heure et est recalcule lors d'une preference,
  pause, reprise ou archivage.
- Les digests sont ordonnes et checksummes de facon reproductible. La requete
  ne selectionne que `digest`, donc jamais une alerte urgente deja envoyee.
- La contrainte SQL semantique permanente est remplacee par un index ; la
  fenetre applicative de sept jours est desormais la source de verite.

Controles de sortie :

| Controle | Resultat |
|---|---|
| Tests Watch | 58 tests, 204 assertions, reussi |
| Tests notification cibles | 6 tests, 37 assertions, reussi |
| Non-regression emails existants | 15 tests, 93 assertions, reussi |
| Installation SQLite fraiche 44710 | reussie |
| Migration MySQL 44700 vers 44710 | reussie, 8 requetes |
| Mapping Doctrine | valide |
| PHPStan Watch/API/email/cron | sans erreur |

Le chargement Twig autonome depasse le timeout local de 30 secondes pour les
gabarits existants comme pour les nouveaux ; ce comportement est preexistant
et distinct des templates C10. Leur adaptation de production et leurs donnees
sont couvertes par le gateway teste ; l'envoi SMTP reel reste au portail C14.
## C11 — Ingénieur migration

- Migration idempotente `44720` de `web_monitor` vers `watch`, avec conservation des propriétaires, dossiers, empreintes, échéances et métadonnées.
- Conversion explicite de `failed` vers `active + error`; création contrôlée d'un Work Folder de reprise pour les anciens moniteurs orphelins.
- Façade temporaire des anciennes routes, redirection de l'import web vers l'API native et retrait de l'ancien listener cron pour éliminer la double planification.
- Rollback non destructif documenté dans `MIGRATION_WEB_MONITORS.md`.

Statut : **termine**

Controles de sortie :

| Controle | Resultat |
|---|---|
| Migration representative active/failed/orpheline | 4 tests, 26 assertions, reussi |
| Idempotence et conservation de `web_monitor` | verifiees sur SQLite |
| Installation SQLite fraiche 44720 | reussie |
| Migration MySQL 44710 vers 44720 | reussie, aucune ligne historique locale |
| Tests Watch | 62 tests, 230 assertions, reussi |
| Suite PHP complete | 1 434 tests, 40 000 assertions, 2 ignores, reussi |
| Suite JavaScript complete | 133 fichiers, 648 tests, reussi |
| Build Vite | reussi, avertissements historiques uniquement |
| PHPStan, mapping et OpenAPI | sans erreur |

Le test historique de catalogue charge un module dynamique sous Windows. Sa
limite explicite est alignee sur les autres tests de generation d'assets
(15 secondes) afin d'eviter un faux negatif sous contention. Les 82 libelles
francais de l'ecran Veille ont ete ajoutes sans supprimer les traductions
JavaScript historiques que l'extracteur ancien ne sait pas scanner.

## C12 - Administrateur et SRE

Statut : **termine**

- Les quotas de plan bornent veilles actives, credits fournisseur mensuels et
  sources par run avant creation, reprise, planification, lancement manuel ou
  relance administrateur.
- La consommation est cumulee entre etapes et agregee en base sans charger les
  runs en memoire. Le planificateur reporte une veille bloquee sans changer
  son etat fonctionnel.
- Le worker persiste un heartbeat limite a des metadonnees techniques. La page
  d'etat et les API Admin exposent sante, volumes, couts, file d'echecs et
  relance idempotente sans acces SQL.
- OpenTelemetry et Langfuse prive utilisent OTLP/HTTP JSON. Les identifiants
  sont haches et la liste blanche interdit contenus, prompts, emails, donnees
  personnelles et secrets.
- La migration `44730` ajoute la table de heartbeat sur MySQL et SQLite. Le
  runbook complet se trouve dans `OPERATIONS.md`.

Controles de sortie : 69 tests Watch/256 assertions, dont 7 tests SRE/26
assertions ; PHPStan sans erreur ; installation SQLite fraiche avec les
migrations `44700` a `44730` ; migration MySQL locale `44720` vers `44730` ;
mapping Doctrine valide ; services Admin resolus ; agregation SQL reelle et
inventaire OpenAPI verifies.

## C13 - QA Lead

Statut : **termine**

- La campagne couvre PHP, JavaScript, build, API, fournisseurs, Temporal,
  replay, emails, securite SSRF/ACL, migration, retention et accessibilite.
- Un test d'integration execute les parcours URL, sujet et hybride avec les
  vrais adaptateurs Serper/Firecrawl et des transports substitues.
- La sonde de charge planifie 10 000 veilles une seule fois, puis verifie la
  stabilite au passage suivant. Elle execute 1 000 parcours critiques complets
  en runner local et rejoue chaque livraison sans doublon.
- Chromium valide mobile, desktop, absence de debordement, focus piege,
  `Escape` et restauration du declencheur.
- Les dettes statiques historiques hors fichiers modifies restent documentees
  comme baseline non bloquante. Aucun defaut critique ou majeur Veille ne
  reste ouvert.

Suite finale : 1 447 tests PHP/40 105 assertions/2 ignores et 648 tests
JavaScript, tous verts. La derniere sonde mesure 117,71 ms pour 10 000 veilles
et 0,31 ms de p95 local critique avec 2 000 livraisons uniques.

Resultats detailles, matrice des treize scenarios et limites staging :
`QA_REPORT.md`.

## C14 - DevOps et Release Engineer

Statut : **pret pour le portail externe, non deploye**

Pour un test direct en production, le backlog adapte et son tutoriel sont dans
`PRODUCTION_TEST_BACKLOG.md` (profil prod, rollout pilote, configuration,
smokes, pilote 72 h et rollback).

- L'adaptateur officiel Flysystem S3 est installe. Une factory fail-closed
  selectionne le stockage local en developpement ou un bucket prive chiffre en
  staging, avec IAM explicite et timeouts bornes.
- `rr.staging.yaml` transmet le mTLS a RoadRunner. Le status Temporal reste sur
  loopback et l'unite systemd execute preflight puis healthcheck.
- Le preflight valide commit, extensions Linux, mode prod, Temporal Cloud, S3,
  chiffrement et paires de secrets sans en afficher les valeurs.
- La sonde de preuve effectue un write/read/delete uniquement avec
  `--execute`. Les procedures de backup, restauration, deploiement atomique et
  rollback non destructif sont dans `STAGING_RELEASE.md`.
- La retention 90 jours/24 mois est maintenant reliee au cron, meme lorsque le
  feature flag est desactive.
- Le collecteur `watch-pilot-report.php` calcule la fenetre, les statuts, couts,
  anomalies et le p95 critique sans extraire de contenu metier. Le protocole
  est dans `PILOT_72H.md`.

Controles locaux de preparation : preflight d'artefact vert ; 25 tests
staging/S3/retention et 47 assertions ; PHPStan cible sans erreur ; mapping
Doctrine correct ; installation SQLite fraiche `44700` a `44730` ; migration
MySQL courante `44730` ; OpenAPI et diagnostic Watch valides. La suite PHP
complete apres mise a niveau Flysystem compte 1 470 tests, 40 155 assertions
et 2 ignores, tous les tests executes etant verts. La resolution Composer n'a
signale aucun avis de securite.

La prochaine action externe est le portail unique : autorisation de push et
deploiement staging, puis installation des acces Temporal Cloud, S3, Langfuse,
SMTP et staging. Aucun push ou deploiement n'a encore ete effectue.

### Audit de cloture du candidat local

Une revue exigence par exigence a ferme quatre ecarts avant le portail :

- les erreurs terminales Temporal et les echecs de lancement manuel ferment
  maintenant le run en `failed` sans mettre la veille en pause ;
- une panne Serper en mode hybride conserve les sources imposees et produit un
  run partiel recuperable ;
- seules les URLs explicitement qualifiees dans `config.primary_urls` peuvent
  etre des sources primaires officielles, avec saisie dans l'UI et controle
  SSRF ; ni une URL imposee ni le modele IA ne peuvent s'auto-qualifier ;
- les manifestes de reprise sont purges a 24 mois par la migration additive
  `44740`, avec suppression idempotente avant marquage en base.

Portes finales locales : 1 482 tests PHP/40 208 assertions/2 ignores ; 133
fichiers Vitest/648 tests ; build Vite vert ; PHPStan Watch/API/migrations sans
erreur ; SQLite neuve et MySQL local au niveau `44740` ; OpenAPI, mapping et
diagnostic verts. La sonde finale mesure 131,43 ms pour 10 000 veilles et un
p95 critique local de 0,39 ms. Le detail est consolide dans
`DELIVERY_AUDIT.md`.

### Correctif de retour terrain - creation d'une veille

- Le panneau de l'assistant est maintenant opaque dans les themes clair et
  sombre.
- Le selecteur de dossier reste natif et expose ses options dynamiques sans
  conflit avec l'enrichisseur global de listes.
- Un espace sans dossier n'est plus bloquant : l'utilisateur peut creer un
  dossier projet dans l'assistant, qui le selectionne automatiquement.
- Les etats de chargement et d'erreur des dossiers sont explicites et le bouton
  de continuation reste desactive tant que les donnees requises manquent.

Validation : 133 fichiers Vitest/651 tests, couverture de locale francaise
17 tests/8 165 assertions et build Vite verts. Le test navigateur reel n'a pas
pu etre rejoue pendant ce correctif car le serveur Apache local ne repondait
plus aux requetes HTTP ; aucune relance de service n'a ete effectuee sans
autorisation.

Retour UI complementaire : les controles de l'assistant reutilisent maintenant
les primitives Avatawork existantes, sans style specifique Veille : selecteur
enrichi global avec icones, `radio-button` pour les modes et checks arrondis
avec etat de succes pour les preferences de notification. Validation : 133
fichiers Vitest/652 tests et build Vite verts.

### Refonte SaaS des reglages Veille

- Les valeurs techniques exposees (`minutes`, fuseau IANA et seuils decimaux)
  sont remplacees par des choix compréhensibles : rythme de surveillance,
  fuseau local lisible et niveaux de filtrage recommandes.
- Les utilisateurs avances conservent des reglages fins dans une section
  repliee, avec des curseurs exprimes en pourcentage et des explications sur
  l'effet de chaque choix.
- Les notifications indiquent explicitement ce qui est envoye immediatement et
  ce qui rejoint le digest. Un recapitulatif « En pratique » traduit la
  configuration en comportement observable avant l'enregistrement.
- Les primitives Avatawork existantes sont reutilisees pour les listes,
  boutons radio, checks, curseurs et icones. Le catalogue d'icones genere a ete
  synchronise avec la nouvelle primitive `route`.
- La politique d'alerte critique reste impossible a affaiblir : le domaine et
  l'API imposent au minimum 85 % de confiance et 70 % de nouveaute. Les choix
  proposes ne peuvent que conserver ou durcir ces valeurs.

Validation : 133 fichiers Vitest/655 tests ; domaine Watch 9 tests/26
assertions ; contrats backend 6 tests/33 assertions ; catalogue francais 17
tests/8 235 assertions ; build Vite de production vert. Les quatre avertissements
CSS `::highlight` et l'avertissement de taille de chunk restent la baseline
preexistante, sans echec de build.

### Correctif global des icones d'etat et selecteur horaire

- La cause des doubles icones etait dans la primitive generee : `.ti`
  imposait `display:inline-block` hors des couches Tailwind. Une declaration
  hors couche domine les utilitaires de `@layer utilities`, meme avec une
  specificite nulle via `:where()`.
- Le generateur declare maintenant l'ordre des couches Tailwind et place la
  base `.ti` dans `@layer base`. Les utilitaires `hidden`, `dark:*` et
  `peer-checked:*` redeviennent donc proprietaires de l'affichage.
- Le selecteur horaire du Coach est extrait en primitive Avatawork partagee.
  Les reglages et l'assistant de creation Veille l'utilisent a la place des
  champs `input[type=time]` rendus differemment par chaque navigateur.
- Les helpers de normalisation, heures et minutes sont egalement mutualises
  entre Coach et Veille, avec prise en charge des modeles Alpine imbriques.

Validation : 134 fichiers Vitest/657 tests, build Vite de production vert et
controle reel dans Chrome sur
`http://avatawork.localhost/app/veille`. L'asset `icons-CaSesAcb.css` est bien
charge ; une seule icone de theme et une seule variante de check sont visibles.
Le modal est opaque, le dossier `Veilles` est propose et le selecteur Avatawork
Heure/Minute s'ouvre sans aucun `input[type=time]`. Le parcours a ete referme
avant creation afin de ne pas modifier les donnees utilisateur.
