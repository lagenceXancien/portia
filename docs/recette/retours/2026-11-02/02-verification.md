# Vérification des tickets · Recette 02/11

Voir aussi : [Backlog Studios](01-backlog.md) · [Plan de correction](03-plan.md)

## Contexte

Le backlog `X/Portia/recette 02-11/Backlog Studios.md` (Obsidian) a été écrit contre `main` au commit c7d204d40. Aucun des 17 commits suivants (jusqu'à `origin/main` e7e0f308) ne touche les Studios, le registre ou `src/Ai`.

Chaque affirmation des tickets a été revérifiée dans le code actuel. Les comptes portent sur `config/registry/base.json`, avec type `image` ou `video` ; aucun modèle n'est retiré ni désactivé.

Légende : ✅ vrai · ⚠️ partiel · ❌ faux.

### Table « Avant de commencer »

- ❌ `FalAi/ImageService.php` n'existe pas. Le vrai fichier est `src/Ai/Infrastructure/Services/FalAi/ImageGeneratorService.php`.
- ❌ `public/locale/fr-FR/` n'existe pas. Le catalogue est `locale/fr-FR/LC_MESSAGES/messages.po`. Les textes du thème sont dans `packages/avatawork/default/locale/...`.
- ✅ Tous les autres chemins existent.
- ✅ Les règles de la maison sont justes : `scripts/build-locales.php`, `app:locale:extract` existe bien (à ne pas lancer), et `run-release-authenticated-e2e.mjs` lit `AVATAWORK_E2E_GREP`.

### A1 · Changer de modèle vide les références

| Affirmation | Verdict | Ce que dit le code |
|---|---|---|
| `selectModel()` appelle `reset()` | ✅ | `imagine.js:410-411`, `video.js:355-356` |
| `reset()` remet les réglages puis `clearAttachments()` (images, media, libraryReferences) | ⚠️ | Vrai en Image (`imagine.js:881-917`). En Vidéo, `clearAttachments()` vide seulement `frameItems` et `media` (`video.js:1040`). La vidéo et le son source sont effacés ailleurs : `syncSourceVideoCompatibility` et `syncSourceAudioCompatibility` (`video.js:1496-1530`), appelés par `selectModel`. |
| Le watcher `adapter` refait `reset()` et affiche le toast | ⚠️ | En Image, le toast ne part que si des fichiers étaient joints (`imagine.js:236-240`). En Vidéo : `reset()` sans toast (`video.js:195`). **Nouveau :** le watcher compare tout l'objet adapter, donc épingler un modèle (`imagine.js:396`) peut aussi vider les références. À confirmer en recette. |
| Changer d'outil passe par `selectModel` ou `reset` | ✅ | `imagine.js:470,477,483`, `video.js:453,460,466`. En Image, quitter « Modifier » efface aussi l'image source (`imagine.js:458`). |
| Le prompt n'est vidé que par un template verrouillé et « Nouveau » | ✅ | `templates.js:675` et `imagine.js:1552`. Aussi : un template non verrouillé remplace le prompt (`templates.js:693`) et `clearTemplate()` le vide (`:723`). |
| Numéros de ligne | ⚠️ | Justes, sauf `clearAttachments` (902) et l'envoi : `submit()` est à 1027 et le FormData à 1066-1109. |
| `snippets/model-references.twig` | ❌ | N'existe pas. Les références sont affichées par `snippets/composer-attachments.twig` et `snippets/studio-options-fields.twig:57-121`. |
| Limites `images.limit`, `frames.limit`, `media_inputs[].limit` | ✅ | `imagine.js:581`, `video.js:608,670` |
| Vidéo : `frameItems`, vidéo source, son source | ✅ | `video.js:100-104` |
| Zone « Vidéos de référence » de Seedance | ⚠️ | Seulement sur Seedance 2.5 ; Kling 4.0 en a une aussi (limite 5). |

### A2 · « Remixer » perd les références

| Affirmation | Verdict | Ce que dit le code |
|---|---|---|
| Le serveur garde une copie de chaque fichier avec `meta.slot` | ⚠️ | Seulement les **images** (`InputMediaStore.php:44-50,140`, jpeg/png/webp/gif). Les vidéos et sons de référence (Seedance 2.5, Kling 4.0) ne sont jamais gardés. L'image source de « Modifier » ne l'est pas non plus, car elle part en `source_image_url`. |
| `actionRemix` remet prompt et réglages, change de modèle, retélécharge | ⚠️ | Oui, mais `restoreInputFiles` ne remet que les fichiers `image/*` (`model-params.js:1148`). |
| Cause 1 : course entre le watcher et les téléchargements | ❌ | Pas de course. Le watcher Alpine passe en microtâche, avant `$nextTick` et avant tout `fetch`, donc l'ordre est déterministe. Le seul vrai défaut est le double `reset()`. |
| Cause 2 : tout est rangé dans `images` et coupé à la limite ; sans bloc `images`, rien n'est remis | ✅ | `imagine.js:1631-1636`. En plus, les fichiers d'une zone `media_` absente du nouveau modèle tombent dans `images`, et les zones présentes sont remplies sans contrôle de limite (`model-params.js:1150-1156`). |
| Cause 3 : l'image source de « Modifier » est jetée | ⚠️ **pire** | Elle disparaît de l'écran (`imagine.js:1583`), mais `source_image_id` reste dans les paramètres et repart à l'envoi suivant (`imagine.js:1038`, `ImagesApi.php:177-183`). L'ancienne source est donc réutilisée sans être affichée. |
| Cause 4 : la vidéo et le son source ne sont pas remis | ✅ | `video.js:1640`, commentaire explicite |
| Cause 5 : les identifiants de la Bibliothèque repartent en double | ⚠️ **pire** | Les cibles ne sont pas perdues. `source_image_ids` et `source_image_targets` repartent sérialisés en JSON (`imagine.js:1500`), et le serveur fait `new Id('["uuid"]')`, ce qui donne **NotFound** (`ImagesApi.php:269,322-324`). Un remix qui contenait une image de la Bibliothèque est donc très probablement refusé. Même schéma en vidéo avec `frame_library_item_ids` et `frame_library_item_positions`. |
| Cause 6 : l'ordre n'est pas garanti | ❌ | Le serveur met la Bibliothèque en premier (`ImagesApi.php:101-104`), mais l'écran l'affiche aussi en premier (`imagine.js:582-599`). L'ordre est le même. |
| Cause 7 : anciennes générations sans zone | ✅ | `InputFilesResource::legacy()` renvoie `meta: null` (`:94`). |
| `addMeta` existe | ✅ | Déjà utilisé : `InputMediaStore.php:98` |
| `reviseNotice()` | ⚠️ | Il est dans `model-picker.js:331`, pas dans `model-params.js`. |
| `tests/e2e/studio-batch.spec.ts` existe | ✅ | Il existe. |

### A3 · Remixer ailleurs

| Affirmation | Verdict | Ce que dit le code |
|---|---|---|
| Le bouton est inclus deux fois dans `imagine.twig` et `video.twig` | ✅ | Il est aussi dans `composer.twig:161`. |
| Le fil des créations et l'historique ouvrent la page de résultat | ✅ | `templates.js:342-348`, `recents.js:163-175`. **Nouveau :** `openCreation` mène toujours à `app/imagine/<id>`, même pour une vidéo (`templates.js:344`). |
| Éditeur de documents : `asset-card.js:200`, puis `editor.js` | ✅ | Les appels sont à `editor.js:1678` et `:2145`. Il y a aussi l'annotation vidéo (`editor.js:3942`). |
| La Musique ne remet aucun fichier | ✅ | Le Studio Musique **n'a aucune pièce jointe** : pas de zone dans `composer.twig:191`, et aucun modèle musique n'a de `media_inputs`. Rien à restaurer. |

### B1 · Tableau des références

| Affirmation | Verdict | Ce que dit le code |
|---|---|---|
| Trois formes : `images`, `frames`, `media_inputs` avec type et limite | ⚠️ | Les trois existent (37, 48 et 43 modèles). **Aucun champ `type`** : le genre se lit dans `mime`. `frames` a aussi un mode « référence » (`mode`, `endpoint_reference`, `reference_mode`). |
| 133 modèles image et vidéo | ✅ | 64 image et 69 vidéo |
| `schema.json` décrit ces blocs | ❌ | `config` est un objet libre (`schema.json:260-263`). |
| Aucun script de tableau n'existe | ⚠️ | `scripts/audit-falai-models.js --report` imprime déjà un tableau, mais sur les entrées produit, pas sur les zones ni les limites. C'est la base à réutiliser. |

### B2 · MiniMax H3 et H3 Max

| Affirmation | Verdict | Ce que dit le code |
|---|---|---|
| Seulement des images clés départ et fin (`image_url`, `end_image_url`) | ✅ | `base.json:14890` et `:15038` |
| Pas de bloc `product` | ✅ | Confirmé |
| `hasReferenceMedia()` choisit l'adresse « référence » | ⚠️ | Il ne choisit pas l'adresse : il force le type d'image clé à `reference`. Il ne compte que les zones dont **tous** les mime sont vidéo ou son, avec `endpoint` égal à `frames.endpoint_reference` (`VideoService.php:385-403`). L'adresse bascule à la ligne 283 seulement s'il y a des images clés. Sinon, une zone remplie qui a son propre `endpoint` impose l'adresse (`:324-325`). |
| Seedance 2.5 est branché ainsi | ✅ | `base.json:3501` |
| « Mettre à jour le tarif si l'adresse coûte autrement » | ❌ | Le coût ne dépend jamais de l'adresse, seulement de la clé du modèle et de paliers (`CostCalculator.php:192-231,395`). Si le prix diffère, il faut un palier ou une carte séparée. |

### B3 · Autres modèles

| Affirmation | Verdict | Ce que dit le code |
|---|---|---|
| 42 modèles vidéo n'acceptent que des images clés, sans aucune référence | ⚠️ | Le compte de 42 est juste, mais **8 acceptent déjà des références** par `frames` : Seedance 2.0 T2V et Fast, Seedance 2.0 Ref et Fast Ref, Gemini Omni Flash, Veo 3.1, Kling 3 Standard et Pro. **34** sont vraiment limités au départ et à la fin. |
| Familles citées | ⚠️ | Kling O3 Standard et Pro ont déjà une zone de références ; seul O3 4K est dans le lot. Les autres familles sont bien dedans. |
| Anomalie Seedance 2.0 Reference | ❌ | Ce n'est pas une anomalie : `mode: "reference"`, limite 9, obligatoire. Les images partent comme références. |
| 16 modèles sans aucune image | ✅ | Les exemples sont justes. Les seuls modèles vidéo de la liste sont Ray 3.2 et Marey. |

### C1 · Bouton « Remixer »

| Affirmation | Verdict | Ce que dit le code |
|---|---|---|
| Rangée « What would you like to do? » sous le résultat | ✅ | `generation-actions.twig:18,35-37` |
| États en cours et terminé, mêmes emplacements en Vidéo et Musique | ⚠️ | Image et Vidéo ont bien un état « en cours » avec actions (ligne 95, include à 128) et un état terminé. Le premier état Vidéo s'appelle « Preparing... ». La **Musique n'a pas d'état « en cours » avec actions** : seulement « Composing... », sans bouton (`composer.twig:112`). |
| Libellé « Remixer » | ✅ | Déjà traduit (`messages.po:26073`) |

### C2 · Registre : marque, famille, version, date

| Affirmation | Verdict | Ce que dit le code |
|---|---|---|
| `BRANDS` devine la marque, avec un commentaire qui annonce un champ `brand` | ✅ | `model-picker.js:93,144` |
| `provider` vaut « fal.ai » pour la plupart | ❌ | Faux. Pour les 119 modèles fal, `provider.name` est **déjà la marque** : Kuaishou AI Team 29, Black Forest Labs 15, ByteDance 15, Google 8… Seuls les 14 modèles hors fal n'ont pas de `provider`. |
| `product.family` existe | ✅ | 111 occurrences. Le schéma ne le décrit pas. |
| 31 modèles sans `product` | ✅ | La liste est confirmée. |
| Version et date absentes | ✅ | Aucune occurrence |

### C3 · Sélecteur de modèles

| Affirmation | Verdict | Ce que dit le code |
|---|---|---|
| Fenêtre commune, grille de 2 colonnes, sans groupe ni tri | ✅ | `studio-models-modal.twig:20` |
| Utilisée par les Studios, le chat, l'éditeur et la timeline | ✅ | 12 inclusions, confirmées |
| Les fonctions de groupe servent au Studio visuel et au chat | ❌ | Seuls les tests les appellent. Le chat et le Studio visuel utilisent le mixin `modelPicker` et une **autre** fenêtre, `snippets/models-modal.twig`. |
| Épingle, « Upgrade plan », lien détail, `adapterDisplayName` | ✅ | Tout est là. `adapterDisplayName` est défini dans `model-workflows.js:228`. |
| Recherche à ajouter | ❌ | Elle **existe déjà** (`studio-models-modal.twig:17,22`). Il manque l'ouverture automatique des groupes et la touche Entrée. |
