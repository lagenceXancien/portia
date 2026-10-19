# Backlog « agent libre » — 14 septembre 2026

Branche `codex/recette-fiabilite-modules`, commit `64964cf2`. Consigne : reproduire l'expérience Claude Code / Codex dans Avatawork (verrous, modes d'autorisation, argent hors de l'expérience, vues, élicitation).

**Décisions du 14/09 (Yves) :** D2 = drapeau `sensitive` par outil ; mode par défaut = `auto` ; lot 3 lancé en premier ; l'ancien backlog (`backlog.md` du 13/09) n'est plus à considérer.

Ce document fait deux choses : il confronte chaque affirmation de la consigne au code servi, puis il découpe le travail en lots suivables. Rien n'est coché. Les tailles S / M / L sont un ordre de grandeur, pas un engagement. Le fournisseur reste simulé (`var/agent-work-local.json` : `stage: simulation`, `max_mission_seconds: 600`) ; aucun appel payant, aucun tarif inventé.

Baseline vérifiée le 14/09 : `phpunit --list-tests` = 2869 tests ; `vitest run` = 635 tests, 0 échec.

---

## 0. Vérification de la consigne

Légende : ✅ exact · ⚠️ exact mais avec une nuance qui change le travail · ❌ inexact · ❓ non vérifiable hors ligne.

### Partie 1 — verrous

| Affirmation | Verdict | Preuve |
|---|---|---|
| `guidedProfile()` écrit toujours `environment: { type: 'none' }` | ✅ | `resources/assets/js/admin/mission-forms.js:21` |
| Sans `openai_hosted`, `MissionInputs` refuse tout fichier (`file_environment_required`) | ✅ | `src/AgentWork/Application/MissionInputs.php:36` et `:49` |
| Chemin existant : brique « environnement » puis champ « Environnement de travail » ; `RuntimeComponents::apply()` écrase l'environnement ; `withComponents()` l'applique | ✅ | `snippets/admin/agent-capabilities.twig:73`, `RuntimeComponents.php:92-128`, `MissionAdministration.php:18,35,205` |
| `RuntimeComponents:134` accepte packages / setup_commands / skills / plugins / capability_directories / network | ✅ | `RuntimeComponents.php:134` (liste `$allowed`) |
| `guidedComponent()` écrit en dur `network: { access: 'disabled' }` | ✅ | `mission-forms.js:28` |
| `OperationGateway:45` : `waiting_approval` sauf `read_only` ou `preauthorized` | ✅ | `OperationGateway.php:45-48` |
| `MissionTools:49` : handlers d'écriture ne peuvent pas être `read_only` | ✅ | `MissionTools.php:49` (`invalid_write_tool_policy`) |
| — | ⚠️ **Non dit par la consigne** : le gateway applique aussi un plafond d'outils (`tool_budget_exhausted`) contre `credit_cap` | `OperationGateway.php:60-66`. L'extension automatique (lot 3) doit couvrir ce chemin aussi, sinon un outil bloque là où le tour ne bloquerait plus. |

### Partie 2 — modes

| Affirmation | Verdict | Preuve |
|---|---|---|
| Bloc « Mode agent » porte déjà « Ce que l'agent peut faire » | ✅ | `snippets/assistant-agent-mode.twig:11,62` |
| Aucun mode d'autorisation n'existe dans le code | ✅ | `grep mode src/AgentWork` : rien ; le seul levier est `read_only`/`preauthorized` par outil |
| `OperationGateway` est asynchrone, un changement de mode ne doit pas approuver rétroactivement | ✅ | `approve()` exige `status === 'waiting_approval'` et une empreinte (`OperationGateway.php:83-95`) ; la mission est relue à chaque passage (`MissionRunner.php:147-153`) |
| `MissionTriggers` lance sans conversation ni personne devant l'écran | ✅ | `MissionTriggers.php:15-22` (`launched()` force `accept_credit_cap` et `notify_email`) ; mandat obligatoire (`:29`) |

### Partie 3 — argent

| Affirmation | Verdict | Preuve |
|---|---|---|
| Bloc `awaiting_budget` : montant + deux boutons avant chaque demande | ✅ | `snippets/chat/agent-panel.twig:33-64` |
| `AgentConversations:318` envoie déjà `accept_credit_cap => true` | ✅ | `AgentConversations.php:315-318` |
| Conserver « une demande précédente est toujours en cours » ; supprimer décompte des documents, avertissement simulé, montant, boutons | ✅ | lignes 37 (documents), 45-48 (running_before), 51-53 (simulé), 57-61 (boutons) |
| « Le bouton Arrêter remplace Ne pas lancer » | ⚠️ | « Arrêter » existe déjà à `agent-panel.twig:168` (état running). Il n'y a rien à créer : l'état `awaiting_budget` disparaît, « Arrêter » reste. |
| « Consommation observée / Plafond » et « Augmenter le plafond » dans « Budget et détails » | ✅ | `agent-panel.twig:205-222` ; JS `agent-thread.js:319` (`extendBudget`) |
| Champ « Budget maximal par demande » sur l'assistant | ✅ | `assistant-agent-mode.twig:107-108` ; serveur `AssistantAgentMode.php:198-200` (`agent_credit_cap_required`) ; `assistant.js:23,269,354` |
| `MissionService` réserve le plafond avant de démarrer | ✅ | `MissionService.php:58-59` (`accepted_credit_cap_required`), `:90` (`reserve('initial', $cap)`) |
| `MissionRunner:99` `$budgetStop`, `:106` `maintain()` | ✅ | lignes exactes |
| `maintain()` ne fait que prolonger les réservations | ✅ | `MissionBilling.php:31-39` (`renewMission` uniquement) |
| Endpoint d'extension : action `budget`, `MissionService:140` | ✅ (ligne 138-151) | exige `accept_credit_cap` et un montant ; réserve via `billing->reserve` |
| Patron du chat : `GenerateMessageCommandHandler:1356` + `CostCalculator::estimateChat` | ✅ | `:1356-1359` ; `CostCalculator.php:259-268` (taille de l'échange + tours d'outils, plafonné à 8 tours) |
| `MissionBilling::quote()` compte les jetons, `$extras` existe et personne ne le passe | ✅ | `MissionBilling.php:42-52` ; seul appelant `MissionRunner.php:250`, deux arguments |
| `credits.sandbox` / `credits.web_search` exigés à la publication et jamais lus | ✅ | `RuntimeProfile.php:90-92` ; `grep` : aucun lecteur dans `src/` |
| Coût natif inconnu → `financial_status 'reconciliation'`, `usage_pending` | ✅ | `MissionRunner.php:258-264` (`native_credits` null ⇒ `$complete=false`) puis `:200-202` |
| Chemin de réconciliation manuelle disponible côté admin | ✅ | `MissionAdministration.php:144-146`, `MissionOperationsCommand.php:54-56` |
| — | ⚠️ **Non dit** : `resume()` refuse aussi de repartir si le coût courant est inconnu (`attempt_cost_reconciliation_required`) | `MissionService.php:238`. Le lot 3.4 doit aussi lever ce verrou, sinon « Continuer » échoue après un arrêt sans compteur. |
| OpenAI : `usage` = jetons seulement, best-effort, « not a final bill » | ❓ partiel | La page « Observability and usage » n'a pas pu être chargée (404/403 sur les URL essayées). Une recherche confirme le libellé « Usage is best effort and may change » et « you pay for tokens, tools, and container time ». Les mots « not a final bill » et « An idle session alone does not mean the turn succeeded » ne sont pas confirmés ici. Le code local suppose déjà l'incomplétude (`native_credits` séparé), donc la conclusion tient sans la citation. |
| Conteneurs facturés à la minute, minimum 5 minutes | ✅ | page tarifs OpenAI : « billed by the minute, with a 5-minute minimum per session » |
| Recherche web 25 $ / 1000 appels sur les modèles de raisonnement | ❌ | La page tarifs donne 25 $/1k pour les modèles **non**-raisonnement (preview), 10 $/1k pour les modèles de raisonnement. Sans conséquence : le tarif appliqué est `credits.web_search` saisi par l'administrateur, jamais un chiffre OpenAI. |
| `/v1/organization/costs` : tranches 1 jour, clé Admin, `group_by project_id/line_item` | ✅ | référence API : `bucket_width` n'accepte que `1d` ; clé Admin ; `group_by` ∈ {project_id, line_item, api_key_id} |
| `session-limit-banner.twig` = une phrase + bouton « Buy usage credits » ouvrant `usage-credits` | ✅ | fichier entier ; `layouts/main.twig:67` inclut le modal |
| Bouton d'achat réservé au propriétaire avec abonnement | ✅ | `templates/app/billing/overview.twig:186-189` |
| « Continuer » = `MissionService::resume()`, « aucun montant, aucune case à cocher » | ⚠️ | `resume()` existe (`:215`) et accepte `waiting_budget`. Mais : (1) il exige `confirm_context === true` (`:236`) et le panneau affiche une case « Reprendre ce travail… » (`agent-panel.twig:187-195`, `agent-thread.js:348-353`) ; (2) il refuse si `credit_cap - charged ≤ 0` (`:286-287`, `accepted_budget_extension_required`) — donc après un arrêt pour solde épuisé il faut d'abord étendre la tranche ; (3) il démarre une **nouvelle tentative** (nouvelle session fournisseur, même prompt) — ce n'est pas une reprise « là où l'agent s'est arrêté » au sens du fournisseur. |
| Mandats : `per_mission_cap`, `total_cap`, `expires_at` | ✅ | `MissionMandates.php:12-15,30-31,106-113` ; `continueMission` vérifie `credit_cap ≤ per_mission_cap` à la reprise |

### Partie 4 — vues

| Affirmation | Verdict | Preuve |
|---|---|---|
| Bloc « Préparer un assistant réutilisable » | ✅ | `snippets/missions/settings.twig:1-30` |
| `MissionConfigurations` : scope `personal/workspace/platform/assistant` | ✅ | `MissionConfigurations.php:20` ; `draft()` n'accepte pas `assistant` (`:83`) |
| Enregistrer le « Mode agent » publie déjà une configuration | ✅ | `AssistantAgentMode.php:219,247-291` (scope `assistant`) |
| Cycle brouillon / publier / retirer | ✅ | `MissionConfigurations.php:76-135` ; boutons `settings.twig:29` |
| `resolve()` n'est appelé qu'à la création, `resume()` repart de `payload.configuration` | ⚠️ | `MissionService.php:31` (seul appel) ; `resume()` `:250` repart du profil figé. **Mais** `resume()` relit les consignes des assistants passés en *sources* via `access->sources()` (`:257-259`) : ces consignes-là ne sont pas figées. Les consignes du profil et `version_instructions` le sont. À documenter, pas à corriger dans ce lot. |
| Dépliant « Paramètres avancés » / « Version actuelle : configuration_id » | ✅ | `assistant-agent-mode.twig:126-135` |
| « Livrables à examiner » sur l'écran de suivi | ✅ | `templates/app/missions.twig:88-89` |
| Menu « Suivi des demandes », bouton « Revenir à la mission » | ✅ | `AgentWorkModuleBootstrapper.php:20` ; `missions.twig:75,86`. Autres occurrences : `missions.twig:24` « Rechercher une mission », `:64` « Vos missions apparaîtront ici. », `settings.twig:34` « Lancer une mission automatiquement », `:85` « missions manquées » |

### Partie 5 — élicitation

| Affirmation | Verdict | Preuve |
|---|---|---|
| Tour `waiting` ⇒ `waiting_user` (`MissionRunner:204`) | ✅ | ligne exacte |
| `waiting_user` figure dans `MissionNotificationRequests` | ✅ | `MissionNotificationRequests.php:14,21` |
| `max_mission_seconds` ferme une mission | ✅ | `MissionRunner.php:41,48` (annulation propre) |
| — | ⚠️ **Non dit** : toute opération non terminale fait basculer la mission en `waiting_approval` à la fin d'un tour | `MissionRunner.php:182-185`. Un nouvel état d'opération (question en attente) doit être mappé vers `waiting_user`, pas `waiting_approval`. |

---

## 1. Vue d'ensemble

| # | Point | Lot | Taille | Dépend de |
|---|---|---|---|---|
| L1.1 | Environnement conteneur par le chemin guidé | Verrous | M | **Fait** |
| L1.2 | Réseau du conteneur : choix de la personne qui publie | Verrous | S | **Fait** |
| L1.3 | Le gateway consulte le mode de la mission | Verrous | S | **Fait** |
| L2.1 | Modèle du mode : valeurs, validation, figé sur la mission | Modes | S | **Fait** |
| L2.2 | Mode par défaut sur l'assistant (bloc « Mode agent ») | Modes | M | **Fait** |
| L2.3 | Changer le mode pour une demande, depuis le chat | Modes | M | **Fait** |
| L2.4 | Automatismes : mode bloquant refusé à la création | Modes | S | **Fait** (venu avec L2.1) |
| L2.5 | Mode « Plan » | Modes | L | **Fait** |
| L3.1 | Supprimer la confirmation de budget dans le chat | Argent | M | **Fait** |
| L3.2 | Tranche réservée calculée par le système | Argent | M | **Fait** |
| L3.3 | Extension automatique de la tranche | Argent | M | **Fait** |
| L3.4 | Coûts natifs comptés localement ; plus jamais `usage_pending` côté utilisateur | Argent | M | **Fait** (réserve : jetons absents → réconciliation, voir note) |
| L3.5 | Solde épuisé : bandeau + « Continuer » | Argent | M | **Fait** |
| L3.6 | Retirer le plafond de l'assistant et des écrans | Argent | S | **Fait** |
| L3.7 | Mandats : plafond conservé, extension bornée | Argent | S | **Fait** |
| L3.8 | Rapprochement quotidien `/v1/organization/costs` | Argent | M | **Fait** |
| L4.1 | Supprimer « Préparer un assistant réutilisable » | Vues | S | **Fait** |
| L4.2 | Plus de cycle brouillon/publier/retirer hors `platform` | Vues | M | **Fait** |
| L4.3 | Supprimer « Paramètres avancés » | Vues | S | **Fait** |
| L4.4 | « Livrables à examiner » vers l'administration | Vues | M | **Fait** |
| L4.5 | Vocabulaire : « demande » partout côté utilisateur | Vues | S | **Fait** |
| L5.1 | Outil `ask_user` + état d'opération « question en attente » | Élicitation | L | **Fait** |
| L5.2 | Interface dans le panneau agent | Élicitation | M | **Fait** |
| L5.3 | Délai, automatismes, notification | Élicitation | S | **Fait** |
| L6 | Vérification finale | — | M | **Fait** |

Ordre proposé : L3.1 → L3.2 → L3.3 → L3.4 → L3.6 → L2.1 → L1.3 → L2.2 → L2.3 → L2.4 → L1.1 → L1.2 → L3.5 → L3.7 → L4.x → L5.x → L2.5 → L3.8 → L6. L'argent d'abord parce que le chat ne peut pas démarrer sans confirmation tant que la tranche est saisie par un humain.

---

## Lot 1 — Verrous

### L1.1 — Environnement conteneur par le chemin guidé — M
**Constat.** `mission-forms.js:21` fige `environment: { type: 'none' }`. L'admin doit publier une brique « environnement » à part puis la cocher (`agent-capabilities.twig:73`). Le formulaire de brique n'expose ni packages, ni setup_commands, ni skills/plugins, ni capability_directories, alors que `RuntimeComponents.php:134` les accepte.
**À faire.** Dans le formulaire guidé de capacité, proposer l'environnement `openai_hosted` par défaut quand des outils ou fichiers sont attendus ; dans le formulaire de brique « environnement », exposer packages (python/npm/système), setup_commands, capability_directories ; skills et plugins restent des briques distinctes (déjà là). Aucune échappatoire JSON nécessaire.
**Terminé quand.** Un profil publié depuis le chemin guidé, sans JSON, produit `profile.environment.type === 'openai_hosted'` et une mission avec fichier joint passe `MissionInputs::validate` sans `file_environment_required`. Test PHP sur `RuntimeComponents::apply` avec les nouveaux champs ; test Vitest sur `guidedComponent`.

### L1.2 — Réseau : choix de la personne qui publie — S
**Constat.** `mission-forms.js:28`, constante `network: { access: 'disabled' }`.
**À faire.** Un contrôle dans le formulaire de brique environnement (`select-enhancer`, label frère) : « Accès réseau du conteneur » désactivé / activé. Le serveur accepte déjà `network`. Valeur par défaut : désactivé.
**Terminé quand.** `guidedComponent({kind:'environment', environment:'openai_hosted', network:'enabled'})` renvoie `network.access === 'enabled'` (Vitest) ; l'admin voit le choix dans le navigateur.

### L1.3 — Le gateway consulte le mode de la mission — S
**Constat.** `OperationGateway.php:45` : `read_only || preauthorized || approved_by`.
**À faire.** Ajouter `$mission['payload']['authorization_mode']` à la condition : `manual` ⇒ comportement actuel ; `auto`, `accept_edits`, `bypass` ⇒ pas d'étape d'approbation ; `plan` ⇒ toute écriture refusée (`plan_mode_write_refused`, opération `rejected`, trace conservée). Rien d'autre ne change : dedup_key, `intent_fingerprint`, leases, `approvalContext`, statut `done/failed/reconciliation`. Auto : les écritures passent sans approbation sauf les outils dont la définition porte `sensitive: true`, qui restent en `waiting_approval`. Accepter les modifications : tout passe. Le drapeau `sensitive` est posé par l'admin dans le formulaire de capacité (case « Action sensible » sur chaque outil d'écriture) et stocké dans la définition de l'outil.
**Terminé quand.** Test : même outil d'écriture, mission en `manual` ⇒ `approval_required` + statut `waiting_approval` ; mission en `accept_edits` ⇒ exécution directe, opération `done`, `approved_by` null, trace présente. Test : opération en `waiting_approval`, puis payload mission modifié en `bypass` ⇒ l'opération reste `waiting_approval` et `approve()` reste le seul chemin (le mode étant figé, ce cas ne doit pouvoir arriver que par manipulation directe du store — le test le prouve quand même).

---

## Lot 2 — Modes d'autorisation

**L2.1, L2.4 et L1.3 livrés le 14/09.** `AgentWork\Domain\AuthorizationMode` porte les cinq valeurs, le défaut `auto`, et les deux décisions (refuser une écriture en mode Plan, demander un accord ou non). `MissionService::create` valide le mode, le range dans `payload.authorization_mode`, l'inclut dans l'empreinte d'idempotence et l'expose dans `publicView` ; `resume()` le conserve puisqu'il vit dans le payload. `OperationGateway` **recopie le mode sur l'opération à sa naissance** et décide depuis cette copie : c'est ce qui rend structurellement impossible une approbation rétroactive, et non une simple absence de commande de changement.

Automatismes (D1) : `manual`, `plan` **et `auto`** sont refusés (`unattended_mode_forbidden`) à la configuration d'un déclencheur comme à la création d'une mission dont le déclencheur n'est ni `manual` ni `chat`. `auto` y est refusé parce qu'il peut encore attendre sur un outil marqué `sensitive`. Défaut sans personne devant l'écran : `accept_edits`.

**L2.2 et L2.3 livrés le 14/09.** `AgentMode` porte `authorization_mode` (défaut `auto`), réglé dans le bloc « Mode agent » sous « Ce que l'agent peut faire ». Le changer ne republie pas de version : c'est une décision de la personne, pas une propriété d'exécution. Dans le composeur, un bouton fait défiler les cinq modes comme le raccourci de Claude Code, préréglé sur l'assistant, valable pour la demande en cours seulement. Le catalogue des libellés vit une seule fois (`resources/assets/js/app/agent-modes.js`) et sert au composeur, au panneau et à l'éditeur d'assistant. Le panneau de suivi affiche le mode figé, en lecture seule.

**L2.5 livré le 15/09.** Trois pièces : le gateway refuse les écritures (déjà là), les consignes de la demande portent un préambule qui dit au modèle de rendre un plan (sans quoi il tente les écritures, les voit refusées et rend compte d'un échec), et le panneau propose « Exécuter ce plan » quand la demande est terminée. Ce bouton ne relance rien tout seul : il remet la demande dans le composeur, sur le mode habituel de l'assistant, et la personne l'envoie. Relancer la même demande n'aurait pas marché — son mode est figé, elle repartirait en plan pour toujours.

**Le drapeau `sensitive`** (D2) est lu depuis la définition de l'outil publié. `RuntimeProfile` ne restreint pas les clés d'un outil : le drapeau se pose déjà dans le profil publié, sans migration. Le contrôle de formulaire côté administration reste à ajouter avec L1.1.

**Auto / Accepter les modifications / Ignorer les permissions** : `auto` demande un accord pour les seuls outils marqués `sensitive` ; les deux autres n'en demandent aucun. Ce qui les sépare est l'interruption, câblé le 15/09 avec le lot 5 : `accept_edits` laisse l'agent poser une question (`AuthorizationMode::allowsElicitation`), `bypass` ne l'interrompt jamais — l'outil ne lui est pas proposé, et un appel malgré tout est **rejeté** (`elicitation_not_offered`) plutôt que de mettre la demande en attente d'une réponse que ce mode ne veut pas.


### L2.1 — Modèle du mode — S
**À faire.** Cinq valeurs : `auto`, `manual`, `accept_edits`, `plan`, `bypass`. Libellés utilisateur : Auto / Manuel / Accepter les modifications / Plan / Ignorer les permissions. Défaut : `auto` (décidé le 14/09 ; `manual` reste l'équivalent strict du comportement actuel). Validation dans `MissionService::create` ; stockage `payload.authorization_mode` ; inclus dans le `fingerprint` d'idempotence ; jamais modifiable après création (pas d'action `command`). `publicView` l'expose. `resume()` le conserve.
**Terminé quand.** Test : `create` avec mode inconnu ⇒ 422 ; mission créée sans mode ⇒ `auto`.

### L2.2 — Mode par défaut sur l'assistant — M
**Constat.** `assistant-agent-mode.twig:62` « Ce que l'agent peut faire » ; `AssistantAgentMode::configure` (`:149`) et `assistant.js:23,354`.
**À faire.** Un champ « Mode d'autorisation » (select-enhancer, 5 options, aide d'une ligne par option) dans le bloc « Mode agent », sous « Ce que l'agent peut faire ». Stocké dans la définition publiée par `AssistantAgentMode::publish`. `AgentConversations` le transmet à `MissionService::create`.
**Terminé quand.** Enregistrer le mode agent avec `plan` puis lancer une demande ⇒ `mission.payload.authorization_mode === 'plan'`. Traductions ajoutées à la main dans `messages.po`.

### L2.3 — Changer le mode pour une demande, depuis le chat — M
**Constat.** Aucun réglage par demande dans le composeur ; `AgentConversations.php:154-165` construit la proposition.
**À faire.** Dans le panneau agent (ou le composeur quand l'assistant est en mode agent) : un sélecteur discret « Autorisations : Manuel ▾ » préréglé sur le défaut de l'assistant. Sa valeur part avec le message et est figée à la création. Après création, le panneau affiche le mode retenu en lecture seule.
**Terminé quand.** Test PHP : le mode envoyé avec le message l'emporte sur celui de l'assistant. Vérification navigateur.

### L2.4 — Automatismes : mode bloquant refusé — S
**Décision D1.** Refuser à la création plutôt qu'imposer : un automatisme n'accepte que `auto`, `accept_edits`, `bypass`. `manual` et `plan` ⇒ `MissionException('unattended_mode_forbidden', 422)` dans `MissionTriggers::configure`, et garde-fou dans `MissionService::create` quand `$triggerId !== 'manual'` et `!== 'chat'`. Défaut pour un automatisme : `accept_edits`.
**Terminé quand.** Test : `configure` avec `mission.authorization_mode = 'manual'` ⇒ 422 ; `dispatch` d'un trigger sans mode ⇒ mission en `accept_edits`.

### L2.5 — Mode « Plan » — L (livrable après les quatre autres)
**À faire.** (a) Gateway : toute opération non `read_only` est rejetée avec raison lisible (L1.3). (b) Consignes : `MissionService::create` ajoute aux instructions un préambule « produis un plan, ne modifie rien » quand le mode est `plan`. (c) Fin de tour : la mission se termine `succeeded` avec le plan en réponse ; le panneau propose « Exécuter ce plan » qui crée une **nouvelle** demande (même prompt + plan en contexte) dans le mode par défaut de l'assistant. Pas de bascule de mode sur la mission existante (le mode est figé).
**Terminé quand.** Test : en mode `plan`, un outil d'écriture est `rejected` avec `plan_mode_write_refused` et un outil `read_only` passe.

---

## Lot 3 — Sortir l'argent de l'expérience

**Livré le 14/09** (commit à venir sur `codex/recette-fiabilite-modules`). Ce qui a été fait, et où :

- `CostCalculator::estimateAgentMission()` : tranche calculée depuis les tarifs publiés (jetons, `web_search`, 5 min de `sandbox`). `MissionService::create` l'utilise quand aucun `credit_cap` n'est fourni et pose `payload.auto_budget` + `payload.budget_slice`. Un `credit_cap` fourni (mandat, admin) garde l'exigence `accept_credit_cap`.
- `MissionBillingInterface::extend()` (null si le solde ne couvre pas) et `MissionBilling::grow()`. Appelée par `MissionRunner` (seuil 80 % de la tranche), par `OperationGateway` avant `tool_budget_exhausted`, et par `MissionService::resume()` sur une mission `waiting_budget` (raison `insufficient_credits` si refusée). Jamais quand `auto_budget` est faux (mandats).
- `MissionRunner::usage()` mesure localement `web_search_call` × `credits.web_search` et `max(5, minutes de session)` × `credits.sandbox` ; `payload.native_measure` garde la mesure ; une correction manuelle `native_credits` l'emporte. Le conteneur ne bloque plus le règlement.
- `AgentConversations::handle()` crée la mission dès l'envoi ; `start()`, `decline()`, `describesCurrentMode()`, l'état `awaiting_budget` et la route `AgentTurnApi` sont supprimés. Le navigateur ne reçoit plus aucun montant (`messageView`).
- Panneau de chat : plus de confirmation, plus de « Budget et détails », bandeau « crédits épuisés » (achat réservé au propriétaire abonné, sinon phrase), bouton « Continuer » sans case (la case ne reste qu'après une révocation d'accès, D3). Écran de suivi : plus de plafond ni de formulaire d'augmentation.
- Assistant : champ « Budget maximal par demande » retiré ; `AgentMode::isRunnable()` ne dépend plus du plafond.
- Tests : 6 nouveaux PHP (`MissionRunnerTest` ×5, `OperationGatewayTest` ×4 dont la reprise), JS adaptés ; e2e `agent-assistant-chat.spec.ts` réécrit sans confirmation.

**Tranche et solde (D5, tranché en recette)** : la première tranche et chaque extension sont bornées par ce que le solde de l'espace peut encore engager (`MissionBilling::available()`). Sans cette borne, le banc e2e (1 crédit) refusait la demande dès l'envoi : l'estimation à 8 tours vaut plusieurs centaines de crédits au tarif de test. Le seul mur reste donc le solde, et un espace presque vide travaille sur ce qu'il lui reste jusqu'au bandeau « crédits épuisés ».

**Vérification navigateur** : la session administrateur n'était pas accessible depuis cette session (aucun onglet piloté). La vérification a été faite sur le banc Playwright authentifié (`AVATAWORK_E2E_GREP="mode agent travaille" npm run test:e2e:release-authenticated`) : demande lancée sans confirmation, mission terminée, automatisme composé, rechargement, seconde demande, dictée — 2 passed en 50 s.

**Réserve** : quand le fournisseur ne renvoie aucun `usage` de jetons pour un tour (aucune mesure locale possible), la mission part toujours en `reconciliation` (`testMissingUsageNeverSettlesAsFree`). C'est le seul cas restant ; facturer zéro serait pire. Le tarif `credits.sandbox` est interprété comme **crédits par minute de conteneur**.


### L3.1 — Supprimer la confirmation de budget — M
**Constat.** `agent-panel.twig:33-64`, `agent-thread.js:118,273-303` (`confirm`/`decline`), `AgentConversations.php:154-165` (état `awaiting_budget`) et `:297-306` (contrôle `stale` à la confirmation).
**À faire.** Côté serveur, la préparation crée la mission immédiatement (fusion de la branche « proposition » et de la branche « confirmation » d'`AgentConversations`). Les états `awaiting_budget`, `declined`, `stale` disparaissent du contrat `meta.agent`. Conserver `running_before` sous forme d'une ligne discrète pendant que l'agent travaille. Supprimer : montant, boutons, décompte des documents, avertissement fournisseur simulé, et dans « Budget et détails » : « Consommation observée / Plafond » et le formulaire « Augmenter le plafond » (`extendBudget` supprimé du JS ; l'action serveur `budget` reste pour l'administration).
**Attention.** Les tests existants qui reposent sur l'état `awaiting_budget` (proposition périmée, nettoyage des fichiers d'une proposition refusée) sont adaptés au nouveau flux, pas supprimés.
**Terminé quand.** Envoyer un message à un assistant en mode agent crée une mission sans clic supplémentaire (test PHP sur `AgentConversations`) ; aucun montant dans `agent-panel.twig` ; Vitest `agent-thread` adapté.

### L3.2 — Tranche réservée calculée par le système — M
**Constat.** `MissionService.php:58-59,90` ; `CostCalculator::estimateChat` (`:259`) ; patron `GenerateMessageCommandHandler.php:1356`.
**À faire.** Étendre `CostCalculator` d'une méthode `estimateMission(model, inputCharacters, profile)` reprenant `estimateChat` avec un nombre de tours représentatif d'une mission et, si `profile.environment.type === 'openai_hosted'`, 5 minutes de `credits.sandbox`. `MissionService::create` réserve ce montant quand `credit_cap` n'est pas fourni (chat) ; `credit_cap` reste accepté quand il vient d'un mandat (automatismes, L3.7). `accept_credit_cap` n'est plus exigé pour le chat.
**Terminé quand.** Test : `create` sans `credit_cap` ⇒ réservation d'un montant > 0 calculé, aucune saisie ; `create` avec `credit_cap` et trigger ⇒ comportement inchangé.

### L3.3 — Extension automatique de la tranche — M
**Constat.** `MissionRunner.php:99-106` ; `MissionBilling::maintain` (`:31`) ne recharge pas ; action `budget` (`MissionService.php:138-151`) sait réserver une tranche supplémentaire ; le gateway bloque aussi les outils sur `credit_cap` (`OperationGateway.php:60-66`).
**À faire.** Dans `MissionBilling`, une méthode `extend(workspace, mission, amount)` (réservation + `credit_cap += amount`, idempotente par clé `auto:<n>`). Dans `MissionRunner`, avant le calcul de `$budgetStop` : si `known + committed ≥ seuil (ex. 80 % de credit_cap)`, tenter `extend()` d'une nouvelle tranche (même estimation que L3.2). Si le solde de l'espace ne couvre pas : ne pas étendre, `$budgetStop` se déclenche comme aujourd'hui, `stop_reason = 'budget'`, mission `waiting_budget`. Dans `OperationGateway`, même tentative d'extension avant `tool_budget_exhausted`. Extension automatique uniquement quand `created_by_trigger` ∈ {`manual`, `chat`} (voir L3.7).
**Terminé quand.** Test : tranche atteinte + solde suffisant ⇒ `credit_cap` augmente, `$budgetStop` faux, mission continue ; solde insuffisant ⇒ `waiting_budget`, aucune réservation partielle, `settle()` ne facture jamais plus que le réservé.

### L3.4 — Coûts natifs comptés localement, fin de `usage_pending` — M
**Constat.** `MissionRunner.php:250` (quote sans `$extras`), `:258-264` (`native_credits` manuel), `:200-202` (`usage_pending`), `MissionService.php:238` (`attempt_cost_reconciliation_required`). `credits.sandbox` et `credits.web_search` exigés (`RuntimeProfile.php:90`) et jamais lus.
**À faire.** Dans `MissionRunner::usage()` : compter les appels d'outils natifs depuis les items de la session (déjà capturés par `captureItems`), la durée du conteneur = `max(5 min, fin − début de session)` quand `environment.type === 'openai_hosted'` ; multiplier par `credits.web_search` et `credits.sandbox` ; passer le total dans `$extras` de `quote()` (ou l'ajouter au total, une seule fois par tentative). `native_credits` manuel, s'il est présent, remplace la mesure locale (correction admin prioritaire). Quand une mesure manque totalement (aucune durée, aucun item) : facturer les jetons seuls et écrire `payload.cost_gap = 'native_unmeasured'` sans changer `financial_status`. Supprimer la branche `usage_pending` de `:200-202` et le refus `:238` de `resume()` pour ce cas. `MissionCreditCorrections` reste tel quel côté admin.
**Terminé quand.** Test : mission avec conteneur, `native_credits` absent ⇒ `finish()` appelé, `financial_status` ≠ `reconciliation`, `charged_credits` = jetons + 5 min de `credits.sandbox` ; test : `credits.web_search` × nombre d'appels comptés.

### L3.5 — Solde épuisé : bandeau + « Continuer » — M
**Constat.** `session-limit-banner.twig` ; `overview.twig:186-189` ; `resume()` `:215` (voir nuances en 0.3).
**À faire.** Dans le panneau agent, état `waiting_budget` : une phrase (« Vos crédits sont épuisés, le travail est en pause. ») + bouton « Buy usage credits » si `workspace.owner.id == user.id` et abonnement actif, sinon une phrase « Demandez au propriétaire de l'espace d'ajouter des crédits. » Quand `$store.workspace.credit_balance > 0` : bouton « Continuer » qui appelle `resume` avec `confirm_context: true` envoyé par le client, sans case à cocher (décision D3), après avoir étendu la tranche côté serveur (`resume()` doit appeler `extend()` au lieu de lever `accepted_budget_extension_required` quand `created_by_trigger` ∈ {manual, chat}). Supprimer la case « Reprendre ce travail… » du panneau (`agent-panel.twig:187-195`).
**Terminé quand.** Test PHP : mission `waiting_budget`, solde rechargé, `resume()` sans montant ⇒ nouvelle tentative démarrée, tranche réservée. Vérification navigateur des deux variantes (propriétaire / membre).

### L3.6 — Retirer le plafond de l'assistant et des écrans — S
**À faire.** Supprimer le champ `assistant-agent-mode.twig:107-108`, `assistant.js:23,269,354`, l'exigence `agent_credit_cap_required` (`AssistantAgentMode.php:198-200`) et `creditCap` dans le mode. `missions.js:125` (lancement manuel depuis l'écran de suivi) : plus de `creditCap`. Retirer les traductions devenues orphelines seulement si `FrenchLocaleCoverageTest` l'exige.
**Terminé quand.** Aucun `credit_cap` saisi par un humain hors mandats ; `grep credit_cap resources/` ne renvoie que les mandats/automatismes.

### L3.7 — Mandats : plafond conservé — S
**Constat.** `MissionMandates.php:12-15,106-113` ; `missions.js:178` (`per_mission_cap` = `credit_cap` du trigger).
**À faire.** Aucune extension automatique quand `created_by_trigger` est un trigger : `$budgetStop` conserve son comportement, `waiting_budget` est atteint et notifié (`MissionNotificationRequests`). Le formulaire de mandat garde ses montants (c'est une autorisation signée).
**Terminé quand.** Test : mission lancée par trigger, tranche atteinte ⇒ pas d'extension, `waiting_budget`.

### L3.8 — Rapprochement quotidien — **fait**
**Livré le 15/09** sous le nom `app:missions:costs --day=YYYY-MM-DD` (famille `app:missions:*` déjà existante). Il rend un objet JSON : nombre de demandes terminées ce jour-là tous espaces confondus, crédits facturés, demandes terminées sans montant, puis la facture du fournisseur par projet et par ligne. **Aucune conversion n'est inventée** : les crédits et la devise restent deux colonnes, et le rapport donne `currency_per_credit`, que l'exploitant compare au tarif qu'il a publié. La clé Admin se lit dans `AGENT_WORK_OPENAI_ADMIN_KEY` et ne sert qu'à ça ; en simulation la commande ne sort pas et le dit. `MissionStore::finishedBetween()` borne la lecture par le bas seulement, pour ne pas dépendre de l'accord entre deux horloges.

**Spécification d'origine.** Commande CLI admin `app:agent-work:costs-diff --day=YYYY-MM-DD` : somme des `charged_credits` du jour convertie en devise via les tarifs du profil, comparée à `/v1/organization/costs?bucket_width=1d&group_by[]=project_id&group_by[]=line_item` (clé Admin, jamais dans `.env` client). Écart ⇒ ligne de log / alerte d'exploitation. Rien côté utilisateur. En simulation : la commande refuse d'appeler OpenAI et le dit.

---

## Lot 4 — Vues

**Livré le 15/09.** Le bloc « Préparer un assistant réutilisable » et son onglet disparaissent : il ne reste qu'« Automatismes », donc plus de barre d'onglets. Le cycle brouillon / publier / retirer est réservé au scope `platform` publié par un administrateur (`draft()` et `transition()` refusent tout le reste). « Paramètres avancés » et l'identifiant de version quittent l'éditeur d'assistant. L'examen Privacy devient un encart de l'espace de travail (`snippets/missions/privacy-reviews.twig` + `missionPrivacyReviews()`), affiché seulement quand le serveur rend des livrables à examiner ; il garde la clé d'idempotence stable qui empêche un avis en double après une réponse perdue.

**`capability_directories` : pas exposé.** Le champ est accepté par `RuntimeComponents`, mais rien dans l'application ne le lit ni ne l'écrit, et aucun parcours ne le demande. À ajouter le jour où une brique en a besoin.

**Le drapeau `sensitive` a sa case, ajoutée le 15/09** : le bloc « Actions à faire confirmer » de l'écran de publication liste les actions d'écriture du profil en cours de composition et les fait cocher. Une lecture n'y figure pas : la marquer ne changerait rien. La case **ajoute** le drapeau ; un profil qui le déclare déjà dans son JSON le garde et affiche sa case cochée et grisée, parce que décocher effacerait silencieusement ce qu'un expert a écrit. **Le chemin guidé publie des écritures depuis le 15/09** : le bloc « Ce qu'il peut écrire » propose « Renseigner le dossier de travail » (`work_system`) et « Produire un livrable depuis un modèle » (`render_template`), chacune avec son tarif par exécution. Les deux travaillent sur une source que l'utilisateur a confirmée pour sa demande, jamais sur l'espace entier, d'où le `source_index` dans leur schéma. Aucune n'est `read_only` — le serveur refuse une écriture qui le prétend — donc elles passent toutes par le mode d'autorisation, et la case « sensible » apparaît dès qu'on en coche une. Ajouter une troisième action tient dans une entrée de `WRITE_TOOLS`.


### L4.1 — Supprimer « Préparer un assistant réutilisable » — S
`settings.twig:1-30` et le code JS associé dans `missions.js` (`configurations`, `editConfiguration`, `configAction`). L'onglet « Assistants » de l'écran de suivi disparaît ; il reste « Automatismes ».

### L4.2 — Plus de cycle brouillon / publier / retirer hors `platform` — M
**Constat.** `MissionConfigurations::draft/revise/transition` (`:76-135`), `visible()` expose `can_publish`.
**À faire.** `draft()` et `transition()` n'acceptent que `scope === 'platform'` (admin). `AssistantAgentMode::publish` continue de publier directement (déjà le cas). Le contrôleur/route de l'écran utilisateur pour ces actions est retiré ; vider `var/cache/@` si une route change. Documenter la nuance (0.4) sur les consignes d'assistant-source relues à la reprise, sans la corriger.
**Terminé quand.** Test : `draft()` en scope `personal` ⇒ 403 ; en `platform` par admin ⇒ ok. Aucune liste de versions côté utilisateur.

### L4.3 — Supprimer « Paramètres avancés » — S
`assistant-agent-mode.twig:126-135`. `configuration_id` reste dans le payload (le JS l'utilise, `agent-thread`/`assistant.js`), simplement plus affiché.

### L4.4 — « Livrables à examiner » vers l'administration — M
**Constat.** `missions.twig:88-89` + section privacy + `loadPrivacy` dans `missions.js` ; `MissionPrivacyReviews::decide` (`:125`).
**À faire.** Nouvel onglet dans l'administration Agent Work (là où vivent déjà les corrections de crédits) avec la même section ; l'accès reste contrôlé par `MissionPrivacyReviews` (propriétaire). Retirer de l'écran de suivi.
**Terminé quand.** La page admin liste les livrables restreints ; l'écran utilisateur n'en parle plus ; tests de `MissionPrivacyReviews` inchangés.

### L4.5 — Vocabulaire « demande » — S
Occurrences à remplacer : `missions.twig:24,64,86`, `settings.twig:34,85`, `agent-panel.twig` (à relire), notifications e-mail (`MissionNotifications`). Le menu dit déjà « Suivi des demandes ». Routes et code inchangés. Traductions complétées à la main.

---

## Lot 5 — Élicitation

**Livré le 15/09.** `ask_user` est un outil intégré de `MissionTools` (pas une publication d'administrateur) : il traverse `OperationGateway` comme les autres, donc il hérite de l'idempotence, des empreintes, des leases et de la trace. Il est `read_only`, donc aucun mode d'autorisation ne le soumet à approbation.

- **État distinct** : l'opération passe en `waiting_answer`, jamais `waiting_approval`, et la demande en `waiting_user`. « Ai-je le droit ? » et « laquelle voulez-vous ? » ne se lisent pas au même endroit.
- **La réponse est le résultat de l'appel d'outil** : `OperationGateway::answer()` écrit `payload.result` et passe l'opération en `done` ; le passage suivant du runner la rend au modèle sans nouveau tour manuel.
- **Bornes et secrets** : question ≤ 300 caractères, 2 à 6 options ≤ 80 caractères. Une question hors bornes ou qui réclame un mot de passe, un jeton, une clé ou un moyen de paiement est **rejetée** (opération `rejected`, raison lisible) plutôt que refusée par le schéma : le modèle reçoit l'erreur et reformule, là où une erreur de schéma arrêterait la demande et attendrait un opérateur.
- **Interface** : dans le panneau agent, au-dessus des demandes d'autorisation. En-tête « Votre assistant vous demande », question et options rendues en `x-text` (jamais de balisage), boutons pour un choix unique, cases pour un choix multiple, et une phrase qui rappelle que le composeur reste disponible. Aucune fenêtre modale.
- **Automatismes (D4)** : `canAsk()` ne déclare `ask_user` qu'aux demandes lancées depuis le chat ou à la main. Sans personne devant l'écran, l'outil n'existe pas pour le modèle, donc aucune demande ne peut rester en attente d'une réponse.
- **Délai** : `max_mission_seconds` ferme déjà la demande ; l'arrêt note `stop_reason = 'question_unanswered'` quand une question était encore ouverte.
- **Notification** : `waiting_user` était déjà notifiable ; le contexte devient l'identifiant de la question, donc une notification par question et pas une de plus quand on répond à l'autre.

**Note MCP** : `ask_user` s'ajoute à la liste d'outils envoyée au fournisseur. Sur un déploiement qui configure `mcp_url` (aucun aujourd'hui : la clé est nulle partout), il emprunte le même chemin que les autres outils et demande donc la même qualification de coffre. C'est cohérent, pas contourné.


### L5.1 — Outil `ask_user` et état « question en attente » — L
**Constat.** `MissionTools::definition` liste les handlers admis (`:46`) ; `OperationGateway` ; `MissionRunner.php:147-153` (`required_actions`) et `:182-185` (toute opération non terminale ⇒ `waiting_approval`).
**À faire.** Handler `ask_user` dans `MissionTools` (schéma : `question` ≤ 300 caractères, `options` 2–6 entrées ≤ 80 caractères, `multiple` bool ; `additionalProperties: false`). Déclaré `read_only: true` (aucune écriture), donc jamais soumis à l'approbation ; passe par `OperationGateway::execute` comme les autres (idempotence, empreintes, lease). L'exécution ne répond pas : elle met l'opération en statut `waiting_answer` et rend `['status' => 'answer_required']`. `MissionRunner:182-185` mappe `waiting_answer` ⇒ mission `waiting_user` (pas `waiting_approval`). Nouvelle action `answer` dans `MissionService::command` : vérifie l'empreinte, enregistre `payload.result = {selected: [...], free_text: ?}`, statut `done`, puis l'opération est relayée au fournisseur comme résultat d'outil au passage suivant (même mécanique que les résultats `mcp:`). Refus explicite : si la question ou une option contient `mot de passe|password|token|jeton|clé|api key|carte|iban|cvv` (insensible à la casse) ⇒ `elicitation_secret_forbidden`, opération `rejected`. Le composeur reste disponible : un message libre pendant `waiting_user` répond aussi (déjà le cas via `awaiting_turn_after`).
**Terminé quand.** Test : appel `ask_user` ⇒ opération `waiting_answer`, mission `waiting_user` ; `command('answer', …)` ⇒ opération `done`, résultat contient l'option choisie, `MissionRunner` la transmet comme `tool_result`. Test : question contenant « mot de passe » ⇒ `rejected`.

### L5.2 — Interface — M
Dans `agent-panel.twig`, à côté des demandes d'autorisation : un `.box` avec en-tête « L'assistant vous demande » (jamais « Avatawork »), la question en `x-text` (jamais `x-html`), options en boutons (`button-outline`), cases `input.checkbox` si `multiple`. Un clic répond (`decideAnswer`). Pas de modal. Texte des bornes appliqué côté serveur ET tronqué côté client.

### L5.3 — Délai, automatismes, notification — S
**Décision D4.** `ask_user` n'est pas disponible pour une mission lancée par un trigger : `MissionTools::definition` renvoie `tool_not_allowed` quand `created_by_trigger` n'est ni `manual` ni `chat` ; si le modèle l'appelle quand même, l'opération est `rejected` avec `elicitation_unattended` et la mission continue (le modèle reçoit l'erreur comme résultat d'outil). Délai : `max_mission_seconds` ferme déjà la mission (`MissionRunner:41`) ; ajouter `stop_reason = 'question_unanswered'` quand une opération `waiting_answer` existe au moment de l'arrêt. Notification : `waiting_user` est déjà dans `MissionNotificationRequests` ; ajouter l'identifiant de l'opération au contexte pour ne notifier qu'une fois par question.
**Terminé quand.** Test : trigger + `ask_user` ⇒ opération `rejected`, mission non bloquée.

---

## Lot 6 — Vérification finale — **faite le 15/09**

| Suite | Résultat |
|---|---|
| `vendor/bin/phpunit` | 2888 tests, 0 échec (2 ignorés) |
| `npx vitest run` | 635 tests, 0 échec |
| Playwright banc authentifié (`AVATAWORK_E2E_GREP="mode agent travaille"`) | 2 + 3 + 2 passed |

La vérification navigateur s'est faite sur le banc Playwright authentifié : aucune session administrateur n'était pilotable depuis cette session. Le banc a trouvé deux vrais défauts que les tests unitaires ne voyaient pas — une tranche de crédits plus grande que le solde de l'espace, et un libellé mobile resté sur l'ancien vocabulaire.

**Original du lot 6**

- `vendor/bin/phpunit` complet au vert (baseline 2869 + nouveaux) ; `npx vitest run` (baseline 635 + nouveaux).
- Tests nommés exigés par la consigne : L1.3 (deux), L3.3, L3.4, L5.1, L5.3.
- `npx vite build` après chaque lot JS ; `var/cache/@` vidé après tout nouveau handler de route.
- `FrenchLocaleCoverageTest` : `messages.po` complété à la main, jamais `app:locale:extract`.
- Navigateur, session administrateur ouverte : chat sans confirmation, sélecteur de mode, bandeau solde (propriétaire / membre), question d'élicitation, écran de suivi réduit à demandes + automatismes, admin avec livrables à examiner.

---

## Décisions ouvertes

- **D1 (L2.4)** — Automatismes : refuser `manual`/`plan` à la création (retenu) plutôt que forcer un mode. Raison : un automatisme ne doit jamais changer silencieusement ce que la personne a configuré.
- **D2 (L1.3)** — **Tranché** : drapeau `sensitive: true` par outil ; `auto` garde l'approbation pour ces outils, `accept_edits` non.
- **D7 (L2.1)** — **Tranché** : mode par défaut `auto`, y compris pour les assistants déjà configurés.
- **D3 (L3.5)** — `confirm_context` : garder l'exigence serveur (elle protège la reprise après révocation, point A6) mais l'envoyer depuis le client sans case, sauf quand `revoked()` est vrai, où la case reste. Alternative : supprimer l'exigence ; déconseillé.
- **D4 (L5.3)** — `ask_user` indisponible en automatisme (retenu) plutôt qu'arrêt de la mission : le modèle reçoit un refus et poursuit sur ses hypothèses.
- **D5 (L3.2)** — Taille de la tranche initiale : reprendre `estimateChat` avec 8 tours (plafond actuel) + 5 minutes de conteneur. Trop petit ⇒ extensions fréquentes (sans coût utilisateur) ; trop grand ⇒ crédits immobilisés. À ajuster après recette, jamais montré.
- **D6 (0.4)** — Les consignes des assistants passés en *sources* sont relues à la reprise (`MissionService.php:257`). Non traité dans ce chantier ; à documenter comme comportement connu.

## Ce que ce chantier ne touche pas

Idempotence du gateway (dedup_key, `intent_fingerprint`, leases) ; trace de chaque opération ; `MissionBilling::settle` (jamais au-delà du réservé) ; lecture du statut du tour (`MissionRunner:170`) ; `required_actions` et reprise après coupure ; webhook `/webhooks/openai-agents` et boucle de vérification.
