# Backlog UX issu des tests bêta Avatawork

> **Source produit active — mise à jour le 2 août 2026.** Ce document permet de
> comprendre ce qu'il reste à construire, ce que l'utilisateur obtiendra et
> comment reconnaître une livraison terminée. Le document
> [STUDIOS_IMAGE_VIDEO_HANDOFF.md](STUDIOS_IMAGE_VIDEO_HANDOFF.md) complète cette
> lecture avec les fichiers, primitives et pièges techniques.

## Comment utiliser ce document

| Question | Où regarder |
|---|---|
| Que reste-t-il à faire et dans quel ordre ? | Vue d'ensemble puis ordre de livraison |
| Qu'est-ce que l'utilisateur pourra concrètement faire ? | Encadré « Pour l'utilisateur » de chaque story |
| Comment savoir si la story est terminée ? | Liste « Fini quand » |
| Qu'est-ce qui est déjà livré ? | « Socle livré et audité » |
| Qu'est-ce qui a été volontairement refusé ou supprimé ? | « Décisions produit fermées » |
| Quels fichiers modifier et quelles primitives réutiliser ? | Handoff technique |

Règles de lecture :

- une story présente dans les sections B1 à B9 appartient au backlog actif ;
- une story indiquée comme **partielle** ne doit reprendre que le bloc « Reste à
  faire » ;
- un sujet placé dans les décisions fermées ne doit pas être réintroduit sans
  nouvelle décision produit explicite ;
- les identifiants B désignent les stories produit ; les identifiants P assurent
  la correspondance avec le handoff technique ;
- en cas de contradiction, arrêter l'implémentation et synchroniser les deux
  documents avant de poursuivre.

## Contexte et objectif

Un groupe WhatsApp temporaire a été créé pour faire tester Avatawork par des
membres de l'agence disposant d'un accès Pro. Les retours sont globalement
positifs sur la richesse fonctionnelle, le moteur IA et le positionnement
projet/marque. Le principal problème n'est pas l'absence de capacités, mais la
manière dont elles sont présentées et enchaînées.

L'objectif de ce backlog est de rendre les parcours de génération plus
fluides, prévisibles et familiers, en reprenant les bons modèles mentaux de
produits comme Magnific ou Freepik sans copier leur identité visuelle, leurs
assets ou leur code.

La phrase directrice est : « Ne réinventons pas la roue, faisons-la rouler. »

## Ce que le dépôt fait déjà

Le développeur ne doit pas reconstruire ces fonctions :

- les pages Image et Vidéo ont déjà un historique chargé depuis
  `/library/images` et `/library/videos` ;
- un panneau latéral permet déjà d'ouvrir cet historique ;
- la génération en cours possède déjà une progression et un coût estimé ;
- les résultats sont déjà enregistrés dans la Bibliothèque ;
- le catalogue contient déjà plusieurs variantes Seedance 2.0.

Le travail consiste d'abord à rendre ces capacités visibles, persistantes et
cohérentes dans un même cockpit de génération.

## Principes produit

1. L'utilisateur ne quitte pas son contexte pour suivre une génération.
2. La génération active et l'historique restent visibles simultanément.
3. Les paramètres essentiels sont visibles ; les réglages experts restent
   accessibles sans surcharger l'écran.
4. Les options affichées dépendent réellement des capacités du modèle choisi.
5. Le délai, le format et les références sont connus avant lancement.
6. Les erreurs expliquent ce que l'utilisateur doit faire ensuite.
7. Desktop, mobile et clavier sont traités comme des parcours complets.

## Indicateurs de succès

| Indicateur | Cible initiale |
|---|---:|
| Taux de génération lancée avec succès | >= 95 % hors panne fournisseur |
| Temps médian entre ouverture et première génération | -30 % |
| Utilisateurs quittant le module pour retrouver un résultat | -70 % |
| Utilisateurs comprenant où retrouver leur historique | >= 90 % au test |
| Taux de clic sur « options avancées » | mesuré, pas imposé |
| Taux de réutilisation d'un style personnel | >= 25 % des testeurs actifs |

## Priorités

- `P0` : bloque l'onboarding ou casse le flux principal.
- `P1` : amélioration forte attendue avant élargissement du déploiement.
- `P2` : enrichissement, exploration ou optimisation secondaire.
- `Spike` : étude technique/produit avant engagement de livraison.

## États utilisés

- **Partiel** : une base fonctionne déjà ; seuls les restes nommés sont à livrer.
- **À faire** : la valeur utilisateur n'est pas encore disponible.
- **À cadrer** : le besoin est retenu mais son périmètre doit être validé avant
  développement.
- **Spike** : aucune intégration produit n'est autorisée avant la conclusion de
  l'étude.

## Vue d'ensemble du backlog actif

| Story | État | Priorité | Handoff | Résultat utilisateur |
|---|---|---:|---|---|
| B1.1 Cockpit et historique mobile | Partiel | P0 | P1 + P11 | créer, surveiller et consulter l'historique sans changer de page |
| B1.2 Persistance des générations | Partiel | P0 | P11 | retrouver tous les jobs après rafraîchissement ou reconnexion |
| B1.3 Erreurs, reprise et annulation | Partiel | P0 | P10 | comprendre l'échec et agir sans perdre sa recette ni payer deux fois |
| B2.1 Résultat immersif | À faire | P1 | P7 | voir le média en grand et agir directement dessus |
| B2.2 Comparaison et variantes | À faire | P1 | P7 | comparer deux résultats ou une source et son résultat |
| B3.1 Capacités et compatibilité | Partiel | P1 | P2 + P3 | ne voir que des options fiables, avec une explication des limites |
| B4.2 Styles personnels | À cadrer | P1 | P6 | sauvegarder et réutiliser une identité visuelle personnelle |
| B5.1 Validation et accessibilité des références | Partiel | P1 | P12 | ajouter des références sans erreur sur desktop, mobile ou clavier |
| B5.2 Références vidéo avancées | Partiel | P1 | P2 + P3 + P12 | connaître les médias et limites attendus avant de générer |
| B6.2 Étude Seedance 4K | Spike | Spike | P13 | ne proposer le modèle qu'après validation réelle |
| B6.3 Dépréciation des outils | À faire | P2 | P14 | remplacer un ancien outil sans rupture ni perte de résultats |
| B7.1 Explore | À faire | P2 | P15 | découvrir et réutiliser des créations publiées volontairement |
| B7.2 Modération et droits | À faire | P2 | P15 | garder le contrôle sur la publication et le retrait |
| B8.1 Réduction des clics | Partiel | P1 | P16 | atteindre plus vite les actions courantes, notamment au tactile |
| B8.2 États et micro-interactions | À faire | P2 | P16 | comprendre immédiatement ce que fait la plateforme |
| B9.1 Analytics respectueux | À faire | P0 | P8 | améliorer le produit sans analyser les contenus privés |
| B9.2 Feedback intégré | À faire | P1 | P9 | signaler un bon résultat ou un problème depuis le résultat |
| B9.3 Couverture E2E et accessibilité | À faire | P0 | P12 | disposer de parcours fiables sur desktop, mobile et clavier |
| B9.4 Déploiement par cohorte | À faire | P0 | P17 | tester progressivement et revenir en arrière en cas de problème |

## Socle livré et audité

**Audit du code et des tests : 2 août 2026.** Les éléments suivants sont clos et
ne doivent plus être recréés comme tâches :

- **B3.2 — Séparer essentiel et avancé** : les paramètres essentiels sont en
  ligne, les paramètres experts restent dans le panneau avancé, son état est
  mémorisé et le résumé avant lancement est partagé par les Studios ;
- **D1 — Réutiliser la primitive de liste déroulante** : les pastilles de
  paramètres reposent sur le vrai `<select>` et `select-enhancer.js`, avec
  navigation clavier, recherche, valeur vide et désélection ;
- **socle B1 déjà livré** : suivi de chaque génération par identifiant, plusieurs
  jobs simultanés, consultation de l'historique sans perdre le formulaire et
  absence de faux échec métier après une coupure de polling ;
- **socle B5 déjà livré** : références locales ou issues de la Bibliothèque,
  rôles et contraintes visibles, ordre exact des frames vidéo et contrôle des
  droits côté serveur.

Les epics **B1 et B5 restent actifs** uniquement pour leurs critères non couverts :
mobile, restauration après rafraîchissement, reprise/annulation, validation
complète des fichiers, persistance après erreur et campagne E2E/accessibilité.
Le poids et le recadrage d'une référence ne sont pas des tâches actives tant
qu'aucun modèle du registre n'expose ces capacités.

## Décisions produit fermées

Ces sujets ont été examinés puis volontairement retirés du backlog. Ils ne sont
pas des oublis :

| Sujet retiré | Décision | Ce que voit l'utilisateur à la place |
|---|---|---|
| P4 / B6.1 — recommander automatiquement un modèle ou mettre GPT Image 2 en avant | pas de moteur de recommandation, car son classement deviendrait vite obsolète et difficile à garantir | capacités, limites, coûts et incompatibilités objectives ; l'utilisateur choisit |
| P5 / B4.1 — catalogue de styles prédéfinis | aucun catalogue de recettes visuelles imposées | seuls les styles personnels de B4.2 restent à cadrer |
| Fusionner les Studios Image et Vidéo | conserver deux Studios distincts avec les mêmes primitives et des passerelles | un outil adapté à chaque média, avec des comportements cohérents |
| Publier automatiquement dans Explore | interdit | publication volontaire, révocable et modérable uniquement |
| Faux réglages optiques | ne pas présenter focale ou ouverture comme des capacités techniques inexistantes | éventuellement un « style cinématographique » dans un chantier futur distinct |

Le changement proposé lorsqu'un modèle ne sait pas traiter un masque reste une
règle de compatibilité objective : l'application explique l'incompatibilité et
laisse le choix. Ce n'est pas une recommandation du « meilleur » modèle.

## B1 - Cockpit de génération

### B1.1 - Réunir création, progression et historique

**Priorité : P0 — État : partiel — Handoff : P1 et P11**

> **Pour l'utilisateur.** Sur ordinateur comme sur téléphone, il pourra préparer
> une nouvelle création, surveiller celles qui tournent et rouvrir un ancien
> résultat sans quitter le Studio ni perdre son formulaire.

**Déjà disponible.** Le formulaire reste visible pendant une génération, les
jobs sont suivis séparément et l'historique desktop peut afficher ses médias et
leurs actions comme la Bibliothèque.

**Reste à faire.**

Transformer `/app/imagine` et `/app/video` en cockpit à trois zones :

```text
paramètres / prompt | résultat et génération active | historique récent
```

Le panneau historique existant devient visible sur desktop, repliable mais
facilement identifiable. Sur mobile, il devient un tiroir avec compteur de
générations actives.

**Fini quand :**

- l'utilisateur consulte une ancienne génération pendant qu'une autre tourne ;
- ouvrir l'historique ne masque pas la progression active ;
- sélectionner un ancien résultat ne supprime pas l'état du formulaire ;
- revenir à la génération active prend une seule action ;
- aucune navigation obligatoire vers la Bibliothèque.

### B1.2 - Rendre l'état de génération persistant

**Priorité : P0 — État : partiel — Handoff : P11**

> **Pour l'utilisateur.** Un rafraîchissement, une navigation interne ou une
> reconnexion ne fera plus disparaître ses générations en cours. Chaque job
> reviendra une seule fois avec son état réel.

**Déjà disponible.** Une coupure de polling place le suivi en attente au lieu de
transformer automatiquement la génération en échec métier.

**Reste à faire :**

- normaliser les états `queued`, `running`, `succeeded`, `failed`, `cancelled` ;
- restaurer les jobs actifs après rafraîchissement ou navigation interne ;
- afficher modèle, heure, progression, durée et action disponible ;
- assurer le rapprochement entre preview, historique et ressource Bibliothèque ;
- éviter les doublons après polling, reconnexion ou réponse retardée.

**Fini quand :**

- un refresh ne fait pas disparaître un job actif ;
- un résultat terminé apparaît une seule fois dans l'historique ;
- une erreur réseau ne transforme pas automatiquement le job en échec métier.

### B1.3 - Erreurs, annulation et reprise

**Priorité : P0 — État : partiel — Handoff : P10**

> **Pour l'utilisateur.** En cas d'échec, il saura si le problème vient de ses
> réglages, du fournisseur, d'un délai dépassé, du serveur ou de sa connexion. Il
> conservera son prompt et ses références et pourra réessayer lorsque cela ne
> risque ni doublon ni double facturation.

**Déjà disponible.** Une coupure réseau temporaire peut reprendre son suivi.

**Reste à faire :**

- proposer `Réessayer` avec les mêmes paramètres quand l'opération est sûre ;
- distinguer validation, fournisseur, timeout et erreur interne ;
- permettre l'annulation uniquement si le fournisseur la supporte ;
- ne jamais débiter deux fois lors d'un retry idempotent ;
- conserver le contexte et le prompt après une erreur.

**Fini quand :** chaque famille d'erreur possède un message et une action
adaptés, un retry idempotent ne crée ni second job ni second débit, et
l'annulation n'apparaît que pour un fournisseur capable de l'exécuter.

## B2 - Résultat immersif

### B2.1 - Agrandir la zone résultat

**Priorité : P1 — État : à faire — Handoff : P7**

> **Pour l'utilisateur.** L'image ou la vidéo utilisera réellement l'espace
> disponible. Elle pourra être zoomée, ajustée, affichée en plein écran ou à sa
> taille réelle, avec les actions principales toujours à proximité.

- utiliser l'espace disponible selon le ratio du média ;
- rendre les panneaux latéraux repliables ;
- offrir zoom, plein écran, ajustement, taille réelle et navigation clavier ;
- conserver les actions principales près du résultat : télécharger, réutiliser,
  créer une variation, modifier et ajouter au dossier.

**Fini quand :** le média reste exploitable du mobile au grand écran, toutes les
actions sont atteignables au clavier et aucun panneau ne masque définitivement le
résultat.

### B2.2 - Comparaison et variantes

**Priorité : P1 — État : à faire — Handoff : P7**

> **Pour l'utilisateur.** Il pourra comparer une source et son résultat, ou deux
> variantes, sans télécharger les fichiers dans une autre application. Le modèle
> et les paramètres de chaque côté resteront identifiables.

- comparer source/résultat pour l'édition et l'upscale ;
- comparer deux variantes sans les télécharger ;
- indiquer modèle et paramètres de chaque variante ;
- permettre de revenir à la recette d'une génération précédente.

**Fini quand :** la comparaison fonctionne pour l'édition, l'upscale et deux
variantes, avec navigation clavier et retour à chaque recette.

## B3 - Paramètres guidés par modèle

### B3.1 - Créer un manifeste de capacités

**Priorité : P1 — État : partiel — Handoff : P2 puis P3**

> **Pour l'utilisateur.** En changeant de modèle, il verra immédiatement les
> formats, résolutions, références, masques, durées et options réellement
> disponibles. Une fonction incompatible restera compréhensible au lieu de
> disparaître ou d'être silencieusement ignorée.

**Déjà disponible.** Les paramètres proviennent déjà du registre, mais certaines
capacités sont encore déduites indirectement d'un endpoint ou d'une structure de
modèle.

**Reste à faire.**

Chaque modèle doit décrire ses capacités dans le registre : formats, ratios,
résolutions, références, masques, durée, audio, seed, qualité, coût et limites.
L'interface ne doit plus déduire ces capacités à partir du nom du modèle.

**Fini quand :**

- changer de modèle met à jour les options sans recharger la page ;
- une option incompatible disparaît ou explique pourquoi elle est désactivée ;
- le backend revalide les mêmes capacités ;
- un ancien favori incompatible est migré ou signalé explicitement.

Ce manifeste décrit des faits. Il ne classe pas les modèles et ne choisit pas un
« meilleur » modèle à la place de l'utilisateur.

## B4 - Styles personnalisés

### B4.2 - Styles personnalisés

**Priorité : P1 — État : à cadrer — Handoff : P6**

> **Pour l'utilisateur.** Il pourra enregistrer sa propre identité visuelle,
> personnelle ou partagée avec son espace de travail, puis retrouver exactement
> la version utilisée pour produire un résultat.

Cette fonctionnalité est autonome : elle ne dépend d'aucun catalogue de styles
prédéfinis.

- enregistrer un style personnel ou de workspace ;
- renommer, dupliquer, partager et supprimer selon les permissions ;
- versionner la recette utilisée par une génération ;
- éviter d'enregistrer une clé ou une donnée sensible dans un preset.

**Fini quand :** créer, renommer, dupliquer, partager et supprimer respectent les
permissions ; une ancienne génération garde sa version exacte ; aucune donnée
sensible n'entre dans la recette enregistrée.

## B5 - Références image et vidéo

### B5.1 - Finaliser validation et accessibilité des références

**Priorité : P1 — État : partiel — Handoff : P12**

> **Pour l'utilisateur.** Il pourra mélanger des références importées et des
> médias de la Bibliothèque, comprendre leur rôle et leur ordre, puis corriger un
> fichier incompatible avant de lancer une génération.

**Déjà disponible.** Les références locales et Bibliothèque ont des vignettes et
des rôles explicites ; l'ordre des frames vidéo correspond à l'ordre réellement
envoyé ; les droits d'accès aux médias sont vérifiés côté serveur.

**Reste à faire :**

- valider format, taille, ratio et nombre maximal avant l'envoi, dans l'interface
  et côté serveur ;
- vérifier le parcours complet au clavier et sur mobile ;
- couvrir par E2E le mélange de références locales et Bibliothèque, leur ordre et
  leurs rôles ;
- ajouter poids ou recadrage seulement si le manifeste B3.1 déclare réellement
  ces capacités pour un modèle.

**Fini quand :** les mêmes limites sont appliquées dans l'interface et sur le
serveur, et le parcours mixte est validé sur desktop, mobile et clavier.

### B5.2 - Support vidéo avancé

**Priorité : P1 — État : partiel — Handoff : P2, P3 et P12**

> **Pour l'utilisateur.** Avant de lancer une vidéo, il saura clairement si le
> modèle attend une image de départ, une image de fin, une vidéo, de l'audio ou
> plusieurs références, ainsi que les limites de durée et de résolution.

- vérifier image de départ, image de fin, référence vidéo et audio selon le
  modèle ;
- afficher les limites de résolution et durée avant génération ;
- couvrir la persistance des références après erreur ou changement de modèle.

**Fini quand :** chaque entrée obligatoire est annoncée avant le lancement, une
entrée incompatible est expliquée et les références survivent aux erreurs et aux
changements de modèle compatibles.

## B6 - Catalogue modèles et outils

### B6.2 - Évaluer Seedance 4K

**Priorité : Spike — État : étude uniquement — Handoff : P13**

> **Pour l'utilisateur.** Seedance 4K n'apparaîtra pas comme une promesse tant que
> sa résolution réelle, son coût, ses délais, ses quotas, ses droits et ses
> références n'auront pas été vérifiés.

Avant intégration, confirmer disponibilité fournisseur, API, coûts, quotas,
latence, résolution réellement produite, droits commerciaux et compatibilité
avec les références.

Livrable du spike : décision `go/no-go`, mapping de capacités, estimation de
coût, prototype et tests de contrat. Ne pas afficher Seedance 4K dans l'UI tant
que le fournisseur réel n'est pas validé.

**Fini quand :** une décision documentée autorise l'intégration avec ses limites
connues, ou la refuse sans laisser de modèle expérimental dans l'interface.

### B6.3 - Déprécier les outils obsolètes

**Priorité : P2 — État : à faire — Handoff : P14 — Dépend de B9.1**

> **Pour l'utilisateur.** Un ancien outil ne disparaîtra pas brutalement. Son
> retrait sera annoncé, un remplaçant sera proposé et les anciens résultats
> resteront accessibles.

- mesurer l'usage des removers et outils candidats ;
- identifier les équivalents modernes ;
- annoncer la dépréciation avant suppression ;
- conserver l'accès aux anciens résultats ;
- supprimer routes et dépendances uniquement après la période annoncée.

**Fini quand :** la décision repose sur des mesures d'usage, la période de
transition est terminée et aucun résultat historique n'est perdu.

## B7 - Page Explore

### B7.1 - Construire une exploration sûre

**Priorité : P2 — État : à faire — Handoff : P15**

> **Pour l'utilisateur.** Explore sera une galerie d'inspiration où parcourir
> des créations volontairement publiées et réutiliser une recette autorisée sans
> copier de prompt secret ni de donnée privée.

- afficher uniquement des contenus de démonstration ou explicitement publiés ;
- ne jamais rendre une génération privée publique par défaut ;
- filtrer par média, style, modèle, cas d'usage et ratio ;
- ouvrir une fiche avec résultat, paramètres publiables et modèle ;
- permettre `Utiliser cette recette` sans copier de donnée privée.

**Fini quand :** aucune génération privée n'apparaît sans consentement explicite
et la recette réutilisée ne contient que les informations publiables.

### B7.2 - Modération et droits

**Priorité : P2 — État : à faire — Handoff : P15**

> **Pour l'utilisateur.** Il gardera le contrôle d'une publication : consentir,
> retirer son accord, signaler un contenu et comprendre sa provenance, sans
> supprimer son original privé.

- consentement de publication révocable ;
- signalement et modération ;
- provenance et droits d'utilisation ;
- retrait immédiat sans supprimer l'original privé ;
- aucun prompt secret ou métadonnée personnelle exposé.

**Fini quand :** publication, retrait, signalement et modération sont traçables,
révocables et testés avec des contenus privés et publics.

## B8 - Navigation et information

### B8.1 - Réduire les clics

**Priorité : P1 — État : partiel — Handoff : P16**

> **Pour l'utilisateur.** Les actions fréquentes seront visibles sans survol ni
> détour : choisir une action au tactile, atteindre les références, réutiliser
> une recette ou retrouver un modèle courant demandera moins d'étapes.

**Reste à faire en priorité :** rendre permanents les libellés des actions
primaires, corriger le « + » des références pleines, replier les workflows
secondaires sous « Plus », réutiliser une recette depuis sa carte et simplifier
l'accès aux modèles fréquents.

- cartographier les tâches fréquentes avant de déplacer des composants ;
- exposer les actions primaires sans menu intermédiaire ;
- conserver les actions destructives derrière confirmation ;
- ajouter des raccourcis entre résultat, dossier, historique et nouvelle
  variation ;
- harmoniser Image, Vidéo et Studio.

**Fini quand :** les parcours comparés nécessitent moins d'actions sans cacher les
actions destructives ni créer un comportement différent entre Image et Vidéo.

### B8.2 - Donner plus de vie à la plateforme

**Priorité : P2 — État : à faire — Handoff : P16**

> **Pour l'utilisateur.** Les écrans vides expliqueront quoi faire, les
> chargements montreront un état réel et les petites animations confirmeront les
> actions sans gêner les personnes sensibles au mouvement.

- états vides utiles avec exemples et actions ;
- skeletons cohérents et progression réelle ;
- micro-interactions sobres respectant `prefers-reduced-motion` ;
- aides contextuelles factuelles fondées sur les capacités disponibles, sans
  classement automatique des modèles.

**Fini quand :** chaque état vide, chargement, succès et erreur indique la suite
possible et reste compréhensible avec les animations réduites.

## B9 - Mesure et QA

### B9.1 - Instrumenter sans contenu sensible

**Priorité : P0 — État : à faire — Handoff : P8**

> **Pour l'utilisateur.** Avatawork pourra identifier les parcours qui bloquent
> et les fonctions réellement utilisées sans lire ses prompts, médias ou données
> personnelles.

Événements minimaux : ouverture module, modèle choisi, génération lancée, job
terminé/échoué, historique ouvert, résultat réutilisé, options avancées
ouvertes et feedback envoyé.

Ne pas envoyer prompt, image, vidéo, identifiant personnel, clé ou URL privée
dans l'analytics.

**Fini quand :** le schéma d'événements est documenté, auditable et ne contient
aucun contenu utilisateur ; les données permettent de comparer le parcours avant
et après livraison.

### B9.2 - Feedback intégré

**Priorité : P1 — État : à faire — Handoff : P9**

> **Pour l'utilisateur.** Depuis un résultat, il pourra indiquer rapidement s'il
> est utile ou problématique, choisir une catégorie et ajouter facultativement un
> commentaire sans rechercher les informations techniques.

- feedback utile/problème depuis le résultat ;
- catégorie, commentaire facultatif et contexte technique non sensible ;
- liaison à la version UI, modèle et code d'erreur ;
- tableau de triage avec statut et responsable.

**Fini quand :** le feedback arrive dans un tableau traitable avec son contexte
non sensible, son statut et son responsable.

### B9.3 - Couverture obligatoire

**Priorité : P0 — État : à faire — Handoff : P12**

> **Pour l'utilisateur.** Les parcours Image et Vidéo seront vérifiés sur
> ordinateur, téléphone et clavier, y compris les générations simultanées, les
> références, les coupures réseau et les fournisseurs lents.

- tests unitaires du manifeste de capacités et des coûts ;
- intégration des états de jobs et retries ;
- E2E Image/Vidéo desktop et mobile ;
- navigation clavier, focus, libellés et contraste ;
- fournisseur lent, timeout, refresh et reconnexion ;
- deux générations simultanées et historique paginé ;
- budgets de performance et absence de régression sur la Bibliothèque.

**Fini quand :** les scénarios critiques sont automatisés, la campagne clavier
et accessibilité est documentée, le build est vert et les écarts tactiles connus
sont corrigés ou explicitement acceptés.

### B9.4 - Déployer par cohorte et pouvoir revenir en arrière

**Priorité : P0 — État : à faire — Handoff : P17**

> **Pour l'utilisateur.** La nouvelle expérience sera ouverte progressivement à
> un groupe de test. En cas de problème important, l'équipe pourra revenir à la
> version précédente sans bloquer tous les utilisateurs.

- créer un feature flag ciblable par cohorte ;
- conserver un rollback rapide et documenté ;
- comparer les mêmes scénarios avant et après activation ;
- élargir seulement après validation du panel et des indicateurs de succès.

**Fini quand :** une cohorte peut être activée ou désactivée sans déploiement, le
rollback est testé et le panel confirme le parcours avant généralisation.

## Ordre de livraison recommandé

L'ordre ci-dessous reprend les dépendances du handoff. Une ligne ne signifie pas
que toutes les suivantes doivent attendre : les travaux sans dépendance peuvent
avancer en parallèle, mais aucun chantier ne doit contourner son prérequis.

| Ordre | Travail | Stories | Condition de passage |
|---:|---|---|---|
| 1 | accès à l'historique mobile | B1.1 / P1 | historique atteignable et retour au job actif à 375 px |
| 2 | manifeste puis explication des compatibilités | B3.1 / P2 puis P3 | interface et serveur lisent les mêmes capacités |
| 3 | cadrage des styles personnels | B4.2 / P6 | permissions, versionnement et données enregistrées validés |
| 4 | résultat immersif et comparaison | B2.1–B2.2 / P7 | parcours média complet au clavier et sur mobile |
| 5 | mesure puis feedback | B9.1–B9.2 / P8 puis P9 | aucun contenu sensible dans les événements |
| 6 | erreurs puis persistance complète du cockpit | B1.1–B1.3 / P10 puis P11 | retry sûr, refresh et reconnexion sans perte ni doublon |
| 7 | références, E2E et accessibilité | B5.1–B5.2 + B9.3 / P12 | scénarios critiques automatisés et campagne documentée |
| 8 | étude Seedance | B6.2 / P13 | décision `go/no-go` documentée |
| 9 | dépréciation mesurée | B6.3 / P14 | B9.1 disponible et transition annoncée |
| 10 | Explore et droits | B7.1–B7.2 / P15 | consentement, retrait et modération validés |
| 11 | réduction des clics et états utiles | B8.1–B8.2 / P16 | comparaison avant/après validée au tactile |
| 12 | déploiement par cohorte | B9.4 / P17 | rollback testé avant le panel |

### Release UX-1 - Cockpit Image et Vidéo

- B1 complet ;
- B2.1 ;
- B9.3 sur Image/Vidéo ;
- B9.4 pour l'activation contrôlée du panel.

**Sortie de release :** un utilisateur peut créer, suivre, retrouver et reprendre
une génération sur desktop et mobile, y compris après rafraîchissement ou erreur.

### Release UX-2 - Paramètres et styles

- B3.1 (B3.2 est déjà livré et sorti du backlog actif) ;
- B4.2 ;
- B5.1 ;
- migration des préférences existantes.

**Sortie de release :** aucune option ou référence n'est acceptée sur une fausse
inférence de capacité, et les styles personnels disposent d'un cadrage validé.

### Release UX-3 - Vidéo avancée et catalogue

- B5.2 ;
- spike B6.2 puis intégration seulement si `go` ;
- plan de dépréciation B6.3.

**Sortie de release :** les limites vidéo sont connues avant lancement et aucun
modèle ou outil n'est ajouté ou retiré sans validation mesurable.

### Release UX-4 - Explore et navigation

- B7 complet ;
- B8 complet ;
- nouvelle campagne de tests avec la cohorte.

**Sortie de release :** les contenus publiés sont volontaires et modérables, et
les parcours fréquents sont plus courts sans compromettre la sécurité.

## Passage du backlog au développement

Pour démarrer une story sans perdre son intention produit :

1. choisir une story du backlog actif et lire son encadré « Pour l'utilisateur »
   ainsi que son bloc « Fini quand » ;
2. ouvrir l'identifiant P correspondant dans le handoff pour connaître les
   fichiers, primitives, dépendances et pièges ;
3. reproduire le parcours actuel dans `/app/imagine` et `/app/video` avec un
   compte de test autorisé ;
4. documenter le parcours actuel et le parcours cible avec les mêmes données ;
5. mesurer la situation de départ avant de modifier l'expérience ;
6. développer derrière le feature flag prévu par B9.4 ;
7. rejouer les mêmes scénarios sur desktop, mobile et clavier ;
8. synchroniser ce backlog et le handoff si le périmètre ou la décision change.

### Règles d'implémentation non négociables

- partir des primitives CSS, Twig et JavaScript existantes ; ne pas créer un
  second composant local pour un besoin déjà couvert ;
- garder Image et Vidéo comme deux Studios distincts, avec des comportements
  cohérents et des composants partagés seulement lorsque leurs contrats sont
  réellement identiques ;
- garder les endpoints Bibliothèque comme source de vérité de l'historique et
  éviter un second stockage client concurrent ;
- déclarer les capacités dans le registre et les revalider côté serveur ; ne pas
  les déduire du nom d'un modèle ou de son fournisseur ;
- ne jamais construire un classement automatique des modèles ; exposer des faits
  et laisser le choix à l'utilisateur ;
- ne jamais envoyer de prompt, média, clé, URL privée ou identifiant personnel
  dans l'analytics ;
- tester les états vide, chargement, succès, erreur, réseau lent, refresh et
  reconnexion, pas seulement le parcours nominal.

## Définition de fini commune

Une story est terminée lorsque :

- critères d'acceptation et états erreur/vide/chargement sont couverts ;
- desktop, mobile et clavier sont validés ;
- les données sensibles ne quittent pas leur périmètre ;
- tests unitaires, intégration, E2E et build sont verts ;
- analytics non sensible et rollback du feature flag existent ;
- documentation utilisateur et développeur est mise à jour ;
- le panel de test confirme que le parcours est plus compréhensible.

## Hors périmètre immédiat

- copier visuellement Magnific ou Freepik ;
- publier automatiquement des générations privées ;
- intégrer un modèle annoncé mais non disponible via un fournisseur vérifié ;
- supprimer un outil sans mesure d'usage et période de dépréciation ;
- refondre simultanément tous les modules Avatawork.
