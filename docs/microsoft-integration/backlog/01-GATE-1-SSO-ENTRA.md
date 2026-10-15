# Gate 1 — SSO Microsoft multitenant et gouvernance Entra

Statut d’entrée : GO depuis Gate 0 provisoirement clôturé  
Statut de sortie attendu : GO vers Gate 2  
Priorité : P0  
Portée : environnement hors production et tenants de test contrôlés

## Objectif

Permettre à des utilisateurs d’entreprises externes de se connecter avec Microsoft Entra, puis de recevoir uniquement les workspaces et rôles dérivés de leur tenant, de leurs app roles et de leurs groupes directement assignés à l’Enterprise Application.

Gate 1 ne demande aucune permission Microsoft Graph et ne stocke aucun refresh token Microsoft.

## Résultats fonctionnels

- Connexion Microsoft depuis plusieurs tenants professionnels.
- Identification exclusivement par `tid + oid`.
- Onboarding assisté utilisant le même domaine que le futur self-service.
- App roles `Avatawork.User` et `Avatawork.TenantAdmin`.
- Mapping de groupes Object ID vers rôles de workspace.
- Sessions Microsoft courtes et révocables.
- Coupe-circuit d’urgence au niveau identité, workspace, tenant et plateforme.
- Compatibilité conservée avec Google, LinkedIn, GitHub et les comptes locaux.

## Hors périmètre

- Appels Microsoft Graph.
- Sélection ou navigation SharePoint.
- Refresh tokens et TokenVault.
- SCIM, sauf promotion en P0 imposée par le premier client.
- Groupes imbriqués pendant le pilote.

## Epic G1-A — Modèle de compte et identité

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G1-A01 | P0 | M | Ajouter `AccountOrigin` avec au moins `LOCAL` et `MICROSOFT_MANAGED` ; migration additive et valeur par défaut `LOCAL` | — | Les utilisateurs existants restent `LOCAL` après migration |
| G1-A02 | P0 | L | Découpler l’identité de connexion de l’adresse de contact ; permettre un compte Microsoft sans email ; ne jamais créer d’email fictif | G1-A01 | Un ID token sans `email` produit un utilisateur valide ; aucun lookup par email n’est exécuté |
| G1-A03 | P0 | M | Ajouter une factory ou commande de provisioning `MICROSOFT_MANAGED` distincte de `CreateUserCommand` | G1-A01/A02 | Le chemin Microsoft ne déclenche ni mot de passe ni vérification email artificielle |
| G1-A04 | P0 | M | Empêcher la création et la recréation automatique du workspace `Personal` pour un compte géré | G1-A01/A03 | Un compte Microsoft sans membership ne possède aucun workspace implicite et échoue fermé |
| G1-A05 | P0 | S | Rendre les fonctions dépendantes de l’email explicitement indisponibles tant qu’aucune adresse de contact vérifiée n’existe | G1-A02 | Envoi, récupération et invitation ne tentent jamais d’utiliser une valeur absente |
| G1-A06 | P0 | M | Créer `MicrosoftTenantConnectionEntity` avec `workspace_id`, `tenant_id`, issuer, état, versions d’autorisation et horodatages | G1-A01 | Contraintes uniques et transitions d’état testées |
| G1-A07 | P0 | M | Créer `MicrosoftWorkspaceIdentityEntity` avec workspace, connexion, user, `object_id`, état et profil optionnel | G1-A06 | Unique `(tenant_connection_id, object_id)` ; même `oid` dans deux tenants reste distinct |
| G1-A08 | P0 | L | Remplacer ou enrichir `workspace_user` par un membership explicite contenant rôle, origine, statut, connexion et `authz_version` | G1-A06 | Toutes les adhésions existantes sont migrées comme origine locale sans perte |
| G1-A09 | P0 | M | Créer `MicrosoftGroupRoleBindingEntity` avec group Object ID et rôle `viewer/editor/manager` | G1-A06/A08 | Unique par workspace et Object ID ; aucun nom de groupe utilisé pour autoriser |
| G1-A10 | P0 | M | Adapter les exports, inventaires et effacements de vie privée aux nouvelles entités | G1-A06/A07/A08/A09 | Export et effacement ne laissent aucune identité orpheline |

## Epic G1-B — Configuration Entra SSO

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G1-B01 | P0 | M | Documenter et créer l’inscription multitenant `Avatawork SSO`, comptes professionnels seulement, auth code + PKCE, aucun implicit flow | Gate 0 | Manifest versionné hors secrets et redirect URIs exactes par environnement |
| G1-B02 | P0 | S | Déclarer `Avatawork.User` et `Avatawork.TenantAdmin` comme app roles `Users/Groups` | G1-B01 | Les valeurs attendues apparaissent dans le claim `roles` d’un tenant de test |
| G1-B03 | P0 | S | Activer l’exigence d’assignation utilisateur pour l’Enterprise Application | G1-B01 | Un utilisateur non assigné ne peut pas se connecter |
| G1-B04 | P0 | S | Configurer les groupes assignés à l’application en format Object ID | G1-B01 | Seuls les groupes directement assignés sont émis ; les noms sont ignorés |
| G1-B05 | P0 | M | Définir la gestion du credential web confidentiel : certificat, fédération de workload ou coffre ; aucun secret statique par défaut | G1-B01 | Preuve de rotation et de révocation dans l’environnement de test |
| G1-B06 | P0 | S | Séparer strictement les inscriptions et redirect URIs production/hors-production | G1-B01 | Aucun redirect URI local ou de test dans l’application production |

## Epic G1-C — Protocole OIDC Microsoft

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G1-C01 | P0 | M | Créer un client de métadonnées OIDC Microsoft avec cache borné et rafraîchissement des JWKS | G1-B01 | Rotation de `kid` simulée sans interruption durable |
| G1-C02 | P0 | L | Créer `MicrosoftOidcClaimsValidator` dédié, sans ajouter Microsoft à la table statique du validateur existant | G1-C01 | Tests de signature, algorithme, issuer et audience négatifs/positifs |
| G1-C03 | P0 | M | Valider `tid` GUID, `oid` GUID et `iss` exact `https://login.microsoftonline.com/{tid}/v2.0` | G1-C02 | Toute divergence `tid/iss` est rejetée avant résolution de données |
| G1-C04 | P0 | M | Valider issuer de la clé, `aud`, `nonce`, `exp`, `nbf`, `iat`, `azp` si applicable et version du token | G1-C02 | Cas de token substitution et nonce rejoué couverts |
| G1-C05 | P0 | S | Rejeter les comptes Microsoft personnels et le tenant consommateur | G1-C03 | Un compte personnel ne crée ni identité ni session |
| G1-C06 | P0 | M | Créer un résultat de claims Microsoft typé séparant identité stable, rôles, groupes et champs d’affichage | G1-C03/C04 | L’API de domaine ne reçoit pas un objet JWT générique mutable |
| G1-C07 | P0 | M | Étendre `OAuthTransaction` aux intentions `login`, `link` et `enterprise_onboarding`, avec workspace et tenant attendus | G1-C06 | State, PKCE, nonce, browser binding et expiration restent obligatoires |
| G1-C08 | P0 | M | Adapter l’échange de code pour accepter l’authentification client choisie sans imposer un `client_secret` statique | G1-B05/C07 | Le flux fonctionne avec le mécanisme retenu et échoue si son credential est absent |
| G1-C09 | P0 | M | Implémenter `MicrosoftSsoIdentityProvider` ou un adaptateur équivalent, sans forcer `FederatedIdentityProfile` | G1-C06/C08 | Aucun besoin de `email_verified` et aucune clé de résolution par email |
| G1-C10 | P0 | M | Adapter le callback commun pour déléguer la résolution Microsoft à son service dédié et garder les autres fournisseurs inchangés | G1-C09 | Tests de non-régression Google, LinkedIn et GitHub verts |

## Epic G1-D — Onboarding assisté et futur self-service

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G1-D01 | P0 | M | Créer `EnterpriseOnboardingDraft` avec états `DRAFT`, `INVITED`, `CONSENTED`, `VERIFIED`, `ACTIVE`, `EXPIRED`, `CANCELLED` | G1-A06 | Transitions illégales refusées et concurrence protégée |
| G1-D02 | P0 | M | Créer `StartEnterpriseOnboardingCommand` indépendant de l’UI | G1-D01 | L’appel assisté ne contient aucun bypass de sécurité |
| G1-D03 | P0 | L | Créer `CompleteEnterpriseOnboardingCommand` vérifiant consentement, nouvelle authentification exact-tenant, `tid`, `oid` et rôle administrateur | G1-C02/D02 | Le paramètre `tenant` du callback d’admin consent n’autorise jamais seul l’activation |
| G1-D04 | P0 | M | Créer `OnboardingPolicy` partagée par canaux `ASSISTED` et futur `SELF_SERVICE` | G1-D02/D03 | Le canal n’influence que l’audit et jamais le niveau de contrôle |
| G1-D05 | P0 | M | Ajouter les routes start, callback, verify, status, cancel et retry | G1-D02/D03 | Contrats OpenAPI, CSRF, state et codes d’erreur documentés |
| G1-D06 | P0 | M | Créer l’interface opérateur d’onboarding assisté | G1-D05 | L’opérateur crée et suit le draft mais ne peut pas déclarer un tenant vérifié |
| G1-D07 | P0 | M | Tester la parité de comportement entre un adaptateur assisted et un adaptateur self-service simulé | G1-D04 | Même commande, mêmes états, mêmes erreurs et mêmes audits |

## Epic G1-E — Gouvernance des rôles et ACL

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G1-E01 | P0 | M | Créer `MicrosoftIdentityResolver` recherchant exclusivement `(tid, oid)` | G1-A07/C06 | Changer l’email ou le nom ne modifie aucune identité ou autorisation |
| G1-E02 | P0 | M | Exiger `Avatawork.User` ou `Avatawork.TenantAdmin` pour toute admission | G1-B02/E01 | L’absence de rôle produit un refus sans création d’utilisateur |
| G1-E03 | P0 | M | Détecter group overage et claims incomplets ; échouer fermé sans appel Graph annuaire | G1-B04/C06 | `hasgroups` ou distributed claim ne produit aucun membership |
| G1-E04 | P0 | L | Créer `MicrosoftWorkspaceAuthorizationSynchronizer` calculant le rôle effectif à partir des Object IDs | G1-A08/A09/E03 | Ajout et retrait de groupe sont réconciliés à chaque login |
| G1-E05 | P0 | M | Adapter `WorkspaceAccessControl` pour utiliser le membership et son rôle, sans réserver `WORKSPACE_MANAGE` au seul owner | G1-A08/E04 | Un manager gouverné peut gérer ; viewer/editor respectent la matrice approuvée |
| G1-E06 | P0 | M | Interdire explicitement toute conversion d’un rôle externe vers le rôle plateforme `ADMIN` | G1-E02/E05 | Test d’escalade négatif obligatoire |
| G1-E07 | P0 | M | Aligner les accès WorkFolder et le moteur `src/Access/` sur le membership effectif | G1-E05 | Aucun chemin historique ne contourne le nouveau contrôle workspace |
| G1-E08 | P0 | M | Définir le comportement d’un utilisateur autorisé sur plusieurs workspaces du même tenant | G1-E04 | Sélection explicite du workspace ; aucun `current_workspace` implicite incorrect |

## Epic G1-F — Sessions et révocation d’urgence

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G1-F01 | P0 | M | Étendre le JWT Avatawork avec `identity_ref`, `authn_source` et versions d’autorisation, sans claims Microsoft sensibles | G1-A07/A08 | Le JWT ne contient ni email, groupes, access token ou refresh token |
| G1-F02 | P0 | M | Interdire le TTL long pour les sessions Microsoft pendant le pilote | G1-F01 | Une session Microsoft n’utilise jamais `TTL_LONG` |
| G1-F03 | P0 | L | Créer `MicrosoftWorkspaceSessionGuard` contrôlant identité, tenant, workspace, membership et versions à chaque requête | G1-F01/E05 | Un changement de version bloque la requête suivante |
| G1-F04 | P0 | M | Ajouter `authz_version` à l’identité, au membership, à la connexion tenant et au workspace si nécessaire | G1-F03 | Révocations ciblées sans invalider inutilement les autres tenants d’un utilisateur |
| G1-F05 | P0 | L | Créer `EmergencyAccessRevocationService` pour identité, workspace, tenant et plateforme | G1-F04 | Opération atomique, idempotente et auditée |
| G1-F06 | P0 | M | Ajouter endpoints d’urgence avec permission renforcée, CSRF, réauthentification récente et motif obligatoire | G1-F05 | Un manager ordinaire ne peut pas révoquer au niveau plateforme |
| G1-F07 | P0 | M | Invalider les caches d’autorisation lors d’une révocation | G1-F05 | Aucun cache ne prolonge l’accès après changement de version |
| G1-F08 | P0 | M | Créer le runbook break-glass et la procédure de réactivation contrôlée | G1-F05 | Exercice documenté en environnement de test |

## Epic G1-G — API, UI, erreurs et audit

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G1-G01 | P0 | M | Ajouter les routes de connexion, configuration tenant, test, bindings de groupes, suspension et déconnexion | G1-D/E/F | OpenAPI et permissions Avatawork documentées |
| G1-G02 | P0 | M | Ajouter l’UI de connexion Microsoft et l’écran workspace de gouvernance Entra | G1-G01 | L’état, le tenant et les rôles sont visibles sans exposer d’identifiant sensible complet |
| G1-G03 | P0 | S | Normaliser les codes `ENTRA_TOKEN_INVALID`, `TENANT_MISMATCH`, `TENANT_NOT_ONBOARDED`, `ROLE_MISSING`, `GROUP_CLAIMS_INCOMPLETE`, `CONNECTION_SUSPENDED` | G1-G01 | Aucune erreur brute Microsoft renvoyée au navigateur |
| G1-G04 | P0 | M | Ajouter les événements d’audit login, échec, onboarding, role sync, suspension, révocation et réactivation | G1-D/E/F | Métadonnées bornées, pseudonymisées et sans token/email/nom de groupe |
| G1-G05 | P0 | M | Ajouter métriques et alertes par résultat, raison bornée et tenant pseudonymisé | G1-G04 | Diagnostic possible sans augmenter la fuite de métadonnées |

## Epic G1-H — Migrations et tests

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G1-H01 | P0 | L | Créer les migrations additives MySQL et SQLite pour toutes les entités Gate 1 | G1-A/D/F | Installation fraîche et upgrade d’une base existante réussissent |
| G1-H02 | P0 | M | Tester migration et compatibilité des comptes locaux, OAuth existant et memberships historiques | G1-H01 | Aucune perte de workspace ou compte existant |
| G1-H03 | P0 | L | Tests unitaires du validateur OIDC avec tokens de test signés | G1-C | Tous les claims obligatoires ont un cas négatif |
| G1-H04 | P0 | L | Tests d’intégration de deux tenants et deux workspaces | G1-E/F | Tenant A ne lit ou ne sélectionne jamais workspace B |
| G1-H05 | P0 | M | Tester absence et changement d’email/preferred_username | G1-A/E | Aucun remapping ou autorisation par valeur humaine |
| G1-H06 | P0 | M | Tester utilisateur non assigné, rôle absent, groupe absent et group overage | G1-E | Tous les cas échouent fermés |
| G1-H07 | P0 | L | Tester révocation normale et d’urgence, concurrence et réactivation | G1-F | La requête suivant la révocation est refusée |
| G1-H08 | P0 | M | Tester replay OAuth, state, PKCE, nonce, browser binding et transaction consommée | G1-C/D | Les garanties existantes restent intactes |
| G1-H09 | P0 | M | Tester la redaction des logs et erreurs | G1-G | Aucun secret, token, email ou nom de groupe dans les sorties capturées |
| G1-H10 | P0 | M | Exécuter régression complète auth et accès | Tous G1 | Suites existantes vertes ou écarts explicitement approuvés |

## Ordre d’exécution recommandé

1. G1-A et G1-B en parallèle logique, mais migrations après stabilisation du modèle.
2. G1-C avant tout callback Microsoft actif.
3. G1-D et G1-E sur les contrats de claims stabilisés.
4. G1-F avant exposition d’un workspace géré.
5. G1-G puis G1-H et exercice du runbook.

## Critères de sortie Gate 1

- [ ] Deux tenants Entra de test distincts sont onboardés.
- [ ] Le même `oid` dans deux tenants produit deux identités distinctes.
- [ ] Un ID token sans email permet l’accès autorisé sans faux email.
- [ ] Issuer, audience, signature, issuer de clé, tenant, nonce et oid sont validés.
- [ ] Un utilisateur non assigné ou sans app role est refusé.
- [ ] Un group overage échoue fermé sans permission Graph annuaire.
- [ ] Workspace A et workspace B sont isolés par des tests négatifs.
- [ ] Une révocation d’urgence bloque la requête suivante.
- [ ] Aucun rôle Entra ne produit `PlatformRole::ADMIN`.
- [ ] MySQL et SQLite passent installation fraîche et upgrade.
- [ ] Les fournisseurs OAuth existants ne régressent pas.
- [ ] Aucun token ou attribut personnel sensible n’est journalisé.

## Rollback

- Désactiver le provider Microsoft et les surfaces UI par feature flag.
- Suspendre toutes les `MicrosoftTenantConnection` sans supprimer les données.
- Révoquer les sessions Microsoft via les versions d’autorisation.
- Conserver les migrations additives ; ne pas exécuter de `down` destructif en production.
- Les comptes locaux et fournisseurs existants doivent continuer de fonctionner.

