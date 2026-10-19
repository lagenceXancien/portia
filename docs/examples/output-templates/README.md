# Output Template Examples

This folder contains small reference examples for PromptKit output templates.

## Files

- `invoice-template.html`: sample HTML export template with scalar placeholders and repeated invoice rows
- `docx-template-example.md`: placeholder conventions to reproduce in a Word template
- `xlsx-template-example.md`: placeholder conventions to reproduce in an Excel template
- `pptx-template-example.md`: placeholder conventions to reproduce in a PowerPoint template

## Placeholder reminders

### Simple values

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

```text
${line_items.description}
${line_items.quantity}
${line_items.unit_price}
${line_items.line_total}
```

Repeated rows are supported in:

- `DOCX` table rows
- `XLSX` spreadsheet rows, formulas included
- `HTML` table rows

`PPTX` is limited to simple placeholders and filters.

### Formatting

```text
${signed_at | date:long}
${amount | currency:EUR}
${client_name | upper}
${notes | default:Néant}
```

### Repeated and conditional sections

```text
${each:line_items} … ${/each:line_items}
${if:signed_at} … ${/if:signed_at}
${unless:signed_at} … ${/unless:signed_at}
```

`DOCX` and `HTML` only, one level deep. See
[PRESET_OUTPUT_TEMPLATES.md](../../PRESET_OUTPUT_TEMPLATES.md) for the rules.

## Practical usage

1. Create or edit a PromptKit template.
2. Add one or more output templates.
3. In Writer, generate the content as usual.
4. Use `Export with template`.
5. Pick the template you want, or let the default one apply.
