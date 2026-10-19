# Fournisseurs web de la veille

## Contrats

`WatchDiscoveryProviderInterface` retourne une liste normalisee d'URL,
titres, extraits et rangs. `WatchCollectionProviderInterface` retourne une
page, son type, ses metadonnees minimales et son contenu destine au stockage de
preuve. Les deux resultats portent une mesure commune : fournisseur,
operation, nombre de requetes, credits et duree.

Serper est prioritaire pour la decouverte thematique. Firecrawl est le repli de
decouverte et l'unique collecteur V1. `WatchProviderRegistry` refuse de
continuer si aucune capacite configuree n'est disponible.

## Resilience

- Limites par defaut : 100 recherches Serper/minute/tenant, 60 recherches et
  120 collectes Firecrawl/minute/tenant.
- Le limiteur persistant ne stocke qu'un HMAC du tenant.
- Trois erreurs consecutives ouvrent le circuit du fournisseur pendant 60 s.
- Les requetes authentifiees n'acceptent aucune redirection automatique et
  expirent apres 30 s.
- Les reponses sont bornees et les messages d'erreur ne recopient jamais le
  corps fournisseur.

Les limites deviennent configurables par plan au lot C12. Temporal gere les
retries durables ; le circuit breaker evite de multiplier les appels pendant
une panne generale.

## Tests et developpement

`FakeWatchProvider` remplace decouverte et collecte sans reseau, enregistre les
requetes et peut injecter une panne. `AllowAllProviderRateLimiter` neutralise
uniquement le quota dans les tests. Les contrats reels verifient endpoints,
authentification, normalisation, cout, panne, ouverture et reprise du circuit.
