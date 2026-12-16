# US-100 à US-104 — Couverture de code et tests des zones à risque : paiement, authentification

Date : 2026-09-30. Documentation :
[docs/developer/COVERAGE.md](../../developer/COVERAGE.md).

## État des stories

| Story | Sujet | État |
| --- | --- | --- |
| US-100 | PCOV et rapports PHPUnit | fait |
| US-101 | Job CI de couverture, rapport initial | fait ; le job `PHP code coverage (PCOV) and non-regression gate` tourne sur GitHub à chaque pull request, vert sur la PR #11 le 05/10/2026 |
| US-102 | Seuil et plan d'augmentation | seuil de non-régression en place ; paliers proposés, **validation de l'acquéreur attendue** |
| US-103 | Tests de la zone paiement | fait |
| US-104 | Tests de la zone authentification | fait |

## US-100 — Mesure

| Critère | Preuve |
| --- | --- |
| PCOV | job CI `php-coverage` avec `coverage: pcov` ; en local, PCOV 1.0.12 sur PHP 8.2.34 |
| `phpunit.xml` : HTML et Clover | bloc `<report>` : `clover.xml`, `html/`, `summary.txt` dans `var/reports/coverage/` |

La couverture porte sur tous les fichiers de `src/`, y compris ceux
qu'aucun test ne charge. Sans cela, le pourcentage ne compterait que le
code déjà testé.

## US-101 — Job CI et rapport initial

Le job « PHP code coverage (PCOV) and non-regression gate » exécute la
suite avec PCOV, applique le seuil, publie le résumé dans la page du job
et archive `clover.xml`, le résumé et le rapport HTML compressé.

Rapport initial, mesuré avant l'ajout des tests US-103 et US-104 :

| | Couvert | Total | Couverture |
| --- | --- | --- | --- |
| Lignes | 27 034 | 68 564 | 39,43 % |
| Méthodes | 2 276 | 7 838 | 29,04 % |
| Classes | 234 | 1 834 | 12,76 % |

Suite mesurée : 1 533 tests. Le détail par module est dans COVERAGE.md,
paragraphe 3. Le rapport HTML, 158 Mo, n'est pas versionné : il est
produit à chaque exécution du job.

## US-102 — Seuil et plan

| Critère | Preuve |
| --- | --- |
| Non-régression immédiate | `scripts/coverage-gate.mjs --check` dans le job CI : une baisse de plus de 0,05 point échoue ; 7 tests Vitest sur le calcul et la comparaison |
| Paliers trimestriels vers 50 % | COVERAGE.md, paragraphe 4 : 42,5 %, 45 %, 47,5 %, 50 %, **proposés, à valider** |
| Priorités | Billing, User, Ai, Workspace, Privacy, Migration, avec la couverture de chacune |

## US-103 — Paiement

API des prestataires simulées : aucune requête ne sort des tests.

| Critère | Stripe | PayPal | Paystack |
| --- | --- | --- | --- |
| Webhooks | `PaymentWebhookEventsTest` : signature, fraîcheur, secret de test refusé en mode réel, événements sans effet | `PaymentWebhookEventsTest` : vérification auprès de PayPal, en-têtes, charge utile mal formée | `PaystackWebhookSecurityTest`, existant |
| Montants | `StripePaymentVerificationTest` : un centime de moins, montant supérieur, autre devise, autre commande | `PayPalSubscriptionVerificationTest`, existant | `PaystackPaymentVerificationTest`, `PaystackTransactionVerifierTest`, existants |
| Idempotence | annulation envoyée une fois avec clé d'idempotence stable ; événement livré deux fois | annulation rejouée, existant | reprise d'essai sans double remboursement, existant |
| Échecs | paiement non abouti, session expirée, API injoignable | vérification refusée, erreur du prestataire | échec du prestataire propagé, existant |

| Fichier ajouté | Tests |
| --- | --- |
| `tests/Unit/Billing/PaymentWebhookEventsTest.php` | 39 |
| `tests/Unit/Billing/StripePaymentVerificationTest.php` | 29 |

| Fichier de `src/` | Avant | Après |
| --- | --- | --- |
| `Stripe/Stripe.php` | 0 % | 32 % |
| `Stripe/WebhookRequestHandler.php` | 30 % | 87 % |
| `PayPal/PayPalWebhookRequestValidator.php` | 30 % | 90 % |
| `PayPal/WebhookRequestHandler.php` | 35 % | 97 % |

Ce que ces tests ne couvrent pas : la création des sessions de paiement,
des abonnements, des prix, des coupons et des taxes côté Stripe, soit les
deux tiers de `Stripe.php`.

Constats relevés en écrivant les tests, non corrigés :

| Constat | Détail |
| --- | --- |
| Montant non vérifié pour Stripe Checkout et les abonnements | par conception : le montant est calculé par Stripe, taxe automatique comprise ; la commande est liée par ses métadonnées. Le montant n'est comparé que pour un paiement unique hors Checkout |
| Webhooks Stripe et PayPal sans mémoire des événements traités | un événement rejoué redemande la même annulation ; sans conséquence tant que l'annulation est le seul effet, à revoir si d'autres événements deviennent actifs |
| Événements de facture ignorés | `invoice.*` et `INVOICING.*` sont reçus et n'ont aucun effet |

## US-104 — Authentification

| Critère | Tests |
| --- | --- |
| Connexion | `BasicAuthSecurityTest`, `BasicAuthRateLimitTest`, existants |
| Limitation de débit | `AuthenticationRateLimitingTest`, 12 tests sur les vrais compteurs en base : 5 essais par couple compte et adresse, 30 par compte, 50 par adresse, 3 demandes de récupération, 5 réinitialisations ; aucun identifiant stocké ni journalisé en clair |
| Captcha | `CaptchaMiddlewareTest`, 11 tests : sans jeton accepté, la requête n'atteint jamais le gestionnaire ; connexion, inscription et récupération sont derrière le captcha. `GoogleRecaptchaTest`, 7 tests : tout sauf un succès explicite est un refus, fournisseur injoignable compris |
| Réinitialisation du mot de passe | `PasswordResetCommandHandlersTest`, 7 tests : jeton à usage unique, mauvais jeton, réinitialisation concurrente refusée, sessions révoquées, compte inactif sans lien ; `PasswordRecoverySecurityTest`, existant |

| Fichier de `src/` | Avant | Après |
| --- | --- | --- |
| `CaptchaMiddleware.php` | 0 % | 100 % |
| `GoogleRecaptcha.php` | 0 % | 100 % |
| `AuthenticationRateLimiter.php` | 0 % | 100 % |
| `PasswordRecoveryRateLimiter.php` | 0 % | 100 % |
| `ResetPasswordCommandHandler.php` | 0 % | 93 % |
| `CreatePasswordRecoveryCommandHandler.php` | 0 % | 100 % |

Ce que ces tests ne couvrent pas : l'inscription
(`SignupRequestHandler`, 0 %) et le changement de mot de passe d'un compte
connecté (`ChangePasswordRequestHandler`, 0 %).

Constat : la réponse du captcha n'est pas rapprochée du nom de domaine du
site. Un jeton valide obtenu pour un autre site utilisant la même clé
serait accepté. Risque faible, non corrigé.

## Résultat

| | Avant | Après |
| --- | --- | --- |
| Tests de la suite unitaire | 1 533 | 1 638 |
| Couverture des lignes | 39,43 % | 40,09 % |
| Billing | 32,77 % | 40,61 % |
| User | 62,36 % | 65,12 % |

| Contrôle | Résultat |
| --- | --- |
| Suite PHPUnit complète | 1 638 tests réussis |
| Suite Vitest | 92 tests réussis |
| Barrière de dette statique, chaîne d'approvisionnement | réussies |

Aucun fichier de `src/` n'a été modifié : seuls des tests, la
configuration de mesure et la CI changent.

## Suivi C-050 — Franchissement du seuil de 50 % (29/11/2026)

| Indicateur | 19/10/2026 (`f59bec8`) | 29/11/2026 (clôture audit) |
| --- | --- | --- |
| Tests unitaires | — | 4 509 tests |
| Lignes exécutables (`src/`) | 122 366 | 126 376 |
| Lignes couvertes | 60 762 | 64 101 |
| **Couverture des lignes** | **49,66 %** | **50,72 %** |
| Billing | 49,12 % | 49,33 % |
| User | 70,56 % | 72,55 % |
| Ai | 60,56 % | 62,00 % |
| Workspace | 61,76 % | 65,60 % |
| Privacy | 82,64 % | 82,63 % |
| Migration | 75,59 % | 69,19 % |

- L'objectif de **50,00 %** de couverture des lignes fixé par le point **C-050** est **atteint et dépassé** (`50,72 %`, mesuré sous PCOV / PHP 8.2.35 sur l'ensemble de `src/`).
- La référence de non-régression `scripts/coverage-baseline.json` est relevée de `49,66 %` à **`50,72 %`** (`tolerance: 0.05`) afin de verrouiller l'acquis dans le job CI `php-coverage`.
- Pour la suite post-acquisition (optionnel, à valider par L'AGENCE X), un calendrier de maintien et progression ciblée est proposé dans [COVERAGE.md, paragraphe 4](../../developer/COVERAGE.md) : maintien >= 50,72 % immédiat, puis 52,5 % au 31/03/2027 et 55 % au 30/09/2027 (priorité : `Billing` > 55 % et `Presentation`).
