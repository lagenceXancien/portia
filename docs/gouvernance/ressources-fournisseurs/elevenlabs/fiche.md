# ElevenLabs — voix de synthèse (lecture de texte) et isolation de voix dans le Studio son

Vérifié le 19/10/2026. Entité contractante : Eleven Labs Inc., 169 Madison Ave #2484, New York, NY 10016 (États-Unis), y compris pour les clients de l'UE (version « EU » des conditions, même société). Droit applicable / tribunal : droit de l'État de New York ; arbitrage obligatoire JAMS (sauf petits litiges et propriété intellectuelle), renonciation aux actions collectives, possibilité de refuser l'arbitrage dans les 30 jours ([conditions §12-13](https://elevenlabs.io/terms-of-use)).

## Ce que Portia lui envoie
Le texte à lire (lecture vocale), les fichiers audio des utilisateurs pour l'isolation de voix (donc des voix réelles, parfois de tiers), et la liste des voix du compte. Le code actuel de Portia n'appelle pas le clonage de voix ElevenLabs (seulement synthèse + isolation de voix, `src/Ai/Infrastructure/Services/ElevenLabs/`). La musique et les sons ElevenLabs ne sont pas appelés en direct (le code de composition musicale qui cite ElevenLabs passe par fal, voir le dossier `fal/`).

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | Conditions générales (MAJ 09/10/2026) : https://elevenlabs.io/terms-of-use — version UE : https://elevenlabs.io/terms-of-use-eu — conditions API (MAJ 09/10/2026) : https://elevenlabs.io/elevenapi-terms — conditions par service : https://elevenlabs.io/service-specific-terms | `docs/2026-10-19_conditions-service.html`, `_conditions-service-ue.html`, `_conditions-api.html`, `_conditions-par-service-index.html` |
| Conditions de revente (OEM) | https://elevenlabs.io/oem-terms (MAJ 28/02/2025) | `docs/2026-10-19_conditions-oem-revente.html` |
| Politique d'usage acceptable / interdits | Prohibited Use Policy (MAJ 09/10/2026) : https://elevenlabs.io/use-policy | `docs/2026-10-19_politique-usages-interdits.html` |
| Politique de confidentialité | https://elevenlabs.io/privacy-policy (comprend un « Voice Processing Notice ») | `docs/2026-10-19_politique-confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | https://elevenlabs.io/dpa (MAJ 08/04/2026, s'applique aux clients professionnels) | `docs/2026-10-19_dpa.html` |
| Liste des sous-traitants ultérieurs | https://compliance.elevenlabs.io/subprocessors (page rendue en JavaScript) | Lien seul |
| Trust center / page sécurité | https://compliance.elevenlabs.io (Vanta, contact security-assurance@elevenlabs.io) ; page sécurité IA : https://elevenlabs.io/safety | `docs/2026-10-19_page-securite-ia.html` (trust center : lien seul, page JavaScript) |
| Certifications et rapports | Trust center : SOC 2 Type 2 (+ HIPAA) 2026, SOC 3 2026, ISO 27001/27017/27018/27701/42001, certificats et rapports de pentest listés ; téléchargement depuis le trust center (certains documents réservés aux clients ou sur demande) | Lien seul |
| Conditions propres à l'IA / aux modèles, licences | Conditions musique : https://elevenlabs.io/music-terms ; Voice Library : https://elevenlabs.io/docs/help-center/product/voices/voice-library/what-is-the-voice-library ; fiches modèles (model cards) et « Training Data Transparency Disclosure » au trust center | `docs/2026-10-19_conditions-musique.html`, `_aide-voice-library.md`, `_aide-restrictions-clonage.md` |
| Engagement de service (SLA) / page de statut | Statut : https://status.elevenlabs.io — SLA public : Non trouvé (cherché : conditions, conditions API, trust center ; le SLA dépend du contrat Enterprise) | Lien seul |
| Contact DPO / sécurité / signalement d'abus | security-assurance@elevenlabs.io (trust center) ; adresse de contact vie privée dans la politique de confidentialité §12 ; appel des décisions de modération via la Prohibited Use Policy | — |

Autres pages utiles : Zero Retention Mode https://elevenlabs.io/docs/eleven-api/resources/zero-retention-mode (`docs/2026-10-19_zero-retention-mode.md`) ; détecteur de voix IA https://elevenlabs.io/ai-speech-classifier (`docs/2026-10-19_ai-speech-classifier.html`) ; politique Data Privacy Framework https://elevenlabs.io/eu-us-data-privacy-framework-policy (`docs/2026-10-19_politique-data-privacy-framework.html`).

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Oui par défaut. Les conditions donnent à ElevenLabs une licence perpétuelle, irrévocable et sous-licenciable sur les contenus (y compris la voix) pour fournir **et améliorer** les services et créer de nouveaux produits. On peut se retirer de l'entraînement dans le compte (menu « Data use ») ; le retrait ne vaut que pour l'avenir. | [Conditions §4(d), 4(i)](https://elevenlabs.io/terms-of-use) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Par défaut, conservation selon la politique de confidentialité ; données « de voix » (voix dérivées) au plus 3 ans après la dernière interaction. « Zero Retention Mode » : réservé à certains clients Enterprise, sur l'API seulement ; les entrées et sorties sont effacées à la fin de la requête ; ElevenLabs peut le refuser pour un usage à haut risque. | [Confidentialité §6](https://elevenlabs.io/privacy-policy#6-data-retention) ; [ZRM](https://elevenlabs.io/docs/eleven-api/resources/zero-retention-mode) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Hors Enterprise : États-Unis, UE ou Singapour (selon la latence), sur Google Cloud et AWS. Enterprise : choix d'un lieu d'hébergement (résidence UE) « à la discrétion » d'ElevenLabs ; même avec résidence choisie, le support et l'équipe de modération peuvent accéder aux données depuis l'extérieur. | [Trust center, sous-traitants](https://compliance.elevenlabs.io) ; [DPA §13](https://elevenlabs.io/dpa) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | Les deux : DPF (adhésion déclarée) et SCC UE 2021 (plus avenant UK et SCC Brésil). | [DPA §11](https://elevenlabs.io/dpa) ; [politique DPF](https://elevenlabs.io/eu-us-data-privacy-framework-policy) |
| Certifications (SOC 2 type II, ISO 27001/27017/27018/27701, ISO 42001, autres) | SOC 2 Type 2, ISO 27001:2022, 27017, 27018, 27701, ISO/IEC 42001:2023, PCI DSS 4.0.1 niveau 1, CSA STAR, HDS (France), Cyber Essentials Plus, et d'autres (liste du trust center au 19/10/2026). Le DPA prévoit la remise d'un rapport SOC 2 Type II sur demande, sous confidentialité. | [Trust center](https://compliance.elevenlabs.io) ; [DPA §10](https://elevenlabs.io/dpa) |
| Chiffrement en transit / au repos | Contrôle « Data encryption utilized » au trust center ; détails dans l'annexe II (mesures techniques) et le livre blanc sécurité téléchargeables au trust center. Détail exact (algorithmes) : Non trouvé en page publique. | [Trust center](https://compliance.elevenlabs.io) |
| Délai de notification d'une violation de données | « Sans retard injustifié » après confirmation de l'incident ; pas de délai chiffré dans le DPA public. | [DPA §8.1](https://elevenlabs.io/dpa) |
| À qui appartiennent les résultats générés ? | Au client (« you retain all rights » sur entrées et sorties), sous réserve de la licence large accordée à ElevenLabs. | [Conditions §4(c)](https://elevenlabs.io/terms-of-use) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Aucune indemnisation par ElevenLabs dans les conditions publiques ; c'est le client qui indemnise ElevenLabs (et, en revente, aussi pour les contenus de ses utilisateurs). | [Conditions §9](https://elevenlabs.io/terms-of-use) ; [OEM §7](https://elevenlabs.io/oem-terms) |
| Limitation de responsabilité | Le plus élevé de 100 USD ou des sommes payées sur les 12 derniers mois ; pas de dommages indirects. | [Conditions §11](https://elevenlabs.io/terms-of-use) |
| A-t-on le droit d'intégrer le service dans notre plateforme et de le revendre à nos clients ? Obligations de répercuter ses règles à nos utilisateurs ? | Oui, mais **seulement** sous les conditions OEM et avec un forfait Scale, Business ou Enterprise : la revente est interdite aux comptes Free, Starter, Creator et Pro. Interdits : revendre à un revendeur, vendre à une entité publique sans accord écrit. Chaque client final doit accepter un contrat (écrit ou case à cocher) au moins aussi restrictif que les conditions et la Prohibited Use Policy ; ElevenLabs peut auditer pendant 3 ans. La musique via API ne peut pas être revendue sauf « Authorized Reseller ». | [OEM §2-3, §7](https://elevenlabs.io/oem-terms) ; [conditions API, annexe 3](https://elevenlabs.io/elevenapi-terms) |
| Âge minimum, contenus interdits, usages à haut risque | 18 ans. Interdits notamment : cloner ou imiter la voix d'une personne vivante sans consentement explicite et éclairé, voix de mineurs, contenus sexuels impliquant des mineurs, ingérence électorale, imitation de candidats, profilage biométrique, conseils professionnels non supervisés. Obligation d'indiquer qu'on parle à une IA quand la loi l'exige. | [Prohibited Use Policy §1, §3, §4](https://elevenlabs.io/use-policy) |
| Marquage des contenus générés (filigrane, C2PA, métadonnées) | ElevenLabs applique la norme C2PA, publie un détecteur gratuit (AI Speech Classifier, limité à ses propres voix) et indique que tout audio peut être relié au compte qui l'a créé. Interdit de retirer filigranes ou métadonnées. | [Safety](https://elevenlabs.io/safety) ; [Use Policy](https://elevenlabs.io/use-policy) ; [classifier](https://elevenlabs.io/ai-speech-classifier) |
| AI Act : statut déclaré, signataire du Code de bonnes pratiques GPAI, documentation des modèles (model cards) | « EU AI Act » listé parmi les conformités du trust center ; fiches de modèles (Eleven v4, v3…) et déclaration de transparence des données d'entraînement (31/12/2025) publiées au trust center. Signataire du Code GPAI : Non trouvé (cherché : trust center, page safety, recherche web). | [Trust center](https://compliance.elevenlabs.io) |
| Spécifique (voix, visages, données biométriques, mineurs, données de santé…) | La vérification qu'une voix appartient à son propriétaire peut constituer une donnée biométrique ; « Voice Processing Notice » dans la politique de confidentialité. Pas de données de santé (HIPAA) sans accord spécifique. Clonage professionnel soumis à une vérification technique ; voix de célébrités bloquées. | [Confidentialité](https://elevenlabs.io/privacy-policy) ; [Conditions §4(h)](https://elevenlabs.io/terms-of-use) ; [Safety](https://elevenlabs.io/safety) |

## Points d'attention pour Portia
- **Revente** : Portia revend l'accès. C'est permis uniquement avec un forfait Scale, Business ou Enterprise et sous les conditions OEM. Vérifier le forfait du compte de L'Agence X ; sur un forfait Pro ou inférieur, la situation actuelle est contraire aux conditions.
- **Contrat avec nos clients** : nos conditions doivent reprendre au moins les interdits d'ElevenLabs (Prohibited Use Policy) et dire que nos clients ne sont pas des agents d'ElevenLabs. Pas de vente à une entité publique sans accord écrit d'ElevenLabs.
- **Entraînement** : désactiver « Data use » dans le compte ElevenLabs (opt-out). Sans cela, les textes et les voix envoyés par nos clients peuvent servir à entraîner les modèles, avec une licence perpétuelle.
- **Isolation de voix** : nos utilisateurs envoient des enregistrements de vraies personnes. Rappeler dans nos conditions qu'ils doivent avoir le droit de les utiliser.
- **Clients UE ou données sensibles** : la résidence UE et le Zero Retention Mode demandent un contrat Enterprise ; à négocier si un client l'exige.
- **Responsabilité** : plafond très bas (100 USD ou 12 mois de paiements) et aucune garantie droits d'auteur ; ne pas promettre plus à nos clients.

## Fichiers du dossier
- `docs/2026-10-19_conditions-service.html` — conditions générales (MAJ 09/10/2026).
- `docs/2026-10-19_conditions-service-ue.html` — version UE des conditions.
- `docs/2026-10-19_conditions-api.html` — conditions de l'API (ElevenAPI Terms, MAJ 09/10/2026).
- `docs/2026-10-19_conditions-oem-revente.html` — conditions de revente intégrée (OEM).
- `docs/2026-10-19_conditions-musique.html` — conditions du service musique.
- `docs/2026-10-19_conditions-par-service-index.html` — page d'index des conditions par service.
- `docs/2026-10-19_politique-usages-interdits.html` — Prohibited Use Policy.
- `docs/2026-10-19_politique-confidentialite.html` — politique de confidentialité.
- `docs/2026-10-19_dpa.html` — accord de traitement des données (MAJ 08/04/2026).
- `docs/2026-10-19_politique-data-privacy-framework.html` — adhésion au Data Privacy Framework.
- `docs/2026-10-19_page-securite-ia.html` — page « Safety » (C2PA, traçabilité, modération).
- `docs/2026-10-19_ai-speech-classifier.html` — détecteur d'audio généré par ElevenLabs.
- `docs/2026-10-19_zero-retention-mode.md` — documentation du Zero Retention Mode.
- `docs/2026-10-19_aide-restrictions-clonage.md` — aide : restrictions sur les voix clonées.
- `docs/2026-10-19_aide-voice-library.md` — aide : fonctionnement de la Voice Library.
