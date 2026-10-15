# Documentation Avatawork

Mini-site documentaire en français pour Avatawork 4.1.1. Le contenu adapte la
documentation de référence aux fonctions réellement présentes dans Avatawork et
reprend l'ADN graphique de la Doctrine IA Agence X.

## Ouvrir sans serveur

Double-cliquer sur `Documentation-Avatawork.html`. Ce fichier autonome contient
les styles, l'application et les 49 guides : il fonctionne directement depuis
le disque, sans installation, connexion internet, Node.js, PHP ou serveur web.

Après une modification du contenu ou de l'interface, régénérer le fichier :

```bash
npm run build:offline
```

## Commandes

```bash
npm ci
npm run dev
npm run build
npm run build:offline
npm run test:offline
npm test
```

Le contenu éditorial est centralisé dans `app/content.ts` et
`app/content-extended.ts`. L'interface, la recherche et la navigation se trouvent
dans `app/page.tsx`. `Documentation-Avatawork.html` est un artefact volontairement
versionné afin que toute personne clonant Avatawork puisse consulter la
documentation immédiatement.
