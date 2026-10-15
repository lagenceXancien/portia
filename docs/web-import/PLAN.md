# Plan — Inserer l'import web dans le systeme existant

> Document historique de cadrage, conserve pour la tracabilite. Le parcours
> asynchrone, les reservations atomiques et la reprise `blocked_credits` ont
> depuis ete implementes. Le contrat operationnel courant est decrit dans
> `README.md` et le portail de vente dans `docs/veille/STAGING_RELEASE.md`.

Objectif : l'import web cesse d'etre une piece rapportee. Il se regle, se
facture et se vend comme les autres capacites du produit, avec le meme
vocabulaire et les memes ecrans.

Regle directrice : **aucun mecanisme nouveau**. Chaque etape reutilise une
convention deja en place, citee explicitement.

---

## Phase 1 — Retirer la creation de veille (nettoyage prealable)

Le module Veille existe et fait ce travail mieux. La case « Creer une veille »
de la modale d'import est un doublon : elle cree une veille par un second
appel API apres l'import, sans les reglages du module Veille (objectif,
sensibilite, notifications).

**Ce qui part**

| Fichier | Element |
|---|---|
| `resources/views/templates/app/work-folder.twig` | bloc `work-folder-web-monitor-row` (case + selecteur de frequence) |
| `resources/assets/js/app/work-folder.js` | `create_monitor` et `frequency_minutes` dans `blankWebImport()` |
| `resources/assets/js/app/work-folder.js` | `webMonitorFrequencyOptions`, `setWebMonitorFrequency()`, `createNativeWatch()` |
| `resources/assets/js/app/work-folder.js` | la branche `create_monitor` dans `importSelectedWebUrls()` |

**Ce qui reste** : le repertoire
`src/Presentation/RequestHandlers/Api/WorkFolders/WebMonitors/` n'est pas
touche a cette etape. Il sert le panneau Veille du dossier de travail, pas la
modale d'import. Verifier avant suppression eventuelle.

**Remplacement** : la modale gagne une ligne d'aide renvoyant vers le module
Veille, dans la meme forme que les renvois deja utilises ailleurs (lien
texte + `ti-arrow-up-right`), pour que l'utilisateur qui cherchait la case
sache ou aller.

**Verification** : la suite JS existante doit rester verte, et un import sans
veille doit continuer de fonctionner de bout en bout.

---

## Phase 2 — Interrupteur global et cle de forfait

Aujourd'hui l'import web n'a ni interrupteur d'exploitation, ni cle de
forfait. Il s'active des qu'une cle API existe, pour tout le monde.

### 2.1 Interrupteur global d'exploitation

Convention existante : `option.features.tools.<cle>.is_enabled`, injecte par
attribut et lu dans `isEnabled()`
(`src/Ai/Infrastructure/Services/Tools/SiteCrawl.php:30-38`).

- Ajouter la bascule `features[tools][web_import][is_enabled]` dans
  `resources/views/templates/admin/settings/features/chat.twig`, au meme
  endroit et dans la meme forme que `site_crawl` (ligne 362) et `web_read`
  (ligne 313).
- L'injecter dans `WebIngestionService` via
  `#[Inject('option.features.tools.web_import.is_enabled')]`.

### 2.2 Cle de forfait `web_import`

Convention existante : la carte `$tools` de
`src/Billing/Domain/ValueObjects/PlanConfig.php:153-168`, et le resolveur
`CapabilityRegistry::…:332` (`$planConfig->tools[$planKey] ?? false`).

- Ajouter `'web_import' => false` a `$tools` dans `PlanConfig`.
- Ajouter l'interrupteur dans `resources/views/templates/admin/plan.twig`, en
  copiant exactement le bloc `web_read` (lignes 809-830) : meme balisage, meme
  double avertissement — cle API manquante, puis fonctionnalite desactivee
  globalement.

### 2.3 Application de la garde

Une seule garde, dans `WebIngestionService`, sur le modele de
`WatchFeatureGate::assertEnabled()` deja utilise par le module Veille :
interrupteur d'exploitation **et** droit du forfait. Appelee par `preview()`,
`importUrls()` et `startCrawl()`.

Cote presentation, `PreviewWorkFolderWebImportRequestHandler` renvoie deja un
503 `web_import_unavailable` quand le fournisseur n'est pas configure : la
garde de forfait suit la meme forme, avec un code d'erreur distinct.

**Point d'attention** : les forfaits existants n'ont pas la cle `web_import`.
`PlanConfig` la lira donc a `false` et **l'import web s'eteindra pour tous les
clients actuels**. Il faut soit la mettre a `true` par defaut pour les plans
existants, soit l'activer manuellement plan par plan apres deploiement. A
trancher avant mise en production.

---

## Phase 3 — Facturer le cout fournisseur

C'est le point qui touche la rentabilite. Aujourd'hui seule l'etape
d'embedding est debitee ; la lecture de page chez Firecrawl est payee par
l'exploitant.

Convention existante : les outils web du Chat convertissent deja les credits
bruts du fournisseur au taux `web_research`
(`src/Ai/Infrastructure/Services/Tools/WebRead.php:247-253`,
`SiteCrawl.php:89,147`), via
`CostCalculator::calculate($creditsUsed, new Model('web_research'))`. Le taux
se regle deja dans Admin > Credits.

**Changement**

- Injecter `CostCalculator` dans `WebIngestionService`.
- Dans `ingestPage()`, convertir `$providerCredits` au taux `web_research` et
  le passer a `deductCost()`, exactement comme le cout d'embedding l'est deja.
- Meme traitement pour le crawl asynchrone : `syncCrawlJob()` accumule
  aujourd'hui `creditsUsed` dans le job sans jamais le debiter.
- Conserver le detail dans la reponse (`provider_credits_used`,
  `embedding_credits_used`) : c'est deja expose, et cela devient verifiable.

**Consequence a assumer** : l'import devient sensiblement plus cher pour le
client qu'aujourd'hui. C'est le prix reel. Le taux etant deja reglable dans
Admin > Credits, la marge se pilote sans toucher au code.

**Verification** : un test qui prouve qu'un import de N pages debite bien
`N x taux + embeddings`, et que le solde d'un espace de travail baisse
reellement.

---

## Phase 4 — Finitions de langage

Aligner le vocabulaire sur le reste du produit.

- Le titre de la modale et les libelles reprennent la forme des autres ecrans
  de dossier de travail.
- Les messages d'indisponibilite reprennent la forme de ceux du module Veille
  (`watch_feature_disabled`).
- Verifier qu'aucune chaine ne reste hors catalogue
  (`FrenchLocaleCoverageTest`).

---

## Hors perimetre, assume

**Le mode d'import en arriere-plan reste debranche.** Le plafond de 25 pages
par lot, avec reprise, rend le parcours sur et honnete. Brancher le crawl
asynchrone (suivi de progression, reprise apres fermeture de la fenetre) est
un chantier a part entiere : il demande une interface de suivi, une strategie
de relance, et une reprise sur erreur. A cadrer separement.

---

## Ordre d'execution et verification

1. **Phase 1** — retrait de la veille. Independante, livrable seule.
2. **Phase 2** — reglages Admin. Rien ne casse tant que la valeur par defaut
   des plans existants est tranchee.
3. **Phase 3** — facturation. A faire apres la phase 2 : sans cle de forfait,
   on ne peut pas exclure un client d'une facturation qu'il n'a pas souscrite.
4. **Phase 4** — langage.

A chaque phase :

```bash
vendor/bin/phpunit
npx vitest run tests/js
vendor/bin/phpstan analyse --no-progress src/Ai src/Billing src/Presentation
php scripts/build-locales.php --check
npm run build
php bin/console app:cache:warm --clear
```

Verification produit reelle, en plus des suites : un import de bout en bout
avec un forfait autorise, un refus propre avec un forfait non autorise, et un
solde de credits qui baisse du montant attendu.
