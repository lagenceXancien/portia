# Guide administrateur Microsoft

État au 02/10/2026. Ce guide décrit ce que l'application fait aujourd'hui. Les
runbooks et les fichiers `status/` des Gates 1 à 6 restent l'historique de la
construction ; quand ils divergent de ce guide, ce guide fait foi.

Trois rôles interviennent :

- **l'administrateur de la plateforme** Avatawork (rôle `ADMIN`) prépare le
  serveur et l'écran Admin › Paramètres › Microsoft ;
- **l'administrateur Microsoft** de l'organisation cliente agit dans Entra et
  SharePoint ;
- **le propriétaire de l'espace** connecte l'organisation et choisit les sites
  dans **Sources**.

## 1. Préparer le serveur (administrateur de la plateforme)

Sur le serveur, créer les certificats des trois applications et la clé qui
chiffre les jetons Microsoft :

```shell
php bin/console app:microsoft:certificates
```

La commande crée ce qui manque dans `var/microsoft/` (trousseaux des
certificats, certificats publics `.pem`, `token-master-keyring.json`) et écrit
les variables `MICROSOFT_*` correspondantes dans le `.env`. Elle n'affiche
jamais de clé privée. Ce dossier et ces variables sont à copier lors d'un
changement de serveur (voir `docs/MONTER-UN-SERVEUR.md`, section 5).

Ouvrir ensuite **Admin › Paramètres › Microsoft** (`/admin/settings/microsoft`).

**Préparation du serveur** : chaque contrôle est vert ou dit quoi faire.

- trois applications distinctes (trois Application (client) IDs différents) ;
- adresse de retour SharePoint exacte, en HTTPS ;
- certificat SSO, Delegated et Service : affiche « Valable jusqu'au … ».
  Le contrôle passe au rouge **30 jours avant l'expiration** : faire alors la
  rotation (section 4) ;
- clé de chiffrement des jetons.

**Applications Microsoft Entra** : pour chacune des trois applications, un
bouton **Manifeste** et un bouton **Certificat public**. Hors développement, le
manifest téléchargé est celui de production
(`docs/microsoft-integration/entra/*.production.template.json`), avec l'adresse
du site déjà remplie. Coller ensuite les trois Application (client) IDs remis
par Entra.

**URLs de redirection** : les deux adresses à recopier telles quelles dans
Entra (`/auth/microsoft` pour le SSO, `/microsoft/graph/callback` pour
Delegated).

**Imports SharePoint** : nombre de fichiers en attente par espace et par
organisation Microsoft. Un champ vide garde la valeur du serveur, affichée en
gris.

## 2. Actions à réaliser dans Microsoft (administrateur Microsoft)

Le bloc **Actions à réaliser dans Microsoft** liste les étapes dans l'ordre,
chacune avec ce qu'Avatawork en voit :

| Étape | Où | État affiché |
|---|---|---|
| Enregistrer les trois applications | Entra › App registrations : importer le manifest, charger le certificat public, coller l'ID dans Avatawork | « ID et certificats en place » quand les trois IDs et les trois certificats sont prêts |
| Donner le consentement administrateur | Chaque application › API permissions › « Grant admin consent » | Nombre d'organisations où il est donné |
| Attribuer le rôle `Avatawork.TenantAdmin` | Entra › Enterprise applications › **Avatawork SSO** › Users and groups, à chaque propriétaire d'espace | Nombre d'organisations connectées |
| Ouvrir chaque site SharePoint | `Sites.Selected` : accès **en lecture** pour **Avatawork SharePoint Delegated** et **Avatawork SharePoint Service**, site par site | Nombre de sites ouverts, ou en attente de Microsoft |

Règles inchangées : jamais `Sites.ReadWrite.All` ni `Files.ReadWrite.All` ;
aucun groupe Entra ne donne le rôle global `ADMIN`. L'écriture dans SharePoint
par l'application Delegated est facultative ; la lecture suffit à AX Brain.

## 3. Côté espace (propriétaire)

1. **Paramètres de l'espace › Microsoft 365** (`/app/workspace/microsoft`) :
   confirmer l'organisation Microsoft, puis chaque membre relie son propre
   compte Microsoft (**Relier mon compte Microsoft**). Sans le rôle `Avatawork.TenantAdmin`, l'écran le dit et indique
   où l'attribuer.
2. **Sources** (`/app/sources`) › **Ajouter un dossier SharePoint** : une
   fenêtre en trois étapes, **Site**, **Documents** (bibliothèque et dossier),
   **Dossier Avatawork**.
3. Si Microsoft n'a pas encore ouvert le site, la fenêtre affiche « Ce site
   n'est pas encore ouvert à Avatawork », la ligne de chaque accès en lecture
   manquant (vérification des droits des membres, synchronisation des
   documents) et un bouton **Copier les instructions**. Le texte copié, à
   envoyer à l'administrateur Microsoft, contient l'adresse du site, le nom et
   l'ID de chaque application, et une ligne PnP PowerShell par application :

   ```powershell
   Grant-PnPEntraIDAppSitePermission -AppId <ID> -DisplayName "Avatawork SharePoint Service" -Site <adresse du site> -Permissions Read
   ```

   Une fois l'accès donné, **Vérifier à nouveau** dans la même fenêtre.

Le suivi au quotidien (bloc « Connaissances », fichiers à revoir) est décrit
dans `docs/pinecone-rag/ADMIN-GUIDE.md`.

## 4. Rotation des certificats

Sans coupure de service :

```shell
php bin/console app:microsoft:certificates --rotate
```

ajoute une nouvelle version à côté de l'actuelle et affiche le chemin des
nouveaux certificats publics. Les charger sur les trois applications dans
Entra (Certificates & secrets), puis :

```shell
php bin/console app:microsoft:certificates --activate=<version affichée>
```

Redémarrer ensuite les workers longs (RoadRunner, Temporal) pour qu'ils lisent
la nouvelle version. Retirer l'ancien certificat d'Entra seulement après.
La clé de chiffrement des jetons n'est jamais tournée par cette commande :
les jetons chiffrés avec elle deviendraient illisibles.

## 5. En incident

**Leviers disponibles à l'écran**

- Admin › Paramètres › Pinecone › **Autorisation Avatawork** : coupe AX Brain
  pour tous les espaces. `PINECONE_GLOBAL_ENABLED=false` dans le `.env` fait
  de même côté serveur.
- Admin › fiche d'un espace : **Retirer l'approbation du pilote** (contrôle
  sécurisé V2), ou passer le type en « Personnel — sans SharePoint » ; dans les
  deux cas, AX Brain s'arrête pour cet espace.
- Propriétaire, dans **Sources** : **Suspendre** ou **Retirer** une source
  SharePoint.

**Actions sans écran (API uniquement)**

Les écrans d'incident (révocation d'urgence, suspension, santé, revue d'accès)
ont disparu avec la refonte V5. Les routes existent toujours, réservées au
**propriétaire de l'espace** connecté. Les faire passer par l'équipe
technique. Préfixe : `/api/workspaces/{workspace_id}/microsoft`.

| Action | Méthode et route | Remarques |
|---|---|---|
| Révocation d'urgence | `POST /emergency-revocations` | Corps : `scope` (`identity`, `connection`, `workspace` ou `platform`), `target_id` sauf pour `workspace`, `reason` (8 à 160 caractères). Session navigateur ouverte depuis moins de 5 minutes. `platform` exige en plus le rôle `ADMIN`. |
| Suspendre la connexion | `POST /connections/{connection_id}/suspend` | |
| Couper une capacité | `PUT /connections/{connection_id}/capabilities/{browse\|import\|write\|health}` | Corps : `{"enabled": false}` |
| Santé et dérive | `GET /connections/{connection_id}/health` | États bornés, aucun secret |
| Revue d'accès | `GET /connections/{connection_id}/access-review` | |
| Retrait du client | `POST /connections/{connection_id}/retire` | Révoque identités, accès, sites et liaisons ; ne supprime rien dans SharePoint |
| Déconnecter | `DELETE /connections/{connection_id}` | |
| Suspendre un site | `POST /sites/{site_id}/suspend` | |

Une requête déjà acceptée par Microsoft ne peut pas être annulée. Toute
intervention directe en base est interdite.
