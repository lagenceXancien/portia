# Exploitation de l'Agent IA de veille

## Quotas par plan

La configuration `watch` d'un plan accepte trois valeurs :

```json
{
  "active_watch_cap": 10000,
  "monthly_provider_credit_cap": null,
  "max_sources_per_run": 100
}
```

- `active_watch_cap` est controle avant une creation ou une reprise ;
- `monthly_provider_credit_cap` est controle avant toute planification,
  execution manuelle ou relance administrateur ;
- `max_sources_per_run` borne la decouverte et la collecte, entre 1 et 1000.

Une veille bloquee par quota reste active. Le planificateur reporte sa
prochaine echeance et publie le code technique du quota sans appeler un
fournisseur. L'API interactive repond `429` avec le meme code.

La consommation `provider_requests`, `provider_credits` et
`provider_duration_ms` est cumulee sur toutes les etapes, persistee dans le
run et agregee en SQL. Le diagnostic n'hydrate donc pas l'historique complet.

## Diagnostic administrateur

Les routes suivantes sont protegees par le domaine Admin existant :

- `GET /admin/api/watch/diagnostics` : volumes, erreurs des dernieres 24 h,
  consommation des 30 derniers jours, workers, retention et exporteurs ;
- `GET /admin/api/watch/failed-runs` : cent derniers runs `failed` ou
  `partial`, sans preuve brute ;
- `POST /admin/api/watch/failed-runs/{runId}/retry` : relance uniquement un
  run terminal contenant une erreur recuperable.

Une relance est idempotente par run et minute UTC. Elle respecte les quotas,
cree un nouveau run `admin_retry`, puis remet le travail a Temporal. Un
administrateur n'a pas besoin d'un acces direct a la base. La page
`/admin/status` expose le resume et des liens vers ces diagnostics.

## Sante du worker

Le worker publie son etat au demarrage, avant chaque activite, a l'arret normal
et en erreur. Un heartbeat `healthy` de moins de 120 secondes est sain ; tout
autre etat est affiche `stale`. Les seules metadonnees admises sont `pid`,
`stage`, `error_code` et `version`.

En staging, la supervision systemd et le healthcheck RoadRunner restent la
source de verite externe. Le heartbeat applicatif fournit la correlation
entre la base, la task queue et le processus et rend les pannes visibles dans
l'interface administrateur.

## OpenTelemetry et Langfuse prive

Les exporteurs sont desactives si leurs variables sont vides :

```dotenv
WATCH_OTEL_ENDPOINT=https://otel-collector.internal
WATCH_LANGFUSE_OTEL_ENDPOINT=https://langfuse.internal/api/public/otel
LANGFUSE_PUBLIC_KEY=secret-manager-reference
LANGFUSE_SECRET_KEY=secret-manager-reference
```

Les URL sont des bases OTLP/HTTP JSON ; le module ajoute `/v1/traces` et
`/v1/metrics`. Langfuse recoit uniquement les traces et utilise une
authentification Basic. Les identifiants de veille, run et workflow sont
haches. Une liste blanche rejette preuves, corps collectes, prompts, emails,
donnees personnelles et secrets. Les erreurs d'export sont non bloquantes et
les journaux ne contiennent ni URL d'export ni reponse distante.

## Triage

1. Consulter `/admin/status`, puis le diagnostic JSON.
2. Verifier la fraicheur du worker et la task queue.
3. Comparer `failed`/`partial`, codes surs et consommation du plan.
4. Retablir le fournisseur ou le worker avant une relance.
5. Relancer une seule fois depuis la file ; l'idempotence absorbe un double
   clic ou un retry HTTP dans la meme minute.
6. Si le run echoue encore, conserver les preuves et exporter les traces
   techniques sans copier le contenu brut dans un ticket.

## Retention automatique

Chaque `CronEvent` execute `PurgeExpiredWatchEvidence`, y compris lorsque le
feature flag Veille est desactive. Par lots de 1000, il supprime d'abord
l'objet brut arrive a 90 jours, puis oublie sa cle sans casser l'audit. Les
metadonnees arrivees a 24 mois sont ensuite purgees. Un echec S3 empeche
l'oubli de la cle afin de rendre la relance sure.

Les manifestes de reprise Temporal sous `_pipeline/{runId}` suivent aussi la
retention de 24 mois. La migration `44740` marque leur suppression par run ;
le cron efface d'abord le prefixe de stockage, puis persiste le marqueur. Une
erreur de stockage laisse donc le run eligible a la prochaine relance.

Le stockage local reste celui du developpement. Le staging utilise
`WATCH_EVIDENCE_STORAGE=s3`, un prefixe dedie, une visibilite privee et le
chiffrement `AES256` ou `aws:kms`. Le preflight interdit un endpoint non HTTPS
et exige explicitement un role IAM ou des identifiants dedies.

Le deploiement, la sauvegarde et le rollback sont decrits dans
`STAGING_RELEASE.md`. La collecte finale du pilote est decrite dans
`PILOT_72H.md`.

## Limites connues verifiees en execution reelle

Ces constats proviennent d'executions reelles avec Serper, Firecrawl, le
modele d'extraction et SMTP, le 24 juillet 2026.

- **Un seul e-mail par execution.** Les signaux critiques d'une meme
  execution sont regroupes dans un unique message. Le canal interne reste par
  signal, pour que l'acquittement et le retour utile / faux positif restent
  attaches a leur signal. La cle d'idempotence e-mail est derivee du run :
  rejouer l'execution ne renvoie rien. Mesure reelle : dix signaux critiques
  du catalogue CISA KEV produisent dix alertes en application et un seul
  e-mail.
- **Le cron central est obligatoire.** Sans tache planifiee executant
  `cron.php`, aucune veille ne demarre et toutes basculent en retard. Le
  diagnostic Admin l'indique explicitement.

## Planification du cron

Le module n'embarque aucun ordonnanceur : il depend du `cron.php` central
d'Avatawork, comme les autres modules. Une cadence d'une minute suffit ; le
diagnostic Admin considere le planificateur sain en dessous de 120 secondes.

Production Linux, via `crontab -e` :

```
* * * * * cd /chemin/vers/avatawork && /usr/bin/php cron.php >/dev/null 2>&1
```

Poste de developpement Windows, via une tache planifiee declenchee toutes les
minutes, dans une console PowerShell **administrateur** :

```
schtasks /Create /SC MINUTE /MO 1 /TN "Avatawork Cron" /TR "C:\xampp\php\php.exe C:\chemin\vers\avatawork\cron.php"
$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew
Set-ScheduledTask -TaskName "Avatawork Cron" -Settings $settings
```

La seconde commande n'est pas optionnelle. `schtasks` cree la tache avec
`DisallowStartIfOnBatteries` et `StopIfGoingOnBatteries` actives : sur un
portable alimente par sa batterie, la tache reste indefiniment a l'etat
`Pret`, `Derniere execution` reste vide et `Dernier resultat` vaut `267011`
(`SCHED_S_TASK_HAS_NOT_RUN`). Aucune erreur n'est journalisee, et le
diagnostic Veille affiche simplement un planificateur en retard.

Controle de la tache elle-meme :

```
Get-ScheduledTaskInfo -TaskName "Avatawork Cron" | Select-Object LastRunTime, LastTaskResult, NextRunTime
```

`LastTaskResult` doit valoir `0`. Les valeurs utiles : `267011` la tache n'a
jamais demarre, `267009` elle tourne actuellement, `2147942401` le binaire PHP
est introuvable.

Verification cote application : `Administration > Statut > Operations de veille
IA` doit afficher `Planificateur : Actif` avec un age inferieur a 120 secondes.
Tant que la tache n'existe pas ou ne demarre pas, le diagnostic affiche
`Jamais execute` ou `En retard` avec le message d'action correspondant.

## Entitlement par forfait

L'acces combine deux niveaux, comme Coach et Visual Studio :

1. l'interrupteur plateforme `Parametres > Fonctionnalites > Chat > Flux
   d'ingestion web > Monitor` ;
2. l'entitlement du forfait `Administration > Forfaits > Veille`.

Un forfait sans Veille masque l'entree de navigation, redirige `/app/veille`
vers `/app` et refuse l'API avec un code `watch_feature_disabled`. Les forfaits
existants qui ne mentionnent pas la Veille la conservent par defaut, donc une
mise a jour de la plateforme ne retire jamais silencieusement le module.

Attention : les abonnements portent un instantane du forfait. Retirer la Veille
d'un forfait n'affecte les abonnements deja en cours que si l'enregistrement
est fait avec la mise a jour des instantanes.
- **Identifiants SQL reserves.** `watch_run.usage` doit rester entre
  accents graves dans le mapping Doctrine comme dans la migration. La suite de
  tests tourne sur SQLite, qui accepte l'identifiant nu ; seule MySQL/MariaDB
  echoue. Un test de contrat verrouille desormais cette regle.
- **Corps JSON imbriques.** Les handlers Veille normalisent le corps de requete
  avec `jsonBody()`. Un `(array) $request->getParsedBody()` ne convertit que le
  premier niveau et faisait disparaitre `config.primary_urls` sans erreur.
