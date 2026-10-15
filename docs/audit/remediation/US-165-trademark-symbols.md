# US-165 — Usage des signes ™ et ® dans le produit

Date : 2026-10-01. Story de développement ; dépend de la réponse du vendeur
sur le statut de la marque (US-163), qui n'est pas connue.

## Recensement

Recherche des signes `™`, `®`, de leurs entités HTML et des formes `(TM)`
et `(R)` dans l'interface, les courriels, les traductions, les données, la
documentation et les extensions internes. Le dossier `vendor/` et les
fichiers construits ne sont pas comptés ; ces derniers sont produits à
partir des sources recensées.

| Signe | Occurrences | Où |
| --- | --- | --- |
| `®` | **0** | nulle part |
| `™` | 14 lignes, sur 3 noms | voir ci-dessous |
| `™` sur « Avatawork » | **0** | le nom du produit n'en porte pas |

Les 14 lignes, toutes sur des noms de fonctions internes au produit, pas
sur le nom du produit :

| Nom | Fichiers | Lignes |
| --- | --- | --- |
| PromptKit™ | `resources/views/sections/dashboard/Promptkit-media.twig` | 2 : titre et bouton du tableau de bord |
| PromptMaster™, Image PromptMaster™, PromptMaster™ Vidéo | `data/writer-content-library.php`, `data/writer-content-legacy-title-map.php`, `data/writer-system-presets-source.json` | 9 : titres et descriptions de modèles livrés |
| Calendrier Social Pro™ | `data/writer-content-library.php`, `data/writer-system-presets-source.json` | 3 : titre et description d'un modèle livré |

Hors recensement : une table de décodage de caractères mal encodés dans
`SystemPresetCatalogService.php` contient `™` comme valeur de
correspondance ; ce n'est pas un affichage.

Base de la recette : aucun modèle enregistré ne contient `™` ni `®`.

## Décision prise

| Critère de la fiche | Résultat |
| --- | --- |
| Recensement | fait, ci-dessus |
| Retrait de `®` si aucun enregistrement | **sans objet** : `®` n'est utilisé nulle part |
| `™` | **conservé**. Le signe `™` ne prétend à aucun enregistrement ; il est licite sur un signe non déposé. Son retrait ou son maintien relève de la réponse du vendeur (US-163) et du conseil de l'acquéreur |

Point à soumettre au juridique avec US-163 : les trois noms portant `™`
sont des noms de fonctions, « PromptKit », « PromptMaster » et « Calendrier
Social Pro ». Leur disponibilité n'a pas été vérifiée. Si l'acquéreur ne
souhaite revendiquer aucun signe, le `™` se retire en modifiant les
quatorze lignes des quatre fichiers ci-dessus et les titres des modèles déjà
importés en base.

## Garde-fou

`TrademarkSymbolContractTest`, 2 tests : le signe `®` ne doit apparaître
dans aucune source du produit ; tout nouvel usage de `™` sur un autre nom
que les trois recensés fait échouer la suite, pour que ce document soit
mis à jour. Le test existant `AvataworkBrandContractTest` vérifiait déjà
l'absence de `®` sur la mise en page publique.
