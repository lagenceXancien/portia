# Import d'une arborescence de dossiers liée à SharePoint

Construit dans un espace l'arborescence validée (clients, projets,
sous-projets sans limite de niveaux), relie chaque dossier à son dossier
SharePoint et, sur demande, crée la source de chaque liaison et lance sa
première synchronisation.

## Le fichier de l'arborescence

```json
{
  "site": "https://lagencexci.sharepoint.com/sites/LAGENCEX",
  "drive": "b!RR-wI605a0SScGi-uYO5-7OcgD9nPDJJpsXR3MeMaQsffgFTKijBTrdyHoBX6Ikk",
  "folders": [
    {
      "name": "Orange Côte d'Ivoire",
      "type": "client",
      "sharepoint_path": "/Clients/Orange",
      "children": [
        {
          "name": "Campagne Tabaski 2026",
          "sharepoint_path": "/Clients/Orange/Tabaski 2026",
          "children": [
            { "name": "Tournage", "sharepoint_path": "/Clients/Orange/Tabaski 2026/Tournage" }
          ]
        }
      ]
    }
  ]
}
```

- `site` : adresse ou identifiant du site, déjà connecté dans l'espace.
  Vide, il désigne le seul site connecté.
- `drive` : identifiant de la bibliothèque sélectionnée pour ce site dans
  l'espace. Vide, la bibliothèque sélectionnée est prise ; renseigné, il
  doit lui correspondre.
- `folders` : les clients ; sous `children`, les projets, à n'importe
  quelle profondeur. Le `type` peut être omis : premier niveau `client`,
  tout le reste `project`. Un `client` sous un autre dossier est refusé.
- `sharepoint_path` : chemin du dossier dans la bibliothèque, depuis sa
  racine. Deux dossiers ne peuvent pas viser le même chemin ; deux
  dossiers d'un même parent ne peuvent pas porter le même nom, la casse ne
  comptant pas.

## Obtenir le squelette du fichier depuis SharePoint

Sur la recette, où le site et la bibliothèque sont connectés dans l'espace,
la commande d'export écrit le squelette du fichier à partir des dossiers de
la bibliothèque, sans rien écrire dans Portia :

```
php bin/console app:work-folder:export-tree <id de l'espace> --as=<e-mail> --root=/Clients --output=arbre-brut.json
```

`--as` est un membre dont le compte Microsoft est relié dans l'espace ;
`--root` est le dossier dont les enfants sont les clients (la racine de la
bibliothèque par défaut) ; `--depth` limite la profondeur lue (6 par
défaut) ; `--site` et `--drive` ne servent que si plusieurs sites sont
connectés. Le fichier obtenu reprend tout ce qui est dans la bibliothèque :
le propriétaire retire ce qui ne doit pas devenir un dossier Portia,
valide les noms, et le fichier validé est celui que l'import lit.

## La commande d'import

```
php bin/console app:work-folder:import-tree <id de l'espace> <arborescence.json> --as=<e-mail> [--apply] [--sync]
```

`--as` est le propriétaire de l'espace, dont le compte Microsoft est relié
dans l'espace : les liaisons et les sources SharePoint l'exigent.

Sans `--apply`, rien n'est écrit. La sortie donne une ligne horodatée par
dossier puis un tableau :

| Colonne | Valeurs |
| --- | --- |
| `folder` | `to create`, `exists`, `created`, `error` |
| `binding` | `to bind`, `already bound`, `bound`, `blocked`, `error` |

Une ligne `blocked` signale un chemin déjà importé par une autre liaison :
par exemple un dossier lié à la racine `/` de la bibliothèque avec ses
sous-dossiers, comme le dossier de test « Veilles » sur la recette.
Portia ne vérifie que le chevauchement de ses propres dossiers ; cette
commande compare aussi les chemins SharePoint, pour que l'essai à blanc
montre les doublons avant tout import. C'est au propriétaire de retirer la
liaison en trop avant `--apply`.

Avec `--apply`, les dossiers sont créés parents d'abord, puis liés sans
leurs sous-dossiers : chaque sous-dossier SharePoint a son propre dossier
Portia. Avec `--apply --sync`, chaque liaison nouvelle reçoit sa source et
sa première synchronisation ; l'import des documents est ensuite fait par
les tâches planifiées, lentement (de l'ordre de 17 heures pour 1 000
documents).

La commande est rejouable : un dossier existant est reconnu par son parent
et son nom sans la casse, une liaison par son chemin. Rien n'est jamais
renommé, retypé ni supprimé ; un dossier existant du mauvais type est
signalé `error` et laissé tel quel. Deux `--apply` de suite donnent le même
résultat, le second ne crée rien. Le code de sortie est 1 quand une ligne
est `blocked` ou `error`, 2 quand la commande n'a pas pu démarrer (fichier,
espace, compte, bibliothèque).

## Recette

1. Vérifier que la migration `Version46770` est passée et que le site et
   la bibliothèque sont connectés dans l'espace (réglages Microsoft).
2. Essai à blanc, sortie envoyée à Yves :
   `php bin/console app:work-folder:import-tree 019f50c7-4ab7-713a-8f0f-5938eed88492 arbre.json --as=<compte>`
3. Après accord : la même commande avec `--apply --sync`.
4. Vérifier à l'écran : l'arbre complet, les droits (un membre sans accès
   ne voit pas les dossiers), les premiers documents au bon endroit, et
   qu'aucun fichier d'un sous-dossier n'apparaît dans le dossier parent.
5. Si un import s'interrompt en route : `app:access:rebuild-folder-closure`
   reconstruit la table des ancêtres, puis relancer la commande.
6. Garder le fichier JSON : il servira tel quel en production.

## Où est le code

- `src/Microsoft/Application/TreeImport/` : lecture du fichier
  (`TreeDefinitionReader`), préparation du passage (`TreeImportPreparation`),
  recherche ou création des dossiers (`TreeFolderResolver`), décision par
  liaison (`TreeBindingPlanner`), parcours (`WorkFolderTreeImporter`),
  passerelle SharePoint (`SharePointTreeGatewayInterface`, implémentation
  Graph `GraphSharePointTreeGateway`, localisation du site et de la
  bibliothèque `SharePointWorkspaceConnectionLocator`, résolution d'un
  chemin `SharePointPathResolver`).
- `src/Presentation/Commands/ImportWorkFolderTreeCommand.php` : la commande
  d'import ; `ExportWorkFolderTreeCommand.php` et `SharePointTreeExporter`
  pour l'export du squelette.
- Tests : `tests/Unit/Microsoft/TreeImport/`, sans SharePoint, avec la
  bibliothèque en mémoire `tests/Support/InMemorySharePointTreeGateway.php`
  et la fixture `tests/Fixtures/import/work-folder-tree.json`.
