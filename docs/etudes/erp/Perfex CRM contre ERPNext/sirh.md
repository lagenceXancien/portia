# SIRH : Frappe HRMS (ERPNext) contre les modules RH de Perfex CRM (état au 19 octobre 2026)

Remarque de méthode : 15 appels de recherche environ. Les pages CodeCanyon et GitHub ont été lues directement. Les dates de version GitHub ne portent pas l'année ; on a supposé 2026 d'après le contexte de la page. Tout ce qui n'a pas été vu dans une source est classé dans « Gaps ».

## 1. Frappe HRMS : fonctions, versions 2025-2026, mobile, maturité

### Takeaway
Frappe HR est un SIRH open source (GPL-3.0) complet et activement maintenu : deux branches suivies (v15 et v16), des sorties chaque semaine en octobre 2026, plus de 13 modules allant de l'embauche à la paie, et une application mobile (PWA). C'est une base nettement plus large et plus profonde que celle de Perfex.

### Cited Findings
- Dépôt frappe/hrms : licence GPL-3.0, environ 8,9 k étoiles, « over 13 different modules ». Fonctions annoncées : cycle de vie du salarié (onboarding, promotions, mutations, entretien de sortie), congés et présence avec pointage géolocalisé et soldes de congés, notes de frais et avances avec approbation à plusieurs niveaux et intégration à la comptabilité ERPNext, performance (objectifs, KRA, auto-évaluation), paie et fiscalité (structures salariales, barèmes d'impôt) — [GitHub frappe/hrms](https://github.com/frappe/hrms)
- Application mobile Frappe HR : approuver les congés, pointer à l'arrivée et au départ, consulter son profil. Le dépôt porte l'étiquette « pwa » — [GitHub frappe/hrms](https://github.com/frappe/hrms)
- Le rythme de sortie est soutenu. v16.51.0 (15 oct.) : filtre type d'emploi dans les rapports de présence, prise en compte des demi-journées fériées dans la fiche de paie. v16.50.0 (7 oct.) : configuration guidée des espaces RH, acquisition de congés plafonnée à l'allocation annuelle. v16.49.0 (7 oct.) : remboursement des avances et solde de tout compte (Full and Final Statement). v16.20.0 (23 sept.) : compte de passif pour les cotisations patronales, avec écriture séparée — [GitHub releases](https://github.com/frappe/hrms/releases)
- La branche v15 est toujours maintenue : v15.64.5 (15 oct., marquée « Latest »). v15.64.3 affiche l'approbateur de congés dans la PWA et corrige le planning des équipes (Roster, Shift Schedule Assignment) — [GitHub releases](https://github.com/frappe/hrms/releases)
- Nouveautés v16 : heures supplémentaires calculées depuis les pointages, avec types d'heures sup. par équipe et bulletins d'heures sup. versés en paie ; rappels de salaire rétroactifs calculés automatiquement ; avances et notes de frais en plusieurs devises ; avantages flexibles avec registre des avantages ; ajustement des congés ; calendrier d'acquisition des congés ; affectation de plusieurs calendriers de jours fériés ; demi-journée de présence ; détail de l'impôt sur la fiche de paie — [frappe.io/hr/version-16](https://frappe.io/hr/version-16)
- Paie v16.x : type « cotisation patronale » et rapport du coût employeur total, ou CTC (v16.12) ; retenues régionales avant le net (v16.11) ; trois mises en page de bulletin et une section cotisations patronales (v16.18) ; statut « partiellement payé » pour les notes de frais (v16.19). Source secondaire, dont les notes de version sont en partie générées par IA — [newreleases.io v16.20.0](https://newreleases.io/project/github/frappe/hrms/release/v16.20.0) ; [v16.12.0](https://newreleases.io/project/github/frappe/hrms/release/v16.12.0) ; [v16.18.0](https://newreleases.io/project/github/frappe/hrms/release/v16.18.0)

### Inferences
- Maturité élevée : deux branches majeures maintenues en parallèle, des correctifs hebdomadaires, et un éditeur (Frappe Technologies) qui pousse lui-même le produit.
- Les grands domaines d'un SIRH sont couverts nativement, avec un vrai moteur de paie et une comptabilité intégrée : écritures de paie, cotisations patronales au passif, avances.
- Recrutement, formation, onboarding et offboarding font partie de Frappe HR (modules connus), mais leurs pages n'ont pas été relues ici. Voir Gaps.

### Gaps
- Date exacte de la v16.0.0 non trouvée : la page v16 n'en donne pas.
- Recrutement (offres, candidats, entretiens), formation et organigramme : non relus dans une source de 2026. Ce sont des modules historiques de Frappe HR, non revérifiés.
- Fonctions précises de la PWA (notes de frais, fiches de paie depuis le mobile ?) : non confirmées au-delà du README.

## 2. Paie localisée : France (DSN, bulletins conformes) et Afrique de l'Ouest OHADA (Côte d'Ivoire, Sénégal)

### Takeaway
Frappe HR fournit un moteur de paie générique et paramétrable (composants, formules, barèmes), mais pas de paie française ni ivoirienne ou sénégalaise toute faite. La seule localisation officielle vue est l'Inde, sortie en extension séparée en juillet 2026. Pour la France (DSN, bulletin clarifié), aucune application ni aucun partenaire n'a été trouvé : la paie française dans Frappe n'est pas réaliste en l'état. Pour l'Afrique francophone, il existe un partenaire (Logiciels & Services) et une application communautaire non publiée : c'est faisable par paramétrage et intégration, pas prêt à l'emploi.

### Cited Findings
- India Payroll, extension officielle annoncée le 9 juillet 2026 par l'équipe Frappe HR (correctif v16.0.1 le 13 juillet). Elle couvre la taxe professionnelle, le Labour Welfare Fund, l'EPF, l'ESI, le choix du régime fiscal, les déclarations des salariés et les registres. Le modèle est donc une extension par pays, hors du cœur — [Frappe Forum](https://discuss.frappe.io/t/introducing-india-payroll-for-frappe-hr/163503)
- Webinaire Frappe du 10 juin 2024, « ERPNext Payroll for Francophone countries in Africa », animé par Patrick Ntambwe (LS RDC) pour Logiciels & Services Solutions, partenaire Frappe enregistré. Pays visés : Bénin, Burkina Faso, Congo, Côte d'Ivoire, Gabon, Guinée, Mali, Niger, RDC, Sénégal, Togo. Aucune mention de CNPS, ITS, IPRES ni d'application nommée — [frappe.io events](https://frappe.io/events/erpnext-payroll-for-francophone-countries-in-africa)
- Forum : le 16 sept. 2023, un développeur (mangroliya) dit avoir une « custom app for Africa Payroll » qui fonctionne au Ghana, en RDC et au Sénégal. L'application n'a pas de nom, pas de lien ni de licence. Le 17 avril 2025, un intégrateur qui met en place la paie en Côte d'Ivoire la demande, sans réponse visible — [Frappe Forum](https://discuss.frappe.io/t/how-to-deal-with-tax-legislations-in-erp-next-payroll/110020)
- Plan comptable régional pour la Côte d'Ivoire dans ERPNext (comptabilité, pas paie). Liste partielle — [docs.frappe.io regional COA](https://docs.frappe.io/erpnext/regional/regional-chart-of-accounts.md)
- Recherches « Frappe HRMS France DSN », « Dokos paie DSN » et dépôts GitHub de localisation : aucun module de paie française pour Frappe ou ERPNext. Les résultats ne remontent que des forks génériques du dépôt hrms. À titre de comparaison, Odoo a un module tiers DSN (l10n_fr_dsn_payroll, v18/19) — [Odoo Apps](https://apps.odoo.com/apps/modules/19.0/l10n_fr_dsn_payroll)
- Rappel des exigences françaises. La DSN est mensuelle, au format NEODeS, déposée sur net-entreprises.fr, et produite par un logiciel de paie conforme listé sur dsn-info. Le bulletin doit porter le montant net social et le taux de prélèvement à la source. Les taux URSSAF et les minima de plus de 700 conventions collectives doivent être tenus à jour — [Mercans](https://mercans.com/glossary/france-dsn-declaration-sociale-nominative/) ; [net-entreprises guide TPE/PME](https://www.net-entreprises.fr/media/documentation/guide-de-demarrage-tpe-pme.pdf) ; [Workday Payroll France](https://doc.workday.com/admin-guide/en-us/workday-feature-descriptions/workday-payroll/future--payroll-for-france.html)

### Inferences
- France : Frappe peut servir de SIRH (dossiers, congés, temps, notes de frais, entretiens), mais la paie doit rester dans un logiciel français conforme DSN (Silae, Sage, PayFit…). On importerait les variables de paie depuis Frappe et, au retour, les écritures de paie. Développer un module DSN maison reviendrait à maintenir un logiciel de paie français : à exclure.
- Côte d'Ivoire et Sénégal : le moteur de formules de Frappe (composants, barèmes, cotisations patronales au passif depuis v16.20) permet de modéliser CNPS, ITS et IPRES/CSS par paramétrage. Il faut un intégrateur (Logiciels & Services ou un équivalent) et une recette sur des bulletins réels, plus les déclarations sociales à produire par rapports ou exports. C'est réaliste, mais c'est un projet, pas un produit.
- Comparaison Perfex : aucun module Perfex ne revendique non plus de localisation par pays (voir section 3). Sur ce point, les deux options sont au même niveau, avec un moteur plus robuste côté Frappe.

### Gaps
- Contenu réel du webinaire Logiciels & Services (bulletins, déclarations CNPS et IPRES) : pas d'enregistrement ni de documentation trouvés. Le niveau effectif de leur offre n'est pas vérifié.
- Aucune source sur une paie ivoirienne ou sénégalaise en production sur ERPNext, avec un client nommé.
- Pas de partenaire Frappe français trouvé qui fasse de la paie. Dokos, fork français d'ERPNext, n'a donné aucun résultat sur la paie ou la DSN : non vérifié.
- Réforme ITS 2024 en Côte d'Ivoire : aucune source sur sa prise en charge dans Frappe.

## 3. Modules RH de Perfex CRM : fonctions exactes, paie, localisation, mises à jour, avis

### Takeaway
Chez GreenTech_Solutions, le SIRH Perfex est un assemblage de quatre modules payants : HR Records, HR Payroll, Timesheets & Leave et Recruitment, à 89-99 $ chacun. Ils sont bien notés (4,8 à 4,95/5) et mis à jour en 2026. Themesic vend un module unique, moins cher (59 $), plus large depuis la v2.6 (performance, formation, enquêtes), mais moins bien noté (3,9/5). Aucun module ne revendique de localisation de paie par pays : la paie se réduit à un tableur de rubriques, avec barèmes d'impôt et d'assurance paramétrables.

### Cited Findings
- **HR Records (GreenTech_Solutions)** : 99 $ (licence étendue 1 485 $), 949 ventes, 4,95/5 sur 40 avis, mise à jour le 1er août 2026 (v1.1.3). Fonctions : tableau de bord des effectifs, fiches de poste, organigramme, onboarding et offboarding (licenciements), dossiers, formation, contrats, ayants droit, questions-réponses et règlement interne. Rapports sur les départs, les évolutions de salaire, l'ancienneté et les qualifications. Espace salarié avec contrats, formations, fiches de paie et actifs. v1.1.1 (16 janv. 2026) ajoute sécurité sociale, passeport, visa et contacts d'urgence — [CodeCanyon HR Records](https://codecanyon.net/item/hr-records-for-perfex-crm/31317939)
- **HR Payroll (GreenTech_Solutions)** : 99 $, 791 ventes, 4,80/5 sur 40 avis, v1.1.8 du 22 juillet 2026, créé il y a 5 ans (v1.0.0 en avril 2021). Fonctions : présence, commissions, retenues, primes sur KPI, assurances, impôt sur le revenu (taux et abattements paramétrables), modèles de fiche de paie et génération des fiches, colonnes de paie, taux de change, rapports (paie, synthèse des revenus, coût des assurances). Intégrations avec HR Records, Timesheets & Leave, Sales Commission, Accounting and Bookkeeping et Workflow Automation. v1.1.6 (16 janv. 2026) ajoute heures sup., 13e mois, paie par projet, correspondance comptable, et des PDF de paie générés par cron. Aucune localisation par pays annoncée — [CodeCanyon HR Payroll](https://codecanyon.net/item/hr-payroll-for-perfex-crm/31830634)
- **Timesheets & Leave Management (GreenTech_Solutions)** : 99 $, 1 213 ventes, 4,80/5 sur 56 avis, v1.2.4 du 1er août 2026. Pointage manuel, feuilles de temps par projet et tâche, géolocalisation, tournées, QR code et GPS depuis le mobile (HTTPS requis), API de pointage. Types de congés, calendrier des congés, circuit d'approbation, heures sup., équipes (dont 24 h), jours fériés, liste blanche d'IP, rapports — [CodeCanyon Timesheets & Leave](https://codecanyon.net/item/timesheets-and-leave-management-for-perfex-crm/28622550)
- **Recruitment Management (GreenTech_Solutions)** : 89 $, 701 ventes, 40 avis, mise à jour le 1er août 2026. Fiche produit non relue en détail — [CodeCanyon recherche « perfex hr »](https://codecanyon.net/search/perfex%20hr)
- **HRM & Workforce Automation (Themesic)** : 59 $ (licence étendue 749 $), 643 ventes, 3,90/5 sur 10 avis, mise à jour le 12 oct. 2026, créé il y a environ 6 ans. Dossiers étendus, ayants droit, actifs, contrats avec modèles, champs de fusion et signature électronique (v2.6.2), assurances, équipes, repos et feuilles de temps. Paie en tableur, fiches de paie PDF, export CSV, primes et retenues, 13e mois (v2.6.3). Modèles d'onboarding avec listes de contrôle, formation et parcours d'apprentissage, entretiens de performance avec OKR et KPI, organigramme, enquêtes d'engagement, entretiens individuels, bibliothèque de documents, helpdesk RH, générateur de rapports (v2.6.0). Absents de la page : recrutement, demande de congés avec circuit d'approbation, fonctions concrètes d'« automatisation ». Le changelog n'est pas daté — [CodeCanyon Themesic HRM](https://codecanyon.net/item/human-resources-management-hr-module-for-perfex-crm/26620578)
- Commentaires d'acheteurs (Themesic) : l'éditeur dit que le suivi du versement des salaires et les commissions sont seulement « à la feuille de route ». Les champs de profil ne peuvent pas être supprimés. Un acheteur signale un module qui se désactive tout seul, sans réponse vue. Extraits issus de résultats de recherche, non relus en entier — [CodeCanyon comments](https://codecanyon.net/comments/26620578) (adresse supposée, à vérifier)
- Autre option : AttendMaster (Hopperstack), « Attendance & Payroll Suite », 59 $, 7 ventes, mise à jour le 26 avril 2026. Diffusion confidentielle — [CodeCanyon AttendMaster](https://codecanyon.net/item/attendmaster-enterprise-attendance-payroll-suite-for-perfex-crm/63079516)

### Inferences
- Coût d'une pile GreenTech complète (Records, Payroll, Timesheets, Recruitment) : environ 386 $ en licences Regular, plus le renouvellement du support (35,25 $ par module et par an affichés). C'est un faible coût d'entrée, mais il y a quatre fournisseurs de mise à jour à suivre (même auteur) et un risque de régression à chaque montée de version de Perfex.
- La paie GreenTech et Themesic calcule des fiches à partir de rubriques et de barèmes paramétrables. Il n'y a ni DSN, ni déclaration CNPS ou IPRES, ni règles de cotisations par tranche et par plafond documentées. Pour la France comme pour l'Afrique de l'Ouest, c'est une aide au calcul, pas une paie conforme.
- Pas d'application mobile RH dédiée : il faut passer par l'interface web de Perfex en responsive. Le pointage mobile se fait par QR code et GPS (GreenTech).
- La maintenance est réelle en 2026 (mises à jour janv., mars, juil., août, oct.), mais elle dépend d'un vendeur CodeCanyon unique par module, et le code est fermé (licence Envato).

### Gaps
- Fiche produit Recruitment (GreenTech) non relue : contenu exact (offres, candidats, entretiens, intégration à HR Records) non vérifié.
- Versions de Perfex compatibles non précisées par les éditeurs (« latest version » seulement).
- Avis détaillés des acheteurs GreenTech non lus : on n'a que les notes moyennes.
- Dates du changelog Themesic absentes de la page.
- Note sur le nom « GreenTech » : le vendeur s'appelle « GreenTech_Solutions » sur CodeCanyon. Le module HR Payroll était listé à 65 $ dans d'anciens résultats de recherche ; il est à 99 $ sur la page actuelle.

## 4. Verdict par sous-domaine RH (long terme)

### Takeaway
Frappe HRMS l'emporte sur presque tous les sous-domaines : profondeur fonctionnelle, comptabilité intégrée, mobile PWA, open source et rythme de sortie. Perfex (pile GreenTech) n'est compétitif que sur le pointage terrain (GPS, QR, tournées) et par son coût d'entrée. Sur la paie conforme France ou OHADA, aucun des deux ne suffit seul.

### Cited Findings
Synthèse des sources des sections 1 à 3 :

| Sous-domaine | Frappe HRMS | Perfex (GreenTech / Themesic) | Avantage |
|---|---|---|---|
| Dossier salarié | Cycle de vie complet, promotions et mutations ([GitHub](https://github.com/frappe/hrms)) | HR Records : contrats, ayants droit, pièces d'identité ([CodeCanyon](https://codecanyon.net/item/hr-records-for-perfex-crm/31317939)) | Égal, léger avantage Frappe |
| Organigramme | Organigramme Frappe : non revérifié ici | Oui (GreenTech et Themesic) | Perfex vérifié, Frappe à confirmer |
| Recrutement | Module natif (non relu ici) | Module séparé à 89 $, Themesic sans recrutement | Frappe (à confirmer) |
| Onboarding / offboarding | Onboarding, exit interviews, Full & Final Statement ([releases](https://github.com/frappe/hrms/releases)) | Onboarding et offboarding (GreenTech), listes de contrôle (Themesic) | Frappe (solde de tout compte comptabilisé) |
| Présence / pointage | Pointage géolocalisé, statuts, demi-journées | GPS, QR, tournées, API, liste blanche d'IP ([CodeCanyon](https://codecanyon.net/item/timesheets-and-leave-management-for-perfex-crm/28622550)) | Égal ; Perfex fort sur le terrain |
| Équipes (shifts) | Types d'équipe, planning (Roster), heures sup. par équipe (v16) | Équipes, équipes de 24 h | Frappe |
| Congés | Politiques, acquisition planifiée, ajustements, plafonds (v16) ([frappe.io v16](https://frappe.io/hr/version-16)) | Types, calendrier, approbation | Frappe |
| Notes de frais | Plusieurs niveaux, multi-devises, comptabilisées | Pas de module RH dédié (non trouvé) | Frappe |
| Performance | Objectifs, KRA, auto-évaluation | Themesic : revues, OKR ; GreenTech : primes KPI | Frappe |
| Formation | Module natif (non relu ici) | GreenTech : dossiers de formation ; Themesic : parcours | Égal |
| Paie (moteur) | Structures, formules, barèmes, cotisations patronales au passif, rappels, avantages flexibles | Tableur de rubriques, barèmes d'impôt et d'assurance, 13e mois | Frappe nettement |
| Paie France (DSN) | Rien trouvé | Rien | Aucun : logiciel de paie français externe |
| Paie CI / Sénégal | Partenaire LS et application communautaire non publiée | Rien | Frappe (par intégration) |
| Self-service / mobile | Portail plus application PWA (congés, pointage, profil) | Espace salarié web, pointage mobile par QR | Frappe |
| Pérennité | GPL, éditeur, v15 et v16 maintenues, sorties hebdomadaires | Code fermé CodeCanyon, un vendeur par module, mises à jour 2026 | Frappe |

### Inferences
- Pour un SIRH complet et durable, Frappe HRMS est le meilleur choix, sous trois réserves : il faut adopter ERPNext ou au moins Frappe, avoir une compétence d'intégration, et sortir la paie française vers un logiciel conforme DSN.
- La pile Perfex convient à une PME qui veut des dossiers, du pointage et des congés à côté de son CRM, sans ambition de paie conforme.
- Dans les deux cas, la paie France doit rester chez un éditeur DSN. Pour la Côte d'Ivoire et le Sénégal, prévoir un projet d'intégration (Frappe plus partenaire) ou un logiciel de paie local.

### Gaps
- Aucun comparatif indépendant Frappe HR contre Perfex HR trouvé.
- Nombre d'installations ou de clients de Frappe HR non trouvé.
