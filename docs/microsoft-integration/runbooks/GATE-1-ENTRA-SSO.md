# Gate 1 — Runbook Entra SSO et révocation

> **État au 02/10/2026.** Runbook historique. Écarts avec le code actuel : la révocation d'urgence n'a plus d'écran (API seulement) et exige d'être **propriétaire** de l'espace, pas manager ; les certificats se créent et se tournent avec `php bin/console app:microsoft:certificates` (`--rotate`, puis `--activate=<version>`). Voir `../ADMIN-GUIDE.md`.

## Invariants déployables

- Inscription distincte `Avatawork SSO`, multitenant organisations uniquement.
- Authorization code + PKCE S256 ; `state`, `nonce`, browser binding et transaction à usage unique.
- Scopes `openid profile` uniquement. Aucun scope Graph et aucun jeton Microsoft dans le navigateur.
- Identité stable et unique par connexion : `tenant_id + object_id`. L’e-mail, l’UPN, `preferred_username` et le nom restent des attributs d’affichage non autorisants.
- `groupMembershipClaims=ApplicationGroup` ; seuls les Object IDs directement assignés sont rapprochés. `hasgroups`, distributed claims et overage échouent fermés sans appel d’annuaire Graph.
- Rôles applicatifs admis : `Avatawork.User`, `Avatawork.TenantAdmin`. Ce dernier produit au plus le rôle workspace `manager` et jamais le rôle global `ADMIN`.
- Les inscriptions, redirect URIs, credentials et Enterprise Applications production/hors-production sont séparés.

## Création contrôlée de l’inscription

1. Partir du manifeste production ou non-production versionné dans `docs/microsoft-integration/entra/`.
2. Remplacer l’URI HTTPS d’exemple par l’unique URI exacte de l’environnement.
3. Vérifier que les flux implicites sont désactivés et que `requiredResourceAccess` ne contient aucune permission Graph.
4. Sur le service principal Enterprise Application, activer `appRoleAssignmentRequired=true`.
5. Assigner directement les groupes retenus à l’Enterprise Application et à l’un des deux app roles. Ne pas utiliser leur nom comme identifiant Avatawork.
6. Configurer dans les options Avatawork `microsoft.sso.client_id` et `microsoft.sso.is_enabled`; ne mettre aucun credential en base.
7. Préférer une fédération de workload qui renouvelle `MICROSOFT_SSO_CLIENT_ASSERTION`. À défaut, injecter depuis le coffre le trousseau versionné `MICROSOFT_SSO_CERTIFICATE_KEYRING` et sa version courante.

## Rotation du certificat

1. Ajouter la nouvelle paire privée/certificat comme une nouvelle version dans le coffre et publier la partie publique sur l’inscription Entra.
2. Conserver temporairement l’ancienne version, basculer `MICROSOFT_SSO_CERTIFICATE_CURRENT_VERSION`, puis redémarrer les instances.
3. Exécuter une authentification de test avec inspection de l’en-tête `kid` et vérifier la métrique `microsoft_sso_result_total{result="accepted"}`.
4. Retirer l’ancien certificat Entra, puis sa clé privée du coffre après la fenêtre de rollback approuvée.
5. Archiver les preuves de succès et de révocation sans assertion, token, e-mail ou Object ID brut.

## Révocation d’urgence

L’endpoint `POST /api/workspaces/{workspace_id}/microsoft/emergency-revocations` exige : session cookie émise depuis moins de cinq minutes, CSRF same-origin, permission manager, motif de 8 à 160 caractères. La portée `platform` exige en plus le rôle global `ADMIN`.

Les versions d’autorisation de l’identité, du membership, de la connexion ou du workspace sont incrémentées atomiquement. La requête Avatawork suivante invalide le JWT et le cache ACL de requête. Cette action ne peut pas annuler une requête Graph déjà acceptée par Microsoft.

Réactivation : diagnostiquer et documenter l’incident, refaire un onboarding exact-tenant, réassigner explicitement les groupes, puis ouvrir une nouvelle session. Ne jamais décrémenter une version d’autorisation.

## Procédure de preuve réelle — HOLD

Dans un tenant Microsoft de test autorisé : prouver utilisateur non assigné refusé, compte désactivé refusé, rôle absent refusé, groupe direct ajouté/retiré réconcilié, overage refusé, rotation et révocation certificat, séparation prod/hors-prod et effet d’une révocation d’urgence au prochain checkpoint. Capturer uniquement IDs de cas pseudonymisés, horodatages, résultat et build SHA.

## Rollback

Désactiver `microsoft.sso.is_enabled`, suspendre les connexions workspace, révoquer le credential Entra, puis conserver les lignes d’identité/audit pour investigation et obligations de rétention. Ne pas restaurer le SSO avant une nouvelle validation négative.
