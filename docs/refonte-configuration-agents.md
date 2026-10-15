# Configuration des Agents — état technique

État au 22 septembre 2026, après les lots 1 à 6 de la refonte « L'Agent devient une capacité du chat ». Parcours utilisateur : [parcours-utilisateur-agents.md](parcours-utilisateur-agents.md).

## Un seul objet Agent

Défini dans `/admin/agents` (`AgentWork\Application\AgentDefinitions`, enregistrements `agent_definition` de `agent_work_record`) :

- nom, description, « quand le proposer » ;
- moteur (OpenAI Agents ou Claude Managed Agents) et modèle préparé dans l'infrastructure ;
- actions permises (`tools`, `null` = toutes celles du modèle) ;
- modes d'exécution permis et mode par défaut (`AuthorizationMode::OFFERED`) ;
- espaces (`workspace_ids`, vide = partout).

Un nouvel Agent peut être prérempli depuis la console du moteur : `GET /admin/api/agents/import?provider=…&id=…` reprend nom, consignes et modèle, jamais les outils ni les accès.

## Le chat mobilise l'Agent

`AgentWork\Infrastructure\Chat\AgentToolProvider` (outil dynamique du chat) :

| Outil | Rôle |
| --- | --- |
| `call_agent` | Prépare le travail (`MissionPreparations`), puis attend l'accord (mode manuel) ou le lance. |
| `schedule_agent` | Propose un automatisme (`AgentSchedules`) ; seul `POST /api/missions/schedules/{id}/accept` crée le mandat et le déclencheur. |

La conversation garde en méta `agent_work` les propositions (`<preparation_id>`) et les exécutions d'automatisme (`mission:<id>`) ; le chat en reçoit le résumé et les extraits de livrables à chaque tour.

## Exécution

`MissionService` → `MissionRunner` / `ClaudeMissionRunner` (Temporal + RoadRunner). Points posés par la refonte :

- **Tour non clos** (bac à sable hébergé OpenAI) : action intégrée `deposit_deliverable`, délai de grâce `finishing_grace_seconds` (180 s) puis arrêt compté comme réussi.
- **Dépôt systématique** : une réponse finale qui annonce un fichier sans livrable déposé déclenche une seule relance « dépose ton livrable » (`deposit_nudged`).
- **Clé absente** : `agents_api_key_missing` / `anthropic_api_key_missing` avant toute réservation de crédits.
- Un lancement par HTTP (`POST /api/missions`) exige un Agent (`agent_required`).

## Automatismes

`MissionTriggers` + `MissionMandates`. Un déclencheur porte `mission.agent_id` et `mission.conversation_id` ; chaque exécution est écrite dans la conversation par `AutomationThread` (message « Automatisme · … » + part `call_agent` d'id `automation-<missionId>`). Un déclencheur sans Agent est bloqué (`automation_agent_required`). Reprendre après une pause conserve le rythme ; supprimer révoque le mandat.

## Mémoires (Claude)

Dreams (consolidation) et « Poursuivre avec un autre Agent » se lancent avec un Agent Claude (`agent_id`) ; Dreams exige `anthropic.dreams` sur le profil du modèle.

## Retiré par la refonte

`AssistantAgentMode`, `AgentMode` et la colonne `assistant.agent` (migration `Version46660`), `AgentConversations` et la branche agent de `MessageApi`, l'éditeur jamais affiché (`AgentBlueprints`, `GenerateAgentBlueprint`, réglages et métriques du builder), « Nouvelle mission », la sélection d'agent par intention, la publication de configurations par l'utilisateur, le formulaire de création d'automatisme et l'import de brouillons de configuration.

## Vérifications

- `php vendor/bin/phpunit tests/Unit/AgentWork` ; `npx vitest run tests/js/agent-thread.test.js tests/js/missions.test.js tests/js/chat-run-state.test.js`.
- Parcours réel : voir le journal du plan de refonte et `docs/recette-agents-ui-v5.md`.
