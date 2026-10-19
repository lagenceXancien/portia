# Alertes et digests de veille

## Alertes urgentes

La decision d'alerte cree d'abord un `WatchAlert` durable. Le canal `internal`
correspond a cette alerte native, visible dans l'application Veille ; le canal
`email` utilise le proprietaire de la veille, ou le proprietaire du workspace
si l'ancien moniteur n'avait plus de proprietaire.

Chaque couple alerte/canal possede :

- une cle d'idempotence SHA-256 stable ;
- un nombre de tentatives et une date de derniere tentative ;
- une reference de livraison ou un code d'erreur non sensible ;
- un booleen de livraison persiste apres chaque canal.

Une activite rejouee ignore les canaux deja livres. Les emails portent aussi un
`Message-ID` deterministe. Une panne laisse l'alerte en `failed`; le cron la
reprend au passage suivant. Un acquittement est idempotent et n'empeche pas la
reprise d'un canal encore en erreur.

La deduplication semantique est appliquee par requete et index pendant sept
jours. L'ancienne contrainte unique permanente a ete retiree : le meme sujet
peut donc produire une nouvelle alerte apres la fenetre, tandis qu'un meme
signal ne peut toujours posseder qu'une alerte.

## Digests

Chaque veille active avec digest possede un `next_digest_at` indexe. Il est
calcule a 08:00 (ou l'heure choisie) dans le fuseau de la veille puis stocke en
UTC. Le calcul par jour civil conserve l'heure locale pendant les changements
d'heure.

La fenetre est comprise entre deux echeances locales. Seuls les signaux avec
disposition `digest` sont selectionnes ; les alertes urgentes deja envoyees ne
sont donc jamais repetees. Le texte, l'ordre des identifiants de signaux et le
checksum SHA-256 rendent la synthese reproductible. Un digest vide n'est pas
envoye.

Les digests utilisent les memes canaux, etats par canal et reprises que les
alertes. Les preferences `notify_urgent`, `digest_enabled`, `digest_time` et
`timezone` sont appliquees avant toute planification.

## Exploitation locale

En developpement, le transport mail par defaut est nul : le rendu et la logique
de livraison s'executent sans contacter un serveur externe. En staging, SMTP
doit etre configure au portail C14. Aucune exception SMTP ni adresse de
destinataire n'est copiee dans l'etat Watch ; seul un code de classe non
sensible est conserve pour le diagnostic.
