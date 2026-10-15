# Décision SCIM

Statut : **différé, non déclenché**. Le premier client doit fournir une exigence écrite avant promotion en P0.

Si déclenché, le design doit utiliser une configuration et un credential rotatif propres à chaque connexion, filtrer toute requête par workspace+tenant, être idempotent et audité, et mapper l’identité stable exclusivement par `tid + oid`. Email/UPN/display name restent des attributs modifiables et ne servent jamais de clé d’autorisation ou de rapprochement automatique.

La décision doit préciser : objets Users/Groups requis, désactivation/suppression, groupes imbriqués, conflits, fréquence, SLA, secret/certificat, rotation, rétention, tests inter-tenant et propriétaire. Sans ces réponses, aucun endpoint SCIM n’est exposé.
