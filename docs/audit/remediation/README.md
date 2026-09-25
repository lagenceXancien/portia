# Dossier de preuve — remédiation audit Avatawork 4.1.1

Ce dossier rassemble les preuves d'exécution demandées par le plan de
remédiation (une entrée par story, référencée par son identifiant `US-xxx`).
Il ne contient jamais de secret, de donnée client ni de dump de production :
les journaux archivés ici sont relus avant dépôt et expurgés si nécessaire.

| Story | Preuve | Contenu |
| --- | --- | --- |
| US-002 | [US-002-history-purge.md](US-002-history-purge.md) | Purge de l'historique Git : périmètre, empreintes des copies hors dépôt, résultat Gitleaks à zéro fuite, correspondance des commits. |
| US-005 | [US-005-docker-startup.txt](US-005-docker-startup.txt) | Log complet du premier démarrage `docker compose up -d --build` sur volumes vides : migrations MySQL, création de l'administrateur, services démarrés. |

## Comment reproduire une preuve

La procédure de recette est décrite dans le [README](../../../README.md#recette-docker-environnement-de-reference)
du dépôt. Après un démarrage sur volumes vides (`docker compose down -v` puis
`docker compose up -d --build`), le log s'obtient avec :

```bash
docker compose logs --no-color app > docs/audit/remediation/US-<numéro>-docker-startup.txt
```

Vérifier avant de commiter que le fichier ne contient aucune valeur de `.env`.
