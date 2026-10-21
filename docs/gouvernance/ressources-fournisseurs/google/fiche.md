# Google — Gemini API en direct (texte), Cloud Text-to-Speech (voix), reCAPTCHA (captcha à l'inscription)

Vérifié le 19/10/2026. Trois contrats distincts, selon le service :
- **Gemini API (Google AI Studio)** : Google APIs Terms of Service + Gemini API Additional Terms. Entité : Google LLC (États-Unis). Droit de Californie, tribunaux du comté de Santa Clara (Google APIs Terms, dernière modification 09/11/2021).
- **Google Cloud (Text-to-Speech, reCAPTCHA / « Fraud Defense »)** : Google Cloud Terms of Service (dernière modification 12/10/2026). Entité selon l'adresse de facturation : pour l'Afrique (zone EMEA hors France, Italie, Pologne) **Google Cloud EMEA Limited** (Irlande). Droit de Californie, tribunaux du comté de Santa Clara (§ 14.12 c) ; aucune modification régionale publiée pour la Côte d'Ivoire ou le Sénégal.

Dans le code de Portia (vérifié le 19/10/2026) :
- service `gcp` du registre (`config/registry/base.json`) = **Google Cloud Text-to-Speech uniquement** (voix Standard, Studio, Premium ; `src/Ai/Infrastructure/Services/Google/SpeechService.php`). Aucune reconnaissance vocale Google n'a été trouvée dans le code.
- serveur « Google AI Studio » (`config/registry/servers.json`) = **Gemini API** via son point d'accès compatible OpenAI (`generativelanguage.googleapis.com`) : Gemini 3.8 Flash, 3.1 Pro Preview, 3.5 Flash-Lite. Depuis le passage du texte par OpenRouter (15/10), ces modèles directs peuvent être éteints pour le chat ; à vérifier dans l'admin.
- captcha : `src/User/Infrastructure/Services/Captcha/GoogleRecaptcha.php` (vérification `www.google.com/recaptcha/api/siteverify`), affichage `resources/views/snippets/captcha.twig`.
- Google est aussi présent **via fal** (Nano Banana, Veo, Imagen 3, Lyria, Gemini Omni Flash) et **via OpenRouter** (Gemini) : voir `../modeles-via-fal/fiche.md` et `../openrouter/fiche.md`. Dans ces cas, le contrat est avec fal ou OpenRouter, pas avec Google.

## Ce que Portia lui envoie
- Gemini API : les messages du chat et des Agents (consignes, questions, extraits de documents clients, images et PDF joints) quand un modèle Gemini direct est choisi.
- Text-to-Speech : le texte à lire à voix haute (peut contenir des noms ou des informations clients).
- reCAPTCHA : les signaux du navigateur du visiteur au moment de l'inscription (cookie `_GRECAPTCHA`, adresse IP, informations sur l'appareil) et le jeton envoyé par le serveur de Portia.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation — Google APIs Terms of Service (Gemini API) | https://developers.google.com/terms | docs/2026-10-19_google-apis-terms.html |
| Conditions d'utilisation — Gemini API Additional Terms (en vigueur 23/03/2026) | https://ai.google.dev/gemini-api/terms | docs/2026-10-19_gemini-api-additional-terms.html |
| Conditions d'utilisation — Google Cloud Terms of Service (TTS, reCAPTCHA) | https://cloud.google.com/terms | docs/2026-10-19_google-cloud-terms.html |
| Conditions propres aux services Cloud (Service Specific Terms : IA générative, restriction d'entraînement, indemnisation, Fraud Defense) | https://cloud.google.com/terms/service-terms | docs/2026-10-19_service-specific-terms.html |
| Entité contractante Google Cloud selon le pays | https://cloud.google.com/terms/google-entity | — (lu, non copié) |
| Modifications régionales Google Cloud | https://cloud.google.com/terms/regional-modifications | docs/2026-10-19_regional-modifications.html |
| Politique d'usage acceptable / interdits — Generative AI Prohibited Use Policy (17/12/2024) | https://policies.google.com/terms/generative-ai/use-policy | docs/2026-10-19_genai-prohibited-use-policy.html |
| Surveillance des abus de la Gemini API | https://ai.google.dev/gemini-api/docs/usage-policies | docs/2026-10-19_gemini-api-usage-policies-abuse-monitoring.html |
| Journaux et partage de données Gemini API | https://ai.google.dev/gemini-api/docs/logs-policy | docs/2026-10-19_gemini-api-logs-policy.html |
| Politique de confidentialité Google | https://policies.google.com/privacy | docs/2026-10-19_google-privacy-policy.html |
| Avis de confidentialité Google Cloud | https://cloud.google.com/terms/cloud-privacy-notice | docs/2026-10-19_cloud-privacy-notice.html |
| Accord de traitement — Gemini API payante : « Data Processing Addendum for Products where Google is a Data Processor » | https://business.safety.google/processorterms/ | docs/2026-10-19_dpa-google-processeur-gemini-api.html |
| Accord de traitement — Google Cloud : Cloud Data Processing Addendum (CDPA, 08/06/2026) | https://cloud.google.com/terms/data-processing-addendum | docs/2026-10-19_cloud-data-processing-addendum.html |
| Clauses types UE (SCC) Google Cloud | https://cloud.google.com/terms/sccs/eu-c2p (et eu-p2p) ; guide RGPD : https://cloud.google.com/privacy/gdpr | docs/2026-10-19_cloud-gdpr.html |
| Cadres de transfert (Data Privacy Framework) | https://policies.google.com/privacy/frameworks | docs/2026-10-19_data-transfer-frameworks.html |
| Liste des sous-traitants ultérieurs Google Cloud | https://cloud.google.com/terms/subprocessors | docs/2026-10-19_cloud-subprocessors.html |
| Sous-traitants de la Gemini API | Non trouvé en page dédiée (cherché : conditions Gemini API, DPA processeur, doc ai.google.dev) ; la liste Google Cloud ci-dessus est la plus proche, sans garantie qu'elle couvre AI Studio | — |
| Trust center / page sécurité | Compliance Resource Center : https://cloud.google.com/security/compliance | docs/2026-10-19_compliance-resource-center.html |
| Certifications et rapports | ISO 27001 : https://cloud.google.com/security/compliance/iso-27001 ; ISO 42001 : https://cloud.google.com/security/compliance/iso-42001 ; SOC 3 : https://cloud.google.com/security/compliance/soc-3 ; rapports via Compliance Reports Manager : https://cloud.google.com/security/compliance/compliance-reports-manager | docs/2026-10-19_iso-27001.html, docs/2026-10-19_iso-42001.html, docs/2026-10-19_soc3.html |
| Indemnisation IA générative — services couverts | https://cloud.google.com/terms/generative-ai-indemnified-services | docs/2026-10-19_genai-indemnified-services.html |
| Conservation et « zéro conservation » (Vertex / Agent Platform) | https://cloud.google.com/vertex-ai/generative-ai/docs/data-governance | docs/2026-10-19_vertex-genai-data-governance.html |
| Résidence des données (Vertex / Agent Platform) | https://cloud.google.com/vertex-ai/generative-ai/docs/learn/data-residency | docs/2026-10-19_vertex-data-residency.html |
| Pays où la Gemini API est ouverte | https://ai.google.dev/gemini-api/docs/available-regions | docs/2026-10-19_gemini-api-available-regions.html |
| Facturation Gemini API (offre gratuite / payante) | https://ai.google.dev/gemini-api/docs/billing | docs/2026-10-19_gemini-api-billing.html |
| Text-to-Speech : journalisation | https://cloud.google.com/text-to-speech/docs/data-logging | docs/2026-10-19_tts-data-logging.html |
| Text-to-Speech : points d'accès régionaux (UE) | https://docs.cloud.google.com/text-to-speech/docs/endpoints | — (lu via WebFetch) |
| reCAPTCHA : FAQ développeurs (mention obligatoire, cookie) | https://developers.google.com/recaptcha/docs/faq | docs/2026-10-19_recaptcha-faq.html |
| reCAPTCHA / Fraud Defense : FAQ Google Cloud (Google devient sous-traitant le 02/04/2026) | https://cloud.google.com/recaptcha/docs/faq | docs/2026-10-19_recaptcha-enterprise-faq.html |
| Marquage des contenus — SynthID | https://deepmind.google/technologies/synthid/ | docs/2026-10-19_synthid.html |
| Fiches des modèles (model cards) | https://deepmind.google/models/model-cards/ | — (lu via WebFetch) |
| Code de bonnes pratiques GPAI (annonce Google, 30/07/2025) | https://blog.google/around-the-globe/google-europe/eu-ai-code-practice/ ; liste officielle : https://digital-strategy.ec.europa.eu/en/policies/contents-code-gpai | — |
| Engagement de service (SLA) / page de statut | SLA Google Cloud (Text-to-Speech, Fraud Defense listés) : https://cloud.google.com/terms/sla ; **Gemini API : aucun SLA trouvé** (cherché : liste des SLA Cloud, doc Gemini API). Statut : https://status.cloud.google.com/ et https://aistudio.google.com/status | docs/2026-10-19_cloud-sla-index.html |
| Contact DPO / sécurité / signalement d'abus | Équipe protection des données Google Cloud : https://support.google.com/cloud/contact/dpo (CDPA) ; failles : https://bughunters.google.com/ ; signalement juridique : https://support.google.com/legal | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | **Dépend de l'offre Gemini API.** Gratuite (« Unpaid Services ») : oui, Google utilise demandes et réponses pour améliorer ses produits et ses modèles, avec relecture humaine possible ; Google demande de ne pas y envoyer de données personnelles ou confidentielles. Payante (projet Cloud avec facturation active) : non. Exception : pour un utilisateur dans l'EEE, en Suisse ou au Royaume-Uni, les règles de l'offre payante s'appliquent même au gratuit. Attention au « Contributor Tier » (remise contre usage des données) et au partage de jeux de journaux : ils remettent les données sous le régime gratuit. Google Cloud (TTS, Vertex) : « Google will not use Customer Data to train or fine-tune any AI/ML models » sans autorisation. | [Gemini API Additional Terms](https://ai.google.dev/gemini-api/terms) ; [logs-policy](https://ai.google.dev/gemini-api/docs/logs-policy) ; [Service Specific Terms, Training Restriction](https://cloud.google.com/terms/service-terms) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Gemini API payante : demandes, contexte et réponses gardés **55 jours** pour détecter les abus (relecture humaine possible si signalé). Journaux optionnels du projet : 55 jours par défaut, réglables à 7/14/28/55 jours. Recherche Google (grounding) : 30 jours. Pas d'option zéro conservation publiée pour la Gemini API. Sur Vertex AI / Agent Platform : exception à la surveillance des abus possible sur demande, donc zéro conservation atteignable. Text-to-Speech : « Google does not log any customer Cloud TTS text or audio data ». | [usage-policies](https://ai.google.dev/gemini-api/docs/usage-policies) ; [logs-policy](https://ai.google.dev/gemini-api/docs/logs-policy) ; [data-governance Vertex](https://cloud.google.com/vertex-ai/generative-ai/docs/data-governance) ; [TTS data logging](https://cloud.google.com/text-to-speech/docs/data-logging) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Gemini API : pas de choix de région ; les données « may be stored transiently or cached in any country » où Google a des installations. Vertex / Agent Platform : point d'accès UE multirégion qui garde le calcul dans l'UE. Text-to-Speech : point d'accès `eu-texttospeech.googleapis.com` qui garde les données en Europe (voix Neural2 seulement). Côte d'Ivoire et Sénégal figurent dans les pays ouverts à la Gemini API. | [Gemini API Additional Terms](https://ai.google.dev/gemini-api/terms) ; [data-residency](https://cloud.google.com/vertex-ai/generative-ai/docs/learn/data-residency) ; [TTS endpoints](https://docs.cloud.google.com/text-to-speech/docs/endpoints) ; [available-regions](https://ai.google.dev/gemini-api/docs/available-regions) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | Oui aux deux. CDPA : SCC UE (contrôleur→sous-traitant, sous-traitant→sous-traitant) et mécanismes alternatifs. Google LLC est certifié EU-U.S. DPF, extension RU et Swiss-U.S. | [CDPA](https://cloud.google.com/terms/data-processing-addendum) ; [cadres de transfert](https://policies.google.com/privacy/frameworks) |
| Certifications (SOC 2 type II, ISO 27001/27017/27018/27701, ISO 42001, autres) | Google Cloud : ISO 27001, 27017, 27018, ISO 42001 (ISO 27701 non vue sur la page du centre de conformité téléchargée) (Text-to-Speech et Speech-to-Text dans le périmètre 42001), SOC 1/2/3 ; reCAPTCHA Enterprise dans le périmètre ISO 27001 et SOC 3. **Gemini API (AI Studio) : absente des listes de périmètre consultées** (cherché : pages ISO 27001, 42001, SOC 3). Rapports SOC 2 et certificats : Compliance Reports Manager (certains documents demandent un compte Google Cloud). | [ISO 27001](https://cloud.google.com/security/compliance/iso-27001), [ISO 42001](https://cloud.google.com/security/compliance/iso-42001), [SOC 3](https://cloud.google.com/security/compliance/soc-3) |
| Chiffrement en transit / au repos | Oui : le CDPA prévoit le chiffrement des données client ; transit en TLS, repos chiffré (AES 128 au minimum selon les annexes par service). | [CDPA, annexe sécurité](https://cloud.google.com/terms/data-processing-addendum) |
| Délai de notification d'une violation de données | « promptly and without undue delay » (sans délai chiffré), pour Google Cloud comme pour la Gemini API payante. | [CDPA § 7.2.1](https://cloud.google.com/terms/data-processing-addendum) ; [DPA processeur § 7.2.1](https://business.safety.google/processorterms/) |
| À qui appartiennent les résultats générés ? | Google ne revendique pas la propriété des contenus générés, mais peut produire des contenus identiques ou proches pour d'autres. | [Gemini API Additional Terms](https://ai.google.dev/gemini-api/terms) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Google Cloud : indemnisation des résultats générés **non modifiés** pour la liste des « services indemnisés » (Vertex / Agent Platform avec Gemini, Imagen, Veo…), avec exclusions (résultat qu'on savait contrefaisant, filtres contournés, etc.). **La Gemini API (AI Studio) n'est pas dans cette liste** ; Text-to-Speech non plus. | [Service Specific Terms](https://cloud.google.com/terms/service-terms) ; [services indemnisés](https://cloud.google.com/terms/generative-ai-indemnified-services) |
| Limitation de responsabilité | Gemini API : plafond = montants payés pour l'API sur les 6 mois précédant l'incident. Google Cloud : frais payés sur les 12 mois précédents ; 5 000 $ pour les services gratuits (ex. quota gratuit reCAPTCHA). | [Google APIs Terms](https://developers.google.com/terms) ; [Google Cloud Terms § 12.2](https://cloud.google.com/terms) |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | Intégrer : oui, dans une application qui a sa propre valeur (« material value independent of the Services ») ; revendre l'accès brut : non (« sell, resell, sublicense » interdit côté Cloud ; côté API, interdit de créer un service « substantially the same as the APIs » pour des tiers). Portia doit faire respecter par ses utilisateurs la loi, les conditions et la Prohibited Use Policy, et répond de leur usage. | [Google Cloud Terms § 1.1, 3.3](https://cloud.google.com/terms) ; [Google APIs Terms § 2, 4](https://developers.google.com/terms) |
| Âge minimum, contenus interdits, usages à haut risque | 18 ans ; interdit de l'utiliser dans un service destiné ou probablement accessible à des moins de 18 ans. Interdits : abus sexuels sur mineurs, extrémisme, images intimes non consenties, contournement des filtres, décisions automatisées à fort impact sans supervision humaine (emploi, santé, finance, logement…). Pas d'usage clinique ni de conseil médical. Seulement l'offre payante pour des utilisateurs de l'EEE, de la Suisse ou du Royaume-Uni. | [Gemini API Additional Terms](https://ai.google.dev/gemini-api/terms) ; [Prohibited Use Policy](https://policies.google.com/terms/generative-ai/use-policy) ; [Service Specific Terms](https://cloud.google.com/terms/service-terms) |
| Marquage des contenus générés (filigrane, C2PA, métadonnées) | SynthID : filigrane invisible ajouté à la création dans les images, vidéos, audio (Lyria) et textes des modèles Google ; vérifiable par le SynthID Detector. Rien de trouvé sur un marquage des voix Cloud Text-to-Speech (cherché : page TTS, page SynthID). | [SynthID](https://deepmind.google/technologies/synthid/) |
| AI Act : statut déclaré, signataire du Code de bonnes pratiques GPAI, documentation des modèles (model cards) | Google a annoncé le 30/07/2025 qu'il signait le Code ; il figure dans la liste des signataires de la Commission. Fiches des modèles Gemini, Veo, Imagen, Lyria publiées par Google DeepMind. Google Cloud certifié ISO 42001. | [blog Google](https://blog.google/around-the-globe/google-europe/eu-ai-code-practice/) ; [Commission](https://digital-strategy.ec.europa.eu/en/policies/contents-code-gpai) ; [model cards](https://deepmind.google/models/model-cards/) |
| Spécifique (voix, visages, données biométriques, mineurs, données de santé…) | Voix et avatars personnalisés Google Cloud : interdits avec des données de personnes de moins de 18 ans, et pas d'intégration dans des outils grand public ; Portia n'utilise que les voix standard. reCAPTCHA : à n'utiliser que contre la fraude (pas pour juger solvabilité, emploi, assurance). | [Service Specific Terms](https://cloud.google.com/terms/service-terms) |

## reCAPTCHA en détail
- **Rôle de Google** : depuis le 02/04/2026, Google traite les données reCAPTCHA comme **sous-traitant** de Portia, selon les Google Cloud Terms et le CDPA ; Portia est seul responsable du traitement. Google recommande de **retirer les liens vers sa politique de confidentialité et ses conditions** du site. ([FAQ Fraud Defense](https://cloud.google.com/recaptcha/docs/faq))
- **Mention obligatoire** : si le badge est masqué, afficher dans le parcours la phrase « This site is protected by reCAPTCHA » (en français : « Ce site est protégé par reCAPTCHA »). ([FAQ reCAPTCHA](https://developers.google.com/recaptcha/docs/faq))
- **Données collectées** : cookie nécessaire `_GRECAPTCHA` posé pour l'analyse de risque ; Google ne traite ces informations que pour fournir et sécuriser le service, jamais pour la publicité ciblée. Liste détaillée des signaux : Non trouvée (cherché : FAQ développeurs, FAQ Cloud, Service Specific Terms ; la page « data-processing » renvoie une erreur 404).
- **Clés « classiques »** : on ne peut plus en créer ; les clés existantes doivent être rattachées à un projet Google Cloud. Quota gratuit : 10 000 évaluations par mois. Au-delà d'un million d'appels par mois sans migration, la v3 renvoie un score fixe de 0,9 : le captcha ne filtre plus rien.

## Points d'attention pour Portia
- **Clé Gemini API sur un projet payant obligatoire.** Sur le quota gratuit, Google entraîne ses modèles sur les données et des humains peuvent les lire. Vérifier que la clé Gemini du VPS est rattachée à un projet Google Cloud avec facturation active, et ne jamais activer le Contributor Tier ni partager des journaux.
- **Gemini API = pas d'indemnisation droits d'auteur, pas de SLA, pas de région UE, 55 jours de conservation, pas de certification affichée.** Pour des clients européens ou sensibles, préférer Gemini via Vertex AI / Agent Platform (région UE, indemnisation, exception d'abus pour zéro conservation, ISO 42001) ou via OpenRouter avec l'option zéro conservation.
- **Captcha : retirer les liens Google de `captcha.twig`.** Le bloc affiche aujourd'hui « Protected by Google reCAPTCHA » avec des liens vers la politique de confidentialité et les conditions Google ; depuis le 02/04/2026 Google demande de les retirer. Garder la phrase reCAPTCHA, mentionner reCAPTCHA comme sous-traitant dans la politique de confidentialité de Portia et dans la liste des cookies (`_GRECAPTCHA`).
- **Text-to-Speech : passer sur le point d'accès UE** (`eu-texttospeech.googleapis.com`) si des clients européens l'utilisent ; seules les voix Neural2 y sont disponibles.
- **Âge** : Portia doit rester réservé aux plus de 18 ans pour pouvoir utiliser Gemini (texte, Veo, Nano Banana via fal y compris).
- **Écart avec la fiche fal** : `modeles-via-fal/fiche.md` indique 30 jours de conservation pour les abus ; la page Google officielle indique 55 jours pour la Gemini API (vérifié le 19/10/2026).
- **Litige** : droit californien et tribunaux de Santa Clara pour tous les contrats Google ; aucune adaptation pour l'Afrique de l'Ouest.

## Fichiers du dossier
- docs/2026-10-19_google-apis-terms.html — conditions générales des API Google (socle de la Gemini API)
- docs/2026-10-19_gemini-api-additional-terms.html — conditions additionnelles Gemini API (gratuit / payant, âge, usage des données)
- docs/2026-10-19_gemini-api-usage-policies-abuse-monitoring.html — surveillance des abus, conservation 55 jours
- docs/2026-10-19_gemini-api-logs-policy.html — journaux du projet, partage de jeux de données, Contributor Tier
- docs/2026-10-19_gemini-api-billing.html — facturation, passage à l'offre payante
- docs/2026-10-19_gemini-api-available-regions.html — pays ouverts (Côte d'Ivoire et Sénégal inclus)
- docs/2026-10-19_dpa-google-processeur-gemini-api.html — DPA applicable à la Gemini API payante
- docs/2026-10-19_google-cloud-terms.html — conditions Google Cloud (TTS, reCAPTCHA)
- docs/2026-10-19_service-specific-terms.html — conditions par service (IA générative, Fraud Defense, voix personnalisées)
- docs/2026-10-19_regional-modifications.html — modifications régionales (rien pour la Côte d'Ivoire ou le Sénégal)
- docs/2026-10-19_cloud-data-processing-addendum.html — CDPA
- docs/2026-10-19_cloud-gdpr.html — RGPD et Google Cloud, renvois aux SCC
- docs/2026-10-19_data-transfer-frameworks.html — certification Data Privacy Framework
- docs/2026-10-19_cloud-subprocessors.html — sous-traitants Google Cloud
- docs/2026-10-19_cloud-privacy-notice.html — avis de confidentialité Google Cloud
- docs/2026-10-19_google-privacy-policy.html — politique de confidentialité Google
- docs/2026-10-19_genai-prohibited-use-policy.html — usages interdits de l'IA générative
- docs/2026-10-19_genai-indemnified-services.html — services couverts par l'indemnisation IA
- docs/2026-10-19_vertex-genai-data-governance.html — conservation et zéro conservation sur Vertex / Agent Platform
- docs/2026-10-19_vertex-data-residency.html — résidence des données Vertex / Agent Platform
- docs/2026-10-19_compliance-resource-center.html — centre de conformité Google Cloud
- docs/2026-10-19_iso-27001.html, docs/2026-10-19_iso-42001.html, docs/2026-10-19_soc3.html — pages de certification et périmètres
- docs/2026-10-19_cloud-sla-index.html — liste des SLA Google Cloud
- docs/2026-10-19_tts-data-logging.html — Text-to-Speech ne journalise ni texte ni audio
- docs/2026-10-19_recaptcha-faq.html — FAQ reCAPTCHA (mention, cookie, quotas)
- docs/2026-10-19_recaptcha-enterprise-faq.html — FAQ Fraud Defense (Google sous-traitant depuis le 02/04/2026)
- docs/2026-10-19_synthid.html — filigrane SynthID
