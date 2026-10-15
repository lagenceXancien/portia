# Corrections après règlement

L’administrateur plateforme utilise l’inspection Missions, puis « Correction après règlement ». Le coût saisi est le coût cumulé vérifié en **crédits Avatawork**, toutes tentatives et opérations comprises. Il ne s’agit pas d’un montant en euros ou dollars. La référence du justificatif est obligatoire ; ne pas y copier de contenu client.

L’API d’administration reçoit `POST /missions/operations`, avec une clé `Idempotency-Key`, `action: credit_correction`, `mission_id`, `corrected_provider_credits`, `evidence`, `previous_correction_id` et, en cas de restitution, `confirm_overcharge: true`. Le schéma `MissionCreditCorrection` figure dans `docs/admin-openapi.json`.

Le dernier examen doit correspondre à `previous_correction_id` ; un examen devenu obsolète est refusé. Les droits plateforme sont contrôlés avant le retour d’une commande déjà traitée. Le journal des réservations confirme les montants réglés avant restitution. La transaction utilise la révision de mission et le verrou d’espace existant ; aucune réservation expirée n’est réactivée par une correction.

- Coût corrigé supérieur au montant client net : différence absorbée, sans nouveau débit.
- Coût corrigé inférieur : accord explicite de surfacturation requis, restitution de la différence, limitée au débit restant après restitutions précédentes.
- Rejeu identique : même correction, aucune seconde restitution.
- Changement de contenu sous la même clé : refus.

Les crédits reviennent au solde additionnel d’espace existant pour rester utilisables après la fin de l’abonnement d’origine. Les règlements et consommations antérieurs ne sont pas réécrits. Le journal distinct conserve coût corrigé, restitution, cumul restitué, coût absorbé et justificatif. Les archives conservent les références comptables sans rétablir le propriétaire ni les contenus supprimés.

Preuves locales : `CreditCorrectionsTest` vérifie le journal, les rejeux et archives ; `scripts/qa-mission-credits.php`, appelé uniquement par le banc authentifié jetable, vérifie douze états persistés avec Billing et l’ORM réels. Les courses de règlement, de mandat, de portefeuille partagé et de restitution sont aussi exécutées sur MySQL. Les coûts de ces essais restent simulés.
