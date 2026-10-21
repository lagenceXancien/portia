# Luma AI — génération de vidéos (Ray) et d'images (Photon) dans le Studio

Vérifié le 19/10/2026. Entité contractante : Luma AI, Inc. (États-Unis). Droit applicable / tribunal : droit de Californie, tribunaux d'État et fédéraux du comté de San Mateo, Californie ([conditions entreprise](https://lumalabs.ai/legal/enterprise-terms-of-service)).

## Ce que Portia lui envoie
Les prompts, les images de départ et images de référence des utilisateurs (photos, parfois des visages), mises à disposition temporairement par Portia pour que Luma les télécharge ; Luma renvoie les vidéos et images par webhook (`src/Ai/Infrastructure/Services/Luma/`, modèles `ray-1-6`, `photon-1`, `photon-flash-1`).

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | Conditions API (MAJ 28/04/2026) : https://lumalabs.ai/legal/api-terms-of-use — conditions entreprise : https://lumalabs.ai/legal/enterprise-terms-of-service — conditions individuelles : https://lumalabs.ai/legal/terms-of-service | `docs/2026-10-19_conditions-api.html`, `_conditions-entreprise.html`, `_conditions-service.html` |
| Politique d'usage acceptable / interdits | Citée par les conditions API (« Acceptable Use Policy ») ; page séparée : Non trouvé (cherché : /legal/acceptable-use-policy, /legal/aup, learning-hub — 404). Les interdits figurent dans les conditions de service. | — |
| Politique de confidentialité | https://lumalabs.ai/legal/privacy-policy | `docs/2026-10-19_politique-confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | https://lumalabs.ai/learning-hub/legal/enterprise-dpa (s'applique aux clients personnes morales) | `docs/2026-10-19_dpa-entreprise.html` |
| Liste des sous-traitants ultérieurs | https://lumalabs.ai/legal/subprocessors (MAJ 04/10/2026 ; inclut Anthropic, AWS, Black Forest Labs, BytePlus, ElevenLabs…) | `docs/2026-10-19_sous-traitants.html` |
| Trust center / page sécurité | Non trouvé (cherché : trust.lumalabs.ai injoignable, recherche web) | — |
| Certifications et rapports | Non trouvé (cherché : site, DPA, recherche web « Luma SOC 2 ») | — |
| Conditions propres à l'IA / aux modèles, licences | Conditions API (non-entraînement, obligations envers nos utilisateurs) | voir conditions API |
| Engagement de service (SLA) / page de statut | Non trouvé (cherché : conditions API et entreprise, site) | — |
| Contact DPO / sécurité / signalement d'abus | Non trouvé en page publique (cherché : confidentialité, conditions) | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non pour l'API : Luma s'engage à ne pas utiliser les entrées ni les sorties de l'API pour entraîner ou affiner ses modèles, même si ses conditions générales disent le contraire. | [Conditions API §10](https://lumalabs.ai/legal/api-terms-of-use) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Luma fixe librement des durées maximales de conservation et n'est pas responsable d'un effacement. En fin de contrat : 30 jours pour exporter, puis effacement possible ; effacement sur demande écrite ; copies de sauvegarde possibles. Option zéro conservation : Non trouvé. | [Conditions entreprise](https://lumalabs.ai/legal/enterprise-terms-of-service) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Sous-traitants majoritairement aux États-Unis (AWS, Cloudflare…) et BytePlus (Singapour). Région UE : Non trouvé. | [Sous-traitants](https://lumalabs.ai/legal/subprocessors) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | SCC UE 2021 prévues par le DPA. DPF : Non trouvé. | [DPA](https://lumalabs.ai/learning-hub/legal/enterprise-dpa) |
| Certifications (SOC 2 type II, ISO 27001/27017/27018/27701, ISO 42001, autres) | Non trouvé (cherché : site, DPA, recherche web) | — |
| Chiffrement en transit / au repos | Oui selon l'annexe sécurité du DPA (chiffrement au repos sous contrôle de Luma, chiffrement ou tunnel en transit). | [DPA, annexe](https://lumalabs.ai/learning-hub/legal/enterprise-dpa) |
| Délai de notification d'une violation de données | « Sans retard injustifié » ; si en retard, avec les raisons du retard. | [DPA §6.4](https://lumalabs.ai/learning-hub/legal/enterprise-dpa) |
| À qui appartiennent les résultats générés ? | Au client : Luma lui cède ses droits sur les sorties (hors droits de tiers). | [Conditions entreprise](https://lumalabs.ai/legal/enterprise-terms-of-service) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Oui : Luma défend le client si le service (y compris ses données d'entraînement) viole un droit de propriété intellectuelle, avec exclusions. En sens inverse, le client indemnise Luma pour ses intégrations et ses utilisateurs. | [Conditions entreprise](https://lumalabs.ai/legal/enterprise-terms-of-service) ; [Conditions API, indemnisation propre à l'API](https://lumalabs.ai/legal/api-terms-of-use) |
| Limitation de responsabilité | Montant payé pour le service en cause sur les 12 mois précédents ; plafond plus élevé (« supercap ») pour une fuite de données due à Luma. | [Conditions entreprise](https://lumalabs.ai/legal/enterprise-terms-of-service) |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | Intégration permise dans nos services. Interdit de revendre ou proposer le service « en marque blanche » comme produit autonome sans accord écrit. Nos utilisateurs doivent être liés par des conditions au moins aussi strictes que la politique d'usage de Luma ; on doit leur dire que les sorties sont générées par IA ; Luma peut exiger la mention « Powered by Luma ». Interdit d'utiliser les sorties pour entraîner un modèle. | [Conditions API §4-6](https://lumalabs.ai/legal/api-terms-of-use) |
| Âge minimum, contenus interdits, usages à haut risque | 18 ans (13-18 ans avec accord parental, conditions individuelles). Interdits : voir conditions de service (politique d'usage séparée non trouvée). | [Conditions de service](https://lumalabs.ai/legal/terms-of-service) |
| Marquage des contenus générés (filigrane, C2PA, métadonnées) | Luma se réserve le droit d'ajouter filigranes, « content credentials » ou métadonnées de provenance ; interdit de les retirer. | [Conditions de service](https://lumalabs.ai/legal/terms-of-service) |
| AI Act : statut déclaré, signataire du Code de bonnes pratiques GPAI, documentation des modèles (model cards) | Non trouvé (cherché : site, recherche web) | — |
| Spécifique (voix, visages, données biométriques, mineurs, données de santé…) | Rien de spécifique trouvé sur les visages ou la biométrie dans les conditions API. | — |

## Points d'attention pour Portia
- **Mention « généré par IA »** : obligation contractuelle envers nos utilisateurs ; à prévoir dans nos conditions et, si possible, dans l'interface.
- **Nos conditions doivent reprendre la politique d'usage de Luma** ; or cette politique n'est pas publiée à une adresse stable : demander le texte à Luma.
- **Pas de certification publique** (SOC 2, ISO) trouvée : à demander avant un client exigeant.
- **Photos de personnes** envoyées comme images de départ : Luma ne donne aucune règle publique dédiée ; c'est à nous d'encadrer le consentement.
- Point fort : engagement clair de non-entraînement sur l'API et indemnisation propriété intellectuelle (dans les conditions entreprise).

## Fichiers du dossier
- `docs/2026-10-19_conditions-api.html` — conditions de l'API (MAJ 28/04/2026).
- `docs/2026-10-19_conditions-entreprise.html` — conditions entreprise (propriété, responsabilité, droit applicable).
- `docs/2026-10-19_conditions-service.html` — conditions de service individuelles (filigranes, interdits).
- `docs/2026-10-19_politique-confidentialite.html` — politique de confidentialité.
- `docs/2026-10-19_dpa-entreprise.html` — accord de traitement des données (SCC, notification, sécurité).
- `docs/2026-10-19_sous-traitants.html` — liste des sous-traitants (MAJ 04/10/2026).
