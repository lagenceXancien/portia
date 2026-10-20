# Union européenne — Règlement sur l'IA (AI Act) et textes d'application

Vérifié le 19/10/2026. Retour au [sommaire](fiche.md).

## Pourquoi Portia est concernée
Portia n'est pas établie dans l'UE, mais l'AI Act s'applique aussi :
- au fournisseur qui met un système d'IA sur le marché de l'UE sous son nom, où qu'il soit établi (art. 2(1)(a)) ;
- au fournisseur ou déployeur hors UE quand le résultat du système est utilisé dans l'UE (art. 2(1)(c)).

Dès qu'un client établi dans l'UE utilise Portia, ou que des contenus générés par Portia sont diffusés dans l'UE, Portia doit se conformer.
Les lignes directrices sur l'article 50 (§ 10) le disent pour un chatbot, un générateur d'images ou un agent proposé sous sa propre marque à des professionnels :
« The company is a provider responsible for compliance » (fournisseur responsable de la transparence), qu'il soit gratuit ou payant, dans l'UE ou hors UE.

Rôles pour Portia :
- **Fournisseur d'un système d'IA** (chat, agents, studios image/vidéo/son) : Portia, sous sa marque.
- **Fournisseur d'un modèle d'IA à usage général (GPAI)** : les fournisseurs tiers (OpenAI, Google, Anthropic, Black Forest Labs, etc.), pas Portia. Portia ne devient fournisseur GPAI que si elle modifie elle-même un modèle de façon importante (voir les lignes directrices GPAI).
- **Déployeur** : les clients de Portia (agences, annonceurs) qui utilisent les contenus dans un cadre professionnel. L'Agence X est aussi déployeuse pour son propre usage.

## 1. Règlement (UE) 2024/1689 (AI Act)
| | |
|---|---|
| Intitulé officiel | Règlement (UE) 2024/1689 du Parlement européen et du Conseil du 13 juin 2024 établissant des règles harmonisées concernant l'intelligence artificielle (règlement sur l'intelligence artificielle) |
| Référence | JO L, 2024/1689, 12/07/2024 — ELI : http://data.europa.eu/eli/reg/2024/1689/oj |
| En vigueur | 1er août 2024 ; applicable en général depuis le 2 août 2026 |
| Autorités | Bureau de l'IA (Commission) pour les modèles GPAI ; autorités nationales de surveillance du marché pour les systèmes (sanctions applicables depuis le 2 août 2025) |
| Lien officiel | https://eur-lex.europa.eu/eli/reg/2024/1689/oj/fra |
| Copie locale | Aucune : EUR-Lex renvoie un défi anti-robot (HTTP 202) à curl, y compris par l'ELI et par le Cellar. Page de synthèse de la Commission sauvegardée : `docs/2026-10-19_ue-ai-act-cadre-reglementaire.html` |

Ce que ça impose concrètement à Portia :
- **Art. 4 — maîtrise de l'IA** : prendre des mesures pour que le personnel, et les personnes qui utilisent les systèmes pour le compte de l'entreprise, aient une compréhension suffisante de l'IA. Pas de certificat exigé. Un registre interne des formations suffit (Q&R de la Commission, mise à jour du 27/07/2026). L'Omnibus a supprimé l'exigence d'un niveau « suffisant » garanti, mais l'obligation reste.
- **Art. 5 — pratiques interdites** (depuis le 2 février 2025) : manipulation nuisible, exploitation des vulnérabilités, notation sociale, reconnaissance des émotions au travail et à l'école, catégorisation biométrique sensible, constitution de bases de reconnaissance faciale par moissonnage, etc. Portia doit l'interdire dans ses conditions et le surveiller (agents, analyse de visages).
- **Art. 50 — transparence** (depuis le 2 août 2026) :
  - 50(1) : dire aux personnes qu'elles parlent à une IA (chat, agents, voix), sauf si c'est évident. L'information doit apparaître dès la première interaction.
  - 50(2) : **marquer** les sons, images, vidéos et textes générés dans un format lisible par machine, et **permettre leur détection**. Portia peut s'appuyer sur le marquage du fournisseur du modèle, mais reste responsable de prouver la conformité (lignes directrices § 74).
  - 50(4) : obligations des **déployeurs**, donc des clients : signaler les hypertrucages (deepfakes) et les textes publiés sur des sujets d'intérêt public, sauf relecture humaine avec responsabilité éditoriale.
  - 50(5) : l'information doit être claire, accessible et donnée au plus tard à la première exposition.
- **Haut risque (annexe III)** : Portia n'est pas visée par défaut. Elle le devient si un client l'utilise pour du recrutement, de l'éducation, du crédit, etc. Le prévoir dans les conditions (usage interdit ou encadré).
- **Sanctions (art. 99)** : jusqu'à 35 M€ ou 7 % du CA mondial (pratiques interdites) ; 15 M€ ou 3 % (autres obligations, dont l'art. 50) ; 7,5 M€ ou 1 % (informations inexactes).

## 2. Règlement modificatif « Omnibus numérique sur l'IA » — Règlement (UE) 2026/1744
| | |
|---|---|
| Intitulé | Règlement (UE) 2026/1744 modifiant le règlement (UE) 2024/1689 (et les règlements 2018/1139 et 2023/1230), dit « Omnibus numérique sur l'IA » |
| Date | 8 juillet 2026 (date donnée par des sources secondaires ; texte au JO non consultable par robot) |
| Publication / vigueur | JO du 24/07/2026 (sources secondaires) ; **en vigueur le 27 juillet 2026** (confirmé par la page AI Act de la Commission) |
| Lien officiel | https://eur-lex.europa.eu/legal-content/FR/TXT/?uri=OJ:L_202601744 — ELI : http://data.europa.eu/eli/reg/2026/1744/oj |
| Copie locale | Aucune (même blocage EUR-Lex) |

Ce qui change pour Portia :
- **Nouvelle interdiction (« interdiction n° 9 »)** : systèmes d'IA qui génèrent des contenus sexuels ou intimes non consentis de personnes identifiables, ou du matériel pédopornographique (applications de « déshabillage »). Selon des cabinets d'avocats, elle vise aussi les fournisseurs de systèmes génératifs qui n'ont pas de garde-fous raisonnables quand ce résultat est prévisible. **Application : décembre 2026** (page de la Commission) ; **2 décembre 2026** selon les commentaires. Le jour exact est à confirmer sur le JO.
- **Marquage (art. 50(2))** : délai de grâce **jusqu'au 2 décembre 2026**, seulement pour les systèmes génératifs déjà sur le marché avant le 2 août 2026, et seulement pour le marquage et la détection. L'information « vous parlez à une IA » (50(1)) est due depuis le 2 août 2026 (lignes directrices art. 50, § 153 — confirmé dans la copie locale).
- **Haut risque reporté** : annexe III au **2 décembre 2027** ; annexe I (produits réglementés) au **2 août 2028**.
- **Maîtrise de l'IA (art. 4)** : plus de niveau « suffisant » garanti, l'obligation de prendre des mesures reste.
- Allègements documentaires étendus aux petites entreprises de taille intermédiaire ; enregistrement simplifié rétabli pour certains systèmes jugés non à haut risque par leur fournisseur ; pouvoirs du Bureau de l'IA renforcés.

**Correction par rapport au brief** : « marquage au 2/12/2026 » n'est vrai que pour les systèmes **déjà sur le marché avant le 2/8/2026**. Pour un système ou une nouvelle fonction lancée après le 2/8/2026, le marquage est dû dès la mise sur le marché.

## 3. Code de bonnes pratiques pour les modèles d'IA à usage général (GPAI)
| | |
|---|---|
| Intitulé | General-Purpose AI Code of Practice — 3 chapitres : Transparence, Droit d'auteur, Sûreté et sécurité |
| Date | Publié le 10 juillet 2025 ; obligations GPAI applicables depuis le 2 août 2025 |
| Autorité | Bureau de l'IA (Commission) |
| Lien officiel | https://digital-strategy.ec.europa.eu/en/policies/gpai-code-practice |
| Copies locales | `docs/2026-10-19_ue-code-gpai-transparence.pdf`, `docs/2026-10-19_ue-code-gpai-droit-auteur.pdf`, `docs/2026-10-19_ue-code-gpai-securite.pdf`, `docs/2026-10-19_ue-code-gpai-formulaire-documentation-modele.docx`, page des signataires `docs/2026-10-19_ue-code-gpai-page-signataires.html` |

**Signataires** (page mise à jour le 07/10/2026, 22 noms) : AI Studio Delta, Aleph Alpha, Almawave, Amazon, Anthropic, Black Forest Labs, Bria AI, Cohere, Domyn, Dweve, Fastweb, Google, IBM, LINAGORA, Microsoft, Mistral AI, Open Hippo, OpenAI, Pleias, Reflection AI, ServiceNow, WRITER.
**Signataire partiel** : xAI (chapitre Sûreté et sécurité seulement). Meta n'apparaît pas dans la liste.

Ce que ça apporte à Portia : le code s'adresse aux fournisseurs de modèles, pas à Portia. Mais il oblige les signataires à remettre aux fournisseurs en aval (dont Portia) une documentation du modèle (formulaire de documentation). C'est la pièce à demander à chaque fournisseur et à classer dans sa fiche. Pour un fournisseur non signataire (par exemple les modèles vidéo chinois ou certains modèles ouverts), demander comment il respecte autrement les articles 53 et 55.

Lignes directrices associées : portée des obligations des fournisseurs GPAI — https://digital-strategy.ec.europa.eu/en/library/guidelines-scope-obligations-providers-general-purpose-ai-models-under-ai-act (copie : `docs/2026-10-19_ue-lignes-directrices-gpai.html`).

## 4. Code de bonnes pratiques sur la transparence des contenus générés par l'IA (marquage et étiquetage)
| | |
|---|---|
| Intitulé | Code of Practice on Transparency of AI-generated Content (marking and labelling) |
| Date | Version finale publiée le **10 juin 2026** ; jugé adéquat par la Commission le 8 juillet 2026 et par le Comité IA le 9 juillet 2026 |
| Autorité | Bureau de l'IA ; Comité européen de l'IA |
| Lien officiel | https://digital-strategy.ec.europa.eu/en/policies/code-practice-ai-generated-content — PDF : https://ec.europa.eu/newsroom/dae/redirection/document/129555 |
| Copies locales | `docs/2026-10-19_ue-code-transparence-contenus-ia.pdf` (38 p.), `docs/2026-10-19_ue-code-transparence-contenus-ia-page.html`, avis d'adéquation `docs/2026-10-19_ue-avis-adequation-code-transparence.html`, signataires `docs/2026-10-19_ue-code-transparence-signataires.html` |

Ce que ça impose (pour les signataires ; c'est la façon la plus simple de prouver qu'on respecte l'art. 50) :
- Section 1 (fournisseurs) : **au moins deux couches de marquage** lisibles par machine : des **métadonnées signées numériquement** (sauf texte libre) et un **filigrane invisible**. Empreinte ou journalisation en option. Un outil de détection accessible au public.
- **Conserver les marquages existants** : ne pas retirer ni altérer les métadonnées d'un contenu en entrée ou d'un contenu généré, sauf si une transformation légitime l'exige.
- Section 2 (déployeurs) : étiqueter les hypertrucages et les textes d'intérêt public. Une série d'**icônes UE** est disponible : https://digital-strategy.ec.europa.eu/en/policies/eu-icons-labelling-ai-generated-content

Signataires (31/07/2026 : environ 190 organisations ; page mise à jour le 24/09/2026 : 95 pour la section 1, 192 pour la section 2). Exemples donnés par la Commission pour la section 1 : Aleph Alpha, Anthropic, Black Forest Labs, Cohere, Google, **Meta**, Microsoft, Mistral, OpenAI, Synthesia. Resemble.ai et Bria y figurent aussi. Absents de la liste au 24/09/2026 : fal, ElevenLabs, Runway, Kuaishou (Kling), ByteDance, Luma, Stability AI, Ideogram, Recraft.

## 5. Lignes directrices de la Commission sur l'article 50
| | |
|---|---|
| Intitulé | Guidelines on the implementation of the transparency obligations for certain AI systems under Article 50 of the AI Act |
| Référence | C(2026) 5054 (selon des commentaires ; le numéro n'apparaît pas sur la page de la Commission) |
| Date | **20 juillet 2026** |
| Valeur | Non contraignantes, mais suivies par les autorités |
| Lien officiel | https://digital-strategy.ec.europa.eu/en/library/guidelines-transparency-obligations-providers-and-deployers-ai-systems |
| Copies locales | `docs/2026-10-19_ue-lignes-directrices-article-50.pdf` (51 p.), `docs/2026-10-19_ue-lignes-directrices-art50-communication.pdf` |

Points utiles pour Portia :
- § 10–11 : le fournisseur d'un chatbot, d'un générateur d'images ou d'un agent sous sa marque est responsable de la transparence, quels que soient ses clients.
- § 72–74 : techniques possibles (filigrane, métadonnées, preuve cryptographique de provenance, journalisation, empreinte). Le marquage peut être fait par le fournisseur du modèle ou par un tiers, mais la preuve reste à la charge de Portia.
- § 70 et § 75–77 : marquer sans fournir de moyen de **détection** ne suffit pas.
- § 153–154 : pas de marquage rétroactif des contenus produits avant le 2 août 2026 ; délai de grâce jusqu'au 2 décembre 2026 limité à l'art. 50(2) pour les systèmes déjà sur le marché.
- § 14 : c'est l'entreprise sous l'autorité de laquelle l'IA est utilisée (par exemple une agence de publicité) qui est déployeuse, pas ses salariés ni ses pigistes. Un annonceur qui commande une publicité sans décider de l'usage de l'IA n'est pas déployeur. Une entreprise **hors UE** qui crée l'hypertrucage d'une célébrité pour une publicité diffusée dans l'UE est déployeuse au sens de l'AI Act. **L'Agence X est donc déployeuse** pour ses propres productions diffusées dans l'UE, et doit les étiqueter.

## 6. Lignes directrices sur la maîtrise de l'IA (art. 4) et sur les pratiques interdites (art. 5)
| Document | Date | Lien | Copie locale |
|---|---|---|---|
| Maîtrise de l'IA — Questions-réponses (pas de lignes directrices formelles ; Q&R mises à jour après l'Omnibus) | mise à jour 27/07/2026 | https://digital-strategy.ec.europa.eu/en/faqs/ai-literacy-questions-answers | `docs/2026-10-19_ue-maitrise-ia-art4-qr.html` |
| Lignes directrices sur les pratiques interdites | 04/02/2025 | https://digital-strategy.ec.europa.eu/en/library/commission-publishes-guidelines-prohibited-artificial-intelligence-ai-practices-defined-ai-act | `docs/2026-10-19_ue-lignes-directrices-pratiques-interdites.html` (page ; le PDF passe par une redirection, non téléchargé) |
| Lignes directrices sur la définition d'un système d'IA | 02/2025 | https://digital-strategy.ec.europa.eu/en/library/commission-publishes-guidelines-ai-system-definition-facilitate-first-ai-acts-rules-application | — |

Non trouvé (cherché : digital-strategy.ec.europa.eu) : des lignes directrices sur la nouvelle interdiction n° 9 (Omnibus).

## Échéancier
| Date | Ce qui s'applique | Source |
|---|---|---|
| 02/02/2025 | Pratiques interdites 1 à 8, maîtrise de l'IA | Page AI Act de la Commission |
| 02/08/2025 | Obligations des modèles GPAI, gouvernance, sanctions | idem |
| 02/08/2026 | Application générale, **art. 50 transparence** (dont « vous parlez à une IA » et marquage pour les nouveaux systèmes) | Lignes directrices art. 50, § 153 |
| 02/12/2026 | Marquage (art. 50(2)) des systèmes génératifs **déjà sur le marché avant le 02/08/2026** | Lignes directrices art. 50, § 153 |
| décembre 2026 (2/12 selon commentaires) | **Interdiction n° 9** : contenus intimes non consentis et pédopornographie | Page AI Act de la Commission |
| 02/12/2027 | Haut risque, annexe III | idem |
| 02/08/2028 | Haut risque, annexe I | idem |

## Points d'attention pour Portia
- **Marquage avant le 2/12/2026** : vérifier, pour chaque modèle image, vidéo, son et texte, si le fournisseur pose déjà un filigrane ou des métadonnées C2PA. Ne pas les effacer au réencodage (montage, film allégé 720p, agrandissement, recadrage), sinon Portia perd la preuve. Ajouter une couche Portia si le fournisseur n'en pose pas. Toute nouvelle fonction générative lancée après le 2/8/2026 doit être marquée dès son lancement.
- **Bandeau « IA »** dans le chat, les agents et la voix, dès le premier échange. Il est dû depuis le 2/8/2026.
- **Interdiction n° 9** : filtres contre la nudité de personnes réelles identifiables et les contenus impliquant des mineurs dans les studios image et vidéo (édition de photo, échange de visage, synchronisation labiale). À faire avant décembre 2026.
- **Outils pour les clients déployeurs** : option d'étiquette visible (icônes UE) sur les exports, et rappel dans les conditions que l'étiquetage des hypertrucages leur incombe.
- **Signer le Code de transparence (section 1)** : c'est une voie simple et reconnue pour prouver la conformité. Aucun intermédiaire comparable à Portia (fal, agrégateurs) ne l'a signé au 24/09/2026.
- **Maîtrise de l'IA** : tenir un registre des formations internes et des supports remis aux clients.
- Copie officielle du JO à récupérer à la main dans un navigateur (EUR-Lex bloque les robots) : 2024/1689 et 2026/1744.
