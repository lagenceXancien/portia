# Lot 5 — Mouvement et navigation

## Contrats de fluidité

- Les transitions globales déclarent leurs propriétés. Le socle n'utilise plus
  `transition-all` et les durées applicatives sont plafonnées à 200 ms.
- Les sidebars conservent leur logique de layout mais leur mouvement visible
  repose sur `transform` et `opacity`.
- Work Folder affiche son en-tête SSR immédiatement. Un squelette local à
  dimensions stables réserve la zone métier jusqu'à la réponse `overview`.
- `prefers-reduced-motion` réduit les animations et désactive le fondu des View
  Transitions.
- Les navigations MPA même origine utilisent un fondu progressif de 140 ms
  lorsque le navigateur prend en charge `@view-transition`.

## Préchargement d'intention

Seuls les liens portant `data-prefetch` sont éligibles. Le préchargement démarre
après 100 ms de survol ou au focus clavier, avec une seule ressource active. Il
est désactivé en mode économie de données, en 2G, dans un onglet masqué, pour
les origines externes, téléchargements, méthodes non GET et routes à effet de
bord. Les ressources temporaires sont retirées sur `pagehide`.

Les handlers `beforeunload` de l'Editor et des présentations ont été remplacés
par `pagehide`, afin de préserver l'éligibilité au back/forward cache. Une
restauration bfcache émet `avatawork:bfcache-restored` sans recharger la page.

`motion-navigation.test.js` verrouille la sécurité du préchargement, les budgets
de durée, reduced motion, View Transitions, le squelette Work Folder et
l'absence de handlers `beforeunload`.
