# Lot 6 — Garde-fous et validation finale

## Budgets bloquants

`npm run qa:performance` lit le manifeste Vite, suit les imports synchrones,
déduplique les chunks partagés et mesure chaque fichier avec gzip niveau 9. La
commande échoue dès qu'un budget est dépassé ou qu'un import complet de
Highlight.js / du CSS Editor revient dans le socle.

| Groupe | Mesure de référence | Budget |
|---|---:|---:|
| JavaScript universel initial | 88,35 Kio gzip | 120 Kio |
| CSS universel | 31,25 Kio gzip | 55 Kio |
| Polices et icônes initiales | 121,39 Kio gzip | 150 Kio |
| Groupe initial Visual Studio | 203,17 Kio gzip | 250 Kio |
| Plus grand chunk individuel | 151,63 Kio gzip | 200 Kio |

Le budget polices/icônes comprend une réserve conservatrice de 100 Kio gzip
pour Inter servi par Google Fonts, en plus du CSS d'icônes réellement produit.
Noto Serif reste propre aux routes Editor et Coach. Toute exception future à la
limite d'un chunk doit être ajoutée à `chunkExceptions` avec un motif, une
limite explicite et une justification revue dans le même changement.

La configuration versionnée est `config/performance-budgets.json`. Le rapport
machine est écrit dans `var/reports/performance-budget.json` et la CI archive
également la sortie texte avec les autres preuves frontend.

## Parcours navigateur ciblés

`npm run test:e2e:performance` couvre :

- le shell SSR et le squelette stable Work Folder pendant l'appel `overview` ;
- un maximum de deux appels métier avant le premier écran utile ;
- l'annulation d'une ancienne réponse lors d'un changement rapide ;
- reduced motion ;
- le retour arrière avec restauration effective depuis le bfcache ;
- l'absence des chunks Editor, Visual Studio, Chat et ApexCharts au dashboard ;
- le préchargement d'intention des seuls liens marqués.

Les variables `AVATAWORK_E2E_BASE_URL`, `AVATAWORK_E2E_JWT`,
`AVATAWORK_E2E_WORK_FOLDER_ID`, `AVATAWORK_E2E_SECOND_WORK_FOLDER_ID` et
`AVATAWORK_E2E_EDITOR_DOCUMENT_ID` activent les scénarios authentifiés. Sans
environnement applicatif, les scénarios concernés sont explicitement ignorés ;
la CI compile et inventorie toujours la suite avec `--list`.

## Séquence de validation d'un lot

```text
composer unit-test
npm run test:unit
npm run build
npm run qa:performance
npm run test:e2e:performance
```

Les mesures terrain restent dans les logs structurés du lot 1. Les seuils p75
opérationnels sont TTFB authentifié < 400 ms, LCP ≤ 2,5 s, INP ≤ 200 ms et
CLS ≤ 0,1. Un dépassement terrain déclenche une comparaison par route
normalisée et version de build avant tout assouplissement d'un budget CI.
