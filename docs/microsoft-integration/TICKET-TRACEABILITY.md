# Traçabilité d’implémentation Microsoft

Mis à jour le 12 août 2026. Les statuts détaillés et les preuves sont dans `status/GATE-1.md` à `status/GATE-6.md`. La progression technique locale n’équivaut jamais à une autorisation de pilote ou de généralisation.

| Gate | Tickets terminés localement | Différés | HOLD externe | Décision |
|---|---|---|---|---|
| 1 | G1-A01:A10, B01:B02, B04:B06, C01:C10, D01:D07, E01:E08, F01:F08, G01:G05, H01:H03, H05, H08:H09 | — | B03, preuves tenant B04/B05, H04/H06/H07/H10, MySQL réel | HOLD externe / GO technique vers G2 |
| 2 | G2-A01:H08, hors preuves tenant | — | inscriptions/consentements/grants/rotation/retrait réels, MySQL réel | HOLD externe / GO technique vers G3 |
| 3 | G3-A01:I09, hors preuves tenant | — | navigation/ACL/grants/move-delete sur tenant réel, deux tenants, MySQL réel | HOLD externe / GO technique vers G4 |
| 4 | A01:A07, B01:B07, C01:C08, D01:D07, E01:E08, F01:F04, G01:G05, H01/H03, I01:I08/I10 | — | F05:F06, H02/H04, I09, scanner/tenant/MySQL réels | HOLD externe / GO technique vers G5 |
| 5 | A01:H11 sur invariants automatisables ; I08 ; mécanismes I06/I07 | — | I01:I05, I09:I13 et scénarios E2E Microsoft H03/H04/H07, MySQL réel | HOLD pilote |
| 6 | B01:B02/B04:B05/B07:B09, C02:C03, D03:D04/D07:D08, E01/E05:E06/E08:E09, F03/F05/F07:F08, G02:G03/G05:G06/G08, H02/H04 | C04/C06 SCIM ; G04 déploiement | A*, C01/C07, D01:D02/D05:D06, E02:E04/E07, F01:F02/F04/F06, G01/G07, H01/H03/H05:H06 | HOLD généralisation |

## Artefacts principaux

- Domaine/application/infrastructure : `src/Microsoft/`.
- Contrôleurs minces workspace-scoped : `src/Presentation/RequestHandlers/Api/Microsoft/`.
- Migrations jumelles : `Version44900` à `Version45300` sous `migrations/mysql/` et `migrations/sqlite/`.
- Tests : `tests/Unit/Microsoft/`.
- Manifests : `docs/microsoft-integration/entra/`.
- Runbooks, threat model, guide et templates : `docs/microsoft-integration/`.
- API : `docs/openapi.json`; UI : `resources/views/templates/app/workspace/microsoft.twig`.

## Prochaine action autorisable

Installer les migrations sur une base MySQL de validation, nommer les quatre responsables, faire approuver rétention/SLO, puis autoriser explicitement un tenant non-production afin d’exécuter `evidence/EXTERNAL-VALIDATION-MATRIX.md`. Aucun push, déploiement, consentement ni action tenant n’a été effectué.
