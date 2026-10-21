# Clipdrop (groupe Jasper) — génération d'images (texte vers image)

Vérifié le 19/10/2026. Entité contractante : non établie. Le site affiche « Copyright 2026 © InitML », le support est clipdrop-support@jasper.ai et la page API indique que Clipdrop « fait désormais partie de Jasper ». Droit applicable / tribunal : Non trouvé pour Clipdrop (les conditions Jasper, elles, relèvent du droit du Delaware).

## Ce que Portia lui envoie
Des prompts de génération d'images, sur `clipdrop-api.co/text-to-image/v1` (`src/Ai/Infrastructure/Services/Clipdrop/ImageGeneratorService.php`). Le fournisseur est peut-être désactivé dans l'administration : à vérifier.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | https://clipdrop.co/terms et https://clipdrop.co/terms-visitor : pages **vides** au 19/10/2026 (texte absent, même dans un navigateur). Conditions Jasper : https://www.jasper.ai/legal/terms (ne citent pas Clipdrop) | `docs/2026-10-19_jasper-conditions.html` |
| Politique d'usage acceptable / interdits | Non trouvé (cherché : clipdrop.co, pages légales, developers.jasper.ai) | — |
| Politique de confidentialité | https://clipdrop.co/privacy (page vide) ; Jasper : https://www.jasper.ai/legal/privacy | `docs/2026-10-19_jasper-confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | DPA Jasper : https://www.jasper.ai/legal/dpa (à signer avant d'envoyer des données personnelles, selon les conditions Jasper) ; application à Clipdrop : non confirmée | — |
| Liste des sous-traitants ultérieurs | Non trouvé | — |
| Trust center / page sécurité | trust.jasper.ai injoignable au 19/10/2026 | — |
| Certifications et rapports | Non trouvé | — |
| Conditions propres à l'IA / aux modèles, licences | Page API (modèle « bâti sur Stable Diffusion ») : https://clipdrop.co/apis ; documentation : https://developers.jasper.ai | `docs/2026-10-19_page-apis.html` |
| Engagement de service (SLA) / page de statut | Non trouvé | — |
| Contact DPO / sécurité / signalement d'abus | clipdrop-support@jasper.ai ; legal@jasper.ai (conditions Jasper) | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non trouvé pour Clipdrop. Les conditions Jasper permettent l'usage pour l'entraînement avec retrait sur demande à legal@jasper.ai ; application à Clipdrop non confirmée. | [Jasper conditions](https://www.jasper.ai/legal/terms) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Non trouvé | — |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Non trouvé | — |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | Non trouvé | — |
| Certifications (SOC 2 type II, ISO 27001/27017/27018/27701, ISO 42001, autres) | Non trouvé | — |
| Chiffrement en transit / au repos | Non trouvé | — |
| Délai de notification d'une violation de données | Non trouvé | — |
| À qui appartiennent les résultats générés ? | Non trouvé | — |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Non trouvé | — |
| Limitation de responsabilité | Non trouvé | — |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | Non trouvé (les conditions applicables ne sont pas lisibles) | — |
| Âge minimum, contenus interdits, usages à haut risque | Non trouvé | — |
| Marquage des contenus générés (filigrane, C2PA, métadonnées) | Non trouvé | — |
| AI Act : statut déclaré, signataire du Code de bonnes pratiques GPAI, documentation des modèles (model cards) | Non trouvé | — |
| Spécifique (voix, visages, données biométriques, mineurs, données de santé…) | Non trouvé | — |

## Points d'attention pour Portia
- **Aucune condition lisible** : on ne peut pas montrer à un client sur quelle base ses prompts sont traités. Recommandation : désactiver Clipdrop pour les clients, ou obtenir de Jasper les conditions et le DPA applicables à l'API Clipdrop.
- **Service en fin de vie probable** : la page API renvoie vers Jasper pour une « documentation à jour » ; risque d'arrêt sans préavis.
- Modèle « bâti sur Stable Diffusion » : les mêmes images peuvent être obtenues chez Stability, dont les conditions sont publiées (voir `stability/`).

## Fichiers du dossier
- `docs/2026-10-19_page-apis.html` — page des API Clipdrop (mention « fait partie de Jasper »).
- `docs/2026-10-19_jasper-conditions.html` — conditions de service Jasper (maison mère ; ne citent pas Clipdrop).
- `docs/2026-10-19_jasper-confidentialite.html` — politique de confidentialité Jasper.
