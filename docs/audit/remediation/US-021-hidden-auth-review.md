# US-021 — Revue des portes d'authentification cachées ou simplifiées

Date : 2026-09-28. Périmètre : `src/`, `bootstrap/`, `config/`, `helpers/`,
`scripts/`. Méthode : recherches par motifs (grep étendu), lecture des
middlewares d'authentification et des points d'entrée qui attribuent un rôle,
scan Gitleaks de l'historique complet (CI, 0 fuite).

## 1. Hashes de mots de passe codés en dur

| Recherche | Résultat |
| --- | --- |
| bcrypt `$2a$ / $2b$ / $2y$` et Argon2 `$argon2i$ / $argon2id$` | **1 occurrence** : `DUMMY_PASSWORD_HASH` dans `BasicAuthRequestHandler` (hash public du mot « password », utilisé comme leurre de temps de réponse). |

Correction (US-020) : constante supprimée, remplacée par
`User\Application\Services\PasswordVerificationDecoy`, qui génère à
l'exécution un hash de 32 octets aléatoires jamais conservés, avec
l'algorithme et le coût des mots de passe réels, mis en cache PSR-6. Le
résultat de la comparaison n'est jamais retourné. Le test de contrat
`Tests\Unit\Security\NoHardcodedPasswordHashTest` échoue désormais si un hash
réapparaît dans le code applicatif ; il fait partie du filtre `Security` de la
CI.

## 2. Mots de passe, jetons et clés littéraux

| Recherche | Résultat |
| --- | --- |
| affectations `password|secret|token|api_key = "…"` hors libellés et règles de validation | aucune |
| Gitleaks sur tout l'historique Git (job `secret-scan`) | 0 fuite depuis US-002 |
| secret JWT par défaut dans le code | aucun pour la signature des sessions (`UserJwt` lit `JWT_TOKEN` sans repli). Un repli `development-rate-limit-key` existe dans `bootstrap/container.php` pour la pseudonymisation du limiteur de débit quand `JWT_TOKEN` est absent ; en production le garde-fou exige `JWT_TOKEN` (≥ 32 caractères), le repli est donc inactif. Observation, pas de correction. |

## 3. Conditions d'environnement autour de l'authentification

| Emplacement | Comportement | Verdict |
| --- | --- | --- |
| `InstallMiddleware` | en `ENVIRONMENT=install`, tout est redirigé vers l'assistant d'installation ; hors `install`, les routes `/install/*` redirigent vers `/`. L'assistant crée le premier administrateur (`Installation/UsersApi`). | Attendu : porte d'installation, fermée dès que l'environnement n'est plus `install`. |
| `DemoEnvironmentMiddleware` | en `ENVIRONMENT=demo`, toute requête non-GET est refusée, sauf pour les administrateurs **déjà authentifiés** dont l'email figure dans `DEMO_SUPERADMIN_EMAIL` ; pour eux, `$_ENV['ENVIRONMENT']` est réécrit à `prod` le temps de la requête. | Pas de contournement d'authentification : le rôle ADMIN reste requis. Fragilité notée : réécriture de la variable d'environnement à l'exécution. Recommandation : ne jamais définir `DEMO_*` hors environnement de démonstration. |
| `LoginViewRequestHandler` / `SignupViewRequestHandler` | affichent `DEMO_ACCOUNT_EMAIL` / `DEMO_ACCOUNT_PASSWORD` sur les pages publiques si ces variables sont définies. | Pas une porte, mais un risque de configuration : des identifiants réels définis là seraient publiés. Recommandation : refuser ces variables en `ENVIRONMENT=prod` dans `ProductionConfigurationGuard` (décision à prendre, non implémentée dans cette story). |
| `OAuthRedirectUriPolicy`, `CanonicalPublicUrl`, `CookieSecurityPolicy` | durcissements supplémentaires en `prod` uniquement (HTTPS obligatoire, cookies `Secure`). | Attendu : le mode prod restreint, il n'ouvre rien. |
| `CaptchaMiddleware` | activé par l'option d'administration `recaptcha.is_enabled`, aucune condition d'environnement. | Aucun contournement. |

## 4. Chemins d'authentification

| Chemin | Source de vérité | Verdict |
| --- | --- | --- |
| Cookie de session ou `Authorization: Bearer` | JWT HS256 signé avec `JWT_TOKEN`, version de session vérifiée, expiration obligatoire (`Security41Test`). | Aucune clé ou jeton statique. |
| `X-Api-Key` | clé recherchée en base (`UserRepositoryInterface::ofApiKey`), aucune clé par défaut. | Aucune clé statique. |
| OAuth Google, GitHub, LinkedIn | transactions à usage unique, e-mail vérifié exigé ; Facebook fermé (contrat d'e-mail non satisfait). | Conforme à la documentation de sécurité. |
| Mot de passe (`/api/auth/basic`) | `BasicAuthCommandHandler` : recherche par e-mail puis `password_verify` sur le hash stocké ; limiteur de débit et journal d'audit. | Voir §1 pour le leurre. Tests US-022 ajoutés (`BasicAuthSecurityTest`). |

## 5. Attribution du rôle administrateur

| Emplacement | Condition |
| --- | --- |
| `DefaultAdminProvisioner` (`scripts/create_admin.php`) | variables `ADMIN_*` au démarrage, création seule, jamais de réécriture (US-004). |
| `Installation/UsersApi` | assistant d'installation, accessible uniquement en `ENVIRONMENT=install`. |
| API d'administration (`Admin/Api/Users`) | réservée au rôle ADMIN authentifié. |

## Conclusion

Aucune porte d'authentification cachée ou simplifiée n'a été trouvée en dehors
du hash factice public, corrigé par US-020. Deux recommandations de
configuration restent à arbitrer (variables `DEMO_*` en production, repli du
limiteur de débit hors production).
