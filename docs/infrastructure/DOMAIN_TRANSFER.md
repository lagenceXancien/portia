# Transfert du nom de domaine

Procédure pour transférer le domaine du produit à l'acquéreur sans coupure
(US-166 à US-168). Le domaine est détenu par le vendeur ; le développement
n'a accès ni au compte du bureau d'enregistrement, ni à la zone DNS. Cette
procédure est à exécuter par le vendeur et l'acquéreur ensemble ; elle n'a
pas pu être testée.

## 1. Ce qui est observable publiquement

Relevé le 01/10/2026 par une résolution DNS publique.

| Élément | Valeur observée |
| --- | --- |
| Domaine | `avatawork.com` |
| Serveurs de noms | `ns1.dns-parking.com`, `ns2.dns-parking.com` : zone hébergée chez Hostinger |
| Adresses du site | deux adresses IPv4 |
| Courrier entrant | `mx1.hostinger.com`, `mx2.hostinger.com` |
| Politique d'envoi | SPF autorisant Hostinger et MailerSend |
| Titulaire | masqué par le service d'anonymisation du bureau d'enregistrement |

L'audit indique que le domaine est enregistré chez NameCheap et que le
verrou de transfert est posé. La zone DNS n'est donc pas gérée chez le
bureau d'enregistrement, mais chez l'hébergeur : le transfert a deux volets,
l'enregistrement et la zone.

Le SPF autorise MailerSend : c'est un indice sur le prestataire d'envoi des
courriels de la production, à confirmer dans l'inventaire des fournisseurs
([US-133](../audit/remediation/US-133-supplier-contracts-request.md)).

## 2. Deux façons de transférer

| Option | Ce qui change | Durée | Risque de coupure |
| --- | --- | --- | --- |
| A. Changement de compte chez le même bureau d'enregistrement | le domaine passe au compte de l'acquéreur ; serveurs de noms inchangés | de quelques heures à quelques jours selon le bureau | aucun si les serveurs de noms ne changent pas |
| B. Transfert vers un autre bureau d'enregistrement | nouveau bureau, nouveau contrat ; serveurs de noms conservés si on le demande | jusqu'à cinq jours après remise du code, davantage si un contact doit confirmer | aucun si les serveurs de noms et la zone ne changent pas pendant le transfert |

Dans les deux cas, la zone DNS chez Hostinger reste en place tant que les
serveurs de noms ne sont pas modifiés : le site et le courrier continuent
de fonctionner. Le changement d'hébergeur de la zone est une opération
distincte, à faire après, si l'acquéreur le souhaite.

## 3. Avant le transfert

| Étape | Qui | Contrôle |
| --- | --- | --- |
| Capture horodatée du compte du bureau d'enregistrement montrant le titulaire, US-166 | vendeur | reçue et rangée hors du dépôt |
| Export complet de la zone DNS depuis Hostinger, tous les enregistrements avec leurs durées de vie | vendeur | fichier remis à l'acquéreur, relu : A, AAAA, CNAME, MX, TXT dont SPF, DKIM et DMARC, et tout enregistrement de vérification |
| Résolution publique enregistrée comme référence | acquéreur | sortie de `dig` pour NS, A, MX, TXT, gardée |
| Vérifier que le domaine est transférable | vendeur | plus de 60 jours depuis l'enregistrement ou le dernier transfert ; pas de litige ; adresse du contact administratif valide et lue par le vendeur |
| Compte de destination créé | acquéreur | compte au nom de la société, avec authentification à deux facteurs |
| Date convenue | les deux | hors période de campagne ou de pic d'usage |

## 4. Le jour du transfert

| Étape | Qui | Détail |
| --- | --- | --- |
| 1 | vendeur | désactiver l'anonymisation du titulaire si le bureau l'exige pour le transfert |
| 2 | vendeur | lever le verrou de transfert, `clientTransferProhibited` |
| 3 | vendeur | générer le code d'autorisation, dit Auth-Code ou code EPP |
| 4 | vendeur | **remettre le code par un canal sûr** : gestionnaire de mots de passe partagé, ou message chiffré. **Jamais par courriel en clair, jamais dans le dépôt, jamais dans un ticket** |
| 5 | acquéreur | engager le transfert ou le changement de compte avec ce code ; demander la conservation des serveurs de noms |
| 6 | les deux | répondre aux courriels de confirmation du bureau de départ et d'arrivée dans les délais indiqués |
| 7 | acquéreur | dès réception : reposer le verrou de transfert ; réactiver l'anonymisation ; vérifier les contacts |
| 8 | vendeur | invalider le code remis : un transfert accompli le rend inutile, mais un code resté valide est un secret qui traîne |

Le verrou n'est levé que pendant le transfert. Un domaine sans verrou peut
être transféré par quiconque possède le code.

## 5. Après le transfert

| Contrôle | Attendu |
| --- | --- |
| Résolution publique de NS, A, MX, TXT | identique à la référence prise avant |
| Site | répond en HTTPS avec le certificat attendu |
| Courrier | un message envoyé et un message reçu passent ; SPF, DKIM et DMARC inchangés |
| Compte du bureau d'enregistrement | au nom de l'acquéreur, deux facteurs activés, verrou posé, renouvellement automatique et moyen de paiement de l'acquéreur |
| Accès à la zone DNS | l'acquéreur a un accès nominatif à la zone chez Hostinger, ou la zone est recréée chez un hébergeur de son choix à partir de l'export, puis les serveurs de noms sont changés, avec un délai de propagation à prévoir |
| Accès du vendeur | retirés |

## 6. Remise des accès

| Accès | Forme de remise |
| --- | --- |
| Compte du bureau d'enregistrement | transfert de titularité, pas partage du mot de passe |
| Zone DNS chez Hostinger | compte ou rôle nominatif pour l'acquéreur, puis retrait du vendeur |
| Boîtes et redirections de courrier du domaine | inventaire remis, accès transférés |
| Enregistrements de vérification de tiers, par exemple SPF MailerSend, Google | inventaire : chacun correspond à un service dont le compte doit lui aussi être transféré |

## 7. Ce qui n'a pas été fait

| Point | Raison |
| --- | --- |
| Test de transférabilité | demande l'accès au compte du bureau d'enregistrement |
| Export de la zone | demande l'accès à Hostinger |
| Vérification du titulaire | le WHOIS est anonymisé ; seule la capture du compte le montre |
