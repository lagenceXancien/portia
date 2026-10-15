# Plan de qualification réelle — plafond 20 €

Date : 14 septembre 2026. Ce document prépare la qualification ; **il ne déclare rien de qualifié**.

Le développement local a été prouvé contre un fournisseur simulé
([rapport du 14 septembre](local-qualification-report-2026-09-14.md)). **Le 16 septembre,
la simulation a été retirée du produit** : plus d'étape `simulation`, plus de transport
factice, plus de capacité « simulée ». Le profil local est un profil de **recette sans
capacité** ; rien n'est exécutable tant que la clé, le modèle et les tarifs réels ne sont
pas en place. Ce qui suit est le seul chemin vers `stage: production`, et il coûte de
l'argent réel.

## Ce que le code exige, littéralement

`RuntimeProfile::admit()` refuse `stage: production` tant que le profil ne porte pas :

- **quatre mesures** — `concurrency`, `queue_latency`, `recovery_rate`, `mission_cost` —
  chacune avec `passed`, `evidence`, `measured` et `acceptance` ;
- **cinq constats de disponibilité** — `account_access`, `model_tools`, `critical_paths`,
  `privacy_eligibility`, `backup_restore` — chacun avec `passed` et `evidence`.

Rien d'autre ne débloque la production. Un port joignable ou un modèle visible ne
qualifient rien : le code le dit lui-même dans `app:missions:diagnostics`.

## Quel fournisseur, exactement

**Correction du 14 septembre.** Une première version de ce plan désignait OpenRouter.
C'était faux, et la vérification du code le dit sans ambiguïté : `AgentsClient` appelle
`https://api.openai.com/v1`, **adresse écrite en dur**, avec l'en-tête
`OpenAI-Beta: agents=v1`. Le moteur des agents est l'**Agents API d'OpenAI**.
OpenRouter sert les **modèles de chat**, une autre partie du produit.

Deux conséquences, et elles comptent.

**La clé des agents n'est pas celle du chat.** Le chat lit
`option.openai.api_secret_key` en base de données, réglable depuis l'administration,
et elle est renseignée. Depuis le 27/09/2026, les agents lisent la même clé que le chat, dans l'administration ;
`AGENT_WORK_OPENAI_API_KEY` n'est plus lue. Constat d'origine : elle était **absente**. Les deux emplacements ne communiquent pas : sans la seconde,
toute mission part sans identifiant et se fait refuser.

**Le modèle déclaré aujourd'hui ne peut pas fonctionner.** Le profil local publie
`openrouter/~google/gemini-flash-latest`. Ce nom part tel quel vers `api.openai.com`,
qui ne le connaît pas. Tant qu'on était en simulation, le faux transport acceptait
n'importe quel nom ; contre le vrai moteur, il faut un modèle OpenAI disponible sur le
projet. C'est l'étape 1 qui dira lesquels.

## Le plafond, et pourquoi il est posé chez le fournisseur

Plafond autorisé : **20 €**.

La limite dure est posée **sur un projet OpenAI dédié**, pas chez nous — c'est aussi ce
que recommande [`operations.md`](operations.md). Deux raisons.

Les tarifs du profil (`credits.input`, `credits.output`) sont aujourd'hui des valeurs
de simulation : tant que `mission_cost` n'est pas mesuré, borner un portefeuille en
crédits ne borne pas une dépense en euros. La limite fournisseur, elle, tient même si
nos tarifs sont faux.

Et un projet **dédié** plutôt que le compte entier : si les essais atteignent le
plafond, le chat des utilisateurs continue de fonctionner. Avec la clé partagée du
chat, un plafond atteint couperait tout.

En complément, et seulement en complément : la campagne tourne dans un espace de
travail dédié, avec un plafond par mission et un mandat plafonné, pour que le
dépassement soit refusé avant de sortir.

## Ordre d'exécution

### Étape 0 — gratuit, sans clé — **fait le 14 septembre**

`php bin/console app:missions:diagnostics --storage`

Schéma présent, admission valide, aller-retour du stockage privé réussi. Le fournisseur
n'a pas été appelé.

La commande signale un modèle déclaré, `openrouter/~google/gemini-flash-latest` : elle
vérifie qu'il y en a un, pas qu'il existe chez le fournisseur. Celui-ci est à remplacer
avant l'étape 2.

### Étape 1 — gratuit, avec la clé

Préalable : un projet OpenAI dédié, sa limite de 20 € posée, et sa clé dans l'administration
(Réglages › OpenAI) ; `AGENT_WORK_OPENAI_API_KEY` n'est plus lue depuis le 27/09/2026.

`php bin/console app:missions:diagnostics --provider --storage`

Deux lectures seules : `GET /models` et `GET /agents?limit=1`. Aucun jeton consommé.
Sortie attendue : les modèles déclarés sont visibles sur le compte.

→ renseigne **`readiness.account_access`**. Rien d'autre : la visibilité ne qualifie
ni l'exécution ni les outils.

→ donne aussi la liste des modèles Agents réellement exposés au projet. C'est là qu'on
choisit celui à publier dans le profil, à la place du nom OpenRouter qui s'y trouve.

### Étape 2 — première dépense, quelques centimes

Une mission réelle, plafond bas, sur le parcours nominal : demande écrite, budget
confirmé, exécution, livrable.

→ renseigne **`mission_cost`** (`measured` = coût observé, `acceptance` = à fixer
ci-dessous) et **`model_tools`** si la mission utilise au moins un outil publié.

C'est aussi le premier moment où l'on peut comparer le coût réel aux tarifs du
profil. **Si l'écart est significatif, les tarifs sont corrigés avant toute suite** —
sinon les plafonds en crédits ne veulent rien dire.

### Étape 3 — concurrence et latence

Plusieurs missions lancées ensemble, dans les limites de `max_concurrent_missions`.

→ renseigne **`concurrency`** et **`queue_latency`**.

### Étape 4 — reprise

Le scénario d'arrêt/redémarrage du worker, mais contre le fournisseur réel cette fois.
La mécanique est déjà prouvée en local (`node scripts/qa-agents-temporal.mjs`,
workflow unique, worker arrêté en vol, mission durable, reprise et règlement) ; ce qui
manque est de la mesurer sur des exécutions réelles.

→ renseigne **`recovery_rate`**.

### Étape 5 — constats restants

- **`critical_paths`** : les parcours authentifiés du banc, rejoués contre le
  fournisseur réel plutôt que simulé.
- **`privacy_eligibility`** : effacement transversal exercé sur des missions réelles.
- **`backup_restore`** : déjà prouvé le 14 septembre sur MySQL et sur S3
  (79 enregistrements AgentWork, empreinte d'un fichier privé, 3 objets S3). À
  rejouer une fois sur les données de qualification.

## Seuils d'acceptation — **proposés, à valider par vous**

Le code exige un `acceptance` par mesure mais n'en impose aucune valeur. Ceux-ci sont
les miens, à discuter ; ils ne viennent d'aucune exigence contractuelle existante.

| Mesure | Seuil proposé | Pourquoi celui-là |
|---|---|---|
| `mission_cost` | écart ≤ 20 % entre le coût réel et le tarif publié | Au-delà, un plafond annoncé à l'utilisateur devient trompeur. |
| `concurrency` | `max_concurrent_missions` atteint sans refus ni double engagement | C'est la limite que le profil annonce déjà ; elle doit tenir. |
| `queue_latency` | prise en charge sous 30 s au repos | Une demande qui semble ignorée est pire qu'une demande lente. |
| `recovery_rate` | 100 % des missions interrompues reprises et réglées une seule fois | Sous 100 %, un travail est perdu ou facturé deux fois : rien ne justifie de l'accepter. |

## Ce que je ne ferai pas sans votre mot

- Aucun appel payant tant que la limite dure n'est pas posée sur le compte et que vous
  ne me l'avez pas confirmé.
- Aucun passage en `stage: production`, même si les neuf entrées passent : c'est une
  décision, pas une conséquence.
- Aucune valeur de qualification écrite dans le profil sans la mesure qui la soutient.
