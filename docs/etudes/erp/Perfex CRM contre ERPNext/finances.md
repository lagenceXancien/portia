# Finances et comptabilité : ERPNext (Frappe) contre Perfex CRM + modules (état au 19 octobre 2026)

Recherche du 19/10/2026, 16 appels outils. Les sources sont en ligne ; ce qui n'a pas été vérifié est signalé « non vérifié ».

## 1. Profondeur et qualité de la comptabilité d'ERPNext (v15/v16)

### Takeaway
ERPNext est un vrai ERP comptable en partie double : grand livre, plan comptable par société, rapprochement, budgets, centres de coûts, immobilisations, stocks valorisés, achats. La v16 (stable depuis janvier 2026) renforce les états financiers paramétrables, le budget et la refonte du module Immobilisations.

### Cited Findings
- Le plan comptable est défini par société. ERPNext crée un plan par défaut que l'on peut adapter aux obligations légales — [docs.frappe.io, Chart of Accounts](https://docs.frappe.io/erpnext/chart-of-accounts.md)
- Nouveautés comptables de la v16 selon Frappe : modèles d'états financiers (bilan et compte de résultat paramétrables par formules), budget amélioré, refonte de la retenue à la source (TDS), refonte du module Immobilisations, coût des ventes et charges de service séparés, comptabilité de stock par article ou groupe d'articles — [frappe.io, version 16](https://frappe.io/erpnext/version-16) ; [Ksolves, ERPNext v16](https://www.ksolves.com/blog/erpnext/erpnext-v16-check-expected-features-date-release-note-and-more)
- Balance consolidée multi-filiales avec conversion de devises, comptabilisation des frais d'achat, écriture automatique de stock de clôture — [Ksolves](https://www.ksolves.com/blog/erpnext/erpnext-v16-check-expected-features-date-release-note-and-more) ; [aurigait](https://aurigait.com/?p=22205) (sources secondaires)
- Calendrier de la v16 : bêta le 15/11/2025, sortie annoncée au 06/12/2025 puis repoussée au 12/01/2026 — [discuss.frappe.io](https://discuss.frappe.io/t/erpnext-hrms-frappe-framework-v16-release-dates/156349). Webkul cite une stable v16.32.3 — [Webkul](https://webkul.com/blog/erpnext-v16-introduction/amp/) (numéro non vérifié sur GitHub)

### Inferences
- D'après la documentation ERPNext connue, le cœur comprend la facturation vente et achat, les paiements, les écritures, le rapprochement bancaire (outil de rapprochement et import de relevés), la TVA par modèles de taxes, le multi-devises avec réévaluation, les centres de coûts et dimensions comptables, les budgets, les immobilisations avec amortissements, l'inventaire permanent (FIFO, moyenne pondérée), le cycle d'achat complet (demande, devis fournisseur, commande, réception, facture) et les états bilan, compte de résultat, flux de trésorerie et balance. Cette liste n'a pas été revérifiée page par page pendant cette recherche ; à confirmer sur docs.frappe.io si elle doit être citée.

### Gaps
- Aucune note de version v16 de Frappe lue en entier : la liste des nouveautés vient d'une page Frappe résumée et de blogs d'intégrateurs.

## 2. Conformité France : Factur-X, réforme de la facturation électronique, FEC, plateforme agréée

### Takeaway
Le cœur d'ERPNext fournit les plans comptables français (PCG, y compris une version 2025). Le FEC passe par l'app communautaire `erpnext_france`. En revanche, je n'ai trouvé aucune app libre et publique qui émet du Factur-X et se branche sur une plateforme agréée. La seule offre trouvée est un développement sur commande (ECOSIRE). Dokos sait lire les factures UBL et CII entrantes et a une rubrique « Facturation électronique » dans sa documentation, mais je n'ai pas pu confirmer de branchement à une plateforme agréée.

### Cited Findings
**La réforme (sources officielles)**
- À partir du 1er septembre 2026, les entreprises assujetties doivent passer par une plateforme agréée (PA) pour émettre et recevoir les factures électroniques et transmettre les données de transaction et de paiement. Une « solution compatible » non immatriculée ne peut ni transmettre ni recevoir pour le compte de l'entreprise. La liste des plateformes immatriculées est publiée sur impots.gouv.fr. L'immatriculation, délivrée par la DGFiP, vaut trois ans — [impots.gouv.fr](https://www.impots.gouv.fr/facturation-electronique-et-plateformes-agreees)
- Calendrier : réception obligatoire pour toutes les entreprises au 01/09/2026. Émission au 01/09/2026 pour les grandes entreprises et les ETI, au 01/09/2027 pour les PME et micro-entreprises — [Keobiz](https://www.keobiz.fr/le-mag/pdp-facturation-electronique/) ; [Tiime](https://blog.tiime.fr/facture-x-factur-x-definition-et-obligations-2026) (sources secondaires, cohérentes entre elles)
- En juillet 2025, la DGFiP a renommé les « PDP » en « plateformes agréées », sans changer leurs missions. Un guide comptait 112 plateformes immatriculées en mai 2026 — [Keobiz](https://www.keobiz.fr/le-mag/pdp-facturation-electronique/) (chiffre non vérifié sur la liste officielle)
- Trois formats sont acceptés : Factur-X, UBL et CII (norme EN 16931). Factur-X 1.08 serait en vigueur depuis le 15/01/2026 — [Tiime](https://blog.tiime.fr/facture-x-factur-x-definition-et-obligations-2026) ; [Dougs](https://www.dougs.fr/blog/factur-x/) (version 1.08 non vérifiée à la source FNFE-MPE)

**ERPNext cœur**
- Le dépôt frappe/erpnext (`chart_of_accounts/verified`) contient `fr_plan_comptable_general(_avec_code).json`, `fr_plan2025_comptable_general_avec_code.json`, `fr_plan2025_comptable_general_ex_agricole.json` et `fr_plan_comptable_associatif_avec_code.json` — [GitHub frappe/erpnext](https://github.com/frappe/erpnext/tree/develop/erpnext/accounts/doctype/account/chart_of_accounts/verified)

**App `erpnext_france` (scopen-coop, GPL v3, branche par défaut version-15)**
- Fonctions : rapport FEC (avec gestion du « 0 » final des comptes), journal chaîné des ventes et paiements pour la conformité caisse (suppression interdite), vérification des numéros de TVA par VIES, factures d'acompte, exports de journaux vers CIEL et Sage, éco-taxe, recherche SIREN et INSEE (NAF/APE), factures non supprimables — [README GitHub](https://github.com/scopen-coop/erpnext_france/blob/version-15/README.md)
- Le README ne parle ni de Factur-X, ni de facturation électronique, ni de plateforme agréée, ni de la v16 — [README GitHub](https://github.com/scopen-coop/erpnext_france/blob/version-15/README.md)
- L'app est aussi listée sur la place de marché Frappe Cloud — [Frappe Cloud Marketplace](https://cloud.frappe.io/marketplace/apps/erpnext_france)

**App `france_einvoicing` (ECOSIRE, commerciale)**
- Développement sur commande, livré en général « une semaine ouvrée » après validation du périmètre. Prix indicatif à partir de 999 USD, avec licence à confirmer. Compatible v15 et v16. Fonctions : Factur-X EN 16931 (PDF/A-3 avec XML CII) à la validation de la facture, suivi de chaque transmission, connecteur PA interchangeable sans partenaire nommé, factures fournisseurs entrantes importées en brouillon, e-reporting, contrôle SIREN, SIRET et TVA, code source remis — [ECOSIRE](https://ecosire.com/apps/erpnext/erpnext-france-einvoicing-ppf)
- **Contradiction** : une version de la même page dans une autre langue indique « à partir de 299 USD » — [ECOSIRE (ja)](https://ecosire.com/ja/apps/erpnext/erpnext-france-einvoicing-ppf). Ce sont des déclarations commerciales, sans preuve d'installation en production.

**Dokos (fork d'ERPNext par Dokos SAS)**
- La documentation v5 (stable) annonce une « Comptabilité » (saisie et états financiers) et des « E-transactions » qui lisent les factures électroniques UBL et CII — [doc.dokos.io](https://doc.dokos.io/fr/)
- Le menu Comptabilité contient « Facturation électronique », « Gérer les factures fournisseurs e-invoice », « Import FEC », « Rapprochement bancaire » et « Immobilisations » — [doc.dokos.io, Comptabilité](https://doc.dokos.io/fr/v5/dokos/comptabilite)

### Inferences
- Pour être conforme en France au 01/09/2026 (réception), une entreprise sur ERPNext doit en pratique passer par une plateforme agréée. Soit elle utilise l'interface web ou l'API de la plateforme en dehors d'ERPNext, soit elle fait développer un connecteur (de type ECOSIRE ou maison). La conformité vient de la plateforme, pas de l'ERP.
- Parmi les options de la famille Frappe, Dokos semble la plus avancée sur la France : réception UBL et CII, import FEC, rubrique e-invoice. Mais la page qui décrit sa facturation électronique n'a pas pu être lue (erreur 404).

### Gaps
- La page Dokos sur la facturation électronique renvoie une erreur 404 : impossible de savoir si Dokos émet du Factur-X ou s'il est branché à une plateforme agréée nommée.
- Je n'ai pas vérifié si Dokos ou un intégrateur Frappe figure dans la liste officielle des plateformes immatriculées.
- Je n'ai pas vérifié si le rapport FEC d'`erpnext_france` est disponible pour la v16, ni s'il a été validé par un expert-comptable ou lors d'un contrôle fiscal.
- Aucune app communautaire libre de Factur-X pour ERPNext n'a été trouvée. La recherche n'a pas été exhaustive : les forums discuss.frappe.io n'ont pas été fouillés en détail.

## 3. OHADA / SYSCOHADA et franc CFA (XOF) dans ERPNext

### Takeaway
Le cœur d'ERPNext fournit un plan SYSCOHADA générique ainsi que des plans par pays (Côte d'Ivoire, Sénégal, Cameroun, Bénin, Burkina, Mali, Niger, Togo, Gabon, Congo, RDC, Tchad, Centrafrique, Guinée, Guinée-Bissau, Guinée équatoriale, Comores). Un utilisateur a signalé en 2022 que ce modèle suit l'ancien SYSCOHADA et non le SYSCOHADA révisé de 2017. Je n'ai trouvé aucun partenaire Frappe officiel en Côte d'Ivoire.

### Cited Findings
- Fichiers présents dans le cœur : `syscohada_plan_comptable(_avec_code).json`, `syscohada_chart_of_accounts.py`, `ci_`, `sn_`, `cm_`, `bj_`, `bf_`, `ml_`, `ne_`, `tg_`, `ga_`, `cg_`, `cd_`, `td_`, `cf_`, `gn_`, `gw_`, `gq_` et `km_plan_comptable(_avec_code).json` — [GitHub frappe/erpnext](https://github.com/frappe/erpnext/tree/develop/erpnext/accounts/doctype/account/chart_of_accounts/verified)
- La documentation régionale d'ERPNext présente le SYSCOHADA comme le référentiel obligatoire des 17 États membres de l'OHADA — [docs.frappe.io, Regional Chart of Accounts](https://docs.frappe.io/erpnext/regional-chart-of-accounts.md) (repris d'un résumé de recherche ; l'URL `/regional/` renvoie une erreur 404)
- Un utilisateur au Sénégal a signalé que le modèle SYSCOHADA est l'ancienne version, qu'il ne pouvait pas choisir les autres modèles sur ERPNext hébergé, et a demandé comment charger le plan révisé. Aucune réponse visible — [discuss.frappe.io, 2022](https://discuss.frappe.io/t/how-to-select-chart-of-account-template-for-new-company-syscohada-revised/88029)
- Les comptes de classe 4 peuvent être à l'actif ou au passif selon leur solde, alors qu'ERPNext fixe le type racine une fois pour toutes. Un autre utilisateur dit pourtant se servir du plan OHADA sans difficulté — [discuss.frappe.io, comptabilité française](https://discuss.frappe.io/t/erpnext-and-french-accounting-comptabilite-francaise-avec-erpnext-comment/105896)
- Le SYSCOHADA révisé a été adopté en janvier 2017 — [ohada.com](https://ohada.com/actualite/3459/formacao-especial-sobre-o-syscohada-revisto.html?langue=en)
- Seul intégrateur ERPNext ivoirien repéré : Amoaman & Associés, qui annonce une offre et un webinaire sur LinkedIn. Rien n'indique qu'il soit partenaire officiel Frappe — [LinkedIn](https://ci.linkedin.com/in/harietteghontay) (non vérifié)
- À titre de comparaison, Odoo dispose d'un module commercial « SYSCOHADA révisé » avec ses états financiers — [apps.odoo.com](https://apps.odoo.com/apps/modules/19.0/l10n_syscohada_accounting)

### Inferences
- XOF : ERPNext gère toute devise ISO comme devise de société, et le XOF n'a pas de centimes. Cela vient de ma connaissance du produit, non sourcée ici.
- Les états financiers au format SYSCOHADA (bilan, compte de résultat, TAFIRE / tableau des flux) ne sont pas fournis tels quels. Les modèles d'états financiers paramétrables de la v16 permettent de les construire, mais il faut le faire soi-même.
- Si le plan du cœur est bien l'ancienne version, prévoir de charger le plan révisé 2017 par import.

### Gaps
- Je n'ai pas ouvert le contenu des JSON pour trancher entre plan de 1997 et plan révisé de 2017 (le signalement date de 2022 ; les fichiers ont pu changer depuis).
- Aucune app communautaire SYSCOHADA (états OHADA, DSF / liasse) pour ERPNext n'a été trouvée.
- Le répertoire des partenaires frappe.io n'a pas été filtré sur l'Afrique de l'Ouest.

## 4. Perfex CRM : module Accounting and Bookkeeping de GreenTech, facturation électronique en 3.4.0, Factur-X, OHADA

### Takeaway
Le module de GreenTech est plus sérieux que ne le laissent penser les commentaires : partie double automatique, journal, plan comptable arborescent, bilan, compte de résultat, balance, grand livre, flux de trésorerie, rapprochement bancaire, budgets, multi-devises. Il ne gère ni les immobilisations, ni la clôture d'exercice, ni la TVA française. Perfex 3.4.0 n'ajoute qu'un export JSON/XML générique. Je n'ai trouvé aucun module Factur-X, plateforme agréée, FEC ou OHADA pour Perfex.

### Cited Findings
**Module GreenTech « Accounting and Bookkeeping » (CodeCanyon n° 31540126)**
- Prix : 109 USD en licence normale, 1 635 USD en licence étendue (obligatoire si les utilisateurs finaux paient). Environ 1 700 ventes. Dernière mise à jour le 22/07/2026 (v1.4.5) — [CodeCanyon](https://codecanyon.net/item/accounting-and-bookkeeping-for-perfex-crm/31540126) ; [recherche CodeCanyon](https://codecanyon.net/search/perfex%20accounting)
- Fonctions annoncées :
  - partie double automatique, y compris avoirs et remises (v1.1.2) ;
  - écritures manuelles et récurrentes (v1.3.2) ;
  - plan comptable arborescent avec import ;
  - bilan et compte de résultat (comparatif, détaillé, mensuel), balance, grand livre, journal, flux de trésorerie, variation des capitaux propres ;
  - rapprochement bancaire et ses rapports ;
  - budgets, budget contre réalisé et budgets par projet (v1.4.5) ;
  - multi-devises (v1.0.1) avec taux de change (v1.3.1) ;
  - rapports de taxe sur les ventes (« sales tax » : détail, passif, synthèse).

  — [CodeCanyon](https://codecanyon.net/item/accounting-and-bookkeeping-for-perfex-crm/31540126)
- Pas d'immobilisations intégrées : il faut un module séparé « Fixed Equipment Management ». La page ne parle pas de clôture d'exercice — [CodeCanyon](https://codecanyon.net/item/accounting-and-bookkeeping-for-perfex-crm/31540126)
- Le journal des versions montre un trou entre juin 2022 et mai 2024, puis plusieurs versions toutes datées du 22/05/2024 — [CodeCanyon](https://codecanyon.net/item/accounting-and-bookkeeping-for-perfex-crm/31540126)
- Remontée des transactions bancaires par Plaid (payant, critiqué par des acheteurs). Une fonction d'import CSV/XLS de relevés aurait disparu lors d'une mise à jour. Des acheteurs demandent des rapports multi-agences, un champ de numéro de compte dans le plan comptable et la clôture d'exercice — [commentaires CodeCanyon](https://codecanyon.net/comments/31659468) ; [commentaires](https://codecanyon.net/comments/31097326)
- Le vendeur ne répond pas sur les comptes bancaires multi-devises, les produits sans facture ou le résultat par projet. Il promet des chaînes de taux de change et une intégration de l'API Mono « plus tard » — [commentaires CodeCanyon](https://codecanyon.net/comments/31097326)
- Une licence normale vaut pour un seul locataire (tenant) — [commentaires CodeCanyon](https://codecanyon.net/comments/31478913)
- Module complémentaire d'un autre éditeur pour les relevés : « Offline Banking for Perfex CRM » (import de relevés, rapprochement automatique) — [CodeCanyon](https://codecanyon.net/item/offline-banking-for-perfex-crm/61447954)

**Perfex 3.4.0 (08/09/2025)**
- Ajoute des générateurs de modèles « compatibles facture électronique » en JSON/XML, l'export groupé des factures et avoirs en JSON ou XML, et l'affichage ou le téléchargement à l'unité. Aucune mention de UBL, Factur-X ou PEPPOL. La 3.4.1 est une version de sécurité et de maintenance — [help.perfexcrm.com, 3.4.0](https://help.perfexcrm.com/version-3-4-0/)
- Module tiers « XML Toolkit with E-Invoice export » : annonce EN 16931 et PEPPOL BIS 3.0, avec des réglages préparés pour plusieurs pays de l'UE (déclarations du vendeur) — [CodeCanyon](https://codecanyon.net/item/xml-toolkit-with-einvoice-export-for-perfex-crm/49053979)

**Autres connecteurs comptables pour Perfex** : QuickBooks (themesic, 59 USD, mise à jour 10/09/2026), Sage (GreenTech, 79 USD, mise à jour 28/07/2026), Xero, LexOffice, FreeAgent — [recherche CodeCanyon](https://codecanyon.net/search/perfex%20accounting)

### Inferences
- Le module GreenTech copie l'ergonomie de QuickBooks (rapports « percent of income », « transaction detail », Plaid). Il convient à une petite structure anglo-saxonne en comptabilité de gestion, pas à une comptabilité légale française (pas de FEC, pas de PCG livré, pas d'inaltérabilité) ni OHADA (pas d'états SYSCOHADA).
- Un export XML générique ne rend pas Perfex conforme : il faut un Factur-X / UBL EN 16931 valide transmis par une plateforme agréée.
- Contrairement à ERPNext, la chaîne Perfex n'a pas de valorisation de stock intégrée au grand livre (non vérifié, voir les manques).

### Gaps
- Les modules Inventory et Purchase de GreenTech pour Perfex n'ont pas été examinés (prix, comptabilisation automatique du stock, méthodes de valorisation FIFO ou coût moyen). C'est à faire.
- Je n'ai pas vérifié si le module GreenTech empêche de modifier ou supprimer une écriture validée (exigence d'inaltérabilité en France).
- Aucun module Factur-X, plateforme agréée ou FEC pour Perfex n'a été trouvé. Seule la page 1 sur 2 des résultats CodeCanyon a été lue.
- Aucun module OHADA / SYSCOHADA pour Perfex n'a été trouvé.

## 5. Verdict par sous-domaine

### Takeaway
ERPNext l'emporte nettement sur la profondeur comptable et sur l'usage légal (partie double native, stocks, achats, immobilisations, plans français et OHADA livrés, FEC par une app). Perfex + GreenTech couvre une comptabilité de gestion correcte, mais aucune des deux solutions n'est conforme à la réforme française sans plateforme agréée ni connecteur supplémentaire.

### Cited Findings
| Sous-domaine | ERPNext (+ apps) | Perfex + GreenTech | Avantage |
|---|---|---|---|
| Facturation | Cœur | Cœur Perfex | égalité |
| Paiements | Cœur | Cœur Perfex + liaison comptable | ERPNext |
| Grand livre en partie double | Natif | Module, partie double automatique ([CodeCanyon](https://codecanyon.net/item/accounting-and-bookkeeping-for-perfex-crm/31540126)) | ERPNext |
| Plan comptable | PCG, PCG 2025, SYSCOHADA et 17 pays OHADA livrés ([GitHub](https://github.com/frappe/erpnext/tree/develop/erpnext/accounts/doctype/account/chart_of_accounts/verified)) | Arborescence à importer | ERPNext |
| Rapprochement bancaire | Cœur ; Dokos aussi ([doc.dokos.io](https://doc.dokos.io/fr/v5/dokos/comptabilite)) | Oui, banque via Plaid | ERPNext |
| TVA | Modèles de taxes ; VIES par `erpnext_france` ([README](https://github.com/scopen-coop/erpnext_france/blob/version-15/README.md)) | Rapports de « sales tax » seulement | ERPNext |
| Multi-devises | Natif | Oui (v1.0.1 / 1.3.1) | ERPNext (réévaluation, non vérifié ici) |
| Budgets | Oui, amélioré en v16 ([frappe.io](https://frappe.io/erpnext/version-16)) | Oui, y compris par projet | égalité |
| Centres de coûts | Natif (non vérifié ici) | Non annoncé | ERPNext |
| Immobilisations | Module, refondu en v16 | Module séparé | ERPNext |
| États financiers | Paramétrables en v16 | Bilan, résultat, balance, flux | ERPNext |
| Valorisation des stocks | Natif, stock lié au grand livre | Non vérifié | ERPNext (probable) |
| Achats | Cycle complet natif | Module Purchase séparé (non vérifié) | ERPNext (probable) |
| FEC | App `erpnext_france` ; import FEC dans Dokos | Absent | ERPNext |
| Factur-X / plateforme agréée | App sur commande ECOSIRE ; Dokos lit UBL et CII | Export JSON/XML générique (3.4.0) | ERPNext (faible), personne n'est prêt d'emblée |
| OHADA / XOF | Plans livrés, version révisée 2017 incertaine | Rien | ERPNext |

### Inferences
- Pour un usage légal en France ou en zone OHADA, seul ERPNext (ou Dokos) est défendable comme logiciel comptable principal. Perfex + GreenTech doit plutôt alimenter un logiciel comptable externe (connecteurs Sage, QuickBooks, Xero).
- La conformité à la réception au 01/09/2026 se règle dans tous les cas en choisissant une plateforme agréée immatriculée. Choisir l'ERP ne suffit pas.

### Gaps
- Je n'ai pas eu accès à une démonstration pratique des deux produits. Les cases « non vérifié » ci-dessus restent à confirmer.
