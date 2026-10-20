Exploration du code de l'éditeur de documents (/app/editor), 12/10, lecture seule — à intégrer dans 05-promptkit-bibliotheque.md (partie éditeur).

A. Entrer et créer
- Éditeur entier soumis à option.features.writer.is_enabled (sinon renvoi vers /app).
- Entrées : « Ouvrir dans l'éditeur » depuis Réunions et les transcriptions ; document dans le Canvas du chat (Renommer/Supprimer masqués) ; « Nouvelle page dans ce dossier » ; liens #block-<id> (bloc en surbrillance) et #comment-<id> (ouvre le fil) ; le « + » global (Image, Vidéo, Musique, Voix off, Réunion) ouvre le Studio en bas de la page.
- Modèles de document : « Note de cadrage » (fenêtre de remplissage, consigne), « Compte rendu » et « Brief créatif » (insérés directement). Prix affiché « ≈ N crédits avec le modèle du chat. Rien n'est programmé. » (estimation forfaitaire). « Remplir avec l'IA » envoie la consigne au chat du document (crédits au clic). L'admin peut ajouter jusqu'à 40 modèles (Réglages › Writer ; titre 80, description 200, structure 8 000, consigne 4 000 ; « ? … » = indication grise, « # ?… » = titre à écrire).
- Import : .md .markdown .txt .doc .docx .odt .pdf .html .htm, 10 Mo, 200 000 caractères, remplace le document (carte visible seulement sur page vide).

B. Écrire et mettre en forme
- Menu « / » (début de ligne ou après espace ; flèches, Entrée/Tab, Échap ; filtre sans accents) : Demander à l'IA (Ctrl+J), Élément du dossier, Depuis la Bibliothèque (Images/Vidéos/Musiques/Voix), Créer une image, Créer une vidéo, Créer une musique, Créer un bruitage, Consignes pour l'IA (une par page), Action, Graphique (exige un tableau), Lien vers une page, Enregistrer une réunion, Créer une voix off, Texte, Titre 1/2/3, Liste à puces, Liste numérotée, Liste de cases à cocher, Citation, Code, Tableau (2×3), Séparateur. Entrées 2 à 13 seulement avec droit de modifier.
- « @ » dans le texte : lien vers une page de l'application (10 au plus).
- Marge du bloc : « + » (Ajouter), poignée glissable, menu du bloc (auteur et âge, Demander à l'IA, Commentaire, Copier le lien du bloc, Convertir en, Monter, Descendre, Supprimer). Tableaux : ajouter/supprimer lignes et colonnes, Avec/Sans en-têtes (pas de redimensionnement).
- Barre de sélection : inclut « Créer une voix off » (lit les mots sélectionnés).
- Liens : https:// ajouté ; externe = nouvel onglet.
- Marques d'auteur : trait dans la marge pour l'assistant/Routine, initiales du dernier auteur au survol.

C. Blocs spéciaux
- Boîte Studio en bas de page (bandeau par type ; texte de la ligne = prompt ; mêmes modèles/styles/prix que le Studio ; glisser une image de la page = image de début puis de fin pour la vidéo).
- Enregistrer une réunion : 190 Mo (25 Mo sans préparation audio), prix à la minute affiché, compte rendu écrit dans la page + carte de transcription.
- Carte média : titre modifiable, légende, « En fabrication… », échec = carte retirée sans crédit utilisé ; menu … : Modifier, Annoter (8 points, Envoyer au Studio), Remixer, Animer en vidéo, Isoler la voix (selon forfait), Remplacer, Ouvrir dans le Studio ; versions n/N (12 max).
- Graphique : Barres, Courbes, Secteurs ; pastilles pour masquer des séries ; lit « 2 000 € », « 1,5 », « 12.5% ».
- Action : bouton « Lancer » qui envoie la demande au chat du document (facturé un message).
- Consignes pour l'IA : encadré invisible pour les lecteurs, envoyé à l'IA avant les consignes du dossier.
- Graphiques, actions, consignes exclus de Copier, Télécharger et de la présentation client.

D. IA sur un passage
- Droit de modifier requis ; tout le document part avec la demande ; débit après génération.
- Traduire : 40 langues (défaut français).
- Poursuivre la rédaction ; pied de secours Remplacer / Insérer en dessous / Copier / Demander dans le chat.
- « @Assistant » / « @IA » / « @AI » dans un commentaire = demande à l'IA sur le passage.

E. Conversation du document : coût cumulé affiché (sauf facturation à la session), Épingler, choix du modèle (catégories Instant/Standard/Pro/Expert), panneau 320–560 px, « L'assistant a modifié le document. », blocs modifiés en surbrillance.

F. Enregistrement : 0,9 s après la frappe, nouvel essai progressif ; 8 états (Enregistrement..., Nouvelle tentative..., En attente, Hors ligne, Conflit détecté, Erreur d'enregistrement, Modifications non enregistrées, Enregistré) ; fusion des changements distants ; choix en cas de conflit ; détection d'un autre onglet.

G. Versions : sauvegardes sans changement non listées ; comparaison avec titre ; origines Assistant / Routine / Restaurée.

H. Commentaires : citation 240 car. ; mentions 6 personnes max → cloche + e-mail ; en mode « enforce », seul un gestionnaire peut résoudre.

I. Présence : avatars (5 max), « X modifie ce bloc », masqués sous 768 px.

J. Barre de tête : « Routines de cette page » (si une Routine écrit ici) ; « Monter le film » (médias de la page dans l'ordre, 30 max, sans crédit réservé ; variante « Confier à un Agent ») ; « Présenter au client » (document dans un dossier, droit de modifier le dossier ; ajoute à la dernière présentation du dossier ; vue client dans un nouvel onglet) ; Détails › Analyses (Caractères, Commentaires, Dossier) ; Export = Copier (Markdown) et Télécharger (.md), pas d'impression.

K. Dossier : encadré « Consignes du dossier » (consignes, ton, signature, mentions légales) ; « Pages du dossier » (50 max) ; tout ce qui est créé est lié au dossier.

L. Mobile : sous 1024 px le chat devient une feuille (bouton « Chat »).

Écarts (code)
1. Un lien mort vers un document crée un document vide « Ressource sans titre » (EditorView.php, editor.js:935).
2. Import Word/PDF/HTML en texte brut : titres, listes, tableaux, gras perdus ; tableaux Markdown non lus (editor.js:195-303).
3. Export : première ligne de tableau toujours en en-tête ; souligné perdu ; surlignage ==…== non relu.
4. Tuile « Caractères » change de valeur après la sauvegarde (texte brut vs Markdown).
5. Lecture seule : Ctrl+J ouvre l'IA mais la génération échoue ; « Lancer » d'une Action reste actif pour un lecteur (demande payante).
6. Commentaires : modifier, supprimer, rouvrir un fil existent côté serveur mais aucun écran ne le propose.
7. Action ou Consignes vides retirées à la sauvegarde.
8. Titre > 255 caractères : erreur non réessayée, possible « Erreur d'enregistrement » bloquée (à vérifier).
9. Ctrl+J, Ctrl+Maj+M, Ctrl+Z/Y absents de la liste des raccourcis (Ctrl+/).
10. « Ajouter à la présentation du dossier » crée en silence une nouvelle présentation s'il n'y en a pas.
11. Textes en anglais ou en dur : âge des commentaires « 5m », « 2d » ; « Selection: / Block: / Preview: » ; noms natifs des langues sans accents ou en anglais ; info-bulles « More », « Previous version », « Next version » ; catégories de modèle ; messages serveur de résolution ; « Assistant » en dur ; « Aucun asset disponible. » ; la carte d'import n'annonce ni ODT ni HTML.
12. Code mort : maquette resources/views/sections/dashboard/editor.twig en anglais ; action IA « write » jamais appelée.
