# Validation de préversion — 9 septembre 2026

Version applicative : `8a681cd8ecf14f55b22319214314bc3cfe0e9939`.
La préversion est déployée. La production n’a pas été déployée.

Sauvegarde, migrations 46300/46400, renouvellement du cache et contrôles de santé réussis. Les données de préversion ont été conservées.

Le planificateur fonctionne toutes les minutes sans Temporal. Plusieurs passages automatiques ont réussi en moins d’une seconde sur des files vides.

Les 592 tests JavaScript passent et la construction frontend réussit. La suite PHP complète a rencontré deux erreurs d’accès Windows ; les dix tests des classes concernées ont ensuite réussi avec les accès nécessaires. Les tests ciblés Veille, SharePoint et verrou cron passent.

La recette métier reste ouverte : modules et connexions de test à configurer en préversion, ainsi que le scan antivirus des imports. Aucun contrôle de sécurité n’a été désactivé.

Le compte rendu opérationnel détaillé est conservé localement, hors du dépôt.
