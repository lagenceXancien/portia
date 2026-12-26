# Fusion : l'Agent IA devient une capacité du chat

Branche `refonte/agent-finitions` → `refonte/v5-fusion` (avance directe, 28 commits,
189 fichiers, +4 078 / −7 290 lignes). Plan de suivi : https://claude.ai/artifact/5VVpPFqCCjVMGyMX4RMwrd

## Ce que ça change pour la personne

La personne reste dans sa conversation. Quand une demande exige d'agir, le chat
mobilise l'Agent qui convient, son travail et ses livrables reviennent dans la même
conversation, et la conversation continue. Il n'y a plus de « mission » à lancer, ni
d'écran à quitter.

- **Un seul objet Agent**, celui de `/admin/agents` : nom, rôle, outils, modes
  d'exécution permis, espaces autorisés.
- **Trois modes** : « Demander mon accord » (carte avec coût estimé, Lancer ou
  Annuler), « Décider pour moi » (départ immédiat), « Accès complet ».
- **Automatismes** demandés dans le chat (« refais ça chaque lundi »), avec une page
  légère pour suspendre ou supprimer. Chaque exécution rend son résultat dans la
  conversation d'origine et repart de ce que la précédente a déposé.
- **Livrables** dans la conversation et dans la Bibliothèque ; les pièces jointes du
  chat et les travaux précédents de la conversation suivent l'Agent.

## Ce qui est retiré

Les assistants en mode agent et ce qui les faisait vivre : `AssistantAgentMode`,
`AgentMode`, la branche `isAgent` de l'API des messages, l'éditeur d'assistants-agents,
le constructeur d'agents et l'écran « Nouvelle mission ». La page Missions devient la
page Automatismes.

## Migrations

- `Version46660` supprime la colonne `assistant.agent`.
- `Version46670` marque les réponses texte des Agents pour que la Bibliothèque ne
  liste que leurs livrables.

Les deux sont rejouables. Après déploiement, vider `var/cache/@` (nouvelles routes).

## À configurer après le déploiement

1. Importer et activer les modèles d'Agent dans le registre : `gpt-5.6-luna`,
   `claude-sonnet-5`.
2. Publier leurs tarifs et lancer la vérification du fournisseur (page Infrastructure
   des agents). Règle de la plateforme : 1 100 crédits par dollar.
   - GPT-5.6 Luna : 220 / 22 / 1 320 crédits par million de jetons ; GPT-6 Luna : 110 / 11 / 550.
     Environnement : 6,6 par minute (bac à sable OpenAI de 4 Go, $0,12 les 20 min). Importer `gpt-6-luna`
     depuis le catalogue (absent d'Portia 5.0.0).
   - Claude Sonnet 5 : 2 200 / 220 / 11 000, cache 2 750 et 4 400, 0,024444 par seconde,
     11 par recherche web.
3. Autoriser ces modèles dans les forfaits concernés (l'autorisation vaut aussi pour le chat).
4. Créer les Agents dans `/admin/agents`.
5. Ouvrir les espaces au moteur des Agents : un espace non admis ne voit aucun Agent.

## Recette déjà faite, en local

Avec un compte **non administrateur**, membre invité de l'espace : Agent OpenAI et Agent
Claude depuis le chat, les deux modes d'autorisation, pièce jointe lue, livrable dans le
fil et en Bibliothèque, question de suite, automatisme créé, activé, exécuté, suspendu et
supprimé.

Fiabilité du dépôt des livrables : **gpt-5.6-luna 4 sur 4**, Claude Sonnet 5 à chaque
essai, gpt-5.4-mini 2 sur 4 (écrit le fichier dans son terminal, où il est perdu) — c'est
pourquoi l'Agent OpenAI est passé sur Luna.

## Défauts trouvés et corrigés pendant la recette

- Un membre invité était refusé par tous les Agents (aucune ligne dans
  `workspace_membership`).
- Le chat générait le document lui-même au lieu de passer la main à l'Agent choisi.
- La relance « dépose ton livrable » n'était envoyée qu'une seule fois par espace.
- Un automatisme partait sans les documents de sa conversation.
- Le suivi d'un travail s'arrêtait pendant que le serveur le relançait.
- « Annuler » sur une carte n'annulait que dans le navigateur.
- Une création de session coupée par le réseau attendait la limite de dix minutes.
- Deux appels au fournisseur dans la même seconde faisaient croire le travail abandonné.

## Le Chat sans Agent (25 décembre 2026)

- Une réponse commencée est finie par le serveur, même page fermée ; la conversation rouverte la suit toutes les
  trois secondes. Une conversation temporaire, elle, s'arrête avec sa page. « Arrêter » passe par
  `POST /api/ai/conversations/{cid}/stop`, garde les mots déjà écrits et libère la conversation aussitôt.
- Toutes les actions à valider d'un même tour sont demandées ensemble. Chacune reçoit sa décision et, pour un refus,
  un motif facultatif ; elles partent en une seule réponse : `{"calls": {"<id>": {"decision", "reason"}}}`.
  Une action coupée par un arrêt du serveur n'est jamais refaite.
- Un document joint est nommé au modèle et se lit en entier, par pages de 30 000 caractères. Si son indexation est en
  panne, le message part quand même.
- Toutes les photos du dernier message qui en contient sont envoyées au modèle.
- Un service relié qui a trop d'outils pour la demande : le modèle cherche ceux qui manquent
  (`find_connector_tools`). Les mots d'une recherche web partent tels que le modèle les a choisis.
- Un outil en panne : le modèle est invité à essayer autrement ; l'erreur technique reste dans le journal.

## Vérifications

2 985 tests unitaires PHP et 731 tests front passent. `docs/openapi.json` et
`docs/admin-openapi.json` sont à jour.
