# OpenAI — images (gpt-image-2, gpt-image-2.5), transcription (gpt-transcribe ; whisper-1 et gpt-4o-transcribe-diarize jusqu'au 26/02/2027), modération des demandes, Agents OpenAI

Vérifié le 19/10/2026. Entité contractante : OpenAI OpCo, LLC (États-Unis) pour un client hors EEE/Suisse — donc pour L'Agence X (Côte d'Ivoire / Sénégal) ; OpenAI Ireland Ltd. pour un client établi dans l'EEE ou en Suisse. Droit applicable / tribunal : droit de Californie et arbitrage obligatoire (NAM, San Francisco) hors EEE/Suisse/RU ; droit irlandais et tribunaux de Dublin pour un client EEE/Suisse/RU (Services Agreement, § 15, 16.3, définitions « Governing Laws » et « Venue », en vigueur au 01/01/2026).

## Ce que Portia lui envoie
Les consignes et images de référence des studios image (gpt-image-2 et suivants), les fichiers audio à transcrire (voix des utilisateurs ; les réunions passent à ElevenLabs Scribe v2 dès que l'administrateur l'active, voir `elevenlabs/` ; la dictée passe à gpt-transcribe, même point d'accès /v1/audio/transcriptions, sans conservation), les textes soumis à la modération, et pour les Agents OpenAI le contenu des conversations, fichiers et appels d'outils. Ces données peuvent contenir des visages, des voix et des documents de clients.
Sora (sora-2, sora-2-pro) est retiré dans Portia (`RetiredModelPolicy`) ; les clauses Sora ne s'appliquent donc plus.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) — OpenAI Services Agreement (en vigueur 01/01/2026) ; l'ancienne URL « business-terms » redirige vers ce texte | https://openai.com/policies/services-agreement/ | docs/2026-10-19_services-agreement.html |
| Conditions propres aux services (Service Terms, maj 16/10/2026) | https://openai.com/policies/service-terms/ | docs/2026-10-19_service-terms.html |
| Politique d'usage acceptable / interdits (Usage Policies, en vigueur 29/10/2025) | https://openai.com/policies/usage-policies/ | docs/2026-10-19_usage-policies.html |
| Politique de confidentialité (version UE) | https://openai.com/policies/eu-privacy-policy/ | docs/2026-10-19_privacy-eu.html |
| Accord de traitement des données (DPA, en vigueur 01/01/2026) | https://openai.com/policies/data-processing-addendum/ | docs/2026-10-19_dpa.html |
| Liste des sous-traitants ultérieurs (maj 14/10/2026) | https://openai.com/policies/sub-processor-list/ (aussi https://platform.openai.com/subprocessors) | docs/2026-10-19_sub-processors.html |
| Trust center / page sécurité | https://trust.openai.com/ (défi anti-robot, lien seul) ; https://openai.com/security-and-privacy/ ; https://openai.com/enterprise-privacy/ | docs/2026-10-19_security-and-privacy.html, docs/2026-10-19_enterprise-privacy.html |
| Certifications et rapports | https://trust.openai.com/ (onglets Compliance / Documents) | — (rapports derrière compte, voir plus bas) |
| Contrôles des données de l'API (rétention, ZDR, résidence) | https://platform.openai.com/docs/guides/your-data | docs/2026-10-19_your-data.html |
| Conditions propres à l'IA / aux modèles, licences — marquage des contenus | https://help.openai.com/en/articles/8912793-c2pa-in-images | docs/2026-10-19_c2pa-images.html |
| Code de bonnes pratiques GPAI (annonce OpenAI, 11/07/2025) | https://openai.com/global-affairs/eu-code-of-practice/ | docs/2026-10-19_eu-code-of-practice.html |
| Pays et territoires autorisés | https://platform.openai.com/docs/supported-countries | docs/2026-10-19_supported-countries.html |
| Crédits prépayés (Service Credit Terms) | https://openai.com/policies/service-credit-terms/ | docs/2026-10-19_service-credit-terms.html |
| Engagement de service (SLA) / page de statut | SLA : Non trouvé en public (cherché : Services Agreement, Service Terms, page sécurité ; à négocier dans un bon de commande). Statut : https://status.openai.com/ | — |
| Contact DPO / sécurité / signalement d'abus | Vie privée : privacy@openai.com ; droits des personnes : dsar@openai.com ou https://privacy.openai.com ; avis contractuels : contract-notices@openai.com ; failles : https://bugcrowd.com/openai | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non, sauf accord explicite du client. « OpenAI will not use Customer Content to develop or improve the Services, unless Customer explicitly agrees ». Les données API ne servent pas à l'entraînement depuis le 01/03/2023. | Services Agreement § 4.2 ; https://platform.openai.com/docs/guides/your-data |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Par défaut, journaux de contrôle des abus jusqu'à 30 jours (images : /v1/images 30 j ; Responses / Chat 30 j). Transcription (/v1/audio/transcriptions) et modération (/v1/moderations) : aucune conservation. Agents (/v1/agents), Assistants, fichiers, vector stores : l'état est gardé jusqu'à suppression par le client, et ces points ne sont pas éligibles au ZDR. Zéro conservation (ZDR) ou « Modified Abuse Monitoring » : sur approbation préalable d'OpenAI ; gpt-image-2 est compatible ZDR. Exception : images soupçonnées pédocriminelles conservées pour revue même en ZDR. | https://platform.openai.com/docs/guides/your-data (tableau par point d'accès) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Par défaut, n'importe quelle région (Microsoft Azure, CoreWeave, Oracle, Google Cloud, AWS… dans de nombreux pays dont les États-Unis). Région « Europe (EEE + Suisse) » via eu.api.openai.com : stockage et traitement en Europe, sur éligibilité (contacter les ventes), avec ZDR ou MAM obligatoire et un avenant « Modified Retention » ; surcoût de 10 % pour les modèles sortis depuis le 05/03/2026. Les données système (compte, métadonnées) restent hors région. | your-data (section Data residency) ; liste des sous-traitants |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | SCC 2021 (module 2 ou 3) ou décision d'adéquation ; les données EEE/Suisse sont confiées à OpenAI Ireland Ltd. qui encadre les transferts. Data Privacy Framework : Non trouvé (cherché : DPA, politique de confidentialité UE). | DPA § 4.1 et 8 |
| Certifications | SOC 2 Type 2 (API et offres entreprise), SOC 3, ISO/IEC 27001:2022, 27017, 27018, 27701:2019, ISO/IEC 42001:2023 (système de management de l'IA, produits grand public et entreprise), CSA STAR niveau 1, rapport de test d'intrusion. Certificat ISO 27001 consultable en public ; rapport SOC 2 « sur demande » via un compte sur trust.openai.com (bouton « Get access ») ou une fois par an sur demande écrite du client (Services Agreement § 5.2). | https://openai.com/security-and-privacy/ ; https://trust.openai.com/ |
| Chiffrement en transit / au repos | AES-256 au repos, TLS 1.2+ en transit. | https://openai.com/enterprise-privacy/ |
| Délai de notification d'une violation de données | « Sans retard injustifié » après en avoir pris connaissance ; pas de délai chiffré. | DPA § 2.7 |
| À qui appartiennent les résultats générés ? | Au client : il garde ses entrées et possède les sorties ; OpenAI lui cède ses droits éventuels. Les sorties peuvent ressembler à celles d'autres clients. | Services Agreement § 4.1 et 4.4 |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Oui (dite « Copyright Shield ») : OpenAI défend le client API contre une réclamation de tiers pour atteinte à la propriété intellectuelle par les sorties, sans plafond. Exclusions : le client savait ou aurait dû savoir, filtres de sécurité désactivés, sortie modifiée ou combinée à d'autres services, entrées sans droits, marques utilisées dans le commerce, contenu tiers. Ne couvre pas les services bêta ni la création de voix par consigne (« Prompt-to-Voice »). | Service Terms § 1(a), 1(b), 2 ; Services Agreement § 13.1 |
| Limitation de responsabilité | Plafond = sommes payées à OpenAI sur les 12 mois précédant l'événement ; dommages indirects exclus. Hors plafond : faute lourde, indemnisations. | Services Agreement § 14 |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | Oui pour l'intégration : le client peut intégrer l'API dans ses « Customer Applications » et les ouvrir à ses utilisateurs finaux. Interdit : revendre ou louer l'accès au compte, vendre ou transférer des clés API. Le client répond de tous ses utilisateurs finaux et doit leur faire respecter les règles d'OpenAI (interdits § 3.3) ; utilisation limitée aux pays autorisés (Côte d'Ivoire et Sénégal y figurent). | Services Agreement § 2.2, 3.1–3.3, 16.12 ; supported-countries |
| Âge minimum, contenus interdits, usages à haut risque | Pas de mineur sans consentement parental (Services Agreement § 3.3 c) ; services non destinés aux moins de 13 ans (politique de confidentialité UE). Usage Policies : protection des moins de 18 ans, interdits (atteinte à autrui, sexualisation de mineurs, surveillance, etc.). Images : interdit d'identifier une personne ou de reproduire son apparence sans consentement exprès. | Services Agreement ; privacy-eu ; Usage Policies ; Service Terms § 6 |
| Marquage des contenus générés | Images de l'API : métadonnées C2PA (« Content Credentials ») + filigrane invisible SynthID ; audio de l'API : SynthID ; texte : filigrane activable par le client API dans les réglages. Exceptions : gpt-image-1, gpt-image-1.5 et sora-2 (dépréciation proche). Vérification : openai.com/verify et Content Provenance API. Les métadonnées peuvent être perdues à la compression ou au recadrage. | https://help.openai.com/en/articles/8912793-c2pa-in-images (maj ~12/10/2026) |
| AI Act : statut déclaré, Code GPAI, model cards | Fournisseur de modèles d'IA à usage général ; signataire du Code de bonnes pratiques GPAI (liste de la Commission, maj 07/10/2026 ; annonce OpenAI 11/07/2025). System cards : publiées sur https://openai.com/ (hub « Safety ») ; carte système propre à gpt-image-2 : Non trouvée (cherché : recherche web, site OpenAI). | https://digital-strategy.ec.europa.eu/en/policies/contents-code-gpai ; eu-code-of-practice |
| Spécifique (voix, visages, biométrie, mineurs, santé) | Voix : Prompt-to-Voice interdit de reproduire une voix sans consentement, oblige à signaler que la parole est générée par IA, sans indemnisation. Visages : pas d'identification ni d'inférence d'informations sensibles. Santé : pas de données de santé protégées (HIPAA) sans avenant santé signé. | Service Terms § 1(b), 6 ; Services Agreement § 5.4 |

## Points d'attention pour Portia
- **Entité et droit** : L'Agence X signe avec OpenAI OpCo, LLC (États-Unis), droit californien et arbitrage à San Francisco. Pour un client européen de Portia, c'est Portia (pas le client) qui est lié par ce contrat : il faut un DPA Portia ↔ client qui répercute les SCC.
- **Rétention de 30 jours par défaut** sur les images et les Agents. Pour des visages ou documents sensibles, demander le ZDR ou le « Modified Abuse Monitoring » (approbation OpenAI). Les Agents OpenAI (/v1/agents) gardent les données jusqu'à suppression : prévoir la suppression côté Portia.
- **Région UE** possible seulement sur approbation, avec ZDR/MAM et +10 % : à demander si des clients UE l'exigent.
- **Revente** : l'intégration dans Portia est permise, mais Portia répond des usages de tous ses utilisateurs ; répercuter dans les conditions Portia les interdits d'OpenAI (apparence d'une personne, voix, mineurs).
- **Copyright Shield** perdu si Portia désactive les filtres de sécurité ou si l'utilisateur modifie l'image ; jamais pour les fonctions bêta.
- **Notification de violation** sans délai chiffré : négocier 48–72 h dans un bon de commande si possible.
- **Passage par un intermédiaire (OpenRouter)** : le contrat OpenAI lie alors OpenRouter, pas L'Agence X. Portia n'a ni DPA direct avec OpenAI, ni Copyright Shield à son nom, ni ZDR propre. La documentation d'OpenRouter indique qu'en mode « zéro conservation » il retire les points d'accès directs d'OpenAI (seul Azure reste) : par défaut, les 30 jours de journaux d'OpenAI s'appliquent donc aux textes passés par OpenRouter (https://openrouter.ai/docs/guides/features/zdr, lu le 19/10/2026). Voir la fiche `openrouter/`.

## Fichiers du dossier
- docs/2026-10-19_services-agreement.html — contrat cadre API/entreprise (propriété des sorties, interdits, indemnisation, responsabilité, droit applicable).
- docs/2026-10-19_service-terms.html — conditions par service (Copyright Shield, bêta, Prompt-to-Voice, images et vidéos).
- docs/2026-10-19_usage-policies.html — politiques d'usage (interdits, mineurs).
- docs/2026-10-19_dpa.html — accord de traitement des données (SCC, sous-traitants, violations).
- docs/2026-10-19_sub-processors.html — liste des sous-traitants ultérieurs et pays.
- docs/2026-10-19_privacy-eu.html — politique de confidentialité UE (DPO, autorité irlandaise, âge).
- docs/2026-10-19_your-data.html — contrôles des données API : rétention par point d'accès, ZDR, résidence UE.
- docs/2026-10-19_security-and-privacy.html — certifications (SOC 2, ISO 27001/27017/27018/27701/42001, CSA STAR).
- docs/2026-10-19_enterprise-privacy.html — engagements entreprise (chiffrement, SOC 2).
- docs/2026-10-19_c2pa-images.html — marquage C2PA / SynthID des images, audio et texte.
- docs/2026-10-19_eu-code-of-practice.html — annonce de signature du Code GPAI.
- docs/2026-10-19_supported-countries.html — pays autorisés (Côte d'Ivoire et Sénégal inclus).
- docs/2026-10-19_service-credit-terms.html — conditions des crédits prépayés (non remboursables, expirent après un an).
