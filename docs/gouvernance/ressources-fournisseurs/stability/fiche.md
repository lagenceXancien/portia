# Stability AI — génération d'images (Stable Diffusion 3 via l'API)

Vérifié le 19/10/2026. Entité contractante : pour un client au Royaume-Uni, dans l'UE ou en Suisse, Stability AI Ltd (Londres, Angleterre) ; ailleurs (donc L'Agence X en Côte d'Ivoire / Sénégal), Stability AI US Services Corporation (Delaware, Los Angeles). Droit applicable / tribunal : droit de Californie, tribunaux de Los Angeles ; arbitrage obligatoire seulement pour les clients des États-Unis et du Canada ([conditions §1, §13](https://stability.ai/2025-terms-of-service)).

## Ce que Portia lui envoie
Les prompts de génération d'images et les paramètres ; Portia appelle `v2beta/stable-image/generate/sd3` (`src/Ai/Infrastructure/Services/StabilityAi/`).

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | Conditions de service 2025 (en vigueur au 31/07/2025, couvrent l'API) : https://stability.ai/2025-terms-of-service — page de la plateforme développeur : https://platform.stability.ai/legal/terms-of-service (rendue en JavaScript) | `docs/2026-10-19_conditions-service-2025.html` |
| Politique d'usage acceptable / interdits | https://stability.ai/use-policy (en vigueur au 30/09/2026) | `docs/2026-10-19_politique-usage-acceptable.html` |
| Politique de confidentialité | https://stability.ai/privacypolicy (en vigueur au 30/09/2026) | `docs/2026-10-19_politique-confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | Non trouvé (cherché : site, trust center, recherche web). À demander (legal@stability.ai). | — |
| Liste des sous-traitants ultérieurs | Trust center, onglet « Subprocessors » (Thorn, Cinder, AWS, OpenRouter pour l'option « AI Enhance Prompt ») : https://trust.stability.ai | Lien seul |
| Trust center / page sécurité | https://trust.stability.ai (Vanta) ; contact security@stability.ai ; programme de divulgation de vulnérabilités | Lien seul (page JavaScript) |
| Certifications et rapports | SOC 2 Type 2 ; rapports SOC 2 et SOC 3, synthèse de pentest 2025 : « Request access » au trust center | Lien seul |
| Conditions propres à l'IA / aux modèles, licences | Licences des modèles ouverts (communautaire gratuite sous un seuil de chiffre d'affaires, entreprise au-delà) : https://stability.ai/license — concernent l'auto-hébergement des modèles, pas l'API ; fiches modèles au trust center | `docs/2026-10-19_licence-stability-ai.html` |
| Engagement de service (SLA) / page de statut | Non trouvé (cherché : conditions, trust center) | — |
| Contact DPO / sécurité / signalement d'abus | security@stability.ai ; legal@stability.ai ; Stability AI US Services Corporation c/o Legal, 10250 Constellation Blvd., Suite 2300, Los Angeles, CA 90067 | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Oui par défaut : Stability peut utiliser entrées et sorties pour améliorer ses services et entraîner ses modèles ; on peut se retirer dans les réglages du compte. | [Conditions §4c](https://stability.ai/2025-terms-of-service) ; [Confidentialité](https://stability.ai/privacypolicy) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | « Aussi longtemps que raisonnablement nécessaire », tant que le compte est actif. Durée chiffrée pour l'API et option zéro conservation : Non trouvé. | [Confidentialité](https://stability.ai/privacypolicy) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Serveurs aux États-Unis (AWS). Région UE : Non trouvé. | [Confidentialité §5](https://stability.ai/privacypolicy) ; [Trust center](https://trust.stability.ai) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | SCC (et équivalents UK et Suisse) pour les transferts. DPF : Non trouvé. | [Confidentialité §5](https://stability.ai/privacypolicy) |
| Certifications (SOC 2 type II, ISO 27001/27017/27018/27701, ISO 42001, autres) | SOC 2 Type 2 (rapport sur demande). ISO : Non trouvé. | [Trust center](https://trust.stability.ai) |
| Chiffrement en transit / au repos | Contrôle « Data encryption utilized » au trust center ; détail : Non trouvé. | [Trust center](https://trust.stability.ai) |
| Délai de notification d'une violation de données | Non trouvé (pas de DPA public) | — |
| À qui appartiennent les résultats générés ? | Au client : Stability lui cède ses droits éventuels sur les sorties. | [Conditions §4a](https://stability.ai/2025-terms-of-service) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Aucune pour le client ; c'est le client qui indemnise Stability (y compris pour les contenus générés). | [Conditions](https://stability.ai/2025-terms-of-service) |
| Limitation de responsabilité | Le plus élevé de 100 USD ou des sommes payées sur les **6** derniers mois. | [Conditions](https://stability.ai/2025-terms-of-service) |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | Le client est responsable des entrées de ses utilisateurs finaux passant par son compte, ce qui suppose l'intégration. Mais la revente des services est interdite « sauf accord exprès de Stability », et l'achat ou la cession de clés API à des tiers aussi. Demander un accord écrit. | [Conditions §3-4](https://stability.ai/2025-terms-of-service) |
| Âge minimum, contenus interdits, usages à haut risque | 18 ans. Interdits : abus sur mineurs, usurpation d'identité sans consentement, bases de reconnaissance faciale, catégorisation biométrique, désinformation électorale, conseils médicaux sans relecture par un professionnel, faire passer une sortie pour humaine. | [Conditions §2a](https://stability.ai/2025-terms-of-service) ; [Usage acceptable](https://stability.ai/use-policy) |
| Marquage des contenus générés (filigrane, C2PA, métadonnées) | Non confirmé sur une page officielle actuelle (une source tierce de 2024 citait des « Content Credentials » C2PA sur l'API). La politique d'usage impose d'indiquer quand une sortie est générée par IA. | [Usage acceptable](https://stability.ai/use-policy) |
| AI Act : statut déclaré, signataire du Code de bonnes pratiques GPAI, documentation des modèles (model cards) | Fiches modèles au trust center ; politique d'usage alignée sur les pratiques interdites de l'AI Act. Signataire du Code GPAI : Non trouvé. | [Trust center](https://trust.stability.ai) |
| Spécifique (voix, visages, données biométriques, mineurs, données de santé…) | Interdits biométriques (voir ci-dessus) ; filtrage des données d'entraînement par Thorn contre les abus sur mineurs. | [Usage acceptable](https://stability.ai/use-policy) ; [Trust center](https://trust.stability.ai) |

## Points d'attention pour Portia
- **Revente non autorisée par défaut** : les conditions interdisent de revendre les services sans accord. Demander un accord écrit (ou un contrat entreprise).
- **Entraînement activé par défaut** : désactiver l'option dans les réglages du compte Stability.
- **Pas de DPA public** : à obtenir avant d'envoyer des données personnelles de clients européens (prompts contenant des noms, etc.).
- **Responsabilité très limitée** (100 USD ou 6 mois de paiements) et aucune garantie droits d'auteur.
- Selon le contrat, l'entité qui signe change (Ltd au Royaume-Uni pour un client UE) : vérifier laquelle figure sur le compte.

## Fichiers du dossier
- `docs/2026-10-19_conditions-service-2025.html` — conditions de service 2025 (couvrent l'API).
- `docs/2026-10-19_politique-usage-acceptable.html` — politique d'usage acceptable (30/09/2026).
- `docs/2026-10-19_politique-confidentialite.html` — politique de confidentialité (30/09/2026).
- `docs/2026-10-19_licence-stability-ai.html` — page des licences des modèles (auto-hébergement).
