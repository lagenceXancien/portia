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
| Migration, en paire | `migrations/mysql/Version47100`, `migrations/sqlite/Version47100` |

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
system. Huit actions sensibles, décochées sur tous les modèles :
`admin.roles.manage`, `admin.settings.secrets`, `admin.users.delete`,
`admin.payouts.approve`, `admin.system.update`, `admin.content.bypass`,
`admin.alerts.receive` et, depuis le lot 5, `admin.audit.view`.

Les libellés anglais sont dans `AdminPermission::LABELS` ; la traduction
française est dans `locale/fr-FR/LC_MESSAGES/messages.po` sous le contexte
`admin-permission`, à utiliser à l'écran avec `p__('admin-permission', …)`.

Rôles créés par la migration, avec des identifiants fixes
(`Version47100::IDS`) :

| Rôle | Identifiant | Contenu |
| --- | --- | --- |
| Super administrateur | `01999999-0000-7000-8000-00000000a001` | système, tout |
| Support | `…a002` | comptes et espaces en gestion, retours en gestion, le reste en lecture |
| Facturation | `…a003` | plans, commandes, abonnements, coupons, affiliés en gestion ; comptes en lecture |
| Catalogue IA | `…a004` | catégories, modèles, assistants, agents, connecteurs, voix, modèles IA en gestion |
| Lecture seule | `…a005` | tout en lecture |

La grille exacte est dans `Version47100::TEMPLATES` ; `AdminRoleEntityTest`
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
en conséquence. Quand `admin_role_id` est présent, `role` est ignoré.
Donner, changer ou retirer un rôle demande `admin.roles.manage`, à la
création comme à la modification (403 `roles_manage_required`). `role` reste accepté : `role = 0` retire l'accès ;
`role = 1` sans `admin_role_id` est refusé en 422 sur `admin_role_id` pour
un compte qui n'a pas encore de rôle, et laisse le rôle en place pour un
administrateur qui en a un (le formulaire actuel renvoie tout le modèle).
La réponse garde `role` et ajoute `admin_role` (`id`, `name`).

Le premier compte d'une plateforme (`DefaultAdminProvisioner`, installeur)
reçoit le rôle système par son identifiant fixe
(`CreateUserCommand::grantSystemAdminRole()`).

## L'écran Rôles (lot 3)

| Objet | Où |
| --- | --- |
| Pages : liste des rôles, fiche d'un rôle, `/admin/roles/new` pour en créer un | `RequestHandlers/Admin/RolesView`, `RoleView`, gabarits `templates/admin/roles.twig` et `role.twig`, script `resources/assets/js/admin/roles.js` |
| API : `GET` et `POST /admin/api/roles`, `GET`, `PATCH` et `DELETE /admin/api/roles/{id}`, `POST /admin/api/roles/{id}/duplicate` | `RequestHandlers/Admin/Api/Roles/*`, réponse `Resources/Admin/Api/AdminRoleResource` |
| Créer, modifier, supprimer, dupliquer | `User/Application/Services/AdminRoles` |
| Garde-fous sur les comptes | `User/Application/Services/AdminRoleGuard`, appelé par `Api/Users/BackOfficeAccessCheck` ; lecture du corps de la requête dans `Api/Users/BackOfficeAccessPayload` |
| Journal | `User/Application/Services/AdminRoleAudit` |
| Refus traduits en réponses HTTP | `Presentation/Authorization/AdminRoleRefusal` |
| Grille de la fiche : sections du menu et phrase de chaque action sensible | `AdminPermission::SECTIONS` et `AdminPermission::HELP`, mis en forme par `Presentation/Authorization/AdminRoleCatalogue` |

Toutes ces routes demandent `admin.roles.manage`. L'entrée « Rôles » est
dans la section Comptes du menu.

- **Fiche d'un rôle.** Un tableau par section du menu, avec Voir et Gérer ;
  cocher Gérer coche et verrouille Voir. Les actions sensibles suivent, une
  phrase sous chacune. En bas, les comptes qui portent le rôle (les cent
  premiers, par prénom). Le rôle système s'affiche en lecture seule.
- **Confirmation.** Enregistrer un rôle attribué qui perd des droits
  demande confirmation : « N comptes perdront l'accès à … ».
- **Duplication.** La copie s'appelle « Nom (copie) », numérotée si le nom
  est pris. Dupliquer le rôle système donne un rôle ordinaire avec tous les
  droits actuels.
- **Fiche utilisateur.** Le bouton radio Utilisateur / Admin devient la
  liste « Accès au back-office » : Aucun, ou un rôle. Sans
  `admin.roles.manage`, elle affiche le nom du rôle sans permettre de le
  changer, et le formulaire n'envoie pas le champ.

Les garde-fous, tous vérifiés côté serveur :

| Règle | Réponse |
| --- | --- |
| Le rôle système ne se modifie ni ne se supprime | 409 `system_role` |
| Il reste toujours un super administrateur actif : le dernier ne perd pas le rôle, n'est pas désactivé, n'est pas supprimé | 409 `last_super_admin` |
| Personne ne change son propre rôle | 403 `own_role` |
| Un rôle attribué ne se supprime pas ; le nombre de comptes est dans `accounts` | 409 `role_in_use` |
| Une clé hors du catalogue est refusée ; la clé est dans `permission` | 422 `unknown_permission` |
| Chaque création, modification, suppression, duplication et attribution est journalisée | voir ci-dessous |
| Attribuer un rôle demande `admin.roles.manage` | 403 `roles_manage_required` |
| Deux rôles ne portent pas le même nom | 409 `name_taken` |
| Un `admin_role_id` inconnu | 422 sur `admin_role_id` |

Le corps JSON d'un refus porte le code dans `code` et ses précisions à
côté, au premier niveau. Le journal passe par `SecurityAuditTrail::recordBestEffort`, donc une
écriture ratée ne bloque pas la modification :

- `admin.role_changed`, sujet `admin_role` : `action` (`create`, `update`,
  `delete`, `duplicate`), `role_label`, puis `added` et `removed`, les clés
  sans le préfixe `admin.`. Une liste de plus de 240 caractères continue
  dans `added.2`, `added.3`, etc., car une valeur du journal est limitée à
  256 caractères.
- `admin.role_assigned`, sujet `account` : `previous_role` et `new_role`,
  les identifiants des rôles, écrit seulement si le rôle a changé.

Le scénario `tests/e2e/admin-roles.spec.ts`, dans la suite
`test:e2e:release-authenticated`, joue le critère de fin : un super
administrateur crée un rôle Facturation, l'attribue à un nouveau compte ;
ce compte se connecte et ne voit que ses sections, et une page hors du
rôle lui répond 403.

## Hors de l'admin (lot 4)

Dans l'application, les passe-droits des administrateurs ne regardent plus
le seul drapeau `role = ADMIN` : chacun demande un droit, par
`UserEntity::canAdmin()`. Un Super administrateur garde tout ; un rôle
personnalisé n'ouvre que ce qu'il contient.

| Passe-droit | Droit demandé | Où |
| --- | --- | --- |
| Ouvrir les contenus et les espaces des autres : bibliothèque, documents, dossiers, assistants, voix, préréglages, sources, progression, présentations client, projets Visual Studio, entrée dans un espace, consommation par membre | `admin.content.bypass` | `AccessDecisionService` (alimente toujours `AdminOverrideAuditService`), `AccessQueryScope`, `LibraryItemReadPolicy`, `VoiceUsagePolicy`, les `AccessControls`, `UserMiddleware`, `FindsWorkFolder`, `EditorApi`, `EditorView`, `ClientPresentationsApi`, `VisualStudioProjectsApi`, `ResolvesAccessResource`, `ConsumptionResource` |
| Relire les documents en revue de confidentialité des missions | `admin.content.bypass` | `MissionPrivacyReviews::pending()` et `decide()` |
| Agents, routines, missions, profils d'exécution, ressources, essais, coffres, administration Claude, configurations publiées pour toute la plateforme | `admin.agents.view` pour lire, `admin.agents.manage` pour changer | services de `AgentWork/Application`, `MissionsRequestHandler` (`can_publish_platform`) |
| Voir tous les Agents d'un espace, quelle que soit leur audience | `admin.agents.manage` | `AgentAudience::allows()` |
| Publier un assistant à la communauté | `admin.assistants.manage` | `CreateAssistantRequestHandler`, `UpdateAssistantRequestHandler`, option « Public » de `templates/app/assistant.twig` |
| Modèles Canva système et essai à blanc de Visual Studio | `admin.catalog.manage` | `UpdateVisualStudioTemplateRequestHandler`, `VisualStudioQaApi`, `is_admin` de `templates/app/visual-studio.twig` |
| Révocation Microsoft d'urgence sur toute la plateforme | `admin.settings.secrets` | `EmergencyMicrosoftRevocationRequestHandler` |
| Gel juridique d'un compte | `admin.users.manage` | `PrivacyLegalHoldService` |
| Recevoir les alertes fournisseurs et d'exploitation | `admin.alerts.receive` | `ProviderAlerts`, `AlertOperatorsCommand` |

Restent sur `isAdmin()`, qui veut dire « a accès au back-office », comme le
prévoit la spécification : les redirections après connexion, `is_admin` de
la réponse d'authentification, l'accès quand les comptes utilisateurs sont
fermés, la suppression de son propre compte, la clé d'API admin,
`DemoEnvironmentMiddleware`, la liste des administrateurs du journal
d'accès et les liens vers `/admin` dans les en-têtes.

Un compte sans `admin.content.bypass` reçoit la même réponse qu'un membre
ordinaire : 404 sur la ressource d'un autre espace, pour ne pas révéler
qu'elle existe. `ContentBypassTest` vérifie le critère du lot : un compte
Support est refusé, un Super administrateur et un rôle portant le droit
ouvrent la bibliothèque d'un autre utilisateur.

## Le journal du back-office (lot 5)

La page `/admin/audit`, entrée « Journal du back-office » de la section
Comptes, lit les événements `admin.*` du journal de sécurité scellé, du
plus récent au plus ancien. Elle et son API `GET /admin/api/audit`
demandent `admin.audit.view`, une action sensible que seul le Super
administrateur porte d'office. Aucune migration : le rôle système a tout
par construction, et les modèles gardent leurs actions sensibles
décochées.

| Objet | Où |
| --- | --- |
| Lecture du journal, noms derrière les pseudonymes | `User/Application/Services/AdminJournal` |
| Détails de chaque événement, rôles nommés | `User/Application/Services/AdminJournalDetails` |
| API, filtre `event` et page suivante `before` | `RequestHandlers/Admin/Api/AuditLogRequestHandler` |
| Page | `RequestHandlers/Admin/AuditView`, gabarit `templates/admin/audit.twig`, script `resources/assets/js/admin/audit.js` |

Trois événements y apparaissent : `admin.role_changed`,
`admin.role_assigned` et `admin.account_change`. Le journal ne garde que
des pseudonymes. `AdminJournal` les recalcule pour tous les rôles et tous
les comptes du back-office, puis parcourt les autres comptes jusqu'à les
avoir tous trouvés, dans une limite de 5 000 comptes par page. Un rôle
supprimé garde le nom que l'événement a écrit avec lui ; un compte
introuvable s'affiche « Compte inconnu ».

Sans trousseau `AUDIT_LOG_HMAC_KEYS`, rien n'est écrit ni nommé : la page
reste vide sans erreur.

## Migration et installation

`Version47100` crée `admin_role`, ajoute `user.admin_role_id` (clé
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
| 3. Écran Rôles | pages et API `/admin/roles`, champ « Accès au back-office » sur la fiche utilisateur, six garde-fous, journal | livré |
| 4. Hors `/admin` | remplacement des tests `Role::ADMIN` de l'application par `canAdmin()`, alertes | livré |
| 5. Journal | page `/admin/audit`, droit `admin.audit.view` | livré |

Depuis le lot 3, la fiche utilisateur choisit le rôle dans une liste ; les
boutons radio Utilisateur / Admin des lots 1 et 2 ont disparu.

## Pièges

- Rien dans l'enum : les méthodes vont dans les appelants ou dans des
  classes instanciées (PHPMD compte les appels statiques).
- Toute nouvelle route de l'admin doit entrer dans `AdminRoutePermissions`,
  sinon le test de couverture échoue et la page est fermée.
- Un nouveau passe-droit dans l'application demande un droit par
  `canAdmin()`, jamais `getRole() === Role::ADMIN` ni `isAdmin()`, qui ne
  disent que l'accès au back-office.
- Un nouveau droit ajoute une valeur à l'enum et une migration qui l'ajoute
  aux rôles qui doivent l'avoir ; sinon seul le Super administrateur le voit.
- Un `QueryBuilder` qui compare `u.adminRole` à un rôle doit lier
  l'identifiant en binaire (`getBytes()`, `Types::BINARY`) : l'entité seule
  est liée en texte et ne trouve rien sur MySQL.
  `AdminRoleRepositoryTest` le vérifie sur MySQL.
- Les textes sont en anglais dans le code et traduits à la main dans le
  `.po` ; ne jamais lancer `app:locale:extract`.
