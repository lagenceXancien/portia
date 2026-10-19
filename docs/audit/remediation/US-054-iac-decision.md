# US-054 — Décision : outil d'infrastructure as code

Décision attendue de l'acquéreur, avec l'exploitation. Préparé le
2026-10-05 (C2-53). Elle débloque US-055, la description de la production
cible, et conditionne la mise en œuvre d'US-092, la haute disponibilité.

Cette note ne contient aucun tarif : le coût d'exploitation dépend du
dimensionnement, qui n'est pas arrêté. Les coûts indiqués sont des charges
de travail et des compétences à tenir.

## La question

Comment décrire et reproduire la production : le serveur ou les serveurs,
la base, le bucket, le réseau, les secrets, le reverse proxy. Aujourd'hui
seule l'application est décrite, par `docker-compose.yml` et l'image
Docker (DEPLOYMENT.md) : la machine qui les porte est installée à la main.

## Hypothèses de travail (propositions, aucune n'est décidée)

| Décision | Effet sur le choix |
| --- | --- |
| Hébergeur Scaleway, Paris, multi-AZ (US-070) : proposition — décision attendue (approbateur à désigner) ; la « décision du 04/10/2026 » n'a pas de trace | un seul fournisseur à décrire ; Scaleway publie un fournisseur Terraform/OpenTofu maintenu |
| Stockage objet dans un bucket, sauvegarde vers un second bucket avec des identifiants séparés (US-073) : proposition — décision attendue (approbateur à désigner) ; stockage objet reporté après l'ouverture du 28/10 dans la version fusionnée | deux buckets, deux jeux de clés, des politiques d'accès : c'est le premier objet à décrire par du code |
| RTO et RPO de 24 h (US-086) : proposition — décision attendue (approbateur à désigner) ; la note US-086 ne fixe aucune valeur | la reconstruction peut rester manuelle, mais elle doit être rejouable sans connaissance orale |
| Haute disponibilité : palier à choisir (US-092) | le palier 2 ajoute base managée et répartiteur, qui se décrivent mal à la main |

## Les options

| Option | Ce qu'elle décrit | Coût | Réversibilité | Limite |
| --- | --- | --- | --- | --- |
| A. `docker-compose` seul, machine installée à la main | l'application uniquement | nul : c'est l'état livré | totale | la machine, la base managée, les buckets et le réseau ne sont ni décrits ni rejouables ; une reconstruction dépend d'une procédure écrite et de celui qui la connaît |
| B. OpenTofu (ou Terraform) pour l'infrastructure, `docker-compose` pour l'application | serveur, base managée, buckets, clés, réseau, DNS, répartiteur | apprentissage d'un outil déclaratif, un état à conserver en lieu sûr, quelques jours de rédaction | bonne : la description est lisible, l'infrastructure créée survit à l'abandon de l'outil | le fournisseur Scaleway doit couvrir chaque ressource utilisée ; l'état contient des identifiants |
| C. Ansible pour la machine, `docker-compose` pour l'application | installation et configuration du serveur : Docker, utilisateur, pare-feu, cron de sauvegarde | moyen : procédural, proche des commandes déjà écrites dans DEPLOYMENT.md | bonne | ne crée pas les ressources managées (base, buckets, DNS) ; redondant avec l'image Docker qui porte déjà la configuration applicative |
| D. Scripts shell versionnés | ce que l'on y met | faible au départ, croissant avec chaque cas particulier | moyenne : lisible mais sans état ni idempotence garantis | pas de vue de l'écart entre le décrit et l'existant ; c'est l'approche des scripts de sauvegarde, suffisante pour eux, insuffisante pour une infrastructure |

## Recommandation

Option B : OpenTofu pour les ressources Scaleway, `docker-compose` inchangé
pour l'application, et les scripts existants pour la sauvegarde.

- Périmètre de départ : les deux buckets et leurs clés (US-073), le DNS, le
  serveur et son groupe de sécurité, le reverse proxy TLS. La base managée
  et le répartiteur s'ajoutent si le palier 2 d'US-092 est retenu.
- OpenTofu plutôt que Terraform pour la licence : OpenTofu est sous licence
  MPL-2.0, Terraform sous BUSL depuis 2023. Les fichiers sont compatibles.
- L'état OpenTofu contient des identifiants : il se range dans un stockage
  chiffré à accès restreint, jamais dans le dépôt.
- Ce qui ne change pas : l'image Docker reste l'unité de déploiement, la
  procédure de DEPLOYMENT.md reste valable, l'option A reste possible pour
  un environnement de recette.

Si l'acquéreur ne souhaite pas tenir une compétence OpenTofu, l'option A
reste acceptable pour le palier 1 à condition d'écrire la procédure
d'installation de la machine dans INSTALLATION.md et de la rejouer lors du
test de reprise (US-088).

## Ce que la décision déclenche

| Étape | Responsable |
| --- | --- |
| Choisir l'option | acquéreur |
| Décrire la production cible avec l'outil retenu (US-055) | exploitation, avec le développement |
| Mettre à jour TARGET_ARCHITECTURE.md et le point 17 de la CHECKLIST | développement |
| Rejouer une reconstruction complète depuis la description (US-088) | exploitation |
