# Audit de performance et de fluidité — Avatawork

Date : 19 juillet 2026
Branche : `codex/performance-ux-audit`

## Conclusion exécutive

La sensation de lourdeur ne vient pas principalement du langage PHP, ni de l'identité visuelle. Elle vient de l'addition de quatre facteurs, par ordre d'impact observé :

1. **Le chemin serveur n'utilise pas ses caches dans l'environnement audité.** `.env` contient `ENVIRONMENT=dev` et `CACHE=false`. Le routeur rescane alors les attributs de plus de 2 000 fichiers PHP à chaque requête.
2. **Certaines pages font trop d'appels API.** Le détail d'un dossier de travail lance 6 à 7 requêtes immédiatement, puis deux boucles N+1 qui peuvent chacune approcher 100 appels supplémentaires.
3. **Le socle chargé sur toutes les pages est trop large.** Une police d'icônes de 882 Ko, 42 Ko de traductions injectées dans chaque HTML, des styles d'éditeur globaux et plusieurs composants web sont chargés même lorsqu'ils ne sont pas utiles.
4. **Les gros outils interactifs sont insuffisamment découpés.** Visual Studio, Editor.js, Markdown/highlight.js et l'administration contiennent des blocs importants de code ou initialisent des travaux de fond trop tôt.

Le design n'est pas fondamentalement lent, mais des transitions très longues ou appliquées à toutes les propriétés renforcent la perception de lourdeur. Une transition ne doit jamais masquer un temps serveur ou un chargement réel ; elle doit seulement rendre un changement déjà rapide plus lisible.

## Périmètre et méthode

L'audit combine :

- lecture de l'architecture PHP/Twig/Alpine/React/Vite ;
- compilation de production Vite et analyse des chunks ;
- inspection de la page de connexion dans un navigateur réel ;
- profilage local du démarrage PHP, du routeur et du pipeline HTTP ;
- revue ciblée des écrans Work Folder, Visual Studio, Chat et Editor ;
- comparaison avec les recommandations officielles Web Vitals, React, Vite et MDN.

Les chiffres serveur sont des mesures locales Windows et ne remplacent pas une mesure de production. Ils identifient néanmoins un goulot très net. Il faut vérifier que la configuration déployée ne reprend pas les valeurs de `.env` observées.

## Résultats mesurés

| Élément | Mesure observée | Lecture |
| --- | ---: | --- |
| Réponse dynamique, cache désactivé | 4,6 à 5,9 s de TTFB local | Inacceptable pour une navigation courante |
| Routeur, cache désactivé | ~4 617 ms | Goulot serveur dominant |
| Routeur, cache chaud | ~21 ms | Gain structurel majeur immédiatement disponible |
| Requête totale, cache chaud | ~340 ms | Le langage et le framework ne sont pas le frein principal |
| Démarrage de l'application PHP | ~230 à 260 ms | Deuxième chantier serveur à profiler par module |
| HTML de connexion | ~60 Ko | 42 Ko proviennent du catalogue de traductions global |
| Police Tabler Icons WOFF2 | ~882 Ko | Beaucoup trop lourde pour un besoin universel |
| CSS global principal | ~284 Ko brut / 39 Ko gzip | Inclut notamment les styles de l'éditeur partout |
| CSS d'icônes | ~232 Ko brut / 39 Ko gzip | Catalogue complet expédié globalement |
| Visual Studio React | ~346 Ko + ~328 Ko partagés, brut | Surface riche légitime, mais monolithe à découper |
| Fichier source Visual Studio | ~741 Ko / 16 470 lignes | Coût de maintenance et découpage insuffisant |
| highlight.js toutes langues | ~969 Ko brut / 312 Ko gzip | Import bien trop large |
| ApexCharts | ~578 Ko brut / 157 Ko gzip | Déjà paresseux, mais à déclencher au plus près du besoin |
| Work Folder, initialisation | 6 à 7 appels directs | Trop de sources indépendantes pour le premier rendu |
| Work Folder, tâches/liens | jusqu'à 1 + 100 appels | N+1 côté navigateur |
| Work Folder, enfants/comptages | jusqu'à 1 + 100 appels | Second N+1 côté navigateur |

Le build de production aboutit, mais Vite signale plusieurs chunks supérieurs à 500 Ko. La page de connexion ne produit pas d'erreur JavaScript visible ; le problème est donc davantage architectural que lié à une exception ou une boucle bloquante unique.

## Diagnostic par couche

### 1. Serveur et configuration — priorité P0

Le fichier `.env` audité désactive le cache. Dans cette configuration, la distribution des routes par attributs domine presque tout le temps de réponse. Après un premier échauffement du cache, la même étape passe d'environ 4,6 secondes à 21 millisecondes.

Actions :

- garantir en production `ENVIRONMENT=prod`, cache applicatif activé et répertoires de cache inscriptibles ;
- échauffer les caches de routes, Twig et métadonnées Doctrine pendant le déploiement, avant de basculer le trafic ;
- activer et dimensionner PHP OPcache, désactiver la validation de timestamps si le déploiement est atomique ;
- utiliser l'autoloader Composer optimisé de production ;
- ajouter un test de déploiement qui échoue si le TTFB d'une route témoin dépasse le budget ;
- profiler les modules les plus coûteux au démarrage (`User`, Doctrine, `Ai`, plugins) et différer les services non requis par la requête courante.

`ResponsePersistenceFinalizer` appelle aussi `EntityManager::flush()` après toute réponse réussie, y compris les GET. Ce point doit être mesuré : si certaines lectures créent volontairement des écritures, il faut les rendre explicites ; sinon, éviter un flush sans unité de travail sur les chemins purement lecteurs.

### 2. Contrat API de Work Folder — priorité P0

À l'initialisation, le composant appelle séparément items, liens, enfants, voisins, personnes, tâches et projets Visual Studio. Ensuite :

- chaque tâche déclenche sa propre requête de liens ;
- chaque enfant déclenche sa propre requête pour compter ses tâches ;
- 100 projets Visual Studio sont téléchargés puis filtrés côté client.

Actions :

- créer un endpoint de synthèse, par exemple `GET /work-folders/{id}/overview`, qui renvoie en une fois les données du premier écran, les compteurs et seulement les premiers éléments ;
- joindre ou regrouper les liens de tâches dans la réponse des tâches ;
- calculer les compteurs d'enfants en une requête SQL groupée ;
- ajouter un filtre serveur `work_folder_id` aux projets Visual Studio ;
- paginer réellement au lieu de demander systématiquement `limit: 100` ;
- charger les onglets secondaires au premier affichage de l'onglet, avec cache local et déduplication des requêtes ;
- annuler les requêtes devenues obsolètes via `AbortController` lorsqu'un utilisateur change rapidement de dossier.

Objectif : **1 à 3 appels pour le contenu visible initial**, puis chargement progressif des zones secondaires.

### 3. Démarrage du navigateur et Alpine — priorité P1

Le démarrage actuel attend successivement `avataworkBaseReady`, le chargement de tous les composants Alpine présents, puis seulement `Alpine.start()`. Les interactions simples et le retrait de `x-cloak` dépendent donc du composant le plus lent de la page.

Actions :

- démarrer Alpine avec un noyau minimal immédiatement ;
- enregistrer les gros composants de page par îlot et leur donner leur propre squelette ;
- ne pas bloquer tout le document sur un sélecteur enrichi, un graphique, un lecteur audio ou un composant rarement visible ;
- remplacer les deux `MutationObserver` globaux par des observateurs limités aux conteneurs concernés, ou par une initialisation explicite après rendu ;
- conserver une réponse visuelle instantanée au clic : état pressé, sélection optimiste et squelette local, sans masquer l'ensemble de la page.

### 4. Charge globale HTML, CSS, icônes et polices — priorité P1

Le layout de base injecte environ 42 Ko de messages de traduction dans chaque document. Le CSS global inclut les styles Editor.js et Tippy, et la police d'icônes complète pèse 882 Ko en WOFF2. Le layout demande également plusieurs graisses d'Inter et de Noto Serif.

Actions :

- exposer uniquement les traductions nécessaires au shell et au composant de la route ; charger les catalogues secondaires à la demande ;
- remplacer la police d'icônes complète par des SVG importés à l'unité ou générer un sous-ensemble strict ;
- sortir `editor.css`, les styles Visual Studio, Tippy et les styles spécialisés du bundle universel ;
- réduire le nombre de familles/graisses de polices et précharger uniquement la fonte réellement critique ;
- servir les ressources Vite hashées avec `Cache-Control: public, max-age=31536000, immutable`, Brotli/gzip et HTTP/2 ou HTTP/3 ; garder le HTML revalidable ;
- aligner la configuration Nginx d'exemple sur Apache afin que les performances ne dépendent pas du serveur choisi.

La recommandation officielle est de sous-ensembler les fontes, de privilégier WOFF2 et, lorsque possible, de remplacer les polices d'icônes par des SVG ([web.dev — bonnes pratiques de polices](https://web.dev/articles/font-best-practices)).

### 5. Découpage des outils lourds — priorité P1/P2

L'application fait déjà une bonne chose : beaucoup de composants applicatifs sont importés dynamiquement selon la page. Il faut pousser ce principe plus loin.

Actions :

- Visual Studio : séparer le canvas essentiel des modales, médias, enregistreurs, assistants, inspecteurs et éditeurs de nœuds ; utiliser `React.lazy` et des limites `Suspense` locales ;
- Editor.js : charger chaque outil seulement lorsqu'il peut être inséré, et suspendre collaboration/presence lorsque l'onglet est caché ;
- Markdown/code : remplacer `highlight.js` complet par `highlight.js/lib/core` et enregistrer uniquement les langages pris en charge ;
- administration : remplacer l'import eager de tous les écrans par un mapping dynamique par route ;
- Chat : créer l'`AudioContext` au premier geste audio de l'utilisateur, pas à l'initialisation ;
- éviter les doubles cascades « charger le code, puis charger les données » en préchargeant les deux en parallèle au survol, au focus ou lorsque le lien devient visible.

React documente `lazy` pour différer le code d'un composant jusqu'à son premier rendu ([React — `lazy`](https://react.dev/reference/react/lazy)). Vite prend en charge les imports dynamiques et le découpage en chunks ([Vite — build de production](https://vite.dev/guide/build)). Le code splitting réduit le travail de parsing/exécution au démarrage et contribue à un meilleur INP ([web.dev — code splitting](https://web.dev/articles/reduce-javascript-payloads-with-code-splitting)).

### 6. Navigation et sensation de fluidité — priorité P2

L'application est rendue côté serveur et chaque navigation principale recharge le document. Ce n'est pas mauvais en soi : la structure SSR est favorable au premier affichage et évite de transformer tout le produit en SPA. En revanche, le shell est reconstruit à chaque clic et il n'y a ni préchargement ciblé ni transition de document.

Actions :

- précharger au survol/focus les 3 à 5 destinations les plus probables, uniquement lorsque le réseau le permet ;
- évaluer les View Transitions inter-documents comme amélioration progressive, avec respect de `prefers-reduced-motion` ;
- préserver le shell seulement si les mesures montrent que les rechargements restent coûteux après correction du serveur ; ne pas réécrire l'application en SPA avant d'avoir traité P0/P1 ;
- exploiter correctement le back/forward cache et ne pas installer de gestionnaires qui le désactivent.

L'API View Transitions prend en charge les navigations MPA de même origine, mais sa compatibilité doit rester une amélioration progressive ([MDN — View Transition API](https://developer.mozilla.org/en-US/docs/Web/API/View_Transition_API)).

### 7. Mouvement et design — priorité P2

Le dépôt contient plus de 400 occurrences de `transition-all`, ainsi que des animations de 500 à 1 000 ms et certains délais de 250 ms. `transition-all` peut animer involontairement largeur, hauteur ou marges, déclencher du layout et donner l'impression qu'une action attend.

Actions :

- limiter les transitions à `transform` et `opacity` lorsque possible ;
- réserver 120–180 ms aux micro-interactions et environ 180–250 ms aux panneaux ;
- supprimer les délais décoratifs après un clic ;
- éviter les transitions de `height`, `margin` et `max-width` sur les grands conteneurs ;
- préférer des squelettes stables à des spinners globaux ;
- prendre en charge `prefers-reduced-motion`.

Le style visuel peut rester identique. Il faut ajuster le comportement temporel, pas refaire la marque.

### 8. Mesure continue — priorité P0

Le dépôt ne contient pas de collecte terrain des Web Vitals ni de budget de performance CI clairement identifié. Sans mesure par route et par appareil, les régressions reviendront.

À instrumenter :

- LCP, INP et CLS au 75e percentile, séparés mobile/desktop ;
- TTFB, temps de routeur, Twig, Doctrine, nombre de requêtes SQL et appels API ;
- durée des interactions clés : ouvrir un dossier, changer d'onglet, ouvrir l'éditeur, envoyer un message ;
- taille JS/CSS/font initiale par route et nombre de requêtes ;
- Long Tasks navigateur et erreurs de chargement de chunks.

Les seuils « bons » recommandés sont LCP ≤ 2,5 s, INP ≤ 200 ms et CLS ≤ 0,1 au 75e percentile ([web.dev — Core Web Vitals](https://web.dev/articles/vitals)).

Budgets internes proposés :

| Indicateur | Budget cible |
| --- | ---: |
| TTFB p75, pages authentifiées | < 400 ms, alerte à 800 ms |
| INP p75 | ≤ 200 ms |
| LCP p75 | ≤ 2,5 s |
| CLS p75 | ≤ 0,1 |
| Appels API avant premier écran utile | ≤ 3 |
| Long task sur interaction | aucune > 50 ms, ou travail découpé |
| Police/icônes critiques initiales | < 150 Ko |

## Plan d'exécution priorisé

### Lot 0 — 1 à 2 jours : enlever le frein principal

1. Valider la configuration réelle de production.
2. Activer et préchauffer les caches ; activer OPcache et l'autoloader optimisé.
3. Poser la télémétrie TTFB/Web Vitals et les budgets de déploiement.
4. Mesurer trois parcours réels avant/après pour établir la baseline.

### Lot 1 — 3 à 5 jours : gains visibles rapides

1. Corriger le N+1 Work Folder et ajouter l'endpoint de synthèse.
2. Filtrer projets et compteurs côté serveur, paginer les listes.
3. Ne plus bloquer `Alpine.start()` sur tous les composants de la page.
4. Retirer le catalogue de traductions complet du layout.
5. Sous-ensembler/remplacer la police d'icônes et séparer le CSS spécialisé.

### Lot 2 — 1 à 2 semaines : rendre les écrans riches vraiment progressifs

1. Découper Visual Studio par fonctionnalité.
2. Réduire highlight.js aux langages utiles.
3. Rendre collaboration/presence adaptatives dans l'éditeur.
4. Découper l'administration par route et repousser audio/graphiques au premier besoin.

### Lot 3 — 1 semaine : fluidité perçue et garde-fous

1. Revoir les transitions, supprimer les délais et les animations de layout.
2. Ajouter préchargement prédictif mesuré et View Transitions progressives.
3. Ajouter un scénario E2E de performance sur les parcours critiques.
4. Bloquer en CI toute hausse significative de taille, de requêtes ou de temps d'interaction.

## Ordre recommandé pour ne pas se tromper de chantier

Ne pas commencer par une réécriture en React/SPA, un changement de langage ou une refonte graphique. Ces opérations coûteraient beaucoup sans traiter le routeur non caché, les N+1 réseau et le poids universel. La meilleure séquence est : **serveur et mesure → contrats API → démarrage et bundles → mouvement/navigation**.

Après les lots 0 et 1, refaire un profil terrain. Si la navigation reste lourde malgré un TTFB bas et des payloads maîtrisés, seulement alors étudier un shell persistant ou une navigation partielle.
