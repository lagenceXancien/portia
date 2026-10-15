# Exécution sur hébergement mutualisé

## Configuration

Appliquer la migration 46400 avant d’activer le profil `ops/shared-hosting.env.example`.
Le mode Veille `queued` enregistre les demandes en base et les exécute depuis `cron.php`.
SharePoint utilise son moteur `standard`, sa file en base et sa réservation transactionnelle des imports.
Temporal et RoadRunner ne sont pas nécessaires à ce profil.

Dans le panneau d’hébergement, utiliser une tâche PHP CLI (pas un appel HTTP) pour chaque environnement :

```sh
cd /home/u667597667/domains/preview.avatawork.com && php cron.php
```

Après validation de la préversion, la commande de production utilise le répertoire
`/home/u667597667/domains/avatawork.com`.
Vérifier le chemin du PHP CLI dans le panneau. Viser un passage par minute si l’offre le permet.
La fréquence réelle et les limites de processus de l’offre restent à confirmer dans le panneau.
Le contrôle SSH a confirmé `max_execution_time=0` pour PHP CLI ; la commande `crontab` n’est pas disponible.
Cela ne prouve pas l’absence de limites imposées par l’hébergeur.

## Garanties et limites

- Le verrou existant de `cron.php` empêche deux passages simultanés sur le même hôte.
- SharePoint démarre au plus deux imports par passage, au plus un par espace. Après 30 secondes, il ne démarre plus d’import supplémentaire. Un import déjà lancé peut dépasser cette durée.
- La découverte SharePoint conserve son curseur et avance par lots de 20 éléments. Les imports interrompus sont récupérés après 25 minutes, avec tentatives bornées par le service existant.
- La Veille avance d’une étape par exécution et par passage, pour cinq exécutions au plus. Le budget de 30 secondes est vérifié entre les exécutions ; une étape en cours peut dépasser cette durée.
- Les étapes sauvegardées sont restaurées sans refaire leurs appels externes. Un appel interrompu avant la sauvegarde peut être répété : ce mode ne promet pas un appel fournisseur exactement une fois.
- Le compteur de tentatives est enregistré avant chaque étape. Après trois interruptions sans résultat sauvegardé, l’exécution devient explicitement échouée. La réservation de crédits existante reste conservée pendant la reprise ; en cas d’échec ambigu elle est soldée prudemment.
- Un verrou par exécution protège les étapes. Une exécution terminée ou annulée n’est pas rejouée. Un stockage illisible produit une erreur explicite.
- Les nouveaux départs planifiés attendent la fin du lot déjà en attente. Les lancements manuels restent enregistrés en base.
- Dix étapes nécessitent au moins dix passages du planificateur. Les grosses étapes de collecte et d’analyse peuvent encore être longues ; mesurer leur durée en préversion avant activation en production.

Conserver `var/` (notamment les verrous) et le stockage des preuves entre les déploiements.
Avant de passer de Temporal au mode standard/queued sur un environnement, vérifier qu’aucun workflow Temporal n’est encore actif, puis arrêter ses workers pour éviter deux moteurs sur la même file.

## Validation locale

Migration MySQL 46400 appliquée. Le conteneur d’injection résout le lanceur en file, son processeur et le listener cron ; les requêtes sur la base fonctionnent.
Tests : étapes successives, restauration après sauvegarde, trois interruptions, annulation, verrou concurrent, pipeline complet en dix passages avec une seule collecte, plafonnement des imports.
Les appels fournisseurs des tests sont simulés ; cette validation n’est pas une recette de l’hébergement réel.

Résultats : 194 tests Veille (756 assertions), 51 tests de fiabilité SharePoint (178 assertions), un test du verrou cron (6 assertions). `git diff --check` sans erreur.

Le profil local est activé. Aucun workflow Temporal actif n’a été trouvé ; le worker SharePoint local a été arrêté. Le serveur de développement Temporal peut rester disponible mais ne traite pas la file de ce profil.
Aucun déploiement de ce changement sur la préversion ou la production n’a été effectué dans cette étape.
