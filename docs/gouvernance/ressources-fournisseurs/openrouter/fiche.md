# OpenRouter — passerelle unique de tous les textes de Portia (Claude, GPT, Gemini, DeepSeek, Perplexity, Cohere…)

Vérifié le 19/10/2026. Entité contractante : OpenRouter, Inc., 169 Madison Avenue, New York, NY 10016, États-Unis ([conditions §22](https://openrouter.ai/terms)). Droit applicable / tribunal : droit de l'État de New York, arbitrage AAA, sinon tribunaux de New York ([conditions §18-19](https://openrouter.ai/terms)). Pour les transferts depuis l'UE, les clauses types (SCC module 2) sont soumises au droit irlandais, tribunaux de Dublin ([DPA §13.2](https://openrouter.ai/data-processing-agreement)).

Versions lues : conditions et confidentialité « Last Updated: August 31, 2026 » ; DPA « Last Updated: August 26, 2026 ».

## Ce que Portia lui envoie
Tous les messages du chat, des Agents et des Routines : consignes système, questions des utilisateurs, extraits de la base de connaissances et de documents clients, images et PDF joints, résultats d'outils. OpenRouter les fait suivre au fournisseur du modèle choisi (Anthropic, OpenAI, Google, DeepSeek, Perplexity, Cohere…), qui a ses propres règles de conservation.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | https://openrouter.ai/terms | docs/2026-10-19_conditions.html |
| Politique d'usage acceptable / interdits | Intégrée aux conditions (§7 « Prohibited Uses ») : https://openrouter.ai/terms | docs/2026-10-19_conditions.html |
| Politique de confidentialité | https://openrouter.ai/privacy | docs/2026-10-19_confidentialite.html |
| Accord de traitement des données (DPA / avenant RGPD) | https://openrouter.ai/data-processing-agreement (incorporé aux conditions, §10.2) | docs/2026-10-19_dpa.html |
| Liste des sous-traitants ultérieurs | Annexe 3 du DPA renvoie au trust center : https://trust.openrouter.ai/ (5 noms visibles : Customer.io, Coinbase, Cloudflare, ClickHouse, Clerk ; liste complète derrière « View more ») | Lien seul (page refusée aux robots) |
| Trust center / page sécurité | https://trust.openrouter.ai/ ; mesures de sécurité : annexe 2 du DPA ; offre entreprise : https://openrouter.ai/enterprise | docs/2026-10-19_enterprise.html |
| Certifications et rapports | SOC 2 Type II (annexe 2 du DPA, page entreprise, trust center). Rapport SOC 2 Type 2 et rapport de test d'intrusion : bouton « Get access » du trust center | Non téléchargé (accès sur demande) |
| Conditions propres à l'IA / aux modèles, licences | Conditions de chaque fournisseur de modèle (« Model Terms »), liées depuis https://openrouter.ai/docs/features/provider-routing#terms-of-service ; journalisation et conservation par fournisseur : https://openrouter.ai/docs/features/privacy-and-logging ; ZDR : https://openrouter.ai/docs/features/zdr ; routage UE : https://openrouter.ai/business/eu et https://openrouter.ai/docs/guides/features/in-region-routing | docs/2026-10-19_doc-routage-fournisseurs.html, docs/2026-10-19_doc-confidentialite-journalisation.html, docs/2026-10-19_doc-zdr.html, docs/2026-10-19_business-ue.html, docs/2026-10-19_doc-routage-region.html |
| Engagement de service (SLA) / page de statut | Pas de SLA dans les conditions standard (service « as available », §5.4 et §16.1) ; SLA seulement dans un contrat Enterprise (https://openrouter.ai/enterprise). Statut : https://status.openrouter.ai | Lien seul (page de statut en JavaScript) |
| Contact DPO / sécurité / signalement d'abus | Vie privée : privacy@openrouter.ai ; sécurité : security@openrouter.ai (DPA annexe 2) ; droits d'auteur : copyright@openrouter.ai ; support : support@openrouter.ai. Pas de DPO nommé. | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | OpenRouter n'entraîne pas de modèle avec. Mais certains fournisseurs de modèles peuvent garder ou entraîner sur les demandes ; OpenRouter dit s'être désinscrit « where possible ». Un réglage de compte permet de refuser les fournisseurs qui entraînent (réglages séparés pour modèles gratuits et payants). Si l'option « prompt logging » est activée, OpenRouter reçoit une licence perpétuelle sur les contenus, y compris pour les vendre sous forme anonymisée. | [Conditions §6.1-6.2](https://openrouter.ai/terms), [journalisation](https://openrouter.ai/docs/features/privacy-and-logging), [réglages](https://openrouter.ai/settings/privacy) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Par défaut, OpenRouter efface demandes et réponses juste après la génération, sauf si la journalisation est activée, et garde les métadonnées (compte, facturation, sécurité). Fichiers téléversés : gardés jusqu'à suppression ou fermeture du compte. Effacement sur demande : 30 jours ouvrés, sauvegardes comprises. ZDR : réglage de compte (par groupe : Anthropic, OpenAI, Google, autres) ou paramètre `provider.zdr: true` par demande ; seuls les fournisseurs déclarés « sans conservation » sont alors utilisés, sans garantie d'OpenRouter sur leur respect. | [DPA §2.4, annexe 2](https://openrouter.ai/data-processing-agreement), [conditions §6.9](https://openrouter.ai/terms), [ZDR](https://openrouter.ai/docs/features/zdr) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Hébergement Google Cloud, régions US. Option UE : point d'accès `https://eu.openrouter.ai/api/v1`, réservé aux formules Business (frais de 8 % sur les crédits) et Enterprise ; demandes et réponses restent dans l'UE/EEE, Royaume-Uni, Suisse ; si aucun modèle européen n'est disponible, la demande échoue (pas de repli hors UE). Les données de compte, facturation et sécurité peuvent rester aux États-Unis. Recherche web, fichiers, images et Batch sont refusés en mode UE. | [DPA annexe 2 et pièce A](https://openrouter.ai/data-processing-agreement), [business/eu](https://openrouter.ai/business/eu) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | SCC module 2 (responsable → sous-traitant) incorporées au DPA, droit irlandais ; avenant britannique et adaptation suisse. Data Privacy Framework : non mentionné. | [DPA §13](https://openrouter.ai/data-processing-agreement), [confidentialité](https://openrouter.ai/privacy) |
| Certifications | SOC 2 Type II. Aucune ISO 27001/27701/42001 trouvée (cherché : trust center, page entreprise, DPA). | [Enterprise](https://openrouter.ai/enterprise), [trust center](https://trust.openrouter.ai/) |
| Chiffrement en transit / au repos | TLS 1.2+ en transit, AES-256 au repos ; WAF Cloudflare, MFA, test d'intrusion externe annuel. | [DPA annexe 2](https://openrouter.ai/data-processing-agreement) |
| Délai de notification d'une violation de données | Sans retard injustifié et au plus tard 72 heures après en avoir eu connaissance. | [DPA §7](https://openrouter.ai/data-processing-agreement) |
| À qui appartiennent les résultats générés ? | OpenRouter renvoie aux conditions de chaque modèle (« Model Terms ») ; il ne revendique rien lui-même. Le client garde ses droits sur ses entrées. | [Conditions §6.1](https://openrouter.ai/terms) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Aucune garantie (« AS IS »). C'est le client qui indemnise OpenRouter, pas l'inverse. | [Conditions §15-16](https://openrouter.ai/terms) |
| Limitation de responsabilité | Plafond : le plus élevé entre les sommes payées sur les 12 derniers mois et 100 $ ; dommages indirects exclus. Le DPA reprend ce plafond. | [Conditions §17](https://openrouter.ai/terms), [DPA §12](https://openrouter.ai/data-processing-agreement) |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre ? Répercussion des règles ? | L'intégration dans nos produits pour nos clients est prévue (§5.1). Mais il est interdit d'utiliser le service « for purposes of reselling API access to Models or otherwise developing a competing service » (§7). Il faut faire accepter aux utilisateurs et clients les conditions d'OpenRouter et celles de chaque modèle, et on répond de leurs actes (§5.1-5.2). | [Conditions §5, §7](https://openrouter.ai/terms) |
| Âge minimum, contenus interdits, usages à haut risque | 18 ans minimum. Interdits : usage illégal, contournement des limites, revente d'accès API, rétro-ingénierie, extraction, « red teaming » non autorisé ; plus les interdits propres à chaque modèle. | [Conditions §2, §7-8](https://openrouter.ai/terms) |
| Marquage des contenus générés | Non trouvé (cherché : conditions, confidentialité, DPA, docs). Le texte n'est pas marqué par OpenRouter. | — |
| AI Act | Non trouvé (cherché : conditions, DPA, page entreprise, trust center). OpenRouter est un intermédiaire, pas l'éditeur des modèles : la documentation des modèles est celle de chaque éditeur. | — |
| Spécifique (données sensibles, santé, mineurs…) | Le DPA exclut les données sensibles (santé, biométrie, opinions, mots de passe, n° d'identité…) sauf accord écrit ; le client doit en empêcher l'envoi. | [DPA §2.6, annexe 1](https://openrouter.ai/data-processing-agreement) |

## Points d'attention pour Portia
- **Revente** : la clause « reselling API access to Models » vise la revente d'un accès brut à l'API. Portia vend un service intégré (chat, agents), ce que le §5.1 prévoit, mais la frontière n'est pas écrite. À faire confirmer par écrit par OpenRouter (contrat Enterprise ou courriel), surtout pour la passerelle « API » ou « Connexions MCP » si elle expose les modèles bruts.
- **Répercussion des conditions** : nos conditions d'utilisation doivent renvoyer aux conditions d'OpenRouter et de chaque éditeur de modèle (Anthropic, OpenAI, Google…), et nous répondons des actes de nos utilisateurs.
- **Réglages de compte à vérifier dans l'interface OpenRouter** (paramètres > confidentialité) : journalisation des prompts désactivée (sinon licence perpétuelle et revente anonymisée possible) ; exclusion des fournisseurs qui entraînent sur les données, pour les modèles payants et gratuits ; ZDR activé si les clients l'exigent. Le code de Portia n'envoie ni `zdr` ni `data_collection` dans les demandes (recherche faite le 19/10/2026), donc tout repose sur ces réglages de compte.
- **Clients dans l'UE** : sans formule Business et sans le point d'accès `eu.openrouter.ai`, tout passe par les États-Unis (SCC). Le mode UE coupe la recherche web, les fichiers et les images : à évaluer avant de promettre une « résidence UE ».
- **Responsabilité très faible** : plafond de 12 mois de frais ou 100 $, aucune indemnisation en droits d'auteur. Une garantie de ce type n'existe que chez certains éditeurs en direct, pas via OpenRouter.
- **Données sensibles** : le DPA les exclut. Il faut l'écrire dans nos conditions et dans la doctrine IA (pas de données de santé ni de pièces d'identité dans le chat), ou négocier un avenant.
- **Rapports SOC 2 et test d'intrusion** : à demander via le bouton « Get access » du trust center (https://trust.openrouter.ai/) ; un NDA est probable mais pas indiqué.
- **Sous-traitants** : pour être prévenu 30 jours avant un nouveau sous-traitant, il faut s'inscrire par courriel (adresse indiquée au DPA §5.2). Cela ne couvre pas les fournisseurs de modèles, qu'on écarte par les réglages du compte.

## Fichiers du dossier
- docs/2026-10-19_conditions.html — conditions d'utilisation (31/08/2026), dont l'interdiction de revente (§7) et les licences de journalisation (§6.2)
- docs/2026-10-19_confidentialite.html — politique de confidentialité (31/08/2026)
- docs/2026-10-19_dpa.html — accord de traitement des données (26/08/2026) : ZDR, 72 h, SCC, annexe sécurité, avenant « UE seulement »
- docs/2026-10-19_enterprise.html — page entreprise : SOC 2 Type II, SSO, SLA, ZDR, routage UE
- docs/2026-10-19_business-ue.html — offre de routage UE (formule Business, frais 8 %, limites)
- docs/2026-10-19_doc-routage-region.html — doc technique du routage par région (UE / US)
- docs/2026-10-19_doc-zdr.html — doc zéro conservation (réglages, paramètre par demande, limites)
- docs/2026-10-19_doc-confidentialite-journalisation.html — doc journalisation et conservation par fournisseur, réglage « entraînement »
- docs/2026-10-19_doc-routage-fournisseurs.html — doc routage des fournisseurs, avec les liens vers les conditions de chaque fournisseur de modèle
