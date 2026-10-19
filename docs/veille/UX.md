# Application Veille et integration Work Folder

## Activation

La surface est protegee par deux niveaux combines, comme Coach et Visual
Studio : le flag plateforme `option.features.tools.web_monitor.is_enabled`,
desactive par defaut, et l'entitlement du forfait `plan.config.watch.is_enabled`,
actif par defaut pour ne rien retirer aux forfaits existants. Quand les deux
sont actifs, l'entree **Veille** apparait dans la navigation et un onglet
**Veille** apparait dans les Work Folders de type projet. Sinon, l'entree
disparait, une ouverture directe de `/app/veille` redirige vers `/app` et l'API
repond `watch_feature_disabled`.

## Parcours utilisateur

L'assistant de creation comporte trois etapes :

1. choix du Work Folder et nom ;
2. mode URL, sujet ou hybride ;
3. frequence et politique de notification.

Une veille URL exige au moins une URL. Une veille thematique exige un sujet.
Une veille hybride exige les deux. Un lien provenant d'un Work Folder ouvre
directement l'assistant avec le dossier selectionne. Un lien vers une veille
ouvre directement son detail.

Le tableau de bord separe toujours l'etat fonctionnel (`active`, `paused`,
`archived`) de la sante technique (`healthy`, `degraded`, `error`). Le detail
regroupe :

- la chronologie des signaux et leurs references de preuve ;
- les alertes, acquittements et retours utile/faux positif ;
- l'historique et la progression des executions ;
- la file de revue des signaux critiques non corrobores ;
- les digests et reglages de seuil, fuseau, frequence et notifications.

La pause est reversible et l'archivage conserve les donnees consultables.

## Ce qui n'est pas une source

Une page collectee doit pouvoir etayer une affirmation. Un mur anti-robot, une
page 404, une amorce derriere paywall, une page video ou une coquille
JavaScript n'etayent rien, et se retrouvaient pourtant citees comme sources.
`NormalizedWatchContent::substantiatesAClaim()` les ecarte a l'etape de
normalisation, avant deduplication, analyse et persistance.

Le critere est la substance, pas le vocabulaire. Filtrer sur « bot », « robot »
ou « captcha » jetterait de vrais articles sur une veille consacree a
l'intelligence artificielle, et manquerait toute page de blocage redigee dans
une langue que personne n'a pensee a lister. Le seuil de 250 mots est mesure :
sur un corpus reel, les pages inutilisables pesaient 35, 74, 114 et 210 mots
quand le plus maigre des vrais articles en comptait 754, pour une mediane a
3188. L'etape de normalisation compte les pages ecartees sous la cle
`insubstantial`.

## Qualite editoriale du contenu

Une veille rapporte ce qui a CHANGE. Le schema d'extraction porte donc un
`signal_type` : `announcement`, `decision`, `publication`, `incident`, `figure`
— ou `background` pour tout ce qui explique sans informer d'un changement
(definition, tutoriel, rappel historique). Un signal `background` voit sa
nouveaute forcee a zero, ce qui le fait rejeter par le seuil `min_novelty` que
l'operateur regle deja : aucun second filtre a maintenir en parallele.

`signal_type` et `event_date` sont tous deux **obligatoires** dans le schema.
Un champ seulement optionnel n'est pas emis par le modele, et un filtre qui
depend d'un champ absent ne filtre rien. Meme raison pour l'invariant place
dans `WatchClaimCandidate` plutot que dans le parseur JSON : la nouveaute d'un
`background` est ramenee a zero a la construction, donc aucun chemin — pas meme
le reancrage de la nouveaute dans le pipeline — ne peut produire un signal
explicatif qui ressemble encore a une actualite.

Deux sources qui reformulent le meme evenement sont fusionnees avant redaction
(`WatchCorroborator::mergeRestatements`). La comparaison porte sur les mots
significatifs de la revendication, avec un coefficient de recouvrement et un
plancher de mots partages : le plancher empeche une fusion fondee sur le seul
vocabulaire de remplissage du domaine. La regle est deliberement conservatrice —
deux reformulations synonymes sans vocabulaire commun restent separees, car
fusionner a tort coute plus cher au lecteur qu'un doublon.

La source est citee en fin de phrase, comme une attribution de presse : une
pastille portant le nom du media — « lemonde », pas « www.lemonde.fr » — suivie
de « +N » quand plusieurs sources confirment. Au survol ou au focus clavier,
une carte montre le titre et le chapeau de la page. Tout ce qu'elle affiche
provient de ce que la veille a deja collecte : afficher une citation
n'envoie jamais le navigateur du lecteur vers le site source, et aucune
favicon distante n'est chargee. Le signal porte pour cela les URL exactes
(`watch_signal.source_urls`), pas seulement leurs hotes.

L'extrait montre le chapeau de la page, pas ses premiers caracteres : une page
depouillee commence par son menu et son fil d'Ariane. `WatchContentNormalizer`
retient la premiere ligne qui se lit comme une phrase — ponctuee et d'au moins
douze mots — en ecartant les bandeaux de consentement et d'abonnement, et
coupe sur une frontiere de mot. Une page sans prose — une video, une page de
liens — n'a pas de chapeau : la carte n'en affiche aucun plutot que ses liens
d'evitement, et garde son media et son titre.

Une execution ne rattrape pas les documents deja collectes : une page inchangee
est ignoree a la persistance, donc relancer depenserait des credits fournisseur
sans rien reecrire. `php bin/console app:watch:refresh-excerpts` recalcule les
extraits depuis les preuves brutes deja conservees, sans appeler aucun
fournisseur. La commande accepte `--dry-run` et `--limit`, et se rejoue sans
effet : un extrait deja correct n'est pas reecrit.

Chaque signal retenu est ensuite redige comme un court article : un titre qui
dit ce qui s'est passe, un resume en langage simple, une analyse, deux a quatre
points a retenir, et en quoi cela sert concretement ce lecteur. Un appel par
signal — c'est ce qui achete la profondeur, un appel partage traiterait chaque
actualite de la meme facon. Le nombre d'articles par execution est plafonne, la
redaction est ignoree quand rien n'est retenu, et un article qui echoue laisse
le signal lisible sous forme de fait verifie.

Le « en quoi cela vous sert » s'appuie sur l'objectif de la veille, ecrit par
son proprietaire avec ses mots a la creation ou dans les reglages. Sans lui,
l'analyse reste celle d'un professionnel du domaine et n'invente pas la
situation du lecteur.

## Prolonger une veille dans le Chat

Sous le briefing, la barre de composition n'est pas une imitation : c'est le
composant `chat` lui-meme, monte via `snippets/chat/composer-host.twig`. Le
selecteur de modele, les pieces jointes, la dictee et le niveau de raisonnement
sont donc les vrais controles, et le Work Folder de la veille y est deja
epingle.

Rien n'est genere sur la page Veille. La reponse est diffusee sur la requete
qui poste le message : le briefing n'a nulle part ou l'afficher, et partir en
cours de diffusion la perdrait. Le message complet — texte, pieces jointes,
modele, raisonnement, dossier — est donc depose dans IndexedDB, le lecteur est
emmene sur `/app/chat?handoff=<ticket>`, et le Chat envoie le message et
affiche la reponse. Le ticket est consomme a la lecture : un rechargement ne
renvoie jamais deux fois. Sans IndexedDB, le repli passe le texte par `?q=`,
sans les pieces jointes.

## Etats et accessibilite

Les chargements utilisent des squelettes ; les listes vides proposent une
action ; les erreurs globales ou de detail restent visibles avec relance. La
modale possede un nom accessible, retient le focus, se ferme avec `Escape` et
rend le focus au bouton d'ouverture. Tous les controles sont des elements HTML
natifs accessibles au clavier.

La mise en page est mobile-first : commandes empilees sur petit ecran,
tableaux defilables, textes cassables et modale bornee a `90dvh`. Aucun effet
`transition-all` global n'est introduit.

## Validation locale navigateur

Le harness utilise le vrai composant Alpine et des API interceptees, sans
service externe ni donnee reelle :

```powershell
npm run dev -- --host 127.0.0.1 --port 5177 --strictPort
$env:AVATAWORK_VEILLE_HARNESS_URL='http://127.0.0.1:5177/tests/Fixtures/Watch/veille-harness.html'
npx playwright test tests/e2e/veille-responsive.spec.ts
```

Les controles couvrent Chromium mobile 390 x 844, desktop 1440 x 900,
debordement horizontal, largeur de modale, focus initial, boucle `Tab`,
fermeture `Escape` et restitution du focus.
