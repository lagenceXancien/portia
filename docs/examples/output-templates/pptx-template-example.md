# PPTX Template Example

PowerPoint export supports simple placeholders and filters.

## Scalar placeholders

Insert placeholders in normal text boxes:

```text
${document_title}
${client_name}
${generated_at}
${workspace_name}
```

## Filters

```text
${generated_at | date:long}
${amount | currency:EUR}
${client_name | upper}
```

## Limits

- No repeated rows, no repeated slides, no table cloning
- No repeated or conditional sections: a deck containing an `${each:…}` or an
  `${if:…}` marker is refused at upload, with the reason

## Good practice

- A placeholder split across text runs by PowerPoint is repaired
  automatically, so styling half of it no longer prevents the replacement.
  Retyping the token in one go still gives the most predictable formatting,
  since the repair keeps the style of the run that opens it.
- Prefer short placeholders in titles, subtitles, and bullet content.
