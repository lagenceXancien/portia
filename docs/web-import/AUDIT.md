# Audit — Import web (Work Folder)

> Etat initial historique, conserve pour la tracabilite. Il precede le ledger
> idempotent, la facturation reservee, les leases de synchronisation et
> `blocked_credits`. Le comportement courant est decrit dans `README.md`.

Audit de la fonctionnalite « Importer depuis le web » : parcours reel, code
serveur, garde-fous, et verdict de mise en vente.

Perimetre lu :

- `resources/views/templates/app/work-folder.twig` (modale)
- `resources/assets/js/app/work-folder.js` (composant Alpine)
- `src/Presentation/RequestHandlers/Api/WorkFolders/WebImport/*`
- `src/Ai/Application/Services/WebIngestionService.php`
- `src/Ai/Infrastructure/Services/WebResearch/*` (fournisseur + garde URL)
- `tests/Unit/WorkFolder/WorkFolderWebImportTest.php`

## Comment ca marche reellement

1. **Previsualiser** — `POST /web-import/preview` appelle `map` chez Firecrawl
   et renvoie jusqu'a `limit` liens (titre, URL, description). Aucune page
   n'est encore lue, aucun credit d'embedding consomme.
2. L'interface **preselectionne les 25 premiers** liens, quel que soit le
   nombre trouve.
3. **Importer la selection** — `POST /web-import/crawl` avec `selected_urls`.
   Le serveur `scrape` **chaque URL une par une**, genere un embedding par
   page, cree une source `LinkUnitEntity` et un lien de dossier.
4. Si « Creer une veille » est coche, un second appel cree une veille native
   apres l'import.

Le mode « crawl asynchrone » (`startCrawl`, `WebIngestionJobEntity`,
`GET /jobs/{id}`) existe cote serveur mais **n'est jamais declenche par
l'interface** : celle-ci envoie toujours `selected_urls`.

## Ce qui est solide

- **Protection SSRF serieuse et verifiee.** `WebResearchUrlGuard` bloque le
  loopback, les plages privees, le lien-local (169.254.169.254 / metadonnees
  cloud), les schemas non HTTP, les identifiants dans l'URL, les ports autres
  que 80/443, et resout le DNS pour rattraper un domaine pointant vers une IP
  interne. Teste : 10 vecteurs classiques, tous bloques.
- **Deduplication a la reimportation.** `canonicalUrl` compare hote + chemin
  sans le `/` final ; reimporter une URL deja liee met a jour la source au
  lieu d'en creer une seconde. Couvert par un test.
- **Permissions distinctes** entre previsualisation (`WORK_FOLDER_READ`) et
  import (`WORK_FOLDER_EDIT`).
- **Traçabilite** : chaque lien porte `origin`, `source_url`,
  `provider_job_id`, `imported_at` et un `content_hash`.

## Constats

### P0 — L'import par defaut peut depasser le temps maximal de la requete

`importUrls()` boucle **sequentiellement** sur les URLs selectionnees, avec un
`timeout` de 30 s par page cote fournisseur, plus un appel d'embedding par
page. Le serveur est limite a `max_execution_time = 120 s`.

Le parcours par defaut selectionne **25 URLs**. A 3 s par page on tient ; a
10 s par page on depasse ; sur un site lent, 25 x 30 s = 750 s.

Consequence : la requete meurt en cours de route. Des sources ont deja ete
creees et des credits deja debites, mais le client recoit une erreur, la
modale reste ouverte et l'utilisateur ne sait pas ce qui a ete importe. Rien
ne reprend le travail interrompu.

Le mode asynchrone qui resoudrait exactement ce probleme existe deja
(`WebIngestionJobEntity`, `syncCrawlJob`) mais n'est pas branche.

### P0 — Aucun controle de credits avant import

`WebIngestionService` ne verifie jamais le solde. Les autres services IA du
projet appellent tous une garde du type :

```php
if (!is_null($workspace->getTotalCreditCount()->value)
    && (float) $workspace->getTotalCreditCount()->value <= 0) {
    throw new InsufficientCreditsException();
}
```

Ici, rien. Et `WorkspaceEntity::deductCredit()` **ne leve pas** en cas de
solde insuffisant : il ramene simplement le solde a 0. Un espace de travail a
0 credit peut donc importer 100 pages ; le cout fournisseur est reellement
paye par l'exploitant.

### P1 — La creation de veille fait echouer un import reussi

```js
.then((response) => {
  if (this.webImportModel.create_monitor) {
    return this.createNativeWatch().then(() => response);
  }
  ...
```

Si la creation de veille echoue — module Veille desactive par le forfait,
quota atteint, validation — la chaine entiere rejette. L'import, lui, a
**deja reussi**. L'utilisateur voit une erreur, la modale reste ouverte, la
liste des sources n'est pas rafraichie, et rien ne lui dit que ses pages sont
bien importees. Un second clic reimporte tout.

### P1 — Un endpoint en lecture declenche des ecritures et des depenses

`GET /web-import/jobs/{id}` exige `WORK_FOLDER_READ`, mais appelle
`syncCrawlJob()`, qui ingere les pages, cree des sources, genere des
embeddings et debite des credits. Un membre en lecture seule declenche donc
des ecritures et une depense.

### P1 — Recherche de doublon en O(n x m)

`findLinkedSourceContextByUrl()` est appelee **pour chaque URL importee** et
parcourt **tous** les liens du dossier, en chargeant l'entite source de
chacun. Importer 25 pages dans un dossier qui en contient deja 200 declenche
5 000 chargements d'entites. Le cout croit avec l'usage : le dossier le plus
utilise est le plus lent.

### P2 — Le garde-fou des 25 pages est inatteignable

Le serveur exige `confirmed_over_default_limit` au-dela de 25 pages, mais
seulement dans la branche `crawl`, que l'interface n'emprunte jamais. Les
options 50 et 100 de la modale ne passent aucune confirmation. Le garde-fou
est du code mort.

### P2 — L'interface affiche un etat qui n'arrive jamais

Le bloc « Crawl lance : … » depend de `webImportJob`, qui n'est jamais
renseigne (voir plus haut). C'est du balisage mort.

### P2 — Ecart entre le nombre demande et le nombre importe

« Nombre max de pages » (10/25/50/100) limite la **previsualisation**. La
preselection est plafonnee a 25. Choisir 100 affiche 100 liens mais n'en
coche que 25 : l'utilisateur qui clique « Importer la selection » en importe
25 en croyant en importer 100. Rien ne l'indique.

### P2 — Aucun retour de progression

Un seul POST, un spinner. Sur 25 pages, l'utilisateur attend sans savoir ou
en est le traitement, ni ce qui a echoue. `importUrls()` renvoie pourtant un
statut par URL (`created` / `updated` / `failed`) : seul le nombre de
`created` est utilise, les echecs sont silencieux.

### P3 — Accents manquants dans l'interface

`Ignorer parametres`, `Page de depart`, `Creer une veille`, `Previsualiser`,
`Importer la selection`, `URLs trouvees`, `Tout selectionner`, `Crawl lance`,
`Sources web importees`, `Sources deja liees`, `URLs trouvees.`

### P3 — Filtres presets en dur, non traduits

`webImportFilterPresets` est code en francais dans le JS (`Blog`, `Tarifs`,
`Documentation`, `Actualites`, `Produits`) et n'est pas dans le catalogue. Un
espace anglophone verra des libelles francais. Les valeurs envoyees au
fournisseur (`tarifs`, `actualites`) ne trouveront par ailleurs rien sur un
site anglophone.

### P3 — Fournisseur non configure : message brut

Si la cle Firecrawl est absente, le service leve
`Web research provider is not configured.` — en anglais, non traduit, expose
tel quel a l'utilisateur final. Aucun etat d'interface ne previent que la
fonctionnalite est indisponible ; le bouton reste actif.

## Couverture de tests

Trois tests unitaires (`WorkFolderWebImportTest`) couvrent la
previsualisation, l'import avec deduplication, et la reimportation. Rien ne
couvre : l'absence de credits, l'echec partiel d'un import, la creation de
veille en echec, le depassement de temps, ni la protection SSRF au niveau de
l'import.

## Verdict

**Pas pret pour la vente en l'etat.**

Les deux P0 sont bloquants pour des raisons differentes : le premier produit
un echec visible et un etat incoherent sur le parcours par defaut ; le second
laisse l'exploitant payer le fournisseur pour un client sans credit.

Le socle est bon — la protection SSRF est au-dessus de la moyenne, la
deduplication est correcte, le modele de donnees est propre et le mode
asynchrone est deja a moitie construit. Ce qui manque est l'industrialisation
du parcours, pas sa conception.

Sequence minimale avant mise en vente :

1. Brancher le mode asynchrone existant, ou plafonner l'import synchrone a un
   nombre de pages tenable dans le temps de requete (P0).
2. Ajouter la garde de credits utilisee partout ailleurs (P0).
3. Rendre la creation de veille non bloquante pour l'import (P1).
4. Passer `GET /jobs/{id}` en `WORK_FOLDER_EDIT`, ou en sortir les effets de
   bord (P1).
5. Precharger les liens du dossier une seule fois par import (P1).

Les P2 et P3 sont des correctifs de finition qui peuvent suivre.
