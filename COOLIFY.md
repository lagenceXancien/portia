# Déploiement de Avatawork sur Coolify

Ce guide explique comment déployer facilement le projet **Avatawork** sur **Coolify** (ou tout autre serveur Docker).

---

## 🚀 Méthode 1 : Déploiement via Dockerfile (Recommandé)

### 1. Ajouter l'application dans Coolify
1. Dans votre instance Coolify, créez un nouveau projet (ou sélectionnez-en un existant).
2. Choisissez **+ New Service / Resource** > **Public / Private Repository** (GitHub, GitLab, etc.).
3. Connectez votre dépôt Git `Avatawork`.
4. Sélectionnez le type de build : **Dockerfile**.

### 2. Configurer la base de données dans Coolify
1. Dans Coolify, ajoutez une ressource **Database** > **MySQL** (version 8.0).
2. Notez le nom du service MySQL, l'utilisateur, le mot de passe et le nom de la base de données.

### 3. Variables d'environnement requises dans Coolify

Dans l'onglet **Environment Variables** de votre application Coolify, ajoutez :

```env
# Environnement
ENVIRONMENT=prod
DEBUG=false
CACHE=true

# Base de données (remplacer par les valeurs de votre MySQL Coolify)
DB_DRIVER=mysql
DB_HOST=mysql-hostname-in-coolify
DB_PORT=3306
DB_NAME=avatawork
DB_USER=avatawork
DB_PASSWORD=votre_mot_de_passe_db

# Sécurité & Clés (Générer une clé aléatoire de 32+ caractères)
JWT_TOKEN=votre_token_jwt_secret_aleatoire_32_chars

# Exécution automatique des migrations au démarrage
RUN_MIGRATIONS=true
```

### 4. Volumes persistants (Très important pour conserver les données et fichiers téléversés)

Dans Coolify, sous **Storages / Volumes**, ajoutez 2 volumes persistants :

| Nom du volume / Host Path | Chemin dans le conteneur | Description |
|---|---|---|
| `avatawork_var` | `/var/www/html/var` | Stocke les logs, le cache et les fichiers privés |
| `avatawork_uploads` | `/var/www/html/public/uploads` | Stocke les médias et fichiers téléversés par les utilisateurs |

### 5. Port et Santé (Healthcheck)
- **Port exposé :** `80`
- **Healthcheck Path :** `/`

---

## 🛠️ Ce qui est inclus automatiquement dans le conteneur Docker

1. **Build Frontend (Vite) :** Compilé automatiquement lors du build Docker (`npm run build`).
2. **PHP 8.2-FPM & Nginx :** Serveur web optimisé pour la production avec réécriture des URLs (`public/index.php`).
3. **Gestionnaire de Cron automatique :** Le cron `cron.php` s'exécute automatiquement toutes les 60 secondes via Supervisor à l'intérieur du conteneur.
4. **Migrations DB automatiques :** Si `RUN_MIGRATIONS=true`, les migrations s'exécutent automatiquement au démarrage du conteneur.

---

## 🐳 Méthode 2 : Déploiement via Docker Compose

Si vous préférez déployer l'application et la base de données MySQL ensemble dans la même pile :

1. Dans Coolify, choisissez **Docker Compose App**.
2. Indiquez le chemin du fichier `docker-compose.yml`.
3. Renseignez les variables d'environnement dans l'interface Coolify.
