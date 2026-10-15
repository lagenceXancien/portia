# Rotation ou invalidation de la clé Pinecone

1. fermer la coupe opérateur et `PINECONE_GLOBAL_ENABLED` ; confirmer qu'AX Brain s'abstient sans appel fournisseur ;
2. générer une nouvelle clé dédiée dans Pinecone avec le périmètre minimal approuvé — action utilisateur ;
3. coller la nouvelle valeur dans Admin › Paramètres › Pinecone › **Clé API Pinecone** (mise à jour du 02/10/2026 : c'est désormais le chemin principal ; la clé est chiffrée et jamais réaffichée, `PINECONE_API_KEY` n'est qu'un repli). Jamais dans Git, un ticket ou une conversation. L'enregistrement remet à zéro l'état d'échec de chaque espace pour une nouvelle vérification ; il ne change pas la clé de référence ;
4. si la clé passe encore par `PINECONE_API_KEY`, redémarrer les processus ; l'adaptateur lit la clé à chaque appel et son diagnostic n'expose qu'une empreinte tronquée ;
5. ouvrir temporairement un workspace non sensible et vérifier création/description, Context API et réconciliation ;
6. invalider l'ancienne clé dans Pinecone — action utilisateur ;
7. vérifier qu'un processus conservant l'ancienne clé obtient uniquement `PINECONE_CREDENTIAL_INVALID` et que son circuit s'ouvre ;
8. rouvrir progressivement, enregistrer l'heure/acteur dans l'audit Avatawork, puis comparer consommation locale et fournisseur.

Rollback : refermer les coupes, restaurer une clé antérieure seulement si elle n'est pas compromise et avec accord sécurité. Une clé compromise n'est jamais réactivée.
