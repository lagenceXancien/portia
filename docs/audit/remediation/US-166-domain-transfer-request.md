# US-166 à US-168 — Transfert du nom de domaine : pièces et procédure

À l'attention du vendeur et de l'acquéreur. Préparé le 2026-10-01 par le
développement. Procédure détaillée :
[DOMAIN_TRANSFER.md](../../infrastructure/DOMAIN_TRANSFER.md).

## État des stories

| Story | Sujet | État |
| --- | --- | --- |
| US-166 | Capture horodatée du compte du bureau d'enregistrement | **à fournir par le vendeur** |
| US-167 | Code d'autorisation et verrou de transfert | **à remettre par le vendeur**, par un canal sûr, le jour du transfert |
| US-168 | Procédure de transfert et accès DNS | procédure rédigée ; **non testée**, accès DNS non remis |

## Ce que le développement a pu constater

| Point | Constat du 01/10/2026 |
| --- | --- |
| Zone DNS | hébergée chez Hostinger, pas chez le bureau d'enregistrement : deux volets à transférer |
| Courrier du domaine | chez Hostinger ; politique SPF autorisant aussi MailerSend |
| Titulaire | invisible publiquement |
| Verrou de transfert | posé, selon l'audit |

## Règle absolue sur le code d'autorisation

Le code d'autorisation permet à quiconque le détient de transférer le
domaine. Il ne doit figurer ni dans un courriel en clair, ni dans ce dépôt,
ni dans un ticket, ni dans une capture d'écran. Il se remet par un
gestionnaire de mots de passe partagé ou un message chiffré, et seulement au
moment du transfert, verrou levé pour la durée de l'opération.

## Suivi

| Étape | Fait le | Par | Preuve rangée hors du dépôt |
| --- | --- | --- | --- |
| Capture du compte montrant le titulaire | | | |
| Export de la zone DNS remis et relu | | | |
| Référence DNS publique enregistrée | | | |
| Transférabilité vérifiée | | | |
| Code remis par canal sûr, verrou levé | | | |
| Transfert accompli, verrou reposé | | | |
| Contrôles après transfert réussis | | | |
| Accès DNS remis, accès du vendeur retirés | | | |
