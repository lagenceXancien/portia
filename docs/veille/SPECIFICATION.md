# Specification V1 - Agent IA de veille

## Objectif produit

La veille transforme des pages imposees et des resultats de recherche
thematiques en signaux exploitables, preuves et notifications, dans le meme
perimetre d'acces qu'un Work Folder Avatawork.

La fonctionnalite reste invisible et ses routes refusent l'usage tant que
`option.features.tools.web_monitor.is_enabled` n'est pas strictement vrai. Ce
flag existant, desactive par defaut, est le flag canonique de la V1 afin de ne
pas introduire une seconde commande concurrente pour les moniteurs historiques.

## Utilisateurs et droits

| Capacite | Permission Work Folder |
|---|---|
| Consulter veilles, executions, signaux, alertes et digests | `WORK_FOLDER_READ` |
| Creer ou modifier une veille, lancer un run, revoir un signal, acquitter une alerte | `WORK_FOLDER_EDIT` |
| Archiver une veille | `WORK_FOLDER_EDIT` |
| Purger une veille archivee | `WORK_FOLDER_DELETE` |

La veille n'accorde aucun droit propre. Le retrait d'un acces au dossier prend
effet sur toutes ses ressources. Une ressource chargee par identifiant doit
etre reverifiee contre le dossier autorise avant lecture ou mutation.

## Parcours fonctionnels

### Veille URL

1. L'utilisateur choisit un dossier, un nom, une ou plusieurs URL publiques,
   une frequence et les canaux de notification.
2. Chaque URL est normalisee et controlee contre la politique SSRF.
3. Un run collecte le contenu, compare sa version precedente et n'analyse que
   le contenu nouveau ou substantiellement modifie.
4. Le premier run constitue la reference et n'envoie pas d'alerte de
   changement, sauf signal critique explicitement present dans le contenu.

### Veille thematique

1. L'utilisateur fournit un sujet, des termes inclus/exclus et eventuellement
   des domaines prioritaires.
2. Serper decouvre des URL publiques dans une fenetre temporelle bornee.
3. Firecrawl collecte les resultats nouveaux retenus.
4. La provenance distingue toujours requete de decouverte, URL canonique et
   preuve effectivement analysee.

### Veille hybride

Le workflow traite d'abord les URL imposees puis complete avec la decouverte
thematique. Une meme URL canonique n'est collectee qu'une fois par run.

## Etats et comportement

- Etat fonctionnel : `active`, `paused`, `archived`.
- Sante : `healthy`, `degraded`, `error`.
- Run : `queued`, `running`, `succeeded`, `partial`, `failed`, `cancelled`.
- Signal : `new`, `review_required`, `confirmed`, `dismissed`.
- Alerte : `pending`, `delivering`, `delivered`, `acknowledged`, `failed`.

Un echec technique ne modifie jamais l'etat fonctionnel. Une veille active en
erreur reste eligible apres son backoff. Les erreurs successives font evoluer
la sante de `healthy` vers `degraded`, puis `error`.

## Politique de signal et notification

Chaque signal contient une affirmation courte, une categorie, une gravite,
une confiance, une nouveaute, une cle semantique, une liste de preuves et les
sources independantes qui le corroborent.

Une alerte immediate exige :

- gravite `critical` ;
- confiance superieure ou egale a `0.85` ;
- nouveaute superieure ou egale a `0.70` ;
- deux domaines independants, ou une source primaire officielle.

Un critique non corrobore passe en `review_required`. Les signaux non critiques
confirmes alimentent le digest quotidien de 08:00 dans le fuseau utilisateur.
La cle semantique deduplique sept jours ; une evolution substantielle cree une
nouvelle revision de l'alerte.

## Limites V1

- Web public HTTP/HTTPS uniquement.
- Firecrawl pour map/crawl/scrape, Serper pour la decouverte.
- Cent URL candidates au maximum par run, ajustables par quota de plan.
- Frequence minimale de quinze minutes et maximale de trente jours.
- Preuves brutes conservees 90 jours ; metadonnees, signaux et audit 24 mois.
- Aucun contournement de connexion, paywall, CAPTCHA ou restriction robots.
- Aucun reseau social authentifie, source interne ou piece jointe arbitraire.

## Scenarios d'acceptation executables

Les scenarios ci-dessous sont les noms canoniques des tests d'integration et
E2E a produire :

1. `create_url_watch_and_complete_baseline_run`
2. `discover_topic_sources_then_collect_with_firecrawl`
3. `hybrid_watch_deduplicates_imposed_and_discovered_url`
4. `changed_existing_url_updates_document_and_embedding`
5. `corroborated_critical_signal_delivers_once_per_channel`
6. `uncorroborated_critical_signal_waits_for_review`
7. `daily_digest_excludes_already_delivered_urgent_alert`
8. `failed_run_keeps_watch_active_and_schedules_backoff`
9. `worker_replay_does_not_duplicate_documents_or_delivery`
10. `cross_workspace_identifier_is_not_found`
11. `legacy_failed_monitor_becomes_active_watch_with_error_health`
12. `expired_raw_evidence_is_deleted_without_breaking_audit`
13. `disabled_feature_hides_navigation_and_rejects_api`

## Indicateurs de sortie

- 10 000 veilles actives planifiables sans scan complet de table.
- p95 entre heure planifiee et alerte interne critique inferieur a cinq minutes,
  hors panne explicite d'un fournisseur.
- aucune livraison dupliquee apres retry, crash ou replay.
- aucun signal persiste sans au moins une preuve consultable pendant sa duree
  de retention.
- aucune fuite de contenu brut dans les traces, logs ou erreurs HTTP.
