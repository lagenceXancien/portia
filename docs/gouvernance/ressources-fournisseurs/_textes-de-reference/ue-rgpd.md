# Union européenne — RGPD, transferts de données et doctrine sur l'IA

Vérifié le 19/10/2026. Retour au [sommaire](fiche.md).

## Pourquoi Portia est concernée
Le RGPD s'applique à Portia (établie hors UE) quand elle propose ses services à des personnes dans l'UE ou suit leur comportement (art. 3(2)). Il s'applique aussi par contrat : un client européen qui confie des données à Portia doit signer avec elle un accord de sous-traitance (art. 28) et encadrer le transfert hors UE (chapitre V).
Quand Portia envoie les demandes et fichiers de ses utilisateurs à un fournisseur de modèle, elle agit en général comme **sous-traitante** du client, et le fournisseur comme **sous-traitant ultérieur**.

## 1. RGPD — Règlement (UE) 2016/679
| | |
|---|---|
| Intitulé officiel | Règlement (UE) 2016/679 du Parlement européen et du Conseil du 27 avril 2016 relatif à la protection des personnes physiques à l'égard du traitement des données à caractère personnel et à la libre circulation de ces données, et abrogeant la directive 95/46/CE (règlement général sur la protection des données) |
| Référence | JO L 119 du 04/05/2016 — ELI : http://data.europa.eu/eli/reg/2016/679/oj |
| Applicable | Depuis le 25 mai 2018 |
| Autorités | Autorité de contrôle de chaque État membre (CNIL en France) ; Comité européen de la protection des données (CEPD) |
| Lien officiel | https://eur-lex.europa.eu/eli/reg/2016/679/oj/fra |
| Copie locale | EUR-Lex bloque les robots (HTTP 202). Texte présenté par la CNIL : `docs/2026-10-19_cnil-rgpd-texte.html` (https://www.cnil.fr/fr/reglement-europeen-protection-donnees) |

Ce que ça impose concrètement à Portia :
- **Art. 27** : désigner un **représentant dans l'UE** si Portia vise des personnes dans l'UE sans y être établie (sauf traitement occasionnel et à faible risque).
- **Art. 28** : signer un accord de sous-traitance avec chaque client européen ; n'utiliser des sous-traitants ultérieurs (fournisseurs de modèles, hébergeur, stockage) qu'avec l'autorisation du client ; tenir la liste à jour et la publier ; répercuter les mêmes obligations à chaque fournisseur.
- **Art. 30** : registre des traitements.
- **Art. 32** : sécurité adaptée (chiffrement, contrôle d'accès, journalisation).
- **Art. 33–34** : prévenir le client **sans retard injustifié** en cas de violation ; le responsable du traitement notifie l'autorité en 72 heures.
- **Art. 35** : analyse d'impact quand le risque est élevé (voix, visages, données de santé, profilage, agents autonomes).
- **Art. 44–49** : tout transfert hors UE doit reposer sur une décision d'adéquation, des clauses types ou une autre garantie.
- **Sanctions (art. 83)** : jusqu'à 20 M€ ou 4 % du CA mondial.

## 2. Clauses contractuelles types (CCT / SCC) — Décision d'exécution (UE) 2021/914
| | |
|---|---|
| Intitulé officiel | Décision d'exécution (UE) 2021/914 de la Commission du 4 juin 2021 relative aux clauses contractuelles types pour le transfert de données à caractère personnel vers des pays tiers en vertu du règlement (UE) 2016/679 |
| Référence | JO L 199 du 07/06/2021 — ELI : http://data.europa.eu/eli/dec_impl/2021/914/oj |
| Autorité | Commission européenne |
| Liens officiels | https://eur-lex.europa.eu/eli/dec_impl/2021/914/oj/fra ; page de la Commission : https://commission.europa.eu/law/law-topic/data-protection/international-dimension-data-protection/standard-contractual-clauses-scc_en |
| Copie locale | `docs/2026-10-19_ce-clauses-contractuelles-types.html` (page de la Commission ; le texte EUR-Lex n'a pas pu être téléchargé) |

Ce que ça impose : quatre modules. Pour Portia, les plus utiles sont le **module 2** (client responsable dans l'UE vers Portia sous-traitante hors UE) et le **module 3** (Portia sous-traitante vers fournisseur sous-traitant ultérieur). Il faut y joindre une **analyse d'impact du transfert** (pays de destination, accès des autorités publiques), suivant les recommandations 01/2020 du CEPD. La Côte d'Ivoire et le Sénégal n'ont pas de décision d'adéquation : un client européen qui confie des données à Portia doit donc signer des CCT avec elle.

## 3. Cadre de protection des données UE–États-Unis (Data Privacy Framework, DPF)
| | |
|---|---|
| Intitulé officiel | Décision d'exécution (UE) 2023/1795 de la Commission du 10 juillet 2023 constatant, conformément au règlement (UE) 2016/679, le niveau de protection adéquat des données à caractère personnel assuré par le cadre de protection des données UE–États-Unis |
| Référence | JO L 231 du 20/09/2023 — ELI : http://data.europa.eu/eli/dec_impl/2023/1795/oj |
| Statut au 19/10/2026 | **Toujours en vigueur** : la page « décisions d'adéquation » de la Commission cite les États-Unis (entreprises participant au DPF). Le Tribunal de l'UE a rejeté le recours Latombe le 3/9/2025 (T-553/23) ; un **pourvoi est pendant devant la Cour de justice** (formé le 31/10/2025, selon des cabinets d'avocats). Si la Cour annule la décision, les transferts devront basculer sur les CCT. |
| Liste des entreprises certifiées | https://www.dataprivacyframework.gov/list (page rendue en JavaScript : lien seul, pas de copie). Vérifier pour chaque fournisseur américain que la certification est « Active » et couvre les données « non-HR ». |
| Copie locale | `docs/2026-10-19_ce-decisions-adequation.html` (liste officielle des pays adéquats, dont la mention du DPF et la revue de la Corée du 23/07/2026) |

Ce que ça impose : un fournisseur américain certifié DPF peut recevoir les données de clients européens sans CCT. Mais ça ne règle que la partie UE → États-Unis : le flux réel de Portia passe par la Côte d'Ivoire ou le Sénégal (voir les fiches pays).

## 4. Avis 28/2024 du CEPD sur les modèles d'IA
| | |
|---|---|
| Intitulé officiel | Opinion 28/2024 on certain data protection aspects related to the processing of personal data in the context of AI models |
| Date | Adopté le **17 décembre 2024** (demande de l'autorité irlandaise, art. 64(2) RGPD) |
| Autorité | Comité européen de la protection des données (CEPD / EDPB) |
| Lien officiel | https://www.edpb.europa.eu/system/files/2024-12/edpb_opinion_202428_ai-models_en.pdf |
| Copie locale | `docs/2026-10-19_cedpb-avis-28-2024-modeles-ia.pdf` |

Ce que ça dit, utile pour Portia :
- Un modèle entraîné sur des données personnelles n'est **anonyme** que si l'on ne peut ni extraire ces données ni les obtenir par des requêtes. C'est à apprécier au cas par cas, et la preuve incombe à celui qui le prétend.
- L'**intérêt légitime** peut fonder le développement ou l'utilisation d'un modèle, si le test en trois étapes est documenté.
- Si un modèle a été développé illégalement, son **utilisation ultérieure** par un autre acteur peut être affectée. Ce dernier doit vérifier, avec une diligence raisonnable, que le modèle n'a pas été développé de façon illicite. Pour Portia : conserver les déclarations des fournisseurs sur l'origine des données d'entraînement.

## 5. Guides de la CNIL sur l'IA
| Document | Date | Lien | Copie locale |
|---|---|---|---|
| Fiches pratiques IA (synthèse et fiches 1 à 13 environ : régime juridique, finalité, qualification des fournisseurs, base légale, analyse d'impact, sécurité, annotation, droits des personnes, etc.) | 2024–2025 | https://www.cnil.fr/fr/les-fiches-pratiques-ia | `docs/2026-10-19_cnil-ia-fiches-pratiques.html` |
| Périmètre des fiches : phase de **développement** seulement, pas le déploiement | 2024 | https://www.cnil.fr/fr/quel-est-le-perimetre-des-fiches-pratiques-sur-lia | `docs/2026-10-19_cnil-ia-perimetre-fiches.html` |
| Finalisation des recommandations (modèles soumis au RGPD, sécurité du développement, annotation) | 22/07/2025 | https://www.cnil.fr/fr/ia-finalisation-recommandations-developpement-des-systemes-ia | `docs/2026-10-19_cnil-ia-finalisation-recommandations.html` |
| Note exploratoire CNIL–CIANum sur l'**IA agentique** et les données personnelles | 20/07/2026 (date relevée sur la page) | https://www.cnil.fr/fr/ia-agentique-cnil-cianum-note | `docs/2026-10-19_cnil-ia-agentique-note.html` |

Points utiles : la fiche 3 aide à savoir si Portia est responsable de traitement, responsable conjoint ou sous-traitante. La recommandation de juillet 2025 propose des **filtres robustes** au niveau du système qui encapsule le modèle, pour éviter qu'il produise des données personnelles. La note sur l'IA agentique pointe les mémoires persistantes, les connexions multiples et la perte de maîtrise par l'utilisateur. Elle concerne directement les agents, les Routines et les connexions MCP de Portia.
Non trouvé (cherché : cnil.fr) : des recommandations finales de la CNIL sur la **chaîne de responsabilités** entre fournisseurs de modèles et intégrateurs (annoncées en juillet 2025).

## Points d'attention pour Portia
- **Clients européens** : il faut un accord de sous-traitance (art. 28) et des CCT module 2, avec une analyse d'impact du transfert vers la Côte d'Ivoire ou le Sénégal (pays sans adéquation). Il faut aussi des CCT module 3, ou la certification DPF, entre Portia et chaque fournisseur.
- **Représentant UE (art. 27)** à désigner dès qu'il y a des utilisateurs ciblés dans l'UE.
- **Liste des sous-traitants ultérieurs** publique et à jour (fournisseurs de modèles, hébergeur, stockage, e-mail), avec un préavis de changement pour les clients.
- **DPF fragile** : pourvoi pendant devant la Cour de justice. Prévoir les CCT en secours pour chaque fournisseur américain.
- **Analyse d'impact** à faire pour la voix, les visages, la synchronisation labiale, les agents avec mémoire et la base de connaissances.
- Garder les déclarations des fournisseurs sur l'origine des données d'entraînement (avis 28/2024).
