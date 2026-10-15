# Plan — fiabilité et expérience agentique du chat

État au 25 septembre 2026. Ce document est un plan produit et technique issu d'un essai réel de Claude Code Desktop (espace Portia), de Claude Code Web et d'Avatawork local. Il ne valide pas encore les parcours d'erreur par une panne provoquée.

## Objectif

Permettre à une personne de parler naturellement dans un seul fil. Le chat répond directement aux questions, confie une action à un Agent lorsque c'est utile, rend son activité compréhensible, et permet de reprendre ou corriger le travail sans perdre le contexte. Les livrables doivent s'ouvrir, se modifier et se réutiliser depuis le fil et son Canvas dans le panneau droit. Les Studios restent des outils spécialisés selon le format.

## Observations datées

| Parcours | Observation | Conséquence |
| --- | --- | --- |
| Claude Code Desktop, Portia | Une demande en langage courant démarre dans le même fil. La première action est nommée, avec temps écoulé et activité des outils. Le composeur reste visible pendant le travail, puis la réponse structurée arrive dans le même fil. | L'utilisateur voit immédiatement que le système travaille et sur quoi. |
| Claude Code Web, dépôt Avatawork | Les phrases d'intention arrivent pendant l'exécution ; les appels d'outils sont résumés puis développables, avec sortie technique en second niveau. La réponse finale garde les liens vers les fichiers. | Le détail est disponible sans envahir la conversation. |
| Avatawork, chat simple | La réponse courte est correcte. Avant le premier texte, les états « Préparation de la réponse » puis « Connexion au modèle » s'affichent sous le nom AW - Chat. | Le chat sait déjà signaler l'attente, mais pas encore une activité suffisamment concrète. |
| Avatawork, passation automatique | Une demande de mini-rapport déclenche Rapports. AW - Chat annonce la passation et le brief apparaît. L'Agent est ensuite « attend son tour », puis « réfléchit ». Le panneau Suivi peut rester sur un squelette pendant cette phase. | La transition fonctionne techniquement, mais produit un temps mort perceptible. |
| Avatawork, précision pendant l'exécution | La précision a été mise en file. En cliquant « Envoyer maintenant » au moment où le premier Agent terminait, un toast « Transmis à l'Agent » est apparu et le même texte est devenu un nouveau message de chat ; ce dernier a lancé une seconde tâche Rapports. | La destination et l'effet d'un message sont ambigus lors du changement d'état. Le risque de double traitement doit être vérifié. |
| Avatawork, livraison | Un fichier Markdown a été déposé, puis une version 2 après la précision. Les liens et les versions apparaissent dans le fil et dans Suivi. | La continuité et la livraison existent ; il faut les rendre plus naturelles et éditables. |

La demande Portia était en lecture seule. Aucun parcours de panne, de reprise ou de livraison de fichier n'a été provoqué dans Claude Desktop ; la comparaison de ces points repose sur Avatawork et sur le code local.

## Priorités de réalisation

### P0 — Une transition sans trou et sans doublon

1. **Un état de tour unique, durable.** Modéliser le parcours `message reçu → chat répond / prépare une délégation → tâche acceptée → en file → active → attend une personne / reprend → livrée / échouée / arrêtée`. Chaque transition garde un identifiant de tour, de délégation et de message. Le navigateur peut reconstruire cet état après rechargement.
2. **Accusé immédiat de passation.** Dès que `call_agent` revient, afficher une ligne compacte « Je confie … à Rapports », puis « Préparation de l'espace », « En attente d'un créneau » ou l'action réelle. La carte et le panneau lisent la même source d'état ; le panneau ne montre pas seulement un squelette quand la tâche est en file.
3. **Acheminement atomique des précisions.** Au moment de l'envoi, réserver la destination (`agent actif`, `prochaine réponse du chat` ou `nouvelle tâche`) côté serveur avec clé d'idempotence. Si l'Agent se termine pendant l'envoi, répondre explicitement « Cette précision sera traitée dans le chat » et ne pas émettre un succès trompeur. Une précision ne doit jamais partir sur deux chemins.
4. **Reprise sûre après interruption.** Sur réseau coupé, rechargement, expiration de session ou création fournisseur incertaine, réconcilier avant de proposer un nouvel essai. Afficher ce qui est conservé (brief, étapes, fichiers, coûts) et une action de reprise adaptée ; ne jamais relancer silencieusement une action externe dont l'issue est inconnue.

**Critère P0 :** sur les scénarios de concurrence et de coupure, une demande produit au plus une tâche et chaque précision a une destination visible ; aucun livrable ni coût ne disparaît après rechargement.

### P1 — Un chat vivant pendant le travail

1. **Hiérarchie progressive de l'activité.** Dans le fil : une phrase courante sur l'action présente, un indicateur actif perceptible, le nom de l'Agent et l'attente éventuelle. Au second niveau : étapes regroupées et outils résumés. Au troisième : arguments, commandes et sorties techniques. Ne montrer du raisonnement interne que les résumés explicitement destinés à l'utilisateur.
2. **Libérer le composeur.** Distinguer clairement « Parler au chat », « Préciser le travail en cours » et « Ajouter à la file ». Préserver les pièces jointes et le brouillon. Une question ordinaire doit pouvoir recevoir une réponse pendant qu'un Agent travaille si elle n'interfère pas avec son contexte.
3. **Panneau Travail à la demande et synchronisé.** Le fil doit suffire pour comprendre l'état. Le panneau suit l'étape choisie, montre l'attente réelle et laisse revenir au direct. Son ouverture automatique doit être testée sur grand écran et mobile ; l'utilisateur peut fermer le panneau sans perdre l'état.
4. **Langage cohérent.** Le chat parle à la première personne, annonce les conséquences d'une délégation, puis raconte le résultat. Les libellés « Agent », « assistant », « tâche », « version » et « livrable » doivent désigner des choses stables.

**Critère P1 :** dans une séance observée, une personne peut dire en moins de quelques secondes qui travaille, ce qu'il fait, si une action est attendue et où ira son prochain message, sans ouvrir le panneau.

### P2 — Des livrables utilisables dans les surfaces existantes

1. **Contrat de livrable typé.** Chaque sortie déclare format, version, origine, source et opérations permises. L'affichage dans le chat choisit automatiquement une vignette, un aperçu, un éditeur ou un lien vers la surface adaptée.
2. **Canvas du chat pour les textes.** Un rapport ou brouillon produit par Agent doit s'ouvrir dans le panneau droit depuis sa carte ; une demande « corrige ce passage » cible la version active et montre le changement avant l'enregistrement. La version précédente reste accessible.
3. **Canvas du chat pour les médias.** Une image ou vidéo livrée propose un aperçu dans le même panneau droit. Le Studio correspondant reste accessible pour les opérations spécialisées, avec un retour vers la conversation. Le transfert explicite préserve les contrôles d'accès et n'envoie pas d'URL fournisseur ou de contexte privé inutile.
4. **Suite de conversation informée.** Le chat reçoit le résumé du travail et les identifiants des versions, afin que « améliore le rapport » ou « utilise cette image » désigne le bon objet sans redemander son emplacement.

**Critère P2 :** à partir d'un livrable dans le chat, l'utilisateur peut l'ouvrir, le modifier et revenir au fil ; la version et l'emplacement sont reconnaissables à chaque étape.

## Points d'ancrage dans le code

- `src/AgentWork/Infrastructure/Chat/AgentToolProvider.php` : décision de délégation, brief, création de proposition et lancement. Vérifier les temps et états entre `call_agent`, `MissionPreparations` et la première activité du fournisseur.
- `resources/assets/js/app/chat.js` : état de génération, file locale, `sendQueuedNow`, `flushQueue`, suivi automatique et dépôt du message. Le changement de destination lors de la fin de tâche doit être rendu atomique.
- `resources/assets/js/app/agent-thread.js` : projection de la mission dans le message, activité, erreurs, reprise et flux d'événements. Faire converger les états affichés avec ceux du serveur.
- `resources/assets/js/app/agent-message.js` et `resources/views/snippets/chat/side-panel.twig` : présentation des étapes, outils, fichiers et panneau Suivi.
- `resources/assets/js/app/chat-handoff.js` : transfert d'un composeur hébergé vers le chat. Vérifier les tickets consommés lors de coupures ou de retour arrière.
- `src/AgentWork/Application/MissionRunner.php`, `MissionRecovery.php` et `MissionService.php` : réconciliation, idempotence et reprise côté moteur.
- `resources/assets/js/app/canvas.js` et `resources/views/snippets/canvas.twig` : Canvas du panneau droit ; `visual-studio.jsx` et les passerelles Studios : outils spécialisés accessibles depuis le fil.

## Recette à exécuter par lot

1. Conversation simple → délégation automatique → premier état visible → action détaillée → livrable → question de suite.
2. Précision envoyée avant, pendant et juste après la transition `running → succeeded` ; un seul effet et une destination exacte à chaque fois.
3. Rechargement à chaque étape, perte puis retour du réseau, session fournisseur créée tardivement, événements dupliqués ou reçus dans le désordre.
4. Question, approbation, budget atteint, accès révoqué, erreur d'outil récupérable, erreur définitive, arrêt demandé.
5. Fichier texte, image ou vidéo dans le Canvas du panneau droit ; nouvelle version du texte et retour au chat, sur bureau et mobile. Vérifier ensuite le passage au Studio spécialisé.

Instrumenter au minimum le délai `envoi → accusé`, `passation → premier état utile`, le pourcentage de temps en état muet, les reprises réussies, les doubles créations, les messages mal acheminés et le taux de livrables effectivement ouverts ou modifiés.

## Ordre conseillé

Traiter P0 et son banc de scénarios de concurrence en premier. Ensuite réaliser P1 sur le même modèle d'état. Enfin brancher le Canvas du chat et les Studios via le contrat de livrable P2. Une recette utilisateur courte après chaque lot doit vérifier la fluidité perçue, en complément des tests techniques.

## Avancement du premier lot

- **P0 partiel :** le serveur relit l'état de la mission dans la transaction qui reçoit une précision et refuse une mission achevée. Une précision déjà acceptée avec la même clé reste reconnue même après la fin de la mission. La file du navigateur verrouille un envoi en cours, conserve les messages après rechargement et ne rejoue pas automatiquement une réponse réseau incertaine. Une clé d'idempotence d'un geste incertain survit au rechargement de l'onglet, indexée par l'empreinte de la demande. Si la réponse HTTP disparaît, le client consulte le reçu durable de la commande ; le suivi relit aussi ces reçus après rechargement et pendant ses rafraîchissements. Les tests couvrent la course `running → succeeded`, le rejeu et ces reçus.
- **P1 partiel :** le composeur propose explicitement Chat, précision à l'Agent ou envoi après le travail. Une réponse du chat peut commencer pendant une tâche Agent ; son bouton d'arrêt ne coupe plus cette tâche. Le panneau Suivi affiche l'état réel de l'attente au lieu d'un squelette.
- **P2 partiel, état initial :** les nouveaux fichiers `.md` et `.txt` UTF-8 de 2 Mio ou moins ont été conservés comme originaux téléchargeables et reliés à l'éditeur séparé. Les images et vidéos ont été reliées au Studio visuel ou au Studio spécialisé. Cette interprétation du « canva » a ensuite été corrigée dans la section de rectification ci-dessous.

Restent à réaliser : contrat de livrable et versions unifiés, retour explicite des Studios spécialisés au fil et recette de pannes et de reprise sur une mission réelle. La compilation, les tests ciblés, le contrôle visuel du composeur et l'ouverture d'une image de Bibliothèque dans Canva avec bouton d'ajout et retour au chat ont été exécutés ; l'ajout effectif au canva et les parcours restants ne sont pas encore validés de bout en bout.

## Avancement du deuxième lot

- **Versions et contrat :** les nouveaux fichiers capturés, déposés en texte ou remis depuis les générations Image/Vidéo portent `format`, `version`, `lineage_id`, `previous_artifact_id` et `source_item_id`. Une version augmente seulement quand la mission a reçu comme source un livrable de même nom ; deux travaux sans lien gardent chacun leur propre lignée. L'API de lecture des livrables ajoute leur mission d'origine et les opérations autorisées après contrôle d'accès. Le chat transmet maintenant les identifiants des livrables au tour suivant. Les anciennes pièces, sans provenance persistée, ne reçoivent pas un numéro de version inventé.
- **Édition et navigation :** les dépôts Markdown et TXT par l'outil `deposit_deliverable` ont été reliés à l'éditeur séparé ; leur original reste téléchargeable. Les cartes indiquent le format et la version disponibles, et le panneau Livrables relie à la version précédente lorsqu'elle est accessible. Les Studios Image et Vidéo ont un retour explicite au chat d'origine. Le badge de fin de tâche ouvre le travail dans le panneau Suivi sans appeler « version » le rang de la mission. Le raccordement ultérieur au Canvas du chat est décrit ci-dessous.
- **Recette réelle :** les deux Studios ont montré le lien de retour. Un projet distinct, « Recette agentique 2026-09-25 » (`01a0d9b1-d8df-7241-8dff-3c7aac6aa4c3`), a reçu l'image de Bibliothèque `01a0cd0a-889c-725a-832a-b8e1c79f4699` comme nœud « Image source » ; le nœud est resté visible après rechargement. Aucune génération payante n'a été lancée.
- **Mesure :** l'observabilité agrégée publie le délai moyen entre une mission du chat et le premier item d'Agent sur 24 heures, ainsi que le nombre de précisions rejetées sur cette période. Les tests vérifient qu'aucun contenu privé n'est exporté avec ces mesures.

Restent ouverts : valider sur une mission réelle la coupure réseau, la reprise fournisseur et l'acheminement aux frontières d'état sans consommer de crédits non prévus ; mesurer aussi l'accusé de passation, le temps muet et l'ouverture effective des livrables ; tester la fluidité complète sur mobile. Les anciennes pièces ne sont pas migrées vers le nouveau contrat de versions.

## Rectification : « canva » désigne le Canvas du chat

Le panneau Canvas à droite du chat est la surface demandée. Les livrables Agent ne proposent plus de lien vers le Studio visuel : l'ouverture principale reste dans le Canvas du chat et les actions spécialisées mènent au Studio Image ou Vidéo.

- Les nouveaux livrables Agent Markdown et TXT sont copiés dans un document Canvas de la même conversation, avec accès à son historique de versions. Le fichier original reste téléchargeable. Les anciens fichiers texte sont importés dans ce Canvas à leur première ouverture.
- Les cartes du fil et le panneau Livrables ouvrent ce document dans le panneau droit. Les images et vidéos y ouvrent un aperçu dans ce même panneau ; les Studios Image et Vidéo restent des actions distinctes. L'opération d'API `chat_canvas` désigne ce panneau, sans ambiguïté avec le Studio visuel.
- Une modification enregistrée dans le Canvas est la version utilisée comme source lorsque l'utilisateur demande à l'Agent de poursuivre le travail. Les autorisations de la conversation, du livrable et du document sont vérifiées avant l'import et l'ouverture.

La validation automatisée couvre la création, la réouverture, la version, l'utilisation comme source et l'aperçu média. La recette visuelle du clic dans une session réelle reste à refaire après reconnexion à Avatawork : la session navigateur a expiré pendant cette vérification.

## Lot suivant — interruptions et destination des messages

- Une précision envoyée à l'Agent reçoit un identifiant de mission et une clé d'idempotence conservés avec son texte dans la file locale. Après coupure ou rechargement, l'action « Vérifier l'envoi » reprend **la même commande** ; elle ne transforme pas silencieusement ce message en nouvelle demande de chat.
- Les précisions lancées directement depuis le composeur utilisent aussi cette file durable. Si l'Agent a terminé avant de les accepter, le texte revient dans le composeur du chat. Les entrées dont la réponse est incertaine restent visibles et ne peuvent pas être effacées par l'action « Vider la file » avant clarification.
- Un message programmé « Après le travail » reste dans la file pendant son envoi au chat, avec la clé du tour conservée. S'il faut vérifier l'envoi après rechargement, le même tour est repris ; le texte n'apparaît pas à la fois comme brouillon et comme message en attente.
- Pour la création d'une session fournisseur, un 429 explicite permet un nouvel essai après vérification. Une coupure ou un HTTP 5xx reste en réconciliation : une liste de sessions vide ne suffit plus à déclencher une deuxième session potentiellement facturée. Le chat explique que le démarrage doit être vérifié.
- Si l'utilisateur demande l'arrêt ou si le délai expire pendant cette réconciliation, la mission ne se déclare pas annulée avant d'avoir identifié la session distante. Cela évite d'ouvrir une nouvelle tentative alors que l'ancienne pourrait encore agir.

Les tests automatisés couvrent l'acceptation tardive, le rejet après fin de mission, le rechargement avec réponse perdue, le maintien des clés Agent et chat au nouvel essai, le 429 et les réponses ambiguës. Il reste à simuler ces coupures dans une session Avatawork authentifiée et à vérifier visuellement les libellés de destination.

## Lot suivant — attente lisible

- Le chat et la carte de travail décrivent maintenant le même état : en attente d'un créneau, connexion au fournisseur, vérification d'un démarrage incertain, préparation de l'espace, session prête en attente de la première activité, action en cours ou poursuite sans nouvel événement. Une action terminée ne reste plus affichée comme action actuelle.
- Le chronomètre du travail reste visible ; après 20 secondes sans nouvelle activité enregistrée, le chat indique l'âge de la dernière activité. La carte n'utilise plus « réfléchit » comme explication générique pendant la connexion ou l'attente.
- Les métriques agrégées sur 24 heures distinguent le délai moyen jusqu'à la session fournisseur prête et jusqu'au premier item de l'Agent. Elles comptent les travaux sans premier item après 15 secondes et les travaux actifs sans progrès enregistré depuis 30 secondes. Aucun prompt, identifiant de personne ou nom de fichier n'est exporté.

Reste à vérifier sur une session authentifiée le rendu pendant une vraie file d'attente et une longue action fournisseur ; les seuils de 15, 20 et 30 secondes pourront ensuite être ajustés selon les mesures observées.

## Lot suivant — mobile et retour au fil

- Sur téléphone, le panneau Travail et le Canvas du chat occupent toute la largeur de l'écran. Le Canvas réorganise sa barre d'actions sur deux lignes lorsque la place manque ; sa fermeture ramène au fil.
- Les Studios Image, Vidéo et visuel affichent un lien de retour vers la conversation d'origine avec une cible tactile d'au moins 44 px. Dans le Studio visuel, ce lien est placé avant les commandes du projet.
- Le scénario mobile authentifié vérifie l'absence de débordement du chat, l'ouverture et la fermeture du panneau Travail, la largeur du panneau, puis un aller-retour entre le fil et les trois Studios.

Sur Chrome à 390 × 844 px, le panneau Travail a été vu sur toute la largeur après rechargement. Les liens « Retour au chat » du Studio visuel, d'Image et de Vidéo ont chacun ramené à la même conversation. Le fil authentifié `01a0d8e6-231a-70d3-a032-b0cf52691c0a` contient deux livrables Markdown Agent. Le premier clic sur un ancien livrable renvoyait HTTP 500 parce que le cache de routes n'avait pas été reconstruit après l'ajout de la route POST `/api/missions/{missionId}/artifacts/{artifactId}/canvas`. `php bin/console app:cache:warm` a réenregistré cette route. Après actualisation du fil, le premier clic a importé le rapport, affiché son contenu dans le Canvas sur mobile et la fermeture du panneau a ramené à la même conversation. La version actualisée s'est aussi ouverte dans le Canvas. Le scénario Playwright authentifié reste prêt pour la prochaine exécution du banc de recette.
