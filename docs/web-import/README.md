# Import web (Work Folder)

Importe des pages web comme sources d'un dossier de travail. Les pages
deviennent des sources exploitables par l'IA, avec deduplication par URL
canonique.

## Parcours

1. **Previsualiser** — cartographie le site chez le fournisseur et renvoie les
   liens trouves. Aucune page n'est lue, mais chaque appel `map` est reserve
   puis facture a son cout reel.
2. **Importer la selection** — lit chaque page retenue, en cree une source et
   la lie au dossier.

### Limite assumee : 25 pages par lot

Les pages sont lues une par une, avec 30 s de delai maximum chacune, dans une
requete web bornee a 120 s. `WebIngestionService` applique donc :

- `MAX_URLS_PER_IMPORT = 25` — plafond dur par requete ;
- `IMPORT_TIME_BUDGET_SECONDS = 75` — arret propre avant la limite serveur.

Ce qui n'a pas pu etre lu revient avec le statut `skipped`. L'interface garde
ces URLs selectionnees : un second clic reprend exactement la ou le lot s'est
arrete, sans rien reimporter puisque la deduplication est par URL canonique.

## Reglages exploitant

| Ou | Quoi |
|---|---|
| Admin > Reglages > Recherche web | Cle API du fournisseur (Firecrawl) |
| Admin > Reglages > Fonctionnalites > Chat | Interrupteur global `web_import` |
| Admin > Forfaits > *(un plan)* | Droit `web_import` du forfait |
| Admin > Reglages > Credits | Taux `web_research` |

`WebImportFeatureGate` exige les trois conditions — fournisseur configure,
interrupteur global actif, droit du forfait accorde — sur la meme forme que
`WatchFeatureGate` du module Veille. Codes d'erreur : `web_import_unavailable`
(fournisseur absent, 503) et `web_import_feature_disabled` (droit refuse, 404).

### Compatibilite des forfaits existants

Un plan enregistre avant l'existence de la cle `web_import` n'a pas cette
entree. `PlanConfig` la lit alors a **`true`** : la fonctionnalite etait
ouverte a tous avant, la retirer au deploiement supprimerait un service en
cours d'usage. L'exploitant la desactive plan par plan s'il veut la reserver.
Meme mecanique que `web_search` retombant sur `google_search`.

## Filtres

Le champ accepte une **liste separee par des virgules** — ce que son
placeholder promet depuis toujours, alors que le serveur envoyait la chaine
entiere comme un seul terme au fournisseur. Chercher « blog, tarifs » ne
trouvait donc rien.

Le fournisseur n'acceptant qu'une requete a la fois, chaque terme donne une
recherche, dont les resultats sont **fusionnes et dedoublonnes** par URL. Les
raccourcis sous le champ se cumulent : chacun ajoute ou retire son terme.

Plafond de **5 termes** : chaque terme est un appel fournisseur facture, un
paragraphe colle ne doit pas en declencher cinquante.

## Facturation

Trois couts passent tous par le meme cycle : estimation maximale finie,
reservation atomique et idempotente, appel fournisseur, puis reglement au
cout reel. Une erreur avant l'appel libere la reservation ; une operation
marquee comme ayant pu atteindre le fournisseur est reglee conservativement
a l'expiration.

Les trois couts debites a l'espace de travail sont :

1. **Cartographie du site** (previsualisation) — un appel par filtre, converti
   au taux `web_research`. Facture depuis que les filtres multiples peuvent
   multiplier ces appels ; c'etait auparavant a la charge de l'exploitant.
2. **Lecture de la page** — credits bruts du fournisseur convertis au meme
   taux, celui des outils web du Chat (`WebRead`, `SiteCrawl`).
3. **Indexation** — cout d'embedding, deja en place.

La previsualisation exige `WORK_FOLDER_EDIT` et non plus `WORK_FOLDER_READ` :
elle depense des credits, ce qui n'est pas une lecture.

Le detail est renvoye par page : `provider_credits_used` (unites brutes du
fournisseur), `read_credits_charged` (credits reellement debites),
`embedding_credits_used`.

Un crawl asynchrone rapporte **un total pour tout le lot** et non un chiffre
par page. Son lancement, son identifiant fournisseur et sa reservation sont
persistes avant de rendre la main. Le cout fournisseur est regle une fois
avant de reserver les embeddings des pages, afin de liberer immediatement
l'ecart entre estimation et cout reel.

Les requetes repetent le meme `Idempotency-Key` jusqu'a un etat terminal.
Cette cle protege les appels `map`, `scrape`, `crawl` et embedding, y compris
quand la cle fournisseur appartient au client (BYOK) ou que
`charge_for_data_units=false` : le ledger reste actif avec un cout nul.

## Surveillance dans la duree

L'import web ne cree pas de veille. Le module Veille le fait, avec objectif,
sensibilite et notifications. La modale renvoie vers lui.

## Import en arriere-plan

« Tout le site en arriere-plan » lance un crawl chez le fournisseur et rend la
main immediatement. La modale affiche une barre de progression et peut etre
fermee : l'identifiant du job est garde en `localStorage`, et rouvrir l'import
reprend le suivi.

Le crawl qui se termine chez le fournisseur n'est pas l'import qui se termine
ici : chaque page demande un embedding. Les pages sont donc ingerees **par
tranches de 25 sur des sondages successifs**, avec un lease atomique qui
interdit a deux pollers de publier ou facturer le meme travail. Une cle
deterministe (job, URL canonique et empreinte du contenu) dedoublonne chaque
embedding.

Un crawl est facture **une fois** sur son total (le fournisseur le compte
ainsi), et l'ingestion passe alors `chargeRead: false` pour ne pas payer deux
fois.

Si les credits s'epuisent pendant l'indexation, le job passe a
`blocked_credits`. Cet etat n'est pas un succes : l'interface conserve le job
et sa cle d'idempotence, puis reprend le sondage apres recharge sans nouvel
appel fournisseur.

## Preuves historiques hors portail de release

Les essais ci-dessous ont ete realises pendant le developpement contre le vrai
fournisseur, sur `anthropic.com`. Ils ne remplacent ni la suite
`release-authenticated`, ni le smoke staging du SHA candidat :

- previsualisation : 8 URL cartographiees ;
- import synchrone : 3 pages creees, metadonnees et titres corrects ;
- reimport : statut `updated`, aucun doublon, `read=3.52` credits factures par
  page (taux `web_research`) plus l'embedding ;
- crawl en arriere-plan : 6 pages traitees, **3 seulement importees** — les 3
  autres deja presentes ont ete reconnues malgre les parametres d'URL ajoutes
  par le crawl ;
- progression observee sur trois sondages : `running` puis `completed`, avec
  `ingested`, `total` et `imported_count` renseignes.

## Pistes non bloquantes

- le suivi de progression n'affiche pas le detail des pages en echec, seulement
  leur nombre ;
- le tableau d'exploitation peut encore rendre plus visible l'age du lease et
  la date de la prochaine tentative d'un job `blocked_credits`.
