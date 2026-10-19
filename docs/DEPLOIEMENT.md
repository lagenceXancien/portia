# Mettre le site à jour

La production sert de préversion : la branche que tu choisis s'affiche sur
https://avatawork.com. C'est assumé, il n'y a pas de site de test séparé.

## Mettre une branche en ligne

1. GitHub → onglet **Actions** → **Mettre le site à jour** (colonne de gauche)
2. Bouton **Run workflow**
3. Écrire le nom de la branche (ex. `feat/b1-2-restauration-generations`)
4. **Run workflow**

Compter 5 à 10 minutes. Le site affiche une page « Mise à jour en cours »
pendant une poignée de secondes, à la toute fin.

## Revenir à la normale

Même chose, en laissant `main`. C'est le seul retour en arrière nécessaire.

## Ce que le workflow refuse de faire

Si la branche ajoute une migration (une modification de la structure de la base
de données), le déploiement **s'arrête avant d'avoir rien touché**. Raison :
revenir à `main` remet les fichiers en place, mais ne défait pas une
modification de base. Le site se retrouverait avec une base en avance sur son
code.

Dans ce cas : soit la branche attend d'être fusionnée dans `main` normalement,
soit on relance en cochant *« Cette branche modifie la base de données, je
l'assume »* — et on sait alors que le retour arrière demandera une restauration
de sauvegarde à la main.

## Si ça tourne mal

Le site reste sur sa version précédente, ou affiche la page de maintenance.
Rien n'est déployé à moitié.

Une sauvegarde complète (base de données comprise) est prise **avant** chaque
déploiement, dans `/home/u667597667/avatawork-release-backups/`. Son chemin est
écrit dans les journaux du workflow.

## Installation (à faire une seule fois)

Le workflow a besoin d'une clé SSH pour se connecter au serveur. Elle se pose
dans les secrets GitHub sous le nom `HOSTINGER_SSH_KEY` :

```bash
gh secret set HOSTINGER_SSH_KEY -R l-agence-x/portia < ~/.ssh/avatawork_prod_deploy_20260716
```

La clé n'est jamais affichée, ni dans le terminal, ni dans les journaux.

Pour un autre serveur (VPS), voir `docs/MONTER-UN-SERVEUR.md` : installation,
réglages, et variables du dépôt qui changent la cible des workflows.

## Sous le capot

- `.github/workflows/deploy.yml` — construit l'application (PHP 8.3 + Node 24,
  comme le serveur) puis l'envoie par SSH
- `scripts/deploy-remote.sh` — s'exécute sur le serveur : sauvegarde, page de
  maintenance, synchronisation, migrations, vidage du cache de code, contrôle
  de santé
- `scripts/maintenance.php` — la page affichée pendant l'opération

Les cinq dernières versions déployées restent sur le serveur dans
`/home/u667597667/avatawork-releases/`, pour diagnostic.
