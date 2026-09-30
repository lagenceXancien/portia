# US-130 à US-133 — Fournisseurs externes

Date : 2026-09-30. Documents :
[EXTERNAL-SUPPLIERS.md](../../developer/EXTERNAL-SUPPLIERS.md),
[SERVICE_CONTINUITY.md](../../infrastructure/SERVICE_CONTINUITY.md).

## État des stories

| Story | Sujet | État |
| --- | --- | --- |
| US-130 | Tableau des fournisseurs | fait ; **coûts et DPA vides**, ils ne sont pas dans le code |
| US-131 | Variables des fournisseurs | fait, avec un écart : les clés ne sont pas des variables d'environnement |
| US-132 | Plan de continuité | partie technique faite ; **délais et fournisseurs de secours à décider par l'acquéreur** |
| US-133 | Contrats, SLA, coûts, DPA | [demande prête](US-133-supplier-contracts-request.md) ; **aucun document remis par le vendeur** |

## US-130 — Tableau

Méthode : lecture de tout le code applicatif, des paquets internes et des
gabarits, à la recherche des hôtes appelés, des clés de configuration et
des bibliothèques de fournisseurs.

| Critère | Résultat |
| --- | --- |
| Les 19 fournisseurs de la fiche | tous présents dans le code |
| Autres fournisseurs trouvés | 21 |
| Liste vérifiée contre le code | test `ExternalSupplierInventoryTest`, 22 tests : tout hôte écrit dans le code doit figurer dans le document, et l'inverse |

Fournisseurs absents de la fiche :

| Famille | Fournisseurs |
| --- | --- |
| Modèles de langage | OpenRouter et serveurs compatibles OpenAI, Ollama |
| Musique | AI/ML API |
| Courriel | serveur SMTP au choix de l'exploitant |
| Identité | Google, LinkedIn, GitHub |
| Anti-robot | Google reCAPTCHA |
| Données annexes | freeipapi.com, currencyapi.com |
| Stockage | stockage objet S3, bucket de sauvegarde |
| Extensions | Packagist |
| Navigateur | Google Fonts, Gravatar, flagcdn, OpenStreetMap, unpkg, Google Tag Manager, Intercom, OneSignal |

Les douze champs de la fiche :

| Champ | État |
| --- | --- |
| Nom, usage, module, clés, criticité, repli, plan de remplacement, documentation, impact si indisponible | remplis depuis le code |
| Variables d'environnement | paragraphe 9 du document |
| Coût estimé ou réel | **vide** : à obtenir du vendeur, US-133 |
| DPA oui ou non | **vide** : à obtenir du vendeur, US-133 |

La criticité est une appréciation technique. Elle reste à valider par
l'acquéreur, qui connaît l'usage réel de chaque fonction.

## US-131 — Variables

La fiche demande « chaque variable fournisseur dans `.env.example` ». Le
code ne fonctionne pas ainsi.

| Constat | Preuve |
| --- | --- |
| Aucune clé de fournisseur n'est lue dans l'environnement | les clients lisent des options `option.*` injectées depuis la base |
| Les clés sont chiffrées en base | par le trousseau `BYOK_KEK_KEYRING` |
| Les variables d'environnement liées aux fournisseurs sont toutes dans `.env.example`, décrites, sans valeur | `EnvironmentVariableContractTest`, existant depuis US-052 |
| `.env.example` le dit en tête de fichier | « provider API keys are not environment variables » |

Le document liste donc, pour chaque fournisseur, la clé d'option à
renseigner dans l'administration, et à part les variables d'environnement
qui touchent aux fournisseurs. Aucune variable n'a été ajoutée à
`.env.example` : y inscrire des clés de fournisseurs aurait décrit un
mécanisme qui n'existe pas.

## US-132 — Continuité

| Critère | Emplacement dans SERVICE_CONTINUITY.md |
| --- | --- |
| Comportement dégradé par service | paragraphes 2 à 11 |
| Repli | idem, avec trois niveaux d'effort |
| Délai de remplacement | niveaux d'effort décrits ; **délais acceptables à fixer par l'acquéreur**, paragraphe 13 |

Le plan de reprise [DISASTER_RECOVERY.md](../../infrastructure/DISASTER_RECOVERY.md)
renvoie maintenant à ce document pour les pannes de fournisseur d'IA et de
paiement.

## Constats relevés, non corrigés

| Constat | Gravité |
| --- | --- |
| Un courriel qui échoue est seulement journalisé : ni message à l'utilisateur, ni relance. Sans transport SMTP configuré, les courriels sont abandonnés sans erreur | élevée : la réinitialisation de mot de passe en dépend |
| Aucun repli automatique entre fournisseurs | à connaître |
| Transcription, modération et embeddings n'existent que chez OpenAI | dépendance forte |
| Le captcha échoue fermé : une panne de Google bloque connexion et inscription | à connaître |
| L'adresse IP de chaque inscrit part chez freeipapi.com, sans réglage pour l'éviter | donnée personnelle transmise sans option |
| Polices Google et Gravatar chargés sur toutes les pages | adresse IP et empreinte de l'adresse électronique transmises |
| Délai d'attente de 600 secondes sur tous les appels sortants | un fournisseur muet bloque un processus dix minutes |
| Client Ollama : adresse du serveur probablement ignorée | à vérifier par un essai |
| Réglage AI/ML API absent des pages de l'administration | clé saisissable seulement par l'API générique |
| Politique de sécurité de contenu ouverte à toute source `https:` | ne limite aucun hôte tiers |

## Contrôles

| Contrôle | Résultat |
| --- | --- |
| `ExternalSupplierInventoryTest` | 22 tests réussis |
| Suite PHPUnit complète | 1 792 tests réussis |

Aucun fichier de `src/` n'est modifié.
