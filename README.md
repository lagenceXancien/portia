# Avatawork

Avatawork est la base de code locale de reference du projet.

## Regles du projet

- Ce repo est la source de verite. La production ne doit jamais devenir la reference.
- Toute modification doit vivre dans Git avant toute intervention en production.
- Un deploiement en production ne se fait que sur demande explicite.
- `public_html/` est considere comme un miroir de deploiement, pas comme une source a modifier.

## Stack technique

- PHP 8.2
- Composer
- Node.js / npm
- Vite

## Prise en main locale

1. Installer les dependances PHP avec `composer install`.
2. Installer les dependances front avec `npm install`.
3. Copier `.env.example` vers `.env` et renseigner les secrets localement.
4. Pointer le serveur web local vers `public/` si tu lances l'application en local.

## Commandes utiles

- `composer analyse`
- `composer unit-test`
- `npm run dev`
- `npm run build`

## Workflow Git

- La branche par defaut est `main`.
- `main` doit rester stable et passer par Pull Request.
- Ce clone utilise un hook local versionne pour bloquer les pushs directs vers `main`.
- Les travaux se font dans des branches courtes: `feat/...`, `fix/...`, `chore/...`, `refactor/...`.
- Les conventions de contribution sont documentees dans [CONTRIBUTING.md](CONTRIBUTING.md).
- Le detail du workflow Git est documente dans [docs/GIT_WORKFLOW.md](docs/GIT_WORKFLOW.md).

## Documentation

- Documentation editeur: https://docs.avatawork.com
- Point d'entree de la documentation technique: [docs/README.md](docs/README.md)
- Architecture applicative: [docs/developer/ARCHITECTURE.md](docs/developer/ARCHITECTURE.md)
- Installation et exploitation: [docs/developer/INSTALLATION.md](docs/developer/INSTALLATION.md)
- Workflow Git: [docs/GIT_WORKFLOW.md](docs/GIT_WORKFLOW.md)

## Production

- Toute action de production doit partir d'un code deja versionne et pousse sur Git.
- Les secrets de production ne doivent jamais etre commits.
- Les interventions de production se font uniquement quand elles sont demandees explicitement.

## Hooks Git

Le repo versionne un hook `pre-push` dans `.githooks/` pour empecher les pushs directs vers `main`.

Sur un nouveau clone:

1. executer `git config core.hooksPath .githooks`
2. verifier que les pushs se font depuis une branche de travail
