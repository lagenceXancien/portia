# Audit — Créer un assistant en mode agent — 16 septembre 2026

Branche `codex/recette-fiabilite-modules`, commit `272d2d25`. La question : l'écran « Mode agent » d'un assistant, et ce que le backend en fait, sont-ils alignés sur ce que l'Agents API fournit — et sur l'expérience de Codex ?

## Méthode et sources

- **Le code** : `assistant-agent-mode.twig`, `assistant.js`, `AssistantAgentMode.php`, `AgentMode.php`, `MissionConfigurations.php`, `AgentConversations.php`, `MissionService::create()`, `SessionConfiguration.php`, `RuntimeProfile.php`, le formulaire guidé d'administration, et les 24 tests d'`AgentAssistantModeTest`.
- **Le contrat de l'API** : la lecture vérifiée du 15/09 (partie 1 de l'audit Codex ↔ Avatawork), complétée le 16/09 par les guides `agents-api/overview`, `configuration`, `multi-agent`, `environments/openai-hosted`, `environments/self-hosted`, `environments/lifecycle`, `environments/files`, `tools/functions`, `tools/mcp`, `tools/plugins`, `tools/vaults` et `tools-skills`. Les pages de **référence** (schéma complet de création de session et d'agent) ne répondent pas ; la forme exacte de `skill_reference` vient de la lecture du 15/09.
- **La capture** de l'écran « Modifier l'assistant : Probe WS » fournie le 16/09.

---

## Partie 1 — Ce que l'API fournit, et comment Avatawork le porte

L'Agents API ne connaît pas d'« assistant ». Un agent, c'est l'objet `agent` : `model`, `instructions`, `tools`, `reasoning`, `text`, `multi_agent`, `service_tier`. Il s'envoie **en ligne** à chaque session, ou — relevé le 16/09 sur `guides/agents-api/configuration` — se **sauvegarde** (`beta.agents.create`, puis `agent_id` à la création de session, avec un `agent` en ligne qui **remplace** champ par champ ce qu'il redéfinit ; objets et listes ne fusionnent pas).

Avatawork **persiste** cet objet de son côté : la « version publiée » (`MissionConfigurations::publish`), immuable, empreinte, pointée par l'assistant. Il n'utilise pas l'agent sauvegardé du fournisseur, et c'est délibéré : la passerelle MCP porte l'identifiant de la demande dans son URL et les consignes portent les sources de la demande, donc `tools` et `instructions` seraient remplacés à chaque session de toute façon ; un `agent_id` ne porterait plus que le modèle et trois réglages, pour un aller-retour de plus et une synchronisation à tenir. La version publiée locale apporte déjà ce que l'agent sauvegardé promet : une exécution partie garde ses consignes même si l'assistant est modifié après.

### Relevé du 16/09 — ce que l'API expose, et où ça vit dans Avatawork

| Ce que l'API expose | Où ça se règle | État |
|---|---|---|
| `agent.model`, `agent.instructions` | Capacité (admin) ; consignes de l'assistant figées dans la version | En place |
| `agent.reasoning` (`effort`, `summary: auto`), `agent.text` (`verbosity`) | Formulaire guidé de la capacité : « Effort de raisonnement », « Longueur des réponses » ; validés à la publication | **Ajouté le 16/09** |
| `agent.multi_agent` (`enabled`, `max_concurrent_subagents`, défaut 6) | Formulaire guidé : « Déléguer à des sous-agents », nombre en parallèle | **Ajouté le 16/09** |
| `agent.tools` : `function` + `tool_search`, `mcp` (passerelle Avatawork) | Passerelle, inchangé | En place |
| `agent.tools` : `web_search` (+ `allowed_domains`), `programmatic_tool_calling` | Formulaire guidé : sites autorisés pour la recherche, « Enchaîner ses outils par programme » | **Ajouté le 16/09** |
| `agent.tools` : `mcp` vers un serveur tiers, `vault_ids` / `credential_id` | Refusé hors passerelle (`business_tools_require_mission_gateway`) : une action métier passe par l'accord et la facturation Avatawork. Les extensions (plugins) portent leurs propres serveurs MCP, dans le bac à sable | Choix produit, gardé |
| `environment.type` : `none`, `openai_hosted` | Brique « Environnement » | En place |
| `environment.type` : `self_hosted` (`workspace_directory`, `capability_directories`, exécuteur `codex exec-server`) | Non porté : il faut héberger l'exécuteur. `private_extension` reste refusé à la création de session | Hors périmètre, dit |
| `environment.network` (`enabled`/`disabled`/`restricted` + 1-100 hôtes) | Brique « Environnement » | En place |
| `environment.packages` (`python`/`npm`/`system`), `setup_commands` | Brique « Dépendance » | En place |
| `environment.env` (noms réservés `PATH`, `CODEX_*`, `OPENAI_API_KEY`) | Brique « Environnement » : « Variables du conteneur » ; secrets refusés | **Ajouté le 16/09** |
| `environment.environment_template_id` (héritage, réseau non élargissable) | Brique « Environnement » : « Gabarit d'environnement OpenAI » | **Ajouté le 16/09** |
| `environment.files` (50 / 5 Mio / 10 Mio) | Documents de la demande (`MissionInputs`) | En place |
| `environment.skills` : archive en ligne, ou `skill_reference` vers `/v1/skills` (versions, `latest`) | Brique « Skill » : archive ZIP (100 Ko) **ou** « Déjà enregistré chez OpenAI » (identifiant + version) | **Ajouté le 16/09** (forme `skill_reference` : lecture du 15/09) |
| `environment.plugins` : ZIP avec `.codex-plugin/plugin.json`, skills et `.mcp.json` | Brique « Plugin » (100 Ko : la définition d'une brique tient dans 150 Ko) | En place |
| `environment.capability_directories` (max 32) | Propre à `self_hosted` | Hors périmètre |
| Bac à sable supprimé après 1 h d'inactivité ; « les bacs connectés reçoivent des keep-alives » | Arrêt propre à 55 min (`environment_expired`) | En place ; vérification réelle toujours due |
| `agent_id` (agent sauvegardé) | Non utilisé, voir ci-dessus | Choix, dit |
| `vault_ids`, coffres `static_bearer` / `mcp_oauth` | `MissionVault` pour la passerelle | En place |

**Sur l'écran de l'assistant (16/09)** : une fiche « Capacité d'exécution » nomme la capacité et dit ce qu'elle sait faire — espace de travail ou non, accès Internet, recherche web, sous-agents, réflexion, compétences, extensions — comme le `/status` de Codex ; l'en-tête dit « Capacité » au lieu de « Modèle : Non défini » ; les trois modes d'autorisation sont des cartes radio avec leur explication ; une action sensible porte « Vous confirmerez » ; sans écriture cochée ni espace de travail, l'écran dit qu'il n'y aura pas de document.

| Champ de l'API | D'où il vient chez Avatawork | Verdict |
|---|---|---|
| `agent.model` | La capacité d'exécution publiée par l'administration. Le modèle de chat de l'assistant n'est **pas** utilisé. | Aligné. Codex fait pareil : le modèle est une configuration, pas un choix par assistant. |
| `agent.instructions` | Concaténation : consignes de la capacité (admin) + consignes de l'assistant (figées dans la version) + garde-fou Avatawork + consignes du mode plan si demandé + `Sources sélectionnées : {json}`. | Aligné. Une nuance en B2. |
| `agent.tools` | Les outils cochés par l'utilisateur → fonctions ou MCP via la passerelle ; `native_tools` de la capacité (recherche web). | Aligné, et les gardes sont justes : pas de `mcp`/`function` en natif, `tool_search` ajouté, `multi_agent` exige MCP. |
| `environment` | La capacité seulement. L'utilisateur ne le voit jamais. | Aligné. Codex Cloud : l'environnement est celui du projet, décidé par l'administrateur. |
| `reasoning`, `text`, `service_tier`, `multi_agent` | Copiés du profil technique ; depuis le 16/09, le formulaire guidé règle `reasoning`, `text` et `multi_agent`. `service_tier` reste au JSON : ses valeurs n'ont pas été relevées. | Aligné. |
| Sous-agents | Portés par `multi_agent` dans le profil, jamais par l'assistant. | Aligné : l'API les définit dans l'`agent`, pas ailleurs. |

**Ce que l'API ne fournit pas et qu'Avatawork ajoute, à raison** : les comptes connectés par outil (Composio), la relecture automatique du mode « Décider pour moi », les documents figés à l'envoi, la visibilité de la version calquée sur celle de l'assistant. Ce sont des couches produit, pas des contournements du contrat.

**Ce qui est vérifié par les tests** (24, tous verts) : version immuable et pointée ; republication seulement si la définition change ; désactivation qui efface le pointeur ; capacité non publiée refusée ; outil non publié refusé ; compte manquant refusé ; délégation qui ne couvre pas l'action refusée à l'enregistrement ; aucun montant demandé ; défaut « Demander mon accord » ; base de connaissances figée et bornée ; mode inaccessible expliqué au lieu d'échouer en silence.

---

## Partie 2 — Écarts backend

| # | Constat | Effet | Correction |
|---|---|---|---|
| **B1** | `AgentMode` (objet valeur) a pour défaut `authorizationMode = 'auto'`, alors que le domaine (`AuthorizationMode::DEFAULT`) dit `manual` et que le test le prouve à l'enregistrement. Un assistant enregistré **avant** l'ajout du champ se relit donc en « Décider pour moi ». | Un vieil assistant part en relecture automatique sans que personne l'ait choisi. C'est exactement l'inverse du défaut prudent qu'on a aligné sur Codex. | Défaut `'manual'` dans `AgentMode` (constructeur et `fromArray`). Une ligne, un test. |
| **B2** | `SessionConfiguration` envoie toujours « Dépose les livrables dans /workspace/outputs », même quand l'environnement est `none` et qu'il n'y a donc **aucun** système de fichiers. | Le modèle reçoit une consigne qu'il ne peut pas suivre ; il peut annoncer un dépôt qui n'existe pas. Les livrables d'une capacité sans environnement passent par les outils d'écriture, pas par un dossier. | N'ajouter cette phrase que si `environment.type === 'openai_hosted'`. |
| **B3** | `AgentMode::toArray()` continue d'exposer `credit_cap` au navigateur (via `AssistantResource`), un champ « conservé pour les données enregistrées ; plus lu ». | Un montant sort du serveur vers un écran qui ne doit jamais en montrer. Le JS ne l'affiche pas — aujourd'hui. | Le retirer de `toArray()` ; garder la lecture tolérante dans `fromArray`. |
| **B4** | `reasoning` (effort de raisonnement), `text`, `service_tier` ne sont réglables que par le JSON du profil technique. | L'administrateur guidé ne peut pas dire « cet agent réfléchit beaucoup » ; Codex, lui, expose l'effort de raisonnement à l'utilisateur (`/model`). | Un champ « Effort de raisonnement » (faible / moyen / élevé) dans le formulaire guidé de la capacité, écrit dans `reasoning`. Pas sur l'assistant : c'est une propriété du modèle. |
| **B5** | La base de connaissances est bornée à 40 pièces (commentaire `ponytail:` dans `knowledgeUnits`). Le test le couvre. | Au-delà de 40 documents, les suivants sont ignorés **en silence** : ni l'écran de l'assistant, ni le fil ne le disent. | Remonter le compte dans `status()` (`knowledge_units`, `knowledge_truncated`) et l'afficher (voir E5). |

Rien de ce tableau ne contredit le contrat de l'API. B1 est le seul écart qui change un comportement à l'insu de la personne.

---

## Partie 3 — Écarts d'expérience, sur l'écran de la capture

| # | Constat sur la capture | Pourquoi ça gêne | Correction |
|---|---|---|---|
| **E1** | L'en-tête dit **« Modèle : Non défini »** alors que le mode agent est activé et enregistré. | En mode agent, le modèle est celui de la capacité. « Non défini » dit à la personne que quelque chose manque, alors que tout est là. Et comme le sélecteur de capacité est masqué quand il n'y en a qu'une, **le nom de la capacité n'apparaît nulle part** sur l'écran. | Dans l'en-tête, quand `agent.enabled` : afficher le libellé de la capacité (le catalogue l'a) à la place du modèle. Dans la section, une ligne « Capacité : Probe simulée » même quand il n'y a rien à choisir. |
| **E2** | Le sélecteur « Autorisations » affiche **« + Demander mon accord »** et, juste dessous, l'aide de **« Décider pour moi »** (« Une relecture automatique décide à votre place… »). | Le libellé et l'explication ne disent pas la même chose. Cause probable, à confirmer sur le banc : `x-model` s'applique au `<select>` avant que `x-for` ait rendu ses options ; la valeur enregistrée (`auto`) ne trouve pas d'option, le navigateur retombe sur la première (`manual`), tandis que la donnée reste `auto`. **À l'enregistrement, c'est `auto` qui part — pas ce que la personne lit.** Le « + » vient de `select-enhancer`, qui met une icône d'ajout devant toute option sans avatar : ici elle se lit comme « ajouter une autorisation ». | Rendre les trois options **en Twig, statiques** (elles ne changent jamais), plus de `x-for` dans ce select. Et donner à `select-enhancer` une variante sans icône d'ajout pour les listes fermées. |
| **E3** | « Ce que l'agent peut faire » liste les actions à cocher, mais **rien ne dit lesquelles sont sensibles** — celles qui, en « Décider pour moi », passeront par la relecture, et en « Demander mon accord », demanderont un accord. | L'administrateur a coché « Actions à faire confirmer » ; la personne qui autorise l'action ne le voit pas. Codex montre, au moment de l'action, ce qui demande un accord ; ici on pourrait le dire dès le choix. | Exposer `sensitive` dans `catalogue()` et l'afficher : un `badge w-fit` « Vous confirmerez » à côté de l'action. |
| **E4** | La phrase d'aide « Vous pourrez le changer pour une demande précise depuis la conversation » est juste, mais l'écran ne dit pas **ce que fait chaque mode** avant qu'on le choisisse — seulement celui qui est sélectionné. | Une personne non technique doit ouvrir la liste trois fois pour comparer. | Les trois modes en **cartes radio** (libellé + aide), comme la fenêtre d'approbation de Codex, au lieu d'un select + une aide. C'est trois choix stables, une liste déroulante n'apporte rien. |
| **E5** | « Il travaille sur la base de connaissances de cet assistant… » — sans dire combien de documents, ni que les documents au-delà du quarantième ne sont pas lus (B5). | La promesse est générale ; la réalité est comptée. | « 12 documents de la base seront lus » ; et si tronqué : « Les 40 premiers documents seront lus ; ajoutez une recherche plutôt qu'une liste. » |
| **E6** | La section « Mode agent » promet « il mène la demande jusqu'au livrable » y compris pour une capacité **sans environnement** (`type: none`), qui ne produit de livrable que par ses outils d'écriture — s'ils sont cochés. | Si aucune écriture n'est cochée, il n'y aura jamais de livrable, et rien ne le dit. | Quand aucun outil d'écriture n'est coché : « Sans action d'écriture cochée, cet agent répond dans la conversation mais ne produit pas de document. » |
| **E7** | La bannière « Cette capacité est simulée… » est claire. Mais elle parle de « dépense fournisseur », un mot de technicien. | La règle du produit : jamais de montant, jamais de vocabulaire de facturation devant l'utilisateur. | « Aucun fournisseur externe n'est appelé. » suffit. |
| **E8** | Les deux boutons « Enregistrer le mode agent » (dans la section) et le formulaire « Modifier les détails » enregistrent le même objet `agent` (`data.agent = agentPayload()` à chaque sauvegarde des détails). | Pas un défaut : la republication ne se fait que si la définition change. Mais changer les **consignes** de l'assistant dans « Modifier les détails » republie une version **sans le dire** ; l'assistant tourne alors sur de nouvelles consignes à la prochaine demande. | Un mot dans la section, quand la version vient d'être republiée : « Nouvelle version publiée : vos prochaines demandes partiront avec ces consignes. » `status()` sait le dire (`configuration_id` a changé). |

---

## Partie 4 — Ce qui n'est pas un écart, et qu'il faut garder

- **Pas de choix de modèle ni d'environnement sur l'assistant.** C'est la bonne place (administration) et c'est celle de Codex.
- **Le mode d'autorisation par défaut sur l'assistant, modifiable par demande dans le composeur.** Codex : politique d'approbation par défaut dans la config, changée par session. Identique.
- **Les consignes figées dans la version, pas référencées.** Plus sûr que l'API, qui ne fige rien.
- **Un compte connecté par outil.** L'API ne le fait pas ; c'est du produit, et c'est vérifié à l'enregistrement, pas seulement à l'exécution.
- **Aucun montant.** Le test `testNoBudgetIsAskedToAnyone` le pinne ; B3 est le dernier reste.

---

## Partie 5 — Documentation à corriger

`docs/agents-api/assistant-agent-mode.md` décrit encore un parcours **avec montants** : « fixe un budget maximal par demande », « Proposition de plafond dans le fil », « confirmation budgétaire », « Nouvelle confirmation de plafond ». Tout cela a disparu le 15/09. Le document est le premier que lit un développeur qui arrive : il ment sur trois lignes. À réécrire sur le tableau « Règles de continuité » et la section « Budget et permissions ».

---

## Backlog proposé

| # | Chantier | Écarts | État |
|---|---|---|---|
| 1 | **Le sélecteur dit ce qu'il enregistre** : cartes radio (`radio-button`) pour les trois modes, plus de select ni d'icône « + ». | E2, E4 | **Fait le 16/09** |
| 2 | **Défaut prudent partout** : `AgentMode` par défaut `manual`. | B1 | **Fait le 16/09** |
| 3 | **L'écran nomme la capacité** : en-tête « Capacité » quand le mode agent est actif ; fiche de capacité dans la section. | E1 | **Fait le 16/09** |
| 4 | **Les actions sensibles se voient** : `sensitive` et `writes` dans le catalogue, badge « Vous confirmerez ». | E3 | **Fait le 16/09** |
| 5 | **Dire ce qui sera lu et produit** : avertissement sans écriture cochée fait ; compte de documents et troncature à 40 restent à faire. | B5, E5, E6 | Partiel |
| 6 | **Nettoyages** : « /workspace/outputs » seulement avec un environnement ; `credit_cap` retiré de la réponse ; « dépense fournisseur » retiré. | B2, B3, E7 | **Fait le 16/09** |
| 7 | **Dire qu'une version vient d'être republiée** après une modification des consignes. | E8 | À faire |
| 8 | **Les réglages de l'agent dans le formulaire guidé** : raisonnement, longueur, sous-agents, recherche bornée, outils par programme ; variables, gabarit et skill enregistré côté briques. | B4 + relevé du 16/09 | **Fait le 16/09** |
| 9 | **`assistant-agent-mode.md`** : supprimé, c'était une doc d'avant le retrait des montants ; le README pointe vers les audits. | Partie 5 | **Fait le 16/09** |

Reste : le compte et la troncature des documents (5), et le mot « nouvelle version publiée » (7).
