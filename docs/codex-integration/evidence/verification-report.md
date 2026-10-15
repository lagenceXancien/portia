# Rapport de préparation du dossier

Date : 2026-09-08. Base : `bb704ca20f91ca96edb3238c927806bf8943631a`.

## Vérifications effectuées

- Pages officielles ouvertes et passages matériels recoupés : registre E01–E11.
- Sources applicatives lues, chemins et observations consignés : registre L04–L14.
- CLI local : `codex-cli 0.153.4`, aide App Server marquée expérimentale.
- Script `verify-offline.ps1` exécuté avec succès : deux générations de schémas, synthèse de sept contrats, différences expérimentales et empreintes de douze sources locales.
- Les quatorze documents Markdown du dossier avant ajout de ce rapport ont été parcourus par un vérificateur de liens locaux : aucun lien cassé.
- Les deux fichiers JSON ont été parsés avec succès.
- État Git observé après création : uniquement le nouveau dossier `docs/codex-integration/` non suivi ; aucun fichier applicatif modifié. Les schémas temporaires restent dans `tmp/` et ne sont pas ajoutés au dépôt.

## Limites de preuve

Aucun appel de modèle, aucune authentification API testée, aucun OAuth tiers testé, aucune sandbox Linux testée, aucune mesure financière réelle, aucun test de crash/charge/production réalisé. Les tests futurs sont explicitement marqués à exécuter dans le plan de qualification. Les commandes de schémas ne valident ni accès commercial ni comportement opérationnel.

Le dossier est complet comme plan de développement. Il n'est pas un certificat de faisabilité production : la restriction de support, le bornage financier et les inconnues d'exploitation restent visibles. Aucun code n'a été commité, poussé ou déployé.
