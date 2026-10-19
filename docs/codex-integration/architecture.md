# Architecture cible et données

Les détails techniques sont `[HYPOTHÈSE]` de conception proposée, sauf références explicites à une preuve. L'orientation moteur commun/capacités configurables est `[DÉCISION]`, voir [ADR 002](adrs/002-shared-engine-capabilities.md). Aucune capacité n'est déclarée déjà livrée. Support fournisseur : E01, HOLD.

## Socle unique et configuration des capacités

Un catalogue résout les compétences, modèles de documents, outils et règles admis avant de lancer une tâche. Un même moteur peut appliquer plusieurs méthodes métier successivement. Ni agent Brain/Flow/Revenue distinct, ni mémoire globale d'agence, ni routage multi-agent obligatoire.

Le manifeste d'exécution conserve les versions de capacités et les paramètres validés. La politique effective reste l'intersection des droits courants : utilisateur, workspace, projet/mandat, offre et connexions. Les interfaces fournisseur sont génériques, avec adaptateurs et qualifications propres à chaque service ; pas de dépendance obligatoire à Microsoft.

Les référentiels de capacités/version/publication/activation workspace sont à ajouter au domaine dans D01/D07, sans second référentiel de prompts si PromptKit couvre déjà ce besoin. Une tâche référence son manifeste immuable. Ne pas copier tokens ou données métier dans le catalogue. Les objets projet, devis, facture et leurs états restent dans leur système faisant foi ; la table `agent_task` ne les remplace pas.

## Composants et responsabilités

```mermaid
flowchart TD
    UI[Interface Avatawork] --> API[API PHP AgentWork]
    API --> ACL[Access et contexte autorisé]
    API --> BILL[Billing et budgets]
    API --> DB[(MySQL : tâches, événements, outbox)]
    DB --> DISPATCH[Dispatcher idempotent]
    DISPATCH --> TEMP[Temporal : cycle métier durable]
    TEMP --> RUNNER[Service TypeScript supervisé]
    RUNNER -->|stdio privé| CODEX[Processus Codex isolé]
    CODEX --> MODEL[API OpenAI]
    CODEX --> MCP[MCP Avatawork à capacités limitées]
    MCP --> ACL
    MCP --> DOC[Services métier et rendus]
    DOC --> STORE[(Stockage privé et versions)]
    RUNNER --> INGEST[Ingestion authentifiée des événements]
    INGEST --> DB
    DB --> FEED[Lecture paginée / flux de progression]
    FEED --> UI
```

- `src/AgentWork/{Domain,Application,Infrastructure}` : domaine nouveau, tâches liées à un dossier et éventuellement une conversation ; aucune dépendance du domaine aux types Codex.
- `services/codex-runner/` : service TypeScript proposé, package/runtime/lockfile séparés du build Vite ; ne pas ajouter un serveur persistant dans le front.
- Module `Presentation` : routes et ressources AgentWork dans les conventions actuelles ; contrat HTTP versionné.
- MySQL : source de vérité pour l'état client, l'argent et les décisions. SQLite : compatibilité de développement, jamais preuve de concurrence production.
- Temporal : nouveau workflow `Avatawork.AgentWork.ExecuteV1`, file séparée de Watch. Le processus Codex appartient au runner ; Temporal ne rejoue pas une activité opaque qui relancerait toute la génération.
- Stockage privé : entrées figées, versions de sorties et traces sensibles avec politiques de rétention distinctes.
- MCP : façade minimale vers les services applicatifs existants. Aucun accès SQL, filesystem serveur ou token administrateur fourni à l'agent.

## Déploiement et isolation

Le serveur PHP ne lance pas Codex dans une requête utilisateur. Un worker séparé doit être disponible ; la capacité réelle de l'hébergement actuel est U02.

Isolation proposée : une allocation d'exécution par tâche active, avec filesystem, identité OS, configuration, processus, cache et répertoire d'état Codex séparés. Pas de réutilisation d'un processus portant les credentials d'un autre utilisateur ou d'une autre entreprise. Allocation détruite après export et sauvegarde des seuls états nécessaires à une reprise.

Une reprise remonte uniquement le bundle compatible de cette tâche ; elle ne remonte jamais un ancien fichier d'authentification. Les secrets sont injectés à nouveau par le service de confiance. Des tâches du même workspace peuvent avoir des ACL différentes : l'isolation par workspace seul ne suffit pas.

Images immuables, UID non privilégié, pas de montage du dépôt Avatawork, pas de socket Docker, limites CPU/mémoire/processus/disque/temps, réseau sortant limité. L'exécuteur de commandes ne doit pas pouvoir lire la clé OpenAI, les tokens MCP ou les credentials de stockage. Tester l'accès par fichiers, environnement et processus ; si cette séparation n'est pas démontrée, ne pas ouvrir l'exécution arbitraire. La sandbox Codex complète l'isolation système ; elle ne la remplace pas (E08).

Transport proposé : `stdio` entre runner et enfant local. Ni port Codex exposé au client, ni hôte Code Mode distant. Le runner et le backend communiquent par une API privée authentifiée avec validation de schéma, anti-rejeu et rotation d'identité. Ce choix ne résout pas E01.

## Authentification et sélection du modèle

La clé de service appartient à Avatawork ; aucune clé ne descend au navigateur. Références de secrets seulement dans la base. La clé/projet de qualification est distincte de la production. Révocation, rotation et visibilité de l'usage sont des prérequis.

Le serveur fixe modèle, effort, niveau de service, outils, répertoire et permissions. Les paramètres JSON-RPC bruts ne sont jamais acceptés du client. Les modèles utilisables proviennent de l'intersection : catalogue réellement accessible au compte, capacités qualifiées, politique du workspace, tarif connu. Aucune substitution silencieuse vers un autre modèle ou tier ; un routage effectif imprévu impose traitement explicite de l'usage et de la qualité.

## Schéma conceptuel proposé

| Agrégat/table proposée | Données principales et invariants |
|---|---|
| `agent_task` | workspace, demandeur, dossier, conversation facultative, objectif, état, version, plafond, politique figée, dates ; aucune confiance dans un workspace fourni par le modèle |
| `agent_attempt` | tâche, numéro, état, worker/lease/fencing token, version runtime, schéma, modèle, IDs opaques fournisseur, timestamps ; une tentative active par tâche |
| `agent_event` | tentative, séquence locale durable, type/version, données filtrées ; unicité `(attempt_id, sequence)` et curseur public stable |
| `agent_command` | commande métier, auteur, clé d'idempotence et empreinte ; doublon identique = résultat existant, différent = conflit |
| `agent_interaction` | question/approbation, charge immuable, empreinte, expiration, décideur, état ; une décision valide unique |
| `agent_tool_operation` | action, ressource/version, état, empreinte, idempotency key externe, résultat/réconciliation ; identité serveur |
| `agent_artifact_version` | référence File/Document, empreinte, taille, type détecté, provenance, statut de validation ; aucune URL publique implicite |
| `agent_usage_entry` | tentative, catégorie, quantité, modèle/tier observé, tarif versionné, coût, source et statut de réconciliation |
| `agent_outbox` | événement de dispatch ou notification à émettre après commit ; redélivrable et consommateur idempotent |
| `agent_connection_binding` | workspace, propriétaire, service, portée, référence coffre, état/révocation ; jamais le token en clair |

Un ledger Billing reste la source de vérité du solde ; `agent_usage_entry` porte le détail technique, pas un second portefeuille. Ajouter des clés/index composés par workspace, relations cohérentes et contrôles serveur contre les références croisées. Migrations MySQL et SQLite ensemble ; schéma détaillé à fixer dans le lot D01.

## Cycle durable

États métier proposés : `queued`, `running`, `waiting_input`, `waiting_approval`, `reconciling`, `completed`, `failed`, `cancelled`. La facturation a un état indépendant : `reserved`, `pending_usage`, `settled`, `released`, `adjusted`. Une tâche peut livrer un résultat tout en affichant une consommation encore en rapprochement.

1. Authentifier, vérifier droits et capacité/budget ; créer tâche, commande, réservation et outbox de manière cohérente. Aucun appel fournisseur dans la transaction SQL.
2. Dispatcher démarre le workflow avec un ID déterministe. En cas de crash après démarrage et avant acquittement, rechercher le workflow existant ; pas de deuxième tâche.
3. Runner prend un lease avec fencing token ; initialise son allocation, vérifie sa version et sa santé ; persiste un journal de commandes avant émission RPC.
4. Configurer l'authentification API puis créer/reprendre la session. Ne jamais prendre l'ID JSON-RPC comme clé d'idempotence fournisseur.
5. Recevoir et enregistrer les événements dans un journal local protégé, puis les publier avec séquence monotone. Refuser une tentative qui a perdu son lease.
6. Rendre la progression depuis les données Avatawork. La coupure de cette lecture ne commande pas l'arrêt.
7. À la fin : valider sorties, enregistrer artefacts et usage, régler le ledger, notifier via outbox.

## Pannes et commandes ambiguës

Après `turn/start` envoyé sans réponse connue, ne pas renvoyer aveuglément : l'ID RPC corrèle les messages, il ne prouve pas la déduplication. Tenter d'inspecter l'état conservé ; si l'exécution demeure indéterminée, passer en `reconciling`. Une nouvelle tentative n'est admise qu'après classification des effets et de la dépense. Pour `steer`, même prudence : ne pas ajouter deux fois une instruction.

Perte du processus : conserver événement d'interruption, sorties partielles, usage connu et opérations externes en attente. `resume` reprend une conversation, pas nécessairement une action réseau en vol. Aucune promesse de restauration d'une stack de processus. Temporal orchestre cette réconciliation ; il ne la rend pas automatiquement correcte.

Annulation : marquer la demande, arrêter les admissions d'actions, demander l'interruption, attendre confirmation ; délai d'arrêt configuré ensuite arrêt de l'allocation si nécessaire. Les effets distants déjà partis doivent être rapprochés. Une annulation confirmée n'annule pas un mail déjà envoyé ni le coût engagé.

## Contexte, mémoire et révocation

Construire un paquet de contexte depuis les services existants, avec IDs de sources/version, classification et droits. Revalider avant chaque lecture/action ; ne pas injecter un dossier complet « pour simplifier ». Révoquer un accès arrête les nouvelles lectures, invalide les grants et empêche la reprise d'une session dont le contexte contient désormais des données interdites. L'information déjà envoyée au fournisseur ne peut pas être retirée du passé : appliquer le processus de rétention/suppression.

Pas de mémoire globale Codex commune aux entreprises. La mémoire métier reste Avatawork ; l'écriture utilise une action contrôlée. Les documents et résultats de recherche sont des données non fiables ; ils ne deviennent pas des `AGENTS.md`, skills ou instructions système exécutables.

## Fichiers et sorties

Accepter des formats/tailles autorisés ; extraire les documents avec les composants qualifiés, fournir texte et sources ou copie restreinte dans l'allocation. Ne pas inventer une entrée RPC générique PDF parce que les images sont supportées.

Sorties : quarantaine, vérification du chemin canonique et absence de symlink sortant, type détecté, limites, analyse adaptée au format ; versions immuables et liens privés. HTML actif rendu dans une origine/iframe isolée sans privilèges ; ne pas injecter du code généré dans l'application. DOCX/XLSX/PPTX utilisent les renderers existants et leur QA ; version finale attachée au dossier avec ses ACL. Une mention de fichier dans le texte n'est pas un artefact validé.

## Questions et approbations

Une question métier durable est créée par un outil Avatawork, publiée au client, puis le tour peut se terminer avec un résultat structuré indiquant l'attente. Après réponse, démarrer un nouveau tour avec la décision autorisée. Ne pas maintenir une requête RPC ouverte plusieurs jours pour fournir cette fonction.

Approbation externe : `prepare` produit une opération immuable ; Avatawork vérifie décideur, cible, version et expiration ; `execute` est effectué par le backend avec token d'approbation consommable une seule fois. Codex ne fabrique pas ce token. Les refus, changements de cible et décisions concurrentes sont traités par SQL. Les demandes de sandbox natives sont traduites séparément ; une approbation métier n'accorde jamais un accès OS plus large.
