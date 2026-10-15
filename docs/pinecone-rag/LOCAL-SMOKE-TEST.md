# Smoke test local Pinecone / AX Brain

Ce parcours est limite a un workspace, un document synthetique et une question. Il ne cree aucun compte, abonnement ou deploiement et n'automatise aucun import.

## Demarrage securise

Depuis PowerShell, a la racine du depot :

```powershell
.\scripts\start-pinecone-local-smoke.ps1
```

L'assistant :

- genere et valide une configuration Apache locale isolee sur le port `8443` ;
- ne modifie et ne redemarre pas l'Apache XAMPP principal ;
- demande une confirmation explicite avant d'ouvrir la coupe-circuit d'environnement ;
- demande la cle Pinecone dans une invite masquee ;
- genere `PINECONE_REFERENCE_KEY` en memoire avec un generateur cryptographique ;
- utilise `PINECONE_API_VERSION=2026-04`, `PINECONE_REGION=eu`, `PINECONE_GLOBAL_ENABLED=true` et `PINECONE_MIN_SCORE=0` ;
- verifie le bootstrap du backend ;
- lance l'instance isolee avec les variables uniquement dans son environnement de processus ;
- limite cette instance au dossier `public` d'Avatawork et bloque les routes XAMPP sensibles ;
- verifie que la route XAMPP `phpinfo` est inaccessible sur cette instance ;
- ne stocke aucun secret dans `.env`, Git, un fichier ou la base ;
- arrete l'instance isolee a la fin du test.

Laisser la fenetre PowerShell ouverte pendant tout le smoke test. Si elle est fermee brutalement, executer :

```powershell
.\scripts\stop-pinecone-local-smoke.ps1
```

Cette configuration est deliberement ephemere. Une nouvelle execution genere une nouvelle cle de reference : terminer le parcours dans une seule session, sans redemarrer Apache entre l'import et la recherche.

## Perimetre du parcours

1. Ouvrir `https://avatawork.lvh.me:8443/admin/settings/pinecone` et verifier que la configuration serveur est prete.
2. Activer l'option operateur.
3. Ouvrir `https://avatawork.lvh.me/app/sources` (l'ancienne adresse `/app/workspace/knowledge` y redirige depuis la refonte) et activer les connaissances d'un seul workspace depuis le bloc « Connaissances ».
4. Importer explicitement un seul document synthetique via le parcours SharePoint existant.
5. Attendre la fin de l'indexation.
6. Poser une seule question dont la reponse figure textuellement dans le document.
7. Verifier la reponse, l'abstention eventuelle et la citation locale Avatawork. Aucune URL ni aucun identifiant Pinecone ne doit apparaitre.
8. Revenir dans la fenetre PowerShell et appuyer sur Entree pour fermer la coupe-circuit d'environnement.

Ne pas supprimer l'Assistant ou le fichier distant pendant ce smoke test sans autorisation explicite. Leur nettoyage fournisseur reste une action separee.
