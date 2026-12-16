# US-033 — Décision : certificate pinning des appels sortants

Décision attendue de l'acquéreur avec le développement. Préparé le 2026-09-28.

## De quoi il s'agit

L'application appelle une vingtaine de fournisseurs externes en HTTPS
(IA, paiement, e-mail, recherche). Le *certificate pinning* consiste à
n'accepter, pour un fournisseur donné, qu'un certificat ou une clé publique
précis, au lieu de faire confiance aux autorités de certification du système.

## Analyse de risque

| | Option 1 : acceptation documentée (CA système) | Option 2 : pinning partiel |
| --- | --- | --- |
| Protection apportée | celle du TLS standard : autorités du système, révocation, HSTS des fournisseurs | protège contre une autorité compromise ou un certificat frauduleux |
| Risque d'exploitation | faible : l'image Docker embarque `ca-certificates` à jour, et le vérificateur `TrustedProxies` n'affecte pas les appels sortants | **élevé** : chaque rotation de certificat chez un fournisseur (Stripe, OpenAI, PayPal renouvellent sans préavis) provoque une panne totale de la fonctionnalité tant que l'épinglage n'est pas mis à jour |
| Coût | nul | mise en place, surveillance des expirations, procédure d'urgence, tests par fournisseur (taille L) |
| Pratique du marché | majoritaire pour les intégrations SaaS | réservée aux applications mobiles et aux liaisons entre systèmes maîtrisés |

## Recommandation

**Option 1**, conforme à la recommandation du plan de remédiation :

- tous les appels externes critiques en HTTPS, HTTP non chiffré interdit
  (déjà le cas : `WebResearchUrlGuard` et la politique d'URL du registre de
  modèles refusent les schémas non HTTPS en production) ;
- magasin d'autorités du système maintenu à jour par la reconstruction
  régulière de l'image (Dependabot `docker`, scan Trivy hebdomadaire,
  actif seulement quand le workflow est sur la branche par défaut (`main`), pour la version fusionnée après sa fusion dans `main` ; preuve d'une première exécution planifiée encore à joindre) ;
- surveillance des erreurs TLS dans les journaux applicatifs.

L'option 2 (US-034) ne se justifierait que pour un fournisseur à la fois
critique et stable, avec un mécanisme de repli sûr et une astreinte.

## Décision

- Option retenue : ☑ 1 ☐ 2 — acceptation documentée : autorités de certification du système et HTTPS strict, sans pinning.
- Nom et fonction : Yves SIENI, vendeur (Portia / Avatawork).
- Date : 10/11/2026.
- Contre-signature de L'AGENCE X (nom, fonction, date) :

### Ce qui rend l'option 1 vérifiable

- Aucun chemin du code ne coupe la vérification des certificats : le test
  `tests/Unit/Security/TlsVerificationContractTest.php` échoue si un fichier
  de `src/`, `bootstrap/`, `config/`, `helpers/`, `scripts/` ou
  `extra/extensions/` désactive la vérification (cURL `VERIFYPEER`/`VERIFYHOST`,
  option `verify` de Guzzle, `verify_peer` des flux PHP, certificats
  auto-signés acceptés). Au 10/11/2026, aucun fichier ne le fait.
- Le magasin d'autorités suit l'image : `ca-certificates` vient de l'image
  Debian, mise à jour à chaque construction, et l'image est scannée par Trivy
  en CI (C-058).
- Preuve de la première exécution planifiée du scan hebdomadaire : à joindre
  dès que les jobs GitHub Actions du dépôt peuvent de nouveau démarrer.
