# Livraison staging de l'Agent IA de veille

Ce runbook ne couvre que le staging PHP-FPM/Linux. Il ne donne aucune
autorisation de production. La branche reste locale tant que le portail C14
n'a pas ete accepte.

## Strategie de release

- Deployer un commit Git complet et immuable.
- Garder le feature flag Veille desactive pendant migration et smoke
  technique.
- Utiliser `WATCH_ORCHESTRATOR=temporal`; le runner local est interdit.
- Demarrer le worker avec l'unite systemd versionnee et le meme commit que
  PHP-FPM.
- Stocker les preuves dans un bucket S3 prive avec chiffrement serveur.
- Conserver la release precedente et son manifest d'assets pour le rollback.
- Ne jamais executer de migration `down` Watch pendant un rollback applicatif.

Les migrations `44700` a `44810`, y compris la reservation mensuelle Watch,
les leases Web et la politique d'expiration des credits de `44810`, sont
additives. Les tables `web_monitor` restent presentes et la facade de
compatibilite est conservee. Un retour au code precedent doit donc conserver
le schema et les donnees Watch.

## Portail C14

Les elements externes sont demandes une seule fois :

1. autorisation de pousser `codex/veille-agent` et identifiant du depot distant ;
2. autorisation explicite de deployer ce commit en staging ;
3. acces au staging, URL, mecanisme de release et compte de smoke non admin ;
4. adresse, namespace, server name et certificat client mTLS Temporal Cloud ;
5. bucket/region S3 et role IAM ou identifiants dedies a portee minimale ;
6. endpoint Langfuse prive et cles, si l'export est active ;
7. configuration SMTP staging et deux boites de reception de test ;
8. Work Folder pilote, utilisateurs de deux workspaces et 20 sujets/URL
   representatifs autorises.

Les secrets sont installes par le gestionnaire de secrets. Ils ne sont ni
colles dans le journal Codex, ni ajoutes a Git, ni transmis aux traces.

## Preflight

Installer `ops/staging/watch-worker.env.example` sous
`/etc/avatawork/watch-worker.env`, mode `0600`, puis remplacer les exemples par
des references injectees. Le fichier de cle Temporal doit aussi etre `0600`.

Le staging emploie `ENVIRONMENT=prod`, `DEBUG=false` et `CACHE=true` afin de
declencher tous les gardes de production. Avant toute bascule :

```bash
composer check-platform-reqs
php ops/staging/watch-preflight.php --runtime
php bin/console migrations:status
php bin/sync-openapi-routes.php --check
php scripts/verify-watch-operations.php
```

Le preflight refuse notamment : `ext-sockets` absente, commit non identifie,
runner local, mode de test Temporal, status RoadRunner public, mTLS incomplet,
stockage local, endpoint S3 non HTTPS, chiffrement S3 invalide et paire de
secrets Langfuse partielle. Il n'affiche jamais la valeur d'un secret.

## Portail GO vente

Veille, Brainstorm et la memoire automatique restent non commercialises tant
que ce portail n'est pas integralement vert. Aucun waiver de securite, de
dependance ou de dette statique n'est accepte. Toutes les preuves doivent
porter sur le meme SHA Git immuable :

1. `git diff --check` et syntaxe de tous les fichiers PHP ;
2. `composer audit --locked` et les audits npm, sans vulnerabilite HIGH ou
   CRITICAL, puis generation et validation reproductible du SBOM CycloneDX ;
3. `npm run qa:static-debt`, sans augmentation de baseline ;
4. PHPUnit complet, Vitest canonique et `npm run build` ;
5. installations fraiches et upgrades sur SQLite et MySQL, jusqu'a `44810` ;
6. E2E public puis `release-authenticated`, avec zero echec et zero skip ;
7. smoke live sur staging, avec fournisseurs simules en CI et workspace
   staging plafonne.

La CI archive les rapports correspondants. Un statut CI vert ne remplace pas
le smoke live, le canary QA de 24 heures ni l'autorisation C14. Toute preuve
manquante maintient explicitement le verdict NO-GO vente.

## Sauvegarde avant migration

1. Desactiver le scheduler Watch, les lancements manuels et les retries Admin.
   Arreter toute nouvelle admission avant de toucher a la base.
2. Laisser les runs `RUNNING` et `LAUNCHING` se terminer. Verifier en base
   qu'il ne reste aucun run actif ; un run `PENDING` doit etre repris ou
   expire selon la procedure de recovery, jamais abandonne silencieusement.
3. Arreter proprement le worker Watch et relever la derniere execution cron.
4. Creer un dump MySQL coherent avec un fichier d'options client `0600` :

   ```bash
   mysqldump --defaults-extra-file=/etc/avatawork/mysql-backup.cnf \
     --single-transaction --routines --triggers --events avatawork \
     | gzip > /srv/backups/avatawork-before-watch-YYYYmmddHHMM.sql.gz
   sha256sum /srv/backups/avatawork-before-watch-YYYYmmddHHMM.sql.gz
   ```

5. Verifier que le dump chiffre est copie hors de l'hote et que sa duree de
   retention couvre le pilote.
6. Activer et verifier versioning, blocage d'acces public et chiffrement du
   bucket S3. Aucun objet Watch n'existe avant le smoke.
7. Enregistrer commit, version de schema, checksum du dump, version du worker,
   politique IAM et release precedente dans le ticket de staging.

Une restauration est validee sur une base temporaire : decompression du dump,
import, `migrations:status`, mapping Doctrine et compte des `web_monitor`. La
preuve contient uniquement totaux, checksum et codes de sortie.

## Deploiement

1. Construire depuis le commit autorise : `composer install --no-dev
   --prefer-dist --no-interaction --optimize-autoloader`, `npm ci`,
   `npm run build` et `php bin/console app:cache:warm --clear`.
2. Executer le preflight d'artefact puis les tests obligatoires du rapport QA.
3. Installer la nouvelle release sans changer le lien actif.
4. Confirmer que scheduler, admissions manuelles et retries Admin sont encore
   suspendus, que les runs actifs sont draines, puis arreter proprement
   l'ancien worker : `systemctl stop avatawork-watch-worker`.
5. Appliquer `php bin/console migrations:migrate --no-interaction` une seule
   fois. Verifier explicitement `44810`, ses colonnes/index et le mapping
   Doctrine.
6. Basculer PHP-FPM et le manifest d'assets atomiquement sur la meme release.
7. Installer/recharger l'unite `ops/systemd/avatawork-watch-worker.service`,
   puis `systemctl daemon-reload && systemctl start avatawork-watch-worker`.
8. Valider `systemctl is-active`, `watch-healthcheck.php --timeout=30`, le
   heartbeat Admin et l'absence de workflow sur une autre task queue.
9. Executer `verify-watch-evidence.php --execute`. La sonde ecrit, relit et
   supprime un objet aleatoire ; aucun contenu metier n'est utilise.
10. Configurer SMTP et fournisseurs dans l'interface chiffree, puis effectuer
    les smokes URL, sujet, hybride, acces croise refuse et reprise fournisseur.
11. Reprendre le scheduler et les admissions uniquement apres le smoke
    technique, puis activer le flag pour le seul workspace QA et noter l'heure
    UTC de debut. Aucun autre workspace n'est active.

## Canary QA de 24 heures

Le canary reste limite au workspace QA pendant 24 heures completes. Il est
interdit d'elargir le flag avant la cloture de cette fenetre. Le tableau de
surveillance et le ticket de release doivent suivre au minimum :

- tout refus ou acces inter-tenant anormal sur Brainstorm, Chat et Work Folder ;
- le taux de 5xx Watch, separe des erreurs fournisseur attendues ;
- les reservations de credits refusees, `blocked_credits` et leurs reprises ;
- les reservations `reserved` ou `executing` expirees, par politique
  `release` ou `settle_estimate` ;
- l'ecart entre credits fournisseur observes, credits reserves et credits
  effectivement debites ;
- les runs Watch `PENDING`, `LAUNCHING` ou `RUNNING` au-dela de leur lease.

Toute fuite d'autorisation, double debit, reservation orpheline ou divergence
de cout non expliquee interrompt le canary et declenche le rollback. Les
seuils, captures et identifiants de correlation sont conserves avec les
preuves de release, sans contenu client ni secret.

## Smoke attendu

- L'ancienne UI redirige vers Veille sans double planification.
- Un moniteur actif et un moniteur `failed` deviennent respectivement
  `active + healthy` et `active + error`.
- Un run manuel quitte la requete HTTP, apparait dans Temporal et termine ses
  dix etapes avec une seule cle d'idempotence.
- La meme URL modifiee cree une nouvelle version de document.
- Une alerte critique officielle ou doublement corroboree est livree une fois
  en interne et par email.
- Une alerte critique non corroboree reste en revue.
- Un second workspace recoit `404`, sans fuite d'existence.
- L'arret/redemarrage du worker reprend le run sans livraison dupliquee.
- L'objet S3 est prive, chiffre et absent apres la sonde de nettoyage.

## Rollback

Declencher le rollback si le preflight echoue, si le worker ne devient pas
sain, si la migration modifie un compte historique, si une fuite inter-tenant
est observee ou si le p95 critique depasse cinq minutes de facon durable.

1. Desactiver le flag et interdire les nouveaux lancements manuels.
2. Arreter le worker, attendre le delai de grace et relever les workflows en
   cours. Ne jamais terminer brutalement un workflow Temporal sans analyse.
3. Rebasculer PHP-FPM et les assets sur la release precedente.
4. Garder les migrations Watch en place ; elles sont additives et le code
   precedent ignore ces tables.
5. Redemarrer seulement les services de la release precedente.
6. Verifier login, Work Folders, cron historique et `web_monitor`.
7. Conserver les preuves S3 creees : leur purge suit la retention, sauf objets
   de smoke deja supprimes.

Une restauration MySQL/S3 n'est autorisee qu'en cas de corruption demontree,
apres arret de toutes les ecritures et validation humaine de la fenetre. Elle
restaure un snapshot coherent base + objets, jamais un seul composant.

## Cloture C14

C14 est termine uniquement lorsque le commit autorise est deploye en staging,
les smokes reels ci-dessus sont verts, le rollback est prouve et l'heure de
depart du pilote est enregistree. Aucune etape de ce document ne cible la
production.
