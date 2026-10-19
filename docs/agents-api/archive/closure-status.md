# Clôture locale de l’intégration Agents API

Mise à jour : 14 septembre 2026. Base de travail : `10a7fdaa980beeb93b4a877688de2964c27f1e00`.

## Décision de jalon

**Le jalon « développement local terminé » a été réexaminé.** L’[audit frontend/backend du 13 septembre](../frontend-backend-audit-2026-09-13.md) avait reproduit des défauts dans l’application réellement servie. Ses 26 points ont été vérifiés un par un contre le code, puis corrigés : le détail, les décisions prises et ce qui reste ouvert sont dans [le backlog](../backlog.md). Les chiffres ci-dessous portent la date de la campagne qui les a produits.

**La production n’est pas qualifiée et reste désactivée.** Les durées commerciales, les seuils d’exploitation, les capacités du compte OpenAI, les tarifs réels et les intégrations Microsoft/Composio réelles ne sont pas déduits des simulations locales.

## Résultat livré

- Missions durables avec tentatives, reprise, états d’exécution/finance/nettoyage distincts, plafond cumulé et mandats versionnés.
- Règlements partiels, réservations expirées non réutilisées, corrections comptables séparées, surcoûts tardifs absorbés et restitutions idempotentes.
- Effacement transversal des missions d’autres propriétaires, dépendances de contributeurs et acteurs indirects, conservation comptable minimale et gouvernance Privacy versionnée des livrables.
- Conversation Avatawork avec préparation privée depuis chat/dossier, sources confirmées, fichiers multiples, images séparées, extraits multi-parties limitant également les outils et sous-agents, historique paginé, SSE avec reprise et polling de secours.
- Configurations personnelles, d’entreprise et de plateforme, profils épinglés, import OpenAI en brouillon, catalogue versionné d’environnements/skills/plugins/dépendances et preuves liées à la combinaison exacte.
- Délégations Microsoft/Composio avec compte affiché, périmètre, bénéficiaires et expiration ; vaults limités à la passerelle avec rotation, révocation, suppression et rapprochement opérateur.
- Déclencheurs manuels, calendaires et dossiers/SharePoint, déduplication durable, provenance anti-boucle, rattrapage unique et notifications à issue inconnue visibles.
- Observabilité OTLP, incidents à seuils configurables, inspection opérateur, sauvegarde/restauration SQLite ou MySQL avec fichiers privés, stockage S3 et reprise Temporal locale.

## Campagne finale locale

Campagne du 14 septembre 2026, branche `codex/recette-fiabilite-modules`. Le détail des commandes est dans [le rapport de qualification locale](../local-qualification-report-2026-09-14.md).

| Contrôle | Résultat |
|---|---|
| Suite PHP complète | **2 868 tests, 44 626 assertions, 2 ignorés**, aucune erreur ni échec. |
| AgentWork ciblé | **166 tests, 523 assertions**, réussite. |
| JavaScript | **81 fichiers, 635 tests**, réussite. Les messages `localStorage` de certains anciens tests sont des sorties de scénarios attendues ; la commande termine avec le code 0. |
| Analyse statique | PHPStan niveau 5 sur AgentWork et les services modifiés : aucune erreur. |
| Compilation | Réussite. Avertissements existants du minificateur pour `::highlight` et le bloc ApexCharts volumineux. |
| OpenAPI et format du diff | `php bin/sync-openapi-routes.php --check` et `git diff --check` réussis. |
| SQLite | Installation neuve vérifiée ; 12 contrôles Billing persistés ; courses de règlement ; **2 publics, 3 mobiles et 12 authentifiés** réussis. |
| MySQL | Deux passages : MariaDB local (12 contrôles de crédits, courses de règlement, 2 + 3 + 12 scénarios) et MySQL jetable en conteneur, avec restauration conjointe de **79 enregistrements AgentWork et de l'empreinte d'un fichier privé**. |
| S3 isolé | Adaptateur écriture/lecture/suppression, parcours authentifiés, sauvegarde/restauration et empreintes : réussite sur MinIO jetable. |
| Temporal local | Vrai serveur Temporal et worker RoadRunner : workflow créé une fois, second envoi refusé, arrêt du worker entre deux activités, reprise et règlement final à `0,003` crédit simulé. |
| Mobile authentifié | Projet Pixel 7 dans le banc : composeur dans l'écran et réponse reçue, aucune page qui défile latéralement, suivi des demandes ouvrable par son repli mobile. |

Les parcours navigateur utilisent les vraies routes, l’authentification, Access, l’ORM, Billing, les fichiers privés et l’administration Avatawork. Le fournisseur Agents est simulé et les coûts sont synthétiques.

## Garanties démontrées localement

- Une réponse perdue ou une mutation répétée ne crée pas de deuxième mission, écriture, règlement, restitution, notification ou ressource fournisseur.
- Une continuation conserve la mission et les dépenses ; chaque mandat garde l’imputation de son engagement d’origine.
- Une révocation coupe la vue, les lectures suivantes, les outils et la reconstruction non confirmée.
- Les extraits confirmés sont le seul contenu lisible par la session, les outils métier, MCP et les sous-agents.
- Une mission continue après fermeture du navigateur et après redémarrage du worker Temporal.
- L’effacement d’un contributeur atteint les missions d’autres propriétaires et retire les métadonnées opérationnelles, tout en conservant les justificatifs numériques indispensables.
- Un livrable conservé reste privé et ne retrouve jamais un partage implicite.
- Les anciennes configurations ne changent pas quand un profil ou composant plus récent est publié.
- Les incidents incertains restent bloqués et inspectables jusqu’à un rapprochement justifié.

## Reste après la clôture locale

Le développement restant est listé dans [le backlog](../backlog.md), point par point, avec sa définition de terminé. Les lots A (sécurité et cohérence), B (parcours utilisateur) et C (administration) y sont fermés ; il reste D25 — la campagne finale — et D26, ce document.

Les étapes suivantes ne dépendent plus du code mais des services et décisions réels :

1. Provisionner le VPS Hostinger KVM 1 britannique et fournir l’accès de déploiement.
2. Fixer le plafond accepté pour les premières missions payantes de recette.
3. Vérifier le compte OpenAI, les modèles, fichiers, environnements, skills/plugins, vaults, sous-agents MCP, webhooks, usages et tarifs réellement disponibles.
4. Exécuter les opérations Microsoft/Composio avec des comptes de test réels et rapprocher une écriture externe à réponse perdue.
5. Définir les quatre durées commerciales et les seuils d’acceptation, puis mesurer concurrence, latence des files, taux de reprise et coût par catégorie.
6. Dimensionner et qualifier séparément le VPS de production.

Une incompatibilité découverte pendant la recette sera traitée comme un défaut d’intégration ou comme une capacité désactivée avec motif visible. Elle ne sera pas présentée comme une preuve déjà acquise.
