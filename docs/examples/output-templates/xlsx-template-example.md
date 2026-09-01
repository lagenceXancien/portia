# XLSX Template Example

Build the workbook in Excel and place placeholders directly in the cells.

## Scalar placeholders

```text
A1 = ${document_title}
B2 = ${client_name}
B3 = ${invoice_number}
B4 = ${generated_at}
```

## Repeated rows

Reserve one template row for repeated line items:

```text
A10 = ${line_items.description}
B10 = ${line_items.quantity}
C10 = ${line_items.unit_price}
D10 = ${line_items.line_total}
```

At export time, that row is duplicated as many times as needed while preserving the row styling.

## Good practice

- Keep formulas outside the cloned template row in V1.
- Treat repeated rows as value rows, not as complex formula scaffolding.
- Use explicit business field names that stay stable over time.
