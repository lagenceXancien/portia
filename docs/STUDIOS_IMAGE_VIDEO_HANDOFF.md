# Studios Image & Vidéo — état des lieux et suite à donner

Document de passation. Il couvre les tâches retenues du plan produit, dit **ce qui est
déjà en place dans le code** (à ne pas refaire) et **ce qu'il reste à faire**,
avec pour chaque reste : pourquoi, quoi faire, où, et à quelle condition c'est
fini.

- Branche : `feat/visual-studio-user-feedback`
- Source des retours : « Rapport Feedback - Portia.docx » (13 retours managers)
- Backlog produit de référence : [UX_BETA_TEST_BACKLOG.md](UX_BETA_TEST_BACKLOG.md) (epics B1→B9)

## Règle de travail à respecter

**Toujours partir des primitives existantes.** Le projet a déjà une couche de
briques partagées ; en refabriquer une en local crée un second ADN visuel et
comportemental. Concrètement :

| Besoin | Brique à utiliser |
|---|---|
| Contrôles de paramètres modèle | `resources/assets/js/app/model-params.js` |
| Visibilité des workflows / capacités | `resources/assets/js/app/model-workflows.js` |
| Suivi des générations | `resources/assets/js/app/generation-jobs.js` |
| Rendu d'un paramètre (complet) | `snippets/model-param-field.twig` |
| Rendu d'un paramètre (compact) | `snippets/model-param-inline.twig` |
| Liste déroulante | `resources/assets/js/base/select-enhancer.js` |
| Boutons, pastilles | `resources/assets/css/button.css` |
| Menus contextuels | `resources/assets/css/menu.css` |
| Modales | `modal-element` + `resources/assets/css/modal.css` |

---

## Vue d'ensemble

| # | Tâche | État |
|---|---|---|
| 1 | Cockpit de génération unifié | 🟡 partiel |
| 2 | Génération active + historique simultanés | 🟡 partiel (rien sur mobile) |
| 3 | Générations persistantes après navigation / refresh | 🟡 partiel |
| 4 | Erreurs, retries, annulations | 🟡 partiel |
| 5 | Zone résultat immersive | 🔴 à faire |
| 6 | Comparaison, zoom, actions rapides | 🔴 à faire |
| 7 | Manifeste de capacités des modèles | 🔴 à faire |
| 8 | N'afficher que les options compatibles | 🟡 partiel |
| 9 | Séparer paramètres essentiels et avancés | 🟢 **fait** (état du panneau mémorisé) |
| 11 | Styles personnalisables | 🔴 à faire |
| 12 | Références image et vidéo | 🟡 socle livré (ordre et limites faits ; E2E/a11y encore ouverts) |
| 14 | Spike Seedance 4K | 🔴 à faire |
| 15 | Déprécier les outils obsolètes | 🔴 à faire |
| 16 | Page Explore | 🔴 à faire |
| 17 | Réduire les clics | 🟡 partiel |
| 18 | Analytics non sensibles | 🔴 à faire |
| 19 | Feedback depuis les résultats | 🔴 à faire |
| 20 | Tests desktop / mobile / clavier / a11y | 🔴 à faire |
| 21 | Tests unitaires, intégration, E2E | 🟡 partiel (E2E manquants) |
| 22 | Validation par le panel | ⚪ bloqué par le déploiement |

---

# Partie 1 — Socle livré, audité et retiré du backlog actif

> **Clôture auditée le 2 août 2026.** Les affirmations ci-dessous ont été
> confrontées au code, aux usages réels dans les templates et aux tests. Elles
> sont conservées ici comme historique de livraison, mais ne constituent plus
> des tâches à reprendre. Cette clôture ne ferme pas les epics parents B1 et B5 :
> l'accès mobile, la persistance après rafraîchissement, les reprises/annulations
> et la campagne E2E/accessibilité restent explicitement en partie 3.

## 1.1 Nouvelles briques partagées

**`resources/assets/js/app/model-params.js`** — couche de présentation des
paramètres, consommée par les 4 studios (Image, Vidéo, Composer, Visual Studio).
Ajouts :

| Export | Rôle |
|---|---|
| `essentialModelParams(fields, limit)` | Les 4 paramètres max affichés en ligne, dans un ordre canonique stable |
| `paramValueLabel(field, value)` | Libellé compact ; renvoie `null` si rien n'est choisi (le fournisseur applique son défaut — ne jamais inventer une valeur) |
| `referenceRoleMeta(input)` | Rôle + icône + libellés d'une référence (style, personnage, masque, frame…) déduits du registre |
| `isMaskReferenceInput(input)` | Un masque se peint, il n'a rien à faire dans la zone Références |
| `referencePreviewUrl(file)` / `releaseReferencePreviewUrl(file)` | Vignettes en cache (une URL par fichier, pas une par rendu) |

Bindings Alpine ajoutés à `modelParamBindings()` : `visibleModelParams()`,
`essentialParams()`, `paramLabel()`, `hiddenParamCount()`, `referenceMeta()`,
`referenceItemUrl()`, `referencePreview()`, `promptLengthLabel()`,
`fileMatchesAccept()`.

**`resources/assets/js/app/model-workflows.js`**
- `supportsLibrarySource(adapter)` — limite provisoirement le sélecteur de la
  bibliothèque aux cartes dont la route de référence est connue.
  ⚠️ **Heuristique temporaire**, à remplacer par le manifeste de la tâche P2.
- `isMaskInput(input)` — jumeau local de `isMaskReferenceInput`, pour que ce
  module reste importable sans tirer la couche de présentation.

**`resources/assets/js/app/generation-jobs.js`** *(nouveau)* — suivi des
générations en cours, partagé Image/Vidéo :
`generationJobsBindings({ endpoint, thumbnail })` expose `trackJob`, `pollJob`,
`retryJobPolling`, `runningJobs`, `jobIsRunning`, `jobFailed`, `selectJob`,
`dismissJob`.

**`resources/assets/css/button.css`** — famille `.param-pill`,
`.param-pill-value`, `.param-pill-step`. Mêmes métriques que
`button button-xs button-outline` (24 px), pour s'aligner sur le bouton modèle
déjà présent sur la barre.

**Nouveaux snippets**
- `snippets/model-param-inline.twig` — un paramètre en pastille compacte
- `snippets/model-references.twig` — la zone Références (vignettes + compteur + tuiles de rôle + zone de dépôt)
- `snippets/media-library-picker-modal.twig` — choisir une image déjà générée
- `snippets/generation-jobs.twig` — les cartes de générations en cours

**Snippet modifié**
- `snippets/chat/brainstorm-trigger.twig` — deux variables **optionnelles**
  ajoutées (`brainstorm_seed`, `brainstorm_icon`). Additif : `composer.twig`,
  seul autre appelant, est inchangé.

## 1.2 Ce que ça donne dans le studio Image

Fichiers : `resources/assets/js/app/imagine.js`, `resources/views/templates/app/imagine.twig`

- **Paramètres essentiels en ligne** sous le champ de saisie (nombre, format,
  taille, qualité). Mêmes valeurs que la modale — un seul état.
- **Bouton « Paramètres »** permanent et libellé, portant `hiddenParamCount()`.
  Remplace l'ancien couple « résumé d'icônes muet » / « engrenage à point rouge ».
- **Zone Références** : `referenceSlots()` normalise `images` + `media_inputs` en
  un contrat unique consommé par le snippet. Actions : `attachReferenceFiles()`,
  `removeReferenceItem()`, `dropOnReferences()` (glisser-déposer depuis le bureau,
  filtré par `fileMatchesAccept()`).
- **Choisir des images déjà générées** : `openReferenceLibrary()` →
  `fetchReferenceLibrary()` → `confirmReferenceLibrary()`. Chaque choix est
  rattaché à son emplacement et envoyé via `source_image_ids[]` et
  `source_image_targets[]`. `ImagesApi` vérifie les droits puis injecte le fichier
  stocké dans le même champ d'upload qu'une référence locale. L'ancien
  `source_image_id` singulier reste pris en charge pour réutiliser un résultat.
  Le sélecteur reste proposé seulement quand `supportsLibrarySource()` est vrai,
  en attendant le manifeste de capacités P2.
- **Pinceau atteignable** : `editSource()` accepte désormais aussi un fichier
  attaché (pas seulement une image issue de « Modifier »), via
  `firstAttachedImageFile()`. Sur un modèle sans entrée masque,
  `switchToMaskEditModel()` bascule vers un modèle capable **en portant l'image**
  et en expliquant pourquoi.
- **Compteur de caractères** sous le prompt (`promptLengthLabel()`).
- **Éditeur de prompt** : le panneau brainstorm est amorcé avec l'invite en cours.
- **Le composer ne disparaît plus** : `select()` ne met plus `form = false`.
- **Suivi par identifiant** : `checkProgress()` supprimé au profit de
  `trackJob()`. L'ancien relisait `this.preview` à chaque tick — ouvrir un ancien
  résultat abandonnait le job en cours, y revenir en démarrait un second.
- **Fuites d'URL blob corrigées** : `clearAttachments()` révoque les URLs.
- **Code mort supprimé** : `optionSummaryCount()`, `advancedParamKeys()`,
  `paramOptionLabel()` (plus aucun lecteur après la refonte de la barre).

## 1.3 Ce que ça donne dans le studio Vidéo

Fichiers : `resources/assets/js/app/video.js`, `resources/views/templates/app/video.twig`

Même barre de paramètres, même zone Références, même suivi de jobs. Spécifique :

- **`frameItems`** — une seule liste ordonnée. Une entrée est soit un fichier
  importé, soit une ressource de la bibliothèque envoyée par id en
  `frame_library_item_ids[]`. **Le back acceptait déjà les ids**
  (`VideoApi::resolveFrameLibraryItems`, 16 max, droits vérifiés) ; seule
  l'interface manquait. Provider-agnostique : `VideoApi` lit le fichier stocké et
  passe un vrai upload au fournisseur, quel qu'il soit.
- **`frameCount()`** et **`frameFiles()`** dérivent de cette liste (limites,
  champs requis, `frame_type`, corps multipart).
- **`framesSlot()`** — la grille de la modale et la zone Références lisent la même
  liste ordonnée, et `frame_library_item_positions[]` dit au serveur où chaque
  frame bibliothèque se place. Les étiquettes `@image1` / `@image2` correspondent
  donc à ce qui est réellement envoyé, dans l'ordre choisi par l'utilisateur.
- **Délai artificiel supprimé** : le `setTimeout(…, 1000)` après envoi bloquait la
  génération suivante pour rien.
- **Code mort supprimé** : `removeFrame()` + les trois mêmes helpers qu'en Image.

## 1.4 Correction transverse : la frontière Créer / Modifier

`model-workflows.js` → `activeModelConfig()` mettait `next.images = null` en
`image.create` et jetait tout `media_input` ne nommant pas explicitement ce
workflow. Résultat : les emplacements de références d'un modèle disparaissaient
derrière l'onglet « Modifier », et un modèle sélectionné semblait avoir perdu la
moitié de ses capacités.

Corrigé : en création les références restent, **optionnelles**, et le masque est
exclu (rien à peindre tant qu'il n'y a pas d'image source).

Côté registre, `config/registry/base.json` : `image.create` ajouté à
`images.workflows` de 4 modèles text-to-image qui portent déjà un
`images.endpoint` de bascule — attacher une référence route donc automatiquement
vers l'endpoint image-to-image :
`openai/gpt-image-2`, `ideogram/v4`,
`fal-ai/bytedance/seedream/v5/lite/text-to-image`,
`fal-ai/kling-image/v3/text-to-image`.

> ⚠️ Modifier **`base.json`** uniquement. `registry.json` est un artefact
> d'exécution (gitignoré) ; la fusion ne reprend de lui que `name`, `description`
> et `enabled`.

## 1.5 Correction d'environnement : cache Twig

`src/Shared/Infrastructure/Providers/ViewEngineProvider.php` — `auto_reload` est
maintenant passé explicitement :

```php
'auto_reload' => $this->enableDebugging || $this->environment !== 'prod',
```

Twig le faisait défaut sur `debug`. Avec `DEBUG=0` + `CACHE=true` (le cas en
local), les templates compilés n'étaient **jamais** rafraîchis, et aucune commande
ne vide ce cache. Une page a servi le HTML de la veille avec le bundle JS du jour.
La prod garde son comportement actuel.

## 1.6 Finitions de cette même livraison

**L'ordre des références est réellement contrôlable.** Il n'était pas cosmétique :
onze modèles du registre prennent exactement deux frames, où l'ordre décide de
l'image de départ et de celle de fin, et six exposent `@image1 … @imageN`,
adressées par leur rang depuis l'invite. Les frames bibliothèque étaient
assemblées avant tous les uploads, donc une image de départ importée ne pouvait
pas précéder une image de fin prise en bibliothèque.

- `video.js` — une seule liste ordonnée `frameItems` remplace les deux tableaux
  parallèles. `frameFiles()` en dérive les uploads.
- `VideoApi::orderFrames()` — nouveau `frame_library_item_positions[]` disant où
  chaque frame bibliothèque se place. Absent ou malformé, l'assemblage précédent
  s'applique : un client plus ancien continue de fonctionner.
- La vignette porte le rang (`@image1`) quand l'ordre compte, et des flèches de
  déplacement. Côté image, `orderable: false` — aucun modèle image du registre ne
  donne un sens à la position d'une référence.

**Ce qui manque est nommé.** `missingRequiredInputs()` et `submitBlockers()`
disent quelle référence manque, au lieu de laisser un bouton grisé sans raison.
Dérivés du même contrôle que `canSubmit()`, donc le bouton et l'explication ne
peuvent pas diverger. La ligne n'apparaît que si l'utilisateur a commencé quelque
chose — sinon elle réclamerait une invite sur un formulaire vierge.

**Le panneau Paramètres avancés se souvient.** `showAdvanced` repartait à `false`
à chaque génération. Il est persisté via `lastUsed` et partagé par les trois
studios qui affichent ce panneau.

> Non livré, faute de support : le **poids** et le **recadrage** d'une référence.
> Aucun modèle du registre n'expose ces paramètres — les afficher serait inventer
> une capacité qui n'existe pas.

## 1.7 L'Éditeur de prompt est enfin pilotable

Le panneau brainstorm était **entièrement construit** — panneau flottant,
endpoints, garde de sécurité — mais **aucun écran ne permettait de l'allumer**.
Il ne s'affichait donc dans aucun studio, sans que rien ne l'explique.

Trois conditions le gouvernent :

| Condition | Avant | Maintenant |
|---|---|---|
| `option.features.brainstorm.is_enabled` | clé jamais déclarée → `false` | réglable dans **Réglages → Features → Éditeur de prompt** |
| `option.features.chat.is_enabled` | déjà réglable | inchangé |
| `plan.config.tools['brainstorm']` | `false` par défaut, aucun interrupteur | réglable dans **Plans → Outils** |

Ce qui a été posé :
- `resources/views/templates/admin/settings/features/brainstorm.twig` — l'interrupteur
  de plateforme, **plus un récapitulatif des trois conditions** avec leur état
  réel. En cacher deux rendrait le réglage trompeur : activé, toujours invisible.
- `resources/views/templates/admin/settings/features/index.twig` — la carte
  d'accès, avec le pictogramme d'alerte quand la fonction est éteinte.
- `resources/views/templates/admin/plan.twig` — l'outil vendable par le plan,
  placé à côté de « Chat history » dont il partage le moteur.
- `src/Presentation/RequestHandlers/Admin/SettingsRequestHandler.php` — `brainstorm`
  ajouté à la liste blanche de la route `/settings/features/…`.

> ⚠️ Après ce genre de modification d'attribut `#[Route]`, lancer
> **`php bin/console app:cache:warm --clear`**. Sans `--clear`, la commande relit
> le cache existant et la route garde son ancien motif — la page renvoie un 404
> alors que le code est bon.

## 1.8 Tests et garde-fous

| Fichier | Contenu |
|---|---|
| `tests/js/generation-references.test.js` | 62 tests : params essentiels, libellés, rôles de références, frontière Créer/Modifier, contrats des références bibliothèque, ordre des frames, générations parallèles, pinceau |
| `tests/Unit/Shared/TwigTemplateReloadTest.php` | 4 tests sur le rechargement des templates |
| `scripts/qa-falai-product.js` | Le garde-fou épinglait `next.images = null` ; il épingle désormais le comportement inverse |

Validation rejouée lors de l'audit : suite JS complète (41 fichiers, 348 tests),
tests PHP ciblés (83 tests, 225 assertions), garde-fou fal.ai et build de
production. Commandes de vérification :

```bash
npm run assets:icons -- --check
npm run test:unit
php vendor/bin/phpunit --no-coverage tests/Unit/Shared tests/Unit/Ai/LibrarySourceAuthorizationTest.php tests/Unit/Ai/VideoFrameOrderTest.php
node scripts/qa-falai-product.js
npm run build
```

---

# Partie 2 — Dette corrigée, auditée et retirée du backlog actif

> **Clôture auditée le 2 août 2026.** Le rendu utilise bien la primitive de
> sélection du projet ; la navigation clavier, la recherche, l'état vide et la
> désélection ne reposent plus sur un menu local au Studio. D1 est donc archivée
> ici et ne doit plus être recréée dans le backlog actif.

## D1. Un seul ADN de liste déroulante — ✅ fait

Les pastilles ouvraient un menu fabriqué à la main, à côté de
`resources/assets/js/base/select-enhancer.js` qui est déjà la brique de select du
projet. Deux comportements de liste déroulante dans l'app, et le maison n'avait
ni navigation aux flèches ni recherche.

Ce qui a été fait :
- `select-enhanced.css` — variante `pill` aux métriques de `.param-pill` (24 px,
  `rounded-lg`, `text-xs`), via le hook `data-select-variant` que la primitive
  exposait déjà.
- `snippets/model-param-inline.twig` — la branche
  `['segmented','ratio','size','select']` est un vrai `<select>` ; le `stepper`
  reste tel quel, ce n'est pas une liste.
- `select-enhancer.js` — un `data-empty` sur le déclencheur, pour qu'un libellé
  de repli ne se lise jamais comme une valeur choisie. Utile à tout appelant qui
  propose une option vide.

L'option vide n'est pas du remplissage : elle veut dire « rien d'envoyé, le
fournisseur applique son défaut », ce que fait exactement une clé absente de
`params`. Elle rend aussi la désélection possible, ce que le menu maison ne
permettait qu'en recliquant la valeur active.

---

# Partie 3 — À faire, par ordre proposé

## P1. Accès à l'historique sur mobile — `S`

> **Concrètement pour l'utilisateur.** Depuis un téléphone, il pourra ouvrir ses
> anciennes images ou vidéos, voir les générations en cours, passer d'un ancien
> résultat à la génération active puis revenir au formulaire sans changer de
> page. Un bouton « Voir tout » ouvrira l'historique comme un tiroir mobile.

**Pourquoi.** Ce n'est pas « un clic de trop », c'est **zéro accès**. Le panneau
historique est `hidden lg:flex` (`resources/views/layouts/main.twig`), et le
bouton qui l'ouvre est dans un bloc `hidden md:flex` (`imagine.twig`, `video.twig`).
Sous 768 px, un utilisateur ne peut pas atteindre ses anciennes générations depuis
le studio.

**Quoi faire.** Faire de la bande de cartes (`snippets/generation-jobs.twig`) la
porte d'entrée : une puce « Voir tout » qui ouvre l'historique en tiroir sous `lg`.
Réutiliser `SidebarController` (`resources/assets/js/base/sidebar.js`) plutôt que
d'écrire un second tiroir.

**Fini quand.** Sur un viewport 375 px, on atteint l'historique et on revient à la
génération active sans quitter la page.

## P2. Manifeste de capacités des modèles — `L`

> **Concrètement pour l'utilisateur.** Chaque modèle aura une fiche fiable qui
> indique précisément ses formats, résolutions, références, masques, durées,
> options audio, limites et coûts. En changeant de modèle, l'interface saura
> immédiatement quelles fonctions activer, quelles références accepter et quels
> réglages proposer. L'utilisateur ne se retrouvera plus face à une option qui
> semble fonctionner mais dont le fournisseur ignore silencieusement le contenu.

**Pourquoi.** C'est la brique qui débloque P3 et supprime une déduction
fragile. Aujourd'hui `supportsLibrarySource()` déduit la capacité depuis la
présence de `config.endpoint` — ça marche (52/52 modèles fal, 0/14 ailleurs) mais
c'est exactement l'inférence que le manifeste doit remplacer. Le jour où un
fournisseur non-fal reçoit un `config.endpoint`, l'interface proposera une
fonction qui perdra silencieusement la référence.

**Quoi faire.**
1. Ajouter un bloc `capabilities` au schéma (`config/registry/schema.json`) :
   formats, ratios, résolutions, références (nombre + rôles acceptés), masque,
   durée, audio, seed, coût, limites.
2. Le remplir dans `base.json` pour les modèles image et vidéo actifs.
3. Faire lire ce bloc par `model-workflows.js` ; **supprimer**
   `supportsLibrarySource()` au profit d'une lecture directe.
4. Revalider les mêmes capacités côté serveur avant l'appel fournisseur.

**Fini quand.** Aucune capacité n'est déduite d'un nom, d'un préfixe de clé ou
d'un endpoint ; changer de modèle met à jour les options sans recharger ; un
favori devenu incompatible est signalé explicitement.

**Attention.** `scripts/audit-falai-models.js` et `scripts/qa-falai-product.js`
valident le registre — les faire évoluer en même temps.

## P3. N'afficher que les options compatibles, et dire pourquoi — `M`

**Dépend de P2.**

> **Concrètement pour l'utilisateur.** Une fonction incompatible ne disparaîtra
> plus sans explication. Elle restera visible mais désactivée, avec une raison
> compréhensible comme « Ce modèle ne permet pas de peindre un masque ». Il
> saura donc pourquoi le pinceau, une résolution ou une référence supplémentaire
> n'est pas disponible, et pourra choisir un autre modèle adapté.

**Pourquoi.** Le cas « options compatibles masquées à tort » est corrigé, mais
l'inverse ne l'est pas : quand une option est absente, rien ne l'explique.

**Quoi faire.** Sur la base du manifeste, afficher une option incompatible
désactivée **avec sa raison** (« ce modèle ne gère pas les masques ») plutôt que
de la faire disparaître. Ajouter la revalidation serveur.

**Fini quand.** Aucune option ne disparaît sans explication, et le back refuse ce
que le front interdit.

## P6. Styles personnalisables — `M`

**À cadrer comme une fonctionnalité autonome**, sans catalogue de styles
prédéfinis.

> **Concrètement pour l'utilisateur.** Il pourra enregistrer sa propre identité
> visuelle, pour lui-même ou pour son espace de travail, puis la renommer, la
> dupliquer, la partager ou la supprimer selon ses droits. Une génération gardera
> la version exacte du style employé, ce qui permettra de reproduire un rendu de
> marque de manière cohérente dans le temps.

Enregistrer un style personnel ou d'espace de travail ; renommer, dupliquer,
partager, supprimer selon les permissions ; versionner la recette utilisée par une
génération. **Ne jamais enregistrer de clé ou de donnée sensible dans un preset.**

## P7. Zone résultat immersive + comparaison — `L`

*(tâches 5 et 6 du plan, à traiter ensemble)*

> **Concrètement pour l'utilisateur.** L'image ou la vidéo utilisera réellement
> l'espace disponible et pourra être zoomée, affichée en plein écran ou à sa
> taille réelle. Les actions télécharger, réutiliser, créer une variation,
> modifier et ajouter au dossier seront accessibles près du résultat. Il pourra
> aussi comparer directement une source avec son résultat ou deux variantes côte
> à côte, avec leur modèle et leurs paramètres, sans les télécharger dans une
> autre application.

**Quoi faire.** Utiliser l'espace selon le ratio du média ; panneaux latéraux
repliables ; zoom, plein écran, taille réelle, navigation clavier ; actions
principales près du résultat (télécharger, réutiliser, variation, modifier,
ajouter au dossier). Puis comparaison source/résultat et deux variantes côte à
côte, sans téléchargement, en indiquant modèle et paramètres de chacune.

**Réutiliser** `resources/assets/js/app/visual-studio/media-preview.jsx`, qui fait
déjà l'aperçu média dans le canvas.

## P8. Analytics non sensibles — `M`

> **Concrètement pour l'utilisateur.** Avatawork pourra mesurer quelles fonctions
> sont réellement utiles et lesquelles posent problème, afin de guider les
> améliorations produit. Seules des actions générales seront comptées : ouverture
> du Studio, modèle choisi, génération terminée ou échouée, historique ouvert,
> résultat réutilisé. Les prompts, médias, identifiants personnels, clés et URL
> privées resteront exclus de ces mesures.

**Pourquoi.** Sans mesure, P14 et P15 ne sont pas décidables.

**Quoi faire.** Événements minimaux : ouverture module, modèle choisi, génération
lancée, job terminé/échoué, historique ouvert, résultat réutilisé, options
avancées ouvertes, feedback envoyé.

**Interdit dans l'analytics :** prompt, image, vidéo, identifiant personnel, clé,
URL privée.

## P9. Feedback depuis les résultats — `S`

> **Concrètement pour l'utilisateur.** Chaque résultat pourra recevoir un pouce
> haut ou bas. L'utilisateur pourra ensuite préciser une catégorie et, s'il le
> souhaite, laisser un commentaire. Les informations techniques non sensibles
> nécessaires au diagnostic seront jointes automatiquement, sans lui demander de
> retrouver le modèle, la version de l'interface ou le code d'erreur.

Pouce haut/bas sur une génération, catégorie, commentaire facultatif, contexte
technique non sensible. Lier à la version d'interface, au modèle et au code
d'erreur. Prévoir un tableau de triage.

## P10. Erreurs, reprises, annulations — `M`

> **Concrètement pour l'utilisateur.** Le Studio expliquera si l'échec vient
> d'un réglage invalide, du fournisseur, d'un délai dépassé, d'une erreur interne
> ou d'une coupure réseau. Le prompt, les références et les paramètres resteront
> en place. Quand l'opération est sûre, un bouton permettra de réessayer avec la
> même recette sans double facturation. Une annulation ne sera proposée que si le
> fournisseur sait réellement l'exécuter.

**Pourquoi.** Seule la tolérance réseau est faite (`MAX_POLL_ERRORS`, état
`stalled`, « Reprendre le suivi » dans `generation-jobs.js`).

**Quoi faire.**
- Distinguer validation / fournisseur / timeout / erreur interne.
- « Réessayer avec les mêmes paramètres » quand l'opération est sûre.
- Annulation **uniquement** si le fournisseur la supporte.
- Jamais de double débit sur un retry idempotent.
- Conserver contexte et prompt après une erreur.

## P11. Cockpit 3 zones + persistance complète — `L`

*(tâches 1, 2 et 3 du plan)*

> **Concrètement pour l'utilisateur.** Le Studio réunira simultanément le prompt
> et les paramètres, le résultat principal avec les générations actives, puis
> l'historique. Il pourra préparer une nouvelle création tout en surveillant la
> précédente et en consultant un ancien résultat. Après un rafraîchissement ou
> une reconnexion, toutes les générations en cours seront restaurées sans doublon,
> avec des états clairs : en attente, en cours, réussie, échouée ou annulée.

**Déjà acquis.** Le composer reste visible pendant une génération ; les jobs sont
suivis par identifiant ; sur grand écran l'historique pousse le contenu au lieu de
le recouvrir.

**Reste.**
- La mise en page `paramètres/prompt | résultat + génération active | historique`.
- Restaurer **toute** la liste des jobs après un rafraîchissement (aujourd'hui
  seul celui présent dans l'URL est repris). Piste : relire `/library/images` et
  `/library/videos` au chargement et `trackJob()` tout ce qui est en `state < 3`.
- Normaliser les états `queued / running / succeeded / failed / cancelled`.
- Éviter les doublons après polling ou reconnexion.

## P12. Tests E2E et campagne d'accessibilité — `M`

*(tâches 20 et 21)*

> **Concrètement pour l'utilisateur.** Les parcours complets seront vérifiés
> automatiquement sur ordinateur et mobile : génération simple ou parallèle,
> références, bibliothèque, pinceau, fournisseur lent, coupure réseau,
> rafraîchissement et reconnexion. La navigation au clavier, le focus, les
> libellés, le contraste et les zones tactiles seront aussi contrôlés. Le bénéfice
> attendu est moins de régressions et un Studio utilisable sans souris ou avec des
> besoins d'accessibilité.

**Pourquoi.** Aucun test de parcours n'existe sur `/app/imagine` ni `/app/video`
(voir `tests/e2e/` : chat, veille, performance, release uniquement).

**Quoi faire.**
- Specs Playwright : lancer une génération, en lancer deux en parallèle, ajouter
  une référence, choisir une image de la bibliothèque pour une vidéo, peindre un
  masque.
- Vérifier navigation clavier, focus, libellés, contraste.
- Fournisseur lent, timeout, rafraîchissement, reconnexion.
- **Point connu à trancher :** les pastilles font 24 px de haut, cohérent avec la
  barre existante mais sous la cible tactile de 44 px. Les mêmes réglages restent
  accessibles en taille normale dans la modale — à valider ou à corriger.

## P13. Spike Seedance 4K — `S` (étude)

> **Concrètement pour l'utilisateur.** Seedance 4K ne sera pas affiché comme une
> promesse expérimentale avant d'avoir été vérifié. L'étude déterminera la vraie
> résolution obtenue, le coût, les délais, les quotas, les droits commerciaux et
> la compatibilité avec les références. Le résultat sera une décision claire :
> intégrer un modèle fiable avec ses limites connues, ou ne pas le proposer.

Avant toute intégration, confirmer : disponibilité fournisseur, API, coûts,
quotas, latence, résolution réellement produite, droits commerciaux,
compatibilité avec les références.
**Livrable :** décision go/no-go, mapping de capacités, estimation de coût,
prototype, tests de contrat. **Ne pas afficher le modèle dans l'interface tant que
le fournisseur n'est pas validé.**

## P14. Déprécier les outils obsolètes — `M`

> **Concrètement pour l'utilisateur.** Un ancien outil ne disparaîtra pas du jour
> au lendemain. Avatawork annoncera son retrait, indiquera son remplaçant moderne
> et conservera l'accès aux anciens résultats pendant et après la transition. La
> suppression technique n'arrivera qu'après une période annoncée et seulement
> lorsque les mesures d'usage permettent de prendre cette décision.

**Dépend de P8.** Mesurer l'usage, identifier les équivalents modernes, annoncer
la dépréciation, garder l'accès aux anciens résultats, ne supprimer routes et
dépendances qu'après la période annoncée.

## P15. Page Explore — `L`

> **Concrètement pour l'utilisateur.** Explore sera une galerie d'inspiration où
> parcourir des créations publiées, découvrir des recettes et les réutiliser sans
> copier de données privées. Une génération privée ne sera jamais publiée par
> défaut : le partage demandera un consentement explicite et révocable. Le contenu
> pourra être signalé et modéré.

Chantier à part. N'afficher que des contenus de démonstration ou explicitement
publiés ; **jamais** de génération privée rendue publique par défaut ; consentement
révocable ; signalement et modération ; « Utiliser cette recette » sans copier de
donnée privée.

## P16. Autres réductions de clics — `S` chacune

> **Concrètement pour l'utilisateur.** Les actions importantes resteront lisibles
> au tactile, les références pleines renverront vers le bon endroit, les nombreux
> workflows seront regroupés sous « Plus », une recette pourra être réutilisée
> directement depuis sa carte et les modèles fréquents seront accessibles sans
> ouvrir systématiquement une grande modale. Le résultat attendu est un Studio
> plus rapide à parcourir, particulièrement sur mobile.

1. **« Que souhaitez-vous faire ? »** — Nouveau / Réviser / Modifier ont leurs
   libellés en `group-hover:max-w-md` (6 occurrences dans `imagine.twig`), donc
   invisibles au tactile. Ce sont les actions primaires : libellés permanents.
2. **Le « + » quand les références sont pleines** ouvre la modale Options — cul-de-sac
   maintenant que les vignettes sont sur la barre. Le faire pointer vers la zone Références.
3. **11 onglets de workflow côté Image** (10 + « Tous »), 9 côté Vidéo.
   `visibleWorkflowTabs()` filtre déjà sur les modèles disponibles ; garder les
   4-5 premiers et replier le reste sous « Plus ».
4. **« Réutiliser la recette » sur la carte de job** — aujourd'hui : ouvrir le
   résultat puis Réviser.
5. **Le sélecteur de modèle** ouvre une modale plein écran. Il pourrait utiliser
   la même liste déroulante que les pastilles pour les modèles les plus utilisés,
   avec « Tous les modèles… » vers la modale. **À faire après D1.**

## P17. Feature flag de cohorte — `S`

> **Concrètement pour l'utilisateur.** La nouvelle expérience pourra être
> activée d'abord pour un petit groupe de test, comparée à l'ancienne puis étendue
> progressivement. En cas de problème important, l'équipe pourra revenir
> rapidement à la version précédente sans bloquer tous les utilisateurs.

**Bloque la tâche 22.** Le backlog prévoit une livraison derrière un drapeau
d'activation par cohorte, avec possibilité de retour arrière. Rien n'a été posé.
À faire avant de soumettre le parcours à Hussein, Flo et Marco.

---

# Partie 4 — Décisions déjà prises (ne pas rouvrir)

| Sujet | Décision |
|---|---|
| Unifier Image et Vidéo | **Parité + passerelles**, pas de fusion de routes. Les deux pages restent distinctes, avec les mêmes primitives |
| Pinceau sur la suppression d'objet | Router vers un modèle capable de masque en l'expliquant. `fal-ai/object-removal` ne déclare **aucune** entrée masque — vérifié dans le registre |
| Recommandation automatique de modèle | **Non retenue.** Afficher capacités et incompatibilités objectives, puis laisser l'utilisateur choisir |
| Styles prédéfinis | **Non retenus.** P5/B4.1 est supprimé ; les styles personnels de P6 restent un chantier autonome à cadrer |
| « Fonctionnalités propriétaires / conduite du changement » | **Hors périmètre**, projet parallèle (acté en commentaire dans le docx) |

### 4.1 Image et Vidéo restent deux Studios distincts

> **Concrètement pour l'utilisateur.** Il continuera d'ouvrir un Studio Image
> pour créer ou retoucher des images et un Studio Vidéo pour produire des vidéos.
> Il ne sera pas déplacé vers une nouvelle page unique plus complexe. En revanche,
> les deux Studios partageront le même langage visuel, les mêmes comportements et
> les mêmes raccourcis : paramètres essentiels, références, historique,
> générations en cours et actions sur les résultats.

**Pourquoi cette décision est fermée.** Image et Vidéo n'ont pas exactement les
mêmes besoins : une vidéo possède une durée, des images de début et de fin, parfois
du son et un ordre de frames ; une image peut utiliser un masque, une retouche
locale ou plusieurs types de références. Fusionner les routes obligerait à créer
un écran plus abstrait et plus difficile à comprendre. La cible retenue est donc
la **parité d'expérience**, avec des passerelles pour réutiliser un média ou une
recette d'un Studio à l'autre, sans fusionner les deux outils.

### 4.2 Le pinceau utilise un modèle réellement capable de comprendre un masque

> **Concrètement pour l'utilisateur.** S'il choisit la suppression d'objet puis
> veut peindre précisément la zone à retirer, Avatawork pourra lui proposer de
> basculer vers un modèle compatible. Son image sera conservée pendant le
> changement et une explication indiquera pourquoi le modèle change. Il ne verra
> pas un pinceau trompeur envoyé à un modèle incapable d'utiliser la sélection.

**Pourquoi cette décision est fermée.** Le modèle `fal-ai/object-removal` sait
recevoir une description textuelle de l'objet à retirer, mais ne déclare aucune
entrée masque. Ajouter artificiellement un pinceau à ce modèle donnerait
l'impression que la zone peinte est prise en compte alors qu'elle serait ignorée.
Le routage explicite vers un modèle compatible est donc le comportement honnête
et prévisible.

### 4.3 Les fonctionnalités propriétaires restent hors de ce chantier

> **Concrètement pour l'utilisateur.** Cette livraison améliore les Studios Image
> et Vidéo existants : création, références, résultats, historique, fiabilité et
> accessibilité. Elle ne doit pas retarder ces bénéfices en essayant également de
> définir de nouveaux outils métiers propriétaires, une stratégie de formation ou
> un programme complet d'accompagnement des équipes.

**Pourquoi cette décision est fermée.** Ces sujets demandent leur propre cadrage,
leurs utilisateurs cibles, leurs règles métier, leur calendrier et leurs critères
de réussite. Ils sont traités comme un projet parallèle et ne doivent pas être
réintroduits indirectement dans le périmètre des Studios.

**Deux points volontairement non livrés :**

1. **Image to prompt / Convert to JSON / Enrichir l'invite en un clic.** Tous les
   endpoints texte existants (`/ai/completions`, `/ai/completions/code`)
   **persistent un document en bibliothèque et facturent un crédit par appel**. Un
   bouton « enrichir » créerait un document parasite à chaque clic. Il faut un
   endpoint non persistant, ou un canal d'attachement dans `chat.js` (code partagé).

   > **Concrètement pour l'utilisateur.** Ces boutons ne seront pas affichés tant
   > qu'un clic risque de créer un document inutile dans sa bibliothèque et de
   > consommer un crédit sans que ce soit clairement attendu. Lorsqu'ils seront
   > ajoutés, ils devront analyser une image ou améliorer une invite directement
   > dans le Studio, sans polluer la bibliothèque et avec un coût annoncé.

   **Ce qu'il faudra avant de rouvrir ce sujet.** Un service non persistant dédié
   à l'amélioration d'invite, ou un mécanisme partagé avec le Chat capable de lire
   l'image sans créer automatiquement un document. Le parcours devra aussi rendre
   explicites la consommation éventuelle de crédits et la destination du résultat.

2. **Mode cinématique** (Focal / Ouverture / Film Stock). Réaliste en preset de
   prompt uniquement : aucun modèle du registre n'expose de vrais paramètres
   optiques.

   > **Concrètement pour l'utilisateur.** Avatawork ne présentera pas de faux
   > réglages d'objectif laissant croire qu'une focale de 35 mm ou une ouverture
   > f/1.8 est transmise comme une commande technique au modèle. Une ambiance
   > cinématographique pourra être proposée comme un style ou une recette de
   > prompt, avec un résultat visuel probable mais sans garantie photographique.

   **Ce qu'il faudra avant de rouvrir ce sujet.** Soit un modèle expose réellement
   des paramètres optiques documentés, soit la fonction est clairement nommée
   « Style cinématographique » dans un chantier distinct, sans présenter les
   valeurs comme des contrôles physiques de caméra.

### 4.4 Pas de moteur de recommandation automatique des modèles

> **Concrètement pour l'utilisateur.** Avatawork n'affichera pas un modèle comme
> « meilleur choix » sur la base d'un classement que l'utilisateur ne peut pas
> vérifier. Il verra les capacités, limites, coûts et incompatibilités utiles,
> puis choisira lui-même parmi les modèles compatibles.

**Pourquoi cette décision est fermée.** Une recommandation deviendrait rapidement
obsolète à l'arrivée d'un nouveau modèle et sa fiabilité serait difficile à
garantir. Un nouveau modèle doit être ajouté au registre après validation de ses
capacités, sans remplacer automatiquement le choix de l'utilisateur. Le basculement
proposé pour un masque reste une règle de compatibilité objective — le modèle
courant ne sait pas traiter le masque — et non un classement du « meilleur »
modèle.

---

# Partie 5 — Pièges connus

**Arbre de travail chargé.** La branche porte aussi le chantier veille non commité
(plusieurs centaines de fichiers). Faire des `git add` ciblés.

**Icônes générées.** Toute nouvelle icône Tabler dans un template exige
`node scripts/build-icons.mjs`, sinon `tests/js/shell-assets.test.js` échoue. Le
script réécrit `icons.generated.css` en entier.

**Assets construits.** `npm run build` après un changement JS/CSS —
`tests/js/built-assets-freshness.test.js` compare la source à ce qui est servi.

**Registre.** Éditer `config/registry/base.json`, jamais `registry.json`.

**Cache de routes.** Toute modification d'un attribut `#[Route]` exige
`php bin/console app:cache:warm --clear`. Sans `--clear`, la commande relit le
cache existant : la route garde son ancien motif et la page renvoie un 404 alors
que le code est correct.

**`x-for` d'Alpine.** Un `<template x-for>` ne rend que son **premier** enfant.
Deux enfants = le second n'apparaît jamais, sans erreur. Utiliser un wrapper
`<div class="contents">` (voir `snippets/model-references.twig`).

**Compilation Twig.** Pas de commande de lint Twig dans le projet. Pour vérifier
un template sans lancer l'appli, compiler avec l'environnement Twig et des stubs
pour les fonctions gettext (`__`, `p__`, …).
