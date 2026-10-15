# Lot 3 — Shell et assets globaux

## Mesure avant/après

Mesures effectuées avec le build Vite de production, sur le même poste et le
même état applicatif avant puis après le lot.

| Ressource critique | Avant | Après |
|---|---:|---:|
| CSS universel | 283,6 Ko / 39,0 Ko gzip | 219,0 Ko / 31,0 Ko gzip |
| Icônes universelles | 231,9 Ko CSS + 882,3 Ko WOFF2 | 229,8 Ko CSS / 22,4 Ko gzip, sans police |
| HTML statique de `base.twig` | 47,5 Ko | 5,3 Ko |
| Imports locaux statiques du bootstrap Admin | 19 | 0 |

Les styles spécialisés sont désormais séparés : Editor 7,8 Ko gzip, Preview
1,5 Ko, code/Markdown 1,0 Ko et Dropzone 0,7 Ko. Chaque catalogue de langue
pèse environ 9 à 10 Ko gzip et bénéficie d'un nom Vite hashé ainsi que du cache
navigateur.

## Contrôles automatisés

- `ShellResourceTest` verrouille les DTO minimaux du shell et du sélecteur de
  workspace.
- `FrenchLocaleCoverageTest` vérifie que chaque traduction JavaScript statique
  se trouve dans le catalogue généré.
- `shell-assets.test.js` vérifie la reproductibilité des catalogues et des
  icônes, la déduplication du chargement d'une langue, les îlots Alpine et
  l'absence des CSS lourds dans le socle.
- `app:cache:warm --clear` compile 515 routes, 81 mappings Doctrine et 268
  templates Twig avec le nouveau layout.

L'ancien accès `window.state.user` et `window.state.workspace` reste disponible
pendant la fenêtre de compatibilité, mais pointe désormais vers la fusion des
DTO `{ shell, page }`.
