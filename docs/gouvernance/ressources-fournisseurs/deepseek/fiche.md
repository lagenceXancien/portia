# DeepSeek — modèles de texte DeepSeek V4, servis via OpenRouter

Vérifié le 19/10/2026. Entité contractante : **aucune avec DeepSeek directement** : Portia appelle OpenRouter, qui choisit l'hébergeur. Quand l'hébergeur est DeepSeek lui-même, c'est Hangzhou DeepSeek Artificial Intelligence Co., Ltd. (Chine) ; ses conditions de plateforme relèvent du droit de la République populaire de Chine (Chine continentale), tribunal du siège de la société ([conditions Open Platform §10](https://cdn.deepseek.com/policies/en-US/deepseek-open-platform-terms-of-service.html), en vigueur au 29/04/2026).

## Ce que Portia lui envoie
Les conversations, documents et instructions des utilisateurs quand un modèle `deepseek/deepseek-v4-pro`, `deepseek-v4-pro-0813` ou `deepseek-v4.1-flash` est choisi. Portia ne fixe pas l'hébergeur : sans réglage admin, OpenRouter route librement ; avec un fournisseur choisi par l'admin, il passe en premier mais d'autres restent possibles en secours (`allow_fallbacks: true`, `src/Ai/Infrastructure/Services/Custom/Helper.php`). Aucun filtre `data_collection: deny` ni `zdr` n'est envoyé.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | Conditions DeepSeek Open Platform (publiées le 22/04/2026, en vigueur le 29/04/2026) : https://cdn.deepseek.com/policies/en-US/deepseek-open-platform-terms-of-service.html | `docs/2026-10-19_conditions-open-platform.html` |
| Politique d'usage acceptable / interdits | Renvoi aux « DeepSeek Terms of Use » (règles de conduite) : https://cdn.deepseek.com/policies/en-US/deepseek-terms-of-use.html | Lien seul |
| Politique de confidentialité | https://cdn.deepseek.com/policies/en-US/deepseek-privacy-policy.html (MAJ 10/02/2026) | `docs/2026-10-19_politique-confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | Non trouvé (cherché : conditions Open Platform, confidentialité, recherche web) | — |
| Liste des sous-traitants ultérieurs | Non trouvé | — |
| Trust center / page sécurité | Non trouvé | — |
| Certifications et rapports | Non trouvé | — |
| Conditions propres à l'IA / aux modèles, licences | Les poids des modèles V4 sont publiés (Hugging Face) ; document « Model Principles and Training Methods Explanation » cité par les conditions §8.2 | — |
| Engagement de service (SLA) / page de statut | Non trouvé | — |
| Contact DPO / sécurité / signalement d'abus | privacy@deepseek.com | [Confidentialité](https://cdn.deepseek.com/policies/en-US/deepseek-privacy-policy.html) |
| Hébergeurs possibles via OpenRouter | API publique OpenRouter : `https://openrouter.ai/api/v1/models/deepseek/<modèle>/endpoints` | `docs/2026-10-19_openrouter-hebergeurs-*.json` (3 fichiers) |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Chez DeepSeek : aucun engagement de non-entraînement dans les conditions de plateforme ; la politique de confidentialité (applis grand public) prévoit l'entraînement avec droit d'opposition. Chez les autres hébergeurs : selon chacun ; OpenRouter permet d'exclure ceux qui entraînent (réglage de compte ou `data_collection: deny`). | [Conditions](https://cdn.deepseek.com/policies/en-US/deepseek-open-platform-terms-of-service.html) ; [OpenRouter, journalisation des fournisseurs](https://openrouter.ai/docs/guides/privacy/provider-logging) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Chez DeepSeek : Non trouvé pour l'API. Via OpenRouter : option `zdr` pour n'utiliser que des hébergeurs à zéro conservation. | [OpenRouter, sélection des fournisseurs](https://openrouter.ai/docs/guides/routing/provider-selection) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | DeepSeek collecte, traite et stocke en **République populaire de Chine**. Le 19/10/2026, OpenRouter liste 16 à 34 hébergeurs par modèle, dont des sociétés chinoises (Alibaba, Baidu, SiliconFlow, StreamLake) et américaines ou européennes (DeepInfra, Together, Fireworks, Nebius, Azure…). DeepSeek lui-même n'apparaît que pour `deepseek-v4-pro-0813`. Région UE : seulement via `eu.openrouter.ai` (forfait OpenRouter Business ou Enterprise). | [Confidentialité](https://cdn.deepseek.com/policies/en-US/deepseek-privacy-policy.html) ; copies JSON ; [OpenRouter](https://openrouter.ai/docs/guides/privacy/provider-logging) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | « Garanties appropriées si nécessaire », sans précision. Pas de SCC publiées, pas de DPF (Chine). | [Confidentialité](https://cdn.deepseek.com/policies/en-US/deepseek-privacy-policy.html) |
| Certifications (SOC 2 type II, ISO 27001/27017/27018/27701, ISO 42001, autres) | Non trouvé | — |
| Chiffrement en transit / au repos | Non trouvé | — |
| Délai de notification d'une violation de données | Non trouvé | — |
| À qui appartiennent les résultats générés ? | Au client : DeepSeek lui cède ses droits éventuels ; usage libre, y compris pour entraîner d'autres modèles. | [Conditions §4.2](https://cdn.deepseek.com/policies/en-US/deepseek-open-platform-terms-of-service.html) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Aucune ; le client indemnise DeepSeek, y compris pour ses utilisateurs finaux. | [Conditions §7](https://cdn.deepseek.com/policies/en-US/deepseek-open-platform-terms-of-service.html) |
| Limitation de responsabilité | Exclusions larges ; plafond chiffré : Non trouvé. | [Conditions §7](https://cdn.deepseek.com/policies/en-US/deepseek-open-platform-terms-of-service.html) |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | Oui : les conditions visent explicitement l'intégration pour des utilisateurs internes et externes. Le développeur est responsable de ses utilisateurs, doit leur faire respecter les règles de conduite DeepSeek, les informer, et est responsable de traitement de leurs données. Via OpenRouter, ce sont les conditions d'OpenRouter qui nous lient. | [Conditions §1, §3, §5.5](https://cdn.deepseek.com/policies/en-US/deepseek-open-platform-terms-of-service.html) |
| Âge minimum, contenus interdits, usages à haut risque | 18 ans (les mineurs doivent lire avec un tuteur) ; interdits par renvoi aux « Terms of Use », dont des contenus « politiquement sensibles » au sens chinois pour l'usage de la marque. | [Conditions](https://cdn.deepseek.com/policies/en-US/deepseek-open-platform-terms-of-service.html) |
| Marquage des contenus générés (filigrane, C2PA, métadonnées) | Non trouvé (texte) | — |
| AI Act : statut déclaré, signataire du Code de bonnes pratiques GPAI, documentation des modèles (model cards) | Non trouvé ; modèles à poids ouverts documentés sur Hugging Face. | — |
| Spécifique (voix, visages, données biométriques, mineurs, données de santé…) | Données transmises aux autorités chinoises possibles selon la loi applicable (politique de confidentialité). | [Confidentialité](https://cdn.deepseek.com/policies/en-US/deepseek-privacy-policy.html) |

## Points d'attention pour Portia
- **On ne sait pas aujourd'hui où partent les conversations** d'un utilisateur qui choisit DeepSeek : OpenRouter peut choisir DeepSeek (Chine) ou un hébergeur chinois (Alibaba, Baidu, SiliconFlow, StreamLake). Pour des clients de l'UE ou des données sensibles, c'est un transfert vers un pays sans décision d'adéquation et sans garanties publiées.
- **Réglages à faire côté OpenRouter** (au choix) : liste d'hébergeurs autorisés (`only`) limitée à des hébergeurs américains ou européens ; liste d'exclusion (`ignore`) des hébergeurs chinois ; `data_collection: deny` ; `zdr: true`. Le plus simple : le faire au niveau du compte OpenRouter (réglages de confidentialité), sans toucher au code.
- **Dire aux clients** que les modèles DeepSeek sont des modèles chinois à poids ouverts, et sur quels hébergeurs ils tournent.
- Pas de DPA, pas de certification, pas d'engagement de non-entraînement chez DeepSeek même : ne jamais router vers l'hébergeur « deepseek » pour des données clients.

## Fichiers du dossier
- `docs/2026-10-19_conditions-open-platform.html` — conditions de la plateforme API DeepSeek (29/04/2026).
- `docs/2026-10-19_politique-confidentialite.html` — politique de confidentialité DeepSeek (10/02/2026, stockage en Chine).
- `docs/2026-10-19_openrouter-hebergeurs-deepseek-v4-pro.json` — hébergeurs OpenRouter du modèle V4 Pro (16).
- `docs/2026-10-19_openrouter-hebergeurs-deepseek-v4-pro-0813.json` — hébergeurs du modèle V4 Pro 0813 (23, dont DeepSeek).
- `docs/2026-10-19_openrouter-hebergeurs-deepseek-v4.1-flash.json` — hébergeurs du modèle V4.1 Flash (34).
