# Matrice de preuves externes Microsoft

Chaque ligne exige une date, un environnement, un tenant/workspace pseudonymisé, un exécutant, un résultat, une référence de preuve non secrète et un approbateur. Ne jamais coller de token, cookie, secret, contenu, nom de fichier ou URL d’upload.

| Scénario | Résultat attendu | État |
|---|---|---|
| Utilisateur non assigné à l’Enterprise Application | SSO refusé | HOLD |
| Tenant/issuer/audience/nonce/state/PKCE/oid incorrect, email absent | Validation conforme, email jamais requis | HOLD E2E |
| Rejeu/substitution token ou callback | Transaction consommée une fois, refus | HOLD E2E |
| Groupe retiré / compte désactivé | Effet normal à expiration ; urgence au prochain checkpoint | HOLD |
| Workspace A/tenant A vers B | 404/refus sans métadonnée | HOLD deux tenants |
| Delegated `write`, Service `read` | Lecture/écriture attendues ; Service write refusé | HOLD |
| `Sites.Selected` absent/révoqué | Refus et santé dégradée | HOLD |
| Pagination, 429/Retry-After, panne et circuit | Bornes et dégradation sûre | HOLD charge |
| Refresh token révoqué / certificats-clés tournés | Réauth/retrait sans fuite | HOLD |
| eTag changé, source déplacée/supprimée | État explicite, aucune copie silencieuse | HOLD |
| Import dupliqué / contenu malveillant | Idempotence, scanner fail-closed | HOLD scanner |
| Upload interrompu/repris/ambigu/collision | Reprise offset, UNKNOWN_OUTCOME, aucun overwrite | HOLD |
| Retrait entreprise | Credentials détruits, jobs arrêtés, sources intactes | HOLD |
| Logs/traces | Aucun secret/contenu/URL session/nom inutile | HOLD inspection |
| MySQL upgrade/fresh/rollback | Schéma et contraintes conformes | HOLD serveur MySQL |
