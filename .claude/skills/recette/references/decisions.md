# Decisions for the product owner (05-decisions.md)

The owner knows the product and the business, not the code. In French, plain words, no file or function names in the explanation.

## Sections

1. **Décisions prises le JJ/MM** — a table `| PR | Décision | Ticket |` updated as soon as the owner answers.
2. **À toi de décider** — only product, money, data or legal choices. Grouped by theme (Argent, Ce que voit l'utilisateur, Données et stockage, Catalogue). For each:

   ```markdown
   #### <Titre> (PRx)

   **Ticket :** A1 ([#227](…)) — <endroit du ticket> : « <phrase exacte du ticket> »
   **Lié :** R-xx ([#n](…)) — <ce que cette issue garde>   (si une issue d'une autre vague prolonge le point)

   **En clair.** <Ce que voit l'utilisateur ou ce que ça coûte, avec un exemple chiffré.>
   **Pourquoi maintenant.** <Pourquoi trancher avant la fusion.>
   **Les options.** A. … B. … C. … (chacune avec sa conséquence)
   **Ma recommandation.** <Une option, et pourquoi.>
   ```

3. **Je m'en charge, sauf avis contraire** — table `| PR | Ticket | Sujet | Ce que je ferai |` for technical choices.
4. **Ce qui manque encore pour que chaque ticket soit fini** — what the ticket text asks and is not done, with its ticket reference.
5. **Sorti de la recette** — items no ticket sentence covers, each with the issue of the new wave it moved to.
6. **Code hors ticket dans les branches** — out-of-ticket code still in a branch, whether it can be removed, recommendation.

## Rules

- No decision without the exact ticket sentence it comes from. No sentence → it is out of the wave.
- Prices and provider facts quoted with URL and date; unconfirmed = « ≈ estimé ».
- Have a reviewer read the note as the owner would: any jargon, vague "it depends" or missing consequence is a defect.
