# AI/ML API (aimlapi.com) — agrégateur de modèles, utilisé pour la composition musicale

Vérifié le 19/10/2026. Entité contractante : ambiguë. Les conditions désignent Boiler Labs FZ-LLC (société de zone franche, Émirats arabes unis) ; le pied de page et la politique de confidentialité citent aussi AIMLAPI OÜ (Estonie). Droit applicable / tribunal : droit estonien, tribunal de district de Harju (Estonie) ([conditions](https://aimlapi.com/terms-and-conditions)).

## Ce que Portia lui envoie
Les descriptions et paroles de morceaux à composer, pour le modèle `aimlapi/chirp-v3` (`src/Ai/Infrastructure/Services/Aimlapi/CompositionService.php`). « Chirp » est le nom des modèles musicaux de Suno selon des sources tierces : AI/ML API revend donc vraisemblablement un modèle d'un autre éditeur (à confirmer auprès d'AI/ML API).

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | https://aimlapi.com/terms-and-conditions (date de mise à jour non affichée) | `docs/2026-10-19_conditions.html` |
| Politique d'usage acceptable / interdits | Pas de politique séparée ; une phrase dans les conditions (pas d'usage illégal, abusif ou nuisible) | voir conditions |
| Politique de confidentialité | https://aimlapi.com/privacy-policy | `docs/2026-10-19_politique-confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | Non trouvé (cherché : /dpa → 404, conditions, confidentialité) | — |
| Liste des sous-traitants ultérieurs | Non trouvé (seul Stripe est cité, pour les paiements) | — |
| Trust center / page sécurité | Non trouvé | — |
| Certifications et rapports | Non trouvé | — |
| Conditions propres à l'IA / aux modèles, licences | Non trouvé (aucune mention des conditions des éditeurs des modèles revendus) | — |
| Engagement de service (SLA) / page de statut | Aucun : « aucune garantie » de qualité, stabilité ou disponibilité | [conditions](https://aimlapi.com/terms-and-conditions) |
| Contact DPO / sécurité / signalement d'abus | Adresse e-mail dans les conditions (masquée sur la page) | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non trouvé. La société peut « surveiller » l'usage pour améliorer le service. | [Conditions](https://aimlapi.com/terms-and-conditions) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | « Aussi longtemps que nécessaire » (données personnelles). Rien sur les prompts. | [Confidentialité](https://aimlapi.com/privacy-policy) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Non trouvé | — |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | Non trouvé (la politique se dit RGPD, avec AIMLAPI responsable de traitement) | [Confidentialité](https://aimlapi.com/privacy-policy) |
| Certifications (SOC 2 type II, ISO 27001/27017/27018/27701, ISO 42001, autres) | Non trouvé | — |
| Chiffrement en transit / au repos | Non trouvé | — |
| Délai de notification d'une violation de données | Non trouvé | — |
| À qui appartiennent les résultats générés ? | À l'utilisateur de l'API (« retain ownership »), sans garantie ; il est seul responsable de leur légalité. | [Conditions](https://aimlapi.com/terms-and-conditions) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Aucune ; c'est le client qui indemnise la société. | [Conditions](https://aimlapi.com/terms-and-conditions) |
| Limitation de responsabilité | Exclusion de toute responsabilité pour les dommages liés à l'API ; service « en l'état ». | [Conditions](https://aimlapi.com/terms-and-conditions) |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | Non traité : ni autorisé ni interdit explicitement. | [Conditions](https://aimlapi.com/terms-and-conditions) |
| Âge minimum, contenus interdits, usages à haut risque | Âge de la majorité ; données de moins de 18 ans non visées. Interdits détaillés : Non trouvé. | [Conditions](https://aimlapi.com/terms-and-conditions) ; [Confidentialité](https://aimlapi.com/privacy-policy) |
| Marquage des contenus générés (filigrane, C2PA, métadonnées) | Non trouvé | — |
| AI Act : statut déclaré, signataire du Code de bonnes pratiques GPAI, documentation des modèles (model cards) | Non trouvé | — |
| Spécifique (voix, visages, données biométriques, mineurs, données de santé…) | Non trouvé | — |

## Points d'attention pour Portia
- **Musique revendue sans chaîne de droits claire** : AI/ML API ne publie pas les conditions des éditeurs dont il revend les modèles. Pour de la musique destinée à des clients (publicité, diffusion), le risque droits d'auteur est réel et aucune garantie n'est donnée. Recommandation : passer par un fournisseur qui donne une licence commerciale écrite, ou obtenir d'AI/ML API la preuve de ses droits sur « chirp-v3 ».
- **Conditions très légères** (pas de DPA, pas de sécurité documentée, entité ambiguë entre Émirats et Estonie) : à éviter pour toute donnée personnelle.
- La société peut modifier conditions et prix à tout moment, et le service sans garantie de disponibilité.

## Fichiers du dossier
- `docs/2026-10-19_conditions.html` — conditions générales (Boiler Labs FZ-LLC, droit estonien).
- `docs/2026-10-19_politique-confidentialite.html` — politique de confidentialité (AIMLAPI OÜ).
