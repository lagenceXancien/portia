# Gate 4 — État d’implémentation

Décision : **HOLD pour gouvernance data et preuves Microsoft externes ; critères techniques locaux indépendants satisfaits pour poursuivre la Gate 5**.

## Tickets terminés localement

- G4-A01 à A07 : provenance workspace/tenant/site/drive/item/version, eTag/cTag/hash/MIME/taille/date, acteur/application/pipeline, états, versions et export vie privée.
- G4-B01 à B07 : import explicitement confirmé, ACL WorkFolder avant Graph, contexte delegated, source par IDs, eTag, idempotence et politique bornée.
- G4-C01 à C08 : téléchargement backend streaming en quarantaine, limite 25 MiB, allowlist Microsoft, magic bytes, hash pendant le flux, scan fail-closed, double contrôle eTag et cleanup.
- G4-D01 à D07 : machine d’état, reprise des jobs interrompus, artefacts déterministes, retry borné avec backoff/dead-letter, contexte rechargé, annulation lifecycle, statut borné, quotas et équité workspace/tenant.
- G4-E01 à E08 : stockage interne privé, FileUnit/WorkFolder, provenance par chunk, embeddings, compensation, ACL de restitution et contenu externe sans autorité.
- G4-F01 à F04 : fraîcheur manuelle, version explicite, source absente/inaccessible et révocation des bindings sans suppression SharePoint.
- G4-G01 à G05 : routes import/statut/annulation/provenance/fraîcheur, écran de navigation avec confirmation, ouverture SharePoint et capability `import` indépendante.
- G4-H01/H03 : audits pseudonymisés et formule de coût sans montant inventé.
- G4-I01 à I08/I10 : migrations jumelles et tests locaux des invariants de sécurité, idempotence, eTag, MIME, injection indirecte et redaction.

## Différés ou HOLD

- G4-F05/F06 et G4-I09 : politique de conservation/purge à approuver par Produit et DPO avant implémentation destructive.
- G4-H02/H04 : métriques, seuils d’alerte et test d’alerte dépendent des SLO et propriétaires opérationnels.
- Validation réelle scanner/Graph, retrait de grant, malware en environnement homologué et isolation sur deux tenants externes.
- Migration MySQL réelle faute de serveur MySQL local ; parité statique MySQL/SQLite et installation SQLite fraîche seulement.

## Preuves locales

- Suite Microsoft consolidée : 88 tests, 310 assertions, succès.
- SQLite fraîche jusqu’à `Version45300`, incluant `Version45200`, succès.
- PHPStan ciblé Microsoft/handlers : aucune erreur.
- OpenAPI synchronisé avec toutes les routes.

## Décision de sortie

**HOLD externe Gate 4, GO technique local borné vers Gate 5.** Aucun pilote n’est autorisé tant que la conservation, le scanner réel et les preuves tenant ne sont pas approuvés.
