# Gate 2 — Fondation Microsoft Graph hybride

Statut d’entrée : Gate 1 validée  
Statut de sortie attendu : GO vers Gate 3  
Priorité : P0  
Portée : acquisition des jetons, permissions Selected et client Graph ; aucune UI complète de navigation

## Objectif

Construire les fondations sécurisées des deux modes Graph :

- un mode délégué pour agir dans l’intersection des droits de l’application et des droits de l’utilisateur ;
- un mode applicatif pour les traitements en arrière-plan, limité par `Sites.Selected/read`.

La séparation des identités de workload est une frontière de sécurité. Le même client ID ne doit pas cumuler l’écriture déléguée et l’identité app-only du pilote.

## Inscriptions cibles

| Application | Usage | Permission Graph pilote | Grant SharePoint |
|---|---|---|---|
| `Avatawork SSO` | Authentification uniquement | Aucune | Aucun |
| `Avatawork SharePoint Delegated` | Navigation, import et écriture interactive | `Sites.Selected` délégué + `offline_access` | `write` sur le site connecté |
| `Avatawork SharePoint Service` | Lecture et traitements de fond | `Sites.Selected` application | `read` sur le site connecté |

## Hors périmètre

- `Sites.ReadWrite.All`, `Files.ReadWrite.All` ou permissions d’annuaire globales.
- Recherche globale app-only de tous les sites d’un tenant.
- Création de dossiers et upload, livrés en Gate 5.
- Import RAG, livré en Gate 4.
- Gestion des permissions Selected par l’identité runtime elle-même.

## Epic G2-A — Modèle de connexion Graph

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G2-A01 | P0 | M | Créer les value objects `MicrosoftClientId`, `MicrosoftTenantId`, `GraphScopeSet`, `GraphAccessMode` | Gate 1 | Valeurs invalides rejetées avant tout appel réseau |
| G2-A02 | P0 | M | Ajouter les références des applications Delegated et Service à `MicrosoftTenantConnection`, sans secret en base | G2-A01 | Chaque tenant résout les bons IDs d’application par environnement |
| G2-A03 | P0 | L | Créer `DelegatedCredentialEntity` explicitement liée au workspace, tenant connection, identité et application déléguée | G2-A02 | Unique par identité/connexion/application ; états actifs et révoqués testés |
| G2-A04 | P0 | M | Créer les métadonnées de grant Selected par application, site, rôle et état | G2-A02 | Le rôle délégué et le rôle service ne sont jamais confondus |
| G2-A05 | P0 | M | Ajouter `credential_version`, `consent_version`, `authz_version`, dates d’expiration et révocation | G2-A03 | Toute rotation ou révocation rend les caches antérieurs obsolètes |
| G2-A06 | P0 | M | Créer les repositories et requêtes obligatoirement workspace-scoped | G2-A03/A04 | Aucune méthode `ofId` ne retourne une ressource sans workspace attendu |

## Epic G2-B — Inscriptions et consentements Entra

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G2-B01 | P0 | M | Créer l’inscription multitenant `Avatawork SharePoint Delegated` par environnement | Gate 1 | Redirect URIs exactes ; implicit flow absent |
| G2-B02 | P0 | M | Configurer uniquement `Sites.Selected` délégué et les scopes OIDC nécessaires ; demander `offline_access` uniquement dans ce flux | G2-B01 | Le consentement et le token ne contiennent aucun scope global inattendu |
| G2-B03 | P0 | M | Créer l’inscription multitenant `Avatawork SharePoint Service` par environnement | Gate 1 | Identité et credentials distincts de Delegated et SSO |
| G2-B04 | P0 | M | Configurer uniquement `Sites.Selected` application pour Service | G2-B03 | Inspection des permissions : absence de `Sites.ReadWrite.All` et `Files.ReadWrite.All` |
| G2-B05 | P0 | M | Configurer certificat, identité fédérée ou coffre de secrets pour Service | G2-B03 | Rotation démontrée sans secret persistant dans le dépôt ou la base |
| G2-B06 | P0 | M | Définir le runbook externe d’octroi des grants Selected `write` à Delegated et `read` à Service | G2-B02/B04 | Le runbook utilise une identité administrative distincte du runtime |
| G2-B07 | P0 | S | Documenter le retrait de chaque grant et du consentement tenant-wide | G2-B06 | Révocation unitaire et globale démontrées sur tenant de test |
| G2-B08 | P0 | M | Ajouter un contrôle de configuration interdisant les mêmes client IDs entre SSO, Delegated et Service | G2-B01/B03 | Démarrage fail-closed si deux rôles utilisent la même application |

## Epic G2-C — TokenVault chiffré

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G2-C01 | P0 | M | Définir `TokenVaultInterface` : store, retrieve-for-use, rotate, revoke, destroy | G2-A03 | Aucun appelant ne reçoit une entité Doctrine contenant le token en clair |
| G2-C02 | P0 | L | Implémenter chiffrement par enveloppe avec clé de données aléatoire, clé maîtresse versionnée et AEAD via sodium | G2-C01 | Modification du ciphertext, nonce, AAD ou workspace provoque un échec fermé |
| G2-C03 | P0 | M | Lier l’AAD cryptographique à workspace, tenant, identité, application et version | G2-C02 | Copier un ciphertext vers un autre workspace le rend inutilisable |
| G2-C04 | P0 | M | Stocker séparément ciphertext et métadonnées non sensibles nécessaires au cycle de vie | G2-C02 | Aucun refresh token en clair dans base, cache, exception ou trace |
| G2-C05 | P0 | M | Intégrer la clé maîtresse au gestionnaire de secrets retenu | G2-C02 | Application fail-closed si la clé attendue est absente ou inconnue |
| G2-C06 | P0 | L | Implémenter rotation de clé avec lecture ancienne/écriture nouvelle et reprise idempotente | G2-C05 | Rotation interrompue puis reprise sans perte de credential |
| G2-C07 | P0 | M | Implémenter révocation transactionnelle : état révoqué avant destruction logique du secret | G2-C04 | Aucun refresh après activation de la révocation |
| G2-C08 | P0 | M | Empêcher sérialisation, dump et journalisation accidentelle des secrets | G2-C01 | Tests d’exceptions et logs ne contiennent aucune valeur de token |

## Epic G2-D — Flux OAuth délégué

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G2-D01 | P0 | M | Créer une transaction OAuth déléguée workspace-scoped avec state, PKCE, nonce, browser binding et tenant attendu | G2-B01 | Une transaction d’un workspace ne peut pas connecter un autre workspace |
| G2-D02 | P0 | M | Créer les routes start/callback de connexion SharePoint déléguée | G2-D01 | CSRF/state/replay testés ; callback exact-tenant |
| G2-D03 | P0 | L | Échanger le code, valider l’ID token puis stocker le refresh token dans TokenVault | G2-C/D02 | Aucun token n’est retourné au navigateur |
| G2-D04 | P0 | M | Valider que le `tid + oid` du consentement correspond à l’identité Avatawork attendue | G2-D03 | Token substitution par autre utilisateur ou tenant rejetée |
| G2-D05 | P0 | M | Valider le scope obtenu, les expirations et les erreurs `interaction_required`/`consent_required` | G2-D03 | Un scope insuffisant n’active pas la connexion |
| G2-D06 | P0 | L | Implémenter refresh avec rotation de refresh token et écriture atomique dans le vault | G2-D03 | Deux refresh concurrents ne perdent pas le nouveau token |
| G2-D07 | P0 | M | Gérer expiration, révocation et besoin de reconnexion sans boucle de retry | G2-D06 | Credential passe à `REAUTH_REQUIRED` avec erreur publique bornée |
| G2-D08 | P0 | M | Ajouter déconnexion déléguée, destruction du credential et invalidation des jobs/caches | G2-D06 | Aucun nouvel appel délégué après déconnexion |

## Epic G2-E — Acquisition app-only

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G2-E01 | P0 | M | Créer `GraphApplicationTokenProvider` pour le tenant exact, avec `client_credentials` et `/.default` | G2-B03/B05 | Le token appartient au tenant et au client Service attendus |
| G2-E02 | P0 | M | Cacher l’access token avec expiration anticipée et clé tenant/application/version | G2-E01 | Jamais de cache global partagé entre tenants |
| G2-E03 | P0 | M | Refuser tout token dont les rôles ne correspondent pas à la configuration attendue | G2-E01 | Permissions inattendues déclenchent une alerte et un refus |
| G2-E04 | P0 | M | Invalider immédiatement le cache lors d’une suspension ou rotation | G2-E02 | Le coupe-circuit Gate 1 bloque l’appel suivant |
| G2-E05 | P0 | M | Ajouter un test de santé sans exposer le token | G2-E01 | Résultat `healthy/degraded/revoked` et corrélation, sans secret |

## Epic G2-F — Client Graph résilient

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G2-F01 | P0 | M | Définir `GraphClientInterface` et contexte obligatoire workspace/tenant/mode/identité | G2-D/E | Impossible d’appeler Graph sans contexte de sécurité explicite |
| G2-F02 | P0 | M | Implémenter allowlist d’hôtes et de schémas Microsoft ; aucune URL Graph fournie directement par l’utilisateur | G2-F01 | Redirections ou nextLinks hors allowlist rejetés |
| G2-F03 | P0 | M | Implémenter timeouts de connexion et réponse configurables | G2-F01 | Timeout produit une erreur typée et observable |
| G2-F04 | P0 | L | Implémenter pagination via `@odata.nextLink` avec limites configurables | G2-F02 | Plusieurs pages sont agrégées sans boucle ni fuite cross-tenant |
| G2-F05 | P0 | L | Implémenter throttling : `429`, `Retry-After`, backoff exponentiel avec jitter et budget de retry | G2-F03 | Tests déterministes des délais et arrêt du budget |
| G2-F06 | P0 | M | Retry uniquement des méthodes/opérations sûres ou idempotentes | G2-F05 | Une écriture non idempotente n’est jamais rejouée automatiquement |
| G2-F07 | P0 | L | Ajouter circuit breaker partitionné par tenant, application et famille d’opération | G2-F05 | Panne d’un tenant n’ouvre pas le circuit des autres tenants |
| G2-F08 | P0 | M | Propager correlation ID, request ID Microsoft et métriques bornées | G2-F01 | Diagnostic possible sans URL privée, token ou nom de fichier |
| G2-F09 | P0 | M | Normaliser erreurs auth, permission, not found, conflict, throttle, timeout et service unavailable | G2-F01 | Aucun message Graph brut envoyé au client |
| G2-F10 | P0 | M | Contrôler le coupe-circuit local avant acquisition de token, avant appel et avant retry | G2-E04/F05 | Révocation pendant backoff empêche la tentative suivante |

## Epic G2-G — Vérification des permissions Selected

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G2-G01 | P0 | M | Créer `SelectedPermissionProbe` pour vérifier accès Delegated et Service à un site connu | G2-F | Résultat distingue consentement absent, grant absent, rôle insuffisant et site introuvable |
| G2-G02 | P0 | M | Vérifier que Delegated peut lire/écrire selon l’utilisateur et que Service ne peut que lire | G2-G01 | Test d’écriture Service explicitement refusé |
| G2-G03 | P0 | M | Stocker la dernière vérification, le rôle observé et l’état sans stocker de token | G2-G01 | Diagnostic workspace-scoped consultable par manager |
| G2-G04 | P0 | M | Créer route `/test` avec contrôle Avatawork, rate limit et audit | G2-G03 | Aucun utilisateur non manager ne peut sonder les permissions |
| G2-G05 | P0 | S | Ajouter alerte de dérive si une permission globale inattendue apparaît dans la configuration | G2-B/G01 | Dérive détectée avant activation du site |

## Epic G2-H — Tests, migrations et exploitation

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G2-H01 | P0 | L | Migrations MySQL/SQLite TokenVault, credentials et grants | G2-A/C | Installation fraîche, upgrade et contraintes testées |
| G2-H02 | P0 | L | Tests cryptographiques : AAD, altération, mauvaise clé, rotation et concurrence | G2-C | Aucune perte ou déchiffrement hors contexte |
| G2-H03 | P0 | L | Tests OAuth délégué : consentement, refresh, rotation, expiration, révocation et substitution | G2-D | Tous les cas d’échec sont fail-closed |
| G2-H04 | P0 | L | Tests client Graph : pagination, 429, 5xx, timeout, nextLink malveillant et circuit breaker | G2-F | Scénarios reproductibles avec horloge et transport simulés |
| G2-H05 | P0 | M | Tests cache et isolation de deux tenants et deux applications | G2-E/F | Aucune réutilisation de token, cache ou circuit incorrecte |
| G2-H06 | P0 | M | Test de révocation d’urgence pendant refresh, backoff et requête en attente | G2-C/D/F | Aucun nouvel appel après le point de contrôle suivant |
| G2-H07 | P0 | M | Runbooks : consentement, grant Selected, retrait, rotation, reconnexion et incident token | G2-B/C/D | Exercice documenté sur tenant de test |
| G2-H08 | P0 | M | Audit de logs et traces | Tous G2 | Aucun access token, refresh token, secret, code OAuth ou contenu Graph |

## Critères de sortie Gate 2

- [ ] Les trois inscriptions Entra sont distinctes et vérifiées.
- [ ] SSO ne possède aucune permission Graph.
- [ ] Delegated possède uniquement les scopes approuvés et son refresh token est chiffré.
- [ ] Service possède uniquement `Sites.Selected` application.
- [ ] Delegated reçoit `write` et Service `read` sur un site de test explicitement sélectionné.
- [ ] Service ne peut pas écrire.
- [ ] Le TokenVault résiste à une copie cross-workspace et à une altération.
- [ ] Pagination, 429, `Retry-After`, timeout et circuit breaker sont testés.
- [ ] Une permission de site absente ou révoquée est distinguée et auditée.
- [ ] Une révocation d’urgence bloque refresh, acquisition et retry suivants.
- [ ] MySQL et SQLite sont validés.
- [ ] Aucun jeton ou secret n’est présent dans les logs.

## Rollback

- Suspendre les connexions Graph sans affecter le SSO.
- Révoquer les credentials délégués et invalider les caches.
- Retirer les grants Selected des deux applications.
- Révoquer le consentement des applications Graph si nécessaire.
- Conserver les tables additives et désactiver les surfaces par feature flag.

