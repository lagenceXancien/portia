# Journal des changements

Les changements suivent les catégories sécurité, correction, évolution et
exploitation. Les détails directement exploitables restent dans les avis de
sécurité privés jusqu'à la fin de la divulgation coordonnée.

## 4.1.1 — release candidate d'audit

### Sécurité

- Confinement par défaut des actifs distants, webhooks fournisseur et paiements
  hors ligne.
- Durcissement des frontières fournisseur, des callbacks et du fulfillment.
- Contrôles d'autorisation multi-tenant sur voix, workspaces, bibliothèque et
  présentations client.
- Sessions navigateur `HttpOnly`, protection CSRF, OAuth/OIDC transactionnel et
  récupération de compte à usage unique.
- Préparation du chiffrement BYOK et de l'effacement orchestré.

### Produit

- Avatawork devient la source de vérité du manifeste, des icônes et du récit
  public.

### Exploitation

- CI bloquante, scan de secrets, audits de dépendances, health checks et dossier
  de preuves rattaché au SHA.

La date de publication sera ajoutée seulement après passage des gates G0 à G8.
