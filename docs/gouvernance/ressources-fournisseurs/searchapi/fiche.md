# SearchAPI.io — recherche YouTube des Agents

Vérifié le 19/10/2026. Entité contractante : SearchApi, LLC, 447 Broadway, 2nd Floor, 376, New York, NY 10013 (États-Unis). Droit applicable / tribunal : droit de l'État de New York, tribunaux du comté de New York (conditions du 11/04/2026).

## Ce que Portia lui envoie
Les requêtes de l'outil YouTube des Agents (`https://www.searchapi.io/api/`) : mots-clés et identifiants de vidéos. Pas de fichiers.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | https://www.searchapi.io/legal/terms (11/04/2026) | docs/2026-10-19_conditions.html |
| Politique d'usage acceptable / interdits | Dans les conditions (« Prohibited uses ») | docs/2026-10-19_conditions.html |
| Politique de confidentialité | https://www.searchapi.io/legal/privacy (11/04/2026) | docs/2026-10-19_confidentialite.html |
| Accord de traitement des données (DPA / avenant RGPD) | https://www.searchapi.io/legal/dpa (en vigueur au 31/03/2026, s'applique automatiquement) | docs/2026-10-19_dpa.html |
| Liste des sous-traitants ultérieurs | https://www.searchapi.io/legal/subprocessors (AWS, Stripe, SendGrid, Kit, Rewardful, reCAPTCHA, Honeybadger, Intercom ; tous aux États-Unis) | docs/2026-10-19_sous-traitants.html |
| Trust center / page sécurité | https://security.searchapi.io (rendu en JavaScript, contenu non lisible) | — |
| Certifications et rapports | SOC 2 Type II et ISO 27001 déclarés dans le DPA ; rapports réservés à l'offre Enterprise | docs/2026-10-19_dpa.html |
| Conditions propres à l'IA / aux modèles, licences | « Legal Protection Guarantee » (bouclier juridique US) dans les conditions | docs/2026-10-19_conditions.html |
| Engagement de service (SLA) / page de statut | 99,9 % de disponibilité sur toutes les offres, crédit de 100 % du mois si non tenu | docs/2026-10-19_conditions.html |
| Contact DPO / sécurité / signalement d'abus | privacy@searchapi.io (droits RGPD) ; support@searchapi.io ; pas de DPO | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non trouvé. | — |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Caches de résultats purgés « selon un calendrier standard » (durée non chiffrée) ; journaux « pour une durée limitée » ; suppression du compte sous 30 jours sur demande. ZDR : non trouvée. | Confidentialité ; DPA §9.3 |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | États-Unis, pas de région UE. | DPA §6.1 |
| Transferts hors UE : SCC, DPF ? | SCC intégrées (avec adaptations UK et suisse) ; DPF invoqué « le cas échéant », certification non affirmée. | DPA |
| Certifications | SOC 2 Type II, ISO 27001 (déclarés, rapports en Enterprise). | DPA |
| Chiffrement en transit / au repos | TLS ; sauvegardes chiffrées ; base **généralement non chiffrée au repos**. | Confidentialité |
| Délai de notification d'une violation de données | « Sans retard injustifié », par e-mail au compte. | DPA |
| À qui appartiennent les résultats générés ? | Données tierces : licence éventuellement nécessaire pour les réutiliser. | Conditions |
| Garantie / indemnisation droits d'auteur | « Legal Protection Guarantee » : SearchApi assume certaines réclamations US liées à sa propre collecte, plafond 2 M$ par an, offres Production et plus, hors usage que nous faisons des données. | Conditions |
| Limitation de responsabilité | Plafond = sommes payées sur 12 mois. | Conditions |
| Droit d'intégrer et de revendre ? Répercuter ses règles ? | Interdiction de « revendre, redistribuer ou proposer » le service à un tiers sans accord écrit. | Conditions |
| Âge minimum, contenus interdits, usages à haut risque | Interdits : usage illicite, contrefaçon, harcèlement, code malveillant, contournement de sécurité, revente. Âge : non trouvé. | Conditions |
| Marquage des contenus générés | Sans objet. | — |
| AI Act | Sans objet / non trouvé. | — |
| Spécifique | Sous-traitants notifiés 30 jours à l'avance, droit d'objection. | DPA §5.3-5.4 |

## Points d'attention pour Portia
- Clause de **non-revente** : faire confirmer par écrit que l'outil YouTube servi à nos clients via Portia est autorisé.
- Base non chiffrée au repos et durées de conservation non chiffrées : éviter les données personnelles dans les requêtes.
- Le bouclier juridique ne s'applique qu'à partir de l'offre Production : vérifier notre offre.

## Fichiers du dossier
- docs/2026-10-19_conditions.html — conditions d'utilisation (11/04/2026)
- docs/2026-10-19_confidentialite.html — politique de confidentialité (11/04/2026)
- docs/2026-10-19_dpa.html — DPA automatique (31/03/2026)
- docs/2026-10-19_sous-traitants.html — liste des sous-traitants
