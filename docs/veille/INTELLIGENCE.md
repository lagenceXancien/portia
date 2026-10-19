# Intelligence de veille V1

## Contrat de preuve

L'analyse utilise les fournisseurs deja enregistres dans `AiServiceFactory` via
`CompletionServiceInterface`. Le prompt `watch-extract-v1` et le schema ferme
`watch-signal-v1` sont versionnes dans `resources/`. Une reponse de modele est
rejetee ou filtree si elle ne respecte pas le JSON attendu, si ses scores sont
hors bornes ou si sa citation n'apparait pas textuellement dans le document.

La reference de preuve n'est jamais fournie par le modele. Le serveur l'ajoute
apres validation de la citation. Le constructeur du signal refuse une liste de
preuves vide et l'etape de corroboration verifie encore l'existence des objets
prives avant persistance.

## Pipeline

1. Le HTML ou Markdown est normalise de facon deterministe ; scripts, styles,
   balises et caracteres invisibles sont retires.
2. Une empreinte SHA-256 et une similarite lexicale determinent le changement.
   Un contenu identique ne consomme aucun appel IA.
3. Le modele extrait au plus vingt affirmations sourcees.
4. La nouveaute annoncee par le modele est plafonnee par le changement mesure.
5. La confiance est ponderee par la fiabilite des sources.
6. La corroboration compte les domaines independants, pas le nombre de pages.
7. La politique deterministe choisit alerte immediate, revue, digest ou rejet.

Une alerte immediate exige une gravite critique, une confiance d'au moins
0,85, une nouveaute d'au moins 0,70 et deux domaines independants ou une source
primaire officielle. Un signal critique qui ne remplit pas toutes ces
conditions va en revue. Une synthese ne reprend jamais un signal deja classe
en alerte immediate.

## Confidentialite et reprise

Les contenus restent dans le stockage de preuves prive. Temporal ne recoit que
des identifiants, empreintes, compteurs et references opaques. Chaque etape
ecrit un manifeste JSON idempotent sous `_pipeline/{runId}/{stage}.json` avant
d'acquitter son activite. Un retry retrouve ce manifeste et restitue le meme
resultat sans rappeler un fournisseur ni dupliquer une entite.

Le corpus `tests/Fixtures/Watch/intelligence-v1.json` fixe les cas limites de
la politique d'alerte. Toute modification de prompt, schema ou seuil cree une
nouvelle version et doit rejouer ce corpus avant de remplacer la V1.
