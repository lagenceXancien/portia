# Services annexes — avatars (Gravatar), taux de change (currencyapi.com), géolocalisation IP (freeipapi.com), drapeaux (flagcdn.com)

Vérifié le 19/10/2026. Quatre petits services appelés par Portia, sans contrat signé : leurs conditions publiques s'appliquent par simple usage. Ce que Portia leur envoie a été relevé dans le code (chemins indiqués).

## Vue d'ensemble
| Service | Entité, pays, droit | Qui l'appelle | Ce que Portia lui envoie | Conditions et confidentialité |
|---|---|---|---|---|
| **Gravatar** (avatars) | Automattic Inc. (États-Unis) ; Aut O'Mattic Ltd (Irlande) pour les « pays désignés » (UE) | **Le navigateur de chaque visiteur** qui affiche un avatar | URL `https://www.gravatar.com/avatar/<md5 de l'identifiant interne de l'utilisateur>?d=blank` (`src/Presentation/Resources/Api/UserResource.php` et 7 autres). Gravatar reçoit l'**adresse IP et le navigateur du visiteur** et un hachage. **Pas l'e-mail** : le hachage porte sur l'identifiant, donc Gravatar ne peut jamais retrouver une vraie photo et renvoie une image vide. | [Conditions (WordPress.com / Automattic)](https://wordpress.com/tos/) ; [Confidentialité Automattic (couvre gravatar.com)](https://automattic.com/privacy/) ; [Documentation Gravatar](https://docs.gravatar.com/) |
| **currencyapi.com** (taux de change) | Everapi GmbH, Getreidegasse 22, A-2284 Untersiebenbrunn, **Autriche** ; droit autrichien, tribunaux du siège | **Le serveur Portia** (`src/Billing/Infrastructure/Currency/RateProviders/CurrencyApi/CurrencyApi.php`), avec la clé d'API en en-tête | Seulement des **codes de devise** (et la clé d'API). **Aucune donnée personnelle**. Serveurs en Allemagne, accès via Cloudflare ; certains prestataires aux États-Unis. | [Terms of Service](https://currencyapi.com/terms-of-service/) ; [Privacy Policy](https://currencyapi.com/privacy-policy/) (mise à jour 18/10/2026) ; [Imprint](https://currencyapi.com/imprint/) |
| **freeipapi.com** (géolocalisation IP) | FreeIPAPI, Allemagne ; **droit allemand**, tribunaux allemands | 1) **Le serveur Portia** à l'inscription et à la connexion SSO (`src/Shared/Infrastructure/IpService.php`, appelé par `SignupRequestHandler` et `AuthCallbackRequestHandler`) ; 2) **le navigateur** sur la page compte et la fiche utilisateur de l'admin (`resources/assets/js/ip.js`) | L'**adresse IP de l'utilisateur** (donnée personnelle) dans l'URL `https://free.freeipapi.com/api/json/<ip>`. Portia garde le pays et la ville. Côté navigateur, FreeIPAPI reçoit aussi l'IP de la personne qui regarde la page. FreeIPAPI tient des **journaux de requêtes** (« monitoring, performance and debugging »). Offre gratuite autorisée en usage commercial, limite 60 requêtes/minute, pas de garantie de disponibilité. | [Terms of Use](https://freeipapi.com/terms) (02/07/2025) ; [Privacy Policy](https://freeipapi.com/privacy) |
| **flagcdn.com** (drapeaux) | Flagpedia.net ; **droit tchèque**, tribunaux de la République tchèque ; hébergé chez Cloudflare | **Le navigateur** (profil, fiche admin, choix des voix : `resources/views/...`) | URL d'une image `https://flagcdn.com/<code pays>.svg` ; Flagpedia/Cloudflare reçoivent l'**IP du visiteur** et la page d'origine. Le code pays affiché peut révéler le pays de l'utilisateur consulté. | [Terms of Use](https://flagpedia.net/terms) ; [Privacy Policy](https://flagpedia.net/privacy-policy) ; [flagcdn.com](https://flagcdn.com/) |

## Réponses rapides (communes)
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner des modèles ? | Non trouvé pour les quatre (cherché : conditions et politiques ci-dessus). Sans objet en pratique (pas de contenu envoyé). | — |
| Combien de temps gardent-ils les données ? | Formules générales « aussi longtemps que nécessaire » (FreeIPAPI, Everapi, Automattic) ; Flagpedia ne parle que des comptes de son jeu-quiz. Aucune durée chiffrée pour les journaux d'appels. | politiques ci-dessus |
| Où sont traitées les données ? | Gravatar : États-Unis (Automattic). currencyapi : Allemagne + Cloudflare. FreeIPAPI : Allemagne (points d'accès aussi aux États-Unis, Singapour, Australie). flagcdn : Cloudflare (mondial). | idem |
| DPA / sous-traitance | Aucun DPA proposé. Ces services agissent comme **responsables indépendants** des journaux qu'ils tiennent. | — |
| Certifications | Aucune trouvée. | — |
| Limitation de responsabilité | Services fournis « en l'état », sans garantie de disponibilité (FreeIPAPI le dit explicitement). | [FreeIPAPI Terms](https://freeipapi.com/terms) |
| AI Act, marquage, contenus | Sans objet. | — |

## Points d'attention pour Portia
- **Gravatar ne sert à rien tel qu'il est codé** (hachage de l'identifiant, pas de l'e-mail, avec `d=blank`) mais transmet l'IP de chaque visiteur à Automattic aux États-Unis. Le plus simple : afficher des initiales locales et supprimer l'appel, ou au minimum le citer dans la politique de confidentialité.
- **freeipapi reçoit des adresses IP** (donnée personnelle) d'un service gratuit sans DPA : le mentionner dans la politique de confidentialité, ou remplacer par une base locale (fichier GeoLite2 / DB-IP lite sur le serveur) pour ne plus rien envoyer.
- **flagcdn** : copier les drapeaux SVG dans les fichiers statiques de Portia supprime l'appel externe et le transfert d'IP, pour un coût nul.
- **currencyapi** : aucune donnée personnelle ; garder la clé d'API hors du code (elle est dans les options admin). Seul risque : panne ou fin du service, sans engagement.
- Ces quatre appels doivent figurer dans la liste des destinataires de notre politique de confidentialité et dans la bannière/registre si l'on garde les appels côté navigateur.

## Fichiers du dossier
- `docs/2026-10-19_gravatar-conditions.html` — conditions d'utilisation Automattic / WordPress.com (couvrent Gravatar).
- `docs/2026-10-19_automattic-confidentialite.html` — politique de confidentialité Automattic (couvre gravatar.com).
- `docs/2026-10-19_gravatar-api.html` — page développeurs Gravatar.
- `docs/2026-10-19_currencyapi-tos.html` — conditions currencyapi.com (droit autrichien).
- `docs/2026-10-19_currencyapi-privacy-policy.html` — confidentialité currencyapi.com (serveurs en Allemagne).
- `docs/2026-10-19_currencyapi-imprint.html` — mentions légales Everapi GmbH.
- `docs/2026-10-19_currencyapi-accueil.html` — page d'accueil (offre, prix).
- `docs/2026-10-19_freeipapi-conditions.html` — conditions FreeIPAPI (droit allemand, usage commercial gratuit).
- `docs/2026-10-19_freeipapi-confidentialite.html` — confidentialité FreeIPAPI (journaux de requêtes).
- `docs/2026-10-19_freeipapi-accueil.html` — page d'accueil (limite 60 requêtes/minute, points d'accès).
- `docs/2026-10-19_flagcdn-accueil.html` — page flagcdn.com (service gratuit de Flagpedia, hébergé chez Cloudflare).
- `docs/2026-10-19_flagpedia-accueil.html` — page d'accueil Flagpedia.
- `docs/2026-10-19_flagpedia-conditions.html` — conditions Flagpedia (droit tchèque).
- `docs/2026-10-19_flagpedia-confidentialite.html` — confidentialité Flagpedia.
