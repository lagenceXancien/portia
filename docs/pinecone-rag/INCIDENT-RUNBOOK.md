# Runbook d'incident — Pinecone RAG

## Priorité 0 — fuite inter-workspace, secret ou contenu sensible

1. fermer `PINECONE_GLOBAL_ENABLED` et l'option opérateur ; révoquer les workspaces concernés ;
2. invalider les sessions/versions ACL si l'autorisation a changé ;
3. ne pas recopier le contenu ou le secret dans les tickets/logs ; conserver uniquement les références d'audit Avatawork ;
4. si une clé peut être compromise, suivre immédiatement `KEY-ROTATION.md` ;
5. identifier les imports locaux concernés, leur version ACL et leur provenance ;
6. demander la suppression distante via le service de cycle de vie, puis vérifier l'absence de retrieval ;
7. notifier RSSI/DPO selon la procédure interne et préserver les preuves minimales ;
8. ne rouvrir qu'après test de cloisonnement, revue des citations et décision humaine.

## Priorité 1 — indisponibilité, 429, timeout, circuit ouvert

1. conserver le circuit ouvert ; ne pas augmenter les retries au-delà des bornes ;
2. lire la cause dans Admin › Paramètres › Pinecone › **Assistants par workspace** (ou sur la fiche de l'espace) ; vérifier uniquement les codes assainis et `Retry-After`, sans inspecter/loguer les corps documentaires ;
3. si la cause est « Le quota Pinecone est atteint. » : la limite mensuelle de tokens de contexte du plan est épuisée. Avatawork ne réessaie pas en boucle ; changer de plan (ou attendre le mois suivant) et, au besoin, réduire `PINECONE_CONTEXT_TOP_K` / `PINECONE_CONTEXT_SNIPPET_SIZE` (voir `ADMIN-GUIDE.md`) ;
4. si Pinecone rejette la clé : la remplacer dans Admin › Paramètres › Pinecone (voir `KEY-ROTATION.md`) ; sinon vérifier le statut Pinecone ;
5. lancer/observer la réconciliation cron ; un `UNKNOWN_OUTCOME` doit rester traçable localement ;
6. confirmer que les utilisateurs obtiennent une abstention/failure contrôlée et aucun résultat non autorisé ;
7. une fois la cause levée, **Vérifier maintenant** sur la fiche de chaque espace concerné (le contrôle automatique repasse aussi chaque minute) ; reprendre workspace par workspace.

## Priorité 2 — fraîcheur, mauvais classement ou citation

1. désactiver l'import concerné ou augmenter sa version ACL ;
2. comparer item ID, eTag, hash, version et provenance locale ;
3. remplacer le fichier si les métadonnées ont changé ;
4. exécuter `php scripts/evaluate-rag-reference.php` puis le benchmark réel approuvé ;
5. ne pas modifier le seuil `PINECONE_MIN_SCORE` sans enregistrer avant/après et taux d'abstention.

## Critères de clôture

Le contrôle d'accès est rétabli, les suppressions sont réconciliées, la clé éventuelle est rotatée, les tests d'isolation sont verts, les citations sont exactes et l'autorité de sécurité accepte la réouverture. Un test au fake seul ne clôt pas un incident fournisseur réel.
