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
Le meme scan tourne chaque lundi, meme sans commit ; en cas d'echec,
`scheduled-scan-alert.yml` ouvre un ticket assigne aux responsables
(`SCAN_ALERT_ASSIGNEES`).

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

## Politique de revue

Cette politique dit qui valide quoi. Les noms des personnes sont dans
`.github/CODEOWNERS` ; tant qu'une zone n'a qu'un responsable, la regle des
deux approbations ne peut pas y etre tenue (voir
`docs/audit/remediation/US-150-code-owners-decision.md`).

### Roles

| Role | Qui | Ce qu'il fait |
| --- | --- | --- |
| Auteur | la personne qui ouvre la PR | decrit le changement, fournit les preuves, repond a la revue ; n'approuve jamais sa propre PR |
| Relecteur | toute personne ayant acces au depot, autre que l'auteur | relit selon la grille de `docs/developer/DEVELOPMENT-GUIDE.md`, paragraphe 17 |
| Responsable de zone | les comptes listes pour la zone dans `.github/CODEOWNERS` | approuve tout changement qui touche sa zone |
| Responsable securite | les responsables de la zone Securite de `.github/CODEOWNERS` | approuve les changements de securite et les exceptions CVE |
| Manager | a designer par l'acquereur | approuve les exceptions CVE, arbitre un desaccord de revue |
| Administrateur GitHub | le proprietaire du depot | regle la protection de branche ; ne fusionne pas sans les approbations requises |

### Nombre d'approbations

| Changement | Approbations requises avant fusion |
| --- | --- |
| Tout changement | 1, d'une autre personne que l'auteur |
| Changement dans une zone de `.github/CODEOWNERS` | 1 d'un responsable de cette zone ; elle compte pour l'approbation ci-dessus |
| Risque critique : securite, paiements, authentification, privacy, migrations de schema ou de donnees | 2 : un responsable de la zone, et une seconde revue independante |
| Changement de la CI, du Dockerfile ou de `.github/CODEOWNERS` | 1 d'un responsable de la zone Infrastructure |
| Mise a jour de dependances proposee par Dependabot | 1 ; l'inventaire des licences est regenere dans la meme PR |
| Documentation seule | 1 |

Les zones sont : infrastructure, migrations, intelligence artificielle,
paiements, authentification, privacy, stockage, securite. Un changement qui
touche plusieurs zones demande l'approbation d'un responsable de chacune.

### Regles

- La CI doit etre verte avant la demande de revue ; aucun controle n'est
  contourne pour fusionner.
- Un nouveau commit apres approbation annule l'approbation.
- Un desaccord entre l'auteur et le relecteur est tranche par le manager.
- Pas de push direct ni de push force sur `main`. Seule exception : une
  reecriture d'historique planifiee et annoncee, comme la purge US-002.
- Une PR trop grande pour etre relue est decoupee.

### Qui approuve une exception CVE

Le manager, ou un responsable securite de `.github/CODEOWNERS`, dans la
revue de la PR qui ajoute l'entree a `.trivyignore.yaml`. L'auteur de
l'entree ne l'approuve jamais lui-meme. L'exception porte une justification,
le nom de l'approbateur et une date d'expiration de 90 jours au plus :
voir « Exceptions CVE » plus haut.

### Etat de l'application de cette politique

Tant que la protection de branche n'est pas disponible sur le plan GitHub
actif, ces regles ne sont pas imposees par l'outil : elles reposent sur
l'equipe. Les reglages a appliquer des qu'elle le sera sont dans
`docs/audit/remediation/US-151-branch-protection.md`.

## Secrets et production

- `.env` reste local.
- `PROD_CONNECTIONS.md` reste hors Git.
- `public_html/` reste hors flux de developpement normal.
- Toute demande de production doit etre explicite et traitee comme une etape separee.
- Si la protection distante de branche n'est pas disponible sur le plan GitHub actif, le hook local reste le garde-fou minimal obligatoire.
