/**
 * Product search for lists already loaded in the browser (invoice lines, transfers, purchases, offline).
 * Same rules as backend/app/Support/ProductSearch.php: every typed word must match something about the
 * product, codes match with or without their spaces and dashes, and the best matches come first.
 */
const lower = (v) => String(v ?? '').toLowerCase()
export const compactCode = (v) => lower(v).replace(/[ \-./]/g, '')

const codesOf = (p) => [p.item_code, p.item_no, p.part_no].map(compactCode)

function textOf(p) {
  return [
    p.item_code, p.item_no, p.part_no, p.name, p.compatible_models, p.shelf_location,
    p.category?.name, p.brand?.name, p.vehicle_brand?.name, p.vehicle_model?.name,
    p.store?.name, p.store?.code, p.store?.location,
  ].map(lower).join('\n')
}

function rank(p, code, name) {
  if (code) {
    const codes = codesOf(p)
    if (codes.includes(code)) return 0
    if (codes.some((c) => c.startsWith(code))) return 1
    if (codes.some((c) => c.includes(code))) return 2
  }
  if (lower(p.name).startsWith(name)) return 3
  return lower(p.name).includes(name) ? 4 : 5
}

const byItemCode = (a, b) =>
  (a.item_code ? 0 : 1) - (b.item_code ? 0 : 1) ||
  String(a.item_code ?? '').localeCompare(String(b.item_code ?? ''), undefined, { numeric: true }) ||
  String(a.name).localeCompare(String(b.name))

export function searchProducts(products, query) {
  const name = lower(query).trim()
  if (!name) return products
  const words = name.split(/\s+/).map((word) => ({ word, code: compactCode(word) }))
  const code = compactCode(name)

  return products
    .filter((p) => {
      const text = textOf(p)
      const codes = codesOf(p)
      return words.every((w) => text.includes(w.word) || (w.code && codes.some((c) => c.includes(w.code))))
    })
    .map((product) => ({ product, rank: rank(product, code, name) }))
    .sort((a, b) => a.rank - b.rank || byItemCode(a.product, b.product))
    .map((r) => r.product)
}

/** Products whose code is exactly this: the Item Code wins, otherwise every Item No / Part No match. */
export function exactCodeMatches(products, value) {
  const code = compactCode(value)
  if (!code) return []
  const byCode = products.filter((p) => compactCode(p.item_code) === code)
  return byCode.length ? byCode : products.filter((p) => compactCode(p.item_no) === code || compactCode(p.part_no) === code)
}
