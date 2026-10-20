# ERPNext + Frappe CRM (+ Helpdesk) pour une agence : projets, clients et CRM, comparés à Perfex (état au 19/10/2026)

Note de méthode : sources consultées le 19/10/2026. Les pages GitHub des releases affichent jour + mois sans année ; l'année 2026 est déduite (frappe-ui 1.0, Vite 8, cohérence avec les annonces d'octobre 2026) et signalée comme telle. Les avis G2/Capterra sont de petits échantillons. Rien n'a été testé à l'écran.

## Q1. Module Projets d'ERPNext : projets, tâches, Gantt, feuilles de temps, facturation au temps passé, rentabilité, modèles, accès client, usage agence (forfaits mensuels, heures facturables)

### Takeaway
Le module Projets d'ERPNext couvre nativement tout le socle « agence » de Perfex : projets, tâches avec dépendances et Gantt, feuilles de temps à taux facturable / taux de revient, facture générée depuis la feuille de temps, marge brute par projet, modèles de projet, accès client au portail. Le forfait mensuel (retainer) passe par l'abonnement (Subscription), qui génère les factures récurrentes ; il n'existe pas d'objet « retainer » consommant des heures.

### Cited Findings
- Projets découpés en tâches, feuilles de temps rattachées aux projets, suivi des coûts (dépenses, matières), facturation « depuis les temps passés, les jalons ou un montant fixe », intégration Comptabilité/RH/Ventes/Achats/Stock — [Docs ERPNext, Projects](https://docs.frappe.io/erpnext/user/manual/en/projects)
- Fiche Projet : création « From Template » (modèle de projet) ; section coûts et facturation alimentée par les feuilles de temps, notes de frais, achats, matières consommées et le montant facturé via les factures de vente ; champ marge brute et « Gross % » — [Docs ERPNext, Project](https://docs.frappe.io/erpnext/user/manual/en/project)
- Avancement calculé selon 4 méthodes : manuel, achèvement des tâches, progression des tâches, poids des tâches ; lien vers la commande client (Sales Order) pour suivre l'exécution et récupérer le montant vendu — [Docs ERPNext, Project](https://docs.frappe.io/erpnext/user/manual/en/project)
- Accès client : section « Project Users and Access » où l'on ajoute des utilisateurs du site web (clients) pour suivre l'avancement, avec e-mail de bienvenue et contrôle de la visibilité des pièces jointes ; « Collect Progress » envoie des demandes de point d'avancement à fréquence fixe — [Docs ERPNext, Project](https://docs.frappe.io/erpnext/user/manual/en/project)
- Tâches : dépendances (une tâche ne peut être close avant celle dont elle dépend), affichées dans le Gantt ; tâches parentes / sous-tâches (« Is Group », « Parent Task ») ; temps prévu en heures ; dates réelles et montants de coût/facturation remontés depuis les feuilles de temps — [Docs ERPNext, Tasks](https://docs.frappe.io/erpnext/user/manual/en/tasks)
- Feuilles de temps : case « Bill » par ligne pour marquer l'heure facturable ; taux de facturation et taux de revient issus de l'« Activity Cost » de l'employé ou de l'« Activity Type », modifiables puis figés à la validation ; facture de vente créée depuis la feuille de temps, avec mise à jour des heures facturées et du « % Amount Billed » — [Docs ERPNext, Timesheets](https://docs.frappe.io/erpnext/user/manual/en/timesheets)
- Abonnements : plans (article, devise, base de prix, intervalle), factures générées en début de période, en fin ou N jours avant, soumission automatique ou en brouillon pour relecture ; la doc cite explicitement « retainers » parmi les usages — [Docs ERPNext, Subscription](https://docs.frappe.io/erpnext/user/manual/en/subscription)
- Page marketing Frappe « services » : suivi des heures facturables, facturation multi-projets, « retainer invoicing » (sans détail de mise en œuvre) — [frappe.io/erpnext/for-services](https://frappe.io/erpnext/for-services)
- Un intégrateur tiers (argumentaire commercial, non vérifié) affirme qu'ERPNext standard ne rapproche pas pointage/présence et feuilles de temps, et vend une extension ajoutant ce rapprochement et des taux facturable / non facturable par ligne — [ECOSIRE, ERPNext timesheet billing](https://ecosire.com/apps/erpnext/erpnext-timesheet-billing)
- L'annonce v16.50 (07/10/2026) indique que des améliorations des formulaires standard, Projets compris, arrivent dans les versions de novembre et décembre 2026 ; la refonte des fiches maîtres (Client, Fournisseur, Projet, Article) est annoncée « le mois prochain » par l'équipe Frappe — [Blog Frappe, v16.50](https://frappe.io/blog/product-updates/announcing-framework-erpnext-and-hrms-v1650) ; [Forum, fil navigation v16](https://discuss.frappe.io/t/overcomplicated-navigation-in-v16-and-a-user-experience-ux-disaster/165094)
- Kanban (Frappe Framework v16.50) : chargement plus rapide, cartes configurables, actions par clic droit, glisser-déposer groupé, couloirs (swim lanes) — utilisable sur Tâches comme sur toute liste — [Blog Frappe, v16.50](https://frappe.io/blog/product-updates/announcing-framework-erpnext-and-hrms-v1650)

### Inferences
- Pour une agence, ERPNext va plus loin que Perfex sur la rentabilité réelle (taux de revient par type d'activité, marge brute alimentée par achats et frais), puisque la comptabilité est intégrée ; Perfex, lui, facture le temps mais ne calcule pas de coût de revient comptable.
- Le forfait mensuel « X heures par mois, dépassement facturé » n'a pas d'objet natif : il faut combiner Subscription (forfait) et facturation des feuilles de temps (dépassement) à la main ou par script. Même limite chez Perfex (abonnements Stripe + facturation du temps séparés).
- Le portail client donne accès aux projets dont le client est utilisateur, mais l'expérience est l'ancien portail web Frappe, moins soigné que le portail Perfex (non vérifié à l'écran).

### Gaps
- Pas trouvé de doc décrivant l'écran du portail client « /projects » (ce que voit le client : tâches ? feuilles de temps ? fichiers ?).
- Pas confirmé l'existence et le contenu d'un rapport « Project Profitability » natif en v16 (cité dans des versions antérieures, non revérifié ici).
- Aucune doc sur l'affectation nominative de tâches dans la page Tasks (seulement « Department ») ; l'affectation passe probablement par le mécanisme « Assign To » générique de Frappe (non vérifié).

## Q2. Frappe CRM (application séparée) : leads, deals, pipeline kanban, e-mail / WhatsApp / téléphonie, maturité en 2026 ; face au module CRM d'ERPNext (en voie d'abandon ?)

### Takeaway
Frappe CRM est le CRM sur lequel Frappe investit : interface Vue moderne, leads → deals par étapes, kanban, chronologie unifiée, WhatsApp / Twilio / Exotel / Meta Lead Ads, formulaires web, automatisations ; rythme de publication soutenu (v1.81 → v1.88 entre mi-août et mi-octobre 2026, années déduites). Le module CRM interne d'ERPNext ne reçoit plus de nouvelles fonctions et la documentation annonce sa suppression en v17, mais l'équipe tient un discours plus nuancé et v17 est repoussée. Maturité : réelle pour un pipeline commercial, critiquée sur les droits, la personnalisation et la clarté des priorités.

### Cited Findings
- Fonctions annoncées : leads depuis formulaires web, WhatsApp, e-mails, Facebook Lead Ads, appels (Twilio, Exotel) ; règles d'affectation ; enrichissement automatique des leads ; conversion lead → deal avec contacts et organisations ; produits, devis, multi-devises, prévisions ; e-mails, journaux d'appels avec notes et enregistrements, WhatsApp sur chaque deal ; modèles d'e-mail ; tâches, règles d'automatisation, SLA de première réponse ; vues liste, kanban, groupées ; tableau de bord gagnés/perdus, prévisions, sources, raisons de perte ; champs et statuts personnalisables sans code ; API REST ; import CSV/Excel ; PWA + app mobile ; AGPL-3.0 — [frappe.io/crm](https://frappe.io/crm)
- Prix (Frappe Cloud) : à partir de 5 $/mois par site, utilisateurs illimités, sans coût par siège ; essai 14 jours ; auto-hébergement possible — [frappe.io/crm](https://frappe.io/crm)
- Chiffres déclarés par l'éditeur (non vérifiés) : plus de 1 000 équipes, 300 000 leads et 29 000 deals traités par l'équipe commerciale de Frappe en deux ans, 3,8 k étoiles GitHub, 80+ contributeurs — [frappe.io/crm](https://frappe.io/crm)
- Releases récentes (dates sans année sur GitHub, 2026 déduit) : v1.88.0 (15 oct.) enrichissement de données, nouvelle vue Notes, création de deal depuis un contact/une organisation, passage à frappe-ui 1.0.0-rc.2 ; v1.87.0 (9 oct.) motif de perte demandé au glisser-déposer kanban, statuts d'appels Exotel ; v1.86.0 (30 sept.) palette de commandes, onglet des devis ERPNext liés au deal, automatisations de workflow ; v1.85.1 (28 sept.) réponse depuis son propre compte e-mail, lecture des enregistrements d'appels ; v1.84.0 (15 sept.) chronologie mise à jour en direct avec accusés de lecture ; v1.82.0 (26 août) formulaires web (Forms) — [GitHub frappe/crm releases](https://github.com/frappe/crm/releases)
- La lettre Frappe de septembre 2026 évoque des relances de routine automatiques dans Frappe CRM (vu seulement dans un extrait de recherche, page non lue) — [Frappe Times, septembre 2026](https://frappe.io/times/september-2026)
- Comparatif officiel (18/06/2025) : ERPNext CRM = Lead → Opportunity → Quotation, interface de l'ERP ; Frappe CRM = leads et deals par étapes, interface Vue, chronologie unifiée, WhatsApp/Twilio/Exotel intégrés, PWA ; campagnes e-mail présentes dans ERPNext, Frappe CRM s'appuie sur la Newsletter du framework avec un module Campagnes « à venir » ; recommandation : nouveaux utilisateurs → Frappe CRM ; module ERPNext = correctifs seulement, plus de nouvelles fonctions ; migrateur en développement ; un deal gagné peut être poussé vers ERPNext pour générer un devis — [Blog Frappe, ERPNext CRM vs Frappe CRM](https://frappe.io/blog/product-updates/erpnext-vs-frappe-crm-whats-the-difference)
- La documentation (branche develop) du module CRM d'ERPNext le marque comme déprécié, à supprimer complètement en v17, et recommande Frappe CRM (vu via un résumé de recherche ; la page a renvoyé une erreur réseau à la lecture directe) — [docs.frappe.io/erpnext/crm](https://docs.frappe.io/erpnext/crm)
- Contradiction : sur le forum (24-25/05/2026), rmehta (fondateur de Frappe) dit ne pas prévoir de déprécier le module Support et évoque de brancher les nouvelles interfaces sur les doctypes existants, voire de fusionner le travail Helpdesk et CRM dans ERPNext ; michelle (Frappe) indique que Helpdesk et CRM sont amenés à la parité fonctionnelle avec les modules Support et CRM avant toute suppression ; un utilisateur juge le lien « Switch to Frappe CRM » de la barre latérale inquiétant et l'app CRM inadaptée à son flux Lead → Opportunity → Quotation → Sales Order — [Forum, Support module to be removed in v17?](https://discuss.frappe.io/t/support-module-to-be-removed-in-v17/162745)
- Pas de v17 à ce jour : Frappe a publié 16.50 à la place, pour éviter les ruptures de compatibilité ; d'autres « grosses » versions v16 sont prévues en novembre et décembre 2026 — [Blog Frappe, v16.50 (07/10/2026)](https://frappe.io/blog/product-updates/announcing-framework-erpnext-and-hrms-v1650)
- Critiques sur la maturité : fil de juin 2026 « Why does Frappe CRM feel underserved? » (18 réponses) — la réponse de Frappe dit que l'équipe a grandi et livre ; un intervenant pointe surtout des priorités produit peu claires — [Forum, fil underserved](https://discuss.frappe.io/t/why-does-frappe-crm-feel-underserved/162484)
- Demandes récurrentes sur le forum Frappe CRM : gestion des rôles et des droits (restreindre un commercial à ses leads), doctypes personnalisés dans l'interface, problèmes WhatsApp entrants, connexion e-mail, archivage de deals, séquences d'e-mails — [Forum, catégorie Frappe CRM](https://discuss.frappe.io/c/business-apps/frappe-crm/82) ; [Forum, page 2](https://discuss.frappe.io/c/business-apps/frappe-crm/82?page=2)

### Inferences
- Pour une agence qui part de zéro, la combinaison logique est Frappe CRM (prospection) + ERPNext (devis, commandes, projets, facturation), reliées par l'intégration « deal gagné → devis ERPNext ». Cela fait deux interfaces différentes (Vue moderne d'un côté, bureau Frappe de l'autre), là où Perfex n'en a qu'une.
- Le statut du module CRM d'ERPNext est flou : « supprimé en v17 » côté doc, « pas avant la parité » côté équipe, et v17 n'est pas daté. Risque réel de bâtir dessus en octobre 2026.
- Frappe CRM n'a ni propositions commerciales mises en page, ni signature en ligne, ni objectifs (goals) : ces besoins Perfex restent côté ERPNext (devis) ou à combler.

### Gaps
- Années des releases frappe/crm non affichées : 2026 déduit, pas confirmé.
- Pas trouvé de doc officielle sur la création de leads par import d'une boîte e-mail dans Frappe CRM au-delà de l'option « Create Lead from Incoming Emails » citée dans les notes de v1.87/v1.86.
- Pas vérifié l'état du migrateur ERPNext CRM → Frappe CRM annoncé en 2025.
- Pas de note G2/Capterra propre à Frappe CRM trouvée.

## Q3. Devis, commandes, contrats, abonnements, portail client, support (Frappe Helpdesk)

### Takeaway
ERPNext couvre devis, commandes, factures, contrats (avec modèles et conditions d'exécution) et abonnements ; le contrat est signé par simple case à cocher, sans signature client en ligne documentée (Perfex propose la signature électronique des devis/propositions/contrats). Frappe Helpdesk fournit tickets, portail client, base de connaissances, SLA, réponses enregistrées et synchro clients ERPNext, sans coût par agent ; le module Support historique d'ERPNext a un avenir incertain.

### Cited Findings
- Contrats : liés à un client, modèles de contrat avec variables Jinja, statuts Non signé / Actif / Inactif selon la période, table des engagements (Fulfilment Terms), liens vers devis, projets, commandes, factures ; « Signed » = case à cocher qui fait apparaître nom du signataire et date ; aucun circuit de signature côté portail client décrit — [Docs ERPNext, Contract](https://docs.frappe.io/erpnext/user/manual/en/contract)
- Abonnements avec factures récurrentes, plans, add-ons, taxes, remise, alignement sur le mois calendaire, arrêt en fin de période ; l'annulation ne touche pas les factures déjà émises — [Docs ERPNext, Subscription](https://docs.frappe.io/erpnext/user/manual/en/subscription)
- Facture proforma : annoncée « dans une future version v16 » par l'auteur de l'annonce 16.50 — [Blog Frappe, v16.50](https://frappe.io/blog/product-updates/announcing-framework-erpnext-and-hrms-v1650)
- Nouveau concepteur de modèles d'impression (canevas, glisser-déposer, aperçu en direct) en v16.50, utilisé pour les nouveaux modèles ERPNext — utile pour des devis aux couleurs de l'agence — [Blog Frappe, v16.50](https://frappe.io/blog/product-updates/announcing-framework-erpnext-and-hrms-v1650)
- Frappe Helpdesk : e-mail de support → tickets, fusion/scission, règles d'affectation (round robin), SLA de réponse et de résolution, @mentions, champs et vues personnalisés, réponses enregistrées, portail client pour créer et suivre ses tickets, base de connaissances publique, tableaux de bord, automatisations, notation de satisfaction, synchro clients ERPNext, téléphonie, PWA ; pas de coût par agent, hébergement dès 5 $/mois, AGPL-3.0 — [frappe.io/helpdesk](https://frappe.io/helpdesk)
- Releases Helpdesk récentes (années non affichées) : v1.31.0 (14 oct.), v1.30.2 (10 oct.), v1.30.0 (29 août : édition/affectation groupées, onglet d'analyse des tickets, tickets sans SLA), v1.29.0 (5 août : RTL, palette Cmd+K, nouveau panneau latéral du ticket) — [GitHub frappe/helpdesk releases](https://github.com/frappe/helpdesk/releases)
- Module Support d'ERPNext : bannière in-app « supprimé en v17 », mais Frappe dit ne pas le déprécier avant que Helpdesk atteigne la parité (Helpdesk n'a pas, par exemple, les réclamations de garantie) ; un utilisateur juge Helpdesk mal relié aux articles et clients ERPNext — [Forum, Support module to be removed in v17?](https://discuss.frappe.io/t/support-module-to-be-removed-in-v17/162745)

### Inferences
- Face à Perfex, l'écart côté vente concerne la « proposition commerciale » (document mis en page, ouvert et accepté/signé en ligne par le client) : ERPNext a des devis imprimables et un portail, mais pas de signature électronique native documentée ; prévoir une extension ou un outil tiers.
- Pour le support, Helpdesk est plus moderne que les tickets Perfex et inclut une base de connaissances ; c'est cependant une troisième application et une troisième interface.

### Gaps
- Pas vérifié si un client peut accepter un devis depuis le portail ERPNext v16 (portail « /quotations »).
- Pas trouvé d'équivalent natif aux « Goals » (objectifs commerciaux) de Perfex ; ERPNext a des objectifs de vente par commercial (Sales Person targets) dans les versions antérieures, non revérifié ici.

## Q4. Expérience utilisateur : bureau Frappe (Desk) contre nouvelles applis Frappe UI (Vue) ; plaintes sur la difficulté d'ERPNext pour des non-comptables

### Takeaway
Frappe a deux familles d'interfaces : le bureau générique (ERPNext, Projets, devis, compta) et les applis Vue « Frappe UI » (CRM, Helpdesk), plus modernes. La v16 a refondu la navigation du bureau ; elle a été critiquée (fil « UX disaster » d'octobre 2026) et la 16.50 (07/10/2026) a corrigé une partie. Les plaintes récurrentes : personnalisation qui demande un développeur, prise en main et assistance peu soignées, réglages dispersés. Les notes publiques restent correctes (Capterra 4,5/5).

### Cited Findings
- Le comparatif officiel oppose l'interface de type ERP du module CRM d'ERPNext à l'interface Vue de Frappe CRM — [Blog Frappe, ERPNext CRM vs Frappe CRM](https://frappe.io/blog/product-updates/erpnext-vs-frappe-crm-whats-the-difference)
- v16.50 (07/10/2026) : le bureau n'affiche plus que les icônes d'applications ; dans une appli, un « dock » à gauche avec une sélection de modules, chacun lié à une barre latérale de liens fréquents, personnalisable par site ou par utilisateur ; paramètres d'un DocType regroupés ; assistant d'import par étapes ; nouvel éditeur d'e-mails ; nouvelle bibliothèque de composants — [Blog Frappe, v16.50](https://frappe.io/blog/product-updates/announcing-framework-erpnext-and-hrms-v1650)
- Fil forum des 6-7/10/2026 « Overcomplicated Navigation in v16 and a User Experience (UX) disaster » : navigation difficile (dock qui change selon l'appli, multiples points d'entrée), plus d'une douzaine d'entrées « Settings », libellés incohérents, filtres enregistrés cachés, hiérarchie visuelle affaiblie, problèmes WCAG sur 70+ écrans ; réponse de Frappe : plusieurs bugs reconnus et corrections promises, plan UX évoqué (recrutement de designers, « Islands » en novembre, refonte des fiches Client/Fournisseur/Projet/Article) ; un membre de l'équipe reconnaît que l'ancrage par appli était un mauvais choix de la v16 — [Forum, fil navigation v16](https://discuss.frappe.io/t/overcomplicated-navigation-in-v16-and-a-user-experience-ux-disaster/165094)
- Autres fils v16 : navigation entre modules jugée déroutante en bêta ; personnalisation du bureau inopérante en v16.1 — [Forum, navigation bêta v16](https://discuss.frappe.io/t/erpnext-16-beta-version-navigation-between-modules-feels-confusing/156969) ; [Forum, Can't customize the Desk](https://discuss.frappe.io/t/cant-customize-the-desk-at-all-in-erpnext-16/160015)
- Personnaliser les formulaires demanderait des compétences Python, difficile pour des non-techniciens (avis d'utilisateur, ancien) — [Forum, User friendliness improvement](https://discuss.frappe.io/t/user-friendliness-improvement/82773)
- Interface et prise en main moins soignées que la concurrence, assistance surtout communautaire, adapté aux équipes à l'aise avec la configuration — [The CFO Club, avis ERPNext (FR)](https://thecfoclub.com/fr/tools/avis-erpnext/)
- Auto-hébergement exigeant de bonnes compétences Linux — [Capterra CH, avis ERPNext](https://www.capterra.ch/reviews/164441/erpnext)
- Notes : Capterra 4,5/5 sur 137 avis (facilité d'usage 4,5, service client 4,1, page mise à jour le 13/03/2026) ; G2 environ 4,2/5 sur 48 avis, facilité d'usage 8,2/10, qualité du support 6,6/10 (pages de comparaison, échantillons faibles, échelles mélangées) — [Capterra](https://capterra.com/p/164441/ERPNext/reviews/) ; [G2, ERPNext vs Business Central](https://www.g2.com/compare/erpnext-vs-microsoft-microsoft-dynamics-365-business-central)

### Inferences
- Pour une équipe créative non comptable, le CRM et le Helpdesk (Vue) seront bien acceptés ; les écrans Projets, devis et feuilles de temps restent dans le bureau générique, plus « logiciel de gestion » que Perfex, et en pleine refonte (fiches Projet annoncées pour nov.-déc. 2026).
- Adopter ERPNext en octobre 2026, c'est adopter une interface en mouvement : bénéfice probable à moyen terme, friction et changements d'écrans à court terme.

### Gaps
- Pas de retour d'usage systématique d'agences créatives sur ERPNext trouvé ; les critiques viennent surtout de forums et d'agrégateurs.
- Pas pu lire les avis Capterra/G2 en détail pour isoler les plaintes de non-comptables.

## Q5. Versions actuelles et dates de sortie

### Takeaway
ERPNext / Frappe Framework v16 stable sortie le 12/01/2026 (après une bêta du 15/11/2025 et un report du 06/12/2025) ; la v16.50 du 07/10/2026 est une grosse mise à jour d'ergonomie ; pas de v17. Frappe CRM en v1.88.0 (15 oct.), Frappe Helpdesk en v1.31.0 (14 oct.), années déduites.

### Cited Findings
- v16 : bêta le 15/11/2025, stable visée le 06/12/2025 puis reportée au 12/01/2026 (retours bêta, finitions UI, audit de sécurité) ; certaines sources tierces (Ksolves, Webkul) donnent encore décembre 2025 — [Forum, v16 Release Dates](https://discuss.frappe.io/t/erpnext-hrms-frappe-framework-v16-release-dates/156349) ; [Ksolves](https://www.ksolves.com/blog/erpnext/erpnext-v16-check-expected-features-date-release-note-and-more)
- Wikipédia indique une version stable v16.32.3 au 18/08/2026 — [Wikipedia, ERPNext](https://en.wikipedia.org/wiki/ERPNext)
- v16.50 de Framework, ERPNext et Frappe HR annoncée le 07/10/2026 ; pas de v17, pour éviter des ruptures ; nouvelles versions majeures v16 prévues en novembre et décembre 2026 — [Blog Frappe, v16.50](https://frappe.io/blog/product-updates/announcing-framework-erpnext-and-hrms-v1650)
- Frappe CRM v1.88.0 (15 oct.) — [GitHub frappe/crm releases](https://github.com/frappe/crm/releases) ; Frappe Helpdesk v1.31.0 (14 oct.) — [GitHub frappe/helpdesk releases](https://github.com/frappe/helpdesk/releases)

### Inferences
- La v17, qui doit supprimer les modules CRM et Support d'ERPNext selon les bannières, n'a pas de date ; une agence qui démarre a donc une fenêtre où les deux voies coexistent.

### Gaps
- Pas d'année affichée sur les releases GitHub (2026 déduit).
- Pas de date officielle de v17.
