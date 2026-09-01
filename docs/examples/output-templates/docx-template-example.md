# DOCX Template Example

Build the document in Microsoft Word, then place placeholders directly in the text.

## Scalar placeholders

```text
Client: ${client_name}
Invoice number: ${invoice_number}
Generated at: ${generated_at}
Prepared by: ${user_name}
Workspace: ${workspace_name}
```

## Repeated rows

Create a normal Word table and place the placeholders on a single row:

```text
| ${line_items.description} | ${line_items.quantity} | ${line_items.unit_price} | ${line_items.line_total} |
```

At export time, that row will be cloned for each input line.

## Good practice

- Keep one placeholder token intact inside each cell.
- Avoid splitting a placeholder across multiple rich text fragments.
- Use `${document_content}` for plain generated text or `${document_title}` for the generated title.
