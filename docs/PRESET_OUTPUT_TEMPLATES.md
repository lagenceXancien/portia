# PromptKit output templates

An output template is a DOCX, XLSX, HTML or PPTX file you design by hand, with
placeholders where the values go. Attach it to a PromptKit template, and any
document generated from that template can be exported into your layout.

- `Source` helps the AI generate the right content.
- `PromptKit template` defines the generation logic.
- `Output template` defines the final exported layout.

Output templates are attached to a PromptKit template and selected from Writer
at export time.

## What fills a placeholder

Three things, in this order:

1. **The fields filled in when the document was generated.** A PromptKit
   template's own fields, plus the system fields listed below.
2. **The AI.** Anything the layout asks for that step 1 did not cover is read
   out of the generated document itself. Nothing is asked of the model when
   the form already covers the template, so a covered export costs no extra
   credit, and a value you typed is never overwritten.
3. **Nothing.** A placeholder no one can fill comes out empty rather than
   printed as `${…}`.

The edit screen lists the fields each output template asks for and marks in red
those that nothing covers, so you see the gaps before exporting.

## The file is read when you upload it

An output template is opened at upload, not at export. A file that cannot be
read is refused there, while you can still replace it, and the message says
what is wrong: an old `.doc` to re-save, a password to remove, a PDF picked by
mistake, a spreadsheet wearing a `.docx` extension.

Keep it under 10 MB. A template is a layout, not a document, and it is filled
entirely in memory while the browser waits, so a larger file is refused.

## Simple values

```text
${client_name}
${invoice_number}
```

Spaces inside the accolades are tolerated. Names use letters, digits and
underscores.

### System fields, always available

```text
${document_title}
${document_content}
${document_html}
${generated_at}
${user_name}
${workspace_name}
```

`${document_content}` is the generated text as written. `${document_html}` is
the same text converted to HTML, with any markup the model produced stripped
out.

In a DOCX, `${document_html}` becomes real Word paragraphs — headings, bold,
lists — rather than the characters that spell them. Everything else is written
as text. If the markup cannot be turned into paragraphs without losing words,
it is written as text too: a document that reads poorly beats one that is
missing a paragraph.

## Repeated rows

Put the placeholders of one collection inside a single row:

```text
${line_items.description}
${line_items.quantity}
${line_items.unit_price}
```

- `DOCX`: one Word table row is cloned
- `XLSX`: one spreadsheet row is cloned, and its formulas follow the row —
  `=A1*B1` on the template row becomes `=A2*B2` on the next. Absolute
  references, written `$1`, stay pinned where you put them
- `HTML`: one `<tr>` is repeated, nested tables included
- `PPTX`: not supported

A row may only carry one collection. Two different collections on the same row
leave it untouched.

## Formatting a value

A placeholder can say how its value should read:

```text
${signed_at | date:long}          14 mars 2026
${signed_at | date:short}         14/03/2026
${signed_at | date:iso}           2026-03-14
${amount | currency:EUR}          1 250,50 €
${amount | number:2}              1 250,50
${rate | percent}                 20 %
${client_name | upper}            ACME
${client_name | lower}            acme
${client_name | title}            Acme
${notes | trim}                   surrounding spaces removed
${notes | default:Néant}          a fallback when the value is empty
```

Filters can be chained: `${client_name | trim | upper}`.

Dates are read and written in the language of the interface, so `14/03/2026`
is the fourteenth of March for a French reader.

**A filter never destroys a value it cannot handle.** `sur devis` passed
through `| currency` stays `sur devis`. You get an unformatted value, never a
missing one.

Filters work the same inside repeated rows:
`${line_items.unit_price | currency:EUR}`.

## Repeated and conditional sections

A section is a region of the document rendered a variable number of times.

```text
${each:line_items}   … ${/each:line_items}     once per row
${if:signed_at}      … ${/if:signed_at}        once when the field is filled
${unless:signed_at}  … ${/unless:signed_at}    once when it is empty
```

Use `each` to repeat something that is not a table row — a paragraph per
deliverable, a block per lot. Use `if` and `unless` to show or hide a clause.

Available in `DOCX` and `HTML` only. A `XLSX` or `PPTX` template containing a
section marker is refused at upload: a spreadsheet only knows rows, and
repeating a shape in a slide means rewriting its drawing. Those two formats
keep simple values, filters and repeated rows.

### Rules

- **One level.** A section inside another is refused at upload.
- **Close what you open.** `${each:name}` needs its `${/each:name}`.
- **In DOCX, each marker must sit alone in its own paragraph.** Put the
  opening marker on its own line, the closing one on its own line, and the
  repeated content between them.

## Format notes

### DOCX

- Build the template in Word and use `${client_name}` anywhere, including
  headers and footers
- If a placeholder never fills, retype it in one go: Word sometimes splits a
  word across internal fragments

### XLSX

- Put placeholders directly inside cells
- Formulas are supported on repeated rows and follow their row
- Merged cells and conditional formatting on a repeated row are not copied to
  the clones

### HTML

- Scalar placeholders anywhere, repeated placeholders inside one `<tr>`
- `${document_html}` is injected as HTML; everything else is escaped

### PPTX

- Simple placeholders and filters only
- A placeholder split across two text fragments by PowerPoint is repaired
  automatically

## Recommendations

- Start from a document you already designed by hand
- Keep placeholder names short and explicit: `client_name`, `contract_date`,
  `amount_due`
- Check the field list on the edit screen before your first export
- Keep one default output template per PromptKit template

## Known limits

- No images inserted into a template yet
- One level of sections
- No sections in XLSX and PPTX
- No PDF export
- Rendering happens during the request, so a large template makes the browser
  wait; that is why uploads are capped at 10 MB
- The rendered export is not archived: it is generated on each download
- No shared library of output templates: they are attached per PromptKit
  template
