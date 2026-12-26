# Exploitation et qualification

## Dimensionnement accepté

Recette : **Hostinger KVM 1**, abonnement mensuel, Royaume-Uni, **1 vCPU, 4 Go RAM, 50 Go NVMe**. Environnement exclusivement consacré aux premiers essais Agents API, sans engagement de disponibilité. La coexistence de PHP, base, Temporal et RoadRunner sur ce VPS reste à mesurer.

Production : **VPS distinct dimensionné après mesure**, sans plafond d'infrastructure fixé a priori. Objectif commercial : **1 000 comptes**, et non 1 000 missions concurrentes. La concurrence, la durée et la répartition des missions dimensionneront les workers, la base et les connexions fournisseur. Le plafond de crédits accepté par chaque client reste obligatoire.

## Installation de recette

1. Installer la release avec les dépendances PHP/JS existantes et l'extension gRPC. Sauvegarder base et stockage avant migration. Appliquer les migrations avec la commande Doctrine habituelle, dont `Version46600`. Aucune migration n'est appliquée automatiquement par le module.
2. Copier `config/agent-work/recette.example.json` hors du répertoire public vers `/etc/avatawork/agent-work.json`. Ajouter les UUID des espaces pilotes. Les paramètres série `1 worker / 1 mission / 600 secondes` sont un point de départ fonctionnel, pas une capacité qualifiée.
3. Renseigner la clé OpenAI dans l'administration (Réglages › OpenAI) ; configurer `AGENT_WORK_PROFILE`, un `AGENT_WORK_MCP_SECRET` aléatoire d'au moins 32 caractères et éventuellement `AGENT_WORK_WEBHOOK_SECRET`. Utiliser un projet OpenAI séparé et des secrets/base/stockage distincts de la production. Le `.env.example` contient uniquement les noms des paramètres.
4. Ajouter un modèle réellement accessible au compte et autorisé dans le registre/offre Avatawork. Partir de `model.example.json`, renseigner ses tarifs en **crédits par unité**, documenter les preuves, puis marquer le profil qualifié. Les tarifs `null` bloquent la publication. Ne pas substituer zéro à un prix absent.
5. Créer le namespace Temporal de recette avec l'outillage existant et le renseigner dans `TEMPORAL_NAMESPACE` du `.env` (avec `TEMPORAL_ADDRESS`). Depuis le 27/09/2026, les unités systemd lisent le `.env` de l'application : RoadRunner (`deploy/agent-work/roadrunner.yaml`) et PHP voient donc les mêmes valeurs. Un fichier `/etc/avatawork/*.env` reste possible pour surcharger un worker. Les unités restent des exemples à adapter au chemin d'installation et au binaire RoadRunner local.
6. Démarrer le worker puis le timer de dispatch. `php bin/console app:missions:dispatch` publie les workflows et traite la réception ainsi que le nettoyage différé. Cette commande n'installe pas Temporal.
7. Configurer `mcp_url` vers l'URL HTTPS publique se terminant par `/agent-work/mcp`. La passerelle vérifie un jeton distinct pour chaque mission ; les clés OpenAI et les secrets tiers ne sont pas transmis à la sandbox. Le transport utilise `server_url` et `authorization`. [Contrat MCP](https://developers.openai.com/api/docs/guides/agents-api/tools/mcp)
8. Activer `enabled` uniquement pour les espaces pilotes puis lancer une mission manuelle depuis `/app/missions`, avec plafond accepté. Enregistrer compte/modèle, timestamps, opérations, artefacts et coûts réels.

Le choix `PRIVATE_STORAGE_DRIVER=s3` réutilise Flysystem et le SDK AWS déjà présents. Configurer bucket privé, région et éventuellement endpoint HTTPS/path-style ; les credentials suivent la chaîne AWS standard. Cette bascule n'effectue **aucune migration automatique** des fichiers privés locaux existants. Copier/vérifier les objets avant changement de driver. Le stockage local persistant convient à la recette sur un seul serveur.

## Rapprochement et arrêt

Rapport local sans contenu de mission :

```sh
php bin/console app:missions:operations
```

Après vérification des coûts natifs dans les données fournisseur :

```sh
php bin/console app:missions:operations --mission=UUID --native-credits=VALEUR --evidence=REFERENCE_PREUVE
```

Pour une écriture d'issue inconnue, vérifier l'objet distant ou l'opération du service métier, puis fournir un fichier JSON `{ "output": "résultat vérifié", "credits": VALEUR }` :

```sh
php bin/console app:missions:operations --operation=UUID --outcome=done --result-file=PREUVE_JSON --evidence=REFERENCE_PREUVE
```

Cette commande enregistre l'issue confirmée ; elle ne répète pas l'écriture. Utiliser `failed` uniquement si l'échec est établi. Après un arrêt du serveur, une lecture, un dépôt, un souvenir, un rappel, une Routine proposée ou un travail confié repartent seuls (`OperationGateway::repeatable()`) ; toute autre modification n'est jamais rejouée : l'Agent apprend qu'elle a peut-être eu lieu et vérifie avant de la redemander. Les comptes d'exploitation autorisés sont responsables des justificatifs. Les montants déjà réglés ne sont pas réécrits par le rapprochement de coût natif.

L'arrêt global est `enabled=false` ; l'arrêt par espace ajoute son UUID à `stopped_workspace_ids`. Le profil est relu par les workers. Le dispatch, l'arrêt, le rapprochement et le nettoyage doivent continuer à fonctionner. Ne pas arrêter tous les workers en pensant que cela annule les sessions OpenAI. Une demande d'arrêt bloque les prochains appels métier avant la confirmation fournisseur.

Les nettoyages ont une reprise avec temporisation après erreur, y compris un conflit fournisseur pendant l'arrêt. Les livrables locaux sont conservés. Les traces détaillées sont purgées après la conservation configurée et le rapprochement de la facturation. L'effacement de compte utilise également le mécanisme Privacy existant.

## Campagne de qualification obligatoire

Fixer les seuils **avant** la campagne finale. Tester les parcours simples avant d'augmenter la charge, puis distinguer les limites du VPS, de la base, des workers et du fournisseur. Mesurer la fréquence/durée/attente des missions pour relier 1 000 comptes à une concurrence réelle.

| Indicateur | Preuve à conserver |
|---|---|
| Concurrence maximale qualifiée | Charge et catégories décrites, sessions actives, saturation CPU/RAM/disque, erreurs et limites fournisseur |
| Latence des files | Distribution du temps entre commande persistée et première activité, à plusieurs charges |
| Taux de reprise | Coupure navigateur, worker et accès fournisseur ; nombre de reprises automatiques et interventions, aucun doublon métier |
| Coût par mission | Moyenne et dispersion **par catégorie**, coûts OpenAI/tiers/infrastructure distincts des crédits facturés |

La configuration `production.example.json` laisse ces indicateurs inconnus et toutes les preuves non validées. `RuntimeProfile` bloque le démarrage en production sans valeurs, seuils et justificatifs, ainsi que les validations compte/modèles/parcours/confidentialité/sauvegardes. Tester ensuite la configuration du VPS de production : ne pas extrapoler linéairement les résultats du KVM 1.

Surveiller : missions en rapprochement, workers sans progression, erreurs d'export, opérations `executing` après expiration du verrou (300 s ; au-delà, la reprise ci-dessus s'applique au passage suivant), erreurs de base répétées (après une erreur, un moteur rouvre seul sa connexion : `bootstrap/worker.php`), consommation retardée et nettoyages non terminés. Le rapport local est une base d'observation ; l'alerte d'exploitation et les mesures système/Temporal doivent être raccordées à la supervision du déploiement.
