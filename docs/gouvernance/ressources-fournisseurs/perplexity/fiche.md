# Perplexity — modèles de recherche web (Sonar), servis via OpenRouter

Vérifié le 19/10/2026. Entité contractante : **aucune avec Perplexity directement** : Portia appelle OpenRouter, qui est le client API de Perplexity. Pour mémoire, l'API Perplexity est fournie par Perplexity AI, Inc. (États-Unis), sous droit californien, tribunaux du comté de San Francisco ([conditions API §11.1](https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service), MAJ 23/01/2026).

## Ce que Portia lui envoie
Les questions des utilisateurs et le contexte de conversation envoyé aux modèles `perplexity/sonar` et `perplexity/sonar-reasoning-pro` ; Perplexity fait ensuite des recherches sur le web. Le 19/10/2026, Perplexity est le **seul** hébergeur de ces modèles sur OpenRouter (copies JSON dans `docs/`).

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | Conditions API (MAJ 23/01/2026) : https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service | Lien seul (page protégée par un défi anti-robot, lue dans un navigateur) |
| Politique d'usage acceptable / interdits | https://www.perplexity.ai/hub/legal/aup (intégrée aux conditions API) | Lien seul (même raison) |
| Politique de confidentialité | https://www.perplexity.ai/hub/legal/privacy-policy | Lien seul (même raison) |
| Accord de traitement des données (DPA / avenant RGPD) | https://www.perplexity.ai/hub/legal/dpa (MAJ 08/07/2025, intégré aux conditions API) | Lien seul (même raison) |
| Liste des sous-traitants ultérieurs | https://trust.perplexity.ai/subprocessors (Airbyte, Amazon Bedrock, AWS, Anthropic… aux États-Unis) | Lien seul |
| Trust center / page sécurité | https://trust.perplexity.ai (Vanta ; contact grc@perplexity.ai) | Lien seul (page JavaScript) |
| Certifications et rapports | SOC 2 (rapport Type 2), ISO/IEC 27001:2022, HIPAA (évaluation d'écart), PCI DSS SAQ A, FedRAMP 20x Low ; documents à demander au trust center | Lien seul |
| Conditions propres à l'IA / aux modèles, licences | Liste des modèles tiers et de leurs conditions : https://www.perplexity.ai/hub/legal/third-party-models (citée §2.6) | Lien seul |
| Engagement de service (SLA) / page de statut | Non trouvé (cherché : conditions API, trust center) | — |
| Contact DPO / sécurité / signalement d'abus | api@perplexity.ai ; legal-notices@perplexity.ai ; grc@perplexity.ai | — |
| Hébergeurs via OpenRouter | API publique OpenRouter | `docs/2026-10-19_openrouter-hebergeurs-sonar.json`, `docs/2026-10-19_openrouter-hebergeurs-sonar-reasoning-pro.json` |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non : Perplexity ne doit pas utiliser (ni laisser utiliser) le contenu client pour entraîner ou améliorer des modèles d'IA générative. Il garde les « données d'usage » anonymisées. | [Conditions API §2.3.3, §3.3](https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Données personnelles des entrées conservées jusqu'à leur suppression par le client ou 30 jours après la fin du service ; effacement dans les 30 jours après la fin du contrat. Option zéro conservation : Non trouvé (à vérifier via OpenRouter, option `zdr`). | [DPA](https://www.perplexity.ai/hub/legal/dpa) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | États-Unis (AWS, Amazon Bedrock, Anthropic…). Région UE : Non trouvé. | [Sous-traitants](https://trust.perplexity.ai/subprocessors) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | SCC UE 2021, modules 2 et 3, et avenant UK. DPF : Non trouvé. | [DPA](https://www.perplexity.ai/hub/legal/dpa) |
| Certifications (SOC 2 type II, ISO 27001/27017/27018/27701, ISO 42001, autres) | SOC 2 Type 2, ISO 27001:2022, PCI DSS SAQ A, FedRAMP 20x Low ; HIPAA (BAA sur signature). ISO 42001 : Non trouvé. | [Trust center](https://trust.perplexity.ai) |
| Chiffrement en transit / au repos | Contrôle « Data encryption utilized » au trust center ; détail : Non trouvé. | [Trust center](https://trust.perplexity.ai) |
| Délai de notification d'une violation de données | Sans retard injustifié après en avoir eu connaissance. | [DPA](https://www.perplexity.ai/hub/legal/dpa) |
| À qui appartiennent les résultats générés ? | Au client ; Perplexity lui cède tout droit éventuel. Les réponses peuvent reprendre des contenus du web et ne sont pas uniques. | [Conditions API §2.3.1-2.3.2](https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Oui : Perplexity défend le client si le service ou les réponses violent un droit de propriété intellectuelle, sauf combinaison avec nos produits, usage particulier, etc. Rien pendant un essai gratuit. | [Conditions API §9.2, §10.4](https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service) |
| Limitation de responsabilité | Sommes payées sur les 12 mois précédents ; pas de dommages indirects. | [Conditions API §8.3](https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service) |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | Pour un client API direct : oui, afficher les réponses dans ses applications ; les utilisateurs finaux doivent respecter la politique d'usage ; Perplexity peut couper une application qui le concurrence. Pour Portia, la question se règle dans le contrat OpenRouter (voir `openrouter/`). | [Conditions API §2.1, §2.4-2.5](https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service) |
| Âge minimum, contenus interdits, usages à haut risque | Pas de données de santé protégées sans BAA. Interdits : voir la politique d'usage (non copiée). Ne pas se fier aux réponses pour des conseils médicaux, juridiques ou financiers. | [Conditions API §6.2, §8.2](https://www.perplexity.ai/hub/legal/perplexity-api-terms-of-service) |
| Marquage des contenus générés (filigrane, C2PA, métadonnées) | Sans objet (texte) ; réponses accompagnées de sources citées. | — |
| AI Act : statut déclaré, signataire du Code de bonnes pratiques GPAI, documentation des modèles (model cards) | Non trouvé (cherché : trust center, conditions) | — |
| Spécifique (voix, visages, données biométriques, mineurs, données de santé…) | Les questions des utilisateurs déclenchent des recherches web : un nom ou une donnée personnelle tapée peut partir dans une recherche. | — |

## Points d'attention pour Portia
- **Contrat indirect** : nous n'avons aucun lien avec Perplexity ; nos droits dépendent des conditions OpenRouter et de ce qu'OpenRouter a signé avec Perplexity.
- **Données aux États-Unis**, sans région UE trouvée.
- **Réponses tirées du web** : elles peuvent reprendre des contenus protégés ; Perplexity indemnise un client direct, mais nous ne sommes pas client direct.
- Prévenir les utilisateurs que leurs questions servent de requêtes de recherche web.

## Fichiers du dossier
- `docs/2026-10-19_openrouter-hebergeurs-sonar.json` — hébergeurs OpenRouter du modèle Sonar (Perplexity seul).
- `docs/2026-10-19_openrouter-hebergeurs-sonar-reasoning-pro.json` — hébergeurs du modèle Sonar Reasoning Pro (Perplexity seul).
- Les pages légales de perplexity.ai n'ont pas pu être copiées : elles renvoient un défi anti-robot aux téléchargements automatiques (lues dans un navigateur le 19/10/2026).
