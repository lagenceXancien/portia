# GitHub — hébergement du code source de Portia (dépôts privés)

Vérifié le 19/10/2026. Entité contractante : **GitHub, Inc.**, San Francisco (États-Unis) (filiale de Microsoft). Droit applicable / tribunal : **droit fédéral américain et droit de Californie, tribunaux de San Francisco** ([GitHub Terms of Service, « Governing Law »](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service), en vigueur au 27/04/2026). Une organisation payante achetée directement relève du [GitHub Customer Agreement](https://github.com/customer-terms) ; une organisation gratuite relève des [Corporate Terms of Service](https://docs.github.com/en/site-policy/github-terms/github-corporate-terms-of-service).

## Ce que Portia lui envoie
Le **code source** de Portia et son historique (dépôts privés de L'Agence X), les tickets et revues éventuels. Normalement **aucune donnée de client** : pas de base de données, pas de `.env`, pas de clés dans les dépôts (à garantir). Si Copilot ou des fonctions IA de GitHub sont utilisés, les extraits de code envoyés au modèle.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | [GitHub Terms of Service](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service) ; [Corporate Terms of Service](https://docs.github.com/en/site-policy/github-terms/github-corporate-terms-of-service) ; [Customer Agreement (index)](https://github.com/customer-terms) | `docs/2026-10-19_conditions-github.html`, `docs/2026-10-19_conditions-entreprise-corporate.html`, `docs/2026-10-19_customer-agreement.html` |
| Politique d'usage acceptable / interdits | [GitHub Acceptable Use Policies](https://docs.github.com/en/site-policy/acceptable-use-policies/github-acceptable-use-policies) | `docs/2026-10-19_usage-acceptable.html` |
| Politique de confidentialité | [GitHub General Privacy Statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement) | `docs/2026-10-19_confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | [GitHub Data Protection Agreement](https://github.com/customer-terms/github-data-protection-agreement) (version octobre 2025) — s'applique à Enterprise Cloud, Enterprise, **Team** et Copilot | lien seul (la page renvoie une erreur 500 au téléchargement direct) |
| Liste des sous-traitants ultérieurs | [GitHub Subprocessors](https://docs.github.com/en/site-policy/privacy-policies/github-subprocessors) | `docs/2026-10-19_sous-traitants.html` |
| Trust center / page sécurité | [github.com/security](https://github.com/security) | `docs/2026-10-19_securite.html` |
| Certifications et rapports | SOC 1 Type 2, SOC 2 Type 2, ISO 27001 (annexe II du DPA) — rapports **sur demande** (clients payants) | lien seul |
| Conditions propres à l'IA / aux modèles, licences | Section J « AI Features, Training, and Your Data » des Terms ; [Terms for Additional Products and Features](https://docs.github.com/en/site-policy/github-terms/github-terms-for-additional-products-and-features) (Copilot, Actions…) ; [Copilot Product Specific Terms](https://github.com/customer-terms/github-copilot-product-specific-terms) (archivées depuis le 05/03/2026, remplacées par les [Generative AI Services Terms](https://github.com/customer-terms/github-generative-ai-services-terms)) | `docs/2026-10-19_produits-additionnels-copilot.html` |
| Engagement de service (SLA) / page de statut | SLA seulement pour les offres Enterprise : [Online Services SLA](https://github.com/customer-terms/github-online-services-sla) ; [githubstatus.com](https://www.githubstatus.com/) | lien seul |
| Contact DPO / sécurité / signalement d'abus | Contacts dans le Privacy Statement ; bug bounty et divulgation via [github.com/security](https://github.com/security) | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Code des dépôts privés : confidentiel, le personnel GitHub n'y accède que dans les cas listés (section E). **Entrées / sorties des fonctions IA (Copilot) avec une licence individuelle : utilisables pour l'entraînement sauf désactivation dans les réglages** ; sous Customer Agreement, cette clause ne s'applique pas. | [Terms, sections E et J.3](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Tant que le dépôt existe. En fin de contrat (DPA) : suppression ou restitution au choix, selon la politique de conservation, sans délai chiffré. | [DPA §8](https://github.com/customer-terms/github-data-protection-agreement) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | États-Unis et autres pays. Si un service stocke les données dans une région choisie, GitHub respecte ce choix (offres Enterprise) ; sinon pas de choix. | [DPA §7](https://github.com/customer-terms/github-data-protection-agreement) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | Data Privacy Framework (UE, R.-U., Suisse) et SCC. | [DPA §7.B](https://github.com/customer-terms/github-data-protection-agreement) |
| Certifications | SOC 1 Type 2, SOC 2 Type 2, ISO 27001. | [DPA annexe II](https://github.com/customer-terms/github-data-protection-agreement) |
| Chiffrement en transit / au repos | Décrit dans les mesures de sécurité du DPA (annexe II) et sur [github.com/security](https://github.com/security). | idem |
| Délai de notification d'une violation de données | « Sans retard injustifié », pas de délai en heures. | [DPA §6.A](https://github.com/customer-terms/github-data-protection-agreement) |
| À qui appartiennent les résultats générés ? | GitHub ne revendique pas la propriété des entrées ni des sorties IA ; le contenu reste à l'auteur. | [Terms, sections D et J.2](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Pour Copilot : la défense contre les réclamations de tiers s'applique seulement si le contrat principal (Customer Agreement) la prévoit, et sous réserve des filtres et « mesures d'atténuation requises ». Rien de prévu dans les Terms gratuits / individuels. | [Copilot Product Specific Terms §3–5](https://github.com/customer-terms/github-copilot-product-specific-terms) |
| Limitation de responsabilité | Terms : responsabilité exclue / limitée (section P). | [Terms, section P](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service) |
| A-t-on le droit d'intégrer le service et de le revendre ? Répercuter ses règles ? | Sans objet : outil interne de développement. | — |
| Âge minimum, contenus interdits, usages à haut risque | 13 ans minimum ; AUP (logiciels malveillants actifs, harcèlement, etc.). | [AUP](https://docs.github.com/en/site-policy/acceptable-use-policies/github-acceptable-use-policies) |
| Marquage des contenus générés | Sans objet. | — |
| AI Act | Sans objet pour l'hébergement de code. | — |
| Spécifique | Le DPA ne couvre clairement que les offres payantes (Team, Enterprise, Copilot) ; pour une organisation gratuite, voir les Corporate Terms. | [Customer terms](https://github.com/customer-terms) |

## Points d'attention pour Portia
- **Vérifier le forfait des organisations GitHub de L'Agence X** : Team ou Enterprise pour bénéficier du DPA et des rapports SOC ; sinon les Corporate Terms.
- **Copilot en licence individuelle** : désactiver l'usage des entrées/sorties pour l'entraînement dans les réglages de chaque compte, ou passer en Copilot Business.
- Garder les dépôts **sans secrets ni données clients** (activer la détection de secrets / push protection) ; aucun dump ni `.env` versionné.
- Copilot en une ligne : sous contrat entreprise, les prompts ne servent qu'à produire les suggestions ; en licence individuelle, désactiver l'entraînement.

## Fichiers du dossier
- `docs/2026-10-19_conditions-github.html` — GitHub Terms of Service (droit californien, sections E et J).
- `docs/2026-10-19_conditions-entreprise-corporate.html` — Corporate Terms of Service (organisations).
- `docs/2026-10-19_customer-agreement.html` — index du GitHub Customer Agreement et documents liés.
- `docs/2026-10-19_produits-additionnels-copilot.html` — conditions des produits additionnels (Copilot, Actions…).
- `docs/2026-10-19_confidentialite.html` — General Privacy Statement.
- `docs/2026-10-19_sous-traitants.html` — liste des sous-traitants.
- `docs/2026-10-19_usage-acceptable.html` — Acceptable Use Policies.
- `docs/2026-10-19_securite.html` — page sécurité.
