# Audit Codex ↔ Avatawork — 15 septembre 2026

Branche `codex/recette-fiabilite-modules`, commit `8620dfad`. L'objectif de l'implémentation était un « Codex bis dans le périmètre Avatawork » : la puissance de l'Agents API, et son expérience d'interaction. Cet audit mesure l'écart, dans les deux sens — ce qui manque, ce qui diverge sans raison, et ce qui existe chez nous sans justification côté Codex.

## Méthode et sources

Trois relevés indépendants, puis confrontation.

1. **Le contrat de l'Agents API**, lu sur `developers.openai.com/api/docs/guides/agents-api/*` (les pages se récupèrent en markdown en ajoutant `.md`) et complété par les types du SDK Python, générés depuis le même schéma. La référence HTML `/api/reference/*` est rendue en JavaScript et n'a pas pu être lue : tout champ absent des sources ci-dessus est **non confirmé**, pas absent.
2. **L'expérience Codex**, lue sur `learn.chatgpt.com/docs/*` (les anciennes URL `developers.openai.com/codex/*` y redirigent désormais) et sur les sources Rust `codex-rs/`. Les fichiers `docs/*.md` du dépôt GitHub sont devenus des renvois d'une ligne. Ce qui vient des sources de la branche `main` peut être en avance sur le binaire publié.
3. **La surface Avatawork**, relevée fichier par fichier dans ce dépôt.

Les affirmations non vérifiées sont marquées **[non vérifié]** et ne fondent aucune recommandation.

---

## Partie 1 — Conformité au contrat de l'Agents API

### 1.1 Ce qui est juste, et mérite d'être dit

Ces points ne sont pas des évidences : ce sont des pièges documentés du protocole, et l'implémentation les prend correctement.

| Point | Vérification |
|---|---|
| **L'approbation humaine n'a aucune primitive dans l'API.** L'idiome documenté est de déclarer l'outil, de ne pas le traiter, de laisser l'appel dans `required_actions`, de décider hors ligne, puis de rendre la décision en `agent.session.input.tool_result`. | C'est exactement ce que fait `OperationGateway`. Notre passerelle n'est pas un contournement : c'est le patron officiel. |
| **L'élicitation suit le même idiome.** | `ask_user` est un outil qui se gare, comme une approbation. Rien d'inventé. |
| **« Une session inactive ne veut pas dire que le tour a réussi. »** | `MissionRunner:187` lit le statut du tour, jamais l'inactivité de la session. |
| **« Les flux ne rejouent pas les événements manqués. »** La procédure documentée est : rouvrir le flux, relire la session et ses items, réconcilier par identifiant d'item. | C'est la boucle de `MissionRunner` plus `CollectMissionEventsCommand`. Le drapeau `stream_gap` le dit même à l'utilisateur. |
| **Le webhook nomme `agent.session.action_required` là où le flux nomme `agent.session.requires_action`.** | Le gestionnaire accepte les cinq noms webhook, avec le bon. |
| **Limites de fichiers : 50 à la création, 5 Mio par fichier en ligne, 10 Mio par requête.** | `SessionConfiguration` applique 50 / 5 Mio / 10 Mio. Au chiffre près. |
| **Les jetons en cache sont inclus dans `input_tokens`, les jetons de raisonnement dans `output_tokens`.** | `MissionBilling::quote()` facture `(input − cached)` puis `cached` à son tarif. Correct. |
| **« Les sous-agents ne supportent pas les outils de fonction. »** | Le multi-agent exige MCP et refuse sinon (`multi_agent_requires_mcp`). |
| **`environment` est obligatoire à la création d'une session.** | Toujours envoyé, `type: none` par défaut. |

### 1.2 Ce que l'API offre et qu'Avatawork n'utilise pas

| # | Capacité de l'API | État Avatawork | Effet |
|---|---|---|---|
| **A1** | `network.access` accepte **`restricted`** avec `allowed_domains` (1 à 100 noms d'hôtes exacts, pas de jokers). | Le formulaire n'offre que `enabled` / `disabled`. | L'administrateur choisit entre « aveugle » et « tout Internet ». Le mode que Codex Cloud utilise par défaut (accès limité) est inaccessible. |
| **A2** | 14 types d'items, dont **`command_execution`** (`command`, `cwd`, `exit_code`, `output`, `duration_ms`), `web_search_call`, `mcp_call`, `reasoning`. | `captureItems` les enregistre tous ; l'interface n'affiche que le texte assistant. Un item sans `output_text` produit une ligne vide, filtrée à l'affichage. | **C'est le plus gros écart d'expérience de tout l'audit.** L'utilisateur ne voit jamais ce que l'agent fait, seulement ce qu'il dit. |
| **A3** | `message.phase` vaut **`commentary`** ou **`final_answer`**. | Jamais lu. | Toutes les réponses intermédiaires s'affichent comme des réponses finales. Le fil se lit comme une suite de conclusions. |
| **A4** | Le flux émet des deltas de **résumé de raisonnement** et de **sortie de commande**, en plus du texte. | `CollectMissionEventsCommand` supprime explicitement `delta` pour tout ce qui n'est pas `output_text.delta`. | Aucune progression visible pendant qu'une commande tourne. |
| **A5** | `web_search` est un type d'outil natif à part entière (`allowed_domains`, `context_size`, `location`, `mode`). | `guidedProfile` écrit toujours `native_tools: []`. | **Incohérence :** le tarif `credits.web_search` est **exigé** à la publication alors que le formulaire guidé ne peut jamais activer la recherche web. |
| **A6** | Les items d'un sous-agent se lisent sur `/subagents/{id}/items`. | On affiche nom et statut, sans moyen d'ouvrir le détail. | Codex retient aussi le détail des sous-agents dans le fil principal — **mais** il permet d'ouvrir un sous-agent terminé. Nous, non. |
| **A7** | Les skills existent en `skill_reference` (via `/v1/skills`, versionnées) autant qu'en ZIP embarqué. | ZIP embarqué seulement, 100 Ko. | Limite de confort, pas de correction. |
| **A8** | `environment_template_id` sauvegarde une configuration réutilisable. | Champ accepté, aucun écran. | Idem. |
| **A9** | `programmatic_tool_calling` est un type d'outil. | Non utilisé. | Optimisation, hors périmètre. |

### 1.3 Un risque de conception à vérifier

**Le bac à sable est supprimé après une heure sans activité, et « ce délai n'est pas configurable ».** La documentation précise que les maintiens en vie se font entre les tours.

Avatawork ne fait aucun maintien en vie. Une demande garée en `waiting_approval` ou `waiting_answer` pendant plus d'une heure — un cas ordinaire, puisque la personne peut être en réunion — perd son conteneur. À la reprise, le fichier de travail, les paquets installés et les résultats intermédiaires ont disparu, mais la mission, elle, croit pouvoir continuer.

Le sondage de la session toutes les cinq secondes compte-t-il comme une activité ? **[non vérifié]** — la documentation ne le dit pas. À trancher par un essai en recette avant de conclure. Si la lecture ne suffit pas, il faut soit un maintien en vie explicite, soit arrêter proprement une demande dont le conteneur a expiré, avec une raison lisible.

Dans la même zone : `max_mission_seconds` vaut `null` dans l'exemple de production. Sans cap local et sans maintien en vie, une question sans réponse tient jusqu'à ce que le conteneur meure de lui-même.

---

## Partie 2 — Écarts d'expérience avec Codex

### 2.1 Ce qui manque et qu'il faut ajouter

**E1. Le déroulé du travail.** Codex montre pendant l'exécution : un en-tête **« Working »** remplacé par l'activité en cours, un **chronomètre**, un bloc de détail, et le rappel **« Esc to interrupt »**. Chaque commande apparaît avec sa sortie, chaque recherche web avec sa requête. Avatawork montre une ligne de statut et le texte final qui se déroule. Tout le reste est enregistré et invisible.

C'est l'écart qui change le plus le ressenti : Codex donne l'impression d'un collègue qui travaille sous vos yeux, Avatawork celle d'une boîte qui rend un résultat. Le matériau existe déjà côté serveur (les items sont stockés) — il manque le rendu.

**E2. Le contexte restant.** Codex affiche `{percent}% context left`. C'est la seule quantité que Codex montre en permanence, et ce n'est pas de l'argent. Avatawork n'affiche rien. Une demande longue s'arrête sans que personne ait vu venir la limite.

**E3. Les degrés d'approbation.** Codex ne propose pas « oui / non » mais cinq réponses, dont **« Oui, et ne redemande plus pour cette commande dans cette session »** et **« Non, et dis à Codex quoi faire différemment »**. La seconde est essentielle : un refus sans explication laisse l'agent recommencer la même chose.

Avatawork propose « Autoriser » et « Refuser ». Un refus ne transporte aucune raison, et rien ne permet de ne plus être interrompu pour la même action dans la même demande.

**E4. L'approbation réseau par hôte.** Codex demande **« Do you want to approve network access to "{host}"? »**, avec les portées « juste cette fois », « cet hôte pour cette conversation », « cet hôte à l'avenir ». Avatawork décide le réseau à la publication, pour toujours, sans granularité. Avec `restricted` (A1), la demande par hôte devient possible.

**E5. Reprendre autrement : le fork.** Codex : `Esc Esc` édite un message précédent et **repart de là** ; `/fork` duplique une session ; `/side` ouvre une conversation éphémère. Avatawork : « Reprendre » relance la même demande avec le même prompt. Il n'existe aucun moyen de dire « repars d'ici, mais autrement » sans tout recommencer.

**E6. Le plan interroge avant de proposer.** Le gabarit `plan.md` de Codex impose trois phases : ancrage dans l'environnement, **entretien d'intention** (objectifs, critères de succès, périmètre, contraintes, arbitrages), puis spécification complète. Notre préambule de mode Plan dit quoi produire, mais ne dit pas d'interroger. Nous avons `ask_user` : le plan devrait s'en servir.

**E7. Les résumés de raisonnement.** Codex les montre par défaut et cache seulement le raisonnement brut. Avatawork ne montre rien. À placer sous le dépliant « Détails », pas dans le fil.

**E8. Ouvrir un sous-agent terminé.** Codex a un panneau **Actif / Terminé** et l'on ouvre un sous-agent pour voir son détail. Avatawork liste nom et statut, sans ouverture.

### 2.2 Ce qui diverge et qu'il faut décider

**D1. Cinq modes contre trois.** Codex montre à l'utilisateur **trois** modes — « Ask for approval », « Approve for me », « Full access » — et traite **Plan** à part, comme un *mode de collaboration* basculé par `Shift+Tab`. Le vocabulaire à cinq entrées (`default`, `acceptEdits`, `plan`, `dontAsk`, `bypassPermissions`) existe chez Codex, mais seulement dans l'interface des hooks : c'est un vocabulaire interne, pas ce que voit l'utilisateur.

Avatawork montre les cinq. Deux d'entre eux ne se distinguent que par l'interruption. Il y a un choix à faire, et ce n'est pas un choix technique.

**D2. « Approve for me » est un agent relecteur.** Chez Codex, ce mode ne laisse pas passer : il **délègue la décision à un agent relecteur**, avec un coupe-circuit après trois refus consécutifs ou dix cumulés par tour, et `/approve` pour forcer une reprise. Notre « Auto » approxime cela avec un drapeau `sensitive` posé à la main par l'administrateur. C'est plus simple et plus prévisible, mais ce n'est pas la même promesse. Assumer la simplification, ou construire le relecteur.

**D3. Après un plan approuvé, Codex ne redemande rien.** « No explicit permission is required to proceed. » Avatawork oblige à renvoyer la demande depuis le composeur, parce que le mode est figé sur la demande. Notre friction est supérieure. Elle vient d'une décision défendable (un mode figé ne peut pas mentir), mais elle est à mesurer.

**D4. Le quota.** Codex n'affiche **aucun montant** nulle part — audit confirmé, et notre lot 3 avait donc raison. Mais Codex affiche des **pourcentages de quota** en option (`five-hour-limit`, `weekly-limit`). Avatawork ne dit rien jusqu'à l'épuisement. Un pourcentage n'est pas un prix : la question est de savoir si l'on veut prévenir avant le mur.

### 2.3 Ce qui existe chez nous et ne se justifie par aucune limite de Codex

**S1. Le double affichage de l'écran de suivi.** Pour une demande née d'un automatisme, `missions.twig` reconstruit un fil complet : activité, approbations, artefacts, composeur. Pour une demande née du chat, il renvoie vers la conversation. Deux rendus du même objet, et le second est moins bon : **les arguments d'une approbation y sont affichés en JSON brut** (`missions.js:339`) là où le panneau de chat les aplatit en lignes lisibles. Codex a un seul endroit par tâche.

Recommandation : faire du panneau de chat le composant unique, et réduire l'écran de suivi à la liste, aux automatismes et au renvoi.

**S2. La case « J'ai vérifié ce document et autorise son partage ».** À conserver : elle garde une frontière de confidentialité entre membres d'un espace, ce que Codex n'a pas à gérer. Justifiée par le périmètre, pas par Codex.

**S3. La case de reprise après révocation d'accès.** À conserver pour la même raison : elle porte un vrai changement de contexte. Elle ne s'affiche déjà plus que dans ce cas.

**S4. Le formulaire de mandat des automatismes** (plafond par demande, enveloppe totale, date, case d'acceptation). Lourd, mais c'est la seule autorisation signée pour des lancements sans témoin. Conserver.

**S5. L'action serveur `budget` sans interface.** Route vivante, aucun contrôle utilisateur. À garder pour l'administration, à documenter comme telle.

---

## Partie 3 — Backlog proposé

Classé par rapport entre ce que ça change pour l'utilisateur et ce que ça coûte.

| # | Travail | Origine | Taille |
|---|---|---|---|
| 1 | **Rendre le déroulé** : afficher les items `command_execution`, `web_search_call`, `mcp_call` dans le panneau, avec leur statut et leur sortie repliée | E1 / A2 | **Fait le 15/09** |
| 2 | **Chronomètre et activité en cours** pendant l'exécution, avec le rappel d'arrêt | E1 | **Fait le 15/09** |
| 3 | **Distinguer `commentary` et `final_answer`** : le commentaire en ligne de progression, la réponse finale en réponse | A3 | **Fait le 15/09** |
| 4 | **Refuser avec une raison**, renvoyée à l'agent comme résultat d'outil | E3 | **Fait le 15/09** |
| 5 | **« Ne plus me demander pour cette action dans cette demande »** | E3 | **Fait le 15/09** |
| 6 | **Le plan interroge d'abord** : préambule qui impose l'entretien d'intention via `ask_user` | E6 | **Fait le 15/09** |
| 7 | **Activer la recherche web depuis le formulaire guidé** et lever l'incohérence du tarif exigé | A5 | **Fait le 15/09** |
| 8 | **Réseau `restricted` + liste d'hôtes** à la publication | A1 | **Fait le 15/09** |
| 9 | **Contexte restant** exposé et affiché | E2 | **Fait le 15/09** |
| 10 | **Vérifier l'expiration du conteneur** à une heure, et décider maintien en vie ou arrêt lisible | §1.3 | **Fait le 15/09**, vérification en attente |
| 11 | **Unifier l'écran de suivi** sur le composant du chat ; supprimer le rendu JSON des approbations | S1 | **Fait le 15/09** (l'écran devient « Automatismes ») |
| 12 | **Ouvrir un sous-agent terminé** | E8 / A6 | **Fait le 15/09** |
| 13 | **Résumés de raisonnement** (rendus dans le fil, voir note) | E7 / A4 | **Fait le 15/09** |
| 14 | **Repartir d'ici autrement** (fork d'une demande avec une consigne modifiée) | E5 | **Fait le 15/09** |
| 15 | **Sortie de commande en direct** (deltas) | A4 | **Fait le 15/09** |

**Les chantiers 14 et 15, livrés le 15/09.**

- **14.** La reprise porte une consigne modifiable, repliée sous « Changer la consigne avant de reprendre », préremplie avec celle de la demande. Le serveur acceptait déjà une consigne libre à la reprise : seul le navigateur renvoyait toujours la même. **Ce n'est pas le fork de Codex** : c'est une tentative de plus sur la même demande, pas une demande séparée. Les tentatives précédentes, leurs coûts et leurs livrables sont conservés ; la consigne affichée dans la liste devient la nouvelle.
- **15.** Le collecteur ne jette plus les deltas qui ne sont pas du texte. Il laisse passer **tout événement dont le type finit par `.delta`**, borné à 2 000 caractères, plutôt que de deviner le nom exact de l'événement de sortie de commande, que la documentation lisible ne donne pas. Le panneau sépare alors deux choses qui ne se lisent pas au même endroit : la réponse qui s'écrit, et le travail qui tourne, affiché comme une console sans historique.

**Les chantiers 8 à 13, livrés le 15/09.**

- **8.** Le réseau du conteneur accepte « Limité à des domaines », avec sa liste. Les noms d'hôtes sont validés deux fois, au formulaire et à la publication : le fournisseur refuse les jokers, les protocoles, les chemins et les ports, et une liste qu'il refuserait ferait échouer la demande à sa création, longtemps après la publication.
- **9.** La fenêtre de contexte se déclare à la publication, comme les tarifs. Le runner calcule ce qu'il en reste depuis les jetons du dernier tour et le panneau l'affiche en pourcentage. Sans fenêtre déclarée, rien ne s'affiche : on ne devine pas la taille d'un modèle.
- **10.** La vérification contre le vrai fournisseur reste à faire, et ne peut pas se faire en simulation. En attendant, le comportement est rendu sûr : une demande garée sur une question ou une autorisation au-delà de `environment_idle_seconds` (55 minutes par défaut, sous l'heure du fournisseur) s'arrête en disant pourquoi, au lieu de laisser croire qu'elle peut reprendre sur un conteneur disparu. Le repère est `last_active_at` de la session, pas notre horloge.
- **11. Partiel.** Les arguments d'une autorisation ont maintenant un seul rendu, partagé par les deux écrans : le suivi n'affiche plus de JSON brut. Le déroulé a lui aussi été extrait en un partiel unique, servi par le fil et par le repli d'un assistant délégué. La fusion complète des deux vues reste à faire.
- **12.** Un assistant délégué s'ouvre depuis « Détails » et montre son propre déroulé. Son travail reste hors du fil principal et n'apparaît pas non plus dans la ligne d'activité, comme chez Codex.
- **13.** Les résumés de raisonnement sont rendus **dans le fil**, en italique et en gris, et non sous « Détails » comme cet audit le proposait d'abord : Codex les montre en ligne et ne cache que le raisonnement brut, que le fournisseur ne rend de toute façon pas.

**Les sept premiers sont livrés.** L'accord permanent (5) se donne en autorisant une action et porte sur l'outil et la demande, jamais sur l'espace ni sur l'assistant. Il se lit à la naissance de l'opération, comme le mode : en donner un n'autorise pas ce qui attendait déjà, et un refus n'accorde jamais rien pour la suite. Le mode Plan (6) impose désormais trois temps — prendre connaissance, interroger la personne une question à la fois, puis rendre un plan sans décision en suspens. La recherche web (7) se coche dans le formulaire guidé avec son tarif : le profil déclare alors l'outil natif du fournisseur, là où il écrivait un zéro qui ressemblait à un champ oublié.

**Les quatre premiers sont livrés.** `MissionService::itemView()` traduit un item de session en entrée de déroulé : une réponse, un commentaire, ou une action (commande, recherche web, appel MCP) avec son détail borné à 4 000 caractères. Un type qu'on ne sait pas rendre reste muet plutôt qu'inventé, et un item sans `type` mais avec un `role` reste un message, ce que le fournisseur simulé du banc renvoie. Le panneau affiche un fil unique dans l'ordre, un chronomètre pendant le travail, et la ligne d'état dit l'action en cours au lieu de répéter « en cours ». Un refus porte une consigne facultative de 500 caractères, jointe au résultat d'outil rendu au modèle.

## Partie 3 bis — État au 15 septembre

Les quinze chantiers sont livrés, un partiellement (11, la fusion complète des deux vues reste à faire) et un en attente de vérification (10, qui demande un vrai fournisseur). Restent les trois décisions ci-dessous, qui ne sont pas des défauts.

## Partie 4 — Décisions

**Tranchées le 15 septembre : trois modes comme Codex, et « Auto » devient une relecture automatique.**

- **Trois modes proposés** : « Demander mon accord », « Décider pour moi », « Accès complet ». **Le défaut est le premier, comme chez Codex** : une demande qui ne dit rien de son mode est la plus prudente. Un automatisme, lui, prend « Accès complet » : personne ne le regarde, il n'attend rien et ne pose pas de question.
- **Le plan sort de la liste.** Comme chez Codex, ce n'est pas une question d'autorisation mais une façon de travailler : il se bascule par son propre bouton dans le composeur, et ne se règle plus sur l'assistant. Rien ne change en base : `authorization_mode` garde la valeur `plan` quand le bouton est actif.
- **`accept_edits` n'est plus proposé** mais reste accepté par le serveur, parce que des assistants et des demandes le portent déjà. L'éditeur d'assistant relit une valeur retirée comme « Décider pour moi » sans la modifier en silence, et le suivi d'une demande qui la porte l'affiche toujours par son nom.
- **La relecture** (`MissionApprovalReviewer`) prend la place de la personne pour les seules actions marquées sensibles, avec le modèle de la capacité ou celui déclaré dans `reviewer_model`. Elle reçoit la demande, les consignes de l'assistant et les paramètres de l'action — présentés comme des données sans autorité — et rend un accord ou un refus motivé, qui part au modèle comme un refus humain.

Trois garde-fous, aucun ne reposant sur la bonne volonté du modèle : une relecture qui échoue **refuse**, une réponse illisible **refuse**, et **trois refus d'affilée** effacent la relecture pour rendre la décision à la personne. Sans relecteur câblé, « Décider pour moi » redemande à la personne : le mode ne devient jamais un laissez-passer par accident. Le coût de la relecture est facturé avec la demande, refus compris.

**Prévenir avant le mur des crédits : oui, en pourcentage.** L'espace expose `credit_left_percent`, la part du cycle encore disponible, et le panneau l'affiche **seulement sous vingt pour cent**. Un pourcentage n'est pas un prix : il prévient sans mettre un montant devant quelqu'un qui ne sait pas ce que vaut un crédit. Des crédits achetés en plus repoussent le mur et tiennent le pourcentage en haut plutôt que de le faire dépasser cent ; sans abonnement, ou avec des crédits illimités, il n'y a pas de cycle et rien ne s'affiche.

Les trois décisions de la partie 4 sont donc tranchées et appliquées.

**L'écran de suivi devient « Automatismes » (15/09, option 2).** Il ne liste plus que ce qui part sans témoin : les automatismes et chacun de leurs lancements. Une demande née du chat reste dans sa conversation, et la liste des conversations le dit d'une marque « Demande d'agent », portée par un champ `agent_request` du résumé. La phrase d'accueil qui expliquait pourquoi on n'avait pas besoin de l'écran, la branche « ouvrir la conversation », l'état vide d'une page entière et le bouton « Nouvelle demande » disparaissent ; le menu dit « Automatismes ». Le sélecteur « Demande à répéter », lui, continue de puiser dans toutes les demandes de la personne, chat compris, via la liste complète (`GET /missions`) ; l'écran lit `GET /missions?unattended=1`.

Une conséquence assumée : supprimer une conversation qui portait une demande d'agent rend la trace de cette demande injoignable depuis un écran (elle reste en base, pour l'administration). Ses livrables, eux, sont des documents de la bibliothèque et y restent ; le modal de suppression le dit. C'est le comportement de Codex, où supprimer une session supprime son fil.

**Les automatismes n'ont plus de montants (15/09).** Le mandat devient un consentement daté : une demande précise, une échéance, une case. Chaque lancement puise dans la réserve de l'espace comme une demande du chat, avec la tranche calculée par le système et son extension automatique, et c'est l'alerte de réserve qui prévient. Les deux champs en crédits, le renouvellement d'enveloppe et la ligne « X crédits engagés sur Y » disparaissent ; « Renouveler le budget » devient « Prolonger l'autorisation ». Un mandat qui porte encore des montants reste borné comme avant : `MissionMandates` accepte les deux formes, et refuse un seul montant sur les deux. C'était le dernier endroit du produit où un utilisateur voyait un crédit.

**La mise en page prend celle de Codex et de Claude Code (16/09).** Le rail gauche porte les outils puis l'historique de l'écran : conversations du chat (épinglées, récentes, une marque pour les demandes d'agent), lancements des automatismes, transcriptions et autres outils, via un bloc `rail` capturé par `layouts/main.twig` et rendu par l'aside et le menu mobile. Le panneau droit (`#sidebar`) n'est plus un historique : dans le chat, c'est un panneau à plusieurs usages, un onglet à la fois — Livrables (les documents produits dans la conversation, lus par `GET /missions?conversation=`), Activité (le déroulé du fil d'agent courant, publié par `agent-thread.js` dans `Alpine.store('agentThreads')`), Sources (le dossier de travail), Automatismes (les déclencheurs, pause/reprise, « Répéter cette demande »). Il s'ouvre seul quand un travail d'agent démarre, et sur les livrables quand un document arrive pendant ce travail ; jamais au chargement d'une vieille conversation. Dans le fil, les étapes de l'agent se replient sous « Déroulé » ; les réponses restent dans le fil.

## Partie 4 bis — L'état des questions avant décision

1. **Trois modes ou cinq ?** Codex en montre trois à l'utilisateur et sort Plan du lot. Nos cinq viennent de Claude Code, que vous aviez explicitement demandé. Les deux tiennent ; il faut choisir la référence.
2. **« Auto » reste-t-il un drapeau posé par l'administrateur, ou devient-il un agent relecteur ?** La promesse de Codex est la seconde.
3. **Prévenir avant le mur des crédits, en pourcentage ?** Codex le fait en option et ne montre jamais de montant. Vous avez tranché « aucun montant » ; un pourcentage est une troisième voie.

---

## Ce que cet audit ne couvre pas

La revue de code et le diff par fichier (`/review`, vue de diff, commentaires en ligne sur les lignes modifiées) : Codex les a parce qu'il travaille sur du code. Avatawork produit des livrables bureautiques ; transposer une vue de diff n'aurait pas de sens. Écart assumé, non listé.

Les intégrations GitHub, GitLab, Linear et Slack de Codex Cloud : hors périmètre produit.
