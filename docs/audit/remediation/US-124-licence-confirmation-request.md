# US-124 — Demande de confirmation écrite du choix de licence

À l'attention du vendeur ou du responsable juridique. Préparé le
2026-09-30 par le développement.

Cette page est une demande, pas une confirmation. Elle n'a de valeur
qu'une fois complétée et signée par une personne habilitée.

## Ce qui est demandé

Confirmer par écrit les trois points suivants.

| Point | Énoncé à confirmer |
| --- | --- |
| 1 | Les paquets `nette/php-generator` v4.1.8, `nette/schema` v1.3.6 et `nette/utils` v4.1.5 sont utilisés par Avatawork sous la licence BSD-3-Clause, parmi les trois licences proposées par leur auteur |
| 2 | Les bibliothèques `phpoffice/phpword` 1.4.0 et `smalot/pdfparser` v2.12.0, sous LGPL, n'ont pas été modifiées par le vendeur et ne l'ont jamais été dans une version livrée |
| 3 | Aucun autre composant sous GPL, LGPL ou AGPL n'a été intégré au produit en dehors de ceux listés dans l'inventaire |

## Éléments fournis à l'appui

| Élément | Emplacement |
| --- | --- |
| Choix de licence et texte de la BSD-3-Clause | [OPEN_SOURCE.md](../../legal/OPEN_SOURCE.md), paragraphe 1 |
| Note de conformité LGPL | même document, paragraphe 2 |
| Comparaison de `vendor/` avec les archives officielles : aucune différence | [US-121-vendor-comparison-log.txt](US-121-vendor-comparison-log.txt) |
| Inventaire complet, 449 paquets | [OPEN_SOURCE_INVENTORY.md](../../legal/OPEN_SOURCE_INVENTORY.md) |

## Limites de ce que le développement a pu vérifier

| Limite | Conséquence |
| --- | --- |
| La comparaison porte sur le dépôt actuel | elle ne dit rien des versions livrées avant la reprise du code : le point 2 demande la parole du vendeur |
| L'historique git a été réécrit pendant la remédiation (US-002) | un éventuel ancien patch de bibliothèque ne serait plus visible dans l'historique |
| L'inventaire couvre les dépendances Composer et npm | les ressources non logicielles et le code éventuellement copié à la main ne sont pas couverts |

## Points à trancher par le juridique

| Question | Contexte |
| --- | --- |
| Les notices de licence des bibliothèques JavaScript doivent-elles accompagner les fichiers servis au navigateur ? | 6 des 65 fichiers construits en contiennent une |
| Une cession du logiciel à l'acquéreur constitue-t-elle une distribution au sens de la LGPL ? | si oui, les textes de licence doivent accompagner la livraison : ils sont dans l'image actuelle |

## Confirmation

| | Nom et qualité | Date | Signature |
| --- | --- | --- | --- |
| Point 1 confirmé : | | | |
| Point 2 confirmé : | | | |
| Point 3 confirmé : | | | |
