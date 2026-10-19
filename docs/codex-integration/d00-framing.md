# D00 — Cadrage des vérifications avant engagement de l'intégration

Date : 8 septembre 2026. Statut : cadrage préparé ; qualification connectée non exécutée.

## Objectif et périmètre

Mise à jour issue des échanges : une entreprise correspond à un workspace ; hébergement actuel mutualisé Hostinger, VPS envisageable ensuite ; compte API existant déclaré par le propriétaire, accès non testé ; budget des essais à fixer ultérieurement, aucun appel payant à lancer à ce stade.

Vérification fournisseur : [résultat et message de clarification prêt à transmettre](evidence/production-support-review.md). D00-A demeure ouvert.

[CONTRAINTE] Avatawork fournit l'interface et finance les appels par clé API, avec crédits et plafonds par entreprise. La cible reste une implémentation exploitable, sans pilote commercial. D00 produit les preuves nécessaires pour confirmer cette architecture avant d'engager les composants dépendants du moteur.

Ce lot ne certifie pas la production : les tests complets de sécurité, reprise, facturation et exploitation restent obligatoires dans D02 à D10. Voir le [plan](development-plan.md).

## Les six vérifications

| ID / responsable proposé | Question à résoudre | Action et preuve attendue | Critère de clôture |
|---|---|---|---|
| D00-A — Architecture / relation fournisseur | App Server stdio avec clé API est-il pris en charge pour un SaaS commercial ? | Obtenir une clarification officielle applicable au transport, à la version et au modèle d'exploitation ; conserver référence, date et portée. Examiner aussi les conditions contractuelles applicables. | Support et conditions établis. Une simple réussite technique ne clôture pas ce point. Sinon décision suspendue sur cette dépendance. |
| D00-B — Runtime | Quelle version et quelle surface utiliser ? | Partir de la version locale observée 0.153.4 comme candidate, générer les contrats sur l'OS cible, épingler binaire et schémas ; tester initialisation, création, événements, interruption et reprise. | Rapport reproductible version/OS/configuration, méthodes retenues et limites connues. Aucun champ expérimental requis implicitement. La reprise après panne complète reste à qualifier en D03/D09. |
| D00-C — Intégrations / administrateur API | Quelles capacités fonctionnent avec l'identité API Avatawork ? | Avec un projet de qualification, relever les modèles disponibles puis vérifier chaque modèle retenu. Examiner les apps disponibles/installées et leurs outils autorisés, puis tester les capacités indispensables sur données fictives. Qualifier séparément les outils MCP Avatawork et les skills contrôlés. | Matrice par capacité : disponible, testée, indisponible ou non vérifiée ; preuve d'un appel réel pour chaque capacité indispensable. Installation visible seule insuffisante. |
| D00-D — Backend / finance | Peut-on attribuer et maîtriser les dépenses ? | Mesurer tâche simple, reprise, annulation et usage d'outil ; capturer les compteurs sans données sensibles, appliquer une grille tarifaire datée, rapprocher avec la facturation disponible. Définir débit client et exposition fournisseur séparément. | Règles de calcul et écarts documentés ; budget de qualification fixé avant appels ; inconnues restantes transformées en critères bloquants D04. Aucun plafond fournisseur dur promis sans preuve. |
| D00-E — Plateforme | Où exécuter les tâches isolées et durables ? | Inventorier hébergement, OS, conteneurs/processus persistants, limites, stockage privé, secrets, Temporal et accès réseau. Tester la sandbox sur la cible avec deux entreprises fictives, y compris accès croisé et lecture des secrets par une commande. | Topologie choisie et ressources identifiées ; isolation vérifiée ou défaut bloquant explicite. Un service de workers séparé est une option si l'hébergement web ne convient pas. |
| D00-F — Produit / responsable des données | Quel contrat de service qualifier ? | Définir premières tâches métier, connecteurs requis, classification/région/rétention des données, concurrence cible, délais acceptables, restauration et responsabilités. Cartographier les flux vers chaque service. | Exigences écrites, responsables désignés et seuils de recette fixés ; pas de chiffres inventés. Analyse contractuelle finalisée avant release. |

## État des preuves aujourd'hui

- [DONNÉE INTERNE] Version, aide et schémas vérifiés hors ligne ; cela ne valide ni compte API ni serveur de production. Voir [rapport](evidence/verification-report.md).
- [FAIT EXTERNE] La documentation décrit l'intégration dans un produit, mais comporte également une restriction de support production concernant App Server et WebSocket. L'usage de stdio ne suffit pas à démontrer que cette restriction est levée. [Source officielle](https://learn.chatgpt.com/docs/app-server).
- [FAIT EXTERNE] Les mécanismes de découverte et d'utilisation des apps sont documentés ; leur disponibilité effective doit être vérifiée pour l'identité retenue. [Apps et connecteurs](https://learn.chatgpt.com/docs/app-server#apps-connectors).
- [HYPOTHÈSE] Hébergement compatible, coûts correctement attribuables et capacités métier accessibles : non établis à ce stade.

## Questions fournisseur prêtes à transmettre

Brouillon uniquement ; aucun message envoyé.

« Nous intégrons Codex derrière l'interface de notre SaaS Avatawork. Avatawork paie les appels avec son projet API ; les entreprises clientes disposent de crédits et de plafonds internes. Les tâches sont exécutées dans des environnements isolés.

1. Votre restriction de support production d'App Server s'applique-t-elle également à une intégration locale via stdio, sans serveur WebSocket exposé ? Quelle version et quelle configuration sont prises en charge ?
2. Quelles garanties de compatibilité, modalités de migration et voies de support s'appliquent à ce protocole ?
3. Quelles conditions s'appliquent à ce mode d'intégration commerciale et à l'identification de notre client d'entreprise ?
4. Quels connecteurs sont accessibles avec une clé API dans ce contexte, et comment leurs autorisations et connexions sont-elles isolées entre entreprises ?
5. Quels relevés permettent l'attribution des coûts aux tâches, y compris outils, cache et interruptions ? Existe-t-il un mécanisme documenté limitant strictement la dépense d'une exécution ?
6. Quelles règles de conservation, régions et options de traitement des données s'appliquent précisément aux services appelés par cette configuration ? »

Une réponse commerciale générale ne remplace pas une réponse technique précise. Conserver les réponses comme preuves, sans transformer l'absence de réponse en accord.

## Exécution et livrables

1. Recueillir l'inventaire d'hébergement et identifier le projet API de qualification, sans copier de secret dans les documents ou la conversation.
2. Traiter D00-A et l'inventaire D00-E ; fixer les tâches indispensables et le budget maximal des essais avec le propriétaire produit.
3. Préparer un banc de qualification réutilisable : données fictives, traces expurgées, versions épinglées, assertions et nettoyage. Il deviendra une suite de non-régression de l'intégration.
4. Exécuter les essais connectés dans cet environnement une fois les accès et limites établis. Une écriture externe se teste uniquement sur une ressource de test explicitement autorisée.
5. Mettre à jour les [inconnues](assumptions.md), les [preuves](evidence-register.md) et les [conditions de livraison](go-no-go.md). Chaque résultat porte une date, une version, l'environnement, le résultat attendu/observé et ses limites.

Livrables : réponse fournisseur référencée ; manifeste runtime ; matrice des capacités ; relevé coût/usage ; fiche d'hébergement et isolation ; exigences de service ; décision D00 motivée. Les responsabilités ci-dessus restent proposées, sans affectation nominative ni délai engagé.

## Décision de sortie

- **Architecture confirmée** : support clarifié, capacités essentielles accessibles et cible d'hébergement crédible ; les critères de qualification détaillée sont affectés aux lots suivants.
- **Confirmation partielle** : travaux indépendants possibles, mais aucun engagement sur les capacités ou garanties encore non prouvées.
- **Architecture à réexaminer** : restriction fournisseur incompatible, capacité essentielle absente ou isolation irréalisable. Comparer les alternatives sur preuves avant toute substitution ; aucun basculement automatique vers un SDK ou une autre API.

Dans tous les cas, D00 terminé ne signifie pas mise en production autorisée. Le cadrage présent n'a effectué aucun appel payant ni changement applicatif.
