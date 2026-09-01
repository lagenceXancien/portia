# Workflow Git

Ce depot est la source de verite du projet local.

## Regles simples

- `main` est la branche de reference.
- `main` doit etre mise a jour via Pull Request.
- Toute modification se fait dans une branche courte: `feat/...`, `fix/...`, `chore/...`, `refactor/...`.
- On commit souvent, avec des messages clairs et petits lots de changements.
- On pousse d'abord sur le remote Git, puis on decide d'un passage en production uniquement si cela est demande explicitement.
- On ne commit jamais de secrets, d'uploads, de logs, ni de miroirs de production.
- Un hook local `pre-push` doit bloquer les pushs directs vers `main`.

## Nommage recommande

- `feat/<sujet-court>`
- `fix/<sujet-court>`
- `chore/<sujet-court>`
- `refactor/<sujet-court>`

## Messages de commit recommandes

- `feat: add workspace invitation resend flow`
- `fix: prevent duplicate subscription checkout`
- `chore: tighten git ignore rules`

## Verifications avant push

- Si du PHP a change: `composer analyse`
- Si le front a change: `npm run build`
- Si une verification est bloquee, on le note clairement dans le commit ou la PR

## Regle production

La production ne doit jamais etre la source de verite.

Le flux cible est:

1. modifier en local
2. verifier
3. commit
4. push sur Git
5. ouvrir une Pull Request vers `main`
6. merger la Pull Request
7. deployer en production uniquement sur demande explicite

## Notes pour ce projet

- `.env` reste local, `.env.example` sert de modele
- `PROD_CONNECTIONS.md` reste hors Git
- `public_html/` est traite comme miroir de deploiement et non comme source
- `tmp/` reste reserve aux scripts et artefacts temporaires; si un script devient utile durablement, on le deplace vers `bin/` ou un dossier versionne approprie
- Sur un nouveau clone, executer `git config core.hooksPath .githooks`
