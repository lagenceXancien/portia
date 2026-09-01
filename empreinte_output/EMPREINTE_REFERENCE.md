# Empreinte de Référence — Avatawork v4.1.1
Générée le 2026-08-26 19:29:28 GMT

## Identification (note de cadrage 3.a–3.c)

| Élément | Valeur |
|---|---|
| Dépôt audité (3.a) | yvesZIO10/Avatawork |
| Branche auditée (3.b) | main |
| Commit de référence (3.c) | `3a25f206 (SHA court — à confirmer par le SHA complet 40 caractères)` |
| Mode de calcul | arborescence locale (ZIP GitHub, sans .git) |

## Empreintes des archives (note de cadrage 3.d)

| Archive | SHA-256 |
|---|---|
| avatawork_local_20260826_192928.tar.gz | `1550a93a14e83504904d53cf76ee8e84085accc442d1e4f4ef251bdf7277f344` |
| avatawork_local_20260826_192928.zip | `f3118311fa4b33428d14dd6a82586de938acd23df4518527585f5527d7e61b59` |

## Artefacts de build (note de cadrage 3.e)

| Artefact | Empreinte |
|---|---|
| Exécutable / image Docker / package de déploiement | **N/A** — aucun artefact compilé dans le périmètre (pas de Docker) |

## ⚖️ Contrôle de conformité avec le rapport v1.0 (§3.8.1)

| Périmètre | Hash recalculé | Hash rapport v1.0 | Verdict |
|---|---|---|---|
| Arborescence complète (variante A, méthode rapport) | `8c8472fd4c1f7dfb7a53d133ba128b5537fd6d620e00c6307ff3da339ad683cd` | `9f3b64c9966a3e872b88193f0052c10f10a96fc969f2bfc4db3cf8fcf44eed48` | ❌ DIFFÉRENT |
| Arborescence hors .env (variante B) | `1957212f468aae71f2bf5f6052561f6cf73cfe4d286da4e74cb6c920bfa7ed96` | `9f3b64c9966a3e872b88193f0052c10f10a96fc969f2bfc4db3cf8fcf44eed48` | ❌ DIFFÉRENT |
| Arborescence hors .env et uploads (variante C) | `e9fc7f5d6ec75871dcfc977b9931583225d5ca79d10cff2881a6d4722857c88c` | `9f3b64c9966a3e872b88193f0052c10f10a96fc969f2bfc4db3cf8fcf44eed48` | ❌ DIFFÉRENT |
| src/ (PHP uniquement) | `3aaa14be472fcc55edd75850c6dad70b18936e9aca302b471ec25fe5c8e5fa68` | `3aaa14be472fcc55edd75850c6dad70b18936e9aca302b471ec25fe5c8e5fa68` | ✅ IDENTIQUE |
| config/ | `395017535e3ab466890b278e124064dfb798f05031d9f5affde0aedf074d55eb` | `395017535e3ab466890b278e124064dfb798f05031d9f5affde0aedf074d55eb` | ✅ IDENTIQUE |
| migrations/ | `6e82f61462e8158aca239df1e8b82282911c3dbe8ee62499b3697355cfc09c3a` | `6e82f61462e8158aca239df1e8b82282911c3dbe8ee62499b3697355cfc09c3a` | ✅ IDENTIQUE |
| tests/ | `897f19c4afd409272cbdec729323838efb33ec86802209a7d161f9cfb3398a6b` | `897f19c4afd409272cbdec729323838efb33ec86802209a7d161f9cfb3398a6b` | ✅ IDENTIQUE |

## Hashes des fichiers clés

| Fichier | SHA-256 recalculé | Rapport v1.0 | Verdict |
|---|---|---|---|
| `composer.json` | `08a0f135dc3a43b4b08baa25e302f9c646fda38a8323c9f5c81166267ef4683e` | `08a0f135dc3a43b4b08baa25e302f9c646fda38a8323c9f5c81166267ef4683e` | ✅ IDENTIQUE |
| `composer.lock` | `56e08daebc5dce6091e1e613056fa9e179215faccb3e0b5cd5ebd4448defea7f` | `56e08daebc5dce6091e1e613056fa9e179215faccb3e0b5cd5ebd4448defea7f` | ✅ IDENTIQUE |
| `package.json` | `1d534fb1b7303644ba04111f0bad45da936a3ec27a3737ecc9a313686d9a1629` | `1d534fb1b7303644ba04111f0bad45da936a3ec27a3737ecc9a313686d9a1629` | ✅ IDENTIQUE |
| `package-lock.json` | `8892a2d1b185fb0ee28ec0b5b54bd57c9c0e97d5d12cdf795473ee81112ec1a2` | `8892a2d1b185fb0ee28ec0b5b54bd57c9c0e97d5d12cdf795473ee81112ec1a2` | ✅ IDENTIQUE |
| `VERSION` | `9737915fce5e934ea348658fccb82a4c532157d2161bb032a240c2837b8f66cb` | `9737915fce5e934ea348658fccb82a4c532157d2161bb032a240c2837b8f66cb` | ✅ IDENTIQUE |
| `README.md` | `c14d14e6f5dc28312224ad6226963e6a05aaecc300beec576caa7780beab304a` | `c14d14e6f5dc28312224ad6226963e6a05aaecc300beec576caa7780beab304a` | ✅ IDENTIQUE |
| `LICENSE` | `5702ed984c292602338476adf5f31d3738b630d8aeeb1e9931e32339aca4f3c1` | `5702ed984c292602338476adf5f31d3738b630d8aeeb1e9931e32339aca4f3c1` | ✅ IDENTIQUE |
| `CHANGELOG.md` | `a275bdef18ca743c1e187c92c3853ae8931300530efdf838325c3ed8c982a31d` | `a275bdef18ca743c1e187c92c3853ae8931300530efdf838325c3ed8c982a31d` | ✅ IDENTIQUE |
| `.env.example` | `72f3e5324ba99463e4faa847c9f017d824ebe3ae118a1bfd664816cc5a022c4e` | `72f3e5324ba99463e4faa847c9f017d824ebe3ae118a1bfd664816cc5a022c4e` | ✅ IDENTIQUE |
| `cron.php` | `fc77c3f63dfbe99837edcee01b85aa03d9d46b451a0f28d419be951bd52bff28` | `fc77c3f63dfbe99837edcee01b85aa03d9d46b451a0f28d419be951bd52bff28` | ✅ IDENTIQUE |

## Interprétation

- Si la **variante B** (hors .env) est IDENTIQUE : la version locale correspond à la version auditée (le rapport v1.0 excluait le .env de développement du périmètre de hash).
- Si **src/, config/, migrations/, tests/** sont IDENTIQUES mais l'arborescence globale DIFFÉRENTE : l'écart porte sur des fichiers hors code cœur (assets, docs, racine) — à lister.
- Si **src/ est DIFFÉRENT** : divergence substantielle confirmée entre la version remise/GitHub et la version auditée → constat à qualifier selon la grille §4 (modification non déclarée = Anomalie Majeure si non déclarée par écrit par le Vendeur).
