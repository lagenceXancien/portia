# Textes de référence qui encadrent Portia — sommaire

Vérifié le 19/10/2026. Portia est une plateforme SaaS d'IA générative exploitée depuis la Côte d'Ivoire et le Sénégal. Elle revend l'accès à des modèles tiers et leur envoie les données de ses utilisateurs. Clients possibles dans l'UE.

Ce dossier rassemble les lois, règlements, lignes directrices et normes qui s'appliquent. Une sous-fiche par ensemble, chacune avec l'intitulé officiel, la référence, la date, ce que le texte impose concrètement à Portia, les échéances, l'autorité, le lien officiel et la copie locale (`docs/`).

| Sous-fiche | Contenu |
|---|---|
| [ue-ai-act.md](ue-ai-act.md) | AI Act 2024/1689, Omnibus 2026/1744, Code GPAI et ses signataires, Code de transparence des contenus, lignes directrices art. 50, maîtrise de l'IA, pratiques interdites |
| [ue-rgpd.md](ue-rgpd.md) | RGPD, clauses contractuelles types 2021/914, Data Privacy Framework UE–États-Unis, avis 28/2024 du CEPD, fiches IA de la CNIL |
| [cote-divoire.md](cote-divoire.md) | Loi 2013-450 (ARTCI), loi 2013-451 sur la cybercriminalité, stratégie IA |
| [senegal.md](senegal.md) | Loi 2008-12 (CDP), loi 2008-11, projet de loi 25/2026 sur les infrastructures critiques, stratégie IA |
| [cedeao-ua.md](cedeao-ua.md) | Acte additionnel CEDEAO 2010 et acte révisé du 19/07/2026, Convention de Malabo, Stratégie continentale IA de l'UA |
| [normes.md](normes.md) | ISO/IEC 42001, 23894, 27001, NIST AI RMF et AI 600-1, principes de l'OCDE, C2PA 2.4 |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| L'AI Act s'applique-t-il à Portia, qui n'est pas dans l'UE ? | Oui, dès qu'elle est proposée à des clients dans l'UE ou que ses contenus y sont utilisés. Portia est alors **fournisseur** d'un système d'IA (art. 50(1) et (2)). | [ue-ai-act.md](ue-ai-act.md) § Pourquoi |
| Faut-il dire « vous parlez à une IA » ? Depuis quand ? | Oui, dès la première interaction, depuis le **2/8/2026**. | Lignes directrices art. 50, § 153 |
| Faut-il marquer les images, vidéos, sons et textes générés ? Pour quand ? | Oui, marquage lisible par machine **et** moyen de détection. Pour les systèmes déjà sur le marché avant le 2/8/2026 : au plus tard le **2/12/2026**. Pour les nouveaux : dès le lancement. On peut s'appuyer sur le marquage du fournisseur, mais Portia reste responsable. | Lignes directrices art. 50, § 74 et § 153 ; Code de transparence |
| Quelle nouvelle interdiction arrive ? | Générer des contenus intimes non consentis de personnes identifiables ou de la pédopornographie (« interdiction n° 9 »), à partir de **décembre 2026** (le 2/12 selon les commentaires). | Page AI Act de la Commission |
| Quand s'appliquent les règles haut risque ? | Annexe III : 2/12/2027 ; annexe I : 2/8/2028 (reportées par l'Omnibus). | idem |
| Les fournisseurs de Portia ont-ils signé les codes européens ? | Code GPAI : Anthropic, Google, OpenAI, Microsoft, Mistral, Amazon, Black Forest Labs, Cohere, IBM… (xAI partiellement ; pas Meta). Code de transparence (section 1) : Anthropic, Google, Meta, Microsoft, Mistral, OpenAI, Black Forest Labs, Synthesia, Resemble.ai… ; ni fal, ni ElevenLabs, ni Runway, ni Kling. | [ue-ai-act.md](ue-ai-act.md) § 3 et 4 |
| Envoyer des données d'utilisateurs ivoiriens à un fournisseur américain ? | **Autorisation préalable de l'ARTCI** (art. 7 et 26). Sans réponse en 1 à 2 mois, c'est un **rejet** (art. 11). | Loi 2013-450, lue sur le JO |
| Même question pour le Sénégal ? | **Informer la CDP** avant tout transfert (art. 49). Pays sans protection suffisante : autorisation sur garanties (art. 51). Sans réponse en 2 mois, c'est un **accord** (art. 23). Même la Côte d'Ivoire est un « pays tiers ». | Loi 2008-12 |
| Un client européen peut-il nous confier des données ? | Oui, avec un accord de sous-traitance (art. 28) et des **clauses types module 2**. La Côte d'Ivoire et le Sénégal n'ont pas de décision d'adéquation. Un représentant UE est à désigner (art. 27). | [ue-rgpd.md](ue-rgpd.md) |
| Le DPF UE–États-Unis est-il toujours valable ? | Oui au 19/10/2026, mais un pourvoi est pendant devant la Cour de justice. Prévoir les clauses types en secours. | Page « adéquation » de la Commission |
| Existe-t-il une loi IA en Côte d'Ivoire ou au Sénégal ? | Non. Seulement des stratégies nationales (non contraignantes). | [cote-divoire.md](cote-divoire.md), [senegal.md](senegal.md) |
| L'acte CEDEAO révisé est-il adopté ? | Oui, le **19/07/2026** (communiqué officiel, point 33). Le texte n'est pas encore publié. | [cedeao-ua.md](cedeao-ua.md) |
| Quelle norme pour la gouvernance de l'IA ? | ISO/IEC 42001 (certifiable) ; NIST AI 600-1 pour les risques de l'IA générative (gratuit). | [normes.md](normes.md) |

## Corrections et précisions par rapport aux hypothèses de départ
- **Marquage au 2/12/2026** : ce délai ne vaut que pour les systèmes génératifs **déjà sur le marché avant le 2/8/2026**. Toute nouvelle fonction doit être marquée dès son lancement. L'information « vous parlez à une IA » est due depuis le 2/8/2026, sans délai de grâce.
- **Nouvelle interdiction** : la Commission écrit « décembre 2026 ». Le jour (2/12) vient de commentaires d'avocats ; à confirmer au Journal officiel.
- **Omnibus 2026/1744** : daté du 8/7/2026, publié au JO le 24/7/2026 (sources secondaires), en vigueur le **27/7/2026** (Commission).
- **Code de transparence** : publié le 10/6/2026 et **jugé adéquat** le 8/7/2026 (Commission) et le 9/7/2026 (Comité IA).
- **Lignes directrices maîtrise de l'IA (art. 4)** : il n'existe pas de lignes directrices formelles, seulement des Q&R de la Commission (mises à jour le 27/07/2026).
- **Côte d'Ivoire, art. 11** : confirmé, le silence vaut rejet. **Sénégal, art. 23** : confirmé, mais en sens inverse : le silence vaut accord.
- **Acte CEDEAO révisé** : adoption du 19/07/2026 confirmée par une source officielle.
- **Sénégal** : la nouvelle loi sur les données n'est **pas adoptée**. En revanche, une loi sur les infrastructures critiques (projet n° 25/2026) a été votée le 20/08/2026. Elle prévoit l'hébergement national des données de l'État.

## Ce qui n'a pas pu être téléchargé
- **EUR-Lex** (AI Act, Omnibus, RGPD, clauses types, DPF) : défi anti-robot (HTTP 202), y compris par l'ELI et par le Cellar. Les liens officiels sont dans les fiches. Il faut enregistrer les PDF du JO à la main depuis un navigateur.
- **iso.org** et **legalinstruments.oecd.org** (pages) : défi anti-robot. Le PDF de l'OCDE a pu être téléchargé.
- **dataprivacyframework.gov** : page en JavaScript, lien seul.
- Texte de l'**acte CEDEAO révisé** : pas encore publié.
- Lois ivoiriennes, acte CEDEAO 2010 et Convention de Malabo : PDF officiels **scannés** (pas de recherche dans le texte). Les articles cités ont été lus sur l'image.

## Fichiers du dossier (`docs/`)
| Fichier | Description |
|---|---|
| 2026-10-19_ue-lignes-directrices-article-50.pdf | Lignes directrices de la Commission sur l'art. 50 (20/07/2026), 51 p. |
| 2026-10-19_ue-lignes-directrices-art50-communication.pdf | Communication d'approbation des lignes directrices |
| 2026-10-19_ue-code-transparence-contenus-ia.pdf | Code de bonnes pratiques sur la transparence des contenus générés (version finale, 10/06/2026) |
| 2026-10-19_ue-code-transparence-contenus-ia-page.html | Page du Code (calendrier, liens) |
| 2026-10-19_ue-avis-adequation-code-transparence.html | Avis d'adéquation de la Commission et du Comité IA (07/2026) |
| 2026-10-19_ue-code-transparence-signataires.html | Liste des signataires (mise à jour le 24/09/2026) |
| 2026-10-19_ue-code-gpai-transparence.pdf / -droit-auteur.pdf / -securite.pdf | Les 3 chapitres du Code GPAI (10/07/2025) |
| 2026-10-19_ue-code-gpai-formulaire-documentation-modele.docx | Formulaire de documentation du modèle (à demander aux fournisseurs) |
| 2026-10-19_ue-code-gpai-page-signataires.html | Page du Code GPAI et signataires (mise à jour le 07/10/2026) |
| 2026-10-19_ue-ai-act-cadre-reglementaire.html | Page AI Act de la Commission (calendrier après l'Omnibus) |
| 2026-10-19_ue-maitrise-ia-art4-qr.html | Q&R maîtrise de l'IA (27/07/2026) |
| 2026-10-19_ue-lignes-directrices-pratiques-interdites.html | Page des lignes directrices sur les pratiques interdites (04/02/2025) |
| 2026-10-19_ue-lignes-directrices-gpai.html | Page des lignes directrices sur les obligations des fournisseurs GPAI |
| 2026-10-19_cnil-rgpd-texte.html | Texte du RGPD présenté par la CNIL |
| 2026-10-19_ce-clauses-contractuelles-types.html | Page de la Commission sur les clauses types |
| 2026-10-19_ce-decisions-adequation.html | Liste officielle des décisions d'adéquation (dont le DPF) |
| 2026-10-19_cedpb-avis-28-2024-modeles-ia.pdf | Avis 28/2024 du CEPD sur les modèles d'IA |
| 2026-10-19_cnil-ia-fiches-pratiques.html / -perimetre-fiches.html / -finalisation-recommandations.html | Fiches et recommandations IA de la CNIL |
| 2026-10-19_cnil-ia-agentique-note.html | Note CNIL–CIANum sur l'IA agentique (07/2026) |
| 2026-10-19_ci-loi-2013-450-donnees-personnelles.pdf | Loi ivoirienne sur les données (JO du 08/08/2013, scan) |
| 2026-10-19_ci-loi-2013-451-cybercriminalite.pdf | Loi ivoirienne sur la cybercriminalité (scan) |
| 2026-10-19_ci-artci-protection-des-donnees.html / -textes-lois.html | Pages de l'ARTCI |
| 2026-10-19_sn-loi-2008-12-donnees-personnelles.pdf | Loi sénégalaise sur les données (texte lisible) |
| 2026-10-19_sn-decret-2008-721-application.pdf | Décret d'application (scan) |
| 2026-10-19_sn-loi-2008-11-cybercriminalite.pdf | Loi sénégalaise sur la cybercriminalité |
| 2026-10-19_sn-cdp-formulaire-annexe-transfert.docx | Formulaire CDP de demande d'autorisation, annexe transfert |
| 2026-10-19_sn-cdp-referentiel-controle-2022.pdf | Référentiel de contrôle de la CDP |
| 2026-10-19_sn-rapport-an-projet-loi-25-2026-infrastructures-critiques.pdf | Rapport parlementaire sur le projet de loi 25/2026 |
| 2026-10-19_sn-strategie-nationale-ia-2023.pdf | Stratégie nationale IA du Sénégal (version résumée) |
| 2026-10-19_cedeao-acte-additionnel-2010-01-donnees.pdf | Acte additionnel CEDEAO de 2010 (scan) |
| 2026-10-19_cedeao-communique-final-69e-sommet-2026-07-19.pdf | Communiqué final du 19/07/2026 (adoption de l'acte révisé, point 33) |
| 2026-10-19_ua-convention-malabo.pdf | Convention de Malabo, version française (scan) |
| 2026-10-19_ua-strategie-continentale-ia-2024.pdf | Stratégie continentale IA de l'UA (version française) |
| 2026-10-19_nist-ai-rmf-1-0.pdf | NIST AI RMF 1.0 |
| 2026-10-19_nist-ai-600-1-profil-ia-generative.pdf | NIST AI 600-1, profil IA générative |
| 2026-10-19_ocde-recommandation-ia.pdf | Recommandation de l'OCDE sur l'IA (version française) |
| 2026-10-19_c2pa-specification-2-4.pdf | Spécification C2PA 2.4 (01/04/2026) |
