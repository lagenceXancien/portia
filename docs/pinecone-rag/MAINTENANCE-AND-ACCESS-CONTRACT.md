# Contrat de maintenance et de preuve d’accès RAG

État de l’implémentation locale au 5 septembre 2026. Les bornes ci-dessous doivent entrer dans le dimensionnement avant toute ouverture de grands tenants.

## Parcours et budget

Le warmup lit au plus 20 connexions Microsoft actives par exécution ; la réconciliation lit au plus 50 connexions RAG activées et 20 opérations par espace. Ces tailles sont des pages, pas des limites définitives du parc : les curseurs UUID sont persistés dans les options techniques `rag_maintenance_sharepoint_access` et `rag_maintenance_rag_reconcile`. Chaque reprise poursuit après la dernière connexion sélectionnée et reboucle après la dernière page. Les curseurs sont écrits avant les appels distants pour qu’une panne n’immobilise pas toutes les pages suivantes. Ils ne contiennent ni secret ni contenu client et ne demandent aucune migration.

Dans une page de warmup, les preuves absentes sont prioritaires, puis les preuves dont l’échéance est la plus ancienne, tous utilisateurs parcourus confondus. Le budget est de 20 vérifications par défaut, borné à 100. Les décisions inconnues sont réessayables après 30 secondes ; les décisions positives et négatives après `SHAREPOINT_ACCESS_CACHE_TTL_SECONDS` (900 secondes par défaut, minimum 60, variable du processus prioritaire puis `.env`). Une erreur Graph ne devient pas un refus utilisateur durable.

Cette équité n’est pas un engagement de latence : si le produit utilisateurs × documents dépasse le débit Graph disponible, toutes les preuves ne peuvent rester fraîches simultanément. Le nombre d’identités parcourues n’est pas paginé dans chaque connexion ; la mémoire et les requêtes locales peuvent augmenter avec ce produit. Prévoir quotas, mesures de retard et dimensionnement du scheduler avant des tenants volumineux. Un seul ordonnanceur logique est attendu ; les curseurs ne constituent pas un verrou distribué empêchant deux workers concurrents de sélectionner une même page.

Le corpus est limité à 1000 documents prêts par espace pour le parcours courant. La disponibilité et le retrieval sondent le 1001e document et refusent explicitement le mode prêt avec `KNOWLEDGE_CORPUS_LIMIT_EXCEEDED`. Il ne faut pas annoncer une recherche exhaustive au-delà de cette limite. Le warmup ne traite que les 1000 premiers documents prêts tant qu’un vrai parcours de corpus paginé n’est pas déployé.

Les opérations sont ordonnées par leur échéance de reprise, puis leur UUID : reprogrammer une opération en attente ne lui donne plus toujours la priorité sur les opérations suivantes. Une opération PENDING abandonnée depuis cinq minutes est reprise sans renvoyer le contenu ; après dix recherches de résultat non concluantes, elle échoue explicitement avec `PINECONE_RECONCILE_UNRESOLVED` et nécessite une relance d’import autorisée.

## Preuve au moment de restituer un passage

Chaque résultat est revalidé avec les droits Microsoft délégués de son utilisateur, dans le dossier exact de la source via `itemWithinRoot`. Le document doit rester un fichier du même identifiant ; son eTag Graph doit être présent et exactement identique à celui indexé. Un déplacement hors périmètre, une nouvelle version ou une version impossible à confirmer bloque la restitution. Les différences de version sont enregistrées UNKNOWN pour cet utilisateur (`SOURCE_VERSION_CHANGED` ou `SOURCE_VERSION_UNCONFIRMED`), jamais comme une suppression ou un changement global de provenance sur la base d’un refus délégué. La synchronisation de source reste responsable de la mise à jour partagée.

Le cache positif sert au préfiltrage et à la disponibilité. Il ne remplace pas la vérification déléguée finale. Les tests locaux utilisent des réponses simulées ; la preuve réelle d’un parcours SharePoint client complet demande un tenant et des documents de test accessibles.

## Suppressions durant une coupure

Supprimer une source déjà indexée pendant une désactivation globale persiste désormais l’intention DELETE_FILE et l’état local DELETING, avec `PINECONE_DELETE_DEFERRED`. Cela interdit immédiatement sa restitution sans supprimer la provenance ni envoyer de requête fournisseur. Le worker et son entrée de réconciliation directe respectent la coupure globale et la désactivation de l’espace.

Après réactivation globale ET de l’espace, la réconciliation rejoue uniquement DELETE sur l’identifiant distant existant, de façon idempotente, puis suit l’opération ; un 404 vaut suppression confirmée. Elle ne relance aucune ingestion ni lecture de contenu source. Credentials absents, circuit ouvert et indisponibilité fournisseur peuvent prolonger l’attente ; un délai de suppression distant ne doit pas être annoncé tant que l’opération n’est pas confirmée.

La désactivation durable ou révocation d’un espace n’autorise pas implicitement le worker à contourner cette coupure pour purger. Il faut une décision métier explicite si une file de purge doit fonctionner avec des credentials dédiés malgré la désactivation. La suppression complète d’espace garde son contrat existant : la cascade locale est bloquée si la suppression de l’Assistant distant échoue. Le retrait complet d’entreprise reste HOLD et son implémentation sonde 201 connexions RAG de l’installation : au-delà de 200, elle refuse avant toute purge avec `PINECONE_ENTERPRISE_PURGE_CAPACITY_EXCEEDED`. Ce contrôle conservateur ne dépend pas du nombre d’espaces du tenant ciblé ; une pagination exhaustive approuvée est nécessaire pour lever cette limite.

## Annulation et réponse d’un ancien worker

Le claim conserve le compteur monotone `attemptCount` de cette tentative. Les transitions après téléchargement, scan, extraction, revalidation Graph et retour fournisseur relisent le job sous un verrou court et comparent ce compteur ainsi que l’état attendu. Les appels réseau restent hors des transactions. Un ancien worker ne peut ainsi reprendre le même état appartenant à une nouvelle tentative, ni remplacer son résultat depuis un bloc d’erreur. L’état RETRY_WAIT créé par la récupération reste protégé même avant l’incrément du claim suivant.

La provenance de la tentative est liée au job et persistée avant l’upload. Annulation et récupération peuvent donc retirer cette autorité dès leur commit, y compris avant le retour de Pinecone. Le récupérateur relit l’état et la date sous verrou avant d’appliquer son seuil de 25 minutes ; une sélection devenue obsolète ne suffit plus à reprendre un job actif.

L’invalidation compensatoire d’une tentative d’import est locale et vise son identifiant de provenance exact. `invalidateProvenance` verrouille cette provenance, la rend indisponible, puis recherche son document RAG dans le même espace. Après verrouillage du document, elle compare encore la provenance avant d’invalider son jeton d’opération. Une ligne remplacée par une nouvelle provenance reste intacte. Les contrôles autour de l’appel d’upload refusent aussi une provenance dont l’autorité a été retirée pendant la requête.

Cette compensation ne déclenche pas de DELETE distant automatique : l’identifiant fournisseur est partagé entre les versions et pourrait déjà héberger un nouvel upload. Les octets acceptés pour une tentative annulée peuvent donc subsister chez le fournisseur jusqu’à un remplacement ou à une suppression explicitement autorisée du cycle documentaire. Ils ne sont plus une source autorisée pour la restitution. Un effacement physique garanti de chaque tentative demanderait des identifiants fournisseurs distincts par version ou une sérialisation distante adaptée ; le fencing local ne peut pas annuler une requête réseau déjà reçue par Pinecone.

## Preuves locales

`RagMaintenancePaginationTest` vérifie la persistance après reconstruction du service, 61 espaces occupés, 21 connexions Microsoft sans travail et le retour à la première page. `RagRemoteOperationRepositoryTest` exécute les requêtes Doctrine sur SQLite réel avec UUID binaires, limites 50/20 et exclusion des connexions désactivées. Les tests d’ingestion vérifient la suppression différée puis sa reprise sans appel d’upload. Les tests d’accès vérifient deux utilisateurs avec budget 1, expiration de TTL, dossier exact, eTag et priorité des valeurs d’environnement. Ces tests ne déploient aucun changement et n’envoient aucun document client.
