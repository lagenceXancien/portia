# Gate 3 — Connexions SharePoint, navigation et bindings WorkFolder

Statut d’entrée : Gate 2 validée  
Statut de sortie attendu : GO vers Gate 4  
Priorité : P0  
Portée : site, bibliothèque, dossier, fichier, ouverture et binding ; aucun import RAG ni écriture

## Objectif

Permettre à un manager de workspace de connecter un site SharePoint autorisé, choisir une bibliothèque et une racine optionnelle, puis permettre aux utilisateurs autorisés de parcourir les dossiers et fichiers, de lier un WorkFolder et d’ouvrir un élément dans SharePoint.

Le parcours interactif utilise le mode délégué. Le mode service est réservé aux opérations explicitement identifiées et reste en lecture seule.

## Règles de sécurité

- Ne jamais rechercher tous les sites d’un tenant en app-only.
- Une sélection de site est validée contre `tid`, le grant Selected et le workspace courant.
- Tous les IDs Microsoft sont traités comme opaques ; les chemins et noms sont uniquement d’affichage.
- Un binding ne peut cibler qu’une connexion de site appartenant au même workspace et tenant.
- Un `webUrl` n’accorde aucun droit et ne remplace jamais une vérification Graph.
- Les noms de fichiers ne sont pas inclus dans les logs techniques par défaut.

## Epic G3-A — Modèle SharePoint

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G3-A01 | P0 | L | Créer `SharePointSiteConnectionEntity` avec workspace, tenant connection, site ID, web URL canonique, hostname, état et versions | Gate 2 | Unique par workspace/site et relations non nulles |
| G3-A02 | P0 | M | Ajouter rôles observés Delegated/Service, dates de vérification, erreurs bornées et états de santé | G3-A01 | Dérive de rôle détectable sans token |
| G3-A03 | P0 | M | Créer `SharePointDriveSelectionEntity` ou champs équivalents pour drive et bibliothèque choisis | G3-A01 | Drive appartient au site connecté lors de l’activation |
| G3-A04 | P0 | L | Créer `SharePointBindingEntity` avec workspace, WorkFolder, site, drive, folder item ID et chemin d’affichage | G3-A03 | Un seul binding actif par WorkFolder selon la règle produit ; contraintes cross-workspace |
| G3-A05 | P0 | M | Ajouter eTag/cTag optionnels, dernier accès réussi, état `ACTIVE/STALE/REVOKED/DELETED` | G3-A04 | Dossier déplacé ou supprimé ne provoque pas de rebinding implicite |
| G3-A06 | P0 | M | Repositories workspace-scoped et loaders avec jointures de sécurité | G3-A01/A04 | Lecture par ID externe à un workspace retourne `404` |
| G3-A07 | P0 | M | Ajouter audit et inventaire de vie privée pour sites, drives et bindings | G3-A01/A04 | Déconnexion et effacement ne laissent aucun binding actif orphelin |

## Epic G3-B — Résolution et configuration du site

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G3-B01 | P0 | M | Définir `SharePointSiteResolverInterface` avec contexte workspace/tenant/mode obligatoire | G3-A01 | Impossible de résoudre un site sans connexion active |
| G3-B02 | P0 | M | Résoudre un site depuis une URL SharePoint validée ou un site ID explicite | G3-B01 | Host allowlist Microsoft, normalisation et refus des URLs externes |
| G3-B03 | P0 | M | Ajouter un parcours de sélection déléguée limité aux sites visibles par l’utilisateur et admissibles par Selected | G3-B01 | Un site visible par l’utilisateur mais non accordé à l’application est refusé |
| G3-B04 | P0 | M | Vérifier simultanément les grants Delegated `write` et Service `read` lors de l’activation | G3-B02/B03 | L’état distingue grant absent, rôle insuffisant et consentement absent |
| G3-B05 | P0 | M | Créer `ConnectSharePointSiteCommand` transactionnelle et idempotente | G3-B04 | Rejouer la même requête ne crée pas de doublon |
| G3-B06 | P0 | M | Créer test/revalidate/suspend/disconnect pour la connexion de site | G3-B05 | Déconnexion désactive les bindings sans supprimer de contenu SharePoint |
| G3-B07 | P0 | S | Interdire l’activation d’un site dont le tenant ne correspond pas à la connexion workspace | G3-B02 | Confusion tenant/site testée négativement |

## Epic G3-C — Bibliothèques et racine

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G3-C01 | P0 | M | Lister les drives/bibliothèques du site via délégation avec pagination | G3-B05 | Aucune bibliothèque d’un autre site ou tenant dans la réponse |
| G3-C02 | P0 | M | Normaliser le DTO bibliothèque : ID opaque, nom d’affichage, web URL, type et état | G3-C01 | Aucun champ Graph brut inutile exposé |
| G3-C03 | P0 | M | Créer `SelectSharePointDriveCommand` validant appartenance au site | G3-C01 | Un drive d’un autre site est rejeté avant persistance |
| G3-C04 | P0 | M | Permettre la sélection optionnelle d’un dossier racine par item ID | G3-C03 | L’item est un dossier appartenant au drive sélectionné |
| G3-C05 | P0 | M | Appliquer la racine à toutes les opérations de navigation et binding | G3-C04 | Impossible de sortir de la racine par chemin, ID ou nextLink |
| G3-C06 | P0 | M | Gérer drive ou racine supprimés, déplacés ou révoqués | G3-C04 | Connexion passe `STALE` ou `REVOKED`, sans choisir une nouvelle cible automatiquement |

## Epic G3-D — Navigation déléguée « comme moi »

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G3-D01 | P0 | M | Définir `SharePointBrowserInterface` pour lister les enfants par parent item ID | G3-C | Contexte workspace, identité et connexion obligatoire |
| G3-D02 | P0 | L | Implémenter navigation déléguée paginée avec sélection des seuls champs nécessaires | G3-D01 | ACL utilisateur SharePoint respectées |
| G3-D03 | P0 | M | Créer DTO fichier/dossier : IDs, nom d’affichage, type, taille, eTag, modified, webUrl et parent | G3-D02 | Pas de download URL temporaire ou token dans le DTO |
| G3-D04 | P0 | M | Trier et paginer sans charger toute une grande bibliothèque en mémoire | G3-D02 | Continuation opaque et bornée ; pas de page Graph brute vers le client |
| G3-D05 | P0 | M | Ajouter navigation par breadcrumbs reconstruits à partir d’IDs validés | G3-D03 | Aucun chemin utilisateur ne devient une URL Graph arbitraire |
| G3-D06 | P0 | M | Gérer `403`, `404`, `410`, throttling, circuit ouvert et reconnexion requise | G3-D02 | Messages utilisateur bornés et diagnostic corrélé |
| G3-D07 | P0 | M | Ajouter limite de métadonnées et redaction d’observabilité | G3-D02 | Logs sans noms de fichiers, chemins ou webUrls complets |

## Epic G3-E — Navigation service en lecture seule

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G3-E01 | P0 | M | Implémenter `SharePointServiceReader` avec application Service uniquement | G3-C/Gate 2 | Le client ID Delegated n’est jamais utilisé pour le traitement de fond |
| G3-E02 | P0 | M | Limiter les opérations à une allowlist de lectures nécessaires | G3-E01 | Toute méthode d’écriture est absente ou rejette localement |
| G3-E03 | P0 | M | Vérifier site/drive/racine et coupe-circuit avant chaque lot de travail | G3-E01 | Révocation pendant pagination arrête la page suivante |
| G3-E04 | P0 | M | Séparer caches et circuit breakers du mode délégué | G3-E01 | Défaillance Service n’empêche pas la navigation utilisateur, et inversement |

## Epic G3-F — Binding WorkFolder

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G3-F01 | P0 | M | Créer `CreateSharePointBindingCommand` avec WorkFolder, site, drive et folder item ID | G3-A04/C/D | Double contrôle `WORK_FOLDER_EDIT` et membership workspace |
| G3-F02 | P0 | M | Vérifier l’existence et le type dossier au moment du binding | G3-F01 | Un fichier ne peut pas être lié comme racine |
| G3-F03 | P0 | M | Créer `DeleteSharePointBindingCommand` sans supprimer la ressource SharePoint | G3-F01 | Seule la liaison Avatawork est supprimée/désactivée |
| G3-F04 | P0 | M | Revalider un binding manuellement et périodiquement | G3-F01/E | États active/stale/revoked/deleted correctement distingués |
| G3-F05 | P0 | M | Appliquer le binding comme contexte, pas comme adapter Flysystem | G3-F01 | Le stockage interne Avatawork reste inchangé |
| G3-F06 | P0 | M | Synchroniser les grants Avatawork nécessaires sans dériver les ACL SharePoint | G3-F01 | Un binding ne crée pas de permission SharePoint ou Avatawork implicite |

## Epic G3-G — Ouverture dans SharePoint

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G3-G01 | P0 | M | Créer route `open` vérifiant WorkFolder, binding, item, tenant et ACL avant de retourner/redirect vers `webUrl` | G3-F/D | L’ID d’un autre workspace retourne `404` |
| G3-G02 | P0 | M | Valider schéma et hostname du `webUrl` retourné par Graph | G3-G01 | URL non Microsoft refusée ; aucune SSRF serveur |
| G3-G03 | P0 | S | Utiliser `webUrl` pour ouvrir SharePoint ; ne jamais générer une URL de téléchargement protégée | G3-G01 | Le navigateur ne reçoit aucun token Graph |
| G3-G04 | P0 | M | Gérer lien expiré, élément déplacé/supprimé et accès utilisateur retiré | G3-G01 | Revalidation Graph et erreur explicite, aucun fallback permissif |
| G3-G05 | P0 | S | Auditer l’ouverture avec références pseudonymisées | G3-G01 | Aucun nom ou URL complète dans l’audit technique |

## Epic G3-H — API et UI

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G3-H01 | P0 | M | Routes connexion site, test, drives, racine, browsing, binding, open et disconnect | G3-B à G | OpenAPI avec permissions, payloads et erreurs |
| G3-H02 | P0 | L | UI workspace : connexion site, état des deux modes, bibliothèque et racine | G3-H01 | Manager peut terminer le parcours sans données Microsoft techniques |
| G3-H03 | P0 | L | UI WorkFolder : explorer, breadcrumbs, pagination, bind/unbind et ouvrir | G3-H01 | États loading, empty, forbidden, reconnect, revoked et throttled couverts |
| G3-H04 | P0 | M | Ajouter confirmation avant changement ou suppression d’un binding | G3-H03 | Aucun unbind accidentel silencieux |
| G3-H05 | P0 | M | Ajouter feature flags et rollout workspace-scoped | G3-H01 | Aucun workspace non autorisé ne voit ou appelle les routes |

## Epic G3-I — Tests et migrations

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G3-I01 | P0 | L | Migrations MySQL/SQLite sites, drives et bindings | G3-A | Installation fraîche, upgrade, contraintes et suppression testées |
| G3-I02 | P0 | L | Tests isolation workspace A/B et tenant A/B sur toutes les routes | Tous G3 | Réponse `404` sans métadonnée croisée |
| G3-I03 | P0 | M | Tester utilisateur sans droit SharePoint mais autorisé Avatawork | G3-D/F | Graph refuse et Avatawork ne contourne pas |
| G3-I04 | P0 | M | Tester utilisateur SharePoint autorisé mais sans droit Avatawork | G3-D/F | Requête bloquée avant Graph |
| G3-I05 | P0 | M | Tester grant Selected absent/révoqué et rôle Service incorrect | G3-B/E | Connexion non active ou suspendue |
| G3-I06 | P0 | M | Tester pagination, grande bibliothèque et throttling | G3-D/E | Pas de boucle, doublon ou mémoire non bornée |
| G3-I07 | P0 | M | Tester drive/dossier supprimé, déplacé, stale et lien invalide | G3-C/F/G | États et remédiation corrects |
| G3-I08 | P0 | M | Tester SSRF/open redirect et nextLinks externes | G3-B/D/G | Toutes les URLs hors allowlist sont rejetées |
| G3-I09 | P0 | M | Tester absence de noms de fichiers et URLs dans les logs | Tous G3 | Inspection automatisée des sorties capturées |

## Critères de sortie Gate 3

- [ ] Un manager connecte un site explicitement autorisé.
- [ ] Les grants Delegated `write` et Service `read` sont vérifiés.
- [ ] Un utilisateur parcourt uniquement ce que ses ACL SharePoint lui permettent.
- [ ] La pagination et les grandes bibliothèques sont supportées.
- [ ] Une bibliothèque et une racine optionnelle peuvent être sélectionnées.
- [ ] Un WorkFolder est lié à un dossier SharePoint du même workspace.
- [ ] L’ouverture utilise `webUrl` sans exposer de token.
- [ ] Le service est techniquement incapable d’écrire.
- [ ] Un utilisateur d’un autre workspace ou tenant ne découvre aucune métadonnée.
- [ ] Déconnexion et révocation désactivent les bindings.
- [ ] MySQL et SQLite sont validés.

## Rollback

- Désactiver le feature flag SharePoint au niveau workspace.
- Suspendre les connexions de site et marquer les bindings inactifs.
- Conserver les IDs et métadonnées nécessaires au diagnostic ; ne supprimer aucun contenu SharePoint.
- Révoquer les grants Selected si l’arrêt doit être complet.

