# Claude Managed Agents dans Avatawork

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
