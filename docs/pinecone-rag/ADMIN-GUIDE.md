# Guide administrateur — RAG Pinecone et AX Brain

État au 02/10/2026. La partie Microsoft (applications Entra, certificats,
ouverture des sites) est dans `docs/microsoft-integration/ADMIN-GUIDE.md`.
L'état d'ensemble du module est résumé dans
[`status/ETAT-2026-10-02.md`](status/ETAT-2026-10-02.md).

## Avant la production : dimensionner le plan Pinecone

C'est le premier prérequis. Chaque recherche d'AX Brain consomme des
**tokens de contexte** Pinecone : avec les réglages par défaut (12 passages de
2 048 tokens au plus), compter environ **15 000 tokens par recherche**.

Le 02/10/2026, la limite mensuelle du plan Starter (500 000 tokens de
contexte) a été atteinte après une quarantaine de recherches. Ensuite, plus
aucune recherche n'aboutit jusqu'au mois suivant ou au changement de plan.

Pour choisir le plan : nombre de recherches attendues par mois × 15 000
tokens, avec une marge. Deux réglages du `.env` réduisent la consommation par
recherche, au prix de moins de contexte pour le modèle :

| Variable | Défaut | Bornes | Effet |
|---|---|---|---|
| `PINECONE_CONTEXT_TOP_K` | 12 | 1 à 64 | Nombre de passages demandés |
| `PINECONE_CONTEXT_SNIPPET_SIZE` | 2048 | 512 à 8192 | Taille maximale d'un passage, en tokens |

Quand le quota est atteint, l'écran Pinecone affiche pour l'espace concerné
« Le quota Pinecone est atteint. » et le chat répond que les documents ne
peuvent pas être consultés pour le moment. Avatawork ne réessaie pas en
boucle. Après le changement de plan, utiliser **Vérifier maintenant** (voir
plus bas).

## Préparer le serveur

Dans le `.env` (voir aussi `docs/MONTER-UN-SERVEUR.md`) :

- `PINECONE_GLOBAL_ENABLED=true` : autorisation du serveur ; `false` coupe
  AX Brain partout ;
- `INTERNAL_KNOWLEDGE_MODELS` : modèles autorisés à lire les documents,
  séparés par des virgules (ou dans l'admin, voir plus bas). Vide hors
  développement, **aucun** modèle n'est autorisé et AX Brain reste muet ;
- `MICROSOFT_IMPORT_SCANNER_COMMAND` : l'antivirus. Chaque fichier SharePoint
  est analysé avant indexation ; sans antivirus, aucun import n'aboutit. Sur
  un VPS : `/usr/local/bin/avatawork-scan`, installé par
  `scripts/provision-vps.sh` ;
- le cron chaque minute (`php cron.php`).

`php bin/check-server.php` contrôle les modèles autorisés et l'antivirus dans
sa section **AX BRAIN** (affichée quand `PINECONE_GLOBAL_ENABLED` est vrai) ;
hors développement, l'absence de l'un ou l'autre est bloquante.

## Admin › Paramètres › Pinecone

`/admin/settings/pinecone`.

- **Connexion au service documentaire** : coller la **clé API Pinecone**.
  Avatawork la chiffre avant de l'enregistrer et ne l'affiche plus jamais. La
  clé de référence interne est créée au premier enregistrement.
  `PINECONE_API_KEY` dans le `.env` ne sert plus que de repli.
- **État de préparation** › **Diagnostic technique avancé** : clé présente,
  clé de référence, API 2026-04, région européenne, autorisation du serveur,
  autorisation Avatawork, vérification réelle du service, puis quatre
  contrôles d'exploitation :
  - **Modèles autorisés à lire les documents** (`INTERNAL_KNOWLEDGE_MODELS`) ;
  - **Antivirus des imports** ;
  - **Planificateur (cron)** : en panne après trois passages manqués
    (180 secondes par défaut, réglable par `CRON_EXPECTED_INTERVAL_SECONDS`) ;
  - **Plugin AX BRAIN** : sans lui, le chat n'a pas d'outil de connaissances.
- **Activation des connaissances SharePoint** › **Autorisation Avatawork** :
  interrupteur qui coupe ou rouvre AX Brain pour tous les espaces, sans toucher
  au serveur.
- **Réglages des connaissances** : score de pertinence minimum et modèles
  autorisés à lire les documents internes (un par ligne). Un champ vide garde
  la valeur du serveur, affichée en gris.
- **Assistants par workspace** : pour chaque espace, son état, la **cause**
  en cas d'interruption (clé refusée, quota atteint, délai dépassé…) et la date
  du **dernier échec**. Le nom de l'espace ouvre sa fiche.

Sur la fiche d'un espace dans l'admin (`/admin/workspaces/{id}`), le bloc **Connaissances
SharePoint** reprend l'état et propose **Vérifier maintenant** quand le service
n'est pas opérationnel : Avatawork interroge Pinecone tout de suite au lieu
d'attendre le contrôle automatique de chaque minute
(`POST /admin/api/workspaces/{id}/knowledge/verify`). Le même bloc porte
**Approuver le contrôle sécurisé V2** / **Retirer l'approbation du pilote** :
sans cette approbation, AX Brain reste fermé pour l'espace.

## Propriétaire de l'espace

Le propriétaire configure Microsoft 365 depuis les paramètres de l'espace,
puis choisit ses dossiers SharePoint dans **Sources** › **Ajouter un dossier
SharePoint** (fenêtre en trois étapes : Site, Documents, Dossier Avatawork).
La synchronisation est ensuite automatique.

Un Dossier Avatawork limite le périmètre de recherche ; il ne contient aucune
copie du texte SharePoint et ne donne aucun droit documentaire.

## Bloc « Connaissances » de la page Sources

En haut de **Sources** (`/app/sources#knowledge`), visible par tous les
membres d'un espace partagé :

- l'**état** (Disponible, Préparation en cours, Temporairement indisponible…) ;
- s'il reste quelque chose à faire : la **prochaine étape** en une phrase,
  **qui doit agir** (« À faire par vous », « À faire par le propriétaire de
  l'espace (nom) » ou « À faire par l'administration Avatawork ») et un bouton ;
- deux chiffres : **documents prêts** et, pour le membre, **que vous pouvez
  consulter** (selon ses propres droits SharePoint).

Pour le propriétaire seulement : les **fichiers à revoir**. Chaque source
indique « N à revoir » ; la fenêtre **Fichiers à revoir** les liste par nom,
regroupés par raison en mots simples (refusé par l'antivirus, pas de texte
lisible, format non lu, plus de 25 Mo, déplacé dans SharePoint…). Un fichier
interrompu par un service a un bouton **Réessayer**. Les autres sont repris
automatiquement à la synchronisation suivante, sauf quand le contenu lui-même
est en cause (antivirus, format, fichier illisible).

Le menu de chaque source permet aussi de **Réessayer** / **Réactiver**,
**Suspendre** (la source garde sa configuration) ou **Retirer** (elle est aussi
retirée de Pinecone).

## Dans le chat

- Le chat interroge les connaissances de l'espace avec
  `search_workspace_knowledge`, si le modèle choisi fait partie des modèles
  autorisés. Sinon, il l'indique (« Modèle non autorisé »).
- Chaque résultat Pinecone est revérifié avec l'identité Microsoft du membre
  avant d'être donné au modèle.
- Les documents sont cités **[D1]**, **[D2]**… et la citation montre le
  **nom du fichier**.
- Une conversation rangée dans un dossier cherche dans ce dossier **et ses
  sous-dossiers**. Si le dossier ne contient aucun document SharePoint, la
  recherche porte sur tout l'espace, et le chat le dit.
- Si le service est indisponible (quota, panne), le chat le dit au lieu de
  répondre sans source. Sans source suffisante, il s'abstient.

## Commandes utiles

```shell
php bin/console app:rag:verify-connection --workspace=<ID>   # teste la connexion Pinecone d'un espace
php bin/console app:rag:smoke-test --workspace=<ID>          # Assistant isolé, texte synthétique, puis nettoyage
```

Le smoke test n'utilise aucun contenu SharePoint ou client. Un échec de
nettoyage est signalé sans secret ni identifiant fournisseur.

Sous Windows local, le cron s'installe avec `.\scripts\install-local-cron.ps1`
(PowerShell administrateur).

## Signaux d'alerte

- résultat ou citation d'un autre espace ou d'une autre organisation ;
- citation absente ou non reliée à un document SharePoint ;
- espace « Interrompu » dans **Assistants par workspace** (clé refusée, quota,
  délais répétés) ;
- écart entre la version SharePoint et le document indexé ;
- secret, contenu de document ou URL Pinecone dans une réponse ou un journal.

Dans ces cas, appliquer le [runbook d'incident](INCIDENT-RUNBOOK.md).
