# Sorties multiples des studios image

Le nombre d’images est proposé pour les modèles dont le catalogue déclare `num_images`, `num_results` ou `num_samples`, avec leurs bornes propres. Les modèles sans ce paramètre gardent leur comportement actuel.

Les générations Fal conservent la première image dans `output_file` et les suivantes dans une relation de fichiers. L’API expose toutes les images, dans l’ordre fournisseur, dans `output_files`. Les anciennes générations restent compatibles. Les fichiers supplémentaires suivent les mêmes droits, le même stockage et la même suppression que la génération.

Imagine permet de sélectionner une image du lot pour l’ouvrir, la télécharger ou la modifier. Visual Studio conserve le lot dans le projet et permet d’en sélectionner la sortie dans l’inspecteur ; cette sélection est propagée au résultat final. La bibliothèque affiche le nombre d’images du lot.

L’estimation et la réservation des crédits prennent en compte le nombre choisi. La facturation finale continue d’utiliser les unités Fal, sans les multiplier une seconde fois. Un rappel de fin déjà traité ne crée ni fichiers ni débit supplémentaires.

## Déploiement

Appliquer la migration `Version20260919095000` du pilote utilisé (MySQL ou SQLite) avant d’activer le nouveau code, puis vider le cache de métadonnées Doctrine (`php bin/console orm:clear-cache:metadata`), régénérer les proxies et templates (`php bin/console app:cache:warm`) et reconstruire les assets. Sans actualisation du mapping, les entités hydratées ne connaissent pas la collection `additionalOutputFiles` et la lecture des images ou des conversations associées peut échouer avec une erreur 500. Elle crée uniquement `library_image_output_file`, sans réécrire les générations existantes. La migration SQLite est testée en mémoire avec sauvegarde, rechargement et suppression des fichiers ; la migration MySQL a été appliquée sur la base MariaDB locale le 19 septembre 2026, puis la sérialisation de la conversation concernée et des 12 images existantes a été vérifiée.

Le retour au code précédent peut conserver cette table. La migration refuse une suppression automatique de la table pour éviter de perdre les liens vers les images supplémentaires.

Les images supplémentaires déjà abandonnées par les anciennes générations ne sont pas récupérées rétroactivement.
