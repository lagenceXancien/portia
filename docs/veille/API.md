# API Veille V1

Toutes les routes sont sous `/api`, necessitent l'authentification habituelle
et sont invisibles (`404 watch_feature_disabled`) lorsque le feature flag est
desactive. Une ressource n'est resolue qu'apres verification du workspace puis
du droit herite du Work Folder. Un identifiant d'un autre espace retourne 404.

## Routes

| Methode | Route | Droit |
|---|---|---|
| GET | `/watches` | lecture |
| GET | `/work-folders/{folder_id}/watches` | lecture |
| POST | `/work-folders/{folder_id}/watches` | edition |
| GET | `/watches/{watch_id}` | lecture |
| PATCH | `/watches/{watch_id}` | edition |
| DELETE | `/watches/{watch_id}` | edition |
| POST | `/watches/{watch_id}/run` | edition |
| GET | `/watches/{watch_id}/runs` | lecture |
| GET | `/watch-runs/{run_id}` | lecture |
| GET | `/watches/{watch_id}/signals` | lecture |
| POST | `/watch-signals/{signal_id}/review` | edition |
| GET | `/watches/{watch_id}/alerts` | lecture |
| POST | `/watch-alerts/{alert_id}/acknowledge` | edition |
| POST | `/watch-alerts/{alert_id}/feedback` | edition |
| GET | `/watches/{watch_id}/digests` | lecture |

Les listes acceptent `page` et `limit` (1 a 100). Un `page` ou un `limit`
repete, non numerique, nul ou negatif est refuse avec un code 400 et le nom du
parametre fautif ; un `limit` superieur a 100 reste borne a 100. L'aperçu
`/watches` accepte aussi `query` et `state` (`all`, `active`, `attention`,
`overdue`, `paused`, `degraded`, `error`, `archived`) et retourne dans
`meta.summary` les compteurs globaux, dont `archived`. Les caracteres `%` et
`_` de `query` sont recherches litteralement. Seul `state=archived` expose les
veilles archivees : tous les autres etats, `all` compris, les excluent. Le tri
suit la gravite operationnelle (erreur, degradee, en retard), puis l'echeance,
puis le nom. Ses ressources ajoutent `folder_name`, `operational_status` et
`overdue` sans modifier le sens de `status` ou `health`. Les signaux acceptent en
plus `review_only=true`. Les reponses exposent separement `status` (active,
paused, archived) et `health` (healthy, degraded, error). Une veille expose
`next_digest_at`. Alertes et digests exposent `channels` et `delivery_state`
afin de distinguer livraison interne, email, tentatives et reprise.

## Creation et modification

La creation accepte `name`, `mode`, `topic`, `urls`, `frequency_minutes`,
`timezone`, les deux seuils, les preferences d'alerte/digest et `config`.
`mode=url` exige au moins une URL publique. `topic` et `hybrid` exigent un
sujet. Les URLs sont validees par le garde SSRF avant persistance.

Une URL imposee n'est pas officielle par defaut. Le raccourci « source
primaire officielle » exige que son URL canonique figure aussi dans
`config.primary_urls`. Toute URL primaire absente de `urls` est refusee. Une
declaration du modele IA ne peut jamais, a elle seule, contourner la double
corroboration.

Le PATCH accepte les memes reglages et `status`. DELETE realise un archivage
logique : l'historique et les preuves encore soumises a retention ne sont pas
supprimes. Le lancement manuel persiste toujours le run avant de remettre son
identifiant a Temporal.

La revue accepte une `disposition` parmi `review`, `digest`, `immediate` et
`dismissed`. Le feedback accepte `useful`, `not_relevant` ou `false_positive` ;
la contrainte signal/utilisateur le rend idempotent.

Une revue manuelle vers `immediate` cree et livre l'alerte avec les memes
regles de deduplication que le workflow. L'acquittement est idempotent. Le
detail des erreurs de transport ne contient ni corps source, ni secret, ni
adresse email.

Le contrat machine complet est `docs/openapi.json`, tag `Veille`. Le script
`php bin/sync-openapi-routes.php --check` garantit que les quinze operations
routees restent presentes.
