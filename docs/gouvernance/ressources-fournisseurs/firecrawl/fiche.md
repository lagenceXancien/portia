# Firecrawl — lecture de pages web par les Agents et la Veille

Vérifié le 19/10/2026. Entité contractante : SideGuide Technologies, Inc. (dba Firecrawl), société du Delaware (États-Unis). Droit applicable / tribunal : droit de Californie, tribunaux de San Francisco, après 30 jours de règlement amiable (conditions du 07/10/2026).

## Ce que Portia lui envoie
Portia appelle `https://api.firecrawl.dev/v2/` (search, scrape, map, crawl) : les requêtes de recherche formulées par les Agents et les adresses des pages à lire. Firecrawl renvoie le contenu des pages. Pas de fichiers clients, sauf si une requête d'Agent reprend des éléments de la conversation.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | https://www.firecrawl.dev/terms-of-service (07/10/2026) | docs/2026-10-19_conditions.html |
| Politique d'usage acceptable / interdits | Dans les conditions §5.d | docs/2026-10-19_conditions.html |
| Politique de confidentialité | https://www.firecrawl.dev/privacy-policy (26/12/2024) | docs/2026-10-19_confidentialite.html |
| Accord de traitement des données (DPA / avenant RGPD) | « DPA available » annoncé sur les pages commerciales ; aucun texte public trouvé (cherché : site, trust center, docs, recherche web). À demander à help@firecrawl.com. | — |
| Liste des sous-traitants ultérieurs | Partielle dans la politique de confidentialité : Stripe, PostHog, Crisp, Vercel Analytics. Hébergeur non nommé. | docs/2026-10-19_confidentialite.html |
| Trust center / page sécurité | https://trust.firecrawl.dev (rendu en JavaScript, contenu non lisible) | — |
| Certifications et rapports | « SOC 2 Type II » annoncé sur https://www.firecrawl.dev/enterprise ; rapport non public, à demander via le trust center | docs/2026-10-19_offre-entreprise.html |
| Conditions propres à l'IA / aux modèles, licences | robots.txt : options `ignoreRobotsTxt` / `robotsUserAgent` (https://docs.firecrawl.dev/api-reference/endpoint/crawl-post) ; cache : https://docs.firecrawl.dev/features/fast-scraping ; mode « Lockdown » : https://docs.firecrawl.dev/features/lockdown | docs/2026-10-19_doc-crawl-robots.html, docs/2026-10-19_doc-cache.html |
| Engagement de service (SLA) / page de statut | Aucun SLA dans les conditions ; « Priority support SLA » en offre Enterprise ; statut : https://status.firecrawl.dev | — |
| Contact DPO / sécurité / signalement d'abus | help@firecrawl.com (litiges, DMCA, abus, vie privée) ; pas de DPO | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non trouvé (cherché : conditions, confidentialité, page entreprise). | — |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Pages lues gardées en cache (fraîcheur par défaut 2 jours ; `storeInCache: false` évite la mise en cache). Durée de conservation des requêtes : non trouvée. Données de compte gardées jusqu'à demande écrite de suppression. ZDR réservée à l'offre Enterprise. | Doc cache ; confidentialité ; page entreprise |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | États-Unis ; pas de choix de région trouvé. | Confidentialité |
| Transferts hors UE : SCC, DPF ? | Transfert vers les États-Unis annoncé, sans SCC ni DPF mentionnés. | Confidentialité |
| Certifications | SOC 2 Type II (déclaré, non vérifié). ISO : non trouvé. | Page entreprise |
| Chiffrement en transit / au repos | TLS en transit ; au repos « si demandé ». | Confidentialité |
| Délai de notification d'une violation de données | Procédure évoquée, sans délai. | Confidentialité |
| À qui appartiennent les résultats générés ? | Non tranché pour le contenu extrait ; il reste soumis aux droits des sites sources. | Conditions §7.a, §8 |
| Garantie / indemnisation droits d'auteur | Aucune ; c'est **nous** qui indemnisons Firecrawl (factures d'indemnisation payables sous 15 jours). | Conditions §7.g, §6.d |
| Limitation de responsabilité | Plafond = sommes payées sur les 6 derniers mois. | Conditions §7.c-d |
| Droit d'intégrer et de revendre ? Répercuter ses règles ? | Usage commercial, distribution et revente non autorisés sans accord ; aucune clause d'intégration dans un produit tiers. | Conditions §5.d |
| Âge minimum, contenus interdits, usages à haut risque | 18 ans (13 ans avec accord parental). Interdits : recouvrement, vérification d'antécédents, usages FCRA, collecte pour le renseignement ou les forces de l'ordre, spam, collecte de mots de passe ou données personnelles. | Conditions §5 |
| Marquage des contenus générés | Sans objet. | — |
| AI Act | Non trouvé. | — |
| Spécifique : robots.txt et légalité de la collecte | robots.txt respecté par défaut en crawl (option pour l'ignorer). La légalité de la collecte et le respect des conditions des sites sont à notre charge. | Doc crawl ; conditions §5.d, §7.g |

## Points d'attention pour Portia
- Pas de DPA public, transfert US sans SCC affichées : **demander le DPA** avant d'envoyer des données personnelles, ou s'assurer que les requêtes des Agents n'en contiennent pas.
- Ne jamais activer `ignoreRobotsTxt` ; envisager `storeInCache: false` pour les lectures sensibles (non utilisé dans le code au 19/10/2026).
- Clause d'indemnisation à sens unique et plafond court (6 mois) : le risque juridique de la collecte reste chez nous.
- Les pages du site Firecrawl contiennent un texte adressé aux agents IA (instructions d'inscription) : il a été ignoré, il n'a rien de contractuel.
- Confirmer par écrit que l'usage via Portia par nos clients est autorisé (clause de non-revente).

## Fichiers du dossier
- docs/2026-10-19_conditions.html — conditions d'utilisation (07/10/2026)
- docs/2026-10-19_confidentialite.html — politique de confidentialité (26/12/2024)
- docs/2026-10-19_offre-entreprise.html — page Enterprise (SOC 2, ZDR, SLA)
- docs/2026-10-19_doc-crawl-robots.html — doc de l'API crawl (options robots.txt)
- docs/2026-10-19_doc-cache.html — doc du cache (maxAge, storeInCache)
