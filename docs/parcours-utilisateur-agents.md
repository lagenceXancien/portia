# Parcours utilisateur des Agents

État au 22 septembre 2026 (refonte « L'Agent devient une capacité du chat », lots 1 à 6).

## Principe

L'utilisateur reste dans sa conversation. Quand une demande exige d'**agir** plutôt que de répondre, le chat mobilise un Agent ; le travail et ses livrables reviennent dans la même conversation, qui continue.

| Notion | Ce que c'est pour l'utilisateur |
| --- | --- |
| **Chat** | L'interface. On y discute, on y réfléchit, on y fait agir. |
| **Agent** | Une capacité d'exécution définie par l'administration (`/admin/agents`) : nom, rôle, actions, modes permis, espaces. |
| **Livrable** | Le fichier que l'Agent rend. Il apparaît dans la réponse, dans la Bibliothèque et dans le dossier de la conversation. |
| **Automatisme** | Un travail qu'un Agent refait seul à intervalle régulier, créé depuis une conversation. |
| **Dossier** | Le contexte de travail choisi dans le composeur ; l'Agent le lit et y range ses livrables. |

Le mot « mission » n'apparaît plus côté utilisateur : c'est l'enregistrement interne du moteur d'exécution.

## Faire travailler un Agent

1. L'utilisateur écrit sa demande dans le chat. Il peut laisser « Agent : automatique » ou choisir un Agent dans le menu du composeur.
2. Le LLM du chat appelle l'outil `call_agent` avec l'Agent et un brief.
3. Selon le mode choisi dans le composeur :
   - **Demander mon accord** : une carte apparaît dans la réponse (Agent, travail prévu, coût estimé) avec **Lancer** / **Annuler**.
   - **Décider pour moi** / **Accès complet** : le travail part directement.
4. La carte montre l'état de l'Agent ; son travail (étapes, questions, validations, livrables) s'affiche à la suite de la réponse. **Arrêter** reste disponible tant qu'il tourne.
5. Au tour suivant, le chat connaît le travail de l'Agent et son livrable : on peut en parler, le corriger, le prolonger.

Les pièces jointes au message et le dossier choisi sont transmis à l'Agent. Une conversation temporaire ne mobilise jamais d'Agent.

## Créer un automatisme

1. L'utilisateur demande une répétition : « refais ce rapport chaque lundi à 9h ».
2. Le chat appelle `schedule_agent` : une carte **À activer** montre l'Agent, le travail, le rythme (heure, jour, semaine), la première exécution et l'échéance (90 jours par défaut, un an au plus).
3. Rien ne tourne avant **Activer**. Cet accord devient le mandat daté sous lequel l'automatisme travaille sans témoin. L'Agent doit autoriser « Accès complet ».
4. Chaque exécution s'écrit dans la conversation d'origine : une ligne « Automatisme · … » puis la carte de l'Agent avec son travail.
5. La page **Automatismes** (menu de gauche) liste les automatismes : mettre en pause, reprendre (le rythme est conservé), supprimer (l'accord est retiré).

## Quand quelque chose bloque

| Situation | Ce que voit l'utilisateur | Ce qu'il peut faire |
| --- | --- | --- |
| Crédits de l'espace épuisés | « Les crédits de votre espace sont épuisés… » | Ajouter des crédits, puis **Continuer** |
| Budget prévu du travail atteint | « Le budget prévu pour ce travail est atteint… » | **Continuer** (nouvelle tranche) |
| Clé du moteur absente | Refus immédiat, sans réservation de crédits | Prévenir l'administrateur |
| Moteur en panne ou saturé | « Le service de l'Agent ne répond pas… rien n'a été facturé » | Réessayer plus tard |
| Agent retiré ou fermé à l'espace | « Cet agent n'est plus actif… » | Choisir un autre Agent |
| Accès à un document perdu | Le travail s'arrête et le dit | Reprendre avec les documents encore accessibles |
| Mode non permis par l'Agent | « Cet Agent n'autorise pas ce mode… » | Changer de mode dans le composeur |

## Livrables

L'Agent dépose ses fichiers avec l'action « Déposer un livrable ». Si sa réponse annonce un fichier sans l'avoir déposé, le moteur le lui redemande une fois avant de clore le travail.

## Ce qui a disparu

- Les assistants « en mode agent » et leur éditeur.
- « Nouvelle mission », la sélection d'agent séparée et la page « Missions récentes ».
- La composition d'une configuration d'agent par l'utilisateur.
