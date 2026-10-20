# Serper.dev — recherche Google des Agents et de la Veille

Vérifié le 19/10/2026. Entité contractante : non nommée (cherché : conditions, confidentialité, page d'accueil ; le site dit seulement « Serper »). Droit applicable / tribunal : droit du Royaume-Uni, tribunal non précisé (conditions du 29/05/2024).

## Ce que Portia lui envoie
Les requêtes de recherche Google formulées par les Agents (outil Google Search) et par la Veille (`https://google.serper.dev/search`). Pas de fichiers ; les requêtes peuvent reprendre des noms ou sujets tirés des conversations.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | https://serper.dev/terms (29/05/2024) | docs/2026-10-19_conditions.html |
| Politique d'usage acceptable / interdits | Dans les conditions | docs/2026-10-19_conditions.html |
| Politique de confidentialité | https://serper.dev/privacy (revue le 05/11/2025) | docs/2026-10-19_confidentialite.html |
| Accord de traitement des données (DPA / avenant RGPD) | Non trouvé (cherché : https://serper.dev/dpa → 404, conditions, confidentialité). La politique dit que Serper agit en sous-traitant pour les données de ses clients. | — |
| Liste des sous-traitants ultérieurs | Non trouvée (seulement des catégories : hébergement, paiement, e-mail…) | — |
| Trust center / page sécurité | Non trouvé | — |
| Certifications et rapports | Aucune trouvée | — |
| Conditions propres à l'IA / aux modèles, licences | Sans objet ; Serper n'est pas affilié à Google et fournit des résultats collectés sur le web | docs/2026-10-19_conditions.html |
| Engagement de service (SLA) / page de statut | Aucun SLA (service « as is ») ; statut : non trouvé | — |
| Contact DPO / sécurité / signalement d'abus | privacy@serper.dev (adresse masquée sur la page, décodée) ; pas de DPO | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non trouvé. | — |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Les requêtes API ne sont pas mentionnées ; données de compte gardées pendant la relation puis selon obligations légales. Pas d'option ZDR trouvée. | Confidentialité |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | « Opère mondialement », données possiblement hors EEE ; pas de choix de région. | Confidentialité |
| Transferts hors UE : SCC, DPF ? | Décision d'adéquation ou SCC ; DPF non mentionné. | Confidentialité |
| Certifications | Aucune trouvée. | — |
| Chiffrement en transit / au repos | SSL et « serveurs sécurisés » ; au repos non précisé. | Confidentialité |
| Délai de notification d'une violation de données | Non trouvé. | — |
| À qui appartiennent les résultats générés ? | Les contenus tiers restent à leurs auteurs ; licence nécessaire pour réutiliser un contenu protégé. | Conditions |
| Garantie / indemnisation droits d'auteur | Indemnisation réciproque limitée à l'usage et aux manquements de chaque partie ; pas de garantie sur la collecte. | Conditions |
| Limitation de responsabilité | Plafond = sommes dues et payables ; exclusion des pertes indirectes (dont perte de données). | Conditions |
| Droit d'intégrer et de revendre ? Répercuter ses règles ? | Service B2B, pas grand public ; revente et intégration non traitées. Interdit de masquer la source ou les attributions des données. | Conditions |
| Âge minimum, contenus interdits, usages à haut risque | Âge non précisé ; interdits : rétro-ingénierie, comptes multiples, contournement des limites, fausse attribution des données. | Conditions |
| Marquage des contenus générés | Sans objet. | — |
| AI Act | Sans objet / non trouvé. | — |
| Spécifique | Remboursement possible sous 7 jours ou si moins de 20 % des crédits utilisés. | Conditions |

## Points d'attention pour Portia
- **Fournisseur le plus opaque du lot** : entité non nommée, pas de DPA, pas de liste de sous-traitants, pas de certification. Demander à privacy@serper.dev l'identité juridique et un DPA, ou basculer vers un équivalent mieux documenté (SearchAPI publie DPA, SLA et sous-traitants).
- Éviter que les requêtes envoyées contiennent des données personnelles de clients.
- Résultats Google collectés par un tiers non affilié : risque juridique résiduel sur la collecte, sans garantie de Serper.

## Fichiers du dossier
- docs/2026-10-19_conditions.html — conditions d'utilisation (29/05/2024)
- docs/2026-10-19_confidentialite.html — politique de confidentialité (05/11/2025)
