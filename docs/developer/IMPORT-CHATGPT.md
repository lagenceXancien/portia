# Import des conversations ChatGPT

Les responsables qui travaillaient dans ChatGPT retrouvent leurs anciennes
conversations dans l'historique du chat de Portia, datées comme à l'origine,
et peuvent les rouvrir et les continuer avec les modèles de Portia.

## Ce qui est importé

L'entrée est l'export de l'extension de navigateur ChatVault : un dossier par
conversation, contenant un fichier JSON (`"schema": "chatvault-export/v1"`)
et, à côté, un dossier `assets/` avec les images téléchargées. Le rapport
global `ChatGPT-Export-report.json` est ignoré.

| Élément de l'export | Dans Portia |
| --- | --- |
| Titre, adresse `chatgpt.com/c/<id>` | titre de la conversation ; l'identifiant sert à ne jamais importer deux fois la même conversation |
| Messages `user` et `assistant`, avec leur date | messages chaînés dans l'ordre, date d'origine conservée ; la conversation prend la date du premier et du dernier message |
| Messages `tool` | écartés, sauf ceux qui portent un fichier produit (image), repris comme message de l'assistant |
| Marqueurs de citation cassés (`cite turn0search0`, `【4†source】`) | retirés |
| Images présentes dans `assets/` | copiées dans le stockage privé et rattachées à leur message |
| Liens web | gardés dans le texte, une seule fois chacun |
| Fichiers que l'export n'a pas pu récupérer | signalés par leur nom à la fin du message |
| Modèle | le modèle par défaut du chat (`features.chat.default_model`), affiché à la réouverture |

Une conversation qui commence par l'assistant démarre au premier message de
l'utilisateur. Une conversation sans message utilisable est refusée et
listée comme telle.

## Procédure

1. Obtenir l'accord de la personne concernée : ses conversations peuvent
   citer des clients réels.
2. Vérifier que son compte existe dans l'espace Portia visé.
3. Déposer le dossier de l'export sur le serveur, puis lancer un essai à
   blanc, qui n'écrit rien :

   ```
   php bin/console app:import:conversations /chemin/export --user=prenom.nom@lagencex.com
   ```

   La sortie donne une ligne par fichier : statut (`new`, `already imported`,
   `invalid`), messages gardés et écartés, images, liens, fichiers manquants.
   Avec la pile Docker : `docker compose exec app php bin/console …` après
   avoir copié le dossier dans le conteneur (`docker compose cp`).

4. Lancer l'import :

   ```
   php bin/console app:import:conversations /chemin/export --user=prenom.nom@lagencex.com --apply
   ```

   La commande archive les conversations nouvelles dans le stockage privé et
   crée un travail d'import. Les tâches planifiées créent les conversations
   par lots de 100 à chaque passage ; `php cron.php` les exécute tout de
   suite. L'avancement est dans la table `import_job`.

5. Relancer la même commande sur le même dossier ne crée rien : chaque
   conversation est reconnue par son identifiant ChatGPT. Les fichiers
   invalides sont listés et laissés de côté.

Option `--workspace=<id>` pour importer dans un autre espace que l'espace
courant du compte.

## Où est le code

- `src/Import/Infrastructure/Adapters/ChatGpt/` : lecture et nettoyage de
  l'export (`ChatGptExportReader`, `ChatGptAttachmentReader`), recréation de
  la conversation (`ChatGptConversationBuilder`, `ChatGptAttachmentStore`),
  plan et archive de l'import (`ChatGptImportPlanner`, `ChatGptExportArchive`,
  `ChatGptImportPackager`), adaptateur du module Import
  (`ChatGptMigrationAdapter`, clé `chatgpt`).
- `src/Presentation/Commands/ImportConversationsCommand.php` : la commande.
- `src/Import/Infrastructure/Listeners/ProcessImportJobs.php` : la tâche
  planifiée du module Import, qui exécute les travaux. Elle écarte aussi une
  conversation en double dans le même lot, et s'arrête sur une erreur de base
  au lieu d'importer une seconde copie.
- Tests : `tests/Unit/Import/`, fixtures anonymisées dans
  `tests/Fixtures/import/chatgpt/`.

## Limites

- Les fichiers autres que les images présentes dans l'export ne sont pas
  récupérés : ChatGPT ne les fournit pas à l'extension.
- Le coût des messages importés est nul ; la conversation ne consomme des
  crédits qu'à partir du premier message écrit dans Portia.
- L'import ne modifie jamais une conversation déjà présente.
- Un fichier illisible (pièce jointe abîmée, écriture refusée par le stockage)
  arrête tout le travail, qui ne reprend pas seul : relancer la commande. Les
  conversations déjà importées sont ignorées.
