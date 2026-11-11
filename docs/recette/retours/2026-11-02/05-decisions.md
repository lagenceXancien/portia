# Décisions à prendre · Recette 02/11

Cette note reprend, pour chaque lot de changements (une « PR »), les points ouverts pendant la relecture. Dès que tu valides un lot, il part en ligne automatiquement, pour tous les utilisateurs.
Tu n'as besoin de lire que la partie « À toi de décider ». Pour chaque point, réponds avec l'option choisie (A, B ou C). Si tu ne réponds pas, j'applique ma recommandation.
Le reste, c'est ce que je ferai, sauf si tu me dis le contraire.

Chaque point suit le même plan : ce que change le lot et le problème (« En clair »), pourquoi il faut décider avant la mise en ligne, les options, puis ma recommandation.

**Règle suivie (mise à jour du 10/11).** Une PR fait son ticket de la recette du 02/11, et rien d'autre. Cette note ne garde donc que les points que le texte du ticket demande, ou qui découlent directement de ce qu'il demande. Tout le reste (problèmes plus anciens trouvés en chemin, prix que le ticket ne demande pas, nettoyages, fonctions en plus, outillage) est parti dans la recette du 09/11, [01 Backlog des risques](../2026-11-09/01-backlog.md) (dossier « recette 09-11 risques »). La liste de ce qui est parti est en bas de la note, avec le ticket où le retrouver.

Deux mots reviennent souvent :
- **Une référence**, c'est un fichier que l'utilisateur ajoute pour guider la génération : la photo d'un personnage, un clip qui montre un mouvement, un son.
- **fal.ai**, c'est le fournisseur qui fait tourner la plupart des modèles pour Portia. Il nous facture chaque génération.

## Décisions prises le 10/11

| PR | Décision | Ticket |
|---|---|---|
| PR2 | **A** : les références restent, avec l'avertissement, et une bordure jaune-orange sur les vignettes en trop (elles restent atténuées). | A1 [#227](https://github.com/lagenceX/portia/issues/227) · Constat : « La recette veut qu'elles restent, avec un simple avertissement si le nouveau modèle en accepte moins. » |
| PR4 | **A** : un seul bouton « Remixer », en haut. | C1 [#233](https://github.com/lagenceX/portia/issues/233) · étapes 1 et 2 |
| PR7 | **Facturer** les références en plus de H3 et H3 Max, dans la PR7 (pas de limite à 5 images). L'issue R-A2 [#237](https://github.com/lagenceX/portia/issues/237) fait doublon et sera fermée une fois la facturation faite. | B2 [#231](https://github.com/lagenceX/portia/issues/231) · étape 5 : « Mettre à jour le tarif si l'adresse « référence » coûte autrement. » |
| PR8 | **B**, comme le demande le ticket : « Réfs N » affiche le maximum de références que le modèle accepte vraiment (ticket B1 : « maximum »), pas l'addition des zones. | C3 [#235](https://github.com/lagenceX/portia/issues/235) · étape 3 : « références (« Réfs 9 » ou « Sans réf. ») » |
| PR3 | **A** : Portia garde une copie des vidéos (128 Mo max) et des sons (50 Mo max) de référence, pour que « Remixer » remette tout. La branche le fait déjà. Durée de conservation, plafond et confidentialité : R-B10 [#250](https://github.com/lagenceX/portia/issues/250). | A2 [#228](https://github.com/lagenceX/portia/issues/228) · Constat : « toutes les références dans le même ordre » |

## À toi de décider

### Argent / facturation

#### Les références en plus sur MiniMax H3 ne sont pas facturées (PR7)

**Ticket :** B2 ([#231](https://github.com/lagenceX/portia/issues/231)) — étape 5 de Ce qu'il faut faire : « Mettre à jour le tarif si l'adresse « référence » coûte autrement. »
**Lié :** R-A2 ([#237](https://github.com/lagenceX/portia/issues/237)) — garde la facturation des références au-delà de la franchise, et la levée plus tard de la limite de 5 images sur H3.

**En clair.** Ce lot permet d'ajouter des références aux vidéos MiniMax H3 et H3 Max : jusqu'à 9 images, et sur H3 jusqu'à 3 vidéos et 3 sons.
Portia facture ces vidéos à la seconde. Le prix ne bouge pas, qu'il y ait 0 ou 9 références. Mais fal.ai, lui, nous ferait payer certaines références en plus :
- Sur H3, chaque image après la 5e nous coûterait 0,08 $. Un utilisateur qui envoie 9 images paie les mêmes crédits qu'avec 5. Portia, elle, paie 4 × 0,08 = 0,32 $ de plus à fal.ai pour cette vidéo, sans le refacturer.
- Sur H3 Max, chaque vidéo inclut un quota gratuit, partagé entre toutes les références. Il couvre 4 images carrées. Chaque image carrée en plus coûte environ 0,02 $ ; les vidéos et les sons de référence consomment aussi le quota, selon leur durée (un son coûte environ 80 « tokens » par seconde), tout comme les images de départ, de milieu et de fin. Exemple : 9 images carrées, sans vidéo ni son, coûtent environ 5 × 0,02 = 0,10 $ de plus.
Ces prix sont vérifiés sur les pages fal.ai du 10/11 ([H3](https://fal.ai/models/minimax/h3/reference-to-video) : « the first 5 reference images are free and each additional image costs $0.08 » ; [H3 Max](https://fal.ai/models/minimax/h3-max/reference-to-video) : « Each request includes 4,096 reference tokens… additional usage costs $0.02 per 1,000 tokens »). La page de H3 ne parle d'aucun supplément pour les vidéos et les sons de référence.

**Pourquoi maintenant.** Dès la mise en ligne, Portia paierait ce surcoût sur chaque vidéo concernée.

**Les options.**
- A. Mettre en ligne tel quel : Portia perd jusqu'à 0,32 $ par vidéo H3 qui a plus de 5 images. Sur H3 Max, la perte est plus faible : environ 0,10 $ avec 9 images, davantage si l'utilisateur ajoute aussi des vidéos ou des sons de référence.
- B. Mettre en ligne, mais limiter H3 à 5 images de référence. L'utilisateur voit « 5 images maximum ». Portia ne perd plus rien sur les images, mais l'utilisateur a moins de choix. H3 Max garde ses 9 images.
- C. Ne pas mettre en ligne tant que Portia ne sait pas facturer des crédits en plus pour chaque référence. Rien n'est perdu, mais la fonction attend, sans date.

**Ma recommandation.** B. Les prix sont maintenant confirmés sur le site de fal.ai, donc la limite de 5 images sur H3 évite toute perte. Après le premier mois, on regarde ce que H3 Max nous a coûté sur la facture de fal.ai, pour décider s'il faut le limiter aussi. Je garde de côté le travail pour faire payer les références en plus.

**À noter (ticket B2).** Le ticket B2 demande lui-même de « mettre à jour le tarif si l'adresse « référence » coûte autrement », et c'est le cas sur les deux modèles. Avec B, H3 est réglé, mais H3 Max reste ouvert dans ce ticket : pour fermer B2, il faut soit faire payer le supplément H3 Max dans la PR7, soit limiter H3 Max pour qu'il ne dépasse jamais le quota (difficile, car les images de départ et de fin consomment aussi le quota). Seule la suite, lever plus tard la limite de 5 images sur H3, reste dans le ticket R-A2 de la recette du 09/11. Si tu veux sortir H3 Max du ticket B2, dis-le explicitement.

### Ce que voit l'utilisateur

#### Quel chiffre afficher pour le nombre de références d'un modèle (PR8)

**Ticket :** C3 ([#235](https://github.com/lagenceX/portia/issues/235)) — étape 3 de Ce qu'il faut faire : « Lignes compactes : nom et version, puis 2 ou 3 repères seulement : références (« Réfs 9 » ou « Sans réf. »), coût en crédits, image ou vidéo. »

**En clair.** Ce lot ajoute le nouveau sélecteur de modèles. À côté de chaque modèle, il affiche « Réfs » suivi d'un chiffre : le nombre de références qu'on peut ajouter.
Le problème : ce chiffre additionne toutes les zones d'ajout de fichiers du studio, même quand deux zones alimentent la même chose. Exemple avec Kling 4.0, en mode Création : le studio montre deux zones « Images de référence » de 10 images chacune. Le sélecteur affiche donc « Réfs 20 ». Mais Kling ne reçoit au plus que 10 images en tout. Sa propre description le dit : « jusqu'à 10 images et 5 vidéos de référence ». En mode Référence, une zone « Vidéos de référence » s'ajoute, et le chiffre monte à « Réfs 25 ».
Ton ticket donnait l'exemple « Réfs 9 ». Je ne retrouve ce chiffre sur aucun modèle.

**Pourquoi maintenant.** Les utilisateurs verront ce chiffre sur chaque modèle dès la mise en ligne. Aujourd'hui, il promet plus que ce que le modèle accepte.

**Les options.**
- A. Garder l'addition (« Réfs 20 ») : c'est trompeur, car un utilisateur qui met 20 images n'en voit partir que 10.
- B. Afficher ce que le modèle accepte vraiment (« Réfs 10 » pour Kling 4.0 en Création, « Réfs 15 » en Référence : 10 images et 5 vidéos). Ça suit l'esprit de ton ticket.
- C. Afficher le détail, par exemple « 10 images + 5 vidéos ». C'est le plus clair, mais la ligne est plus chargée.

**Ma recommandation.** B. Si ton « Réfs 9 » visait un modèle précis, dis-moi lequel.

#### Les références restent quand on choisit un template ou qu'on change de mode (PR2)

**Ticket :** A1 ([#227](https://github.com/lagenceX/portia/issues/227)) — Constat : « La recette veut qu'elles restent, avec un simple avertissement si le nouveau modèle en accepte moins. »
**Lié :** R-C6 ([#255](https://github.com/lagenceX/portia/issues/255)) — garde le signalement des références gardées qui ne partiront pas, dont le message « Vos 3 images sont gardées » si tu choisis C.

**En clair.** Avant ce lot, changer de modèle ou de mode effaçait les références déjà ajoutées. Or chaque template choisit lui-même son modèle : choisir un template effaçait donc aussi les références. Avec ce lot, elles restent.
Exemple : un utilisateur ajoute 3 photos de son produit, puis clique sur le template « Packshot studio ». Ses 3 photos restent à l'écran. Si le modèle du template accepte des photos de référence, elles partent avec la génération, dans la limite qu'il accepte. S'il n'en accepte que 2, la 3e reste à l'écran mais ne part pas, et le message demandé par le ticket le signale (« Ce modèle accepte 2 références : seules les 2 premières seront envoyées »). S'il n'en accepte aucune, aucune ne part.
Trois cas restent comme avant :
- Le bouton « Nouveau » efface tout. Si l'utilisateur regarde déjà un résultat et choisit un template, Portia fait d'abord « Nouveau » : tout est effacé.
- « Modifier » sur une image générée ne garde que l'image à modifier.
- Dans le Studio image, l'image à modifier s'efface quand on quitte le mode « Modifier ».

**Pourquoi maintenant.** Les utilisateurs verront ce changement dès la mise en ligne. Garder les images ne coûte rien à Portia. Mais un utilisateur qui oublie ses anciennes photos et lance un template les envoie avec, et paie une génération ratée.

**Les options.**
- A. Garder partout (la PR telle quelle) : l'utilisateur ne perd jamais ses images, mais il peut envoyer d'anciennes photos sans le vouloir. C'est ce que demande le ticket A1.
- B. Vider les références quand on choisit un template, et les garder dans les autres cas : un template repart de zéro, comme avant. Cela s'écarte du ticket A1, qu'il faudrait modifier.
- C. Garder, et afficher un petit message « Vos 3 images sont gardées » quand on applique un template. Ce message n'est pas demandé par le ticket A1 : si tu le choisis, il rejoint le ticket R-C6 de la recette du 09/11.

**Ma recommandation.** A. Le but de la correction est de ne plus faire perdre son travail à l'utilisateur. Les images restent visibles, et un clic suffit pour les retirer.

#### Le bouton Remixer : seulement en haut, ou aussi sous le média ? (PR4)

**Ticket :** C1 ([#233](https://github.com/lagenceX/portia/issues/233)) — étapes 1 et 2 de Ce qu'il faut faire : « Placer « Remixer » dans la ligne du titre, à droite du statut « Génération en cours », et au même endroit quand la génération est terminée. » et « Le retirer de la rangée du bas pour ne pas l'avoir deux fois. »

**En clair.** Le bouton « Remixer » reprend le texte et les réglages d'une création pour en lancer une variante. Avant, il était dans la rangée de boutons sous l'image ou la vidéo, à côté de « Nouveau » et « Modifier ». Avec ce lot, il quitte cette rangée :
- pendant une génération (Studios Image et Vidéo), il est en haut, sur la même ligne que « Génération en cours… » ;
- une fois le résultat prêt (Image, Vidéo et Musique), il est sur sa propre ligne, juste au-dessus du résultat.

Un utilisateur habitué à le trouver sous son image devra regarder plus haut. Avantage : on le voit sans faire défiler la page. Je l'ai vérifié dans le Studio image, sur ordinateur et sur téléphone, mais pas encore dans les Studios Vidéo et Musique.

**Pourquoi maintenant.** C'est ce que les utilisateurs verront dès la mise en ligne. Si tu ne dis rien, c'est la version « seulement en haut » qui part.

**Les options.**
- A. Seulement en haut (la PR telle quelle) : un seul bouton, visible sans défiler, mais il quitte sa place habituelle.
- B. En haut et sous le média : personne ne perd ses repères, mais le même bouton apparaît deux fois.
- C. Seulement sous le média, comme avant : il faut toujours faire défiler la page pour le trouver.

**Ma recommandation.** A. C'est ce que demandait la recette, et un seul bouton évite de se demander si les deux font la même chose. Avant la mise en ligne, je vérifie aussi les Studios Vidéo et Musique dans un navigateur. Le ticket demande aussi de faire valider l'emplacement par Marc-Aurèle, qui prépare l'interface finale.

### Données et stockage

#### Garder une copie des vidéos et des sons de référence (PR3)

**Ticket :** A2 ([#228](https://github.com/lagenceX/portia/issues/228)) — Constat : « Attendu : le prompt, toutes les références dans le même ordre, le modèle, le format, la qualité, le fond et les autres options. »
**Lié :** R-B10 ([#250](https://github.com/lagenceX/portia/issues/250)) — garde la durée de conservation des copies, le plafond de stockage, la politique de confidentialité, l'adresse devinée et le suivi de la place prise.

**En clair.** Avec ce lot, « Remixer » remet le texte, les réglages et aussi les fichiers que l'utilisateur avait ajoutés. Pour cela, Portia doit garder une copie de ces fichiers. Elle le faisait déjà pour les images. Désormais, elle garde aussi les vidéos (jusqu'à 128 Mo chacune) et les sons (jusqu'à 50 Mo chacun) envoyés comme références. Avant, ces vidéos et ces sons partaient chez fal.ai et Portia n'en gardait rien.
Exemple : un utilisateur envoie 3 vidéos de 100 Mo avec le modèle vidéo Seedance. Portia stocke 300 Mo de plus, à ses frais. Si un modèle accepte vraiment 10 vidéos (c'est à confirmer), une seule génération peut peser environ 1,3 Go.
- Les copies sont effacées quand l'utilisateur supprime la génération, et jamais avant.
- Un fichier plus gros que ces limites, ou d'un type non reconnu, n'est pas gardé. Il manque alors au Remix, sans message : le message « les références n'ont pas été gardées » ne s'affiche que si aucun fichier n'a été gardé. C'est une limite connue du ticket A2, que je note dans le ticket.
- Seules les générations faites après la mise en ligne sont concernées.

**Pourquoi maintenant.** Les copies commencent dès la mise en ligne. Sans elles, « Remixer » ne peut pas remettre une vidéo ou un son de référence, et le ticket A2 (« toutes les références dans le même ordre ») n'est pas tenu pour ces modèles.

**Les options.**
- A. Accepter : « Remixer » remet tout, y compris les vidéos et les sons.
- C. Ne pas garder les vidéos ni les sons : on revient aux images seules, et « Remixer » prévient l'utilisateur qu'il doit les ajouter de nouveau. Le ticket A2 n'est alors pas tenu pour les modèles qui prennent des vidéos ou des sons de référence.

**Ma recommandation.** A. C'est la seule façon de tenir le ticket. La durée de conservation (l'ancienne option B, 30 jours par défaut), l'absence de plafond de stockage, la mention dans la politique de confidentialité (RGPD), la vérification qu'une adresse devinée n'ouvre pas une copie, et le suivi hebdomadaire de la place prise ne sont pas demandés par le ticket : ils sont partis dans le ticket R-B10 de la recette du 09/11. Tu peux décider de ne pas mettre en ligne la PR3 avant que R-B10 soit fait.

## Je m'en charge, sauf avis contraire

| PR | Ticket | Sujet | Ce que je ferai |
|---|---|---|---|
| PR1 | A2 [#228](https://github.com/lagenceX/portia/issues/228) · C'est fini quand : « envoie les mêmes paramètres et les mêmes fichiers que l'originale » | Essais manquants sur le Remix | Je fais un Remix de 5 minutes dans les Studios Image et Vidéo avant la mise en ligne. Deux cas ne sont pas couverts par les tests automatiques. |
| PR2 | A1 [#227](https://github.com/lagenceX/portia/issues/227) · étape 4 : « Ce modèle accepte 2 références : seules les 2 premières seront envoyées » | Message « accepte 1 références » | J'écris la phrase au singulier, et j'affiche la vraie limite (aujourd'hui, le chiffre peut être faux dans le Studio vidéo). |
| PR3 | A2 [#228](https://github.com/lagenceX/portia/issues/228) · étape 6 : « Les références de cette génération n'ont pas été conservées » | Remixer une ancienne génération (images et vidéos) | Je garde le message « Les références de cette génération n'ont pas été gardées », au lieu d'une image qui manque sans explication. Je teste sur une vraie ancienne génération. |
| PR4 | C1 [#233](https://github.com/lagenceX/portia/issues/233) · C'est fini quand : « pendant et après la génération, en Image, Vidéo et Musique » | Musique : pas de Remixer pendant la composition | Je laisse comme ça : il n'y a encore aucun morceau à remixer, et la demande reste écrite dans la zone de saisie. |
| PR4 | C1 [#233](https://github.com/lagenceX/portia/issues/233) · titre du backlog : « Backlog des retours de recette du 02/11 » | Date de recette dans nos notes internes (09/11 ou 02/11) | C'est le 02/11 (le ticket C1 vient du backlog du 02/11). Je corrige les commentaires du code ajoutés par la PR. |
| PR5 | C2 [#234](https://github.com/lagenceX/portia/issues/234) · Cause trouvée : « Marque (ByteDance, Google, Kuaishou…) : absente. » | Ranger les modèles par fabricant dans le sélecteur | J'applique le ticket C2 tel qu'il est écrit : la marque est le fabricant (Kling sous « Kuaishou », Seedream et Seedance sous « ByteDance », FLUX sous « Black Forest Labs », Wan sous « Alibaba »). Le son garde « Musique » et « Bruitage » : le ticket ne parle que des modèles image et vidéo, donc je ne lis la marque que pour eux. Rien ne change à l'écran avant la PR8. |
| PR5 | C2 [#234](https://github.com/lagenceX/portia/issues/234) · étape 3 : « en copiant un modèle proche de la même famille » | Place de Nano Banana 2 et 2.1 | Je les laisse à côté de Nano Banana Pro, au lieu de tout en bas. Je corrige la description de la PR, qui disait à tort qu'ils « apparaissent ». |
| PR5 | C2 [#234](https://github.com/lagenceX/portia/issues/234) · étape 2 : « Les dates viennent de la page fal ou de l'annonce du fournisseur. » | Mois de sortie incertains (Minimax video-01, Seedream 4, Pika 2.2) | Je garde les mois retenus, avec leur source (page fal ou annonce du fournisseur). Ils servent seulement à trier la liste à partir de la PR8, et jamais au calcul des crédits. |
| PR5 | C2 [#234](https://github.com/lagenceX/portia/issues/234) · étape 5 : « si un modèle image ou vidéo actif n'a pas `brand`, `family` ou `released` » | Modèles récents sans date de sortie | Le ticket C2 exige une date pour chaque modèle image ou vidéo actif. J'ajoute donc dans la PR5, avant la mise en ligne de la PR8, le vrai mois de sortie trouvé chez les fournisseurs, sans inventer de date : entre autres Wan 3.0, Seedance 2.5, FLUX 3, GPT Image 2.5 et Nano Banana 2.1. |
| PR6 | B1 [#230](https://github.com/lagenceX/portia/issues/230) · Constat : « références acceptées (oui/non, maximum, type) » | Étiquette des modèles à une seule image | J'écris « départ » au lieu de « départ/fin » dans notre tableau interne pour les 19 modèles concernés. |
| PR6 | B1 [#230](https://github.com/lagenceX/portia/issues/230) · Constat : « références acceptées (oui/non, maximum, type) » | Kling v3 Standard et Pro | Je les garde en « référence » dans le tableau interne : les 2 premières images servent de départ et de fin, les suivantes de personnages ou d'objets. |
| PR7 | B2 [#231](https://github.com/lagenceX/portia/issues/231) · étapes 1 et 3 : « tester, et sinon afficher un avertissement » | H3 Max : images de départ ou de fin en même temps que des références | Je vérifie si fal.ai accepte ce mélange sur H3 Max. Si non, je le bloque, comme sur H3. |
| PR8 | C3 [#235](https://github.com/lagenceX/portia/issues/235) · étape 5 : « Mémoriser les groupes ouverts dans le navigateur. » | Groupes de marques repliés à l'ouverture | Je les laisse repliés, sauf la marque du modèle choisi et les groupes ouverts la dernière fois sur le même appareil. |
| PR8 | C3 [#235](https://github.com/lagenceX/portia/issues/235) · étape 4 : « Entrée choisit le premier résultat. » | Touche Entrée dans la recherche | Je garde le comportement : Entrée choisit le premier résultat inclus dans le forfait de l'utilisateur. S'il n'y en a aucun, rien n'est choisi. |
| PR9 Kling | B3 [#232](https://github.com/lagenceX/portia/issues/232) · Ce qu'il faut faire : « tester une vraie génération sur la recette » | Kling O3 4K : 4 images nommées dans le texte | Ce lot donne à O3 4K le réglage qui, dès que le texte contient « @Element1 », envoie chaque image deux fois : 4 images en font 8, au-delà des 7 que fal.ai accepte, et la vidéo échoue. Soit j'envoie chaque image une seule fois et je compte les images avant l'envoi, soit je n'active pas ce réglage sur O3 4K. Le même défaut existe déjà sur O3 Pro et O3 Standard : ça, c'est le ticket R-A5 de la recette du 09/11. |
| PR9 divers | B3 [#232](https://github.com/lagenceX/portia/issues/232) · Ce qu'il faut faire : « même méthode qu'en B2 », « vérifier le choix d'adresse » | Video-01 : image de départ et sujet de référence ensemble | Je garde le refus côté serveur (aucun crédit n'est perdu). Je bloque aussi ce cas dans le studio, avec le même réglage que pour H3, puisque le ticket demande « même méthode qu'en B2 ». Le message en français n'est pas encore visible de l'utilisateur : c'est le ticket R-B3. Dis-moi si tu préfères lire le ticket au plus strict : le blocage dans le studio partirait alors dans la recette du 09/11. |
| PR9 Grok | B3 [#232](https://github.com/lagenceX/portia/issues/232) · Ce qu'il faut faire : « ajouter la zone au registre avec la bonne limite et le bon type » | Nom de la case « Images de référence » | Je garde ce nom, comme sur les autres modèles qui marchent pareil. |

### Ce qui manque encore pour que chaque ticket soit fini

Ces points sont demandés par le texte des tickets, et ne sont pas encore faits dans les branches.

| PR | Ticket | Ce qui manque | Ce que je ferai |
|---|---|---|---|
| PR2 | A1 [#227](https://github.com/lagenceX/portia/issues/227) · C'est fini quand : « Un scénario du banc e2e refait la recette ci-dessus. » | Scénario du banc e2e et vérifications dans un navigateur (ticket A1) | J'ajoute le scénario e2e qui refait la recette, et je vérifie dans un navigateur : la requête ne contient qu'une image avec un modèle à 1 référence (onglet Réseau), et l'aller-retour FLUX 3 → modèle à 1 référence → FLUX 3 garde le prompt et les 4 références, dans le même ordre. |
| PR2 | A1 [#227](https://github.com/lagenceX/portia/issues/227) · étape 6 : « la vidéo source et le son source » | Une vidéo source gardée bloque la Bibliothèque | Une vidéo source gardée mais pas utilisée par le modèle empêche encore de choisir dans la Bibliothèque. Ce défaut vient du changement demandé par le ticket : je le corrige dans la PR2. |
| PR2 | A1 [#227](https://github.com/lagenceX/portia/issues/227) · étape 2 : « Supprimer le `reset()` en double » | Le réglage remis à zéro en double (étape 2 du ticket A1) | Le ticket demande de supprimer la remise à zéro en double. La PR la garde, déclenchée par le changement de modèle. Je la supprime, ou j'explique dans la PR pourquoi la garder. |
| PR2 | A1 [#227](https://github.com/lagenceX/portia/issues/227) · Cause trouvée : « demander le parcours exact pour le reproduire » | Prompt encore vidé ? | Le ticket A1 dit : si la recette voit encore un prompt vidé, demander le parcours exact. Je le demande aux testeurs. Ce qu'on trouverait ferait l'objet d'un nouveau ticket. |
| PR2 | A1 [#227](https://github.com/lagenceX/portia/issues/227) · titre du backlog : « Backlog des retours de recette du 02/11 » | Mauvaise date dans les commentaires | Plusieurs commentaires du code de la PR2 disent « recette 09/11 ». Je les corrige en 02/11 (ticket A1). |
| PR3 | A2 [#228](https://github.com/lagenceX/portia/issues/228) · étape 2 et C'est fini quand : « Un test PHPUnit vérifie que `storeAll()` numérote les fichiers dans l'ordre reçu. » | Ordre des fichiers et test PHPUnit (ticket A2) | Le ticket demande une position pour chaque fichier gardé, avec un test. La vérification a montré que l'ordre est déjà le bon. Soit j'ajoute la position et le test, soit je note dans le ticket que ce point du plan est corrigé, avant de fermer A2. |
| PR3 | A2 [#228](https://github.com/lagenceX/portia/issues/228) · C'est fini quand : « Même vérification en vidéo avec des images clés, puis avec une vidéo source. » ; A3 [#229](https://github.com/lagenceX/portia/issues/229) · C'est fini quand : « l'éditeur de documents » | Scénarios e2e et éditeur de documents (tickets A2 et A3) | J'ajoute les scénarios e2e demandés (image avec 3 références, vidéo avec images clés, vidéo avec une vidéo source), et je vérifie le Remix depuis l'éditeur de documents, comme le demande A3. |
| PR3 | A2 [#228](https://github.com/lagenceX/portia/issues/228) · C'est fini quand : « les mêmes paramètres et les mêmes fichiers que l'originale » | Masque de retouche oublié au Remix | La PR ne remet jamais le masque de retouche. Le ticket demande d'envoyer « les mêmes fichiers que l'originale » : je retire cette exception, après un test qui vérifie que le masque part bien. |
| PR3 | A2 [#228](https://github.com/lagenceX/portia/issues/228) · étape 6 : « n'ont pas été conservées » | Mots et dates | Le message dit « gardées » là où le ticket dit « conservées » : je reprends le mot du ticket. Un commentaire du code dit « recette 09/11 » : je le corrige en 02/11. |
| PR4 | C1 [#233](https://github.com/lagenceX/portia/issues/233) · C'est fini quand : « pendant et après la génération » | État « Préparation… » sans Remixer | Juste après l'envoi, les Studios Image et Vidéo montrent « Préparation… » sans bouton Remixer, comme la Musique pendant la composition. Je l'ajoute, ou je l'écris dans la PR comme un écart accepté pour les trois Studios. |
| PR4 | C1 [#233](https://github.com/lagenceX/portia/issues/233) · C'est fini quand : « Une capture de chaque cas est jointe à la PR. » | Captures demandées par le ticket C1 | Il manque les captures des Studios Vidéo et Musique (ordinateur et téléphone, pendant et après la génération). Je les joins à la PR, avec celles du Studio image. |
| PR5 | C2 [#234](https://github.com/lagenceX/portia/issues/234) · étapes 1, 3 et 5 : « Un test fait échouer le banc si un modèle image ou vidéo actif n'a pas `brand`, `family` ou `released`. » | Ce que le ticket C2 demande et qui manque | Ajouter la marque, la version et la date au schéma du registre ; ajouter le bloc produit aux 29 modèles qui n'en ont pas encore ; remplir les 22 versions et les 41 dates qui manquent ; faire échouer le test pour chaque modèle sans marque, famille ou date (au lieu d'un seuil global), dans le test PHP et dans le script d'audit. |
| PR5 | C2 [#234](https://github.com/lagenceX/portia/issues/234) · étape 1 et C'est fini quand : « rien ne change encore à l'écran » | La marque est rangée au mauvais endroit | La PR a écrit la marque de 14 modèles dans le nom du fournisseur, que l'écran affiche déjà (par exemple « StabilityAI » devient « Stability AI » dans la fenêtre de choix). Le ticket demande un champ « marque » à part et « rien ne change encore à l'écran ». Je déplace la marque dans ce champ et je laisse le nom du fournisseur comme avant. |
| PR6 | B1 [#230](https://github.com/lagenceX/portia/issues/230) · Constat : « références acceptées (oui/non, maximum, type) » | Le type des images et des images clés manque dans le tableau | Le tableau affiche le type seulement pour certaines zones. Je l'ajoute pour toutes, comme le demande le ticket B1. Je mets aussi à jour la description de la PR et le test pour « départ ». |
| PR6 | B1 [#230](https://github.com/lagenceX/portia/issues/230) · C'est fini quand : « la liste des écarts avec l'API est écrite, et Yves l'a relue » | Liste des écarts et relecture par Yves (ticket B1) | J'écris la liste des écarts entre le registre et fal.ai (dont Veo 3.1 Fast et Kling 3 4K), je la fais relire par Yves, et le tableau remplace l'annexe du backlog dans Obsidian. |
| PR7 | B2 [#231](https://github.com/lagenceX/portia/issues/231) · C'est fini quand : « requête vers `reference-to-video` visible dans les journaux » | Génération de recette sur H3 | Une vraie génération avec une référence, l'appel vers l'adresse « référence » visible dans les journaux, la référence visible dans le résultat. |
| PR7 | B2 [#231](https://github.com/lagenceX/portia/issues/231) · étape 3 : « tester, et sinon afficher un avertissement » | Mélange images clés et références sur H3 | La PR bloque ce mélange sur H3 sans l'avoir testé. Je fais la génération test qui le justifie. |
| PR7 | B2 [#231](https://github.com/lagenceX/portia/issues/231) · étape 5 : « Mettre à jour le tarif si l'adresse « référence » coûte autrement. » | Prix de base de l'adresse « référence » | Je vérifie que le prix à la seconde de l'adresse « référence » de H3 et H3 Max est le même que celui de l'adresse texte, et je le note dans la PR. |
| PR7 | B2 [#231](https://github.com/lagenceX/portia/issues/231) · étape 4 : « le refus de mêler `target_audio_url` et sons de référence » | Son à suivre et sons de référence | Le ticket demande de ne pas mêler les deux. C'est respecté parce que le son à suivre n'est pas proposé. Je l'écris dans la PR. |
| PR8 | C3 [#235](https://github.com/lagenceX/portia/issues/235) · C'est fini quand : « Captures sur ordinateur et sur mobile, dans les deux thèmes » | Captures et test utilisateur (ticket C3) | Captures sur ordinateur et téléphone, dans les deux thèmes. Test : trouver le dernier Kling en moins de 3 secondes sans faire défiler, avec des modèles épinglés en haut de la liste. |
| PR9 (Kling, Wan, divers, Grok) | B3 [#232](https://github.com/lagenceX/portia/issues/232) · Ce qu'il faut faire : « tester une vraie génération sur la recette » | Une vraie génération sur la recette (ticket B3) | Le ticket la demande pour chaque famille, et aucune n'a été faite : une génération avec références par famille, avec l'adresse « référence » visible dans les journaux. Pour Wan 3.0, c'est la vidéo avec 15 s de références prévue au départ (environ 2 $). |
| PR9 (toutes les familles) | B3 [#232](https://github.com/lagenceX/portia/issues/232) · C'est fini quand : « chaque écart restant a une raison écrite » | Une raison écrite pour chaque écart restant (ticket B3) | Je recopie dans la liste des écarts de B1 la raison de chaque écart qui reste : les autres cartes Kling (pas de référence chez fal, ou adresse « elements » abandonnée) ; Wan (images clés et références impossibles ensemble ; durée des clips, voir R-B4) ; Pika (fal.ai a supprimé ses adresses, donc Pikascenes n'a plus lieu d'être), Ray 3.2, Marey, Hunyuan, Video-01 Director et Live ; Grok Video 1.5 Lite (xAI n'accepte aucune référence) et les sons de référence Grok. |
| PR9 Grok | B3 [#232](https://github.com/lagenceX/portia/issues/232) · Ce qu'il faut faire : « avec la bonne limite et le bon type » | Images en trop et commentaire trompeur | Les images au-delà de la limite sont écartées sans message : je l'écris dans la PR. Je corrige le commentaire du code qui cache que le nombre d'images sert à facturer le supplément. |

## Sorti de la recette du 02/11

Ces points ne sont pas demandés par le ticket de leur PR. Ils sont dans la recette du 09/11, [01 Backlog des risques](../2026-11-09/01-backlog.md) (dossier « recette 09-11 risques »).
- PR9 Grok · Supplément « tarif image » multiplié par le nombre d'images de référence (option A si la PR part telle quelle ; recommandation : le mettre à 0, car xAI ne facture que les secondes) → **R-B9** ([#249](https://github.com/lagenceX/portia/issues/249)) (existant, décision ajoutée le 10/11). Aucune phrase du ticket B3 ne parle de prix : ce n'est pas une décision du 02/11.

- PR9 Wan · Wan 3.0 : les secondes des vidéos de référence ne sont pas comptées dans les crédits mis de côté → **R-B8** ([#248](https://github.com/lagenceX/portia/issues/248)) (nouveau). La vraie génération de test, elle, reste dans le ticket B3 (voir plus haut).
- PR9 divers · MiniMax Video-01 facturé à la seconde chez nous, à la vidéo chez fal.ai → **R-B7** ([#247](https://github.com/lagenceX/portia/issues/247)) (nouveau).
- PR9 divers · Prix de l'adresse « sujet de référence » (0,50 $ la vidéo sur les deux adresses de Video-01) : le ticket B3 ne parle pas de prix → **R-B7** ([#247](https://github.com/lagenceX/portia/issues/247)) (nouveau), qui note déjà ce prix.
- PR9 Kling · Vérifier que nos crédits couvrent les 0,42 $/s de Kling O3 4K et Kling 3 4K → **R-B7** ([#247](https://github.com/lagenceX/portia/issues/247)) (nouveau). Le prix des vidéos comme éléments, plus tard → **R-B1** ([#241](https://github.com/lagenceX/portia/issues/241)).
- PR3 · Durée de conservation des copies, plafond de stockage, politique de confidentialité, adresse devinée, suivi de la place prise → **R-B10** ([#250](https://github.com/lagenceX/portia/issues/250)) (nouveau).
- PR9 Grok · Crédits mis de côté au lancement (prix des images) → **R-B9** ([#249](https://github.com/lagenceX/portia/issues/249)) (nouveau).
- PR9 Grok · « @image5 » alors qu'il n'y a que 2 images → **R-C8** ([#257](https://github.com/lagenceX/portia/issues/257)) (nouveau).
- PR9 Grok · Signaler dans le studio le passage en 720p et à 10 s → **R-C8** ([#257](https://github.com/lagenceX/portia/issues/257)) (nouveau).
- PR9 Grok · Avec 2 images sans citation, Grok 1.5 les prend comme départ et fin → **R-C9** ([#258](https://github.com/lagenceX/portia/issues/258)) (nouveau).
- PR9 Grok · Description de Grok Video (« transformer une vidéo existante », accents cassés) → **R-C7** ([#256](https://github.com/lagenceX/portia/issues/256)) (nouveau).
- PR9 Grok · Fonctions xAI pas encore proposées (images à un moment précis, sons de référence, image de départ en plus des références, retouche, prolongation) → **R-C9** ([#258](https://github.com/lagenceX/portia/issues/258)) (nouveau).
- PR2 · Message « 2 images ne seront pas envoyées avec ce modèle » (zone absente du nouveau modèle) → **R-C6** ([#255](https://github.com/lagenceX/portia/issues/255)) (nouveau). Le message demandé par le ticket A1 est déjà dans la PR.
- PR2 · Nettoyage interne d'un calcul inutilisé → « Points relevés en passant » du 09/11 (aucun ticket).
- PR1 · Faire un essai de Remix à chaque ajout de modèle → **R-C5** ([#254](https://github.com/lagenceX/portia/issues/254)) (nouveau).
- PR1 · Le Remix ne ramène pas l'image de bibliothèque ni l'image retouchée → ne part pas : c'est le reste du ticket A2 ([#228](https://github.com/lagenceX/portia/issues/228)), fait par la PR3. La ligne « pour plus tard » est retirée.
- PR6 · Veo 3.1 Fast : 10 images acceptées, 2 gérées → **R-A4** ([#239](https://github.com/lagenceX/portia/issues/239)) (nouveau).
- PR6 · Contrôle du catalogue trop vague sur les formats de fichiers → **R-B6** ([#246](https://github.com/lagenceX/portia/issues/246)) (existant).
- PR7 · Citer une référence dans le texte (l'aide dans le studio) → **R-C1** ([#259](https://github.com/lagenceX/portia/issues/259)) (existant). La génération test reste dans B2.
- PR7 · Descriptions de H3 et H3 Max → **R-C2** ([#251](https://github.com/lagenceX/portia/issues/251)) (existant).
- PR7 · Durée des vidéos de référence sur H3 → **R-B4** ([#244](https://github.com/lagenceX/portia/issues/244)) (existant).
- PR7 · Vérifier la demande avant d'envoyer les fichiers à fal.ai → **R-B2** ([#242](https://github.com/lagenceX/portia/issues/242)) (existant).
- PR7 · Options de fal.ai pas encore proposées sur H3 → **R-C2** ([#251](https://github.com/lagenceX/portia/issues/251)) (existant).
- PR7 · Autres tickets qui citent la PR7, tous hors ticket : le vrai motif d'un refus par l'API → **R-B3** ([#243](https://github.com/lagenceX/portia/issues/243)) ; prix selon l'adresse fal → **R-B1** ([#241](https://github.com/lagenceX/portia/issues/241)) ; mise en forme de `VideoService.php` → **R-C4** ([#253](https://github.com/lagenceX/portia/issues/253)) (existants).
- PR7 et PR9 Wan · Ordre de mise en ligne (H3 d'abord, puis Wan) → « Points relevés en passant » du 09/11 (aucun ticket).
- PR9 Wan · Limite de 15 s de vidéos de référence, avec un message → **R-B4** ([#244](https://github.com/lagenceX/portia/issues/244)) (existant, élargi à Wan 3.0).
- PR9 Kling · Kling O3 Pro et O3 Standard : 4 images nommées dans le texte font échouer la vidéo → **R-A5** ([#240](https://github.com/lagenceX/portia/issues/240)) (nouveau).
- PR9 Kling · Exemples faux dans les options avancées (O3 Pro, O3 Standard et O3 4K) → **R-C7** ([#256](https://github.com/lagenceX/portia/issues/256)) (nouveau).
- PR9 Kling · Nouveaux modèles qui partent d'une vidéo (mouvement d'une danse sur un avatar, transformer une vidéo) → **R-C9** ([#258](https://github.com/lagenceX/portia/issues/258)) (nouveau).
- PR9 divers · Nouveaux modèles Marey et Hunyuan → **R-C9** ([#258](https://github.com/lagenceX/portia/issues/258)) (nouveau).
- Catalogue · Veo 3.1 Lite supprimé par fal.ai le 17/11/2026 → **R-A3** ([#238](https://github.com/lagenceX/portia/issues/238)) (nouveau). C'est la décision oui/non qui était en bas de la note : elle est maintenant dans ce ticket.
- Catalogue · Pika 2.2 déjà supprimé par fal.ai depuis le 29/10/2026 → **R-A3** ([#238](https://github.com/lagenceX/portia/issues/238)) (nouveau). La raison écrite pour Pikascenes reste dans le ticket B3.

## Code hors ticket dans les branches

Ces changements sont déjà dans une branche, mais le ticket de la PR ne les demande pas. Recommandation générale : les retirer de la branche, et les refaire dans une PR à part rattachée au ticket du 09/11 si on les veut.

| Branche | Ce que fait le code | Ticket | Retirable sans casser le ticket ? | Recommandation |
|---|---|---|---|---|
| PR2 `fix/studio-keep-references` | Petite icône dans la zone de saisie qui répète les messages du panneau (« seules les N premières seront envoyées », ou « ce modèle n'utilise pas de référence ») | R-C6 ([#255](https://github.com/lagenceX/portia/issues/255)) | Oui : les messages du panneau suffisent au ticket | Retirer de la branche |
| PR2 `fix/studio-keep-references` | Remise à zéro gardée sur changement de modèle, et son test (épingler un modèle ne remet plus à zéro) | aucun ticket (écart à l'étape 2 du ticket A1) | Oui | Retirer (appliquer l'étape 2 à la lettre), ou justifier dans la PR |
| PR2 `fix/studio-keep-references` | Calcul inutilisé du Studio vidéo modifié, alors que plus rien ne l'appelle | aucun ticket (Points relevés en passant du 09/11) | Oui | Retirer la modification (remettre la version de `main`) |
| PR3 `fix/studio-remix-full` | Message « les références n'ont pas été gardées » aussi quand un fichier ne se télécharge pas ou qu'une source de la Bibliothèque a disparu | R-C5 ([#254](https://github.com/lagenceX/portia/issues/254)) | Oui | Retirer, garder pour une PR à part |
| PR3 `fix/studio-remix-full` | Compteur qui empêche un premier Remix de finir quand on en lance un second, et son test | R-C5 ([#254](https://github.com/lagenceX/portia/issues/254)) | Oui | Retirer, garder pour une PR à part |
| PR3 `fix/studio-remix-full` | Avis « modèle retiré » ajouté à la Musique au Remix, et ses tests Musique | R-C5 ([#254](https://github.com/lagenceX/portia/issues/254)) | Oui (garder les tests de l'ouverture dans le bon Studio, qui sont dans le ticket) | Retirer, garder pour une PR à part |
| PR3 `fix/studio-remix-full` | Le masque de retouche n'est jamais remis au Remix | aucun ticket (le ticket A2 demande d'envoyer les mêmes fichiers que l'originale) | Oui | Retirer de la branche (voir « Ce qui manque ») |
| PR3 `fix/studio-remix-full` | Les anciennes générations dont les fichiers n'ont qu'une adresse ne sont plus remises (avant, elles l'étaient en partie) | aucun ticket (c'est un recul que le ticket ne demande pas) | Oui, mais il faut aussi lire ces fichiers sans leurs informations de zone, sinon ils sont toujours perdus | Retirer de la branche |
| PR5 `chore/registry-product-meta` | Icône du fabricant sur 14 modèles hors fal, visible dans les fenêtres de choix | aucun ticket (le ticket C2 dit « rien ne change encore à l'écran ») | Oui | Retirer de la branche |
| PR6 `chore/references-table` | Commande `npm run qa:references` et son test | aucun ticket (outillage) | Oui | Retirer de la branche (le script se lance avec `node scripts/references-table.js`) |
| PR6 `chore/references-table` | Sortie JSON du tableau (`--json`) | aucun ticket (outillage) | Oui, mais les tests du vrai registre s'en servent : il faut les réécrire pour lire le tableau ou le registre | Retirer, avec la réécriture des tests |
| PR6 `chore/references-table` | Nom de secours quand un modèle n'a pas de nom (dernier commit), et message quand le registre est illisible, avec leurs tests | aucun ticket (aucun modèle n'est concerné aujourd'hui) | Oui | Retirer de la branche |
| PR8 `feat/model-picker-grouped` | Message « Aucun modèle trouvé » quand la recherche ne trouve rien | aucun ticket | Oui | Retirer de la branche |
| PR9 Kling `feat/kling-references` | Option avancée « éléments » (saisie JSON) sur Kling O3 4K, avec son exemple corrigé | R-C9 ([#258](https://github.com/lagenceX/portia/issues/258)) | Oui : la zone de références suffit au ticket | Retirer, garder pour une PR à part si on la veut |
| PR9 Kling `feat/kling-references` | Trois entrées de la liste « entrées facultatives » de O3 4K, que seuls les scripts d'audit lisent | aucun ticket | Oui (garder le mode « Référence », qui est dans le ticket) | Retirer de la branche |
| PR9 Wan `feat/wan-references` | Limite totale de fichiers recopiée de la PR7 (H3), sans effet sur Wan, et son message traduit | aucun ticket (c'est du code de la PR7 en double) | Oui : il revient avec la PR7 | Retirer, puis rebaser la branche sur la PR7 |
| PR9 Grok `feat/grok-video-references` | Dernière image imposée : avec 2 images sans citation, Grok 1.5 les prend comme départ et fin | R-C9 ([#258](https://github.com/lagenceX/portia/issues/258)) | Oui : les références marchent sans | Retirer, garder pour une PR à part |
| PR9 Grok `feat/grok-video-references` | Réécriture de « @image1 » en la forme que xAI attend | R-C8 ([#257](https://github.com/lagenceX/portia/issues/257)) | Oui, en gardant la détection de « @image » qui choisit le mode référence | Retirer, garder pour une PR à part |
| PR9 Grok `feat/grok-video-references` | Crédits mis de côté calculés sur la durée et la résolution vraiment envoyées | R-B9 ([#249](https://github.com/lagenceX/portia/issues/249)) | Oui : le débit final est déjà juste, seule la somme mise de côté reste trop haute, comme aujourd'hui | Retirer, garder pour une PR à part |
