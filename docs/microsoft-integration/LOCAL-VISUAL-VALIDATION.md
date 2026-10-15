# Validation visuelle locale Microsoft

La preparation locale est automatisee par :

```powershell
php bin\console app:microsoft:prepare-local
php bin\console app:cache:warm --clear
```

Cette commande cree trois certificats applicatifs distincts et la cle de chiffrement des jetons sous `var/microsoft-local`, configure `https://avatawork.lvh.me`, et ne journalise aucune cle privee.

Sur le poste de developpement courant, Apache XAMPP sert deja le dossier `public` en HTTPS. Une autorite locale a ete placee dans le magasin de confiance de l'utilisateur Windows et un certificat serveur `CA:FALSE`, limite aux noms Avatawork locaux, est actif. La sauvegarde de la configuration Apache precedente est `C:\xampp\apache\conf\extra\httpd-ssl.conf.avatawork-backup-20260813`.

## Point de depart unique

Ouvrir `https://avatawork.lvh.me/admin/settings/microsoft`.

L'ecran fournit les callbacks exacts, les trois manifestes non-production adaptes a l'hote local, les trois certificats publics, le controle de preparation et les trois seuls champs locaux a renseigner : les Application (client) IDs remis par Entra.

En developpement (`ENVIRONMENT` = dev, development ou local), les manifestes servis sont les modeles non-production ; ailleurs, ceux de production.

Puis ouvrir `https://avatawork.lvh.me/app/workspace/microsoft` (mise a jour du 02/10/2026). L'ecran tient en trois etapes : confirmer l'organisation Microsoft (role `Avatawork.TenantAdmin` requis), relier son compte Microsoft, puis choisir les documents dans Sources. Le choix d'un site, de sa bibliotheque, du dossier et du Dossier Avatawork se fait ensuite dans `https://avatawork.lvh.me/app/sources`, bouton « Ajouter un dossier SharePoint ». Le parcours complet est decrit dans `ADMIN-GUIDE.md`.

## Actions qui exigent une autorite Microsoft humaine

1. Creer les trois inscriptions Entra a partir des manifestes telecharges et charger chaque certificat public sur l'inscription correspondante.
2. Affecter directement les groupes a l'Enterprise Application SSO, sans jamais produire le role global `ADMIN`.
3. Accorder `Sites.Selected` en `read` aux applications Delegated et Service sur le seul site choisi (l'ecriture deleguee `write` est facultative), puis donner le consentement administrateur requis.
4. Saisir les trois client IDs dans l'ecran Avatawork, accepter le consentement interactif et realiser les preuves sur le tenant.

Ces preuves externes restent HOLD tant qu'elles n'ont pas ete observees. Aucun pilote externe ne doit etre declare GO sur la seule base des tests locaux.
