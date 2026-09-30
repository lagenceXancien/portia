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

## Exceptions CVE

La CI execute un scan Trivy bloquant (job `vulnerability-scan`) sur les
dependances Composer et npm, les binaires installes et l'image Docker. Toute
vulnerabilite CRITIQUE ou HAUTE avec correctif disponible fait echouer la CI.
Le meme scan tourne chaque lundi, meme sans commit ; GitHub envoie un e-mail a
l'auteur du workflow en cas d'echec.

Une vulnerabilite qui ne peut pas etre corrigee tout de suite doit etre
acceptee explicitement, jamais ignoree :

1. Le developpeur ajoute une entree dans `.trivyignore.yaml` avec l'identifiant
   (CVE ou GHSA), les chemins concernes, une justification (`statement`),
   l'approbateur (`approver`) et une date d'expiration (`expired_at`) de
   90 jours maximum.
2. L'approbation est donnee par le manager (ou le responsable securite
   designe dans CODEOWNERS) dans la revue de la Pull Request qui ajoute
   l'entree. Personne n'approuve sa propre exception.
3. A l'expiration, Trivy cesse d'appliquer l'entree et la CI echoue de
   nouveau : l'exception est alors corrigee ou renouvelee consciemment, avec
   une nouvelle justification.

Les avis Debian sans correctif disponible dans l'image Docker sont exclus du
gate (`ignore-unfixed`) car aucune action n'est possible ; ils restent
visibles dans le rapport JSON archive par la CI. Le rapport de scan de chaque
execution est disponible dans l'artefact `vulnerability-scan-<sha>`.

## Pull Requests

- Pas de push direct sur `main`.
- Une PR doit rester focalisee sur un seul objectif.
- La description doit expliquer:
  - ce qui change
  - pourquoi cela change
  - comment cela a ete verifie
  - les risques eventuels

## Revue de code

- Chaque PR est revue et approuvee par une personne autre que son auteur
  avant fusion. Personne n'approuve sa propre PR.
- La revue des responsables de la zone touchee est demandee : ils sont
  listes par zone dans `.github/CODEOWNERS`.
- Un changement sur une zone critique (securite, paiements, authentification,
  IA, stockage, privacy, infrastructure, migrations) demande la revue d'un
  responsable de cette zone.
- La CI doit etre verte avant la demande de revue.
- Le relecteur suit la grille de `docs/developer/DEVELOPMENT-GUIDE.md`,
  paragraphe 17.
- Un nouveau commit apres approbation demande une nouvelle revue.
- Tant que la protection de branche n'est pas disponible sur le plan GitHub
  actif, cette regle n'est pas imposee par l'outil : elle repose sur
  l'equipe. Voir `docs/audit/remediation/US-150-code-owners-decision.md`.

## Secrets et production

- `.env` reste local.
- `PROD_CONNECTIONS.md` reste hors Git.
- `public_html/` reste hors flux de developpement normal.
- Toute demande de production doit etre explicite et traitee comme une etape separee.
- Si la protection distante de branche n'est pas disponible sur le plan GitHub actif, le hook local reste le garde-fou minimal obligatoire.
