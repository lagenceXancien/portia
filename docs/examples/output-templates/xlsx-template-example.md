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

## Formulas on a repeated row

Formulas are cloned with their row and their relative references follow it:
`=B10*C10` on the template row becomes `=B11*C11` on the next. Absolute
references, written `$10`, stay pinned where you put them.

```text
E10 = ${line_items.quantity}
F10 = ${line_items.unit_price}
G10 = =E10*F10
```

## Good practice

- Use explicit business field names that stay stable over time.
- Merged cells and conditional formatting on a repeated row are not copied to
  the clones; keep the repeated row simple.
- Repeated and conditional sections (`${each:…}`, `${if:…}`) are not available
  in XLSX. A workbook containing one is refused at upload, with the reason.
