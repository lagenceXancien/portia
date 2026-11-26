# Ticket format (01-backlog.md)

Written in French, for a developer who discovers the platform. Every code claim must survive the verification step.

```markdown
#### Portia · <zone>

# Backlog des retours de recette du JJ/MM

<Chapeau : ce que contient le document et pour qui.>

Analyse du code de `main` au JJ/MM (commit <sha>) · N tickets en L lots · Retours : points … de la recette

## Avant de commencer

<Où se trouvent les choses (tableau « Ce que vous cherchez | Où c'est »), règles de la maison.>

## Vue d'ensemble

| Ticket | Sujet | Retour | Priorité | Estimation | Dépend de |
|---|---|---|---|---|---|

<Ce qui peut partir en parallèle.>

#### Lot A · Priorité haute

## <Thème du lot>

*A1 · Haute · Retour 5 · 2 jours · Après …*

### <Titre du ticket>

#### Constat
<Ce qui ne va pas, avec les mots de la recette.>

#### Cause trouvée
<La cause dans le code, avec fichiers et fonctions. Seulement ce qui est vérifié.>

#### Fichiers
- `chemin` : ce qu'il y a, vers la ligne N

#### Ce qu'il faut faire
1. <Étapes numérotées.>

#### C'est fini quand
- <Critères testables dans l'app, tests unitaires, scénario e2e si demandé.>

#### À trancher
<Questions qui restent pour le propriétaire, ou « Rien ».>
```

## Verification (02-verification.md)

One table per ticket: `| Affirmation | Verdict | Ce que dit le code |` with ✅ vrai / ⚠️ partiel / ❌ faux and file:line evidence. Then a short list of what changes in the plan because of it.

## Where to test (06-tests.md)

One table: `| Ticket | À tester (demandé par le ticket) | Aussi présent (non exigé) | Pas concerné |`, then for each ticket the ticket words that require each app. A problem found in an app the ticket does not require is a new ticket, not a failure of this one.
