# Rôles personnalisés du back-office

Le back-office (`/admin` et `/admin/api`) passe du « tout ou rien » à des
rôles d'équipe : le Super administrateur assemble des rôles à partir d'une
liste fixe de droits, et chaque compte qui entre dans l'admin porte un rôle.
Les rôles d'espace côté utilisateur (lecteur, éditeur, gestionnaire) ne
changent pas. Spécification d'Yves du 22/10/2026, livrée en lots.

## Le modèle

Une requête vers le back-office passe trois portes, dans cet ordre, dans
`Presentation/Middlewares/AuthorizationMiddleware` :

1. connecté et actif, comme avant ;
2. un rôle admin : `role = ADMIN` **et** `admin_role_id` non nul. Sinon
   redirection vers `/app` pour une page, 401 pour `/admin/api` ;
3. le rôle contient le droit de cette URL. Sinon 403 avec le code
   `admin_permission_missing` et le droit manquant dans `permission`.

| Objet | Où |
| --- | --- |
| Catalogue des droits, enum sans méthode (le sniff de compatibilité de phpcs se trompe sur `$this` dans un enum) | `User/Domain/ValueObjects/AdminPermission` |
| Rôle : nom, description, liste de clés en JSON, `is_system` ; `allows()` | `User/Domain/Entities/AdminRoleEntity`, table `admin_role` |
| Compte : `admin_role_id`, `getAdminRole()`, `setAdminRole()`, `canAdmin()` | `User/Domain/Entities/UserEntity` |
| Table préfixe d'URL vers droit | `Presentation/Authorization/AdminRoutePermissions` |
| Dépôt | `User/Domain/Repositories/AdminRoleRepositoryInterface`, câblé par `User/Infrastructure/AdminRoleBootstrapper` |
| Migration, en paire | `migrations/mysql/Version46810`, `migrations/sqlite/Version46810` |

Règles :

- Un droit est une valeur de l'enum : `admin.<module>.view`,
  `admin.<module>.manage`, ou une action sensible. La liste vit dans le
  code ; l'admin assemble, il n'invente pas.
- `manage` vaut `view` pour le même module, à l'écriture (cocher gérer
  stocke aussi voir) et au contrôle. Une action sensible n'est jamais
  impliquée.
- Le Super administrateur est un rôle système (`is_system = 1`) : il a tout
  par construction, y compris les droits ajoutés plus tard ; sa liste n'est
  pas stockée ; rien ne peut le modifier (`SystemAdminRoleImmutableException`).
- `role = ADMIN` ⇔ `admin_role_id` non nul. `setAdminRole()` positionne le
  drapeau ; `setRole(ADMIN)` sans rôle lève `AdminRoleRequiredException` ;
  `setRole(USER)` retire le rôle.
- Les droits sont relus à chaque requête avec l'utilisateur : aucun cache de
  session. Un retrait s'applique tout de suite.

## Le catalogue

Dix-huit modules, chacun avec voir et gérer : dashboard, analytics,
feedback, catalog, assistants, agents, connectors, voices, models, plans,
orders, coupons, affiliates, users, workspaces, extensions, settings,
system. Sept actions sensibles, décochées sur tous les modèles :
`admin.roles.manage`, `admin.settings.secrets`, `admin.users.delete`,
`admin.payouts.approve`, `admin.system.update`, `admin.content.bypass`,
`admin.alerts.receive`.

Les libellés anglais sont dans `AdminPermission::LABELS` ; la traduction
française est dans `locale/fr-FR/LC_MESSAGES/messages.po` sous le contexte
`admin-permission`, à utiliser à l'écran avec `p__('admin-permission', …)`.

Rôles créés par la migration, avec des identifiants fixes
(`Version46810::IDS`) :

| Rôle | Identifiant | Contenu |
| --- | --- | --- |
| Super administrateur | `01999999-0000-7000-8000-00000000a001` | système, tout |
| Support | `…a002` | comptes et espaces en gestion, retours en gestion, le reste en lecture |
| Facturation | `…a003` | plans, commandes, abonnements, coupons, affiliés en gestion ; comptes en lecture |
| Catalogue IA | `…a004` | catégories, modèles, assistants, agents, connecteurs, voix, modèles IA en gestion |
| Lecture seule | `…a005` | tout en lecture |

La grille exacte est dans `Version46810::TEMPLATES` ; `AdminRoleEntityTest`
vérifie qu'elle suit la spécification.

## Le contrôle par URL

`AdminRoutePermissions::required($path, $method)` rend le droit demandé :

- un préfixe d'URL désigne un module ; GET, HEAD et OPTIONS demandent voir,
  les autres méthodes demandent gérer ;
- le préfixe le plus long l'emporte ; `/admin` et `/admin/dashboard` ne
  valent que pour le chemin exact ;
- certaines entrées nomment le droit elles-mêmes : les exports (POST qui ne
  font que lire), les actions sensibles (`DELETE /admin/api/users/*`,
  `PATCH|POST /admin/api/payouts/*`, `POST /admin/api/update`,
  `DELETE /admin/api/cache`, `/admin/roles`, `/admin/api/roles`) et les
  cartes de réglages à secrets (`SECRET_SETTINGS`, `/admin/api/options/smtp`,
  `…/openai`, `…/llms`, etc.) ;
- une URL absente de la table est refusée, sauf pour le rôle système. Un
  oubli ferme donc la page au lieu de l'ouvrir ; le test
  `AdminRoutePermissionsTest` parcourt tous les handlers de
  `RequestHandlers/Admin` et échoue si une route n'a pas d'entrée.

`Api/Options` enregistre plusieurs groupes en un appel :
`SaveOptionsRequestHandler` regarde chaque clé envoyée et demande
`admin.settings.secrets` dès qu'un groupe de `AdminPermission::SECRET_OPTION_GROUPS`
est présent.

## L'affichage (lot 2)

L'affichage suit le rôle, par confort : le serveur refuse de toute façon ce
que l'écran cacherait mal.

| Objet | Où |
| --- | --- |
| Accès du compte pour les vues : `can(clé)`, `canOpen(url)`, `canWrite(url)` | `Presentation/Authorization/AdminAccess`, posé par `ViewMiddleware` dans `admin_access`, avec `admin_path` |
| Fonctions Twig `admin_can('admin.users.manage')`, `admin_can_open(url)`, `admin_can_write(url = page courante)` | `Presentation/Authorization/AdminAccessExtension`, enregistrée par `ViewEngineProvider` |
| Page 403 dans la mise en page de l'admin, menu compris | `Presentation/Authorization/AdminForbiddenPage`, gabarit `templates/admin/forbidden.twig` |
| Bandeau « lecture seule » | `snippets/admin/read-only.twig` |

- **Menu.** `snippets/navigation.twig` remplit `hidden_urls` avec les entrées
  que le rôle ne peut pas ouvrir ; une section vide disparaît. Le menu mobile
  réutilise le même gabarit.
- **Boutons.** Dans `templates/admin/**`, chaque lien « nouveau », bouton
  d'envoi, entrée « supprimer » et interrupteur d'état est derrière
  `admin_can_write()`, qui demande le droit d'écriture de la page courante
  (le `POST` de son URL dans la table). Les formulaires n'envoient plus rien
  sans ce droit et affichent le bandeau de lecture seule. Les actions
  sensibles demandent leur droit propre : supprimer un compte
  (`admin.users.delete`), valider un paiement d'affiliation
  (`admin.payouts.approve`), installer une mise à jour
  (`admin.system.update`), créer un abonnement depuis un espace
  (`admin.orders.manage`), les interrupteurs de la page État
  (`admin.settings.manage`, car ils écrivent les réglages).
- **Tableau de bord.** Seules les cartes des modules visibles sont rendues,
  et le script ne demande que leurs données.
- **Réglages.** Les cartes que le rôle ne peut pas ouvrir sont retirées, les
  cartes à secrets comprises ; une section sans carte disparaît.
- **Page refusée.** Une page que le rôle n'ouvre pas répond 403 avec la page
  « Accès refusé » et le droit manquant, sans que la page demandée ne
  s'exécute. L'API garde son 403 JSON.

`AdminRoleDisplayTest` vérifie le critère de fin du lot 2 avec le vrai menu :
un compte Facturation ne voit que Dashboard, Analytics, Billing, Affiliates
et Accounts, et aucun bouton Enregistrer sur un utilisateur. Le même test
parcourt tous les gabarits de l'admin et échoue si un bouton d'écriture y
apparaît sans contrôle de rôle.

L'extension Twig ne reçoit aucun service : elle lit `admin_access` dans le
contexte de la page. Un service dans son constructeur casserait
`bin/console migrations` au déploiement.

## L'API des utilisateurs

`POST /admin/api/users` et `PATCH /admin/api/users/{id}` acceptent
`admin_role_id` (uuid, ou `null` pour aucun accès) et positionnent `role`
en conséquence. `role` reste accepté : `role = 0` retire l'accès ;
`role = 1` sans `admin_role_id` est refusé en 422 sur `admin_role_id` pour
un compte qui n'a pas encore de rôle, et laisse le rôle en place pour un
administrateur qui en a un (le formulaire actuel renvoie tout le modèle).
La réponse garde `role` et ajoute `admin_role` (`id`, `name`).

Le premier compte d'une plateforme (`DefaultAdminProvisioner`, installeur)
reçoit le rôle système par son identifiant fixe
(`CreateUserCommand::grantSystemAdminRole()`).

## Migration et installation

`Version46810` crée `admin_role`, ajoute `user.admin_role_id` (clé
étrangère `ON DELETE RESTRICT`, noms d'index et de contrainte tels que
Doctrine les génère pour que la dérive de schéma reste nulle), insère les
cinq rôles et met tous les comptes `role = 1` sur Super administrateur.
Schéma et lignes sont gardés séparément : l'installation neuve sur SQLite
construit les tables depuis les entités puis rejoue cette migration pour les
lignes seulement (`Installation/SchemeApi`, liste `executeOnFresh`). Les
insertions sont `INSERT IGNORE` / `INSERT OR IGNORE` : rejouer ne duplique
rien.

## Lots

| Lot | Contenu | État |
| --- | --- | --- |
| 1. Socle | enum, entité, migration, `canAdmin()`, table des routes dans le middleware, provisioner, API utilisateurs | livré |
| 2. Affichage | `hidden_urls` rempli depuis la table, fonction Twig `admin_can`, boutons d'écriture masqués, page 403, cartes du tableau de bord | livré |
| 3. Écran Rôles | pages et API `/admin/roles`, champ « Accès au back-office » sur la fiche utilisateur, six garde-fous, journal | à faire |
| 4. Hors `/admin` | remplacement des tests `Role::ADMIN` de l'application par `canAdmin()`, alertes | à faire |
| 5. Journal (option) | page `/admin/audit` | à décider |

Entre les lots 1 et 3, le formulaire utilisateur garde ses boutons radio
Utilisateur / Admin : promouvoir un membre en admin depuis l'écran échoue
avec le message « Un rôle admin est nécessaire pour ouvrir le back-office »
jusqu'à ce que le lot 3 remplace le champ. Les administrateurs existants ne
sont pas concernés.

## Pièges

- Rien dans l'enum : les méthodes vont dans les appelants ou dans des
  classes instanciées (PHPMD compte les appels statiques).
- Toute nouvelle route de l'admin doit entrer dans `AdminRoutePermissions`,
  sinon le test de couverture échoue et la page est fermée.
- Un nouveau droit ajoute une valeur à l'enum et une migration qui l'ajoute
  aux rôles qui doivent l'avoir ; sinon seul le Super administrateur le voit.
- Les textes sont en anglais dans le code et traduits à la main dans le
  `.po` ; ne jamais lancer `app:locale:extract`.
