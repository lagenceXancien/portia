# Agents API dans Avatawork

Implémentation du module `src/AgentWork`, introduite après l'audit du commit `10a7fdaa980beeb93b4a877688de2964c27f1e00`. Les anciens documents `docs/codex-integration` décrivent le projet App Server antérieur ; ils ne constituent pas le contrat du mode hébergé livré ici.

**État : production désactivée.** La préparation de la recette sur VPS se suit dans [le backlog VPS du 17 septembre](backlog-vps-2026-09-17.md). Le détail faisant foi est dans [le suivi de clôture](archive/closure-status.md), et ce qui reste à corriger avant la recette réelle dans [le backlog](backlog.md) — 26 points vérifiés contre le code, chacun avec sa définition de terminé. Un build ou un test avec un fournisseur simulé ne prouve ni l'accès du compte à Agents API, ni la capacité du VPS, ni un coût réel. Aucun essai payant ni déploiement distant n'a été effectué par cette implémentation.

## Répartition des responsabilités

```mermaid
flowchart LR
    UI[Chat / Dossiers / Missions] --> API[API Avatawork : identité et espace]
    API --> Store[(AgentWork : missions, commandes, opérations, événements)]
    API --> Credits[Réservations de crédits existantes]
    Store --> Dispatcher[Commande de dispatch]
    Dispatcher --> Temporal[Workflow Temporal dédié]
    Temporal --> Runner[Activité PHP : rapprochement]
    Runner <--> OpenAI[Sessions Agents API]
    OpenAI --> MCP[Passerelle MCP liée à la mission]
    Runner --> Gateway[Gestionnaire commun des opérations]
    MCP --> Gateway
    Gateway --> Access[Moteur Access et appartenances]
    Gateway --> Services[Composio / SharePoint / RAG / Dossiers / Templates]
    Runner --> Library[Bibliothèque et stockage privé]
```

Avatawork demeure la source de vérité pour les droits, les configurations, les réservations et les livrables. Le navigateur ne possède pas la boucle d'exécution. Les workflows utilisent `Avatawork.Missions.RunV1` et la file `avatawork-missions-v1`.

La migration additive `Version46600` crée des enregistrements durables typés (`agent_work_record`), des événements locaux (`agent_work_event`) et une pièce jointe de document dans la bibliothèque existante. Une révision optimiste empêche l'écrasement concurrent d'un accord ou d'un plafond. Les commandes sont inscrites dans la même transaction que la mission et sa réservation. Les notifications fournisseur sont vérifiées, enregistrées et dédupliquées avant traitement.

## Parcours implémentés

> **Parcours utilisateur courant** : depuis le 13 septembre 2026, le travail
> agentique se configure dans l'assistant Avatawork et se mène dans le chat.
> Ce qui fait foi pour le parcours : l'[audit de l'écran « Mode agent »](audit-assistant-mode-agent-2026-09-16.md)
> (contrat de l'API relevé, ce qu'Avatawork en porte) et l'[audit Codex ↔ Avatawork](audit-codex-vs-avatawork-2026-09-15.md).
> `/app/missions` est l'écran « Automatismes ». Le tableau ci-dessous décrit les mécanismes, toujours en place.

| Parcours | Points d'entrée / réutilisation |
|---|---|
| Création et suivi | Chat (`/app/chat`) pour lancer, `/app/missions` pour superviser, `/api/missions` |
| Configurations réutilisables | Versions publiées personnelles ou d'espace ; références aux assistants/Presets existants ; profil de plateforme administré en JSON |
| Instructions successives, arrêt, plafond, partage | Commandes persistées ; propriétaire contrôlant arrêt, partage et extension du plafond |
| Exécution hébergée | Adaptateur HTTP Symfony, sessions sans entrée initiale puis envoi idempotent de l'instruction |
| Fonctions et MCP | Même `OperationGateway`, validation des arguments, compte/contenu lié à l'accord, résultat antérieur réutilisé |
| Connexions | Composio existant, délégations explicites limitées par outil/utilisateurs/date, connexions d'entreprise déléguées |
| SharePoint | Identité du lanceur ou délégation explicite d'un membre limitée à une liaison, des actions et une échéance ; création de dossier et import de fichier via les services existants |
| Recherche | Contexte de dossier existant, suivi des objets réellement utilisés ; recherche documentaire RAG avec citations et exclusions existantes |
| Documents | Rendus Preset DOCX/XLSX/HTML/PPTX existants, documents textuels et artefacts fournisseur dans le stockage privé |
| Automatisation | Intervalles programmés et événements internes `mission.succeeded` / `mission.failed` ; contrôle d'admission commun, prévention des boucles |
| Exploitation | Dispatch, état/coûts observés, rapprochement opérateur, suppression fournisseur différée et effacement de compte |

Les dépendances et plugins exécutables ne proviennent jamais du corps d'une demande utilisateur : ils sont publiés dans le profil opérateur. `environment` accepte les paramètres hébergés documentés (packages, setup, skills/plugins et templates) ; `native_tools`, `reasoning`, `text` et `multi_agent` sont figés dans la configuration d'exécution. Leur publication nécessite une qualification du modèle et des tarifs. Cela constitue un mécanisme d'activation, pas une preuve que toutes les combinaisons sont disponibles sur le compte.

## Contrats et limites explicites

- L'état fournisseur est interrogé dans les workers et sauvegardé localement ; l'interface actualise ce suivi. Le collecteur fournisseur et le flux SSE local affichent les fragments par message, avec historique local et repli vers le polling. Les flux fournisseur ne rejouent pas les événements perdus : un `idle` seul ne vaut jamais réussite. [Événements](https://developers.openai.com/api/docs/guides/agents-api/sessions/events)
- La création d'une session n'est pas répétée aveuglément après une réponse perdue : recherche par métadonnée de mission, sinon rapprochement. L'envoi d'instructions réutilise la même clé et le même repère de tour. Le résultat d'une écriture incertaine nécessite une preuve opérateur.
- Les sous-agents accèdent aux outils métier par MCP ; les fonctions personnalisées ne suffisent pas pour eux. [Multi-agent](https://developers.openai.com/api/docs/guides/agents-api/multi-agent)
- Les entrées documentaires utilisent l’import inline (5 MiB par fichier, 10 MiB au total) ou Files API (50 MiB par fichier), avec un maximum de 50 fichiers dans la création d’environnement, fichiers du profil compris. Les transferts à réponse inconnue sont rapprochés avant répétition. Les images destinées au modèle passent par `input_image`, séparément des fichiers d’environnement, avec précontrôle local et qualification du profil requise. L’extraction multi-parties est prévisualisée puis confirmée ; elle ne crée pas plusieurs missions payantes. Les artefacts sont téléchargés par flux, avec contrôle de taille et empreinte SHA-256. [Fichiers](https://developers.openai.com/api/docs/guides/agents-api/environments/files)
- Une session hébergée temporaire n'est pas le stockage durable. Les livrables exportés restent dans Avatawork après expiration ou suppression fournisseur. [Environnements](https://developers.openai.com/api/docs/guides/agents-api/environments/openai-hosted)
- La facturation client est plafonnée aux crédits acceptés. L'estimation d'un outil est engagée avant exécution ; les consommations connues provoquent un arrêt au plafond. Les coûts natifs/sandbox inconnus maintiennent la mission en rapprochement et exigent une preuve de consommation. Le fournisseur peut encore facturer des opérations en vol : Avatawork absorbe le dépassement. Aucun coût inconnu n'est transformé en tarif nul.
- Une approbation porte sur les arguments, le compte et les empreintes des fichiers sources. Les prévisualisations SharePoint sont renouvelées après l'attente humaine. La délégation Microsoft porte sur une liaison, des bénéficiaires, des actions et une échéance ; les droits locaux et les politiques Microsoft restent vérifiés.
- Le suivi intégral est soumis aux accès actuels à toutes les sources et connexions. Une révocation interdit les accès suivants et bloque la réutilisation du contexte. La reprise conserve l’identité de la mission et ouvre une nouvelle tentative, avec confirmation du contexte après changement d’accès. Les dépenses restent cumulées. La continuation sous mandat renouvelé engage uniquement le budget restant ; les mandats d’origine conservent leur imputation.
- L'import OpenAI explicite est disponible par la commande opérateur `app:missions:operations --import-agent ID --workspace UUID --owner UUID`. Il crée un brouillon des instructions et du modèle, à publier explicitement après configuration locale des outils. L’import graphique compare puis crée un brouillon. L’administration publie les composants exécutables versionnés et gère le cycle des vaults sans exposer leurs secrets. Les secrets tiers demeurent dans leurs services existants ; la passerelle reçoit un jeton limité à la mission.
- Les traces internes du tableau de bord OpenAI ne sont pas promises comme export exhaustif. La compatibilité ZDR de `/v1/agents` et la politique de conservation doivent être vérifiées pour chaque offre avant activation. [Tracing](https://developers.openai.com/api/docs/guides/agents-api/tracing), [données](https://developers.openai.com/api/docs/guides/your-data)

Ces limites sont des travaux de livraison identifiés, pas des fonctionnalités annoncées comme terminées. La qualification de production ne doit pas masquer une capacité manquante nécessaire à l'offre commerciale.

Voir [le déploiement et la qualification](operations.md) et [les preuves de validation](validation.md).

La conservation et la restauration SQLite/fichiers privés sont décrites dans [l’exploitation locale](local-operations.md). Les durées absentes restent non configurées ; aucun défaut commercial de sept jours n’est appliqué.
