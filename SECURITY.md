# Politique de sécurité Avatawork

## Versions suivies

La branche `main` et la dernière version `4.1.x` publiée reçoivent les
correctifs de sécurité. Les versions plus anciennes ne doivent pas être
considérées comme maintenues sans accord écrit spécifique.

## Signaler une vulnérabilité

Ne créez pas d'issue publique et ne joignez jamais de secret, donnée client ou
dump de production à un ticket.

Utilisez en priorité le formulaire privé
[GitHub Security Advisory](https://github.com/yvesZIO10/Avatawork/security/advisories/new).
Si ce canal est indisponible, écrivez à `support@avatawork.com` avec l'objet
`[SECURITY]`, sans inclure de secret exploitable dans le corps du message.

Le signalement utile contient : version ou SHA, surface concernée, impact,
préconditions et étapes minimales de reproduction avec données synthétiques.
L'équipe confirmera la réception et communiquera ensuite un rythme de suivi
adapté à la sévérité. Aucun SLA public n'est promis tant que D-09 n'a pas été
formellement approuvé.

## Coordination

Avatawork demande une divulgation coordonnée : laissez le temps de contenir,
corriger, tester et déployer avant toute publication. Les travaux de recherche
de bonne foi, limités aux comptes et données contrôlés par le chercheur, sont
bienvenus. Sont exclus : accès aux données d'autrui, déni de service,
ingénierie sociale, persistance et exfiltration de secrets.

Les preuves sensibles sont conservées hors Git dans le coffre documentaire de
l'audit. Le dépôt ne contient que des références expurgées.
