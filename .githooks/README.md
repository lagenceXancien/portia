# Hooks Git du repo

Ce dossier contient les hooks Git versionnes pour Avatawork.

## Activation

Executer cette commande dans chaque clone local:

`git config core.hooksPath .githooks`

## Hook actuel

- `pre-push`: bloque les pushs directs vers `main`, sauf override explicite avec `ALLOW_MAIN_PUSH=1`
