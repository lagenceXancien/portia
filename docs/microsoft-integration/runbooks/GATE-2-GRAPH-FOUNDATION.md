# Gate 2 — Runbook Graph hybride et `Sites.Selected`

> **État au 02/10/2026.** Runbook historique. Aujourd'hui, AX Brain n'a besoin que d'un accès `read` pour les deux applications (Delegated et Service) sur chaque site ; `write` pour Delegated est facultatif (écritures SharePoint seulement). Le propriétaire de l'espace reçoit des instructions à copier, avec une ligne `Grant-PnPEntraIDAppSitePermission` par application, quand il ajoute un site non encore ouvert. Les certificats sont créés par `php bin/console app:microsoft:certificates`. Voir `../ADMIN-GUIDE.md`.

## Séparation obligatoire

Trois inscriptions multitenant, distinctes par environnement et par client ID :

1. `Avatawork SSO` : OIDC uniquement, aucune permission Graph.
2. `Avatawork SharePoint Delegated` : authorization code + PKCE, `Sites.Selected` délégué, `openid profile offline_access`; le grant du site pilote doit être `write`.
3. `Avatawork SharePoint Service` : client credentials, `Sites.Selected` application; le grant du site pilote doit être `read` uniquement.

Le démarrage échoue fermé si Graph est activé et si un ID est absent, invalide ou partagé. Les manifests versionnés interdisent les permissions globales. Les certificats, assertions de workload et clés maîtresses sont injectés par le coffre de la plateforme, jamais par Git ou la base.

## Octroi externe du site

Cette action est exécutée par une identité administrative distincte des deux applications runtime. Elle n’est jamais appelée par Avatawork :

1. Résoudre et consigner le site exact, son tenant et son propriétaire métier.
2. Avec un outil administratif approuvé disposant temporairement des droits nécessaires, créer une permission ciblée sur `POST /sites/{site-id}/permissions` pour le client Delegated avec `roles: ["write"]`.
3. Créer séparément la permission du client Service avec `roles: ["read"]`.
4. Retirer les droits élevés de l’outil administratif.
5. Enregistrer dans Avatawork les deux métadonnées de grant, puis lancer le probe manager-only.
6. Conserver les request IDs et la preuve tenant dans le registre de preuve, sans token ni nom de fichier.

Un probe de lecture réussi ne prouve pas l’écriture déléguée. La preuve `write` est produite seulement par le scénario contrôlé de Gate 5. Toute tentative locale de mutation app-only est refusée avant acquisition de token.

## Révocation

- Grant unitaire : l’administrateur externe liste la permission ciblée du site puis appelle `DELETE /sites/{site-id}/permissions/{permission-id}`. Le probe suivant doit retourner `grant_missing_or_user_denied`.
- Consentement tenant-wide : supprimer le grant OAuth/service principal de l’Enterprise Application concernée, sans toucher aux deux autres inscriptions.
- Incident Avatawork : suspendre d’abord la connexion locale. Cela ferme le point de contrôle suivant, révoque les credentials locaux et détruit logiquement les secrets chiffrés. La révocation Microsoft est ensuite réalisée hors bande.
- Une requête déjà acceptée par Microsoft ne peut pas être annulée ; elle doit être réconciliée par correlation/request ID.

## Rotation et reconnexion

1. Ajouter le nouveau certificat ou credential fédéré sans retirer l’ancien.
2. Publier sa version comme courante dans le secret store.
3. Vérifier l’acquisition sur le tenant de test et les probes.
4. Retirer l’ancienne clé dans Entra, puis du keyring seulement après expiration de la fenêtre de retour arrière.
5. Pour les refresh tokens, un `invalid_grant`, `interaction_required` ou `consent_required` passe le credential à `REAUTH_REQUIRED`, détruit le secret local et interdit toute boucle de retry.
6. La rotation de clé maîtresse conserve la lecture des anciennes versions et écrit exclusivement avec la version courante ; reprendre l’opération est idempotent.

## Validation réelle à joindre

- captures/export de permissions des trois applications et preuve de client IDs distincts ;
- preuve d’un grant Delegated `write` et Service `read` sur un site non sensible ;
- échec d’écriture avec Service ;
- révocation unitaire et tenant-wide ;
- rotation certificat/credential et clé maîtresse ;
- logs montrant uniquement codes bornés, pseudonymes tenant et IDs de corrélation.

Sans ces pièces, la Gate 2 reste `HOLD externe` et aucun pilote n’est autorisé.
