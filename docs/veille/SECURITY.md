# Securite du module de veille

## Autorisation et isolation

Une veille n'a aucune ACL propre. Chaque lecture ou mutation utilise
`WorkFolderAccessControl` sur son Work Folder avec la capacite equivalente
(`READ`, `EDIT` ou `TRASH`). L'identifiant du workspace reste present sur la
veille pour les index et les quotas, mais il ne remplace jamais le controle du
dossier. Les objets enfants remontent toujours a la veille avant autorisation.

Le constructeur du domaine refuse un dossier appartenant a un autre
workspace. Les routes doivent rechercher la ressource puis autoriser son
dossier ; elles ne doivent pas accepter un workspace fourni par le client
comme preuve d'appartenance.

## Sorties reseau et SSRF

Toute URL initiale et chaque redirection passent par `WatchUrlGuard`, qui
reutilise le garde de recherche web existant. La politique refuse :

- les protocoles autres que HTTP(S), les identifiants dans l'URL et les ports
  autres que 80/443 ;
- localhost, les suffixes internes, les IP privees, link-local, metadata,
  CGNAT, documentation, multicast, reservees et les contournements IPv6 ;
- un hostname dont une seule reponse DNS est interdite ;
- un changement de resolution entre validation et connexion ;
- plus de cinq redirections.

Le client borne la connexion a 5 secondes, l'operation a 30 secondes et la
reponse a 5 Mio. Seuls HTML, XHTML, JSON, texte, PDF, RSS et Atom sont admis.
Les fournisseurs C5 doivent appliquer ces constantes et ne jamais suivre une
redirection sans nouvelle validation.

## Secrets et journaux

Le module Watch ne persiste aucune cle fournisseur. Firecrawl, Serper, IA et
SMTP continuent d'utiliser les options centrales, chiffrees par
`OptionSecretCipher` avec XChaCha20-Poly1305 et une cle enveloppee par
workspace. Un champ de configuration Watch contenant une cle est interdit.

Les journaux d'audit ne contiennent que les identifiants, resultats, canaux et
codes d'erreur listes. `SensitiveValueRedactor` retire notamment les tokens,
cles, mots de passe, cookies, prompts, corps et contenus bruts. Les traces IA
recoivent uniquement hashes, scores, identifiants de preuve et statistiques.

## Verification

Les tests negatifs couvrent l'acces depuis un autre workspace, les adresses
privees et speciales, les redirections, le DNS rebinding, les ports, les types
de contenu, la taille et l'absence de secrets/contenus dans l'audit.
