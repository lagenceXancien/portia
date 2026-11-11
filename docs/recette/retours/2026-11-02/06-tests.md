# Tests sur la branche sana · Recette 02/11

## Où tester chaque ticket

| Ticket | À tester (demandé par le ticket) | Aussi présent (non exigé) | Pas concerné |
|---|---|---|---|
| A1 [#227](https://github.com/lagenceX/portia/issues/227) | Studio Image, Studio Vidéo | Chat (sans zone de références), Éditeur de documents, Timeline | Studio Musique, Fil des créations / Historique, Studio visuel, Admin, Scripts |
| A2 [#228](https://github.com/lagenceX/portia/issues/228) | Studio Image, Studio Vidéo (depuis la page de résultat) | Fil des créations / Historique et menu « … » de l'éditeur (vérifiés en A3) | Studio Musique (relève de A3), Chat, Timeline, Studio visuel, Admin, Scripts |
| A3 [#229](https://github.com/lagenceX/portia/issues/229) | Studio Image, Studio Vidéo, Fil des créations / Historique, Éditeur de documents (menu « … » et annotations vidéo), Studio Musique | Chat, Timeline (même code, mais pas de bouton Remix) | Studio visuel, Admin, Scripts |
| B1 [#230](https://github.com/lagenceX/portia/issues/230) | Aucune app : une commande imprime le tableau, puis relecture des écarts | Sélecteur de modèles des Studios Image, Vidéo, Musique, du Chat, de l'Éditeur, de la Timeline et du Studio visuel | Fil des créations / Historique, Admin |
| B2 [#231](https://github.com/lagenceX/portia/issues/231) | Studio Vidéo (MiniMax H3 et H3 Max) | Éditeur de documents, Timeline, Chat (modèle seulement), Studio visuel | Studio Image, Studio Musique, Fil des créations / Historique, Admin, Scripts |
| B3 [#232](https://github.com/lagenceX/portia/issues/232) | Studio Vidéo, Studio Image ; hors app : relire la liste des écarts de B1 | Chat, Éditeur de documents, Timeline, Studio visuel | Studio Musique, Fil des créations / Historique, Admin, Scripts |
| C1 [#233](https://github.com/lagenceX/portia/issues/233) | Studio Image, Studio Vidéo, Studio Musique | Éditeur de documents (menu « … », autre bouton), Chat | Timeline, Fil des créations / Historique, Studio visuel, Admin, Scripts |
| C2 [#234](https://github.com/lagenceX/portia/issues/234) | Aucune app : données des modèles, contrôlées par commande | Sélecteur de modèles des Studios Image, Vidéo, Musique, du Chat, de l'Éditeur, de la Timeline, du Studio visuel et du Rédacteur à partir d'un préréglage | Fil des créations / Historique, Admin |
| C3 [#235](https://github.com/lagenceX/portia/issues/235) | Studio Vidéo (recette principale), Studio Image, Studio Musique, Chat, Éditeur de documents, Timeline | Studio visuel, sélecteur de modèles du chat (hors Studios), Rédacteur à partir d'un préréglage | Fil des créations / Historique, Admin, Scripts |

Ce qui est dans « Aussi présent » utilise le même code : un coup d'œil rapide vaut le coup, mais un problème trouvé là devient un nouveau ticket, pas un échec du ticket testé.

Les mots du ticket qui demandent chaque app :

**A1** · Studio Image : « prompt + 4 références sur FLUX 3, passage à un modèle qui n'en accepte qu'une, retour sur FLUX 3 » ; Studio Vidéo : « Faire la même chose dans le Studio Vidéo pour les images clés, la vidéo source et le son source. »

**A2** · Studio Image : « une image générée avec 3 références (dont une prise dans la Bibliothèque), “Remixer”, le formulaire montre le même prompt, les 3 références dans le même ordre et les mêmes options » ; Studio Vidéo : « Même vérification en vidéo avec des images clés, puis avec une vidéo source. »

**A3** · Studios Image et Vidéo : « Page de résultat Image et Vidéo, pendant et après la génération » ; Fil des créations / Historique : « ils ouvrent la page de résultat, donc même chemin » ; Éditeur de documents : « Menu “…” d'un média dans l'éditeur de documents » ; annotations vidéo : « Chercher toute autre entrée […] et vérifier chaque écran trouvé » ; Studio Musique : « Brancher la Musique […] pour ses entrées son et image. »

**B1** · aucune app : « Le script produit le tableau, la liste des écarts avec l'API est écrite, et Yves l'a relue. »

**B2** · Studio Vidéo : « sur MiniMax H3, une référence ajoutée, une génération, et la référence est bien transmise […] et visible dans le résultat. »

**B3** · Studio Vidéo : « 42 modèles vidéo n'acceptent que des images clés » ; Studio Image : « À vérifier quand même : Ray 3.2, Marey, Ideogram 4 LoRA, FLUX.2 LoRA » ; les deux : « tester une vraie génération sur la recette » ; hors app : « La liste des écarts de B1 est vide, ou chaque écart restant a une raison écrite. »

**C1** · Studios Image, Vidéo et Musique : « le bouton est visible sans faire défiler, sur ordinateur (1366×768) et sur mobile (375×812), pendant et après la génération, en Image, Vidéo et Musique. »

**C2** · aucune app : « rien ne change encore à l'écran : C3 s'en servira. » Écart à trancher : le ticket demande « Les 133 modèles ont les quatre informations », mais 21 n'ont pas de version et un n'a pas de date de sortie.

**C3** · Studio Vidéo : « à l'ouverture, la dernière version de Kling se trouve en moins de 3 secondes sans faire défiler » ; Studios Image et Musique, Chat, Éditeur, Timeline : « Elle sert aux Studios Image, Vidéo et Musique, au chat, à l'éditeur de documents et à la timeline. »

Liste de tests pour la branche « sana », recette du 02/11

Important avant de commencer :
- Personne n'a encore ouvert l'application dans un navigateur avec ces changements. Tout ce qui est écrit ici a seulement été vérifié par des tests automatiques et par une compilation réussie. Les tests de bout en bout et l'ouverture dans un vrai navigateur restent à faire.
- Chaque vraie génération avec un modèle fal (Kling, Hailuo, Wan, Seedream, FLUX…) ou xAI (Grok) coûte de l'argent. Pour la plupart des points, il suffit de préparer la génération sans la lancer. Ne lancez une génération que là où c'est indiqué, avec une vidéo courte et en basse définition.

A1 #227 : changer de modèle garde les références
- Studio Image : choisissez FLUX 3, ajoutez 4 images de référence, puis passez à un autre modèle qui accepte des références. Les images doivent rester.
- Passez ensuite à un modèle qui n'en accepte pas, ou qui en accepte moins. Celles en trop restent visibles, à demi transparentes avec une bordure orange (« tenues »), et ne sont pas envoyées. Revenez au premier modèle : elles redeviennent normales.
- Studio Vidéo : faites la même chose avec des images de début et de fin, des vidéos de référence, une vidéo source et un son source.
- À vérifier à l'œil (jamais fait) : la bordure orange dans la barre d'aperçu repliée, dans la barre dépliée et dans les zones du panneau d'options.

A2 #228 : Remix remet toute la génération
- Prenez une génération faite avec des images de référence, dont une choisie dans la bibliothèque, puis cliquez sur Remix. Le texte, le modèle, les réglages et chaque fichier doivent revenir, dans la bonne zone et dans le même ordre.
- Faites la même chose avec une image modifiée au pinceau (mode Édition) : l'image source et le masque doivent revenir. Si vous dessinez un nouveau masque, c'est lui qui part.
- Studio Vidéo : Remix d'une vidéo avec une vidéo ou un son source, ou avec des vidéos de référence. Tout doit revenir.
- Sur une vieille génération dont les fichiers n'ont pas été gardés, un message doit dire que les références n'ont pas été conservées.
- Défaut connu, hors du ticket A2 : si on clique sur Remix sur une génération puis tout de suite sur une autre, pendant que les fichiers de la première se chargent encore, ils peuvent se mélanger. La protection a été retirée de cette branche car le ticket ne la demande pas ; elle est suivie dans R-C5 ([#254](https://github.com/lagenceX/portia/issues/254)). Ne pas le compter comme un échec de la recette.
- Une seule vraie génération après un Remix suffit, pour voir qu'elle n'est pas refusée.

A3 #229 : Remix depuis les autres endroits
- Lancez Remix depuis le fil des créations, depuis l'historique et depuis le menu « … » d'un média dans l'éditeur de documents (annotation vidéo comprise). Chaque fois, le bon studio s'ouvre avec la recette et les fichiers.
- Studio Musique : Remix doit dire quand le modèle a changé.

B1 #230 : tableau des références
- Ce n'est pas un écran de l'application. Le tableau sort d'une commande. Il liste environ 135 modèles avec, pour chacun, les références acceptées, leur nombre et leur type. Relisez-le pour quelques modèles que vous connaissez.

B2 #231 : Hailuo H3 et H3 Max
- Studio Vidéo, Hailuo H3 : on peut ajouter des images, des vidéos et des sons de référence, 12 au maximum en tout. Au-delà, le bouton se bloque avec le message « 12 références au plus ».
- H3 refuse les images clés en même temps que des références, avec un message clair. H3 Max garde une image de départ à côté des références.
- Point à trancher : avec H3, une vidéo de la bibliothèque mise comme « vidéo source » n'est pas envoyée, car H3 n'a pas d'outil de type montage. Est-ce le comportement voulu ?
- Problème connu, ticket #259 : H3 reçoit encore « @image1 » au lieu de « Image 1 » dans le texte.
- Si possible, une seule vraie génération courte, pour vérifier aussi le prix facturé.

B3 #232 : références sur d'autres modèles
- Kling 3 4K : images de début et de fin, puis des images en plus envoyées comme éléments, 4 au maximum.
- Kling O3 4K : des références et ses deux images de début et de fin.
- MiniMax Video-01 : une image de sujet est acceptée, mais elle est refusée si on met aussi une image de départ.
- Wan 3.0 et Wan 3.0 Prime : images, vidéos et sons de référence.
- Grok Video : plusieurs images de référence, 7 au maximum, et une dernière image. Grok 1.5 : jusqu'à 14 références. Grok 1.5 Lite : pas de références.
- Faites une vraie génération seulement si nécessaire, une par famille au plus.

C1 #233 : bouton Remix visible
- Studios Image, Vidéo et Musique : avec une grande image en résultat, le bouton Remix est visible en haut, à côté du titre et du statut (« Génération en cours… »), sans faire défiler la page, pendant et après la génération. Il a une infobulle.
- À vérifier à l'œil (jamais fait) : la position du bouton, sur téléphone aussi.

C2 #234 : fabricant, famille, version et date des modèles
- Dans le sélecteur de modèles, chaque modèle image et vidéo est rangé chez son fabricant (ByteDance, Google, Kuaishou…), dans sa famille, avec sa version et son mois de sortie. Repérez des erreurs éventuelles sur les modèles que vous connaissez.

C3 #235 : nouveau sélecteur de modèles
- Les modèles sont groupés par fabricant puis par famille, la version la plus récente en premier et les anciennes repliées. Les lignes sont compactes, avec une pastille « Refs N » (par exemple « Refs 4 » pour Kling 3 4K).
- La recherche est rapide. Appuyer sur Entrée dans la recherche ne lance pas la génération. Les groupes ouverts ou fermés sont retenus.
- Sous « Tous », le nombre de références d'une ligne compte seulement ce qu'un même outil envoie ensemble.
- À vérifier à l'œil (jamais fait) : tout l'aspect du sélecteur, le panneau affiché au survol et l'affichage sur petit écran.
