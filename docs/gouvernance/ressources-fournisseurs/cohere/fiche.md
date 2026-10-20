# Cohere — modèles de texte (Command) en direct et reclassement de résultats (Rerank) via OpenRouter

Vérifié le 19/10/2026. Entité contractante : Cohere Inc., 171 John Street, Suite 200, Toronto, Ontario (Canada). Droit applicable / tribunal : droit de l'Ontario et droit fédéral canadien, tribunaux de Toronto ([contrat SaaS](https://cohere.com/saas-agreement), MAJ 08/04/2025).

## Ce que Portia lui envoie
En direct (`api.cohere.com/v2`, `src/Ai/Infrastructure/Services/Cohere/`) : les conversations et documents des utilisateurs si un modèle Command est activé. Via OpenRouter (`openrouter/cohere/rerank-*` dans `config/registry/base.json`) : des extraits de documents de la base de connaissances à reclasser. Dans ce second cas, le contrat de Portia est avec OpenRouter, qui transmet à Cohere (voir le dossier `openrouter/`).

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | Contrat SaaS (MAJ 08/04/2025) : https://cohere.com/saas-agreement — conditions d'utilisation du site (MAJ 07/09/2022) : https://cohere.com/terms-of-use | `docs/2026-10-19_contrat-saas.html`, `docs/2026-10-19_conditions-utilisation-site-2022.html` |
| Politique d'usage acceptable / interdits | https://docs.cohere.com/docs/usage-policy | `docs/2026-10-19_politique-usage.html` |
| Politique de confidentialité | https://cohere.com/privacy | `docs/2026-10-19_politique-confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | DPA « multi-juridictions » non publié : à demander via le trust center après signature d'un accord de confidentialité (NDA). Le contrat SaaS ne renvoie à aucun DPA. | Lien seul : https://trustcenter.cohere.com |
| Liste des sous-traitants ultérieurs | https://trustcenter.cohere.com/subprocessors (Google Cloud, Sentry, Vercel… tous aux États-Unis) | Inclus dans `docs/2026-10-19_trust-center.html` |
| Trust center / page sécurité | https://trustcenter.cohere.com ; engagements données entreprise : https://cohere.com/enterprise-data-commitments | `docs/2026-10-19_trust-center.html`, `docs/2026-10-19_engagements-donnees-entreprise.html` |
| Certifications et rapports | SOC 2 Type II (annuel, sur demande avec NDA), ISO 27001, ISO 42001, Cyber Essentials UK ; rapports de pentest sur demande | Lien seul |
| Conditions propres à l'IA / aux modèles, licences | Contrat SaaS (« Copyright Assurance ») ; FAQ AI Act / Code GPAI téléchargeable au trust center | — |
| Engagement de service (SLA) / page de statut | Non trouvé (cherché : contrat SaaS, trust center) | — |
| Contact DPO / sécurité / signalement d'abus | Adresse de contact au trust center ; support@cohere.com (demande de zéro conservation) | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Oui par défaut sur la plateforme SaaS : le contrat donne à Cohere une licence irrévocable pour utiliser les données d'API afin d'améliorer ses offres. Retrait possible dans « Settings > Data Controls » (au niveau de l'organisation). Données personnelles courantes retirées avant tout entraînement. | [Contrat SaaS](https://cohere.com/saas-agreement) ; [Engagements données](https://cohere.com/enterprise-data-commitments) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Prompts et réponses journalisés effacés après 30 jours (sauf obligation légale ou abus signalé). Zéro conservation : accordée au cas par cas après examen, sur demande. Après résiliation, Cohere n'est pas obligé d'effacer les données d'API. | [Engagements données](https://cohere.com/enterprise-data-commitments) ; [Contrat SaaS](https://cohere.com/saas-agreement) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Google Cloud, US-Central (États-Unis) ; Cohere déclare ne pas utiliser de serveurs hors des États-Unis. Région UE : non (sauf déploiement privé ou via un cloud tiers). | [Trust center](https://trustcenter.cohere.com) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | Analyse d'impact des transferts au trust center ; SCC et DPF : Non trouvé en public (dans le DPA sous NDA). | [Trust center](https://trustcenter.cohere.com) |
| Certifications (SOC 2 type II, ISO 27001/27017/27018/27701, ISO 42001, autres) | SOC 2 Type II, ISO 27001, ISO 42001, Cyber Essentials (UK). 27017, 27018, 27701 : non mentionnés. | [Trust center](https://trustcenter.cohere.com) |
| Chiffrement en transit / au repos | Oui, en transit et au repos (politique de chiffrement et de gestion des clés). | [Trust center](https://trustcenter.cohere.com) |
| Délai de notification d'une violation de données | Aucune obligation dans le contrat SaaS public ; dans le DPA (sous NDA) : Non trouvé. | [Contrat SaaS](https://cohere.com/saas-agreement) |
| À qui appartiennent les résultats générés ? | Le contrat ne cède pas expressément les sorties ; le client garde la propriété de ses « Customer Data ». Interdit d'utiliser les sorties pour un produit concurrent. | [Contrat SaaS](https://cohere.com/saas-agreement) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Oui : indemnisation si le service viole un droit de propriété intellectuelle, et « Copyright Assurance » pour les sorties (paiement du jugement ou de la transaction), hors plafond. Rien pour les services bêta. | [Contrat SaaS](https://cohere.com/saas-agreement) |
| Limitation de responsabilité | Sommes payées sur les 12 mois précédents (1 000 USD pour les services bêta). | [Contrat SaaS](https://cohere.com/saas-agreement) |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | **Non en l'état** : licence non sous-licenciable et non cessible ; l'API peut être intégrée dans nos produits pour un usage interne, mais pas mise à disposition de personnes autres que nos employés et prestataires. Il faut un contrat spécifique. | [Contrat SaaS](https://cohere.com/saas-agreement) |
| Âge minimum, contenus interdits, usages à haut risque | Majorité légale. Interdits et usages encadrés : voir politique d'usage. Pas de données de santé sur le SaaS (BAA seulement pour les modèles sur mesure). Interdiction d'envoyer des « Prohibited Data ». | [Usage](https://docs.cohere.com/docs/usage-policy) ; [Trust center](https://trustcenter.cohere.com) |
| Marquage des contenus générés (filigrane, C2PA, métadonnées) | Sans objet pour du texte ; rien trouvé. | — |
| AI Act : statut déclaré, signataire du Code de bonnes pratiques GPAI, documentation des modèles (model cards) | FAQ « EU AI Act / Code GPAI » téléchargeable au trust center. Statut de signataire : Non trouvé (à vérifier sur la liste officielle de la Commission). | [Trust center](https://trustcenter.cohere.com) |
| Spécifique (voix, visages, données biométriques, mineurs, données de santé…) | Pas de données de santé sur le SaaS ; pas de données personnelles autres que les contacts professionnels sans accord séparé. | [Contrat SaaS](https://cohere.com/saas-agreement) |

## Points d'attention pour Portia
- **En direct, le contrat SaaS standard ne permet pas la revente** et interdit d'envoyer des données personnelles sans accord séparé. Si un modèle Command est activé en direct pour les clients, il faut un contrat négocié avec Cohere ; sinon, passer par OpenRouter ou couper l'accès direct.
- **Entraînement activé par défaut** : désactiver « Data Controls » sur le compte Cohere.
- **Rerank via OpenRouter** : les extraits de la base de connaissances (documents clients) partent chez Cohere aux États-Unis ; vérifier la fiche OpenRouter et les réglages de confidentialité OpenRouter.
- **DPA uniquement sous NDA** : à demander si des clients européens utilisent ces fonctions.
- Point fort : « Copyright Assurance » hors plafond.

## Fichiers du dossier
- `docs/2026-10-19_contrat-saas.html` — contrat SaaS Cohere (MAJ 08/04/2025).
- `docs/2026-10-19_conditions-utilisation-site-2022.html` — conditions d'utilisation générales (2022).
- `docs/2026-10-19_politique-usage.html` — politique d'usage.
- `docs/2026-10-19_politique-confidentialite.html` — politique de confidentialité.
- `docs/2026-10-19_engagements-donnees-entreprise.html` — engagements sur les données (30 jours, opt-out, zéro conservation).
- `docs/2026-10-19_trust-center.html` — copie du trust center (certifications, sous-traitants, hébergement).
