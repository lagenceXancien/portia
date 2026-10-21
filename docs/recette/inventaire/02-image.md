## Studio Image

Le Studio Image sert à créer, retoucher, décliner et agrandir des visuels avec des modèles d'IA, pour tout membre de l'agence dont le forfait ouvre le Studio (pistes créatives, packshots, retouches photo, visuels réseaux sociaux).
Accès : menu de gauche « Image » (liste « Récents · Image » dessous), URL relative `app/imagine` (une image ouverte : `app/imagine/<identifiant>`). Aussi depuis le menu du titre des Studios Vidéo et Musique, le Chat (Mode Image, livrables d'Agent), les présentations client (« Retoucher au Studio ») et la page Modèles (`app/imagine?model=<clé>`).

### Écran d'accueil et navigation
- **Écran de départ « Image »** — Pourquoi : se repérer d'un coup d'œil avant de créer. Comment : au centre l'icône, le titre « Image » et « Utilisez votre imagination pour créer des images incroyables. » ; en bas le champ de saisie et sa rangée de réglages. Qui : tout utilisateur dont le forfait ouvre le Studio.
- **« Configurer les modèles »** — Pourquoi : dire qu'aucun modèle n'est disponible au lieu d'un écran vide. Comment : bouton à la place du champ de saisie quand aucun modèle n'est ouvert ; il mène à la page Modèles (`app/models`). Qui : visible quand l'administrateur n'a activé aucun modèle image.
- **Menu des Studios (titre « Image » en haut à gauche)** — Pourquoi : passer à la vidéo ou à la musique sans perdre son texte. Comment : clic sur « Image » › Image / Vidéo / Musique ; l'invite écrite suit (une seule fois) et, vers Vidéo, l'image ouverte aussi si elle est terminée ; Échap ferme le menu.
- **Onglets du haut : « Créations », « Modèles », « Communauté », « Bibliothèque »** — Pourquoi : passer de ses images aux recettes, aux partages de la communauté ou à la page de gestion. Comment : « Créations » toujours présent ; « Modèles » seulement s'il existe au moins un modèle prêt à l'emploi actif ; « Communauté » seulement si l'administrateur l'a ouverte et qu'au moins 10 images (seuil réglable) y sont partagées ; « Bibliothèque » est un lien vers `app/library/images`. Un clic sur l'onglet actif le referme. Sur téléphone, la barre montre le titre de l'image ouverte au lieu des onglets.
- **« Éditeur de prompt » (icône bulle, en haut à droite)** — Pourquoi : affiner son invite en discutant avec un assistant. Comment : ouvre une discussion flottante (« Brainstorm image ») sur le texte du champ ; « Utiliser ce texte » recopie la réponse dans le champ. Qui : affiché tant que le champ est visible ; coût d'un échange avec un modèle de texte (à vérifier à l'écran).
- **« Réglages » (icône curseurs)** — Pourquoi : voir tous les réglages en une liste, utile sur écran étroit. Comment : panneau à droite : outil, modèle, chaque réglage du modèle, invite négative, zones d'images de référence (avec cases « + » et « BIBLIOTHÈQUE »), style (grille de 6 vignettes et « Tous les styles ») ; « Réinitialiser » si un réglage a bougé ; croix pour fermer. Mêmes valeurs que la rangée du bas.
- **« Mode atelier » (icône tableau de bord)** — Pourquoi : produire en série avec ses créations et tous les réglages sous les yeux. Comment : infobulle « Mode atelier : vos créations et tous les réglages » ; ouvre ensemble l'onglet « Créations » et le panneau « Réglages » ; mémorisé dans le navigateur (pas dans le compte) et partagé avec les Studios Vidéo et Musique ; second clic pour revenir à l'écran simple.
- **« Retour au chat »** — Pourquoi : revenir à la conversation d'où l'on vient. Comment : bandeau en haut, présent seulement quand le Studio a été ouvert depuis le Chat (lien avec retour).
- **Cloche des notifications** — Pourquoi : voir mentions, commentaires client, Routines. Comment : icône dans la barre du haut, comme partout dans Portia.
- **« Récents · Image » (menu de gauche)** — Pourquoi : rouvrir ses dernières images en un clic. Comment : liste sous « Image », avec un menu par ligne ; le bouton « + » (« Nouvelle image ») repart d'un écran vide.

### Écrire et lancer une génération
- **Champ « Tapez une invite ici... »** — Pourquoi : décrire l'image voulue. Comment : Entrée envoie, Maj + Entrée passe à la ligne ; longueur maximale fixée par le modèle (ex. 2 500 caractères pour Kling O1, 1 024 pour Topaz) ; glisser-déposer d'une image sur le cadre = ajout en référence.
- **Flèche d'envoi et ses infobulles** — Pourquoi : savoir pourquoi l'envoi est impossible. Comment : grisée tant qu'il manque quelque chose ; l'infobulle dit le premier manque : « Écrivez une invite », « Ajoutez : <zone> », « Ajoutez une photo pour utiliser ce modèle », « Ajoutez :count photos… » ; une seule génération part par envoi (bouton bloqué pendant l'envoi). Cadenas « Le modèle sélectionné n'est pas disponible dans votre forfait… » si le modèle choisi n'est pas ouvert ; cadenas « Améliorez votre forfait » si le forfait ferme le Studio (lien vers Facturation).
- **Écran d'attente** — Pourquoi : savoir que le travail continue. Comment : « Génération de l'image... » puis « Cela peut prendre un moment. Veuillez patienter. », puis « … Vous pouvez quitter cette page. » une fois la demande enregistrée ; certains modèles affichent un pourcentage (« Lumières, caméra, X % … ») et une barre ; vérification toutes les 5 secondes ; les boutons Nouveau/Remixer restent disponibles pendant l'attente.
- **Quitter pendant l'attente** — Pourquoi : ne pas rester devant l'écran ni payer deux fois. Comment : la génération tourne sur le serveur ; on la retrouve dans « Créations » (« Génération en cours... ») ou « Récents ».
- **Titre automatique** — Pourquoi : retrouver l'image sans la nommer. Comment : un titre est tiré de l'invite après la génération ; s'il échoue, l'image reste sans titre (« Ressource sans titre »). Coût : le petit coût du titre s'ajoute à celui de l'image.
- **« Surprenez-moi »** — Pourquoi : trouver une idée devant une page blanche. Comment : bouton dans le champ vide ; une invite s'écrit (effet machine à écrire) ; disparaît dès qu'on tape. Qui : si l'administrateur l'a activé (Réglages › Utilitaires) ; absent avec un modèle prêt à l'emploi verrouillé. Coût : facturé par défaut (option de facturation de l'administrateur).
- **« Améliorer » (l'invite)** — Pourquoi : enrichir une phrase trop courte. Comment : bouton qui apparaît à la fin du texte quand on arrête de taper ; réécrit l'invite (sujet, décor, lumière, cadrage). Message « Impossible d'écrire une invite. Veuillez réessayer. » en cas d'échec. Qui/coût : comme « Surprenez-moi ».
- **Invite négative** — Pourquoi : lister ce qu'on ne veut pas voir. Comment : champ « Invite négatif » dans « Options » et « Réglages », seulement pour les modèles qui la gèrent (famille Stable Diffusion du catalogue ; aucun modèle fal récent).

### Outils (pastille d'outil)
- **Pastille d'outil** — Pourquoi : dire ce qu'on veut faire, pour que la liste de modèles ne propose que ceux qui savent le faire. Comment : sous le champ, menu avec coche ; seuls les outils qui ont au moins un modèle apparaissent ; le curseur revient dans le champ après le choix ; changer d'outil retire l'image en retouche et peut changer de modèle (le dernier modèle utilisé pour cet outil est repris). Absente avec un modèle verrouillé ou un seul outil.
- **Créer** — Créer une image à partir d'une invite (images de référence facultatives selon le modèle).
- **Modifier** — Modifier une image source avec une instruction ; c'est l'outil du pinceau.
- **Fond** — Retirer ou remplacer l'arrière-plan (Remove Background, Bria Background Remove : une photo obligatoire ; option « Recadrer autour du sujet »).
- **Objet** — Effacer un élément précis (Object Removal : photo obligatoire, instruction écrite ou zone peinte, qualité Faible/Moyen/Élevé/Best, « Marge de sélection » 0 à 50).
- **Produit** — Visuels produit prêts à présenter (Bria Product Shot : photo du produit obligatoire, référence de scène facultative, « Améliorer la scène », 1 à 4 résultats, « Placement produit » et « Position produit », « Mode rapide »).
- **Visage** — Améliorer visages et portraits (Face Enhancement, Face Retoucher : photo obligatoire ; interrupteur « Consentement de la personne montrée » obligatoire).
- **Essayage** — Essayer un vêtement sur une photo (FASHN Virtual Try-On : photo du modèle et photo du vêtement obligatoires, type de vêtement, mode Performance/Balanced/Quality, type de photo du vêtement, modération, 1 à 4 résultats, « Préserver le corps », consentement obligatoire).
- **Motif** — Créer des motifs répétables (Ideogram 4 Tiling : direction Both/Horizontal/Vertical, image source et masque facultatifs).
- **Vectoriser** — Produire un visuel vectoriel (Recraft 4.1 Text to Vector, version Pro).
- **Améliorer (agrandissement)** — Pourquoi : augmenter la définition d'une image pour l'impression ou un grand format. Comment : outil « Améliorer » (description « Améliorer la définition ou les détails. »), une photo obligatoire ; AuraSR (facteur 2× ou 4×, tuiles, version) ou Topaz Image Upscale (« Modèle d'amélioration » parmi 10, « Facteur d'amélioration » 1× à 4×, recadrage, format, détection du sujet, amélioration du visage, affûtage, réduction du bruit, compression, créativité, texture, invite guidée…). Il n'existe pas de bouton « Agrandir » sous une image terminée : il faut choisir l'outil et rejoindre l'image.
- **Tous** — Voir tous les modèles image, tous outils confondus.

### Choisir un modèle (fenêtre « Modes & Modèles »)
- **Pastille du modèle** — Pourquoi : savoir quel moteur dessine et en changer. Comment : logo, nom et flèches sous le champ ; ouvre la fenêtre « Modes & Modèles ». Masquée avec un modèle prêt à l'emploi verrouillé.
- **Cartes de modèles** — Comment : grille de deux colonnes limitée à l'outil en cours ; nom, fournisseur, description courte ; icônes « Expérimental » et « Optimisé pour la vitesse » ; tri : modèles du forfait d'abord, modèles en retrait après les autres, épinglés en tête, puis rang fixé au registre. Un clic choisit et ferme ; « Confirmer » ferme seulement.
- **« Rechercher des modèles »** — Recherche sur le nom et la description.
- **« Épingler » / « Désépingler »** — Faire remonter ses modèles favoris ; gardé dans ce navigateur seulement.
- **« Voir les détails du modèle »** — Petite flèche en bas à droite d'une carte, ouvre la fiche du modèle (`app/models`) dans un nouvel onglet.
- **Carte estompée « Mettre à niveau le forfait »** — Modèle non ouvert par le forfait ; le clic mène à Facturation.
- **Mémoire du dernier modèle** — Le Studio rouvre sur le dernier modèle utilisé pour l'outil (dans ce navigateur), enregistré seulement quand on génère ; sinon le premier de la liste ou le modèle par défaut choisi par l'administrateur.
- **Changement de modèle** — Remet les réglages à leurs valeurs d'origine et retire les images ajoutées, sans prévenir.
- **Catalogue des modèles image (registre de départ ; ceux réellement proposés et leurs prix sont réglés sur le serveur, à vérifier à l'écran)** :
  - GPT Image 2 (OpenAI via fal) — Créer et Modifier, pinceau, 1 à 10 images, jusqu'à 10 références ; Taille (Auto, 1:1 HD, 1:1, 3:4, 9:16, 4:3 par défaut, 16:9), Qualité (Auto, Faible, Moyen, Élevé par défaut), Format de fichier (PNG, JPEG, WebP). Variante « GPT Image 2 Edit » (Modifier seulement, image obligatoire).
  - GPT Image 2.5 Sunburst / Flare, GPT Image 2 (OpenAI direct) — tailles en pixels, arrière-plan Auto/Transparent/Opaque, qualité jusqu'à « Max » ; jusqu'à 16 références.
  - Grok Image 2.0 et Grok Image (xAI) — format (jusqu'à 14 ratios), qualité, résolution 1K/2K ; 5 à 10 références.
  - Nano Banana, Nano Banana 2, Nano Banana Pro (Google via fal) — format, résolution (jusqu'à 4K) ; 4 références.
  - FLUX.2 [pro], [flex], [dev], [dev] LoRA ; FLUX.1 Kontext [max] et [pro] ; FLUX 1.1 [pro] et [pro/ultra] (option « raw ») ; FLUX.1 [pro], [dev], [schnell] — tailles prédéfinies ; 1 à 3 références selon la version.
  - Seedream 4, 4.5, 5 Lite (création et « Edit »), 5.0 Pro — tailles jusqu'à « Auto 4K », 1 à 10 images, 10 références.
  - Ideogram 4 (et Image to Image, LoRA, Tiling) — vitesse de rendu Turbo/Balanced/Quality, expansion d'invite, 1 à 4 images, graine, intensité.
  - Krea 2 Large, Medium, Medium Turbo — Créer ; format, créativité Raw à High, graine ; zone « Style References » (jusqu'à 10 images de style).
  - Kling Image 3 (et Image to Image), Kling O1 Image (Modifier ; 1 à 10 images de référence obligatoires, 1 à 9 résultats).
  - Recraft 4.1 (Text to Image, Pro, Utility) et Text to Vector.
  - Reve — Créer et Modifier, 6 références.
  - Outils : AuraSR, Topaz, Remove Background, Bria Background Remove, Object Removal, Bria Product Shot, Face Enhancement, Face Retoucher, FASHN Try-On.
  - Anciens connecteurs du catalogue : Stable Diffusion (SD Ultra, SD Core, SDXL, avec invite négative et préréglages de style), ClipDrop, Luma Photon 1 et Photon Flash 1.

### Réglages du modèle
- **Pastilles de réglages (trois au plus)** — Pourquoi : régler l'essentiel sans ouvrir de fenêtre. Comment : sous le champ, choisies dans l'ordre nombre d'images, taille/résolution/format, arrière-plan, qualité, préréglage ; menu avec coche, ligne « Automatique » quand le modèle n'en a pas ; grisées tant qu'on n'a rien changé. Qui : écran large seulement (au-delà de 1 024 pixels), absentes avec un modèle prêt à l'emploi.
- **Engrenage « Afficher les options liées au modèle » → fenêtre « Options »** — Pourquoi : accéder à tous les réglages, y compris avancés. Comment : modèle (bouton qui rouvre la liste), chaque réglage du modèle, réglages courants d'abord et réglages experts ensuite, invite négative, zones de référence ; « Réinitialiser » (remet les valeurs et retire les images ajoutées) ; « Confirmer » ferme ; point rouge sur l'engrenage quand un réglage a changé.
- **Nombre d'images (« Nombre d'images »)** — Pourquoi : obtenir plusieurs variantes d'un coup. Comment : compteur ; 1 à 10 (GPT Image 2, Seedream), 1 à 4 (Ideogram, Kling, Produit, Essayage), 1 à 9 (Kling O1). Le coût annoncé est multiplié d'autant.
- **Taille / Format / Résolution** — Pourquoi : fixer carré, paysage ou vertical avant de créer. Comment : selon le modèle, tailles nommées (1:1 HD, 3:4…), ratios ou résolutions 0,5K à 4K ; sur GPT Image 2 la taille change le prix.
- **Qualité / Rendu** — Pourquoi : arbitrer finition et prix. Comment : Faible/Moyen/Élevé (GPT Image 2, Grok), Turbo/Balanced/Quality (Ideogram), Low à Best (Objet).
- **Format de fichier** — PNG, JPEG ou WebP selon le modèle (réglage avancé).
- **Graine** — Pourquoi : reproduire un résultat. Comment : champ numérique avec « Aléatoire » / bouton « Mélanger » ; aide « Utilisez la même graine pour reproduire un résultat. » ; modèles Ideogram, Krea, Kling, Visage, Essayage.
- **Autres réglages avancés** — Intensité (Subtil à Intense), Créativité, Accélération, Contrôle de sécurité, Tolérance sécurité, Force de guidage, Niveau de détail, Mode synchrone, Nombre max d'images, styles LoRA pour les variantes LoRA (à vérifier à l'écran).
- **Consentement de la personne montrée** — Pourquoi : protéger le droit à l'image. Comment : interrupteur avec l'aide « C'est mon visage ou mon corps, ou j'ai l'accord écrit… » ; sans lui, Visage et Essayage sont refusés avec un message en français ; l'accord est enregistré comme preuve.

### Images de référence et image source
- **« + » « Ajouter des images »** — Pourquoi : partir d'une vraie photo (produit, ambiance). Comment : présent seulement si le modèle accepte des images ; ouvre directement le choix de fichier, ou un petit menu avec une ligne par zone et par origine (« Ordinateur » / « Bibliothèque ») quand il y a un choix ; formats jpg, png, webp (selon la zone).
- **Zones de référence nommées** — Pourquoi : savoir ce que le modèle va regarder. Comment : selon le modèle et l'outil : « Référence » (Créer), « Image source » (Modifier), « Image », photo du produit, référence de scène, photo du modèle, photo du vêtement, images de style, références ; chaque zone a sa limite et peut être obligatoire.
- **Pile de vignettes** — Comment : pile repliée (« +N » au-delà de 3) ; un clic la déplie ; clic sur une vignette = aperçu en grand ; croix « Supprimer » au survol ; « Fermer » replie. Le modèle et les pastilles s'effacent pendant que la pile est dépliée.
- **Glisser-déposer** — Le fichier va dans la première zone qui a de la place et l'accepte ; sinon « Aucune référence ne peut accueillir ce fichier avec le modèle sélectionné. ».
- **Limite atteinte** — Notification « Cette référence accepte :count fichiers au maximum. » ; au-delà, les fichiers en trop sont ignorés.
- **Choisir dans « Vos images générées »** — Pourquoi : réutiliser une image déjà faite sans la télécharger. Comment : « Bibliothèque » du « + » ou case « BIBLIOTHÈQUE » du panneau ; liste de vos images terminées par paquets de 24 (« Charger plus ») ; cocher puis « Utiliser cette image » ; limite annoncée (« — N maximum ») et message « Vous pouvez choisir :count images au maximum. » ; état vide « Aucune image générée pour le moment… ». Qui : seulement les modèles qui savent relire une image du Studio ; seulement des images du même espace que vous avez le droit de voir ; 16 références au plus et 25 Mo par image côté serveur.

### Retouche, pinceau et passerelles d'édition
- **« Modifier » sous une image** — Pourquoi : corriger une image presque bonne au lieu de la refaire. Comment : infobulle « Utilisez cette image comme référence et décrivez votre modification » ; passe sur l'outil Modifier, garde le modèle de l'image s'il sait retoucher au pinceau, sinon GPT Image 2 en priorité, sinon un autre modèle de retouche ; le champ devient « Décris la modification à apporter à cette image » ; l'original reste intact. Qui : absent si aucun modèle de retouche n'est ouvert ; notifications « Cette image n'est pas encore prête à être modifiée. » et « Aucun modèle de modification d'image n'est disponible dans votre forfait. ».
- **Pinceau « Sélectionner la zone à modifier »** — Pourquoi : ne changer qu'une zone précise (couleur d'une tasse, objet à effacer). Comment : icône à côté du « + » dès qu'une image est à retoucher (outils autres que Créer) ; si le modèle ne gère pas la zone peinte, bascule sur un modèle qui la gère en gardant l'image, avec la notification « :model permet la sélection au pinceau… » ; sinon « Aucun modèle compatible avec la sélection au pinceau n'est disponible dans votre forfait. ». L'icône devient un masque quand une zone est peinte.
- **Éditeur « Modifier l'image »** — Comment : texte de contrôle « Aucune sélection. L'instruction s'appliquera à toute l'image. » / « Seule la zone peinte sera modifiée. » ; « Pinceau », « Gomme », « Réduire le pinceau » / « Agrandir le pinceau » (12 à 160 px par pas de 8, 56 au départ), « Annuler » et « Rétablir » trait par trait (24 étapes gardées), corbeille « Effacer la sélection » ; Échap ou la croix ferme en gardant la zone ; zone effacée après l'envoi ; dessin au doigt possible. Sur un outil qui le permet (Objet), une zone peinte suffit sans phrase.
- **Message « modèle sans masque »** — « Le modèle sélectionné peut modifier toute l'image, mais ne prend pas en charge les masques peints. Choisissez GPT Image 2 pour les modifications ciblées. » sur l'image dans l'éditeur.
- **Retoucher depuis une présentation client** — Pourquoi : appliquer les remarques d'un client sans les recopier. Comment : sur un commentaire avec points posés sur une image, bouton « Retoucher au Studio » ; le Studio s'ouvre en Modifier, les remarques numérotées avec leur position (en haut à gauche…) dans le champ et une zone peinte autour de chaque point. Qui : personnes qui peuvent modifier la présentation.

### Styles
- **Pastille « Style »** — Pourquoi : garder la même ambiance sur toute une campagne. Comment : menu avec « Aucune », six styles au plus (le style actif en tête, puis les vôtres, ceux de l'équipe, ceux de la plateforme), « Tous les styles » ; le texte du style est ajouté à la fin de l'invite à l'envoi ; reste actif d'une image à l'autre, même après « Nouveau ». Qui : si les styles sont ouverts au forfait ; écran large seulement (sinon panneau Réglages).
- **Fenêtre « Styles »** — Comment : recherche « Rechercher un style », filtres « Tous », « Avatawork », « Les miens », « Équipe » ; un clic sur une tuile applique et ferme ; états vides « Aucun style à vous pour l'instant… » et « Aucun style ne correspond. ».
- **« Créer » un style (« Nouveau style »)** — Pourquoi : fixer l'univers d'un client sous un nom court. Comment : « Image du style » (jpg, png, webp, vignette seulement, jamais envoyée au modèle), « Nom court » (40 caractères, mis en minuscules, espaces → tirets, symboles retirés, affiché en #mot-clé), « Le rendu, en quelques mots » (2 000 caractères), « Visibilité » Moi seulement / Toute l'équipe ; « Créer et appliquer » ; notification « Style #nom créé et appliqué. ». Gratuit. Qui : bouton présent si le forfait l'autorise et tant que la limite de styles personnels par membre n'est pas atteinte ; « Toute l'équipe » grisé si le forfait ne permet pas les styles d'équipe.
- **Partager / rendre privé un style** — Comment : icône sur la tuile d'un de vos styles ; « Style partagé avec l'équipe. » / « Style redevenu privé. ». Qui : l'auteur ; pour un style d'équipe, aussi le propriétaire de l'espace.
- **Supprimer un style** — Comment : corbeille sur la tuile, sans confirmation ; « Style supprimé. ».
- **Styles côté administrateur** — Les styles de la plateforme se gèrent comme des modèles de type « Style de Studio (image et vidéo) » dans l'administration (titre = mot-clé, modèle = texte de rendu, icône = vignette). Qui : administrateur.

### Modèles prêts à l'emploi (recettes)
- **Rangée de modèles au-dessus du champ** — Pourquoi : lancer un visuel type en un clic. Comment : cinq cartes et « Voir tous les modèles » ; seulement sur grand écran, sur l'écran de départ, à partir de cinq modèles actifs.
- **Onglet « Modèles »** — Comment : grille paginée (« Charger plus ») ; carte réservée avec cadenas et « Mettre à niveau le forfait », qui mène à Facturation.
- **Appliquer un modèle** — Comment : pastille au nom du modèle sous le champ ; modèle libre : son texte, son moteur et ses réglages remplissent le champ, modifiables ; modèle verrouillé : texte, moteur et réglages fixés restent cachés, le champ dit « Prêt à partir — ce modèle contient tout ce dont il a besoin » ou « … ajoutez une note si vous souhaitez un changement », la fenêtre d'options s'ouvre sur la zone photo s'il en faut ; les pastilles de réglages disparaissent.
- **« Effacer le modèle »** — Petite croix sur la pastille ; vide le champ et rend tous les réglages.
- **« Fait avec » et « Utiliser ce modèle »** — Sous une image faite avec une recette : son nom et sa vignette, et un bouton pour la rejouer.
- **Création des modèles** — Pourquoi : imposer une méthode maison. Comment : administration › modèles, type « Modèle d'image » : titre, description, couleur, icône, modèle conseillé, invite, image d'aperçu 3:4 et aperçu au survol (GIF, WebP, MP4, WebM), « Verrouiller ce modèle », « Autoriser des instructions supplémentaires », « Exiger des images d'entrée » avec minimum et maximum, réglages fixés. Qui : administrateur.

### Résultat et suites
- **Image en grand et variantes** — Comment : image avec flou d'attente, survol puis flèche « Ouvrir en taille réelle » (nouvel onglet) ; vignettes sous l'image quand plusieurs ont été produites, un clic pour afficher l'une ou l'autre (téléchargement et copie portent sur celle affichée).
- **Invite copiable** — Clic sur le texte sous l'image : « Invite copiée dans le presse-papiers » ; « Afficher plus » / « Afficher moins » si le texte est long.
- **« Que souhaitez-vous faire ? » — « Nouveau »** — Repartir d'un écran vide (« Générer une nouvelle image à partir de zéro ») : texte, images et réglages effacés, style gardé.
- **« Remixer »** — Pourquoi : tirer une variante d'une recette qui marche. Comment : « Réutiliser cette invite, ce modèle et ces paramètres » : invite, invite négative, modèle, réglages et images de référence reviennent ; notification si le modèle n'est plus disponible ou est en retrait.
- **« Animer en vidéo »** — Pourquoi : faire bouger un visuel validé. Comment : « Utiliser cette image comme première image d'une vidéo » ; ouvre le Studio Vidéo avec l'image (`app/video?image=…`) ; rien n'est lancé ni débité. Qui : si le Studio Vidéo est activé ; image terminée seulement.
- **« Monter en vidéo »** — Pourquoi : enchaîner l'image avec d'autres créations. Comment : « L'ouvrir dans l'éditeur de montage, comme premier plan d'un nouveau montage » ; crée un brouillon, sans coût tant qu'aucun rendu n'est lancé. Qui : si le Studio Vidéo est activé.
- **« Reprendre le montage »** — Sur une création rendue depuis un montage, rouvre ce montage.
- **Avis « Utile » / « Un problème »** — Pourquoi : faire remonter ce qui marche ou non. Comment : fenêtre « Votre avis sur ce résultat » : sens de l'avis, « Catégorie » (Qualité du résultat, Respect de l'invite, Artefact visuel, Qualité audio, Sécurité, Temps de génération, Autre), « Commentaire » facultatif de 1 000 caractères, « Envoyer le retour » ; le pouce reste coloré.
- **États particuliers** — « Échec de la génération de l'image » avec la raison en rouge ; « L'image n'est pas encore prête » quand le fournisseur a fini mais le fichier n'est pas encore attaché (inviter à actualiser).

### Menu « Options » (trois points en haut à droite d'une image ouverte)
- **« Détails » (Ctrl + Maj + D)** — Pourquoi : retrouver la fiche de l'image (refaire, justifier une dépense). Comment : panneau « Analyses » : « Utilisation » en crédits, « Dimensions », « Taille du fichier », puis l'invite et les réglages utilisés, avec les images de référence.
- **« Renommer » (touche R)** — Aussi par clic sur le titre en haut (infobulle « Renommer ») ; Entrée ou clic ailleurs valide, Échap abandonne.
- **« Télécharger »** — Fichier toujours nommé « image.png ».
- **« Copier l'image »** — « Image copiée dans le presse-papiers ! » ou « Impossible de copier cette image. Vous pouvez la télécharger. ».
- **« Lier à un dossier »** — Rattacher l'image à un dossier de travail (client, campagne).
- **« Décrire cette image » / « Décrire en JSON »** — Pourquoi : tirer une invite d'une image. Comment : ouvre l'éditeur de prompt avec l'image jointe et la demande prête ; rien n'est envoyé sans validation. Qui : si le brainstorm est disponible.
- **« Marquer comme lu » / « Marquer comme non lu » (U)** — Pour une image terminée.
- **« Ouvrir dans un nouvel onglet » (O)**.
- **« Supprimer » (D)** — Fenêtre « Supprimer l'image » (suppression définitive des fichiers associés), « Annuler » ou confirmer ; notification de succès, retour à l'écran vide, l'ancienne adresse ramène à `app/imagine`.
- **Raccourcis** — Lettres actives seulement menu ouvert ; Ctrl + / affiche tous les raccourcis, qu'on peut couper dans les réglages du compte.
- **« Partager » (icône en haut à droite)** — Fenêtre « Qui a accès » : Moi seulement, espace de travail (avec niveau d'accès), membres invités, « Lien public », « Partager avec la communauté », « Transférer la propriété » selon forfait et réglages. Qui : propriétaire de l'image, les choix avancés selon forfait.

### Onglet « Créations » et rangement
- **Fil « Créations »** — Pourquoi : retrouver ses images d'un coup d'œil et enchaîner. Comment : vos images seulement, plus récentes d'abord : invite (clic pour ouvrir), pastille du modèle, pastille de format si le modèle règle un « format », date, image ; « Génération en cours... » puis rafraîchissement toutes les 5 secondes ; « Cette génération n'a pas été terminée » en cas d'échec ; chargement au défilement et « Charger plus » ; état vide « Vos créations apparaîtront ici. ».
- **« Rechercher... »** — Filtre par mots de l'invite ; « Aucune création ne correspond à cette recherche. ».
- **Générer depuis le fil** — La nouvelle image arrive en tête de liste au lieu de s'ouvrir en grand.
- **Menu d'une création (⋮ au survol)** — Télécharger, Copier l'image, Animer en vidéo, Reprendre le montage, Monter en vidéo, « Dans N montages » (liens vers les 3 derniers), Lier à un dossier, Partager, Ouvrir dans un nouvel onglet, Supprimer (fenêtre « Supprimer l'élément »).
- **« Choisir pour un montage »** — Pastille numérotée au coin d'une image (30 au plus) ; barre « N créations choisies » avec « Monter en vidéo » et « Vider la sélection ». Qui : si le Studio Vidéo est activé.
- **Images → Vidéo** — Dans le Studio Vidéo, le fil Créations a un filtre « Images » et un bouton « Utiliser comme départ » sur chaque image : c'est l'autre sens de la passerelle.
- **Envoi vers la Bibliothèque** — Pourquoi : retrouver et gérer toutes ses images. Comment : automatique, aucune action à faire : chaque image terminée figure dans Bibliothèque › Images (`app/library/images`), sauf en mode privé tant qu'elle n'est pas enregistrée.

### Mode privé
- **Activer le mode privé** — Pourquoi : tester sur une photo confidentielle sans laisser de trace. Comment : icône fantôme à côté du « + » du menu de gauche (en haut de l'écran sur téléphone), ou Ctrl + Maj + X ; page assombrie et phrase « Le mode privé est activé. Ce que vous créez ici ne figure pas dans votre historique ni votre bibliothèque, et est supprimé après la période de rétention. ». Les images restent facturées. Qui : si l'administrateur l'active et que le forfait l'ouvre.
- **« Enregistrer » une image privée** — Remplace « Partager » ; infobulle « Enregistrer · conserver après le mode privé » ; aussi dans le menu « Options ».
- **Badge « Privé »** — Dans la barre du haut quand le menu de gauche est replié ; un clic propose d'en sortir. Une image déjà enregistrée ouverte en mode privé porte « Enregistré ».
- **Sortie du mode privé** — Fenêtre « Désactiver le mode privé ? » qui compte les créations qui deviendront inaccessibles ; les images non enregistrées ne s'ouvrent plus ensuite.

### Coûts et crédits
- **Estimation avant l'envoi** — Pourquoi : savoir ce qu'on va dépenser. Comment : pièce et nombre à gauche de la flèche, infobulle « Crédits minimum requis pour utiliser ce modèle » ; prix d'une image pour les réglages qui changent le prix, multiplié par le nombre d'images. Qui : masqué si l'administrateur facture à la session.
- **Repères de prix du registre (valeurs de départ ; l'écran fait foi)** — GPT Image 2, une image : Faible 4 (16:9), 5 (4:3), 6 (1:1), 7 (1:1 HD), 8 (auto) ; Moyen 29 à 68 ; Élevé 114 (16:9), 160 (4:3, réglage de départ), 203, 232, 272. Ideogram 4 : 8,25 / 16,5 / 27,5 (LoRA 12,4 / 24,8 / 41,3). Nano Banana Pro en 4K : 110. Outils (Fond, Objet, Produit, Visage, Essayage) : 1 à 3 au registre, à confirmer à l'écran.
- **Débit réel** — Débité après la génération, avec le titre automatique ; visible dans « Détails › Utilisation », sur le Tableau de bord et dans les journaux d'utilisation de l'espace.
- **Crédits insuffisants** — Message « Cette génération demande … crédits ; il vous en reste … Rechargez depuis Facturation pour continuer. »
- **Contrôle des contenus** — Les règles de contenu de la plateforme sont vérifiées avant l'envoi au fournisseur ; une demande refusée affiche un message.

### Réglages administrateur et forfaits
- **Activation et modèle par défaut** — Administration › Réglages › Fonctionnalités › Image : « Statut » (activé/désactivé ; désactivé, `app/imagine` renvoie à l'accueil) et « Modèle par défaut ». Qui : administrateur.
- **Forfait** — Ouvre ou ferme le Studio Image, liste les modèles accordés, les styles (création, limite par membre, styles d'équipe), les modèles prêts à l'emploi et le mode privé. Qui : administrateur.
- **Aides à l'écriture** — Réglages › Utilitaires : activer « Améliorer » et « Surprenez-moi », choisir leur modèle de texte ; Facturation : facturer ou non ces aides. Qui : administrateur.
- **Communauté** — Activation et seuil d'images partagées avant d'afficher l'onglet. Qui : administrateur.

### Depuis le Chat et les Agents
- **Mode Image du Chat** — « + » › « Mode Studio » › « Mode Image » (« Modèle, format et style du Studio Image. ») : l'image se fait dans la conversation avec les réglages du Studio et apparaît ensuite dans « Créations ».
- **Livrable d'Agent → « Studio Image »** — Dans les livrables d'un Agent, « Plus d'actions » › « Studio Image » ouvre l'image dans le Studio, avec « Retour au chat ».

### Limites et points à savoir
- Les modèles proposés, leurs réglages et leurs prix viennent du registre du serveur : la liste ci-dessus est le catalogue de départ, pas forcément ce qui est ouvert sur recette.avatawork.com.
- Changer de modèle, « Nouveau », « Modifier » et la plupart des changements d'outil remettent la qualité à sa valeur de départ (souvent « Élevé » sur GPT Image 2, environ 160 crédits) ; « Remixer » reprend la qualité d'origine.
- Pastilles de réglages, pastille Style et rangée de modèles : écran large seulement ; sur téléphone et tablette, tout passe par l'engrenage, le panneau Réglages et l'onglet « Modèles ».
- Épingles, dernier modèle, mode atelier : gardés dans le navigateur, pas dans le compte.
- Le style s'ajoute au texte envoyé : l'invite affichée sous l'image, dans « Créations » et dans « Détails » contient donc le texte du style.
- Pas de bouton « Agrandir » ni « Variantes » sous une image : l'agrandissement passe par l'outil « Améliorer », les variantes par le nombre d'images ou « Remixer ».
- Le téléchargement s'appelle toujours « image.png », même pour un JPEG ou un WebP.
- Suppression d'un style sans confirmation ; suppression d'une image définitive avec confirmation.
- Un modèle prêt à l'emploi verrouillé cache son moteur et ses réglages : on ne peut pas baisser sa qualité.
- Visage et Essayage exigent le consentement de la personne montrée ; l'accord est enregistré.
- L'estimation n'inclut pas le petit coût du titre automatique ni celui des aides à l'écriture.

### Écarts relevés (bugs, textes en anglais, incohérences vus dans le code)
- Libellé de marque visible : le filtre de la fenêtre Styles s'appelle « Avatawork » au lieu de « Portia » (`resources/views/snippets/studio-styles-modal.twig`, clé `system`).
- Tutoiement isolé : « Décris la modification à apporter à cette image » (`locale/fr-FR/LC_MESSAGES/messages.po`, msgid « Describe the change to make to this image »).
- « Invite négatif » au lieu de « Invite négative » (msgctxt `label`, msgid « Negative prompt »).
- Libellés de zones de référence en anglais : le registre « gagne » sur la traduction (`resources/assets/js/app/model-params.js`, `referenceRoleMeta` : `label: input?.label || __(base.label)`), d'où « Product image », « Scene reference », « Portrait image », « Model photo », « Garment photo », « Style References », « Source Image », « Mask » (`config/registry/base.json`).
- Étiquette « Source » codée en dur en anglais pour la zone d'image source hors Créer (`resources/assets/js/app/imagine.js`, `short_label: … : 'Source'`), affichée en capitales sur la case d'ajout du panneau.
- Le bouton « Annuler un trait » du pinceau utilise le libellé « Cancel » (`resources/views/snippets/image-mask-editor.twig`, `p__('button', 'Cancel')`) : en français « Annuler » passe, mais en anglais il dit « Cancel » au lieu de « Undo ».
- Messages d'erreur serveur en anglais non traduits sur les références de la Bibliothèque (« Source image does not have an editable output file. », « A selected library image is empty or too large. », « Between one and sixteen library image references are allowed. »…) : `src/Presentation/RequestHandlers/Api/Ai/ImagesApi.php`.
- Aria-label des vignettes de variantes en anglais (« Image 1 », « Image 2 ») et groupe « Generated images » traduit, mais `:aria-label="\`Image ${index + 1}\`"` non traduisible (`resources/views/templates/app/imagine.twig`).
- Double catalogue pour « Reset » : sans contexte « Reinitialiser » (sans accent) ; le Studio utilise `p__('button', 'Reset')` = « Réinitialiser », mais l'entrée fautive reste au catalogue (`messages.po`, msgid « Reset » sans contexte).
- Remix d'une image faite avec un style encore actif : l'invite restaurée contient déjà le texte du style et `composeStyledPrompt` le rajoute sans dédoublonner (`resources/assets/js/app/studio-prompt.js`) — texte du style en double probable (à vérifier à l'écran).
- Nom de fichier téléchargé fixe « image.png » quel que soit le format de sortie choisi (`resources/views/snippets/head/imagine.twig`, `snippets/creation-menu.twig`).
- « Models » est traduit « Modes & Modèles » pour le titre de la fenêtre des moteurs et « Modèles » pour l'onglet des recettes : deux notions proches, source de confusion (`snippets/studio-models-modal.twig`, `snippets/tool-tabs.twig`).
- Deux fenêtres et deux notifications différentes pour supprimer la même image : « Supprimer l'image » depuis l'image ouverte, « Supprimer l'élément » depuis « Créations » (`templates/app/imagine.twig` et `snippets/creation-menu.twig`).
- Le menu « Options » de l'image ouverte ne propose ni « Animer en vidéo » ni « Monter en vidéo » ni « Partager », alors que le menu d'une création dans le fil les propose (`snippets/head.twig` + `snippets/head/imagine.twig` vs `snippets/creation-menu.twig`).
- Le menu d'une création dans le fil n'a ni « Détails » ni « Renommer » (`snippets/creation-menu.twig`).
- Le bouton « Confirmer » de la fenêtre des modèles ne fait que fermer, sans rien valider (`snippets/studio-models-modal.twig`).
- Pas de prévention quand un changement de modèle retire les images ajoutées et remet les réglages (`imagine.js`, `$watch('adapter', () => this.reset())`).
- Dans le pinceau, l'image source est affichée en `object-cover` : si ses dimensions ne sont pas connues (fichier de l'ordinateur), le cadre est carré et l'image peut être rognée par rapport au masque envoyé (`snippets/image-mask-editor.twig`, `sourceImageAspectStyle()` retombe sur 1:1) — à vérifier à l'écran.
