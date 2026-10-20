# Anthropic — Agents Claude (API Claude, Sonnet 5.5), compétences (Skills), Managed Agents

Vérifié le 19/10/2026. Entité contractante : Anthropic, PBC (États-Unis) pour un client hors EEE/Suisse/RU — donc pour L'Agence X ; Anthropic Ireland, Limited pour un client établi dans l'EEE, en Suisse ou au Royaume-Uni. Droit applicable / tribunal : droit de Californie, arbitrage JAMS à San Francisco (hors EEE/Suisse/RU) ; droit irlandais, arbitrage UNCITRAL à Dublin pour l'EEE/Suisse/RU (Commercial Terms, en vigueur 17/06/2025, § J et M.7).

## Ce que Portia lui envoie
Les conversations des Agents Claude (consignes, documents et fichiers des clients, résultats d'outils, pages web lues), les compétences (Skills) publiées chez Anthropic et, pour les Managed Agents, les sessions complètes conservées côté Anthropic. Peut contenir des données personnelles et des documents confidentiels de clients.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) — Commercial Terms of Service | https://www.anthropic.com/legal/commercial-terms | docs/2026-10-19_commercial-terms.html |
| Conditions propres aux services (bêta, modèles « couverts », partenaire de développement) — en vigueur 31/08/2026 | https://www.anthropic.com/legal/service-specific-terms | docs/2026-10-19_service-specific-terms.html |
| Politique d'usage acceptable / interdits (Usage Policy, en vigueur 12/11/2026 — version publiée à l'avance) | https://www.anthropic.com/legal/aup | docs/2026-10-19_aup.html |
| Règles pour les produits ouverts aux mineurs | https://support.claude.com/en/articles/9307344-responsible-use-of-anthropic-s-models-guidelines-for-organizations-serving-minors | docs/2026-10-19_minors-guidelines.html |
| Politique de confidentialité | https://www.anthropic.com/legal/privacy | docs/2026-10-19_privacy.html |
| Accord de traitement des données (DPA, en vigueur 24/02/2025) | https://www.anthropic.com/legal/data-processing-addendum | docs/2026-10-19_dpa.html |
| Liste des sous-traitants ultérieurs | https://www.anthropic.com/subprocessors (redirige vers le trust center, page en JavaScript) | — (lien seul ; liste non lisible sans navigateur) |
| Trust center / page sécurité | https://trust.anthropic.com/ (page en JavaScript, lien seul) | — |
| Certifications et rapports | https://privacy.claude.com/en/articles/10015870-what-certifications-has-anthropic-obtained | docs/2026-10-19_certifications.html |
| Rétention API, ZDR, éligibilité par fonction | https://platform.claude.com/docs/en/manage-claude/api-and-data-retention ; https://privacy.claude.com/en/articles/7996866-how-long-do-you-store-my-organization-s-data | docs/2026-10-19_api-retention.html, docs/2026-10-19_retention-privacy-center.html |
| Résidence des données | https://platform.claude.com/docs/en/manage-claude/data-residency ; https://claude.com/regional-compliance | docs/2026-10-19_data-residency.html, docs/2026-10-19_regional-compliance.html |
| Pays autorisés (Supported Regions Policy) | https://www.anthropic.com/supported-countries | docs/2026-10-19_supported-regions.html |
| Conditions propres à l'IA / aux modèles — model cards, politique de mise à l'échelle responsable | https://www.anthropic.com/system-cards ; https://www.anthropic.com/claude-sonnet-5-5-system-card ; https://www.anthropic.com/responsible-scaling-policy | docs/2026-10-19_system-cards.html, docs/2026-10-19_system-card-sonnet-5-5.pdf, docs/2026-10-19_rsp.html |
| Code de bonnes pratiques GPAI (annonce 21/07/2025) | https://www.anthropic.com/news/eu-code-practice | docs/2026-10-19_eu-code-of-practice.html |
| Engagement de service (SLA) / page de statut | SLA : Non trouvé en public (cherché : Commercial Terms, Service Specific Terms, doc API). Statut : https://status.anthropic.com/ | — |
| Contact DPO / sécurité / signalement d'abus | privacy@anthropic.com ; DPO : dpo@anthropic.com ; avis contractuels : notices@anthropic.com ; failles : politique de divulgation responsable (lien en pied de page anthropic.com) | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non : « Anthropic may not train models on Customer Content from Services ». Exception seulement si le client active lui-même le mode « Development Partner ». | Commercial Terms § B ; Service Specific Terms § E |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Centre de confidentialité (01/07/2026) : entrées et sorties API supprimées sous 30 jours ; jusqu'à 2 ans (scores de sécurité 7 ans) si une conversation est signalée comme contraire à la politique d'usage. La doc API dit que le contenu n'est « pas conservé par défaut », sauf les modèles « couverts » (Fable 5/5.1, Mythos 5/5.1 : 30 jours imposés, même en ZDR). Les deux textes ne disent pas exactement la même chose : retenir 30 jours comme maximum ordinaire. ZDR : sur demande aux ventes, par organisation. Non éligibles au ZDR : Skills (/v1/skills, données gardées selon la règle standard), Managed Agents (sessions gardées jusqu'à suppression), Files API (jusqu'à suppression ou expiration), exécution de code (jusqu'à 30 j), Batch (29 j), connecteur MCP. Éligibles : Messages API, web search, web fetch. | retention-privacy-center ; api-retention ; Service Specific Terms § F |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | API directe : inférence « global » (par défaut) ou « us » (+10 % de prix) ; stockage au repos aux États-Unis seulement (« us » est la seule zone de workspace). Pas de région UE sur l'API directe. Région Europe possible via AWS Bedrock ou Google Vertex (Microsoft Foundry « bientôt »). | data-residency ; regional-compliance |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | SCC 2021 modules 2 et 3, droit et tribunaux irlandais, autorité de contrôle irlandaise ; avenants RU et Suisse. Data Privacy Framework : Non trouvé (cherché : DPA, politique de confidentialité). | DPA § I et Schedule 3 |
| Certifications | ISO 27001:2022, ISO/IEC 42001:2023, SOC 2 Type I et Type II, configuration compatible HIPAA (BAA). Copies des rapports : sur demande via le trust center, ou sur demande écrite du client sous confidentialité (DPA § F.1). | certifications (maj 16/03/2026) ; DPA |
| Chiffrement en transit / au repos | AES-256 minimum au repos, TLS 1.2+ en transit. | DPA, Schedule 2 § E |
| Délai de notification d'une violation de données | Sans retard injustifié et au plus tard 48 heures. | DPA § G.1 |
| À qui appartiennent les résultats générés ? | Au client : il garde ses entrées et possède ses sorties ; Anthropic lui cède ses droits éventuels. | Commercial Terms § B |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Oui : Anthropic défend le client contre une réclamation de tiers selon laquelle l'usage payant autorisé ou ses sorties (y compris les données d'entraînement) violent un droit de propriété intellectuelle. Exclusions : sortie modifiée ou combinée, entrées du client, violation de la politique d'usage, etc. Hors plafond de responsabilité. Pas d'indemnisation pour les services bêta. | Commercial Terms § K.1, K.3, L.3.b ; Service Specific Terms § B |
| Limitation de responsabilité | Plafond = frais payés sur les 12 mois précédents ; dommages indirects exclus. Services bêta : plafond = le plus petit entre 1 000 $ et les frais payés. | Commercial Terms § L.3 ; Service Specific Terms § B |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | Intégration permise : les services peuvent alimenter les produits que le client offre à ses propres clients et utilisateurs. Mais interdit de « resell the Services except as expressly approved by Anthropic » : vendre un produit qui utilise Claude est admis, revendre l'accès à Claude lui-même demande un accord. Le client doit faire respecter la politique d'usage par ses utilisateurs et les prévenir que les faits avancés par les sorties doivent être vérifiés. Côte d'Ivoire et Sénégal sont des pays autorisés. | Commercial Terms § A.1, D.2–D.4 ; supported-regions |
| Âge minimum, contenus interdits, usages à haut risque | Services non destinés aux moins de 18 ans (politique de confidentialité) ; un produit ouvert aux mineurs via l'API doit suivre des règles en plus (vérification d'âge, etc.). Haut risque (santé, droit, finances, emploi, logement…) : une personne qualifiée reste responsable et la personne concernée doit savoir qu'une IA est intervenue. Tout chatbot ou agent public doit dire qu'il est une IA. | aup ; minors-guidelines ; privacy |
| Marquage des contenus générés | Sans objet pour du texte : aucun filigrane ou C2PA annoncé. Obligation contractuelle : signaler à l'utilisateur qu'il parle à une IA ; ne pas présenter de média synthétique politique comme réel. | aup |
| AI Act : statut déclaré, Code GPAI, model cards | Fournisseur de modèles d'IA à usage général ; signataire du Code GPAI (liste de la Commission, maj 07/10/2026 ; annonce 21/07/2025). Fiches système publiées pour chaque modèle, dont Sonnet 5.5 (septembre 2026). | https://digital-strategy.ec.europa.eu/en/policies/contents-code-gpai ; system-cards |
| Spécifique (voix, visages, biométrie, mineurs, santé) | Interdits : reconnaissance faciale, catégorisation biométrique (origine, opinions, orientation…), collecte de données de santé ou biométriques sans permission, suivi de personnes. Santé (PHI) : seulement avec BAA et organisation « HIPAA », fonctions limitées. | aup ; api-retention |

## Points d'attention pour Portia
- **Fonctions utilisées par Portia hors ZDR** : les Skills publiées chez Anthropic, les Managed Agents et la Files API gardent les données jusqu'à suppression. Portia doit supprimer elle-même sessions, fichiers et compétences quand un client part ou le demande.
- **Fonctions bêta** (si Skills, Managed Agents, Files ou exécution de code sont encore marquées bêta dans la doc au moment de l'usage) : aucune indemnisation et responsabilité plafonnée à 1 000 $. À vérifier fonction par fonction avant de promettre une garantie aux clients.
- **Pas de région UE sur l'API directe** : pour un client européen exigeant, passer par AWS Bedrock ou Google Vertex en région Europe.
- **Revente** : la clause « resell … except as expressly approved » mérite une confirmation écrite d'Anthropic, puisque Portia facture des crédits à ses clients. Répercuter dans les conditions Portia : mention « vous parlez à une IA », règles haut risque, interdits biométriques.
- **Modèles « couverts »** (Fable, Mythos) : 30 jours de conservation imposés et revue de sécurité possible, même avec ZDR. Sonnet 5.5 n'en fait pas partie à ce jour.
- **Notification de violation sous 48 h** et objection à un nouveau sous-traitant sous 15 jours : s'abonner aux avis du trust center.
- **Passage par un intermédiaire (OpenRouter)** : le contrat Anthropic lie alors OpenRouter, pas L'Agence X ; Portia n'a ni DPA direct, ni indemnisation à son nom, ni ZDR propre. La doc d'OpenRouter indique qu'en mode « zéro conservation » il retire les points d'accès directs d'Anthropic (Bedrock et Vertex restent) : par défaut, les textes passés par OpenRouter vers Anthropic suivent la rétention standard d'Anthropic (https://openrouter.ai/docs/guides/features/zdr, lu le 19/10/2026). Les conditions Bedrock/Vertex (« Marketplace Services ») sont celles d'AWS ou Google. Voir la fiche `openrouter/`.

## Fichiers du dossier
- docs/2026-10-19_commercial-terms.html — conditions commerciales (propriété, entraînement, revente, indemnisation, responsabilité, droit).
- docs/2026-10-19_service-specific-terms.html — bêta, modèles couverts, Development Partner, places de marché.
- docs/2026-10-19_aup.html — politique d'usage (interdits, haut risque, mention IA).
- docs/2026-10-19_minors-guidelines.html — règles pour les produits ouverts aux mineurs.
- docs/2026-10-19_privacy.html — politique de confidentialité (DPO, âge 18 ans).
- docs/2026-10-19_dpa.html — DPA (48 h, SCC, chiffrement, sous-traitants, audits).
- docs/2026-10-19_certifications.html — liste des certifications.
- docs/2026-10-19_api-retention.html — rétention API, ZDR, tableau d'éligibilité par fonction.
- docs/2026-10-19_retention-privacy-center.html — durées de conservation (30 j, 2 ans, 7 ans).
- docs/2026-10-19_data-residency.html — inference_geo, workspace geo, prix US.
- docs/2026-10-19_regional-compliance.html — régions via Bedrock, Vertex, Foundry.
- docs/2026-10-19_supported-regions.html — pays autorisés (Côte d'Ivoire et Sénégal inclus).
- docs/2026-10-19_system-cards.html — index des fiches système.
- docs/2026-10-19_system-card-sonnet-5-5.pdf — fiche système de Claude Sonnet 5.5 (PDF officiel, 13 Mo).
- docs/2026-10-19_rsp.html — politique de mise à l'échelle responsable.
- docs/2026-10-19_eu-code-of-practice.html — annonce de signature du Code GPAI.
