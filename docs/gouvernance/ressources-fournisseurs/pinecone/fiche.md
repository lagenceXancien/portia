# Pinecone — base de connaissances (Pinecone Assistant)

Vérifié le 19/10/2026. Entité contractante : Pinecone Systems, Inc., société du Delaware (États-Unis), bureaux à New York. Droit applicable / tribunal : droit de l'État de New York, tribunaux de New York (contrat MSA du 23/02/2026) ; clauses types UE sous droit irlandais.

## Ce que Portia lui envoie
Portia utilise **Pinecone Assistant** (API `/assistant/…`, région `eu` dans la configuration) : elle téléverse les **fichiers complets** des documents clients et SharePoint ; Pinecone les découpe, calcule les embeddings et les stocke. À chaque question, Portia envoie la requête de l'utilisateur à l'API « context » et reçoit des extraits.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | https://www.pinecone.io/legal/master-subscription-agreement/ (23/02/2026) ; conditions complémentaires : https://www.pinecone.io/legal/supplemental-terms/ | docs/2026-10-19_contrat-msa.html, docs/2026-10-19_conditions-supplementaires.html |
| Politique d'usage acceptable / interdits | https://www.pinecone.io/legal/acceptable-use-policy/ | docs/2026-10-19_aup.html |
| Politique de confidentialité | https://www.pinecone.io/privacy/ | docs/2026-10-19_confidentialite.html |
| Accord de traitement des données (DPA / avenant RGPD) | https://www.pinecone.io/legal/data-processing-addendum/ (24/05/2024) | docs/2026-10-19_dpa.html |
| Liste des sous-traitants ultérieurs | https://www.pinecone.io/legal/subprocessors/ → redirige vers le trust center (liste partielle visible : Salesforce, Microsoft Azure, AWS, Pylon, Confluent ; Google listé ailleurs sur la page) | voir trust center |
| Trust center / page sécurité | https://security.pinecone.io/ ; https://www.pinecone.io/security/ ; mesures de sécurité : https://www.pinecone.io/legal/security-measures.pdf | docs/2026-10-19_trust-center.html, docs/2026-10-19_page-securite.html, docs/2026-10-19_mesures-securite.pdf |
| Certifications et rapports | SOC 2 Type II (audit 2025), ISO/IEC 27001:2022, rapport HIPAA, test d'intrusion, CAIQ : « Get access » sur le trust center | — |
| Conditions propres à l'IA / aux modèles, licences | AI Services Addendum (22/01/2025) : https://www.pinecone.io/legal/2025.1_Pinecone%20AI%20Services%20Addendum.pdf | docs/2026-10-19_avenant-services-ia.pdf |
| Engagement de service (SLA) / page de statut | Support : https://www.pinecone.io/legal/support-policy/ ; SLA base de données : https://www.pinecone.io/legal/24.08.29_Pinecone%20Database%20Service%20Level%20Addendum.pdf ; statut : https://status.pinecone.io | docs/2026-10-19_support-policy.html, docs/2026-10-19_sla-base-de-donnees.pdf |
| Contact DPO / sécurité / signalement d'abus | privacy@pinecone.io (objections sous-traitants, vie privée) | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non : Pinecone s'engage à ne pas utiliser les données client pour entraîner un modèle proposé à d'autres clients. Mais les « Usage Data » (requêtes des utilisateurs finaux, hors résultats) peuvent servir à améliorer les produits. | Avenant IA §5 ; MSA §8.2 |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Fichiers gardés jusqu'à suppression par nous (suppression définitive, asynchrone). Fin de contrat : 30 jours pour récupérer, puis suppression sans délai chiffré ; certificat sur demande. Pas d'option ZDR trouvée. | MSA §13.4-13.5 ; DPA ; https://docs.pinecone.io/guides/assistant/manage-files |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Région `us` ou `eu` choisie à la création de l'assistant, non modifiable. Lieu physique de la région `eu` : non trouvé (cherché : docs Assistant, architecture, trust center). Le DPA précise que le choix de région n'empêche pas un traitement ailleurs par Pinecone ou ses sous-traitants. Repasser de l'offre Standard à Starter **supprime** les assistants `eu`. | DPA ; https://docs.pinecone.io/admin/billing/standard-trial |
| Transferts hors UE : SCC, DPF ? | SCC modules 2 et 3 (droit irlandais), avenant UK, adaptation suisse. DPF : possible à l'avenir, certification actuelle non affirmée. | DPA |
| Certifications | SOC 2 Type II, ISO/IEC 27001:2022, HIPAA (BAA sur demande, **Assistant hors BAA**), RGPD/CCPA. ISO 42001 : non trouvé. | Trust center ; avenant IA §7 |
| Chiffrement en transit / au repos | TLS 1.2 ; AES-256 au repos ; clés gérées par le client (CMEK) possibles. | Page sécurité |
| Délai de notification d'une violation de données | « Sans retard injustifié », sans délai chiffré. | DPA |
| À qui appartiennent les résultats générés ? | Au client (les sorties sont des « Customer Data », droits cédés au client). | Avenant IA §4 |
| Garantie / indemnisation droits d'auteur | Indemnisation brevets/droits d'auteur US pour le service ; **pas pour les sorties de l'IA**. | MSA §15 ; avenant IA §7(d) |
| Limitation de responsabilité | Plafond = montants payés sur les 12 derniers mois ; 100 $ pour les offres en préversion ou d'essai. | MSA §12, §16 |
| Droit d'intégrer et de revendre ? Répercuter ses règles ? | MSA : usage interne ; interdiction de « revendre ou mettre à disposition » le service à un tiers sans accord écrit séparé. Nous devons faire respecter l'AUP et l'avenant IA par nos utilisateurs finaux. | MSA §2-3, §7(g) ; avenant IA §6 |
| Âge minimum, contenus interdits, usages à haut risque | Interdits : pratiques prohibées de l'AI Act, usage rendant le service « à haut risque » au sens de l'AI Act, décisions automatisées, atteinte à la vie privée, données « Restricted ». Âge : non trouvé. | Avenant IA §2, §6 |
| Marquage des contenus générés | Non trouvé ; obligation pour nous de ne pas présenter une sortie comme humaine. | Avenant IA §4 |
| AI Act | L'avenant IA renvoie à l'AI Act et interdit les usages à haut risque ; statut déclaré de Pinecone : non trouvé. | Avenant IA |
| Spécifique | Les modèles d'Assistant sont hébergés par les fournisseurs cloud listés comme sous-traitants ; règles Microsoft (Azure) et Cohere applicables si leurs modèles sont utilisés. | Avenant IA §3, §6.2 |

## Points d'attention pour Portia
- **Clause de non-revente** du MSA : Portia met Assistant à disposition de ses clients. Faire confirmer par écrit (bon de commande ou avenant) que cet usage est couvert.
- Région `eu` : demander à Pinecone où elle est hébergée et rester sur une offre payante (une rétrogradation supprime les assistants `eu`).
- L'avenant IA interdit les **décisions automatisées** et les usages à haut risque : à reprendre dans nos règles d'usage.
- Les requêtes de nos utilisateurs sont des « Usage Data » réutilisables par Pinecone : à mentionner dans notre politique de confidentialité.
- Rapports SOC 2 / ISO / pentest : demander l'accès sur https://security.pinecone.io/ (bouton « Get access », sans formulaire rempli ici).

## Fichiers du dossier
- docs/2026-10-19_contrat-msa.html — Master Subscription Agreement (23/02/2026)
- docs/2026-10-19_conditions-supplementaires.html — page des conditions complémentaires (liens PDF)
- docs/2026-10-19_avenant-services-ia.pdf — AI Services Addendum (Assistant), 22/01/2025
- docs/2026-10-19_sla-base-de-donnees.pdf — engagement de service de la base
- docs/2026-10-19_support-policy.html — politique de support
- docs/2026-10-19_aup.html — politique d'usage acceptable
- docs/2026-10-19_dpa.html — DPA (24/05/2024)
- docs/2026-10-19_confidentialite.html — politique de confidentialité
- docs/2026-10-19_mesures-securite.pdf — mesures de sécurité (annexe contractuelle)
- docs/2026-10-19_page-securite.html — page « Trust and Security »
- docs/2026-10-19_trust-center.html — copie du trust center SafeBase (certifications, sous-traitants partiels)
