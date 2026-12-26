# Plan — fiabilité et expérience agentique du chat

Deux parties : la **reprise du 23 décembre 2026** (l'Agent de base au niveau de Claude Code), qui est le plan en cours, puis le plan du 25 septembre, gardé pour l'historique. Les faits du moteur Claude restent dans `claude-managed-agents.md`.

# Reprise du 23 décembre 2026 — l'Agent de base au niveau de Claude Code

## Objectif

L'Agent comprend une demande vague, choisit son chemin, utilise ses outils, vérifie son travail, se corrige et rend compte. Il est au centre : le Chat est l'endroit où on lui parle, la Routine est son agenda, le Processus est la méthode de l'équipe. Pas de module en plus, pas de reconstruction.

Lignes citées : version `578219cee` de `main`. Abréviations : AW = `src/AgentWork/Application`, AI = `src/AgentWork/Infrastructure/Anthropic`, CH = `src/AgentWork/Infrastructure/Chat`, JS = `resources/assets/js/app`, V = `resources/views/snippets`. État : ✔ déjà bon, ◐ en partie, ✗ absent, puis ✅ corrigé et testé (automatique), 🟢 essayé aussi dans la vraie application.

## Tableau des écarts

### A. Comprendre

| N° | Claude Code | Notre Agent aujourd'hui | Écart | Correction | Lot | État |
| --- | --- | --- | --- | --- | --- | --- |
| A1 | Un seul agent lit toute la discussion, décide et répond. | Le modèle du Chat écrit un « brief » pour l'Agent (`CH/CallAgentTool.php:64`). L'Agent choisi à la main ne vaut que pour un message, sauf dans un projet (`JS/chat.js:4979`). | Deux cerveaux ; au message suivant, l'Agent n'est plus là. | L'Agent reste dans la conversation jusqu'à ce que la personne rende la main au Chat ; il reçoit ses mots exacts. | 1, 2 | 🟢 |
| A2 | Aucun tri par mots-clés. | Une phrase du Chat qui « annonce » un Agent le lance (`AnnouncedHandover.php:16-34`) ; outils MCP choisis par mots (`Mcp/…/ToolBudget.php:132-175`) ; recherches réécrites (`WebSearch.php:531-588`). | Des règles décident à la place de l'agent. | L'annonce devient un bouton « Confier à… » ; un outil qui n'a pas tenu dans la demande se cherche au moment voulu (`Mcp/…/FindConnectorToolsTool.php`) ; la recherche web part telle quelle. | 2, 8 | ✅ |
| A3 | Un message court s'appuie sur le précédent. | Chaque message après un travail fini ouvre une session vide (`AW/ClaudeMissionRunner.php:112-155`, refus `create_new_mission_for_completed_work` `AW/MissionService.php:389`). Le contexte transmis ne contient pas les réponses de l'Agent (`AW/MissionPreparations.php:210-233`). | « Et en anglais ? » ne veut rien dire pour lui. | Une conversation = une session : le message suivant continue la même, avec son histoire, ses fichiers et son plan. | 1 | 🟢 |
| A4 | Le début d'une longue discussion est résumé sans perdre décisions, noms, montants, dates ; l'original reste consultable. | Résumé soigné (`ConversationCompactionService.php:44-76`), mais il ne lit que les 160 000 premiers caractères alors que tout est marqué résumé (`:488-491`, `:258`, `:325`). Pour l'Agent, le contexte est coupé par le début, donc le résumé disparaît d'abord (`MissionPreparations.php:233`, `MissionService.php:291`). L'historique cherchable ne porte que sur des résumés (`ChatHistory.php:161-217`). | Des informations se perdent en silence. | Résumé en plusieurs passages, jamais tronqué ; outil pour relire et chercher les messages d'origine ; la personne retrouve une conversation par ce qui s'y est dit. | 2 | ✅ |
| A5 | Toutes les pièces jointes sont lisibles. | Excel et PowerPoint refusés dans le Chat (`UploadPolicy.php:168-201`) alors que l'Agent les accepte (`AW/MissionUploads.php:26`). Une photo de plus de 750 ko fait échouer toute la demande (`AW/MissionInputs.php:47`). Seuls les fichiers du message courant sont transmis (`CH/AgentToolProvider.php:276-292`). | Des demandes simples échouent. | Mêmes formats partout ; grandes photos réduites par le serveur ; fichiers déjà donnés dans la conversation accessibles. | 2 | 🟢 |
| A6 | Il connaît l'état réel de ses travaux en cours. | Le Chat le sait (`AgentToolProvider.php:453-494`), pas l'Agent. | Il ignore les autres travaux de la conversation. | L'état des travaux est joint à la demande. | 2 | ✅ |
| A7 | Date et heure du poste de la personne. | Date du serveur, sans heure ni fuseau (`AI/SessionConfiguration.php:175`). | « Demain », « ce soir » peuvent être faux. | Date, heure et fuseau de la personne avec chaque demande. | 2 | 🟢 |
| A8 | Il suit un changement de sujet, une correction, « non, l'autre ». | Possible pendant un travail, bloqué dès qu'un accord ou une question attend (`ClaudeMissionRunner.php:262-268`, avant l'envoi des messages `:307`). | Le message attend, ou part au Chat. | Écrire répond toujours : à la question, ou à la place de l'accord demandé. | 1 | 🟢 |
| A9 | Les liens donnés s'ouvrent. | La conversation et les sources sont dans la consigne système (`SessionConfiguration.php:177-179`) ; or la lecture web n'ouvre que des adresses vues dans un message. | Un lien donné plus tôt est refusé. | Contexte et liens passent dans le message. | 2 | 🟢 |

### B. Agir

| N° | Claude Code | Notre Agent aujourd'hui | Écart | Correction | Lot | État |
| --- | --- | --- | --- | --- | --- | --- |
| B1 | Terminal, fichiers, recherche et lecture web toujours là. | Seulement si le profil de l'administration les coche (`AI/Profile.php:83-101`, base `client_base` `AW/AgentDefinitions.php:388`). | Capacités inégales d'un Agent à l'autre. | L'administration dit ce qui manque à la base des Agents et la complète d'un geste (`AW/AgentBase.php`) ; un Agent fait dans un espace suit la base à sa prochaine modification. | 5 | 🟢 |
| B2 | Crée de vrais fichiers Excel, Word, PowerPoint, PDF. | Compétences ajoutées fiche par fiche (`AW/AgentComposition.php:26`). | Un Agent neuf ne les a pas. | Les quatre compétences dans la base, ajoutées par le même geste. | 5 | 🟢 |
| B3 | Sous-agents et travail en parallèle. | Ancien format d'équipe (`SessionConfiguration.php:47`), aucun Agent de la recette ne s'en sert. | Tout est fait à la suite. | Format actuel : copies de l'Agent et aides qu'il définit lui-même, en même temps, budget commun. Laissés de côté : les « déroulés » (aucun ordre ne peut en arrêter un, donc ni Pause ni Arrêter ne tiendraient) et une aide économique par défaut (ses droits seraient figés à l'ouverture ; un administrateur peut en ajouter une). | 5 | 🟢 |
| B4 | Un modèle plus fort relit les choix difficiles. | Conseiller possible, jamais activé. | — | Conseiller Opus 5.6 dans la base, actif seulement quand l'Agent tourne sur un modèle moins fort. | 5 | 🟢 |
| B5 | Un vrai navigateur. | Le bac à sable contient déjà Chromium et Playwright ; aucune consigne n'en parle. | L'Agent ne sait pas qu'il l'a. | Le dire, le tester, et contrôler les pages à l'image. | 5 | 🟢 |
| B6 | Lit et modifie les données du projet. | Porte Portia avec les droits de la personne (`AW/MissionTools.php:180-200`, contrôles `AW/OperationGateway.php:105-139`). | Une longue réponse est coupée à 60 000 caractères, sans suite. | Lecture page par page (`page`), rien de perdu entre deux. | 5 | 🟢 |
| B7 | Chaque outil dit à quoi il sert, quand l'utiliser, quand s'en passer. | Descriptions inégales (`MissionTools.php:172-756`). | Mauvais choix d'outil possible. | Réécriture courte : but, quand, quand pas, limites. | 2 | 🟢 |
| B8 | Une méthode échoue : il lit l'erreur et essaie autrement. | Les refus reviennent avec leur raison ; rien ne lui dit d'essayer autrement. Le Chat, lui, cache la vraie erreur (`Anthropic/MessageService.php:500-512`). | Abandons trop rapides. | Consigne claire ; erreur réelle transmise. | 2, 8 | 🟢 |

### C. Mener un travail long

| N° | Claude Code | Notre Agent aujourd'hui | Écart | Correction | Lot | État |
| --- | --- | --- | --- | --- | --- | --- |
| C1 | On lui écrit pendant qu'il travaille, avec des fichiers. | Texte seul (`JS/chat.js:4794-4797`, `MissionService.php:374-405`). | Une pièce oubliée oblige à tout recommencer. | Pièces jointes ajoutées à la session en cours. | 1 | 🟢 |
| C2 | Échap l'interrompt, on lui dit autre chose, il repart. | Arrêt définitif seulement ; le bouton disparaît dès qu'on tape ou qu'un accord attend (`JS/chat.js:893-901`). | Ni interruption, ni pause, ni relance. | « Pause », « Reprendre », « Faire autrement » dans la même session ; Arrêter toujours visible. | 1 | 🟢 |
| C3 | Il réagit tout de suite. | Un passage toutes les 5, 10 ou 60 s (`Temporal/MissionActivity.php:50`) ; un message ou un accord ne réveille rien. | Temps morts. | Le geste de la personne déclenche le passage. | 1 | 🟢 |
| C4 | On voit ses vraies étapes et l'action en cours. | Une phrase dans le fil, les étapes dans le panneau ; texte en direct relevé un travail à la fois, par tranches de 15 s (`CollectMissionEventsCommand.php:18-30`). | À plusieurs, le direct se fige. | Étapes dans le fil ; direct relevé pour tous à la fois. | 3 | 🟢 |
| C5 | Gros travail : un plan, puis l'accord. Sinon il avance. | Le mode Plan existe ; accepter ouvre un nouveau travail (`JS/chat.js:567-576`). La liste d'étapes n'existe que dans un projet aux gestes cochés (`AW/MissionGestures.php:81-100`). | Le plan est relu par une session qui ne l'a pas écrit. | Plan dans tous les travaux, accepté ou corrigé dans la même session. | 3 | 🟢 |
| C6 | Une question seulement si la réponse change le résultat ; il reprend sans rien refaire. | Outil de question, réponse libre, « à vous de juger », même session (`MissionTools.php:756`, `OperationGateway.php:374`). | — | Garder ; tester la reprise. | 1 | 🟢 |
| C7 | Une coupure ne perd rien et ne rejoue rien. | Baux, clés uniques, réconciliation (`ClaudeMissionRunner.php:54-155`, `AI/Outbox.php`). Panne en plein travail jamais rejouée par un test côté Claude. | Preuve manquante. | Faux moteur Claude pour rejouer coupures et redémarrages gratuitement. | 1 | ✅ |

### D. Produire et corriger

| N° | Claude Code | Notre Agent aujourd'hui | Écart | Correction | Lot | État |
| --- | --- | --- | --- | --- | --- | --- |
| D1 | Une correction remplace le passage exact. | Le livrable est redéposé en entier (`MissionTools.php:558-572`). | Lent, coûteux, et des passages changent sans raison. | Remplacements précis appliqués par le serveur à la version actuelle. | 3 | 🟢 |
| D2 | Historique et retour en arrière. | Versions pour les textes d'un projet (`AW/MissionArtifacts.php:422`) ; hors projet, et pour Word, Excel, PowerPoint, PDF, un nouveau fichier à chaque fois (`:143-219`). | Des doublons au lieu de versions. | Même nom dans la même conversation = nouvelle version, avec retour. | 3 | 🟢 |
| D3 | Il ouvre et contrôle ses fichiers. | Seulement pour les films (`ClaudeMissionRunner.php:369-401`). | Un fichier abîmé peut partir. | Ouvrir, convertir en image, regarder, corriger avant de remettre. | 3 | 🟢 |
| D4 | Une relecture séparée renvoie les erreurs. | Possible par réglage (`outcome`), jamais actif. | — | Relecteur séparé quand un livrable est remis et que le budget le permet ; un texte écrit directement dans Portia compte comme livrable. | 3 | 🟢 |
| D5 | Il rend compte : résultat, hypothèses, reste à faire. | Texte et fichiers dans la conversation ; ni hypothèses, ni durée, ni coût ; aucun avis à la fin (`AW/MissionNotificationRequests.php:55`). | La personne doit deviner et surveiller. | Compte rendu court ; coût et durée ; avis de fin. | 3 | 🟢 |
| D6 | Arrêté, il remet l'utilisable et dit où il en est. | Un dernier tour n'existe que pour les Routines (`ClaudeMissionRunner.php:269-306`). | Au budget, un travail du Chat ne rend rien. | Dernier tour pour tous. | 3 | 🟢 |

### E. Se souvenir

| N° | Claude Code | Notre Agent aujourd'hui | Écart | Correction | Lot | État |
| --- | --- | --- | --- | --- | --- | --- |
| E1 | Mémoire durable, relue, visible, effaçable. | Le Chat en a une, visible et effaçable ; l'Agent ne la lit pas et a une réserve à part dont l'écran n'est plus accessible (`AW/AgentMemories.php:10-62`, `V/missions/agent-resources.twig`). | L'Agent oublie tout. | Une mémoire par Agent, séparée par personne, équipe et projet, au même endroit que celle du Chat (`AW/AgentRecall.php`). | 4 | 🟢 |
| E2 | Savoir-faire chargés à la demande. | Oui (`AW/SavoirFaire.php`) ; on ne peut pas en réserver un à un Agent. | — | Savoir-faire propres à un Agent (« Suivi par »). | 4 | ✅ |
| E3 | Rappels et tâches programmées depuis la discussion. | Routines oui, exécutées par l'Agent complet. Pas de rappel à une heure précise (`CH/ProjectFilesTool.php:57-63`). | « Rappelle-moi demain à 9 h » impossible. | Rappel à l'heure dite (avis, e-mail, conversation), depuis le Chat ou un Agent, listé et annulable dans Routines (`AW/AgentReminders.php`). | 6 | 🟢 |

### F. Parler

| N° | Claude Code | Notre Agent aujourd'hui | Écart | Correction | Lot | État |
| --- | --- | --- | --- | --- | --- | --- |
| F1 | Longueur et ton suivent la question ; réponse d'abord. | Ton « chaleureux » imposé et phrase de fin obligatoire (`MissionService.php:55-65`). | Formules répétées. | Consigne courte qui explique le but. | 2 | 🟢 |
| F2 | N'affirme que ce qui est confirmé ; dit ce qu'il n'a pas vérifié. | Règle de preuve présente (`SessionConfiguration.php:143-181`). | — | Garder, tester. | 2 | 🟢 |
| F3 | Peu de règles, pas de contradiction. | Règles empilées depuis septembre : `VOICE`, consigne système, règles du Chat (`AgentToolProvider.php:139-228`) ; deux règles de langue opposées dans le Chat (`PersonalizationBuilder.php:32`, `ToolCollection.php:720-722`). | Long, coûteux, parfois contradictoire. | Réécriture ; mesurer avant et après avec le banc de délégation. | 2 | 🟢 |

### G. Rester sûr

| N° | Claude Code | Notre Agent aujourd'hui | Écart | Correction | Lot | État |
| --- | --- | --- | --- | --- | --- | --- |
| G1 | Accord imposé par le système, contenu exact affiché, plusieurs accords à la fois, reprise après un non motivé. | Oui (`OperationGateway.php:105-139`, `:308-364`, `JS/agent-thread.js:668-687`). | Un collègue autorisé voit la carte mais ses clics ne font rien (`JS/chat.js:1178`, `:1188`). « Toujours » proposé même pour l'irréversible. | Corriger les deux. | 1, 7 | 🟢 |
| G2 | Pages, fichiers, e-mails : des informations, jamais des ordres. | Écrit dans la consigne, commandes jugées une à une ; aucun essai avec une fausse consigne. | Preuve manquante. | Tests avec page, fichier et e-mail piégés. | 7 | 🟢 |
| G3 | Aucun secret visible de l'agent. | Secrets au coffre (`AI/Resources.php`) ; aucun dans les consignes. | — | Test qui échoue si un secret apparaît. | 7 | ✅ |
| G4 | Cloisonnement entre clients. | Contrôlé à chaque accès et testé. | — | Étendre aux nouveautés (session, mémoire). | tous | ✅ |
| G5 | Arrêt d'urgence. | Réservé à l'administrateur de la plateforme. | La personne et le propriétaire de l'espace n'en ont pas. | « Tout arrêter » pour ses travaux ; pour l'espace, au propriétaire. | 7 | 🟢 |
| G6 | Budget et journal. | Budget par travail ; étapes visibles 7 jours dans un panneau. | Pas de journal lisible ni export. | Journal des actions de l'Agent. | 7 | 🟢 |
| G7 | Annuler ce qui a été fait. | Versions de documents et corbeille seulement. | — | « Annuler » sur les modifications réversibles. | 7 | 🟢 |

### H. Coûter juste

| N° | Claude Code | Notre Agent aujourd'hui | Écart | Correction | Lot | État |
| --- | --- | --- | --- | --- | --- | --- |
| H1 | Partie stable de la consigne et de l'histoire en cache. | Date, sources et conversation sont dans la consigne système (`SessionConfiguration.php:175-181`) : rien n'est réutilisé d'un travail à l'autre. Un Agent est recréé chez le fournisseur à chaque travail (`:48`). | On repaie la même consigne. | Consigne stable, contexte dans le message, Agent réutilisé ; la session continue garde son cache. | 1, 2 | 🟢 |
| H2 | Un modèle adapté à chaque usage. | Relecteur d'accords figé sur Sonnet 5.5 (`AW/MissionApprovalReviewer.php:29`) ; un seul modèle par travail. | — | Parties simples et relecture sur un modèle économique. | 5 | 🟢 |
| H3 | Coût visible. | Mesuré, presque jamais montré. | — | Coût par réponse et par travail, lisible. | 7 | 🟢 |
| H4 | — | Toute l'histoire de la session est relue avant chaque envoi (`AI/Outbox.php:25`). | De plus en plus lent avec une session longue. | Ne relire que la fin. | 1 | ✅ |

### I. Les quatre points validés

| N° | Point | Aujourd'hui | Correction | Lot | État |
| --- | --- | --- | --- | --- | --- |
| I1 | Une mémoire propre à chaque Agent, lisible, corrigeable, effaçable. | Voir E1. | Voir E1. | 4 | 🟢 |
| I2 | L'Agent est un membre de l'équipe : sa page, ses travaux, ses Routines, sa mémoire ; on lui confie une tâche. | Sa fiche de réglages seulement ; une tâche ne peut pas lui être attribuée. | Sa page `/app/agents/{id}`, et « Confier à un Agent » dans une tâche, avec un budget maximum. | 6 | 🟢 |
| I3 | Il prend des initiatives : proposer une Routine, passer la main. | Interdit (`MissionTools::writeRule`). | Il propose une Routine (rien avant « Activer ») ou confie un travail à un autre Agent (accord toujours demandé, un seul relais) (`AW/AgentInitiative.php`). | 6 | 🟢 |
| I4 | Il découpe un gros travail, avec un budget maximum. | Voir B3 ; le budget automatique n'avait que le solde de l'espace pour limite (une comparaison l'a vidé à l'essai du 25/12). | Voir B3 ; au-delà de trois fois son budget de départ, il demande (`MissionBilling::mustAsk`). | 5 | 🟢 |

### J. Ajoutés en lisant le code

| N° | Constat | Correction | Lot | État |
| --- | --- | --- | --- | --- |
| J1 | Aucun moteur Claude d'essai : rien ne se rejoue sans payer. | Faux moteur, utilisé par les tests. | 1 | ✅ |
| J2 | Un banc de demandes réelles, pour comparer deux versions (réussite, coût, durée). | Jeu de demandes et mesure. | 7 | 🟢 |
| J3 | Dans le Chat sans Agent : la réponse meurt si l'on ferme l'onglet (`Streamer.php:122-139`). | Réponse terminée par le serveur (`Streamer::streamToTheEnd`) ; la page rouverte la retrouve ; l'arrêt est dit au serveur (`POST /ai/conversations/{cid}/stop`). | 8 | 🟢 |
| J4 | Dans le Chat sans Agent : un seul accord à la fois, sans motif de refus (`Anthropic/MessageService.php:530-544`, `JS/connector-approval.js:67-79`). | Toutes les actions à valider d'un tour demandées ensemble, une décision et un motif chacune (`Tools/ParkedCalls.php`) ; une action coupée n'est jamais refaite. | 8 | 🟢 |
| J5 | Dans le Chat sans Agent : un second message pendant la réponse. | File d'attente (déjà codée par la PR 872). | 8 | 🟢 |
| J6 | Dans le Chat sans Agent : appels perdus à la limite de tours, texte perdu entre deux outils avec certains modèles (`Custom/MessageService.php:1212-1216`). | Un appel fait après la dernière étape reçoit « non exécuté », il ne disparaît plus. | 8 | ✅ |
| J7 | Dans le Chat sans Agent : le modèle ne voyait que deux photos par message, et d'un document joint seulement cinq passages sans nom. | Toutes les photos du dernier message qui en a ; document lu en entier, page après page, par son nom (`Tools/EmbeddingSearch.php`), même quand son indexation est en panne. | 8 | 🟢 |

## Capacités laissées de côté, et pourquoi

| Capacité | Raison |
| --- | --- |
| Déploiements programmés du fournisseur | Les Routines de Portia tiennent déjà l'heure, le budget, les accords et les droits du propriétaire. Deux agendas se contrediraient. |
| Bac à sable installé chez nous | Celui du fournisseur suffit ; le pont existe déjà si un client l'exige. |
| Dépôts GitHub montés dans la session | Portia n'est pas un outil de développement ; retiré le 27/09. À rouvrir si un client le demande. |
| Identité propre de l'Agent sur des services tiers | Il agit avec les comptes et les droits de la personne : c'est ce qui rend les accords et le journal lisibles. |
| Pilotage d'un ordinateur par captures d'écran | Le navigateur du bac à sable couvre le web ; les dossiers du poste passent par l'application compagnon. |
| Export technique des traces | Notre journal et notre suivi des coûts couvrent le besoin. |
| Nettoyage automatique de la mémoire par le fournisseur | Déjà codé, jamais utilisé ; à revoir une fois la mémoire du lot 4 en service. |

## Décisions d'architecture

1. **Une conversation, une session.** Chaque message reste un travail distinct (carte, coût, budget, étapes), mais il continue la session du travail précédent quand c'est le même Agent, la même personne et la même configuration. Sinon, nouvelle session avec le contexte complet.
2. **Écrire vaut réponse.** Pendant une question, le texte y répond ; pendant une demande d'accord, il la refuse avec ce motif. Rien ne s'exécute par surprise.
3. **Pause = interruption propre.** L'Agent s'arrête, garde tout, libère sa place. Écrire ou « Reprendre » le relance. « Arrêter » reste définitif.
4. **La consigne est stable, le contexte voyage dans le message.** Moins cher, et les liens s'ouvrent.
5. **Une seule mémoire, un seul écran.** Celle du Chat, étendue aux Agents.
6. **L'Agent par défaut du Chat est un réglage**, éteint au départ : son coût par réponse sera mesuré avant de décider.

## Lots, du plus utile au moins utile

| Lot | Contenu | Tests automatiques | Essais réels |
| --- | --- | --- | --- |
| 1. Une vraie conversation avec l'Agent | A1, A3, A8, C1, C2, C3, C6, C7, G1 (collègue), H4, J1 | Session continuée ou non, aucune action rejouée, message pendant un accord ou une question, pause et reprise, coupure en plein travail, coût compté une seule fois | Message court qui dépend du précédent ; correction ; refus puis reprise ; pause ; redémarrage du serveur |
| 2. Il comprend la demande | A1, A2, A4 à A7, A9, B7, B8, F1 à F3, H1 | Contexte complet, résumé sans perte, date et fuseau, grandes photos, Excel et PowerPoint | Demande vague ; changement de sujet ; plusieurs demandes ; longue discussion |
| 3. Il montre, vérifie, corrige et rend compte | C4, C5, D1 à D6 | Remplacement exact, conflit avec une modification de la personne, versions et retour, dernier tour au budget | Rapport corrigé deux fois ; fichier Excel ; budget atteint |
| 4. Il se souvient | E1, E2, I1 | Cloisonnement par personne, équipe, projet ; effacement | Préférence retenue le lendemain, puis effacée |
| 5. Toutes ses capacités | B1 à B6, H2, I4 | Droits et budget des aides, base incomplète signalée | Présentation, tableur, recherche en parallèle, page ouverte au navigateur, outil en panne |
| 6. Membre de l'équipe | E3, I2, I3 | Droits, budget, accord avant toute Routine | Tâche confiée ; Routine proposée ; rappel à l'heure |
| 7. Sûr et au juste coût | G1 (« Toujours »), G2, G3, G5 à G7, H3, J2 | Fausses consignes, secrets, arrêt général, annulation | Page piégée ; arrêt d'urgence ; banc avant et après |
| 8. Le Chat sans Agent | A2, B8, J3 à J6 | Réponse finie sans onglet, accords multiples | Fermer l'onglet, revenir, retrouver la réponse |

Chaque lot est terminé quand ses tests passent, que l'essai réel est fait sur ordinateur et sur téléphone, et que ce tableau est à jour. Un essai avec le faux moteur ne compte pas comme un essai réel.

**À demander à Yves avant :** commit, push, installation, dépense des essais réels, création de compte, suppression de données, action sur de vrais clients.

**Autre chantier en cours :** la PR 872 (lots 2 à 7 de l'audit du Chat) touche les mêmes écrans. Le serveur passe d'abord ; l'interface de chaque lot se branche sur cette version.

## Avancement

| Lot | Code | Tests automatiques | Essai réel |
| --- | --- | --- | --- |
| 1 | fait | faits ; relecture indépendante : dix défauts trouvés, tous corrigés | 🟢 24 et 25/12, ordinateur et téléphone |
| 2 | fait | faits | 🟢 24 et 25/12, ordinateur et téléphone |
| 3 | fait | faits | 🟢 facture Word corrigée, dossier Excel, budget atteint ; relecture séparée renvoyée une fois à l'Agent, qui a corrigé |
| 4 | fait | faits | 🟢 retenu, retrouvé, effacé, ordinateur et téléphone |
| 5 | fait | faits | 🟢 présentation, tableur, trois recherches en parallèle, page contrôlée au navigateur  ; outil en panne ; conseiller consulté ; tout arrêter et reprendre avec trois aides |
| 6 | fait | faits | 🟢 rappel à l’heure, Routine activée, tâche et travail confiés |
| 7 | fait : « Toujours » réservé au réversible, plan accepté, « Tout arrêter », journal et « Annuler », banc d’essai comparable | faits | 🟢 page piégée (ordinateur et téléphone), « Tout arrêter », journal, « Annuler », banc d'essai ; « Toujours » et le plan accepté restent testés automatiquement |
| 8 | fait | faits | 🟢 onglet fermé puis rouvert, contrat long et photos joints, plusieurs accords, second message pendant la réponse ; reste la recherche d'un outil relié parmi beaucoup |

**Contrôle final, 25 décembre 2026.** 768 fichiers de tests du serveur sur 770 rejoués (les deux autres comparent le catalogue des adresses, contrôlé par `sync-openapi-routes.php --check`) : restent en échec sept fichiers liés à Windows (liens symboliques, droits, scripts, durée). Tests de l'interface, base MySQL neuve puis ses tests, style et typage : bons. L'analyse de qualité (phpmd) demande de relever son seuil enregistré.

**Restent testés automatiquement seulement :** lignes ✅ du tableau (A2, A4, A6, E2, G3, G4, H4, J1, J6).

---

# Plan du 25 septembre 2026 (historique)

État au 25 septembre 2026. Ce document est un plan produit et technique issu d'un essai réel de Claude Code Desktop (espace Portia), de Claude Code Web et d'Avatawork local. Il ne valide pas encore les parcours d'erreur par une panne provoquée.

## Objectif

Permettre à une personne de parler naturellement dans un seul fil. Le chat répond directement aux questions, confie une action à un Agent lorsque c'est utile, rend son activité compréhensible, et permet de reprendre ou corriger le travail sans perdre le contexte. Les livrables doivent s'ouvrir, se modifier et se réutiliser depuis le fil et son Canvas dans le panneau droit. Les Studios restent des outils spécialisés selon le format.

## Observations datées

| Parcours | Observation | Conséquence |
| --- | --- | --- |
| Claude Code Desktop, Portia | Une demande en langage courant démarre dans le même fil. La première action est nommée, avec temps écoulé et activité des outils. Le composeur reste visible pendant le travail, puis la réponse structurée arrive dans le même fil. | L'utilisateur voit immédiatement que le système travaille et sur quoi. |
| Claude Code Web, dépôt Avatawork | Les phrases d'intention arrivent pendant l'exécution ; les appels d'outils sont résumés puis développables, avec sortie technique en second niveau. La réponse finale garde les liens vers les fichiers. | Le détail est disponible sans envahir la conversation. |
| Avatawork, chat simple | La réponse courte est correcte. Avant le premier texte, les états « Préparation de la réponse » puis « Connexion au modèle » s'affichent sous le nom AW - Chat. | Le chat sait déjà signaler l'attente, mais pas encore une activité suffisamment concrète. |
| Avatawork, passation automatique | Une demande de mini-rapport déclenche Rapports. AW - Chat annonce la passation et le brief apparaît. L'Agent est ensuite « attend son tour », puis « réfléchit ». Le panneau Suivi peut rester sur un squelette pendant cette phase. | La transition fonctionne techniquement, mais produit un temps mort perceptible. |
| Avatawork, précision pendant l'exécution | La précision a été mise en file. En cliquant « Envoyer maintenant » au moment où le premier Agent terminait, un toast « Transmis à l'Agent » est apparu et le même texte est devenu un nouveau message de chat ; ce dernier a lancé une seconde tâche Rapports. | La destination et l'effet d'un message sont ambigus lors du changement d'état. Le risque de double traitement doit être vérifié. |
| Avatawork, livraison | Un fichier Markdown a été déposé, puis une version 2 après la précision. Les liens et les versions apparaissent dans le fil et dans Suivi. | La continuité et la livraison existent ; il faut les rendre plus naturelles et éditables. |

La demande Portia était en lecture seule. Aucun parcours de panne, de reprise ou de livraison de fichier n'a été provoqué dans Claude Desktop ; la comparaison de ces points repose sur Avatawork et sur le code local.

## Priorités de réalisation

### P0 — Une transition sans trou et sans doublon

1. **Un état de tour unique, durable.** Modéliser le parcours `message reçu → chat répond / prépare une délégation → tâche acceptée → en file → active → attend une personne / reprend → livrée / échouée / arrêtée`. Chaque transition garde un identifiant de tour, de délégation et de message. Le navigateur peut reconstruire cet état après rechargement.
2. **Accusé immédiat de passation.** Dès que `call_agent` revient, afficher une ligne compacte « Je confie … à Rapports », puis « Préparation de l'espace », « En attente d'un créneau » ou l'action réelle. La carte et le panneau lisent la même source d'état ; le panneau ne montre pas seulement un squelette quand la tâche est en file.
3. **Acheminement atomique des précisions.** Au moment de l'envoi, réserver la destination (`agent actif`, `prochaine réponse du chat` ou `nouvelle tâche`) côté serveur avec clé d'idempotence. Si l'Agent se termine pendant l'envoi, répondre explicitement « Cette précision sera traitée dans le chat » et ne pas émettre un succès trompeur. Une précision ne doit jamais partir sur deux chemins.
4. **Reprise sûre après interruption.** Sur réseau coupé, rechargement, expiration de session ou création fournisseur incertaine, réconcilier avant de proposer un nouvel essai. Afficher ce qui est conservé (brief, étapes, fichiers, coûts) et une action de reprise adaptée ; ne jamais relancer silencieusement une action externe dont l'issue est inconnue.

**Critère P0 :** sur les scénarios de concurrence et de coupure, une demande produit au plus une tâche et chaque précision a une destination visible ; aucun livrable ni coût ne disparaît après rechargement.

### P1 — Un chat vivant pendant le travail

1. **Hiérarchie progressive de l'activité.** Dans le fil : une phrase courante sur l'action présente, un indicateur actif perceptible, le nom de l'Agent et l'attente éventuelle. Au second niveau : étapes regroupées et outils résumés. Au troisième : arguments, commandes et sorties techniques. Ne montrer du raisonnement interne que les résumés explicitement destinés à l'utilisateur.
2. **Libérer le composeur.** Distinguer clairement « Parler au chat », « Préciser le travail en cours » et « Ajouter à la file ». Préserver les pièces jointes et le brouillon. Une question ordinaire doit pouvoir recevoir une réponse pendant qu'un Agent travaille si elle n'interfère pas avec son contexte.
3. **Panneau Travail à la demande et synchronisé.** Le fil doit suffire pour comprendre l'état. Le panneau suit l'étape choisie, montre l'attente réelle et laisse revenir au direct. Son ouverture automatique doit être testée sur grand écran et mobile ; l'utilisateur peut fermer le panneau sans perdre l'état.
4. **Langage cohérent.** Le chat parle à la première personne, annonce les conséquences d'une délégation, puis raconte le résultat. Les libellés « Agent », « assistant », « tâche », « version » et « livrable » doivent désigner des choses stables.

**Critère P1 :** dans une séance observée, une personne peut dire en moins de quelques secondes qui travaille, ce qu'il fait, si une action est attendue et où ira son prochain message, sans ouvrir le panneau.

### P2 — Des livrables utilisables dans les surfaces existantes

1. **Contrat de livrable typé.** Chaque sortie déclare format, version, origine, source et opérations permises. L'affichage dans le chat choisit automatiquement une vignette, un aperçu, un éditeur ou un lien vers la surface adaptée.
2. **Canvas du chat pour les textes.** Un rapport ou brouillon produit par Agent doit s'ouvrir dans le panneau droit depuis sa carte ; une demande « corrige ce passage » cible la version active et montre le changement avant l'enregistrement. La version précédente reste accessible.
3. **Canvas du chat pour les médias.** Une image ou vidéo livrée propose un aperçu dans le même panneau droit. Le Studio correspondant reste accessible pour les opérations spécialisées, avec un retour vers la conversation. Le transfert explicite préserve les contrôles d'accès et n'envoie pas d'URL fournisseur ou de contexte privé inutile.
4. **Suite de conversation informée.** Le chat reçoit le résumé du travail et les identifiants des versions, afin que « améliore le rapport » ou « utilise cette image » désigne le bon objet sans redemander son emplacement.

**Critère P2 :** à partir d'un livrable dans le chat, l'utilisateur peut l'ouvrir, le modifier et revenir au fil ; la version et l'emplacement sont reconnaissables à chaque étape.

## Points d'ancrage dans le code

- `src/AgentWork/Infrastructure/Chat/AgentToolProvider.php` : décision de délégation, brief, création de proposition et lancement. Vérifier les temps et états entre `call_agent`, `MissionPreparations` et la première activité du fournisseur.
- `resources/assets/js/app/chat.js` : état de génération, file locale, `sendQueuedNow`, `flushQueue`, suivi automatique et dépôt du message. Le changement de destination lors de la fin de tâche doit être rendu atomique.
- `resources/assets/js/app/agent-thread.js` : projection de la mission dans le message, activité, erreurs, reprise et flux d'événements. Faire converger les états affichés avec ceux du serveur.
- `resources/assets/js/app/agent-message.js` et `resources/views/snippets/chat/side-panel.twig` : présentation des étapes, outils, fichiers et panneau Suivi.
- `resources/assets/js/app/chat-handoff.js` : transfert d'un composeur hébergé vers le chat. Vérifier les tickets consommés lors de coupures ou de retour arrière.
- `src/AgentWork/Application/MissionRunner.php`, `MissionRecovery.php` et `MissionService.php` : réconciliation, idempotence et reprise côté moteur.
- `resources/assets/js/app/canvas.js` et `resources/views/snippets/canvas.twig` : Canvas du panneau droit ; `visual-studio.jsx` et les passerelles Studios : outils spécialisés accessibles depuis le fil.

## Recette à exécuter par lot

1. Conversation simple → délégation automatique → premier état visible → action détaillée → livrable → question de suite.
2. Précision envoyée avant, pendant et juste après la transition `running → succeeded` ; un seul effet et une destination exacte à chaque fois.
3. Rechargement à chaque étape, perte puis retour du réseau, session fournisseur créée tardivement, événements dupliqués ou reçus dans le désordre.
4. Question, approbation, budget atteint, accès révoqué, erreur d'outil récupérable, erreur définitive, arrêt demandé.
5. Fichier texte, image ou vidéo dans le Canvas du panneau droit ; nouvelle version du texte et retour au chat, sur bureau et mobile. Vérifier ensuite le passage au Studio spécialisé.

Instrumenter au minimum le délai `envoi → accusé`, `passation → premier état utile`, le pourcentage de temps en état muet, les reprises réussies, les doubles créations, les messages mal acheminés et le taux de livrables effectivement ouverts ou modifiés.

## Ordre conseillé

Traiter P0 et son banc de scénarios de concurrence en premier. Ensuite réaliser P1 sur le même modèle d'état. Enfin brancher le Canvas du chat et les Studios via le contrat de livrable P2. Une recette utilisateur courte après chaque lot doit vérifier la fluidité perçue, en complément des tests techniques.

## Avancement du premier lot

- **P0 partiel :** le serveur relit l'état de la mission dans la transaction qui reçoit une précision et refuse une mission achevée. Une précision déjà acceptée avec la même clé reste reconnue même après la fin de la mission. La file du navigateur verrouille un envoi en cours, conserve les messages après rechargement et ne rejoue pas automatiquement une réponse réseau incertaine. Une clé d'idempotence d'un geste incertain survit au rechargement de l'onglet, indexée par l'empreinte de la demande. Si la réponse HTTP disparaît, le client consulte le reçu durable de la commande ; le suivi relit aussi ces reçus après rechargement et pendant ses rafraîchissements. Les tests couvrent la course `running → succeeded`, le rejeu et ces reçus.
- **P1 partiel :** le composeur propose explicitement Chat, précision à l'Agent ou envoi après le travail. Une réponse du chat peut commencer pendant une tâche Agent ; son bouton d'arrêt ne coupe plus cette tâche. Le panneau Suivi affiche l'état réel de l'attente au lieu d'un squelette.
- **P2 partiel, état initial :** les nouveaux fichiers `.md` et `.txt` UTF-8 de 2 Mio ou moins ont été conservés comme originaux téléchargeables et reliés à l'éditeur séparé. Les images et vidéos ont été reliées au Studio visuel ou au Studio spécialisé. Cette interprétation du « canva » a ensuite été corrigée dans la section de rectification ci-dessous.

Restent à réaliser : contrat de livrable et versions unifiés, retour explicite des Studios spécialisés au fil et recette de pannes et de reprise sur une mission réelle. La compilation, les tests ciblés, le contrôle visuel du composeur et l'ouverture d'une image de Bibliothèque dans Canva avec bouton d'ajout et retour au chat ont été exécutés ; l'ajout effectif au canva et les parcours restants ne sont pas encore validés de bout en bout.

## Avancement du deuxième lot

- **Versions et contrat :** les nouveaux fichiers capturés, déposés en texte ou remis depuis les générations Image/Vidéo portent `format`, `version`, `lineage_id`, `previous_artifact_id` et `source_item_id`. Une version augmente seulement quand la mission a reçu comme source un livrable de même nom ; deux travaux sans lien gardent chacun leur propre lignée. L'API de lecture des livrables ajoute leur mission d'origine et les opérations autorisées après contrôle d'accès. Le chat transmet maintenant les identifiants des livrables au tour suivant. Les anciennes pièces, sans provenance persistée, ne reçoivent pas un numéro de version inventé.
- **Édition et navigation :** les dépôts Markdown et TXT par l'outil `deposit_deliverable` ont été reliés à l'éditeur séparé ; leur original reste téléchargeable. Les cartes indiquent le format et la version disponibles, et le panneau Livrables relie à la version précédente lorsqu'elle est accessible. Les Studios Image et Vidéo ont un retour explicite au chat d'origine. Le badge de fin de tâche ouvre le travail dans le panneau Suivi sans appeler « version » le rang de la mission. Le raccordement ultérieur au Canvas du chat est décrit ci-dessous.
- **Recette réelle :** les deux Studios ont montré le lien de retour. Un projet distinct, « Recette agentique 2026-09-25 » (`01a0d9b1-d8df-7241-8dff-3c7aac6aa4c3`), a reçu l'image de Bibliothèque `01a0cd0a-889c-725a-832a-b8e1c79f4699` comme nœud « Image source » ; le nœud est resté visible après rechargement. Aucune génération payante n'a été lancée.
- **Mesure :** l'observabilité agrégée publie le délai moyen entre une mission du chat et le premier item d'Agent sur 24 heures, ainsi que le nombre de précisions rejetées sur cette période. Les tests vérifient qu'aucun contenu privé n'est exporté avec ces mesures.

Restent ouverts : valider sur une mission réelle la coupure réseau, la reprise fournisseur et l'acheminement aux frontières d'état sans consommer de crédits non prévus ; mesurer aussi l'accusé de passation, le temps muet et l'ouverture effective des livrables ; tester la fluidité complète sur mobile. Les anciennes pièces ne sont pas migrées vers le nouveau contrat de versions.

## Rectification : « canva » désigne le Canvas du chat

Le panneau Canvas à droite du chat est la surface demandée. Les livrables Agent ne proposent plus de lien vers le Studio visuel : l'ouverture principale reste dans le Canvas du chat et les actions spécialisées mènent au Studio Image ou Vidéo.

- Les nouveaux livrables Agent Markdown et TXT sont copiés dans un document Canvas de la même conversation, avec accès à son historique de versions. Le fichier original reste téléchargeable. Les anciens fichiers texte sont importés dans ce Canvas à leur première ouverture.
- Les cartes du fil et le panneau Livrables ouvrent ce document dans le panneau droit. Les images et vidéos y ouvrent un aperçu dans ce même panneau ; les Studios Image et Vidéo restent des actions distinctes. L'opération d'API `chat_canvas` désigne ce panneau, sans ambiguïté avec le Studio visuel.
- Une modification enregistrée dans le Canvas est la version utilisée comme source lorsque l'utilisateur demande à l'Agent de poursuivre le travail. Les autorisations de la conversation, du livrable et du document sont vérifiées avant l'import et l'ouverture.

La validation automatisée couvre la création, la réouverture, la version, l'utilisation comme source et l'aperçu média. La recette visuelle du clic dans une session réelle reste à refaire après reconnexion à Avatawork : la session navigateur a expiré pendant cette vérification.

## Lot suivant — interruptions et destination des messages

- Une précision envoyée à l'Agent reçoit un identifiant de mission et une clé d'idempotence conservés avec son texte dans la file locale. Après coupure ou rechargement, l'action « Vérifier l'envoi » reprend **la même commande** ; elle ne transforme pas silencieusement ce message en nouvelle demande de chat.
- Les précisions lancées directement depuis le composeur utilisent aussi cette file durable. Si l'Agent a terminé avant de les accepter, le texte revient dans le composeur du chat. Les entrées dont la réponse est incertaine restent visibles et ne peuvent pas être effacées par l'action « Vider la file » avant clarification.
- Un message programmé « Après le travail » reste dans la file pendant son envoi au chat, avec la clé du tour conservée. S'il faut vérifier l'envoi après rechargement, le même tour est repris ; le texte n'apparaît pas à la fois comme brouillon et comme message en attente.
- Pour la création d'une session fournisseur, un 429 explicite permet un nouvel essai après vérification. Une coupure ou un HTTP 5xx reste en réconciliation : une liste de sessions vide ne suffit plus à déclencher une deuxième session potentiellement facturée. Le chat explique que le démarrage doit être vérifié.
- Si l'utilisateur demande l'arrêt ou si le délai expire pendant cette réconciliation, la mission ne se déclare pas annulée avant d'avoir identifié la session distante. Cela évite d'ouvrir une nouvelle tentative alors que l'ancienne pourrait encore agir.

Les tests automatisés couvrent l'acceptation tardive, le rejet après fin de mission, le rechargement avec réponse perdue, le maintien des clés Agent et chat au nouvel essai, le 429 et les réponses ambiguës. Il reste à simuler ces coupures dans une session Avatawork authentifiée et à vérifier visuellement les libellés de destination.

## Lot suivant — attente lisible

- Le chat et la carte de travail décrivent maintenant le même état : en attente d'un créneau, connexion au fournisseur, vérification d'un démarrage incertain, préparation de l'espace, session prête en attente de la première activité, action en cours ou poursuite sans nouvel événement. Une action terminée ne reste plus affichée comme action actuelle.
- Le chronomètre du travail reste visible ; après 20 secondes sans nouvelle activité enregistrée, le chat indique l'âge de la dernière activité. La carte n'utilise plus « réfléchit » comme explication générique pendant la connexion ou l'attente.
- Les métriques agrégées sur 24 heures distinguent le délai moyen jusqu'à la session fournisseur prête et jusqu'au premier item de l'Agent. Elles comptent les travaux sans premier item après 15 secondes et les travaux actifs sans progrès enregistré depuis 30 secondes. Aucun prompt, identifiant de personne ou nom de fichier n'est exporté.

Reste à vérifier sur une session authentifiée le rendu pendant une vraie file d'attente et une longue action fournisseur ; les seuils de 15, 20 et 30 secondes pourront ensuite être ajustés selon les mesures observées.

## Lot suivant — mobile et retour au fil

- Sur téléphone, le panneau Travail et le Canvas du chat occupent toute la largeur de l'écran. Le Canvas réorganise sa barre d'actions sur deux lignes lorsque la place manque ; sa fermeture ramène au fil.
- Les Studios Image, Vidéo et visuel affichent un lien de retour vers la conversation d'origine avec une cible tactile d'au moins 44 px. Dans le Studio visuel, ce lien est placé avant les commandes du projet.
- Le scénario mobile authentifié vérifie l'absence de débordement du chat, l'ouverture et la fermeture du panneau Travail, la largeur du panneau, puis un aller-retour entre le fil et les trois Studios.

Sur Chrome à 390 × 844 px, le panneau Travail a été vu sur toute la largeur après rechargement. Les liens « Retour au chat » du Studio visuel, d'Image et de Vidéo ont chacun ramené à la même conversation. Le fil authentifié `01a0d8e6-231a-70d3-a032-b0cf52691c0a` contient deux livrables Markdown Agent. Le premier clic sur un ancien livrable renvoyait HTTP 500 parce que le cache de routes n'avait pas été reconstruit après l'ajout de la route POST `/api/missions/{missionId}/artifacts/{artifactId}/canvas`. `php bin/console app:cache:warm` a réenregistré cette route. Après actualisation du fil, le premier clic a importé le rapport, affiché son contenu dans le Canvas sur mobile et la fermeture du panneau a ramené à la même conversation. La version actualisée s'est aussi ouverte dans le Canvas. Le scénario Playwright authentifié reste prêt pour la prochaine exécution du banc de recette.
