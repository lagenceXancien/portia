# Gate 6 — Généralisation, santé et retrait client

## Onboarding commun

Les canaux `assisted` et `self_service` appellent les mêmes commandes et politiques. Aucune modification directe de base n’est autorisée. L’activation exige un tenant exact, un callback de consentement consommé, une authentification Microsoft fraîche, le rôle applicatif `Avatawork.TenantAdmin`, trois inscriptions distinctes, les deux rôles Selected exacts et une validation humaine du site/drive/racine/finalités.

## Santé et dérive

Le diagnostic workspace-scoped expose uniquement des états bornés et une référence de corrélation : connexion, identité SSO, credential délégué, grants délégué/service et site. Il ne retourne ni tenant brut, token, secret, fichier ni URL temporaire. La dérive interdit notamment toute permission Service autre que `read`.

## Revues et retrait

La revue d’accès liste les références pseudonymisées groupe→rôle et le nombre d’identités actives. Le retrait révoque localement la connexion, les identités, les grants, les sites et bindings et détruit les credentials délégués. Les copies importées restent en attente de la politique DPO ; aucune source SharePoint n’est supprimée.

## HOLD obligatoires

La généralisation ne peut pas être autorisée localement : rapport de pilote, deux tenants externes, SLO, tests de charge, RTO/RPO, revue sécurité indépendante, DPIA, responsables nommés, alertes/astreinte, contrats et signatures manquent. SCIM reste différé sauf exigence écrite du premier client.

Les seuils SLO, rétention, cohortes et support ne doivent pas être inventés. Les templates de preuve dans `docs/microsoft-integration/evidence/` sont à compléter par les propriétaires formels.
