# Contribuer a Avatawork

## Principes

- Ce repo est la source de verite du projet.
- La production n'est jamais la source de verite.
- Aucun secret, dump, upload reel ou fichier local sensible ne doit etre commit.
- Une modification doit etre commit et poussee sur Git avant toute mise en production.

## Branches

- `main` est reservee a l'etat stable du projet.
- Les pushs directs vers `main` doivent etre evites et bloques localement par le hook `pre-push`.
- Les modifications se font dans des branches courtes:
  - `feat/<sujet-court>`
  - `fix/<sujet-court>`
  - `chore/<sujet-court>`
  - `refactor/<sujet-court>`

## Cycle de travail recommande

1. Partir de `main` a jour.
2. Creer une branche de travail.
3. Faire une modification ciblee et lisible.
4. Lancer les verifications pertinentes.
5. Committer avec un message clair.
6. Pousser la branche.
7. Ouvrir une Pull Request vers `main`.
8. Merger la PR seulement quand le scope est clair et valide.

Sur un nouveau clone, configurer aussi les hooks versionnes:

- `git config core.hooksPath .githooks`

## Messages de commit

Utiliser des messages courts et explicites:

- `feat: add workflow automation admin screen`
- `fix: prevent duplicate checkout submission`
- `chore: tighten repository contribution rules`

## Verifications

Lancer les commandes adaptees au scope du changement:

- PHP: `composer analyse`
- Tests unitaires: `composer unit-test`
- Front build: `npm run build`

Si une verification ne peut pas etre lancee, il faut le dire clairement dans la PR.

## Pull Requests

- Pas de push direct sur `main`.
- Une PR doit rester focalisee sur un seul objectif.
- La description doit expliquer:
  - ce qui change
  - pourquoi cela change
  - comment cela a ete verifie
  - les risques eventuels

## Secrets et production

- `.env` reste local.
- `PROD_CONNECTIONS.md` reste hors Git.
- `public_html/` reste hors flux de developpement normal.
- Toute demande de production doit etre explicite et traitee comme une etape separee.
- Si la protection distante de branche n'est pas disponible sur le plan GitHub actif, le hook local reste le garde-fou minimal obligatoire.
