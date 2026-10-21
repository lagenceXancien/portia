# Speechify — voix de synthèse et clonage de voix (API « AI Voice »)

Vérifié le 19/10/2026. Entité contractante : Speechify, Inc. (Miami, Floride, États-Unis). Droit applicable / tribunal : arbitrage obligatoire, confidentiel et individuel (Federal Arbitration Act, droit de Floride pour le reste), renonciation aux actions collectives ([conditions §13.12](https://speechify.com/terms/)).

## Ce que Portia lui envoie
Le texte à lire et, pour le clonage, un enregistrement audio de la voix à cloner. Pour le consentement, Portia envoie aujourd'hui un champ `consent` contenant le nom et l'e-mail **de l'utilisateur Portia connecté** (`src/Ai/Infrastructure/Services/Speechify/VoiceCloningService.php`), sur l'adresse `api.sws.speechify.com`.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | Conditions générales et « Business Terms » (MAJ 01/07/2025) : https://speechify.com/terms/ — conditions complémentaires de l'API AI Voice (MAJ 10/06/2024) : https://speechify.com/terms-ai-voice-api/ | `docs/2026-10-19_conditions-generales-et-business.html`, `docs/2026-10-19_conditions-api-ai-voice.html` |
| Politique d'usage acceptable / interdits | Pas de politique séparée trouvée ; interdits dans les conditions API (§1.3, §1.5) et générales. Non trouvé (cherché : speechify.ai, docs.speechify.ai, pied de page speechify.com) | — |
| Politique de confidentialité | https://speechify.com/privacy/ | `docs/2026-10-19_politique-confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | Non trouvé (cherché : conditions, confidentialité, speechify.ai, docs, recherche web). À demander à Speechify. | — |
| Liste des sous-traitants ultérieurs | Non trouvé (cherché : mêmes sources) | — |
| Trust center / page sécurité | Page « consentement et sécurité » du clonage : https://speechify.ai/voice-cloning/consent-and-safety ; politique de données biométriques : https://speechify.ai/biometric-data-policy | `docs/2026-10-19_consentement-clonage.html`, `docs/2026-10-19_politique-donnees-biometriques.html` |
| Certifications et rapports | Article de blog déclarant la conformité SOC 2 (type et période non précisés) ; rapport remis aux clients entreprise sur demande : https://speechify.com/blog/speechify-soc2-compliant/ | Lien seul |
| Conditions propres à l'IA / aux modèles, licences | Conditions API AI Voice (ci-dessus) ; documentation clonage : https://docs.speechify.ai/build/voice-cloning-api | `docs/2026-10-19_doc-api-clonage.md` |
| Engagement de service (SLA) / page de statut | Non trouvé (cherché : speechify.ai, docs.speechify.ai) | — |
| Contact DPO / sécurité / signalement d'abus | Adresse de contact dans les conditions (masquée sur la page) ; agent droits d'auteur : Speechify, Inc., 382 NE 191st St PMB 69469, Miami, FL 33179 | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non trouvé pour l'API (cherché : conditions API, conditions générales, confidentialité). Aucun engagement « pas d'entraînement » publié. | — |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Données vocales biométriques : effacées dans les 30 jours après suppression de la voix ou retrait du consentement, et au plus tard 24 mois après la création (voix d'un client professionnel). L'enregistrement de consentement est conservé avec la voix. Autres données : « aussi longtemps que raisonnablement nécessaire ». Option zéro conservation : Non trouvé. | [Politique biométrique](https://speechify.ai/biometric-data-policy) ; [Confidentialité](https://speechify.com/privacy/) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Stockage aux États-Unis. Il existe une adresse `eu.api.speechify.ai` qui fait la synthèse en Europe, mais la documentation précise que ce n'est **pas** de la résidence des données : compte, clés, voix et journaux restent aux États-Unis. | [Confidentialité](https://speechify.com/privacy/) ; [docs régions](https://docs.speechify.ai/build/guides/get-started/regions.md) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | Non trouvé (cherché : politique de confidentialité, conditions) | — |
| Certifications (SOC 2 type II, ISO 27001/27017/27018/27701, ISO 42001, autres) | SOC 2 déclaré sur le blog, type non précisé ; ISO : Non trouvé | [Blog SOC 2](https://speechify.com/blog/speechify-soc2-compliant/) |
| Chiffrement en transit / au repos | Oui, « chiffrement standard » en transit et au repos (sans détail). | [Confidentialité](https://speechify.com/privacy/) |
| Délai de notification d'une violation de données | Aucun délai : Speechify « peut tenter » de prévenir par e-mail ou sur le site. | [Confidentialité](https://speechify.com/privacy/) |
| À qui appartiennent les résultats générés ? | Utilisables seulement dans le cadre de la licence ; le client reste responsable du consentement de toute personne dont la voix ou l'image est reprise. Propriété explicite des sorties : Non trouvé. | [Conditions API §2.4](https://speechify.com/terms-ai-voice-api/) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Aucune ; c'est le client qui indemnise Speechify. | [Conditions API §1.2, §7](https://speechify.com/terms-ai-voice-api/) |
| Limitation de responsabilité | Exclusions larges ; plafond chiffré : Non trouvé dans les conditions API. | [Conditions API §7](https://speechify.com/terms-ai-voice-api/) |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | Intégration permise : nos utilisateurs peuvent utiliser et télécharger les voix générées. **Mais** ils ne peuvent pas envoyer leurs propres enregistrements pour cloner une voix : seuls des enregistrements de locuteurs avec qui le client a signé directement et dont il a le consentement écrit explicite sont autorisés. Pas de sous-licence sans accord écrit. Chaque usage doit indiquer que la voix est générée par IA, et nos clients doivent s'y engager par contrat. | [Conditions API §1.1, §1.4](https://speechify.com/terms-ai-voice-api/) |
| Âge minimum, contenus interdits, usages à haut risque | Interdit de cloner la voix d'une personne de moins de 18 ans, d'une personne décédée ou d'une personnalité politique connue. Interdit de créer des données d'entraînement de voix. | [Conditions API §1.3, §1.5](https://speechify.com/terms-ai-voice-api/) |
| Marquage des contenus générés (filigrane, C2PA, métadonnées) | Pas de filigrane technique trouvé ; obligation contractuelle de mention « voix générée par IA » sur chaque usage. | [Conditions API §1.4](https://speechify.com/terms-ai-voice-api/) |
| AI Act : statut déclaré, signataire du Code de bonnes pratiques GPAI, documentation des modèles (model cards) | Non trouvé (cherché : speechify.ai, docs, recherche web) | — |
| Spécifique (voix, visages, données biométriques, mineurs, données de santé…) | Politique biométrique dédiée. Le clonage exige maintenant un consentement **vérifié** : le locuteur lit à voix haute une phrase fournie par Speechify, l'enregistrement est comparé à la voix clonée et conservé. L'ancien envoi « nom + e-mail » est déprécié et sera coupé (date annoncée dans le journal des changements). | [Consentement](https://speechify.ai/voice-cloning/consent-and-safety) ; [doc API](https://docs.speechify.ai/build/voice-cloning-api) |

## Points d'attention pour Portia
- **Clonage par nos utilisateurs contraire aux conditions** : Portia laisse ses utilisateurs envoyer leur voix pour la cloner. Les conditions API l'interdisent (seuls les locuteurs sous contrat direct avec L'Agence X). Obtenir un accord écrit de Speechify, ou couper le clonage Speechify pour les clients.
- **Consentement envoyé non conforme** : Portia transmet le nom et l'e-mail du compte Portia, pas ceux de la personne dont la voix est clonée. Ce mode est déprécié et va être coupé : le clonage Speechify cessera de marcher. Il faudra le parcours « phrase lue à voix haute ».
- **Mention IA obligatoire** : chaque audio Speechify doit être présenté comme généré par IA, et nos conditions doivent l'imposer à nos clients.
- **Pas de DPA ni d'engagement de non-entraînement publiés** : à demander avant de traiter des voix de clients européens (la voix est une donnée biométrique sensible).
- **Données aux États-Unis**, sans résidence UE possible.

## Fichiers du dossier
- `docs/2026-10-19_conditions-generales-et-business.html` — conditions générales, valant « Business Terms » (MAJ 01/07/2025).
- `docs/2026-10-19_conditions-api-ai-voice.html` — conditions complémentaires de l'API AI Voice (MAJ 10/06/2024).
- `docs/2026-10-19_politique-confidentialite.html` — politique de confidentialité.
- `docs/2026-10-19_politique-donnees-biometriques.html` — conservation et destruction des données vocales.
- `docs/2026-10-19_consentement-clonage.html` — page consentement et sécurité du clonage.
- `docs/2026-10-19_doc-api-clonage.md` — documentation de l'API de clonage (consentement vérifié).
