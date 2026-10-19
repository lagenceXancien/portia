# Stabilisation du cron local — 5 septembre 2026

## Causes établies

1. Le pilote SharePoint utilise Temporal sur 127.0.0.1:7233, sans serveur à cette adresse. Le client RPC avait des tentatives illimitées : ProcessSharePointImports retenait le cron jusqu’à sa terminaison Windows.
2. La découverte SharePoint avait une limite d’éléments mais aucune durée de passe. Un corpus volumineux retardait tous les traitements suivants.
3. PHP 8.2.12 / php_grpc.dll sur cette installation Windows provoque une violation d’accès native à l’arrêt. La fermeture explicite du canal ne suffit pas ; un traitement applicatif terminé pouvait donc avoir un code de sortie d’échec.

## Corrections

- Soumission Temporal limitée à cinq secondes, une tentative RPC ; arrêt du lot au premier échec et budget de vingt secondes entre les soumissions. Les travaux ne sont ni supprimés ni déclarés réussis.
- Sous Windows, soumission gRPC dans un processus enfant limité à huit secondes, lancé avec un tableau d’arguments sans shell. Le processus central ne charge pas de client gRPC et survit à un plantage de l’enfant. L’identifiant déterministe de workflow est conservé.
- Découverte limitée à quinze secondes entre opérations, avec conservation du curseur et de l’offset. Un appel Graph déjà engagé conserve ses propres limites réseau ; quinze secondes n’est donc pas un arrêt brutal.
- Verrou de fichier avant le démarrage de l’application, commun aux lancements manuels et automatiques sur cet hôte. Un second lancement sort sans travail et sans mise à jour de la preuve de fin. Ce verrou n’est pas distribué entre plusieurs machines.
- Trace de fin locale `var/lock/central-cron-completed.json` avec date et durée, écrite après tous les traitements et la persistance. Ne pas la confondre avec le heartbeat de démarrage.
- Tâche Windows conservée chaque minute, session interactive et privilèges limités. Configuration précédente sauvegardée avant la réparation ; les refus de relance observés étaient aussi liés à l’instance précédente encore active. La correction d’identité seule n’était pas suffisante.

## Validation

- Test avec 100 travaux et une adresse TCP locale réservée sans serveur : la passe rend la main en quelques secondes, sans import standard de secours ni changement de l’état queued.
- Test de lancement concurrent : sortie avant bootstrap, sans preuve de fin fictive.
- Suite PHP complète : 2 370 tests, 41 968 assertions, aucun échec, deux skips ; puis test du verrou ajouté séparément (1 test, 6 assertions). Tests SharePoint ciblés réexécutés après isolation Windows : 44 tests, 146 assertions.
- PHPStan niveau 5 sur les services modifiés : réussi. Syntaxe des points d’entrée et diff-check : réussis.
- Cycle automatique après isolation : terminé à 18:07:02 UTC en 29,921 secondes, code Windows 0. Autres observations consignées dans l’audit principal.

## Limites restantes

Temporal n’est toujours pas disponible : le cron est capable de continuer en son absence, mais cela ne met pas en service les imports du pilote Temporal. Il faut un serveur et un worker opérationnels pour valider leur exécution durable. La configuration PHP/gRPC Windows doit être rendue compatible ; l’isolation protège le cron, elle ne répare pas le module natif. La veille locale a pris 78 secondes dans une passe de diagnostic ; des corpus plus importants nécessitent une validation de charge et, si nécessaire, une exécution dédiée des travaux longs.