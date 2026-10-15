# Lot 4 — Fonctionnalités lourdes

## Mesure avant/après

| Chemin critique | Avant | Après |
|---|---:|---:|
| Visual Studio vierge | 4 appels de listes/création | 0 appel avant une ouverture de panneau ou une modification |
| Chat au démarrage | historique + assistants + `AudioContext` | aucun de ces trois coûts |
| Editor au démarrage | conversation, review, présence, collaboration | présence et collaboration uniquement |
| Graphique hors écran | ApexCharts chargé et instancié | wrapper 1,79 Ko gzip ; ApexCharts différé jusqu'au viewport |
| Preview média Visual Studio | inclus dans le chunk route | chunk React.lazy de 0,57 Ko gzip |

Le groupe JavaScript initial Visual Studio est d'environ 207 Ko gzip (canvas,
React Flow et paramètres de modèles), sous le budget de 250 Ko. Son CSS de
route pèse 16,15 Ko gzip. Le canvas utilise `onlyRenderVisibleElements` et les
longues collections utilisent `content-visibility` avec une taille intrinsèque
stable.

## Comportements différés

- La liste des projets, des dossiers et des templates n'est chargée qu'à
  l'ouverture du panneau associé.
- Un canvas vierge reste local. Le projet serveur est créé et dédupliqué lors
  de la première modification réelle ou de la première sauvegarde.
- L'Editor limite ses événements au holder actif, suspend présence et polling
  en arrière-plan, puis utilise 10 s après changement, 30 s sans changement et
  60 s après erreur.
- La conversation IA, la review, l'historique Chat et les assistants sont
  chargés à leur première ouverture. Les appels concurrents sont dédupliqués et
  la liste d'assistants est conservée cinq minutes pour la session courante.
- Highlight.js utilise `lib/core` avec les treize langages autorisés. Les autres
  grammaires connues sont des imports dynamiques explicites.

`heavy-features.test.js` verrouille ces contrats, notamment l'absence
d'`AudioContext` au bootstrap, la liste initiale Highlight.js, le chargement
visible d'ApexCharts et l'absence de création Visual Studio pendant
l'hydratation.
