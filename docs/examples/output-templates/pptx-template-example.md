# PPTX Template Example

PowerPoint export is supported in V1 for simple placeholders only.

## Scalar placeholders

Insert placeholders in normal text boxes:

```text
${document_title}
${client_name}
${generated_at}
${workspace_name}
```

## V1 limits

- No repeated rows
- No repeated slides
- No table cloning

## Good practice

- Keep the whole placeholder token in one contiguous text run.
- Do not style half of a placeholder differently, or PowerPoint may split the XML token and make it impossible to replace safely.
- Prefer short placeholders in titles, subtitles, and bullet content.
