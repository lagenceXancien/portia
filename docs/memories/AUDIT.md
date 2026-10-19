# Audit — Module Souvenirs

> Etat initial historique, conserve pour la tracabilite. Les limites decrites
> ici ont motive l'implementation actuelle ; le comportement, la facturation
> par reservation et les criteres de release courants sont documentes dans
> `README.md` et `docs/veille/STAGING_RELEASE.md`.

Comportement reel, limites produit, et pistes d'amelioration.

Perimetre lu :

- `src/Ai/Domain/Entities/MemoryEntity.php`
- `src/Ai/Infrastructure/Services/Tools/SaveMemory.php` / `GetMemory.php` / `ChatHistory.php`
- `src/Ai/Infrastructure/Services/Tools/ToolCollection.php` (activation)
- `resources/views/templates/app/account/overview.twig` (les deux bascules)
- `resources/views/templates/app/account/memories.twig` (ecran de gestion)
- `src/Billing/Domain/ValueObjects/PlanConfig.php` (droit de forfait)

## Comment ca marche aujourd'hui

Le module tient en **deux outils** que l'assistant declenche lui-meme :

- `save_memory` — l'assistant enregistre un fait durable sur l'utilisateur,
  spontanement, sans que celui-ci le demande. Son instruction systeme est
  explicite : « vous DEVEZ appeler l'outil AUTOMATIQUEMENT ».
- `get_memory` — l'assistant relit des souvenirs quand il juge en avoir besoin.

Un troisieme outil, `chat_history`, relit les conversations recentes. Il vit
sous le meme titre « Souvenir » dans le compte et sous le **meme droit de
forfait** (`tools.memory`), alors que c'est un mecanisme different.

Activation a trois niveaux, tous respectes : interrupteur d'exploitation
(`option.features.tools.memory.is_enabled`), droit du forfait
(`config.tools.memory`), et preference de l'utilisateur (`memories`,
`history`). L'ecran de compte grise correctement les bascules quand le forfait
ne l'autorise pas.

## Limites produit

### 1. Aucune deduplication : le meme fait s'empile

`SaveMemory::call()` construit un `MemoryEntity` et l'ajoute, sans jamais
regarder ce qui existe deja. Dire deux fois « je travaille dans le conseil »
cree deux souvenirs. Sur des mois d'usage, la memoire se remplit de variantes
du meme fait.

### 2. Aucune mise a jour : les faits perimes cohabitent avec les nouveaux

Il n'existe que la creation. Un utilisateur qui demenage produit un second
souvenir contradictoire, et l'ancien reste. L'assistant recevra les deux, sans
moyen de savoir lequel vaut. C'est la limite la plus dangereuse du module :
elle degrade la qualite des reponses avec le temps, silencieusement.

### 3. Le rappel est chronologique, pas pertinent

`GetMemory` trie par date de creation decroissante et prend les 10 premiers
(50 au maximum). **Aucune recherche semantique** : les souvenirs ne sont pas
vectorises, contrairement aux sources d'un dossier de travail qui passent par
`EmbeddingServiceInterface` et le magasin de vecteurs.

Consequence concrete : passe une centaine de souvenirs, un fait ancien mais
essentiel — « je suis allergique aux arachides », « mon client principal est
X » — devient **inatteignable**. L'assistant ne voit que le recent.

### 4. Le rappel depend du bon vouloir du modele

Rien n'injecte les souvenirs dans le contexte. Ils n'arrivent que si le modele
decide d'appeler `get_memory`, sur la foi d'une instruction textuelle. Un
modele plus faible, ou une question ou le besoin n'est pas evident, et le
souvenir n'est jamais lu. L'utilisateur, lui, croit que « l'IA le connait ».

### 5. L'ecran de gestion ne permet pas de gerer

`/app/account/memories` offre : consulter, changer l'audience, supprimer.
**Pas de creation manuelle, pas de modification, pas de recherche, pas de
regroupement.** Un utilisateur qui voit un souvenir faux ne peut que le
supprimer et esperer que l'assistant le re-enregistre correctement.

### 6. Portee ambigue entre l'utilisateur et l'espace de travail

Les souvenirs sont crees en `Visibility::PRIVATE`, mais `GetMemory` presente
le resultat comme « Workspace memories » et joint le proprietaire de chaque
entree. L'ecran de compte propose de changer l'audience vers l'espace de
travail. Le produit ne dit jamais clairement si un souvenir est personnel ou
partage — alors que la reponse change tout en usage d'equipe.

### 7. Aucune limite de volume

Rien ne borne le nombre de souvenirs par utilisateur. Le forfait autorise ou
non la fonctionnalite, sans quota.

### 8. Gratuit, y compris le stockage

`SaveMemory` et `GetMemory` renvoient tous deux `CreditCount(0)`. Contrairement
aux sources web, aucun embedding n'est calcule : il n'y a donc rien a facturer
aujourd'hui. Mais toute evolution vers la recherche semantique (point 3)
introduira un cout d'embedding qu'il faudra decider de refacturer ou non.

### 9. Deux mecanismes sous une meme etiquette

« Historique du chat » relit des conversations ; « Souvenirs enregistres » relit
des faits extraits. Ils partagent un titre, un droit de forfait et une section
d'ecran, mais n'ont ni le meme cout, ni la meme duree de vie, ni les memes
implications de confidentialite. Les activer ou les vendre separement est
aujourd'hui impossible.

## Ce qu'on peut faire — par rapport valeur / effort

### Rapport le plus fort

**A. Mise a jour et deduplication a l'enregistrement.** Avant de creer, chercher
un souvenir proche ; le remplacer plutot que d'empiler. Traite les points 1 et
2, les deux qui degradent la qualite dans le temps. Peut se faire sans
vectorisation, sur une comparaison de similarite comme celle deja ecrite pour
la deduplication des signaux de veille (`WatchCorroborator`).

**B. Rappel semantique.** Vectoriser les souvenirs a l'enregistrement et
chercher par proximite au message en cours, au lieu du tri par date. Traite le
point 3. L'infrastructure existe deja (`VectorStoreInterface`,
`EmbeddingServiceInterface`), c'est le meme chemin que les sources de dossier.
Introduit un cout d'embedding a arbitrer.

**C. Edition dans l'ecran de gestion.** Ajouter creation manuelle et
modification. Traite le point 5, et donne a l'utilisateur le controle qu'un
module de memoire doit offrir pour etre digne de confiance.

### Ensuite

**D. Injection ciblee plutot que sur decision du modele.** Joindre au contexte
les quelques souvenirs les plus proches, sans dependre d'un appel d'outil.
Traite le point 4. A cadrer avec B.

**E. Separer memoire et historique.** Deux droits de forfait, deux bascules
d'exploitation. Traite le point 9 et ouvre une segmentation commerciale.

**F. Clarifier la portee personnelle / partagee** et poser un quota par
forfait. Traite les points 6 et 7.

## Verdict

Le module **fonctionne** et ses garde-fous d'activation sont corrects a tous
les niveaux. Ce n'est pas un module casse.

C'est un module **qui vieillit mal** : sans deduplication ni mise a jour, la
memoire se degrade a mesure qu'elle grossit, et le rappel chronologique la rend
inutilisable passe une certaine taille. Les trois premieres pistes (A, B, C)
transforment une fonctionnalite demonstrative en une fonctionnalite sur
laquelle un client peut s'appuyer au quotidien.
