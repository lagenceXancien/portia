# Claude Managed Agents dans Avatawork

## Une conversation avec l'Agent — décembre 2026

Ce que fait le moteur Claude entre le message de la personne et la réponse. Vérifié par un moteur simulé (`tests/Support/FakeClaude.php`, banc `tests/Support/AgentBench.php`) qui rejoue coupures, redémarrages et gestes à chaque requête d'un travail ; l'état des essais réels est tenu dans [le plan](plan-fiabilite-experience-agentique-2026-09-25.md).

- **Une conversation, une session** (`Anthropic/SessionContinuation`). Chaque demande garde son travail, sa carte, son plafond et son coût, mais reprend la session du travail précédent du même Agent : son histoire, ses fichiers, ses collaborateurs. Le coût d'un travail est ce que la session a dépensé depuis qu'il l'a reprise. Une session neuve s'ouvre si l'Agent a changé (modèle, consignes, compétences, équipe), si le cercle des personnes ou le projet a changé (un projet rattaché à la conversation en ouvre donc une), si un document d'un travail précédent n'est plus ouvert à la personne, si le modèle avait refusé la dernière demande, si le moteur l'a effacée, ou si elle a plus de 29 jours (le bac à sable n'est gardé que 30 jours). Un travail est retrouvé par sa conversation (`MissionStore::ofConversation`), même si celle-ci a perdu sa trace. Après « Arrêter », la demande suivante attend que la session soit libre, une minute au plus, et l'Agent sait que le travail précédent a été arrêté. Avec une passerelle `mcp_url`, chaque travail garde sa propre session.
- **Consignes fixes, contexte dans le message** (`MissionContext`). Les consignes de l'Agent ne changent pas pendant la session, ce qui les garde en cache. La date, le mode, la liste des documents, la page ouverte, les outils reliés à remettre en marche et ce qui s'est dit sans lui arrivent dans un bloc `<contexte>` en tête du message, seulement quand ils changent.
- **La demande mot pour mot.** L'Agent reçoit le message de la personne tel quel, et à côté ce que le Chat a compris, ses questions et leurs réponses, les fichiers donnés plus tôt, les réglages du Studio, l'heure du poste. Une phrase du Chat qui annonce un Agent ne lance rien : un bouton le propose, et le clic transmet la demande d'origine, pas le texte du bouton (`AnnouncedHandover`).
- **Qui voit, qui écrit** (`MissionAccess`). Une personne à qui un travail est partagé le suit toujours ; elle n'écrit à son Agent que s'il ne sait rien qu'elle n'ait le droit de lire (`speaks`, sinon `mission_read_only`). Les éditeurs du projet ouvrent la carte du travail et répondent à ses questions et accords. Le mode, le budget, le partage, l'arrêt et la suppression restent à la personne qui l'a demandé.
- **Le mode se change pendant le travail** (`command('mode')`) : il vaut tout de suite pour les actions de Portia ; le tour en cours est interrompu et reprend avec les outils du nouveau mode. Une action déjà en attente garde sa demande d'accord. Un message porte aussi son mode, sa limite de crédits et ses réglages.
- **Un message pendant le travail** part tout de suite dans la session, toujours par la même route (`command('message')`) : c'est le serveur (`OperationGateway::said`) qui voit si une question ou un accord attend et en fait la réponse. À la question directement ; à la place du clic pour un accord (rien n'est exécuté, l'Agent lit les mots de la personne et peut redemander). Seul un clic sur « Autoriser » lance l'action. Une deuxième réponse à la même question, par quelqu'un d'autre, est refusée et le dit (`answer_stale`).
- **Un message qui croise la fin du travail** devient la demande suivante, sans que la personne ait à le renvoyer. Un envoi perdu avant d'être enregistré lui rend son texte et ses fichiers dans la zone de saisie.
- **« Faire autrement »** envoie l'interruption et le nouveau message dans la même requête : les deux arrivent, ou aucun.
- **Pause** (`MissionPause`, état `paused`) : la session est interrompue proprement, le travail rend sa place aux autres et ne coûte plus rien. Reprendre, écrire, autoriser ou ajouter du budget le relance là où il en était. Un travail en pause peut toujours être arrêté pour de bon. Indisponible chez OpenAI.
- **Documents joints** : l'Agent ouvre lui-même ce qu'on lui donne, Excel et PowerPoint compris, quel que soit le modèle du Chat (`MissionUploads::FORMATS`). Pendant le travail, ils sont montés dans la session avant que le message en parle. L'indexation du Chat en panne n'empêche pas l'Agent de recevoir son fichier.
- **Demande à un Agent déjà au travail dans la conversation** : elle lui est transmise, aucun second travail ne démarre (`passed_on`). S'il est arrêté à son plafond, la demande démarre avec le sien.
- **Réveil** : un geste de la personne réveille le passage suivant par un signal Temporal (`wake`), sans attendre l'intervalle de relève. Un geste qui rencontre une autre écriture est refait (`MissionStore::gesture`), jamais perdu.
- **Fil de la conversation** : chaque ligne de `/history` dit ce qu'elle suit (`follows`), à quelle question elle répond (`asked`) et si elle a été lue (`unread`) ; l'écran les remet dans l'ordre où elles ont été dites, et ce que l'Agent a dit avant une pause reste visible.
- **Fin** : le statut final est écrit d'abord, la note réglée ensuite, dans la même transaction. Un geste qui arrive pendant un passage fait seulement recommencer ce passage.
- **Refus du modèle** : la session qui contient le tour refusé n'est pas reprise. **Plafond atteint** : une Routine a un dernier tour, sans recherche, pour rendre ce qu'elle a trouvé. Un travail du Chat dont la personne a donné le montant attend une rallonge ; sans montant donné, le budget suit le solde de l'espace, tranche par tranche, et rien n'est retenu qui ne paierait pas une étape (`ClaudeMissionRunner::extendBudget`). Solde épuisé : `out_of_credits` le dit, et le travail repart seul dès que des crédits arrivent. **Moteur qui refuse** (400…) : arrêt à la troisième fois de suite, dit en clair (`MissionErrorLimit`) ; un seul passage réussi remet le compte à zéro. **Moteur qui ne répond pas** (429, 5xx, délai dépassé) : attendu 15 minutes, à un rythme de plus en plus lent, avec une ligne qui le dit ; un arrêt demandé, lui, n'attend pas. **Terminal** : sur un réseau ouvert, chaque commande est jugée par Anthropic avant de partir.
- **Suppression** : la session part avec le premier de ses travaux arrivé à échéance, jamais sous un travail en cours (`session_in_use`) ni avant la durée minimale du dernier. L'effacement d'une personne arrête d'abord tous ses travaux.

## Ce que l'Agent sait faire de lui-même — 25 décembre 2026

- **Session ouverte d'abord, message ensuite** (`ClaudeMissionRunner::open/say`) : le texte en direct est écouté avant que le premier mot n'arrive. Un seul lecteur suit tous les travaux (`app:missions:events`) et réveille un travail dès que sa session s'arrête.
- **Les mêmes outils dans tous les modes** : un mode change qui décide (les règles d'accord), jamais la liste des outils. Changer la liste ferait relire toute la conversation au prix fort. En mode Plan, ce qui modifie est refusé aussitôt, avec la raison.
- **Les réponses telles quelles** : un outil rend sa réponse entière ou son erreur, jamais une phrase arrangée. Au-delà de 60 000 caractères, `read_in_portia` rend une page et dit comment lire la suivante (`page`).
- **Dernier tour au budget** : quand le plafond est atteint, l'Agent a un dernier tour pour remettre ce qui est utilisable et dire où il s'est arrêté. La personne ne paie jamais plus que son plafond ; la plateforme absorbe ce tour.
- **Budget automatique** (`MissionBilling::mustAsk`) : il suit le travail sans rien demander jusqu'à trois fois ce que coûtent d'habitude les travaux de cet Agent (3 $ au moins). Au-delà, l'Agent rend ce qui est utilisable et la personne décide de continuer ou non. Les images et les films, autorisés un par un, ne comptent pas.
- **Une action coupée** : une lecture, un dépôt ou un souvenir se refait seul. Une autre action dont l'issue est inconnue n'est jamais rejouée : l'Agent doit d'abord regarder si elle a eu lieu, et la redemander passe par l'accord de la personne, qui lit pourquoi.
- **Un livrable, un document, ses versions** (`EditorDocumentRevisionService`) : une correction remplace des passages précis (`PATCH /api/editor/documents/{id}`, `edits`) ; chaque version se relit et se restaure. Un Word, un Excel ou un PDF a sa page, avec son contenu, ses versions et son téléchargement.
- **Relecture séparée** (`MissionApprovalReviewer::proofread`) : avant la remise, un autre modèle compare les documents à la demande. Ce qu'il trouve faux revient à l'Agent une seule fois, si le budget le permet. Une relecture en panne ne bloque rien et laisse une trace (`mission_review_failed`).
- **Conversation lourde** : au-delà de 100 000 jetons, une demande qui arrive plus de cinq minutes après la précédente ouvre une session neuve, avec un rappel de ce qui s'est dit.
- **Mémoire** (`AgentRecall`) : voir [Mémoires](memories/README.md). Un travail que d'autres peuvent diriger ne lit ni n'écrit les souvenirs personnels.
- **Équipe** (`SessionConfiguration::team`) : format `multiagent_20261001`. Un Agent qui a « Copie de l'Agent » dans ses ressources partage un gros travail entre des copies de lui-même ou des aides qu'il définit ; budget, fichiers et droits sont communs. Le conseiller n'est branché que s'il est plus fort que l'Agent (`Profile::advisor`) : le contraire est refusé par le fournisseur.
- **Laissés de côté : les déroulés (`workflows`)**. Aucun ordre ne peut en arrêter un : « Pause » et « Arrêter » ne tiendraient pas, et rien ne demande d'accord avant leur départ. Vingt-cinq aides en même temps suffisent.
- **La base des Agents** (`AgentBase`, administration › Agents) : l'écran dit ce qui manque (terminal, Word, Excel, PowerPoint, PDF, copies, conseiller, relecteur) et « Compléter la base » l'ajoute. Les Agents créés par un espace la reprennent à leur prochaine modification ; ceux de la plateforme se complètent sur leur page.

### Membre de l'équipe (lot 6, 25 décembre 2026)

- **Rappels.** « Rappelle-moi demain à 9 h », dit au Chat ou à un Agent (`remind_person`). À l'heure dite, la personne le lit dans ses avis, par e-mail et dans la conversation. Rien ne travaille, rien n'est débité. La liste et « Annuler » sont sur la page Routines. L'envoi part de `app:missions:dispatch` (chaque minute).
- **Proposer une Routine.** `propose_routine` pose la carte déjà connue du Chat : rien ne tourne avant « Activer », et la personne y fixe le budget de chaque passage. « Une seule fois » est aussi possible (« fais-le demain à 9 h »).
- **Confier à un autre Agent.** `entrust_to_agent` demande toujours l'accord, quel que soit le mode : la carte montre l'Agent, la consigne et le budget maximum. Un travail reçu ainsi ne peut pas être confié plus loin (`payload.handed_by`).
- **La page d'un Agent**, `/app/agents/{id}` : ses travaux, ses Routines et ses souvenirs, tels que le lecteur a le droit de les voir. Ses réglages restent chez le propriétaire de l'espace.
- **Confier une tâche.** Dans la fiche d'une tâche de projet, « Confier à un Agent » ouvre une conversation dans le projet et y lance le travail avec un budget maximum. Un seul Agent à la fois sur une tâche ; la personne la termine elle-même.
- Rien de cela pendant l'essai d'un Agent.

### Sûreté (lot 7, 25 décembre 2026)

- **« Toujours pour ce travail »** n'est proposé que pour ce qui peut être repris (`OperationGateway::mayLast()`) : ni suppression, ni envoi, ni publication, ni paiement, ni travail confié. Le serveur l'impose, l'écran ne fait que le suivre.
- **Un plan accepté vaut accord** pour les modifications ordinaires du travail qui l'applique, et pour lui seul (`MissionService::planAccepted()`). Une suppression ou un partage gardent leur carte.
- **« Tout arrêter »** : `POST /api/missions/stop`. Chacun arrête ses travaux ; avec `everyone`, le propriétaire de l'espace arrête tous les travaux et met les Routines en pause. Arrêter n'empêche pas d'en lancer de nouveaux : seul l'administrateur de la plateforme le peut.
- **Journal.** `GET /api/missions/journal` : ce que les Agents ont modifié, envoyé ou créé pour une personne, avec l'issue et qui a autorisé. Il se lit sur la page de l'Agent et s'exporte en tableau. Chacun ne lit que le sien.
- **« Annuler ».** Une création est supprimée, une valeur modifiée est remise, sauf si quelqu'un l'a changée depuis (`PortiaUndo`). L'annulation passe par l'API avec les droits de la personne ; l'Agent en est informé à son prochain message. Un texte ou un fichier revient en arrière par ses versions.
- **Fausses consignes.** Tout ce que l'Agent lit est une information. S'il obéissait quand même, l'action attendrait un accord : `FalseInstructionsTest` le force à obéir. La relecture automatique n'autorise que sur une réponse lisible.
- **Réseau ouvert** : les commandes et les adresses ouvertes sont jugées une à une par Claude (`auto`), comme le demande son guide de déploiement sûr.
- **Écart accepté avec ce guide** : réseau et recherche web restent ouverts par défaut, sans quoi l'Agent ne pourrait ni chercher ni lire une page. Le propriétaire peut limiter un Agent à ses propres sites (`allowed_hosts`). Aucun secret n'entre dans l'environnement de l'Agent.
- **Comparer deux versions d'un Agent** : dans l'administration, le banc d'essai garde la demande, la version, la durée, le coût et l'issue ; « Réessayer » relance la même demande sur la version actuelle.

## Compétences et collaborateurs — éprouvés le 27 septembre 2026

Essais réels en local, même demande (« note d'une page sur trois tendances ») sur les Agents « Rapports (Claude) » et « Rapports (OpenAI) », avec la compétence `rapport-agence` (charte : titre, l'essentiel en trois points, sections numérotées, sources, prochaines étapes, dernière ligne imposée).

- **Compétences** : l'administrateur dépose un ZIP (un dossier contenant `SKILL.md`) dans Agents › Compétences (`AgentSkills`). Nom et description sont lus dans l'en-tête de `SKILL.md`. Une seule ressource garde une référence par moteur :
  - Claude : envoi sur `/v1/skills` (puis `/versions`), référence `{type: custom, skill_id, version}` épinglée, dans `anthropic.skills`. Les compétences documents de Claude (`docx`, `xlsx`, `pptx`, `pdf`) s'ajoutent d'un clic, épinglées à leur version du jour.
  - OpenAI : l'Agents API accepte une référence `/v1/skills` mais l'ignore (premier essai : charte non suivie). Le ZIP est donc gardé dans le stockage privé et déposé dans le bac à sable de chaque session sous `/workspace/skills/<nom>`, déclaré dans `environment.capability_directories`. Limite : 40 fichiers et 8 Mo, sinon la compétence n'est publiée que pour Claude et l'écran le dit.
  - Résultats : Claude lit `SKILL.md` et suit la charte (55 crédits) ; OpenAI annonce la compétence, lit `modele.md` et suit la charte (40 crédits).
- **Ajout à un Agent** : compétences (deux moteurs) et collaborateurs (Claude) s'ajoutent au profil qualifié du modèle sans le requalifier. À l'enregistrement, `MissionAdministration::providerAccepts` ouvre une session jetable avec exactement cette composition, compétences et équipe comprises, puis l'efface ; un refus bloque l'enregistrement. Chez Claude, une compétence exige l'outil `read` de l'outillage du moteur (session refusée sinon) : l'Agent doit garder les outils du moteur.
- **Versions** : une nouvelle version ne retire pas l'ancienne ; l'éditeur d'Agent propose « Passer à la nouvelle version » à chaque Agent resté sur l'ancienne.
- **Conseiller** (Sonnet 5 conseillant Sonnet 5, accepté) : trois consultations, chaque avis dans l'historique ; 198 crédits.
- **Spécialiste** « Relecteur charte » : le coordinateur lui confie la relecture puis livre ; 286 crédits. Un spécialiste est créé chez Anthropic avec son nom et sa mission en description, sans quoi le coordinateur ne peut pas le choisir ; l'historique affiche son nom.
- **Coût** : `usage.list_cost` inclut toute l'équipe (conseiller et spécialistes) ; il est facturé tel quel au taux du profil.
- **OpenAI** : pas de collaborateurs configurés. Ses sous-agents sont des copies de l'Agent (`multi_agent`), qui exigent la passerelle MCP publique d'Avatawork pour les actions : impossible en local, à éprouver sur le VPS.

## État de recette — 23 septembre 2026

Claude Sonnet 5 tourne en réel en local depuis le 22 septembre (Agents « Rapports (Claude) » et « Production vidéo »). Ce qui est éprouvé par des travaux réels :

- **Actions sans passerelle MCP** : les actions d'Avatawork partent en outils `custom` de la session (`Anthropic/SessionConfiguration`), avec la même liste que pour OpenAI (`MissionTools::definitions()`). La passerelle MCP ne sert que si `mcp_url` est renseignée.
- **Outillage natif** (terminal, lecture de fichiers) : c'est une *ressource* de l'Agent Anthropic (`native_tool:…`), à attacher explicitement. Sans elle, un fichier monté fait échouer la session (400 « file resources require the read tool »).
- **Médias** : `list_media_models`, `generate_image`, `generate_video`, `generate_voice`, `generate_music` (`MissionMedia`), payés une seule fois par le travail, dans son plafond. Les styles, le Cinéma, les préréglages du Studio et les réglages choisis en mode Studio dans le chat s'appliquent comme dans le Studio.
- **Montage** : ffmpeg est préinstallé dans le bac à sable hébergé. `mount_takes` y envoie prises et fichiers de la personne (Files API puis `POST /sessions/{id}/resources`, lecture seule sous `/mnt/session/uploads`). `keep_output` reprend un fichier de `/mnt/session/outputs` comme prise, par exemple la dernière image d'un plan pour enchaîner le suivant. Le film écrit dans `/mnt/session/outputs` est capturé à la fin, ou à l'arrêt sur plafond, et rangé dans la Bibliothèque (`MissionArtifacts::take`).
- **Budget** : le plafond du travail devient le `max_list_cost` de la session, en cents, au taux du profil (1 100 crédits par dollar). `ClaudeMissionRunner::narrowBudget` le resserre à chaque passage, à mesure que les générations engagent le plafond. Un dépassement reste possible dans la fenêtre d'un tour : la personne ne paie jamais plus que son plafond.

Reste à éprouver en réel : l'environnement auto-hébergé (worker Linux), l'évaluateur, Dreams, les tunnels MCP et la charge concurrente (compétences, conseiller et spécialistes : voir plus haut, 27 septembre). Le tableau ci-dessous garde l'état du 19 septembre pour ces domaines.

## État de recette — 19 septembre 2026 (historique)

L'adaptateur Claude et les parcours d'administration/mémoire sont présents dans le code. La recette fournisseur de bout en bout **n'est pas attestée** : aucune clé applicative Anthropic n'est configurée dans cet environnement et le daemon Docker local est indisponible. Les tests simulés ne constituent pas une qualification de production. Ne pas activer un profil sur cette seule base.

| Domaine | Intégration locale | Validation restante |
| --- | --- | --- |
| Fournisseur, sessions, modèles épinglés | `ProviderRegistry`, client HTTPS fixe, configuration par tentative | Compte Anthropic, modèle et région réels |
| MCP, outils natifs, confirmations | Jeton neutre compatible OpenAI, vault par tentative, OperationGateway | Action réelle validée depuis un serveur HTTPS joignable |
| Équipe, conseiller, objectifs | Agents spécialisés matérialisés, fils suivis, budget commun, état des évaluations | Mission réelle combinant équipe/conseiller/évaluateur |
| Fichiers et skills | Import ZIP, versions épinglées, pièces jointes, collecte différée et stockage privé | Import réel de skills documentaires et formats de livrables |
| Mémoire | Catalogue autorisé, édition conditionnelle, versions, restauration, export, suppression et échéance | Parcours distant complet ; les tests locaux vérifient l'isolation |
| Dreams | Mission réservée, coût du pipeline, annulation, nouvelle mémoire à examiner | Accès preview ; coût stabilisé réel ; suppression définitive non exposée par l'API Dreams |
| Worker Linux | SDK officiel 1.7.0, journal de reprise, collecte réessayée, nettoyage acquitté, dépôts épinglés | Hôte Docker, quotas disque, réseau filtré, essai interruption/redémarrage |
| Automatismes | Temporal reste le propriétaire du calendrier et réserve les crédits | Exécution récurrente réelle et charge concurrente |
| Deployments Anthropic | Lecture, pause et archivage administratifs ; création/run/unpause refusés | API réelle ; activation interdite tant qu'elle contourne la réservation Avatawork |
| Tunnels MCP | URL de tunnel dans une connexion serveur autorisée | Accès Anthropic et stack réseau/certificats à déployer |
| Plugins | Diagnostic par composant ; références de skills/MCP converties | Adaptation spécifique des hooks/commandes Codex signalés par le diagnostic |
| Interfaces V5 | Administration Claude, mémoire, transfert, équipe et évaluations | Validation de tous les états alimentés par une vraie mission |

Les composants de plugins non convertis restent **à adapter**. Ils ne sont pas déclarés incompatibles avec Claude par défaut. Le diagnostic ne prétend pas convertir du code arbitraire.

## Vérifications locales effectuées

- PHP : **267 tests, 916 assertions** sur `tests/Unit/AgentWork`, comprenant les scénarios historiques OpenAI, les en-têtes bêta, créations à réponse perdue, événements répétés, confirmations, coûts inconnus, isolation mémoire et configuration des spécialistes.
- JavaScript : **26 tests** sur les formulaires et parcours missions.
- Worker Python : **4 tests** de journal, reprise de conteneur et réessai de collecte ; aucun conteneur réel n'a été lancé.
- **110 fichiers PHP** contrôlés syntaxiquement ; **391 templates Twig**, aucune erreur ; dépendances des nouveaux handlers résolues par le conteneur applicatif.
- Build Vite réussi. Avertissements existants sur `::highlight` et une taille de chunk supérieure à 500 Ko.
- Navigateur : tableau d'exploitation, diagnostic Claude, catalogue mémoire et formulaire mobile **390 × 844**. Le message de clé absente et la désactivation de la création sont visibles. Les états d'équipe, livrables, transferts et évaluations alimentés par Anthropic ne sont pas qualifiés visuellement faute d'accès fournisseur.

Ces résultats ne valident pas encore le critère de livraison de bout en bout du plan. Restent les scénarios réels hébergés/auto-hébergés, la charge, les pannes réseau et les fonctions conditionnelles sur le compte de déploiement. L'absence de clé empêche de savoir quelles previews sont autorisées ; elle ne prouve pas un refus d'accès d'Anthropic.

## Réconciliation et imports administratifs

L'action de coût et `app:missions:operations --mission ID --native-credits N --evidence ...` suivent le fournisseur. Pour Claude, la preuve couvre le **coût fournisseur total de la tentative courante arrêtée**, uniquement lorsque son coût reste inconnu. Elle ne remplace pas les coûts métier, ne se transmet pas à une nouvelle tentative et ne prime pas sur une consommation mesurée disponible. Après effacement, utiliser le parcours comptable distinct existant.

`app:missions:operations --import-agent ID --provider anthropic_managed_agents --workspace ID --owner ID` importe les instructions et le modèle dans un brouillon ; les champs distants non transposés sont listés. Ce brouillon demande une publication locale avec outils, équipe, accès, tarifs et preuves explicites. Un import de brouillon n'est jamais une copie intégrale d'agent distant.

Les composants de plugins Claude peuvent publier des références versionnées de skills et de connexions MCP. Les dépendances d'un environnement existant ou auto-hébergé doivent être préparées dans une nouvelle version d'environnement/image ; elles ne sont pas ignorées silencieusement. Les confirmations natives individuelles ne créent pas de préautorisation permanente d'outils métier.

## Configuration applicative

Les secrets restent côté serveur. Ne pas les placer dans une capacité publiée, un dépôt, une consigne ou une conversation.

- Clé applicative Anthropic : dans l'administration (Réglages › Anthropic) ; `AGENT_WORK_ANTHROPIC_API_KEY` n'est plus lue depuis le 27/09/2026.
- `AGENT_WORK_ANTHROPIC_WEBHOOK_SECRET` : secret Standard Webhooks de `/webhooks/claude-agents`.
- `AGENT_WORK_MCP_SECRET` : secret HMAC existant, inchangé pour les missions OpenAI.
- `AGENT_WORK_PROFILE` : fichier JSON opérateur existant.

Le compte technique est identifié par `anthropic_application`. Cette livraison utilise une clé applicative de plateforme ; changer d'organisation Anthropic impose de conserver l'ancien compte pour terminer/nettoyer ses ressources. Ne pas remplacer silencieusement la clé par celle d'une autre organisation.

Les nouvelles ressources utilisent `agent_work_record` et `agent_work_event`. Aucune migration de schéma propre à Claude n'est nécessaire. Les missions historiques sans fournisseur explicite restent OpenAI ; leurs empreintes publiées ne sont pas réécrites.

Après livraison du code et des assets :

```sh
php bin/console app:cache:warm
php bin/console app:missions:diagnostics --provider
```

Relancer les workers Temporal selon la procédure de déploiement existante. `app:missions:dispatch` assure aussi l'expiration des mémoires ; `app:missions:events` transporte les deltas de message. Les événements durables du runner réconcilient le flux après une déconnexion.

Dans **Paramètres > Exploitation des agents > Claude**, vérifier les accès. Une API lisible n'est pas une preuve d'exécution. Dans **Modèles**, publier la capacité avec son fournisseur, ses tarifs réels et une preuve de recette correspondant à son empreinte. Le choix du moteur suit cette capacité.

## Profil Claude

Le formulaire guide les réglages courants et accepte les listes avancées. La représentation publiée contient notamment :

```json
{
  "provider": "anthropic_managed_agents",
  "qualified": true,
  "environment": {"type": "anthropic_hosted", "environment_id": "ENVIRONMENT_ID"},
  "native_tools": [{"type": "agent_toolset_20260401", "default_config": {"enabled": true}}],
  "anthropic": {
    "model_options": {"effort": {"type": "high"}, "speed": "standard"},
    "agents": [
      {"type": "specialist", "model": "MODEL_ID", "instructions": "Vérifier les sources", "tools": [], "skills": []},
      {"type": "self"},
      {"type": "advisor", "model": "ADVISOR_MODEL_ID"}
    ],
    "skills": [{"type": "anthropic", "skill_id": "docx", "version": "PINNED_VERSION"}],
    "memory_refs": [{"id": "AVATAWORK_MEMORY_ID", "access": "read_only"}],
    "persistent_learning": false,
    "outcome": {"rubric": "Le document cite ses sources et satisfait les critères métier.", "max_iterations": 3}
  }
}
```

Cet extrait n'est pas un profil publiable : ajouter les tarifs, outils et preuves propres au compte. Les champs de tarifs requis sont `input`, `output`, `cached_input`, `cache_write_5m`, `cache_write_1h`, `runtime_second`, `web_search`, `credits_per_usd`. Les tarifs tokens sont en crédits par jeton ; le formulaire convertit les prix par million. Dreams nécessite aussi `dream_cache_write` et `anthropic.dreams: true`.

Le coût de session `usage.list_cost` est prioritaire : il comprend la consommation de l'équipe et son runtime partagé. Les sous-totaux ne sont pas ajoutés au total. Un montant absent reste inconnu. Les dépassements fournisseur sont enregistrés séparément du plafond facturé au client. Les extensions de budget réservent des crédits avant de relever le plafond distant.

Une équipe partage sandbox et coffres. Les restrictions d'outils d'un spécialiste ne créent pas une frontière de confidentialité sur les fichiers. Utiliser des sessions distinctes pour des audiences différentes.

Éprouvé le 29/09/2026 :
- Un spécialiste reçoit les outils du moteur de l'Agent (et seulement les actions nommées dans son `tools`). Une compétence exige l'outil `read` : sans lui, Anthropic refuse la session (« callable_agents[0] has skills configured but its tool set does not enable the `read` tool »). La vérification à l'enregistrement construit maintenant le spécialiste comme un travail réel.
- Les compétences d'un spécialiste se choisissent dans Agents › Collaborateurs, parmi celles de la plateforme (référence Claude épinglée). En réel, le spécialiste lit `/workspace/skills/<nom>/SKILL.md` avant d'agir.
- Le conseiller peut être n'importe quel modèle Claude que la clé atteint, plus fort que les coordinateurs qualifiés (Opus 5.5 accepté pour un coordinateur Sonnet 5). Ses consultations apparaissent comme un fil `anthropic.advisor` ; leur contenu est masqué par Anthropic. Leur coût est dans `usage.list_cost` (essai : 297 crédits = 0,27 $ × 1 100).

## Connexions MCP

Les serveurs MCP se branchent dans chaque espace (Paramètres › Connecteurs) et sont résolus au lancement du travail (`configuration.mcp_connections`). L'ancien branchement de l'exploitant (`anthropic_connections`, `AGENT_WORK_CONNECTION_*`, `anthropic.external_mcp`, `anthropic.repositories`) a été retiré le 27/09/2026 : un profil qui les contient encore est refusé (`removed_anthropic_option`).

## Worker auto-hébergé

Voir `tools/claude-worker/README.md`. Le profil exige `environment.type: anthropic_self_hosted` et l'identifiant d'environnement Anthropic. Le lancement est refusé si aucun worker ne poll cet environnement.

Le SDK prend en charge l'exécution, les skills API et la synchronisation mémoire. Le lanceur Avatawork prépare les fichiers. Les sorties vont dans `/mnt/session/outputs`. Les fichiers imbriqués sont collectés avec des noms sans collision. Les coûts d'infrastructure propres à l'hôte ne sont pas des usages Anthropic et doivent être intégrés à l'offre séparément.

## Reprise, nettoyage et limites vérifiables

- Les créations sont journalisées avant appel. Une réponse perdue est retrouvée par référence d'appartenance unique. Si elle reste ambiguë, l'état reste en réconciliation ; aucune seconde création aveugle.
- Les refus explicites (authentification, validation, quota HTTP) autorisent un nouvel essai. Les timeouts et erreurs 5xx ne sont pas assimilés à un refus.
- Le curseur d'événements est inclusif et les identifiants dédupliquent les chevauchements. Les pensées internes ne sont pas persistées.
- La fin d'un enfant ne clôture pas le coordinateur. Les évaluations, validations, sorties et coûts doivent être stabilisés.
- Un worker indisponible laisse le nettoyage en attente. Le serveur ne marque pas les fichiers locaux effacés avant acquittement du worker.
- Dreams crée une mémoire distincte en état « À examiner ». Son archivage distant n'est pas une suppression définitive : l'effacement privacy conserve un blocage explicite si cette API ne permet pas de terminer l'opération.
- « Continuer avec Claude » crée une nouvelle mission liée à l'originale, avec consigne/livrables sélectionnés et de nouvelles autorisations.

## Recette à réaliser après provisionnement

1. Mission hébergée avec pièce jointe, skill documentaire, spécialiste, conseiller, outil MCP validé, grille d'évaluation et livrable.
2. Même scénario sur Linux ; interruption, reprise, arrêt/redémarrage du lanceur, mémoire en lecture seule et apprentissage activé explicitement.
3. Réponse de création perdue, webhook répété/falsifié, déconnexion du flux, retard de collecte, budget partagé atteint puis augmenté.
4. Mémoire personnelle/dossier/assistant : accès refusé depuis un autre espace, édition concurrente, restauration, export et expiration.
5. Nettoyage de toutes les tentatives, coffres, fichiers et état local Linux. Examiner le blocage d'effacement Dreams.
6. Recette visuelle desktop/mobile avec véritables fils d'agents, évaluations et livrables ; non-régression OpenAI.

## Références

Contrats contrôlés contre le SDK Python officiel `anthropic==1.7.0` et la documentation Claude :

- https://platform.claude.com/docs/en/managed-agents/overview
- https://platform.claude.com/docs/en/managed-agents/events-and-streaming
- https://platform.claude.com/docs/en/managed-agents/multiagent-orchestration
- https://platform.claude.com/docs/en/managed-agents/skills
- https://platform.claude.com/docs/en/managed-agents/memory
- https://platform.claude.com/docs/en/managed-agents/dreams
- https://platform.claude.com/docs/en/managed-agents/self-hosted-sandboxes
- https://platform.claude.com/docs/en/managed-agents/scheduled-deployments
- https://platform.claude.com/docs/en/agents-and-tools/mcp-tunnels/overview
