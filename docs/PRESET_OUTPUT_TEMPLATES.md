# Preset Output Templates

This feature lets a PromptKit template export its generated document into a reusable business template.

## What it is

- `Source` helps the AI generate the right content.
- `PromptKit template` defines the generation logic.
- `Output template` defines the final exported layout.

Output templates are attached to a PromptKit template and are selected later from Writer during export.

## Supported formats in V1

- `DOCX`
- `XLSX`
- `HTML`
- `PPTX`

## Placeholder syntax

### Simple values

Use scalar placeholders anywhere in the template:

```text
${client_name}
${invoice_number}
${document_title}
${document_content}
${document_html}
${generated_at}
${user_name}
${workspace_name}
```

### Repeated rows

Use repeated placeholders only inside a single table row:

```text
${line_items.description}
${line_items.quantity}
${line_items.unit_price}
${line_items.line_total}
```

Supported repeated-row rendering in V1:

- `DOCX`: one Word table row is cloned
- `XLSX`: one spreadsheet row is cloned
- `HTML`: one `<tr>` is repeated
- `PPTX`: not supported in V1

## PromptKit table fields

PromptKit templates can define table inputs with:

```text
{ line_items | type:table | label:Lignes | columns:description=Description;quantity=Quantite;unit_price=Prix unitaire;line_total=Total }
```

At execution time:

- Writer renders a row-based input UI
- Automations and workflow modals also expose the table rows
- When inserted into the prompt, the value is converted to Markdown table text

## System fields always available at export

- `${document_title}`
- `${document_content}`
- `${document_html}`
- `${generated_at}`
- `${user_name}`
- `${workspace_name}`

## Format-specific notes

### DOCX

- Build the template in Word
- Use placeholders like `${client_name}`
- Use repeated placeholders inside a Word table row only

### XLSX

- Put placeholders directly inside cells
- Repeated placeholders must live on one template row
- V1 is designed for value replacement, not complex formulas copied across dynamic sections

### HTML

- Use scalar placeholders anywhere
- Put repeated placeholders inside one `<tr>`
- `${document_html}` is injected as raw HTML

### PPTX

- V1 supports simple placeholders only
- Use placeholders in text runs that remain contiguous
- Do not split the same placeholder token across different styles or fragments

## Recommendations

- Start from a document already designed by hand
- Keep placeholder names short and explicit
- Prefer stable business fields such as `client_name`, `contract_date`, `amount_due`
- Use repeated rows only for lists or invoice lines
- Keep one default output template per PromptKit template

## Known V1 limits

- No PPTX repeated rows or repeated slides
- No archived rendered export in the database
- No global library of output templates yet: templates are attached per PromptKit template
