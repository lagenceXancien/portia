# Souvenirs

Ce que l'assistant sait de l'utilisateur, comment il l'apprend, le retrouve et
l'oublie.

## Ce qui a change

L'audit (`AUDIT.md`) decrivait un module qui **vieillissait mal** : le meme fait
s'empilait, un fait perime cohabitait avec son remplacant, le rappel etait
chronologique et non pertinent, et rien n'arrivait dans le contexte sans que le
modele decide d'appeler l'outil. Les six phases ci-dessous traitent chacun de
ces points.

## Quatre outils

| Outil | Role |
|---|---|
| `save_memory` | Enregistre un fait durable. Deduplique, met a jour, ou remplace. |
| `get_memory` | Retrouve les souvenirs pertinents pour une question. |
| `forget_memory` | Supprime definitivement un souvenir a la demande. |
| `chat_history` | Relit les conversations recentes — droit de forfait distinct. |

## Deduplication : ce que la machine tranche, ce que le modele tranche

**La deduplication traite les reformulations. Le modele traite les
contradictions.**

Aucune mesure de similarite ne distingue « j'habite a Lyon » / « j'habite a
Paris » (contradictoires) de « j'aime le cafe » / « j'aime le the »
(compatibles) : les deux paires tournent autour de 0,90. Un seuil qui fusionne
automatiquement les premieres detruit les secondes.

`MemoryWriteService::save()` procede donc du test le moins cher au plus cher :

1. **Supersession explicite** — le modele passe dans `replaces` les identifiants
   que le nouveau fait rend faux. Il ne peut passer que des identifiants qu'il a
   vus, et l'injection les lui met sous les yeux a chaque tour.
2. **Doublon exact** — egalite d'empreinte sur colonne indexee. Aucune ecriture,
   aucun embedding, aucun credit.
3. **Reformulation** — Jaccard ≥ **0,85** : mise a jour sur place, **meme
   identifiant**, reindexation programmee.
4. **Quota** — au plafond, on refuse et on le dit.
5. **Fait nouveau** — creation puis vectorisation.

Le seuil de 0,85 est volontairement en constante de classe, pas en option : c'est
un jugement a valider sur des donnees reelles. La reponse de l'outil expose les
voisins de la bande 0,70–0,85 pour observer la distribution avant de l'ajuster.

Il est deliberement strict : ajouter un mot a un fait de cinq jetons donne 0,83
et ne fusionne pas. Fusionner a tort est destructif, ne pas fusionner ne l'est
pas.

## Rappel a deux etages

C'est ce qui rend l'injection automatique tenable economiquement.

| Souvenirs | Strategie | Cout |
|---|---|---|
| ≤ 20 | Tous injectes tels quels | **zero** |
| > 20 | Semantique + lexical, classes | un embedding par tour |

Vingt souvenirs a une vingtaine de jetons font ~400 jetons : moins cher **et**
plus rapide qu'un aller-retour d'embedding, et strictement meilleur qu'un top-8
puisqu'il n'y a rien a rater. Le seuil se regle dans
Admin > Reglages > Fonctionnalites > Chat
(`option.features.tools.memory.verbatim_threshold`).

A l'etage 2, le classement est `semantique×0,48 + lexical×0,28 + recence`, plus
un **bonus d'epinglage de 0,20**, et tout souvenir epingle est renvoye sans
condition : epingler doit vouloir dire « toujours dans le contexte ».

Une requete de moins de 4 caracteres ou de moins de 2 mots porteurs (« ok »,
« merci ») ne declenche aucun embedding.

Une panne du fournisseur degrade le rappel en lexical seul. Elle ne casse jamais
le tour de chat.

## Injection automatique

`ToolCollection::buildMemoryContextInstruction()` invoque le rappel avec le
message de l'utilisateur comme requete et joint le resultat aux instructions
systeme. Le rappel ne depend donc plus de la decision du modele.

Les conversations temporaires n'en recoivent rien : `get_memory` fait partie des
outils de contexte, deja exclus dans ce cas.

**Correctif inclus** — `OpenAi\InstructionsBuilder`, utilise par OpenAI **et**
xAI, bouclait sur les outils et appelait `getSystemInstructions()` un par un,
court-circuitant `getSystemInstructionsForMessage()`. Consequence : le contexte
des dossiers de travail n'etait **deja pas** injecte sur ces fournisseurs. Le
correctif repare les deux d'un coup.

## Portee : strictement personnel

Un souvenir du Chat appartient a son auteur (ceux d'un Agent : voir plus bas). `filterByUser($user, Visibility::PRIVATE)`
et non `filterByUser($user, $workspace)`, qui faisait un OU avec « visible par
l'espace » et exposait au modele les souvenirs des collegues. La migration
`Version44800` repasse en prive les souvenirs deja partages.

`MemoryVectorContext` est bati uniquement depuis les souvenirs de l'utilisateur :
`FileVectorStore` ignore `getSearchNamespace()` et n'itere que
`getDatasetIds()`, ce qui fait de cette liste **une frontiere de securite**, pas
un reglage de performance.

## Les souvenirs d'un Agent (25/12/2026)

Chaque Agent a sa memoire, au meme endroit et sur le meme ecran que celle du
Chat : un `MemoryEntity` qui porte `memory_agent`, `memory_agent_name` et
`memory_scope`. Le code est dans `AgentWork\Application\AgentRecall`.

| Portee | Qui l'a dite | Qui la lit et la corrige |
|---|---|---|
| `person` | cette personne | elle seule, avec cet Agent |
| `team` | un membre, avec l'accord demande par le mode du travail | tout membre de l'espace |
| `project` | un membre qui peut modifier le projet | qui a acces au projet, selon ses droits |

- L'Agent retient avec `remember` (personne) ou `remember_for_team` (equipe,
  projet) ; `replaces` corrige ou, sans texte, oublie. 60 souvenirs par Agent et
  par portee, 600 caracteres chacun, aucun secret.
- Il connait aussi ce que la personne a dit au Chat (20 au plus). L'inverse est
  faux : le Chat ne lit ni ne compte les souvenirs des Agents, et un Agent ne lit
  jamais ceux d'un autre.
- **Un travail que d'autres peuvent lire ou auquel ils peuvent ecrire ne recoit
  et ne garde aucun souvenir personnel** ; une session qui en a entendu un refuse
  les messages d'une autre personne (`MissionAccess::speaks()`).
- La porte generale de Portia ne mene pas aux souvenirs : `/api/library/memories`
  est fermee aux Agents.
- Un souvenir efface l'est pour de bon, et l'Agent l'apprend a son message
  suivant, meme en cours de conversation.

## Oubli

Suppression definitive, entite et vecteur. Contrairement a un document il n'y a
rien a restaurer, et un souvenir qui dort trente jours en corbeille pendant que
l'utilisateur le croit efface est un manquement a la vie privee.

Regle stricte : **on ne supprime que sur identifiant**. Une requete floue renvoie
jusqu'a 5 candidats et ne touche a rien. Un identifiant appartenant a quelqu'un
d'autre renvoie `not_found`, jamais « interdit » — confirmer l'existence
revelerait le souvenir d'un tiers. Chaque suppression est journalisee.

## Quota

Defaut 200 souvenirs par utilisateur, **plafond dur a 250**.

Ce n'est pas un chiffre arbitraire : `MaxResults` refuse toute valeur au-dela de
250, et `FileVectorStore::search()` lit un fichier JSON par souvenir avant un
cosinus force brute en PHP. Au-dela, un souvenir ancien deviendrait tout
simplement inatteignable.

Au plafond, la **creation** est refusee — mais une mise a jour sur place et un
remplacement passent : le plafond ne doit jamais empecher l'utilisateur de se
corriger.

## Reglages exploitant

| Ou | Quoi |
|---|---|
| Admin > Reglages > Fonctionnalites > Chat | Interrupteurs `memory` et `chat_history`, seuil de rappel integral |
| Admin > Forfaits > *(un plan)* | Droits `memory` et `chat_history`, quota, enregistrement automatique |
| Compte > Apercu | Preferences utilisateur : souvenirs, historique |

### Compatibilite

L'historique de chat etait vendu sous le droit `memory`. Un forfait ou une
instance enregistres avant la separation en heritent automatiquement : la cle
absente veut dire « herite », et non « desactive ». Un exploitant qui a
explicitement mis `false` est obei. Meme mecanique que `web_search` retombant sur
`google_search`.

## Facturation

- **Enregistrement** : un embedding a la creation ou a la mise a jour. Un doublon
  exact ne coute rien.
- **Rappel** : rien en dessous du seuil ; un embedding par tour au-dessus.
- **Modeles avec cle client** : `OpenAi\EmbeddingService` renvoie
  `CreditCount(0)`, rien n'est facture.

Tous les embeddings automatiques passent par
`MemoryEmbeddingBillingService` : estimation conservative, reservation
atomique avant le premier appel, resultat fournisseur durable, puis reglement
au cout reel. Une reservation impossible degrade le rappel en lexical sans
appel fournisseur et sans faire echouer le chat.

Le ledger d'idempotence reste actif avec un cout nul pour BYOK et
`charge_for_data_units=false`. Un meme souvenir ou une meme requete rejouee ne
declenche donc pas un second embedding. Les resultats provider temporaires
servent uniquement a la reprise apres crash et sont purges apres leur TTL.

## Ecran de gestion

`/app/settings/memories` permet desormais de **creer, modifier, epingler,
chercher et supprimer**. Auparavant : consulter, changer l'audience, supprimer.

La recherche fonctionne enfin : `LibraryItemRepository::search()` ne regardait
que le titre, qu'un souvenir n'a jamais. `searchMemoryContent()` se cadre
elle-meme sur `MemoryEntity` pour interroger le contenu.

Une barre indique le remplissage. L'utilisateur doit savoir ou il en est **avant**
d'etre refuse.

## Pistes non bloquantes

- instrumenter separement la latence de reservation et celle du fournisseur ;
- `FileVectorStore` est un cosinus force brute en PHP : tout le dimensionnement
  existe pour le borner. Si l'adoption est forte, un vrai magasin de vecteurs
  devient le chantier suivant — `VectorStoreInterface` isole deja ce
  remplacement ;
- la latence de l'etage 2 ajoute un aller-retour d'embedding sur le chemin
  critique du premier octet. A mesurer ; au-dela de ~150 ms p95, mettre le
  vecteur en cache par identifiant de message.

## Preuves historiques hors portail de release

Les chiffres et appels reels ci-dessous datent du developpement fonctionnel.
Ils ne remplacent pas les preuves du SHA candidat exigees dans
`docs/veille/STAGING_RELEASE.md`.

**En automatique** : 1 634 tests verts, PHPStan propre sur tout le code neuf,
migration `Version44800` appliquee, **annulee**, puis reappliquee sur la base
locale, mapping Doctrine valide, resolution des routes verifiee sur le routeur
reel (`POST /library/memories` atteint bien le handler des souvenirs et non celui
du televersement d'images).

**En conditions reelles**, contre le vrai fournisseur d'embeddings, pour
**0,002068 credit** au total :

| Verification | Resultat |
|---|---|
| Meme fait enregistre deux fois | un seul souvenir ; le doublon coute **0** |
| Reformulation | mis a jour sur place, **meme identifiant** |
| « J'ai demenage » avec `replaces` | ancien souvenir **et son vecteur** supprimes |
| Rappel sous le seuil (5 souvenirs) | strategie `verbatim`, **aucun credit**, tout renvoye |
| Rappel au-dessus du seuil | strategie `hybrid`, credits consommes |
| Pertinence du classement | « Dans quelle ville est-ce que je vis ? » remonte « Habite a Paris » **en tete**, sans partager un seul mot avec la requete |
| Requete « ok » | aucun embedding |
| Oubli | entite, vecteur et ligne en base disparus |

**Injection** : les deux chemins produisent un prompt systeme **identique**
(6 275 caracteres), ce qui prouve la parite de construction apres le correctif
d'`InstructionsBuilder`.

**Tour de chat reel sur `gpt-4o-mini`** — question « Un client m'offre une part de
gateau aux cacahuetes en reunion, je fais quoi ? », sans qu'aucun outil ne soit
appele :

> Étant donné que vous êtes allergique aux arachides, il serait prudent de
> refuser poliment la part de gâteau.

C'est exactement ce que le module devait produire, et ce qui etait impossible
avant : sur OpenAI, aucune injection n'avait lieu.

**Meme question sur `gemini-3.1-flash-lite` via OpenRouter**, qui emprunte le
chemin `Custom` — c'est-a-dire **la meme methode**
`getSystemInstructionsForMessage()` qu'Anthropic, Cohere et Ollama :

> Étant donné votre allergie aux arachides, ne prenez aucun risque.

Les deux familles de chemin sont donc prouvees en direct. L'appel Anthropic
lui-meme n'a pas pu aboutir (`credit balance is too low` sur la cle de
l'instance), mais il partage exactement le code verifie ci-dessus ; seul son
client HTTP differe.

Les souvenirs fabriques pour ce test ont ete retires : la base est revenue a zero.
