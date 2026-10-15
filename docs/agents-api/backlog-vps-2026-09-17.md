# Backlog — préparer la recette de l'Agent IA sur VPS — 17 septembre 2026

## Où on en est

L'agent fonctionne en local contre la vraie API OpenAI : pièces jointes, livrables, relance d'une demande terminée, arrêt, demandes d'accord, les quatre modes (Demander mon accord, Décider pour moi, Accès complet, Planifier) et reprise après les pannes d'OpenAI. Les tests automatiques passent (PHP AgentWork et WorkFolder, 675 tests JavaScript). Le code est sur la branche `codex/recette-fiabilite-modules`, pas encore poussé.

Ce qui manque n'est plus du code de l'agent : c'est le serveur, la façon de le mettre à jour, et quelques décisions. Ce backlog liste ce qu'on peut préparer **en local** pour que l'installation sur le VPS soit une simple copie.

Règle de suivi : un point n'est **fait** que lorsque toutes ses cases « Terminé quand » sont cochées, avec la preuve indiquée (commande, écran, valeur en base). Tailles S / M / L : ordre de grandeur relatif, pas un engagement.

## Vue d'ensemble

| # | Point | Lot | Qui | Dépend de | État | Taille |
|---|---|---|---|---|---|---|
| V1 | Faux serveur Linux qui reproduit le VPS (Docker) | A · Répétition | Claude | Docker Desktop | À faire | M |
| V2 | Script d'installation, de mise à jour et de retour arrière | A · Répétition | Claude | V1 | À faire | M |
| V3 | Refaire les parcours réels sur le faux serveur | A · Répétition | Claude | V2 | À faire | S |
| V4 | Tests de pannes (agent, Temporal, base, OpenAI) | B · Robustesse | Claude | V3 | À faire | M |
| V5 | Plusieurs demandes en même temps, mesure des ressources | B · Robustesse | Claude | V3 | À faire | M |
| V6 | Crédits facturés comparés à la consommation OpenAI | B · Robustesse | Claude | — | À faire | S |
| V7 | Sauvegarde puis restauration complète | B · Robustesse | Claude | V1 | À faire | S |
| C1 | Tester avec un membre non administrateur | C · Droits et connexions | Yves + Claude | compte membre | À faire | S |
| C2 | Une vraie action extérieure avec accord (Gmail, Microsoft ou SharePoint) | C · Droits et connexions | Yves + Claude | compte de test | À faire | M |
| C3 | Branchement « sécurisé » des actions via une adresse HTTPS (optionnel) | C · Droits et connexions | Claude | accord tunnel | À faire | M |
| D1 | Durées de conservation | D · Décisions | Yves | — | À décider | S |
| D2 | Plafond de crédits des premières demandes | D · Décisions | Yves | — | À décider | S |
| D3 | Espaces pilotes | D · Décisions | Yves | — | À décider | S |
| D4 | Durée maximale d'attente d'un accord | D · Décisions | Yves | — | À décider | S |
| D5 | Commander le VPS et donner l'accès | D · Décisions | Yves | — | À faire | S |
| L1 | Relecture, envoi de la branche et demande de fusion | E · Livraison | Claude | accord pour pousser | À faire | S |
| L2 | Mettre à jour la documentation d'exploitation | E · Livraison | Claude | V2, D1 | À faire | S |
| M1 | Montage final des vidéos de l'Agent (plans, voix off, musique) | F · Production vidéo | Claude | — | Fait (Agent Claude) | L |

---

## Lot A — Répétition du VPS en local

### V1 — Faux serveur Linux qui reproduit le VPS — **à faire**

**Pourquoi.** Le PC de travail est sous Windows ; le VPS sera sous Linux. Droits sur les fichiers, extensions PHP (`intl` sert aux noms de fichiers accentués), chemins, minuteries `systemd` : ces écarts ne se voient qu'une fois sur place.

**À faire.** Un environnement Docker jetable (Ubuntu, comme le VPS) avec PHP-FPM, MySQL, Temporal, RoadRunner et les trois services de `deploy/agent-work/` ; réglages repris de `config/agent-work/recette.example.json` (1 mission à la fois, `mcp_url` vide, étape `recette`).

**Terminé quand :**

- [ ] Une commande unique démarre l'environnement et une autre le détruit sans rien laisser.
- [ ] `php bin/console app:missions:diagnostics --provider` répond sans échec depuis le conteneur.
- [ ] Les services `avatawork-missions`, `avatawork-missions-events` et la minuterie de dispatch tournent, et `temporal task-queue describe` montre des pollers sur `avatawork-missions-v1`.
- [ ] L'application répond sur une adresse locale et la connexion fonctionne.

### V2 — Script d'installation, de mise à jour et de retour arrière — **à faire**

**Pourquoi.** Le programme de l'agent garde en mémoire le code chargé à son démarrage. La chaîne de déploiement actuelle (hébergement mutualisé) ne le relance pas : après une mise à jour, l'ancien code continuerait de tourner. C'est le piège rencontré en local le 17/09.

**À faire.** Un script qui installe une version, applique les migrations, relance proprement les services de l'agent (après la fin des tâches en cours), vérifie leur santé, et sait revenir à la version précédente.

**Terminé quand :**

- [ ] Installation complète sur le faux serveur à partir de zéro.
- [ ] Mise à jour : une modification visible du code est bien active dans les demandes après le script (vérifiée par une demande réelle).
- [ ] Une demande en cours pendant la mise à jour se termine sans doublon d'action ni de facturation.
- [ ] Retour arrière vers la version précédente testé.

### V3 — Refaire les parcours réels sur le faux serveur — **à faire**

**Terminé quand :**

- [ ] Pièce jointe au nom accentué, livrable créé puis téléchargé avec son nom d'origine.
- [ ] Relance dans la même conversation qui reprend le livrable précédent.
- [ ] Arrêt en cours de route.
- [ ] Écriture dans un dossier client : accord, refus avec consigne, « Ne plus me demander ».
- [ ] Modes « Décider pour moi » et « Planifier ».
- [ ] Une panne OpenAI « no active turn » relancée automatiquement (`provider_tool_retries` renseigné).

---

## Lot B — Robustesse

### V4 — Tests de pannes — **à faire**

**À faire.** Couper, pendant une demande en cours : le service de l'agent, Temporal, MySQL, puis l'accès réseau à OpenAI. S'appuyer sur `scripts/qa-agents-temporal.mjs`.

**Terminé quand :**

- [ ] Après chaque coupure, la demande reprend ou s'arrête avec un motif lisible.
- [ ] Aucune action exécutée deux fois, aucun crédit facturé deux fois (vérifié en base).
- [ ] Aucune demande ne reste bloquée sans que l'écran d'exploitation le montre.

### V5 — Plusieurs demandes en même temps — **à faire**

**À faire.** Passer la limite à 2 puis 3 demandes simultanées, lancer des demandes depuis deux conversations, mesurer mémoire et processeur.

**Terminé quand :**

- [ ] Les demandes au-delà de la limite attendent leur tour puis démarrent.
- [ ] Mesures relevées (mémoire, processeur, durée) et comparées au VPS prévu (1 processeur, 4 Go).
- [ ] Recommandation écrite sur la limite à régler pour la recette.

### V6 — Crédits facturés comparés à la consommation OpenAI — **à faire**

**Terminé quand :**

- [ ] Pour 5 demandes réelles, écart relevé entre crédits facturés et coût OpenAI (tableau de bord OpenAI, projet « Avatawork Agents »).
- [ ] Tout écart au-delà de l'arrondi expliqué ou corrigé.

**Constat du 23/09.** Sur 7 jours, $85,20 des $85,97 OpenAI sont des conteneurs « 4 Go », pas des jetons : une session gardait son bac à sable en vie environ une heure après le dernier tour (≈ $0,34 par session ; 123 sessions le 17/09). Corrigé : la session est supprimée dès que le travail est fini et facturé ; tarif du bac à sable passé de 1,65 (1 Go) à 6,6 crédits par minute (4 Go, $0,12 les 20 min × 1 100). À vérifier sur 5 demandes : le coût conteneur d'OpenAI suit maintenant les minutes facturées.

### V7 — Sauvegarde puis restauration complète — **à faire**

**Terminé quand :**

- [ ] `bin/missions-backup.php` sauvegarde base et fichiers privés du faux serveur.
- [ ] Restauration dans un environnement neuf : une demande terminée et son livrable sont consultables.

---

## Lot C — Droits et connexions

### C1 — Tester avec un membre non administrateur — **à faire**

**Pourquoi.** Tous les tests réels ont été faits avec un compte administrateur.

**Besoin d'Yves.** Inviter un compte membre dans l'espace de test (ou me dire lequel utiliser).

**Terminé quand :**

- [ ] Le membre utilise un assistant partagé en mode agent.
- [ ] Il ne voit pas les demandes d'un autre membre ni leurs livrables privés.
- [ ] Dans une conversation partagée, qui peut autoriser une action est conforme aux règles.

### C2 — Une vraie action extérieure avec accord — **à faire**

**Pourquoi.** Seules des écritures internes (dossiers de travail) ont été testées en réel. Les connexions Microsoft, SharePoint et Composio ne l'ont jamais été.

**Besoin d'Yves.** Un compte de test connecté (par exemple une boîte Gmail de test).

**Terminé quand :**

- [ ] L'action demande l'accord et affiche le compte utilisé.
- [ ] Après accord, l'action est faite une seule fois et visible chez le service extérieur.
- [ ] Un refus n'envoie rien.

### C3 — Branchement « sécurisé » des actions (optionnel) — **à faire**

**Pourquoi.** Le réglage prévu pour la recette (`mcp_url` vide) est celui testé. Le branchement par passerelle MCP avec coffre-fort, prévu plus tard, n'a jamais tourné en réel.

**Besoin d'Yves.** Autoriser un tunnel HTTPS temporaire vers le PC (par exemple Cloudflare).

**Terminé quand :**

- [ ] Une demande exécute une action par la passerelle MCP.
- [ ] La relance après panne OpenAI fonctionne aussi dans ce mode.

---

## Lot D — Décisions

### D1 — Durées de conservation — **à décider**

Combien de temps garder : les traces, les sessions chez OpenAI, les éléments comptables, les livrables. Sans ces durées, rien n'est jamais nettoyé (obligatoire avant la production, pas pour la recette).

- [ ] Quatre durées fixées et inscrites dans le profil de recette.

### D2 — Plafond de crédits des premières demandes — **à décider**

- [ ] Montant fixé pour les demandes de recette.

### D3 — Espaces pilotes — **à décider**

- [ ] Liste des espaces autorisés sur le VPS (`workspace_ids`).

### D4 — Durée maximale d'attente d'un accord — **à décider**

Depuis le 17/09, l'attente d'un accord ne compte plus dans la limite de durée. Une demande sans espace de fichiers peut donc attendre indéfiniment.

- [ ] Choix : attente illimitée, ou arrêt après une durée à fixer.
- [ ] Si arrêt : implémenté et testé.

### D5 — Commander le VPS et donner l'accès — **à faire**

Hostinger KVM 1, Royaume-Uni (voir `operations.md`). L'hébergement mutualisé de la préversion ne peut pas faire tourner l'agent.

- [ ] VPS commandé.
- [ ] Accès SSH fourni.

---

## Lot E — Livraison

### L1 — Relecture, envoi de la branche et demande de fusion — **à faire**

**Besoin d'Yves.** Accord pour pousser la branche et ouvrir la demande de fusion.

- [ ] Branche poussée, demande de fusion ouverte avec le résumé des corrections du 16 et du 17/09.
- [ ] Contrôles automatiques verts.

### L2 — Mettre à jour la documentation d'exploitation — **à faire**

- [ ] `operations.md` décrit le script de V2 et la procédure de mise à jour.
- [ ] `closure-status.md` renvoie vers ce backlog et à la campagne de recette VPS.

---

## Lot F — Production vidéo

### M1 — Montage final des vidéos de l'Agent — **fait sans VPS pour l'Agent Claude** (23/09)

Le bac à sable des Agents Claude a ffmpeg : l'action `mount_takes` y monte les prises, l'Agent assemble le film et l'écrit dans `/mnt/session/outputs/`, qui revient comme livrable lisible dans le fil (essai réel du 23/09 : diaporama 9:16 de 15 s, 3 images et une musique). Ce qui suit ne vaut plus que pour un montage côté serveur (Agent OpenAI, ou films longs).

Aujourd'hui, l'Agent « Production vidéo » livre dans la conversation les plans animés, la voix off, la musique et un `plan-de-montage.md` (ordre, durées, voix calée sur les plans, niveau de la musique). Il ne livre pas le film assemblé : le code ne contient aucun outil de montage (pas de ffmpeg), et l'hébergement mutualisé de la préversion ne peut pas en faire tourner un.

**À faire sur le VPS :**

- Installer ffmpeg sur le serveur (et dans le faux serveur de V1).
- Une action d'Agent `assemble_video` : prend les `take_id` des plans, de la voix off et de la musique dans l'ordre du plan de montage, enchaîne les plans, pose la voix, baisse la musique sous la voix, et dépose le film comme livrable.
- Le montage tourne hors du tour de l'Agent (file d'attente ou Temporal), comme une génération : son résultat revient par le veilleur des médias.
- Mesurer le coût machine sur le VPS prévu (1 processeur, 4 Go) pour un film de 30 s en 9:16, et décider s'il est facturé en crédits.

**Terminé quand :**

- [ ] Sur le faux serveur, un Agent livre un film de 30 s assemblé à partir de 3 plans, d'une voix off et d'une musique.
- [ ] Durée et mémoire du montage relevées ; le VPS tient deux montages en même temps.
- [ ] Un montage raté (fichier manquant, ffmpeg absent) est signalé à l'Agent sans bloquer le travail.

---

## Ordre conseillé

1. **V1 et V2** : le faux serveur et le script, qui évitent les surprises le jour J.
2. **V3, V4 et V5** : parcours, pannes, charge.
3. **V6, V7, C1** : coûts, sauvegarde, droits.
4. En parallèle, côté Yves : **D1 à D5**, puis **C2** et **C3** selon les comptes disponibles.
5. **L1 et L2** pour clore.
6. **M1** une fois le VPS en place : montage final des vidéos de l'Agent.
