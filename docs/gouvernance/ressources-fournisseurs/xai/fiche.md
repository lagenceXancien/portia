# xAI (Grok) — modèles de texte, génération et retouche d'images, vidéo

Vérifié le 19/10/2026. Entité contractante : SpaceXAI LLC (nom commercial affiché « SpaceXSI » sur x.ai à cette date ; anciennement xAI), États-Unis. Droit applicable / tribunal : droit du Texas, compétence exclusive des tribunaux d'État et fédéraux du comté de Wichita, Texas ([conditions entreprise](https://x.ai/legal/terms-of-service-enterprise), MAJ 14/08/2026).

## Ce que Portia lui envoie
Les conversations et documents envoyés au modèle Grok (API `/v1/responses`), les prompts et images à retoucher (`/v1/images/generations`, `/v1/images/edits`), et les demandes de vidéo avec leurs images de départ ; les résultats reviennent par webhook (`src/Ai/Infrastructure/Services/xAi/`).

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | Conditions entreprise (MAJ 14/08/2026, valent pour l'API) : https://x.ai/legal/terms-of-service-enterprise | `docs/2026-10-19_conditions-entreprise.html` |
| Politique d'usage acceptable / interdits | https://x.ai/legal/acceptable-use-policy (en vigueur au 14/08/2026) | `docs/2026-10-19_politique-usage-acceptable.html` |
| Politique de confidentialité | https://x.ai/legal/privacy-policy | `docs/2026-10-19_politique-confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | https://x.ai/legal/data-processing-addendum (s'applique automatiquement) | `docs/2026-10-19_dpa.html` |
| Liste des sous-traitants ultérieurs | https://x.ai/legal/subprocessor-list (presque tous aux États-Unis ; une filiale au Royaume-Uni) | `docs/2026-10-19_sous-traitants.html` |
| Trust center / page sécurité | Page sécurité : https://x.ai/security ; trust center : https://trust.x.ai (accès sur formulaire ; contact trustcenter@x.ai) | `docs/2026-10-19_page-securite.html` |
| Certifications et rapports | Non visibles publiquement : le trust center demande un formulaire d'accès. Pour les obtenir : demander l'accès sur https://trust.x.ai ou écrire à trustcenter@x.ai. | — |
| Conditions propres à l'IA / aux modèles, licences | Comprises dans les conditions entreprise (contenus, zéro conservation, entraînement) | voir conditions |
| Engagement de service (SLA) / page de statut | Page de statut citée sur x.ai/security ; SLA public : Non trouvé (dépend du bon de commande) | — |
| Contact DPO / sécurité / signalement d'abus | trustcenter@x.ai ; signalement de vulnérabilité depuis https://x.ai/security | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non : xAI n'utilise pas les contenus (entrées et sorties) pour entraîner ses modèles ni développer de nouveaux produits, sous réserve des réglages choisis par le client. Il peut utiliser des données anonymisées et agrégées, sauf en mode zéro conservation. | [Conditions entreprise, « User Content »](https://x.ai/legal/terms-of-service-enterprise) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Effacement automatique au plus tard 30 jours après la fin de la session, sauf conservation légale ou pour la sécurité et la modération. Option ZDR (API « ZDR-Enabled ») : contenus effacés au plus tard une heure après la requête, sans journaux ni sauvegardes. | [Conditions entreprise, « User Content »](https://x.ai/legal/terms-of-service-enterprise) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | États-Unis (sous-traitants et infrastructure). Région UE : Non trouvé (cherché : docs, page sécurité, conditions). | [Sous-traitants](https://x.ai/legal/subprocessor-list) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | SCC UE 2021 prévues par le DPA. DPF : Non trouvé. | [DPA](https://x.ai/legal/data-processing-addendum) |
| Certifications (SOC 2 type II, ISO 27001/27017/27018/27701, ISO 42001, autres) | Non trouvé en public (trust center sur formulaire) | [Trust center](https://trust.x.ai) |
| Chiffrement en transit / au repos | TLS en transit ; chiffrement au repos des archives clients sur S3 (clés gérées par Amazon). | [Sécurité](https://x.ai/security) |
| Délai de notification d'une violation de données | Sans retard injustifié et si possible sous 48 heures. | [DPA](https://x.ai/legal/data-processing-addendum) |
| À qui appartiennent les résultats générés ? | Au client, à titre perpétuel (xAI lui cède ses droits). | [Conditions entreprise, « User Content »](https://x.ai/legal/terms-of-service-enterprise) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Oui : xAI défend le client si l'usage autorisé du service viole un droit de propriété intellectuelle. Exclusions : services intégrés (« Bundled Services ») du client, sorties provoquées volontairement pour être contrefaisantes, etc. | [Conditions entreprise §9.1](https://x.ai/legal/terms-of-service-enterprise) |
| Limitation de responsabilité | Total des sommes payées et dues sur les 12 mois précédents, avec exceptions. | [Conditions entreprise](https://x.ai/legal/terms-of-service-enterprise) |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | Oui : les conditions autorisent à intégrer les API dans nos produits (« Bundled Service ») et à les distribuer à nos utilisateurs finaux. Nous restons responsables d'eux. Nous devons avoir avec eux des conditions et une politique d'usage au moins aussi protectrices que celles de xAI, et couper un utilisateur sur demande raisonnable. | [Conditions entreprise, « Products and Services »](https://x.ai/legal/terms-of-service-enterprise) |
| Âge minimum, contenus interdits, usages à haut risque | 18 ans. Interdits : dénuder ou sexualiser l'image d'une vraie personne, contenus pornographiques avec des personnes réelles, diffamation, usurpation, retirer filigranes ou métadonnées, revendre des sorties, conseils financiers réglementés, etc. | [Conditions entreprise](https://x.ai/legal/terms-of-service-enterprise) ; [AUP](https://x.ai/legal/acceptable-use-policy) |
| Marquage des contenus générés (filigrane, C2PA, métadonnées) | La politique interdit de retirer « métadonnées de provenance ou filigranes » intégrés ; le détail du marquage (C2PA ou non) : Non trouvé. Interdit de présenter une sortie comme humaine. | [AUP](https://x.ai/legal/acceptable-use-policy) ; [Conditions entreprise, « User Content »](https://x.ai/legal/terms-of-service-enterprise) |
| AI Act : statut déclaré, signataire du Code de bonnes pratiques GPAI, documentation des modèles (model cards) | xAI a annoncé le 31/07/2025 signer seulement le chapitre « sécurité et sûreté » du Code GPAI, pas les chapitres transparence et droit d'auteur (source : presse, à confirmer sur la liste officielle de la Commission). | [Liste officielle à vérifier](https://digital-strategy.ec.europa.eu/en/policies/gpai-code-practice) |
| Spécifique (voix, visages, données biométriques, mineurs, données de santé…) | Le client s'engage à ne pas envoyer de données personnelles hors de l'API à zéro conservation (ZDR). Un BAA (santé, États-Unis) existe. | [Conditions entreprise, « Privacy ; Use of ZDR »](https://x.ai/legal/terms-of-service-enterprise) |

## Points d'attention pour Portia
- **Clause données personnelles très exigeante** : le client garantit ne pas envoyer de données personnelles sauf via l'API à zéro conservation. Les conversations de nos utilisateurs en contiennent souvent. Activer ZDR sur le compte xAI (et vérifier que les fonctions utilisées le supportent), ou faire lever cette clause par écrit.
- **Revente autorisée**, à condition que nos conditions utilisateurs reprennent les interdits de xAI (images de vraies personnes, contenus sexuels, etc.).
- **Retouche d'images de vraies personnes** : la politique d'usage xAI est stricte ; nos conditions et notre modération doivent suivre.
- **Pas de certification visible et pas de région UE** : demander l'accès au trust center pour le dossier client.
- **Changement de nom de la société** (SpaceXAI LLC) : vérifier l'entité sur les factures et contrats.

## Fichiers du dossier
- `docs/2026-10-19_conditions-entreprise.html` — conditions entreprise et API (MAJ 14/08/2026).
- `docs/2026-10-19_politique-usage-acceptable.html` — politique d'usage acceptable.
- `docs/2026-10-19_politique-confidentialite.html` — politique de confidentialité.
- `docs/2026-10-19_dpa.html` — accord de traitement des données (SCC, 48 h).
- `docs/2026-10-19_sous-traitants.html` — liste des sous-traitants.
- `docs/2026-10-19_page-securite.html` — page sécurité (chiffrement, journaux d'audit).
