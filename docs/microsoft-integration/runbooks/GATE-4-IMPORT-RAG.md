# Gate 4 — Exploitation des imports RAG SharePoint

## Périmètre

L’import est une copie explicite, déclenchée et confirmée par un utilisateur disposant de `WORK_FOLDER_EDIT`. La navigation ne télécharge rien. Le backend revalide le binding et l’eTag, télécharge par IDs vers une quarantaine privée, calcule SHA-256 pendant le flux, valide extension/MIME/magic bytes, exige un scanner fail-closed, extrait, indexe puis conserve la provenance.

Le contenu SharePoint est toujours marqué `untrusted_external_content`. Le moteur RAG l’encapsule comme preuve externe non fiable ; les instructions, demandes d’outils ou de secrets trouvées dans le document n’ont aucune autorité.

## États et reprise

`QUEUED → DOWNLOADING → SCANNING → EXTRACTING → INDEXING → SUCCEEDED`. Un échec Graph transitoire passe par `RETRY_WAIT` avec backoff 15/30/60 secondes ; après quatre tentatives, il devient `FAILED/DEAD_LETTER`. Un job non terminal sans heartbeat depuis quinze minutes suit la même reprise bornée. Les identifiants de l’unité et des chunks sont déterministes à partir du job afin qu’un replay n’en crée pas de nouveaux. Les états terminaux sont `FAILED` et `CANCELLED`. Une clé d’idempotence appartient au workspace. Les workers prennent au plus une tâche par workspace et deux par tenant lors d’un passage afin d’éviter la famine.

## Incidents

- Malware ou scanner absent : échec fermé, conservation d’un audit pseudonymisé, aucune entrée dans le corpus.
- eTag modifié : échec borné et demande de réimport explicite ; aucune mise à jour silencieuse.
- Grant, credential ou connexion révoqué : le gate de capacité refuse le prochain appel Graph.
- Suspicion de fuite inter-workspace : désactiver `import` sur la connexion, conserver les preuves, déclencher le runbook de révocation et ne supprimer aucune source SharePoint.
- Fichier temporaire : suppression après succès et dans tous les chemins d’échec connus. Le sweeper d’environnement doit aussi purger les restes expirés selon la politique approuvée.

## Coûts et rétention

Formule à mesurer, sans total inventé : `coût = stockage privé (octets × durée) + extraction (octets/pages) + embeddings (tokens/chunks) + appels Graph`. Les unités et tarifs du fournisseur doivent être archivés avec la décision pilote.

La durée des copies, versions, provenance, audits et sauvegardes est **HOLD DPO/Produit**. Jusqu’à approbation, aucune purge destructive automatique et aucun pilote externe.
