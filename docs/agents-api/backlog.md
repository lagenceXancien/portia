# Backlog Agents API — 13 septembre 2026

## Conclusion

Le socle `src/AgentWork` fonctionne : activation du mode agent sur un assistant existant, utilisation depuis le chat habituel, proposition de budget avant lancement, mission durable après confirmation, suivi et validations dans la conversation, tentatives, crédits cumulés, reprise, Temporal, MCP, confidentialité et stockage privé, configurations versionnées et garde d'activation. **Il n'y a pas lieu de le reconstruire.**

**Les 26 points sont traités**, plus six trouvés en route (B19 à B24). Ce document en garde la trace : ce qui a été corrigé, ce qui a été décidé, et le peu qui reste ouvert — signalé comme tel, jamais coché à la légère.

Ce document listait ce qui restait à corriger avant la recette réelle. Les 26 points de l'audit ont été retracés un par un dans le code servi sur la branche `codex/recette-fiabilite-modules` : **22 étaient confirmés au mot près, 3 partiellement périmés, 1 déjà corrigé.** Le lot A1 à A4 a été corrigé depuis, avec ses régressions. Chaque point porte son constat avec la référence `fichier:ligne` qui l'établit, et une définition de terminé vérifiable — un code de retour, une valeur en base, un test nommé, un écran ouvert — et non une appréciation.

Les tailles S / M / L sont un ordre de grandeur relatif, pas un engagement. La production reste désactivée : aucune qualification fournisseur n'a été faite, aucun essai payant n'a été déclenché.

## Vue d'ensemble

| # | Point | Lot | État | Taille |
|---|---|---|---|---|
| A1 | Contrôler l'accès avant de restituer une mission déjà lancée | Sécurité | **Fait** | S |
| A2 | Une clé d'idempotence par geste, pas par contenu | Sécurité | **Fait** | S |
| A3 | Vérifier la connexion au moment où on l'enregistre | Sécurité | **Fait** | M |
| A4 | Une proposition périmée ne peut plus être confirmée | Sécurité | **Fait** | M |
| A5 | La portée de la configuration suit la visibilité de l'assistant | Sécurité | **Fait** | M |
| A6 | Reconstruire le contexte après une révocation | Sécurité | **Fait** | M |
| A7 | Supprimer une conversation qui porte une mission vivante | Sécurité | **Fait** | M |
| B8 | La base de connaissances de l'assistant, lue par l'agent | Parcours | **Fait** | L |
| B9 | Les fichiers de la demande visibles dans le fil | Parcours | **Fait** | M |
| B10 | Ajouter un document pendant une mission | Parcours | **Fait** | M |
| B11 | Dictée, régénération et relance | Parcours | **Fait** | M |
| B12 | Nettoyer les fichiers d'une proposition refusée | Parcours | **Fait** | S |
| B13 | Sélection d'extraits dans le chat | Parcours | **Fait** | L |
| B14 | Des demandes de validation lisibles | Parcours | **Fait** | M |
| B15 | Les sous-agents nommés dans le fil | Parcours | **Fait** | M |
| B16 | Les droits d'action dans la réponse | Parcours | **Fait** | S |
| B17 | Changer d'assistant pendant qu'une mission tourne | Parcours | **Fait** | S |
| B18 | Retirer le code mort de création de mission | Parcours | **Fait** | M |
| B19 | L'éditeur d'assistant reste muet quand le serveur refuse | Parcours | **Fait** | S |
| B20 | Extraire la transcription pour ouvrir la dictée au mode agent | Parcours | **Fait** | L |
| B21 | L'automatisme ne peut plus choisir ses documents | Parcours | **Fait** | L |
| B22 | Attacher un document à un assistant échoue | Parcours | **Fait** | M |
| B23 | Un document sans index se présente comme prêt à l'usage | Parcours | **Fait** | M |
| B24 | Une seconde copie de « ranger, transcrire, facturer » | Parcours | **Fait** | M |
| C19 | Le formulaire des capacités hors de la barre de titre | Administration | **Fait** | — |
| C20 | Libellés hérités de l'ancienne architecture | Administration | **Fait** | S |
| C21 | Reclasser les quatre rubriques restantes | Administration | **Fait** | M |
| C22 | Configurer le mode agent depuis le navigateur, dans les tests | Administration | **Fait** | M |
| C23 | Vérifier les écrans d'administration dans le navigateur | Administration | **Fait** | M |
| D24 | Les régressions qui manquent | Tests | **Fait** | L |
| D25 | La campagne complète, sur une seule empreinte | Tests | **Fait** | L |
| D26 | Réconcilier la documentation | Tests | **Fait** | S |

## Lot A — Sécurité et cohérence

Les sept seuls points capables de produire un dommage silencieux : un accès non contrôlé, un crédit annoncé mais non ajouté, une autorisation accordée puis refusée en production, une mission lancée sur une version que personne n'a confirmée.

### A1 — Contrôler l'accès avant de restituer une mission déjà lancée — **fait**

**Constat.** `src/AgentWork/Application/AgentConversations.php:209` retourne `store->get()`, filtré par espace de travail seulement. `MissionAccess::assert()` vérifie en plus propriétaire-ou-collaborateur et une décision `READ` sur la `MissionResource`. La route exige déjà l'édition de la conversation et le droit d'utiliser l'assistant (`AgentTurnApi.php:85`) : la portée réelle est donc un collègue à qui une conversation a été partagée, pas un inconnu. `MissionService::publicView()` expose la demande, les sources, les collaborateurs et les connexions.

**À faire.** Appeler `assert($mission, $workspace, $user, false, false)` dans la branche « running » avant de retourner la mission.

**Fermé par :**

- [x] Les deux branches de `start()` passent par `MissionAccess::assert()`.
- [x] Un membre de l'espace qui a l'édition de la conversation et le droit d'utiliser l'assistant, mais n'est ni propriétaire ni collaborateur, reçoit `404 mission_not_found` en rejouant la confirmation.
- [x] Le propriétaire qui rejoue la confirmation reçoit la même mission, sans qu'une seconde soit créée.
- [x] `AgentTurnGuardsTest` couvre les deux cas ; `tests/e2e/agent-assistant-chat.spec.ts` reste vert.

### A2 — Une clé d'idempotence par geste, pas par contenu — **fait**

**Constat.** `resources/assets/js/app/agent-thread.js:427` hache `[chemin, corps]`. Le serveur déduplique sur `mission_id:clé` sans expiration et renvoie la mission inchangée si la commande n'est plus `pending` (`MissionService.php:109`). Conséquence concrète : deux augmentations volontaires de 5 crédits ne portent le plafond qu'à 5, et l'interface annonce « Nouveau plafond confirmé. » La reprise, dont le corps est identique d'une fois sur l'autre, est touchée de la même façon. La collision entre deux utilisateurs est en revanche rejetée (`idempotency_payload_mismatch`, `MissionService.php:107`).

**À faire.** Générer la clé au clic, la conserver tant que la requête n'a pas abouti pour couvrir une reprise réseau, et n'annoncer le succès qu'après avoir constaté le changement dans la mission renvoyée.

**Fermé par :**

- [x] Deux augmentations volontaires de 5 crédits portent le plafond à 10 : la clé est tirée au clic, plus dérivée du contenu.
- [x] Un clic répété tant que le serveur n'a pas répondu garde la même clé ; une fois la réponse reçue, le geste suivant en obtient une neuve.
- [x] Deux reprises volontaires créent deux tentatives.
- [x] Le message de succès n'apparaît que si le plafond renvoyé a réellement changé ; sinon l'écran le dit.
- [x] `tests/js/agent-thread.test.js` couvre la clé, la reprise réseau et le plafond inchangé.

### A3 — Vérifier la connexion au moment où on l'enregistre — **fait**

**Constat.** `AssistantAgentMode::acceptConnections()` (`AssistantAgentMode.php:349`) ne vérifie que la présence de la paire connexion / délégation dans `ConnectionGrants::visible()`. `ConnectionGrants::resolve()` (`ConnectionGrants.php:70`) exige en plus l'égalité du modèle, celle de `action_slugs[$tool]` et l'appartenance de l'action à la délégation. L'écart n'apparaît donc qu'à l'exécution.

**À faire.** Extraire la règle de `resolve()` dans une méthode partagée et l'appeler des deux côtés.

**Fermé par :**

- [x] Une délégation dont le modèle diffère de la capacité publiée est refusée à l'enregistrement.
- [x] Une délégation qui ne porte pas l'action du tool est refusée à l'enregistrement.
- [x] La règle est écrite une seule fois — `ConnectionGrants::delegationCovers()` — et appelée depuis la configuration et depuis l'exécution.
- [x] Le message nomme le compte partagé et l'action, sans code technique.
- [x] `AgentAssistantModeTest` couvre chaque refus et le cas passant.

### A4 — Une proposition périmée ne peut plus être confirmée — **fait**

**Constat.** `start()` reconstruit la mission depuis le meta écrit à la proposition (`AgentConversations.php:226` : `configuration_id`, `prompt`, `sources`, `connections`, `credit_cap`), sans comparer avec `$assistant->getAgentMode()` courant. Modifier le budget, les actions ou la capacité pendant qu'une proposition attend ne l'invalide pas.

**À faire.** Comparer version, plafond, actions et connexions à la confirmation ; marquer la proposition périmée et demander un renvoi.

**Fermé par :**

- [x] Modifier le mode agent pendant qu'une proposition attend rend sa confirmation impossible ; le fil affiche « Proposition retirée » et dit quoi faire.
- [x] Aucune mission n'est créée dans ce cas.
- [x] L'état est écrit sur le message, donc il survit à un rechargement.
- [x] `AgentTurnGuardsTest` couvre le comparateur et le retrait ; vérifié aussi dans la session locale, plafond porté à 7 puis confirmation refusée.

### A5 — La portée de la configuration suit la visibilité de l'assistant — **fait**

**Constat.** `publish()` choisit la portée `workspace` seulement pour le propriétaire de l'espace, sinon `personal` (`AssistantAgentMode.php:268`), et `resolve()` refuse une configuration `personal` à tout autre (`MissionConfigurations.php:45`). Un assistant partagé créé par un membre est donc visible par ses collègues mais inutilisable en mode agent par eux.

**À faire.** Déduire la portée de la visibilité réelle de l'assistant, et republier à la bonne portée quand cette visibilité change.

**Fermé par :**

- [x] Un assistant visible par l'espace, créé par un membre, est utilisable en mode agent par un collègue.
- [x] Un assistant « Seulement moi » garde une configuration personnelle.
- [x] Un assistant retiré cesse de prêter sa configuration.
- [x] La portée publiée est désormais `assistant` : sa lisibilité suit la visibilité de l'assistant, pas la propriété de l'espace. Les versions `personal` et `workspace` déjà publiées continuent de fonctionner comme avant.
- [x] `AgentTurnGuardsTest` couvre les trois cas avec deux utilisateurs, sur fixtures isolées.

### A6 — Reconstruire le contexte après une révocation — **fait**

**Constat.** Le serveur sait le faire : `resume` exige `confirm_context` (`MissionService.php:217`) et `MissionAttempts.php:68` remet `context_revoked` à `false`. En face, `context_revoked` n'apparaît **nulle part** dans `agent-thread.js` ni `snippets/chat/agent-panel.twig` : le fil ne dit rien, et toutes les commandes autres que l'annulation échouent sur `new_session_required_after_revocation` (`MissionService.php:104`).

**À faire.** Exposer l'état et sa raison dans `publicView()`, les afficher dans le fil, et proposer au propriétaire de confirmer le contexte restant.

**Fermé par :**

- [x] Une mission arrêtée par un changement d'accès l'annonce dans le fil et nomme ce qui manque, avec le vocabulaire déjà utilisé par le suivi.
- [x] Le propriétaire relance depuis le fil sur le contexte restant : le bouton de reprise apparaît aussi pour une mission révoquée.
- [x] Une mission effacée à la demande de la personne ne propose jamais de reprise.
- [x] `agent-thread.test.js` couvre les trois états.
- [x] Vérifié dans la session locale : une mission dont une source est révoquée affiche « Accès à confirmer », nomme le document manquant et propose la reconstruction.

### A7 — Supprimer une conversation qui porte une mission vivante — **fait**

**Constat.** `src/Ai/Application/CommandHandlers/DeleteLibraryItemCommandHandler.php:29` supprime l'élément et ses fichiers sans aucune coordination avec `AgentWork`. La mission continue et facture ; ses fichiers peuvent disparaître sous elle.

**À faire.** Trancher — annuler la mission, ou la détacher et la garder dans le suivi — puis implémenter, et prévenir avant la suppression.

**Fermé par :**

- [x] La décision est écrite dans `assistant-agent-mode.md` : **arrêter, pas effacer**.
- [x] Supprimer la conversation demande l'arrêt de la mission ; la mission et ses livrables restent dans le suivi.
- [x] Une mission déjà terminée n'est pas touchée ; celle d'un autre membre non plus.
- [x] La modale de suppression annonce l'arrêt avant de confirmer.
- [x] `AgentTurnGuardsTest` couvre les trois cas contre le vrai `MissionService`.

## Lot B — Parcours utilisateur

Ce que le socle sait faire mais que la conversation ne propose pas encore, ou propose sans le tenir.

### B8 — La base de connaissances de l'assistant, lue par l'agent — **fait**

**Constat.** `AssistantAgentMode.php:213` publie `'sources' => []`. L'interface le dit honnêtement (`snippets/assistant-agent-mode.twig:68`) : seuls le dossier de travail et les pièces jointes de la demande arrivent jusqu'à l'agent. Le choix initial évitait deux défauts réels — l'assistant comme source provoquait `source_requires_specialized_reader`, et une modification d'instructions atteignait une mission en cours.

**À faire.** Publier les documents de l'assistant comme sources versionnées dans la définition, avec un lecteur capable de les ouvrir.

**Fermé par :**

- [x] Les documents de la base sont transmis à l'agent comme sources nommées une à une, et `read_document` sait les lire — c'est le lecteur du produit, celui qui sert déjà aux documents de bibliothèque.
- [x] Un lien de la base n'est pas suivi : aller le chercher serait une sortie réseau que personne n'a autorisée pour cette mission. Le refus le dit.
- [x] La base est figée au moment où la demande est proposée : un document ajouté ensuite n'entre pas dans un travail déjà accepté.
- [x] Un collègue à qui l'assistant est ouvert bénéficie de sa base sans en posséder les documents — c'est le droit d'utiliser l'assistant qui répond, et l'appartenance du document à cet assistant est revérifiée. Sans cette garde, A5 se serait cassé : les documents appartiennent à l'auteur de l'assistant, pas à ses collègues.
- [x] Le fil annonce combien de documents de la base seront utilisés, sans les confondre avec les pièces jointes de la demande.
- [x] La phrase d'avertissement de l'éditeur est remplacée par ce que le code fait vraiment (ferme aussi C20).
- [x] `AgentAssistantModeTest` couvre le figement et le plafond de 40 pièces ; `AgentTurnGuardsTest` couvre les trois cas d'accès à deux utilisateurs ; `KnowledgeBaseReadingTest` couvre la lecture réelle.
- [x] **Une régression que seul ce parcours pouvait montrer.** B8 ajoutait la base de connaissances à `sources`, et `MissionInputs::validate()` exige un environnement de fichiers hébergé pour toute source porteuse d'un fichier. La capacité que ce produit publie déclare `environment.type = none` : dès qu'un assistant avait un document, **aucune demande ne pouvait plus démarrer** — `422 file_environment_required` sur la confirmation du budget. Une pièce de la base ne monte jamais chez le fournisseur : `read_document` l'ouvre ici. Elle est donc exemptée de cette exigence, et n'est pas envoyée dans l'environnement.
- [x] **Le parcours complet est exercé depuis B22.** J'avais d'abord mis l'échec sur le compte de mes outils ; le banc donnait le même résultat. Une fois l'ingestion corrigée, `tests/e2e/agent-assistant-chat.spec.ts` attache un document depuis la fiche assistant, la mission le reçoit en source 0 et le fournisseur simulé exige que la lecture réussisse.

### B9 — Les fichiers de la demande visibles dans le fil — **fait**

**Constat.** Le message utilisateur est créé avec le seul texte (`AgentConversations.php:77`, `new Content($prompt)`) ; les fichiers partent vers `MissionUploads` et n'apparaissent jamais sous le message, contrairement au chat habituel.

**À faire.** Rattacher les fichiers au message comme le fait le chat classique.

**Fermé par :**

- [x] Les documents joints apparaissent sous la demande, avant et après rechargement, et restent affichés une fois le travail lancé.
- [x] Le fichier n'est pas stocké deux fois.
- [x] `agent-thread.test.js` et `AgentAssistantModeTest` couvrent l'affichage et la fermeture de la vue.
- [x] **Écart assumé par rapport à l'énoncé** : les pièces jointes ne sont pas rattachées au message. `MessageEntity::$files` est en cascade `remove` — accrocher le même `FileEntity` aurait fait disparaître le document de bibliothèque, et le fichier d'une mission en cours, à la suppression de la conversation. Le fil affiche donc le **nom** de chaque document, sans son identifiant, ce qui donne la même information sans lier la vie du fichier à celle du fil.

### B10 — Ajouter un document pendant une mission — **fait**

**Constat.** Refusé explicitement : `agent_documents_only_at_start`, 422, `AgentConversations.php:105`. Le refus est clair et documenté ; ce qui manque est la décision produit.

**À faire.** Trancher. Si l'ajout s'ouvre, le document passe le même contrôle d'accès que les autres et est annoncé dans le fil avant d'être utilisé.

**Fermé par :**

- [x] **Décision : non, et le refus l'explique.** Le plafond a été accepté sur un contexte défini ; l'élargir en cours de route ferait dépenser sur un périmètre que personne n'a confirmé — la même famille de problème que A4.
- [x] La décision est écrite dans `assistant-agent-mode.md`, avec ce qu'il faudrait pour rouvrir la porte : réadmettre le contexte élargi et redemander un accord sur le nouveau plafond.
- [x] Le message de refus dit quoi faire à la place : terminer cette demande, puis en démarrer une nouvelle avec les fichiers.

**Rouvert le 23/12/2026**, à la demande d'Yves (l'Agent de base au niveau de Claude Code) : un document s'ajoute au travail en cours, avec un message. Il passe le même contrôle d'accès que les autres et reste dans le plafond déjà accepté, qui ne bouge jamais sans accord. Claude seulement ; voir `docs/claude-managed-agents.md`.

### B11 — Dictée, régénération et relance — **fait**

**Constat.** La dictée est refusée (`src/Presentation/RequestHandlers/Api/Ai/MessageApi.php:205`). La régénération, qui envoie un parent sans demande, tombe sur la garde suivante et reçoit « Écrivez votre demande », qui n'explique rien puisque l'utilisateur n'a rien à écrire à ce moment-là.

**À faire.** Transcrire la dictée en demande écrite avant la proposition de budget, ou masquer ces commandes en mode agent plutôt que les refuser.

**Fermé par :**

- [x] La dictée et la régénération ne sont plus proposées en mode agent : elles sont masquées, pas refusées.
- [x] Les gardes serveur restent en place, en second rideau.
- [x] **Décision revue depuis** : la dictée **est** ouverte au mode agent (B20). Elle ne l'a pas été tout de suite parce que `processRecording()` réservait les crédits, écrivait dans le stockage privé et créait un `FileEntity` au milieu de `GenerateMessageCommandHandler` : la rejouer aurait facturé deux fois la même dictée. Une fois ce traitement extrait en service, l'ouvrir est devenu sûr. La régénération, elle, reste masquée.

### B12 — Nettoyer les fichiers d'une proposition refusée — **fait**

**Constat.** `decline()` et `supersede()` ne touchent qu'au meta du message. L'enregistrement `input_upload` et son fichier privé restent — et cela concerne bien le parcours du chat, puisque `AgentConversations.php:406` appelle `MissionUploads::upload()`.

**À faire.** Rattacher les fichiers préparés à la proposition, et les supprimer avec elle.

**Fermé par :**

- [x] Refuser ou remplacer une proposition reprend le document préparé et son fichier privé.
- [x] Un document qu'une mission utilise déjà n'est jamais repris ; le même fichier joint deux fois ne produit qu'un enregistrement, et ce que la demande suivante réutilise est conservé.
- [x] `AgentTurnGuardsTest` couvre le refus et le cas réutilisé.

### B13 — Sélection d'extraits dans le chat — **fait**

**Constat.** 28 occurrences d'`excerpt` dans `resources/assets/js/app/missions.js`, aucune dans `agent-thread.js` ni `agent-panel.twig`, alors que le serveur applique déjà la restriction « extrait uniquement ».

**À faire.** Trancher. Si la fonction est retenue, porter le parcours dans le fil ; sinon documenter la restriction et retirer l'écran historique.

**Fermé par :**

- [x] **Décision : le parcours n'est pas porté dans le chat.** Il demande des positions en caractères ; le porter aurait transporté cette difficulté au lieu de la résoudre.
- [x] L'écran historique qui le proposait n'était plus monté depuis que les demandes partent du chat : la décision ne retire rien qui fonctionnait.
- [x] La machinerie devenue inatteignable est retirée de `missions.js` — ce qui ferme aussi la dernière ligne de B18.
- [x] Le serveur garde sa restriction « extrait uniquement » et ses contrôles d'intégrité, couverts par `MissionExcerptsTest` — indépendants de toute interface. Les deux tests JavaScript qui couvraient l'interface partent avec elle.
- [x] **Limite assumée, écrite dans la documentation** : un document qui dépasse les limites d'entrée d'une mission n'a plus de remède dans le produit ; il faut le découper avant de le joindre. Un vrai remède serait une découpe assistée, pas un champ de positions.

### B14 — Des demandes de validation lisibles — **fait**

**Constat.** `agent-thread.js:144` affiche tout argument imbriqué en `JSON.stringify(value, null, 2)`, et le nom d'opération reste un identifiant technique dont on remplace les tirets bas par des espaces. Le compte et la destination sont en revanche déjà affichés quand le serveur les fournit.

**À faire.** Nommer l'action en langage métier, montrer le compte, la cible et un aperçu du résultat, et rendre les arguments avec un composant Avatawork.

**Fermé par :**

- [x] Aucun JSON n'est visible dans une demande de validation : les arguments imbriqués sont aplatis en lignes « intitulé : valeur », les listes jointes par des virgules, les valeurs vides omises.
- [x] L'action porte son nom métier, pris sur la version que la mission exécute — pas sur le catalogue courant, qui peut avoir changé.
- [x] Le compte et la cible restent affichés quand le serveur les fournit.
- [x] `agent-thread.test.js` couvre l'aplatissement et le repli sur le nom technique.

### B15 — Les sous-agents nommés dans le fil — **fait**

**Constat.** `answers()` ne filtre que sur le rôle (`agent-thread.js:133`). `subagent_id` voyage dans l'historique construit par `MissionsRequestHandler` et n'est jamais lu par le panneau : les résultats des sous-agents passent pour des réponses génériques, ou restent dans le repli technique.

**À faire.** Attribuer chaque réponse à son sous-agent dans le fil, avec sa contribution.

**Fermé par :**

- [x] Une réponse déléguée porte le nom de son sous-agent dans le fil, au-dessus de son texte.
- [x] Le détail technique reste dans le repli.
- [x] `agent-thread.test.js` couvre le nom connu, le sous-agent inconnu et l'absence de délégation.

### B16 — Les droits d'action dans la réponse — **fait**

**Constat.** `MissionService::publicView()` ne porte aucun indicateur de droit, alors que l'arrêt, la reprise et les décisions d'opération sont réservés au propriétaire (`MissionsRequestHandler.php:123`, `assert(..., ownerOnly: true)`). Un collaborateur voit les boutons et récolte un refus HTTP.

**À faire.** Exposer les droits dans la vue publique, et masquer ou désactiver ce que le lecteur ne peut pas faire.

**Fermé par :**

- [x] `publicView()` porte `can_steer` ; le fil masque l'arrêt, la reprise, le plafond, les autorisations et le partage à qui ne peut pas les exercer.
- [x] Un collaborateur lit à la place une phrase qui dit à qui appartiennent ces gestes.
- [x] Aucun refus HTTP n'est atteignable par un clic normal.
- [x] `agent-thread.test.js` couvre les deux lecteurs.

### B17 — Changer d'assistant pendant qu'une mission tourne — **fait**

**Constat.** `liveMission()` rend `null` dès que la version diffère (`AgentConversations.php:291`), et `supersede()` ne retire qu'une proposition en attente. Une nouvelle proposition apparaît donc dans la même conversation pendant que l'ancienne mission continue, et rien ne le dit.

**À faire.** Dire dans le fil que la mission précédente continue, et où la suivre.

**Fermé par :**

- [x] Une proposition née d'un changement de version annonce que la demande précédente continue, où la suivre, et que son budget est séparé.
- [x] La vue ne transporte qu'un identifiant de mission, pas de contenu.
- [x] `agent-thread.test.js` et `AgentAssistantModeTest` couvrent la présence et l'absence de ce cas.

### B18 — Retirer le code mort de création de mission — **fait**

**Constat.** L'état et les méthodes de création sont toujours dans `missions.js` — `createOpen`, `openCreate`, `newMission`, `create`, `closeCreate`, `chosenSources`, `sourcePickerOpen`, `step` — et `resources/views/snippets/missions/settings.twig` renvoie encore l'utilisateur vers un bouton « Nouvelle mission » qui n'existe plus dans le parcours.

**À faire.** Supprimer ce qui ne sert plus, réécrire le texte de l'automatisme, garder la page comme suivi.

**Fermé par :**

- [x] Le dialogue de création — `createOpen`, `openCreate`, `closeCreate`, `newMission`, `create()`, `resumeMode` — est retiré de `missions.js`. Aucun écran ne le montait plus.
- [x] Plus une seule occurrence de « Nouvelle mission » dans le produit ; le texte des automatismes renvoie vers le chat.
- [x] Le test qui couvrait `newMission()` est retiré avec le code qu'il couvrait.
- [x] La page reste un suivi fonctionnel ; Vitest vert.
- [x] La machinerie d'extraits est retirée avec la décision B13.
- [x] **Levé avec B21.** `definition()` et ses entrées orphelines — `assistantChoice`, `configurationId`, `connectionChoices`, `accepted`, `tools` — sont parties une fois décidé comment un automatisme se compose. Attendre était le bon ordre : ce formulaire cachait trois autres défauts, dont un déclenchement sur dossier que le serveur refusait systématiquement.

### B19 — L'éditeur d'assistant reste muet quand le serveur refuse — **fait**

**Constat.** `UpdateAssistantRequestHandler` renvoie une `ValidationException` sur le champ `agent` — donc un **400** — quand la configuration du mode agent est refusée. L'écran n'affiche rien : ni message, ni champ en erreur. Trouvé en corrigeant A5, où une republication échouait sans que rien ne le dise.

**À faire.** Afficher l'erreur du champ `agent` là où la personne vient de cliquer, avec le texte que `AssistantAgentMode::explain()` produit déjà.

**Fermé par :**

- [x] Un refus serveur affiche sa raison. Vérifié dans la session : une capacité inexistante renvoie « Choisissez une capacité d'exécution disponible pour votre espace. » au lieu du message générique.
- [x] Trouvé deux fois avant d'être corrigé : en A5, puis en C22 où il a coûté un run e2e de six minutes.

### B20 — Extraire la transcription pour ouvrir la dictée au mode agent — **fait**

**Constat.** La dictée était transcrite au milieu de `GenerateMessageCommandHandler::processRecording()`, qui réserve les crédits, écrit dans le stockage privé et crée le `FileEntity` dans la foulée. Le mode agent ne pouvait pas s'en servir sans rejouer la réservation — c'est-à-dire sans facturer deux fois la même dictée.

**Ce qui a été fait.** Le traitement vit dans `Ai\Application\Services\AudioTranscriptionService` (nommé `DictationService` jusqu'à B24) : ranger l'audio, le transcrire, le facturer une fois, rendre le texte et le fichier. Le chat y délègue ; le mode agent l'appelle **avant d'ouvrir le flux**, si bien qu'un échec est une réponse que le composeur montre à côté de l'audio, et non une erreur au milieu d'un flux déjà ouvert. La transcription devient la demande écrite, et le tour agent la traite comme n'importe quelle autre.

**Terminé quand :**

- [x] La transcription vit dans un service appelé par les deux chemins, avec une seule réservation de crédits.
- [x] Dicter une demande à un assistant en mode agent produit le texte, puis la proposition de budget habituelle.
- [x] Le bouton de dictée redevient visible en mode agent — vérifié dans la session locale, sur une conversation dont l'assistant est en mode agent. La régénération, elle, reste masquée : elle relancerait le travail sur le même argent.
- [x] L'enregistrement reste sous le message qui le porte, comme dans le chat habituel ; le coût de la transcription est celui du message, le budget de la mission reste à confirmer séparément.
- [x] Une transcription qui échoue **referme la génération** qu'elle avait ouverte. Sans cela, la conversation serait restée bloquée sur une génération qui n'a jamais commencé — défaut que ce déplacement introduisait.
- [x] `AudioTranscriptionServiceTest` vérifie, sur le vrai service de réservation, **une seule** réservation « dictation » réglée au succès, et libérée — audio effacé — à l'échec. Les deux ont été vus rouges en neutralisant le règlement et la libération.
- [x] `tests/e2e/agent-assistant-chat.spec.ts` dicte une demande dans la conversation de l'agent et vérifie que le budget est proposé sur le texte transcrit. Le banc n'a pas de fournisseur de transcription : il en reçoit un déterministe, gardé comme le fournisseur de messages voisin par l'environnement de test et un drapeau explicite.
- [x] **Limite assumée** : le micro lui-même n'est pas pilotable par un test. Le banc envoie l'enregistrement comme le composeur l'envoie ; c'est la session locale qui montre le bouton.
- [x] La seconde copie, dans l'application Réunions, a été fondue ensuite : **B24**.

### B21 — L'automatisme ne peut plus choisir ses documents — **fait**

**Constat.** Dans « Lancer une mission automatiquement », le bouton « Choisir l'assistant et les documents » mettait `optionsOpen` à vrai — et **aucun écran n'écoutait cette valeur** : le panneau qu'elle ouvrait appartenait au dialogue de création, retiré avec B18. Pire que rien : il refermait le panneau des réglages.

**Ce que la vérification a ajouté au constat.** Trois autres choses, sur le même écran, ne pouvaient pas fonctionner.

1. Un déclenchement « lorsqu'un document arrive » était **impossible** : `MissionTriggers::configure` exige que le dossier suivi figure dans les sources de la mission (`event_folder_must_be_selected`), et les sources étaient toujours vides.
2. Le sélecteur de dossier ne proposait **jamais rien** : il chargeait sa liste à la prise de focus du `<select>` natif, que le sélecteur habillé d'Avatawork remplace.
3. Le formulaire « Préparer un assistant réutilisable » promettait de reprendre « les documents et actions sélectionnés dans la préparation de mission », écran qui n'existe plus : il créait des brouillons vides. Et le champ « Travail à réaliser » de l'automatisme partageait `prompt` avec le composeur du suivi : écrire une précision dans l'un changeait l'autre.

**Décision.** Un automatisme **répète une demande déjà lancée**. Depuis B18, c'est le seul endroit où un travail, un assistant, des documents et des actions existent ensemble et ont été confirmés par la personne. On ne lui redemande donc pas de les recomposer : elle choisit la demande à répéter, l'écran montre l'assistant et les documents, et elle n'ajoute que le **quand** et les **limites**. Le formulaire d'assistant réutilisable tient sa matière de la même source.

**Terminé quand :**

- [x] Un automatisme porte les documents sur lesquels il travaillera : ceux de la demande répétée, affichés avant l'enregistrement, ou « Aucun document » quand elle n'en avait pas.
- [x] Un déclenchement sur dossier ajoute ce dossier aux documents de la demande, et le montre — au lieu d'être refusé par le serveur.
- [x] Les dossiers sont chargés avec les réglages, donc la liste en propose.
- [x] Plus aucun bouton de cet écran ne pilote une valeur que rien n'écoute : `optionsOpen`, `sourcePickerOpen`, `budgetOpen`, `assistantChoice`, `connectionChoices`, `accepted`, `step`, `chosenSources`, `notifyEmail` sont partis avec `definition()`, `chooseAssistant()`, `toggleSource()` et `sourceSelected()` — **ferme la dernière ligne de B18**.
- [x] La copie du formulaire de délégation restée dans `missions.js` part aussi : l'écran qui la montait n'existe plus, et le formulaire vivant est `agent-delegations.js`, dans « Outils connectés » (C23). La règle qu'elle protégeait — une délégation Microsoft passe par son rattachement, jamais par un identifiant de connexion — est **déplacée** sur le formulaire vivant, pas perdue.
- [x] L'intitulé d'une action vient de la capacité que la mission exécute, au lieu d'un champ de formulaire qui n'est plus rempli.
- [x] Les cases à cocher de cet écran utilisent la primitive Avatawork.
- [x] `missions.test.js` couvre la définition répétée, l'ajout du dossier suivi et l'assistant tiré d'une demande ; `agent-delegations.test.js` couvre la règle déplacée.
- [x] Vérifié dans la session locale : la demande choisie affiche son assistant et ses documents, et le dossier suivi apparaît dans cette ligne dès qu'on le choisit.
- [x] `tests/e2e/agent-assistant-chat.spec.ts` compose l'automatisme comme l'écran le fait — même objet au mandat et au déclencheur — et les deux sont acceptés. Sans cette égalité, chaque lancement échouerait sur l'empreinte du mandat.

### B22 — Attacher un document à un assistant échoue — **fait**

**Constat.** Reproduit sur le banc e2e, qui est neuf à chaque exécution et authentifié : `POST /api/assistants/{id}/dataset` avec un fichier texte répond `unexpected_error`. Par l'écran, c'est le même résultat autrement : la modale téléverse le fichier, mais la section « Base de connaissances » garde son état vide.

**Cause réelle, reproduite hors du banc.** Une base SQLite neuve, un fichier texte de deux lignes, la commande dispatchée directement : `CreateDataUnitCommandHandler` appelle le fournisseur d'embeddings avant d'enregistrer quoi que ce soit, OpenAI répond 401, et la méthode détruit le fichier qu'elle venait d'écrire avant de laisser remonter l'exception. `ApiException` n'est rattrapée par aucune branche de `ExceptionMiddleware` : elle tombe dans le `Throwable` final, d'où le 500 opaque. Un banc neuf n'a jamais de clé OpenAI — une installation neuve non plus.

**La piste de l'audit était fausse.** Les deux chemins ne se recouvrent pas : `Assistant\...\CreateDataUnitCommandHandler` délègue au moderne puis attache. Il n'y a qu'une ingestion.

**Ce qui a été corrigé.** L'index sémantique devient un confort de recherche, pas une condition d'entrée. Le document est écrit, titré et rangé ; si le fournisseur d'embeddings est absent ou en panne, l'échec est journalisé et le vecteur manque, rien de plus. La lecture d'une source par l'agent ouvre le fichier stocké (`MissionTools::read_document`), sans vecteur ; la recherche sémantique, elle, rend simplement zéro extrait (`SelectedSourceContextBuilder`). Ce que le document permettait reste possible.

**Terminé quand :**

- [x] La sortie serveur du banc est écrite dans `test-results/release-authenticated-server.log` : elle n'existait qu'en mémoire, et seulement jusqu'au démarrage.
- [x] L'exception réelle est capturée : `ApiException` « La clé API OpenAI est incorrecte », levée depuis `CreateDataUnitCommandHandler::getFileResourceEntity`. Reproduite sur une base isolée, hors du compte et des données de l'utilisateur.
- [x] Attacher un fichier depuis l'écran remplit la base de connaissances.
- [x] `tests/e2e/agent-assistant-chat.spec.ts` attache un document depuis la fiche assistant, puis vérifie que l'agent le lit : le fournisseur simulé réclame la source 0 et refuse un résultat d'outil en échec, ce qui ferme aussi le branchement non couvert de `MissionTools`.
- [x] `tests/Unit/Dataset/SourceIngestionTest.php` couvre les deux cas, et a été vu rouge en rendant l'échec d'index fatal à nouveau.
- [x] Le même défaut existait dans `DataUnitService` — même forme, autre appelant — et a été corrigé de la même manière.

### B23 — Un document sans index se présente comme prêt à l'usage — **fait**

**Constat.** Depuis B22, un document entre dans la base même quand le fournisseur d'embeddings refuse. La fiche assistant écrivait alors « Prêt à utiliser » sur un document que la recherche sémantique ne trouvera pas. L'agent le lit, le chat classique ne le retrouve pas : la phrase était vraie pour l'un et fausse pour l'autre.

**Ce qui a été fait.** L'état est **persisté**, pas déduit à l'affichage : `data_unit.indexed_at` dit quand l'indexation a abouti — vecteur écrit, ou rien à indexer. Le calculer à la volée aurait demandé de porter le magasin de vecteurs dans vingt-quatre points de construction de ressources, et n'aurait rien donné à réindexer plus tard.

**La reprise des lignes existantes n'est pas une supposition.** Jusqu'à B22, l'ingestion refusait de créer une source dont l'indexation avait échoué : toute ligne déjà présente a donc vu cette étape aboutir. C'est exactement ce que la migration écrit, et rien de plus.

**Terminé quand :**

- [x] Un document sans vecteur se distingue d'un document indexé — « Indexation à refaire » — sur la fiche assistant, l'écran Sources, le sélecteur de sources et le Writer, avant comme après rechargement.
- [x] Un document resté sans index peut être indexé plus tard sans être téléversé à nouveau : `POST /api/sources/{id}/index` relit le fichier déjà stocké. Le geste coûte des crédits, donc il est demandé ; une source déjà indexée n'est ni renvoyée au fournisseur ni facturée.
- [x] Son échec se voit. À l'entrée d'un document l'échec d'index est silencieux par choix (B22) ; ici la personne a demandé la reprise, donc elle reçoit `502 source_index_unavailable` et une phrase qui dit de réessayer. Le message du fournisseur reste au journal.
- [x] Le sélecteur de sources le dit **avant** qu'on choisisse une source pour la recherche, pas après.
- [x] Une seule écriture de l'index pour les trois entrées — `DataUnitIndexer` — au lieu des deux copies que B22 avait laissées.
- [x] `SourceIngestionTest` et `SourceReindexTest` couvrent l'entrée, la reprise, la reprise inutile et le refus du fournisseur ; trois d'entre eux ont été vus rouges en neutralisant la marque et la garde.
- [x] `tests/e2e/agent-assistant-chat.spec.ts` le vérifie sur le banc, qui n'a pas de fournisseur d'embeddings : le document entre, l'écran annonce « Indexation à refaire », la reprise est proposée et son refus s'affiche — et l'agent lit tout de même le document.
- [x] Les écrans d'administration disent le même état. La reprise n'y est pas offerte : elle dépenserait les crédits d'un espace de travail depuis l'extérieur.

### B24 — Une seconde copie de « ranger, transcrire, facturer » — **fait**

**Constat.** B20 a sorti la dictée du générateur de messages. `GenerateTranscriptionCommandHandler`, qui sert l'application Réunions, gardait sa propre copie des trois mêmes gestes — écrire l'audio, réserver, transcrire, régler, et tout défaire à l'échec — avec en plus un titre et une entité.

**Les deux copies avaient déjà divergé.** L'une écrivait sur le CDN avec une barre oblique de tête, l'autre sans ; Flysystem normalise, donc rien n'en a jamais souffert, mais c'est exactement la façon dont deux copies se séparent. Il n'en reste qu'une forme.

**Ce qui a été fait.** `AudioTranscriptionService` porte les deux entrées : `dictate()` pour le chat et le mode agent — modèle fixe, tarif optionnel — et `transcribe()` pour un appelant qui choisit son modèle, son dossier et l'intitulé de son opération. Elle rend un `StoredTranscription` : le texte, le coût, le fichier, et un `discard()` pour l'appelant dont **sa** suite échoue. Le handler Réunions passe de 204 à 143 lignes et ne garde que ce qui lui appartient.

**Terminé quand :**

- [x] Les deux chemins écrivent l'audio et le facturent au même endroit.
- [x] Le titre et l'entité de transcription restent une affaire de l'application Réunions.
- [x] Une transcription qui échoue laisse le même état des deux côtés : crédits libérés, audio effacé — c'est le service qui le fait, une fois.
- [x] Un titre qui échoue après une transcription réussie efface l'audio rangé pour lui, et libère la réservation du titre.
- [x] Chaque appelant garde son dossier (`chat/audio`, `transcriptions`) et l'intitulé de son opération : la facturation reste lisible poste par poste.
- [x] `AudioTranscriptionServiceTest` couvre les deux formes et la reprise par l'appelant ; **`TranscriptionHandlerTest` couvre le handler Réunions pour la première fois** — il n'avait aucun test. Les deux nouveaux cas ont été vus rouges en retirant le nettoyage.

## Lot C — Administration et libellés

Trois de ces cinq points ont bougé depuis l'audit : ce qui suit est l'état constaté aujourd'hui, pas celui du rapport.

### C19 — Le formulaire des capacités hors de la barre de titre — **fait**

**Constat.** Les sections agent vivaient dans `<div class="flex justify-between items-end">`, qui est une rangée : toute la page se dépliait à l'horizontale. Le défaut était réel et n'apparaissait qu'à l'écran.

**Fermé par :**

- [x] Sections déplacées après la barre de titre, `resources/views/templates/admin/settings/models.twig:48`.
- [x] Page rouverte dans la session administrateur : mise en page verticale, tableau au format Avatawork.
- [x] 2 820 tests PHP, 620 Vitest et 12 e2e verts sur ce même état.

### C20 — Libellés hérités de l'ancienne architecture — **fait**

**Constat.** « Missions > Assistants » a disparu. « Nouvelle mission » survit à un seul endroit, `snippets/missions/settings.twig`. La description contradictoire sur les documents de l'assistant n'a pas été retrouvée : la seule phrase du produit sur le sujet (`snippets/assistant-agent-mode.twig:68`) est exacte aujourd'hui.

**À faire.** Réécrire le texte de l'automatisme. Le passage contradictoire reste à désigner, ou à considérer comme déjà corrigé.

**Fermé par :**

- [x] Zéro occurrence de « Nouvelle mission » (fermé avec B18).
- [x] La phrase sur les documents de l'assistant décrit ce que le code fait, depuis B8.
- [x] « Missions > Assistants » avait déjà disparu avant l'audit.

### C21 — Reclasser les quatre rubriques restantes — **fait**

**Constat.** `/admin/settings/missions` ne porte plus que Exploitation, Composants, Confidentialité et Conservation : les capacités des assistants sont parties dans Modèles. Le mélange restant reste une question ouverte.

**À faire.** Confidentialité et Conservation vers les réglages de confidentialité, Composants avec les Modèles, Exploitation vers le tableau de bord ou son propre écran assumé.

**Fermé par :**

- [x] **Composants d'exécution** rejoint Modèles, avec les capacités et leur import : ce sont les parties exécutables d'une capacité, même famille.
- [x] **Constat qui change la consigne** : Avatawork n'a **pas** d'écran de confidentialité ni de conservation où ranger ces deux rubriques. En créer deux pour elles seules aurait dispersé davantage, pas moins. Elles restent donc sur l'écran spécialisé, et le chapô explique pourquoi.
- [x] **Exploitation** (supervision des exécutions, inspecteur, coffres) n'a pas d'équivalent natif : c'est ce qui justifie l'écran.
- [x] L'écran est renommé « Exploitation des agents » — le titre disait « Capacités des assistants » alors que les capacités étaient parties.
- [x] L'URL `admin/settings/missions` ne bouge pas : les anciens liens continuent de fonctionner.
- [x] Les deux écrans vérifiés dans la session administrateur.

### C22 — Configurer le mode agent depuis le navigateur, dans les tests — **fait**

**Constat.** `tests/e2e/agent-assistant-chat.spec.ts:45` crée l'assistant par `POST /api/assistants` puis ouvre le chat. Le formulaire du mode agent n'est jamais manipulé par un test.

**À faire.** Un scénario qui active le mode agent depuis la fiche assistant, l'enregistre, puis envoie la demande.

**Fermé par :**

- [x] Le scénario active le mode agent depuis la fiche assistant, dans le navigateur : bascule, action cochée, budget saisi, enregistrement.
- [x] Il ne prépare plus la configuration par API.
- [x] Un bouton non raccordé fait échouer le scénario : c'est exactement ce qui s'est produit au premier essai.
- [x] La case est ciblée par son contrôle, pas par un libellé qui dépend de la capacité publiée sur le banc.

### C23 — Vérifier les écrans d'administration dans le navigateur — **fait**

**Constat.** Capacités, délégations, coffres et politiques de confidentialité n'ont pas été ouverts et manipulés depuis leurs écrans authentifiés.

**À faire.** Les parcourir dans la session administrateur existante, sans créer de second compte.

**Fermé par :**

- [x] **Capacités et composants** : `/admin/settings/models`, ouvert et lu.
- [x] **Délégations** : `/app/account/connections`, formulaire manipulé, sélecteur de date confirmé.
- [x] **Confidentialité et conservation** : les deux rubriques chargent leurs règles et affichent les états réels (`retention_policy_required`).
- [x] **Coffres** : ils vivent dans l'inspecteur d'une mission, pas sur un écran à part — l'inspecteur s'ouvre et renvoie bien leurs sections. Vides ici : le fournisseur simulé n'en crée aucun.
- [x] Ce qui n'allait pas a été consigné, pas corrigé au passage : c'est B19, ouvert puis fermé.

## Lot D — Tests et documentation

Ce lot se ferme en dernier, sur un seul état du code : une campagne étalée sur plusieurs états ne prouve rien.

### D24 — Les régressions qui manquent — **fait**

**À faire.** Un test par défaut corrigé, écrit avant la correction et vu échouer.

**Fermé par :**

- [x] Restitution idempotente après changement d'accès (A1).
- [x] Deux actions identiques mais volontaires (A2).
- [x] Délégation hors capacité et hors action (A3) ; assistant partagé entre deux membres (A5).
- [x] Portée d'un assistant partagé, privé, retiré (A5).
- [x] Changement de version pendant une proposition (A4) ; demande précédente qui continue (B17).
- [x] Dossier de travail conservé dans la demande ; instructions conservées à la reprise (`OperationGatewayTest`).
- [x] Suppression d'une conversation active, terminée, ou appartenant à un autre (A7).
- [x] Documents préparés repris au refus, conservés si une mission les utilise (B12) ; refus d'ajout en cours de mission (B10).
- [x] Révocations pendant le suivi (A6).
- [x] Isolation entre espaces de travail sur la restitution d'une mission.
- [x] **Vu rouge d'abord, a posteriori et un par un.** Une fois le travail commité, chaque garde a été neutralisée puis son test relancé : A1, A4, A5, A7, B12 deviennent rouges. L'exercice a révélé trois tests qui couvraient la **règle** sans couvrir son **raccordement** — A3 et A7 passaient encore alors que leur point d'appel était retiré. Deux tests ont été ajoutés pour cela : `testSavingAnAssistantRefusesADelegationThatDoesNotCoverTheAction` passe par `configure()`, `testTheDeleteHandlerStopsTheWorkOfTheConversationItRemoves` passe par le vrai gestionnaire de suppression. Les deux deviennent rouges quand on retire l'appel.
- [x] **Le branchement de la lecture est couvert depuis B22.** Le lecteur l'était (`KnowledgeBaseReadingTest`), son point d'appel ne l'était pas : aucune fixture n'instancie `MissionTools`, qui demande onze collaborateurs. C'est le banc qui le traverse maintenant — le fournisseur simulé réclame `read_document` sur la source 0 et refuse un résultat d'outil en échec, donc la mission ne peut réussir que si la passerelle a réellement ouvert le document.

### D25 — La campagne complète, sur une seule empreinte — **fait**

**Fermé par :**

- [x] Totalité des tests PHP et JavaScript, verts.
- [x] PHPStan, compilation des assets, contrat OpenAPI (synchronisation idempotente, aucune dérive).
- [x] Découverte des migrations SQLite et MySQL, jusqu'à `Version46640`.
- [x] e2e `release-public` et `release-authenticated`, sur la même invocation.
- [x] Une seule empreinte d'arbre de travail par campagne. La dernière : 14 septembre 2026, branche `codex/recette-fiabilite-modules`, sur SQLite **et** sur MySQL.
- [x] Deux erreurs PHPStan subsistent dans `GenerateDocumentCommandHandler` : **antérieures à ce travail**, fichier non modifié, dernier commit `9e5eedf4`.
- [x] **Ma réserve était fausse, et sur les quatre points.** J'avais écrit que ces contrôles demandaient « des services que cette session n'a pas ». Je ne l'avais pas vérifié : MariaDB tourne sur cette machine, **Docker aussi**, et le binaire Temporal comme RoadRunner sont dans le dépôt (`var/temporal/cli/`, `.rr/`). Le dépôt porte même un rapport du 13 septembre où ces bancs avaient déjà tourné. Ce qui restait légitime était de les rejouer sur le code d'aujourd'hui : c'est fait.
- [x] **Transactions concurrentes de crédits et de mandats.** Deux fois : campagne complète sur MariaDB local (base `avatawork_test` isolée, créée puis supprimée) — 12 contrôles de crédits persistés et les deux courses de règlement, deux processus réels se disputant la même réservation, invariant de portefeuille vérifié ; puis `node scripts/qa-agents-mysql.mjs --authenticated` sur un MySQL jetable en conteneur, qui ajoute la **restauration conjointe** : 79 enregistrements AgentWork et l'empreinte d'un fichier privé.
- [x] **Temporal local avec redémarrage du worker.** `node scripts/qa-agents-temporal.mjs` : vrai serveur Temporal et vrai worker RoadRunner sur des ports libres, workflow démarré une fois, **second envoi refusé**, worker arrêté entre deux activités, mission restée durable, worker relancé, workflow repris jusqu'à `succeeded` et réglé dans son plafond (0,003 sur 0,1).
- [x] **Stockage S3 et restauration.** `node scripts/qa-agents-s3.mjs` sur un MinIO jetable (tmpfs, boucle locale, clés et seau tirés au hasard, conteneur détruit à la fin) : écriture, lecture et effacement par l'adaptateur, puis les 12 scénarios authentifiés avec le stockage privé **sur S3**, et sauvegarde, restauration et empreintes de 3 objets.
- [x] **Parcours authentifiés sur mobile.** Nouveau projet `release-authenticated-mobile` (Pixel 7) : le composeur du chat tient dans l'écran et reçoit sa réponse, la page ne défile pas latéralement, et le suivi des demandes — dont la barre latérale disparaît sous `xl` — s'ouvre par son repli mobile. Il passe **avant** les autres scénarios : ceux-ci dépensent le crédit de l'espace, et un refus de crédits ne dirait rien de l'écran.
- [x] Deux défauts du banc trouvés en écrivant ce parcours : le fournisseur déterministe ne répondait pas pour la capacité que le banc lui-même déclare en tête du catalogue de chat — toute demande envoyée **depuis l'écran** tombait donc sur un fournisseur absent, ce qu'aucun scénario ne voyait puisque tous passaient par l'API avec un modèle explicite.
- [x] **Ce que ces bancs ne disent pas** reste écrit dans `local-qualification-report` : aucun appel Agents API payant, aucune qualification de modèle, tarif, quota ou environnement du compte OpenAI, aucun compte Microsoft ou Composio réel, aucun VPS mesuré.

### D26 — Réconcilier la documentation — **fait**

**Constat.** `closure-status.md:7` dit déjà que le jalon est à réexaminer et que la production n'est pas qualifiée. Restent faux : les chiffres JavaScript — 78 fichiers et 607 tests, contre 80 et 620 aujourd'hui — et la ligne 53, « Il ne reste aucun développement planifié ».

**Fermé par :**

- [x] Les chiffres de `closure-status.md` correspondent à la campagne du 13 septembre et portent sa date — ils redevenaient faux en silence sans elle.
- [x] La ligne « il ne reste aucun développement planifié » renvoie au backlog au lieu de le contredire.
- [x] La décision de jalon dit que l'audit a été traité, et où en lire le détail.
- [x] `assistant-agent-mode.md` porte les trois décisions prises pendant ce travail (suppression d'une conversation, ajout de document en cours, extraits) et la limite assumée sur les documents trop volumineux.

## Ce qui reste ouvert

Rien, dans le périmètre de cet audit. Les 26 points et les six trouvés en route
sont fermés, chacun avec ce qui le prouve.

Ce qui reste hors de ce périmètre, et qui n'a pas bougé : la **qualification
réelle du fournisseur**. Aucun appel Agents API payant n'a été fait, aucun
modèle, tarif, quota, environnement ou webhook du compte OpenAI n'est déclaré
qualifié, aucun compte Microsoft ou Composio réel n'a servi, et la production
reste désactivée (`RuntimeProfile::admit`). Ces limites définissent la recette
réelle ; elles ne correspondent à aucun développement local manquant.

## Ordre proposé

Ce qui peut nuire en silence d'abord, ce qui se voit ensuite, ce qui se prouve en dernier.

1. **A1, A2, A3, A4** — quatre corrections courtes et indépendantes, une régression chacune. Rien d'autre n'a besoin d'attendre.
2. **A5, A6, A7** — les trois décisions de cohérence : portée, révocation, suppression. A7 demande un arbitrage avant du code.
3. **B16, B17, B12, B9** — ce que l'on répare en touchant peu : droits visibles, explication du changement de version, nettoyage, pièces jointes dans le fil.
4. **B14, B15, B11, B18** — la lisibilité du fil et le retrait du code mort.
5. **B8** — la base de connaissances, le seul gros morceau fonctionnel. Il rend C20 obligatoire.
6. **B10, B13** — deux décisions produit avant deux implémentations éventuelles.
7. **C20, C21, C22, C23** — administration, libellés, et les vérifications navigateur qui manquent.
8. **D24, D25, D26** — les régressions, la campagne sur une seule empreinte, puis la documentation remise d'équerre.

Une fois ce backlog fermé, il ne reste que la recette externe, qui ne dépend plus du code : OpenAI réel, Microsoft et Composio réels, VPS, mesures de charge, coûts, reprise et stockage de production.
