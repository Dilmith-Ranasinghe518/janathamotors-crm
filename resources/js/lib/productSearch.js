/**
 * Smart product search for lists already loaded in the browser (invoice lines, transfers, purchases,
 * offline). Same rules and scores as app/Support/ProductSearch.php: every typed word must match
 * something about the product; codes match with or without their spaces and dashes; spelling
 * mistakes, plurals and trade names are forgiven ("brak pads", "head lamp" = "headlight"); words
 * that match no product at all are ignored; and the best matches come first.
 */
const lower = (v) => String(v ?? '').toLowerCase()
export const compactCode = (v) => lower(v).trim().replace(/[ \-./]/g, '')

const WEIGHTS = {
  codes: 1.0, name: 1.0, brand: 0.9, vehicle_brand: 0.9, vehicle_model: 0.9,
  compatible: 0.85, category: 0.75, shelf: 0.5, store: 0.45,
}
const FIELDS = Object.keys(WEIGHTS)
const STOPWORDS = new Set(['a', 'an', 'and', 'for', 'of', 'the', 'to', 'with'])

const PHRASES = {
  'head light': 'headlight', 'head lamp': 'headlight',
  'tail light': 'taillight', 'tail lamp': 'taillight', 'back light': 'taillight', 'rear light': 'taillight', 'rear lamp': 'taillight',
  'fog light': 'foglamp', 'fog lamp': 'foglamp',
  'turn signal': 'indicator', 'signal light': 'indicator', 'signal lamp': 'indicator', 'side light': 'indicator',
  'shock absorber': 'shockabsorber', 'air cleaner': 'airfilter', 'air filter': 'airfilter',
  'air con': 'aircon', 'air conditioner': 'aircon', 'a c': 'aircon',
  'spark plug': 'sparkplug', 'fan belt': 'fanbelt', 'v belt': 'fanbelt',
  'clutch plate': 'clutchplate', 'clutch disc': 'clutchplate',
  'brake pad': 'brakepad', 'disc pad': 'brakepad', 'brake shoe': 'brakeshoe',
  'tie rod end': 'tierod', 'tie rod': 'tierod', 'cv joint': 'cvjoint',
  'engine mount': 'enginemount', 'engine mounting': 'enginemount',
  'number plate': 'numberplate', 'license plate': 'numberplate', 'licence plate': 'numberplate',
  'wind screen': 'windscreen', 'wagon r': 'wagonr',
  'three wheeler': 'threewheeler', 'three wheel': 'threewheeler', 'tuk tuk': 'threewheeler',
  'l h': 'lh', 'r h': 'rh',
}

const WORDS = {
  headlamp: 'headlight', taillamp: 'taillight', foglight: 'foglamp',
  blinker: 'indicator', shocker: 'shockabsorber', tire: 'tyre', grill: 'grille',
  hood: 'bonnet', muffler: 'silencer', windshield: 'windscreen', mudguard: 'fender',
  buffer: 'bumper', bushing: 'bush', packing: 'gasket', assy: 'assembly',
  left: 'lh', right: 'rh', frt: 'front', tuktuk: 'threewheeler', maruti: 'suzuki',
  break: 'brake', lite: 'light',
  // Vehicles sold under two names
  viva: 'elite',
}

const hasDigit = (s) => /\d/.test(s)
const chars = (s) => Array.from(s)
const len = (s) => chars(s).length

export function singular(t) {
  if (len(t) <= 3 || hasDigit(t)) return t
  if (t.endsWith('ies') && len(t) > 4) return t.slice(0, -3) + 'y'
  for (const end of ['sses', 'shes', 'ches', 'xes']) if (t.endsWith(end)) return t.slice(0, -2)
  if (t.endsWith('s') && !t.endsWith('ss') && !t.endsWith('us') && !t.endsWith('is')) return t.slice(0, -1)
  return t
}

/** Lower case, punctuation to spaces, plurals to singular, then trade names to one word. */
export function normalise(text, { forQuery = false, expand = true } = {}) {
  const tokens = lower(text)
    .replace(/[^\p{L}\p{N}]+/gu, ' ')
    .trim()
    .split(/\s+/u)
    .filter(Boolean)
    .map(singular)
  if (!expand) return tokens

  const out = []
  for (let i = 0; i < tokens.length; i++) {
    let matched = null
    for (const size of [3, 2]) {
      if (i + size <= tokens.length) {
        const phrase = tokens.slice(i, i + size).join(' ')
        if (PHRASES[phrase]) {
          matched = [size, PHRASES[phrase]]
          break
        }
      }
    }
    if (matched) {
      if (!forQuery) out.push(...tokens.slice(i, i + matched[0]))
      out.push(matched[1])
      i += matched[0] - 1
      continue
    }
    const token = tokens[i]
    if (WORDS[token]) {
      if (!forQuery && WORDS[token] !== token) out.push(token)
      out.push(WORDS[token])
    } else {
      out.push(token)
    }
  }
  return out
}

const unique = (a) => [...new Set(a)]

function parseQuery(search) {
  const words = normalise(search, { forQuery: true })
  const filtered = words.filter((w) => !STOPWORDS.has(w))
  return {
    words: unique(filtered.length ? filtered : words),
    phrase: normalise(search, { expand: false }).join(' '),
    code: compactCode(search),
  }
}

/* ---------- per-product index (cached per product object) ---------- */

const cache = new WeakMap()

function entryOf(p) {
  let e = cache.get(p)
  if (e) return e
  const tok = (v) => unique(normalise(v))
  const str = (v) => (v == null ? '' : String(v))
  e = {
    id: p.id,
    name: str(p.name),
    item_code: str(p.item_code),
    name_norm: normalise(p.name, { expand: false }).join(' '),
    codes_compact: [compactCode(p.item_code), compactCode(p.item_no), compactCode(p.part_no)],
    tokens: {
      codes: tok(`${str(p.item_code)} ${str(p.item_no)} ${str(p.part_no)}`),
      name: tok(p.name),
      brand: tok(p.brand?.name),
      vehicle_brand: tok(p.vehicle_brand?.name),
      vehicle_model: tok(p.vehicle_model?.name),
      compatible: tok(p.compatible_models),
      category: tok(p.category?.name),
      shelf: tok(p.shelf_location),
      store: tok([p.store?.name, p.store?.code, p.store?.location].map(str).join(' ').trim()),
    },
  }
  cache.set(p, e)
  return e
}

/* ---------- scoring ---------- */

/** Optimal string alignment distance (swapped letters count as one), giving up past max. */
function editDistance(a, b, max) {
  a = chars(a)
  b = chars(b)
  const n = a.length
  const m = b.length
  if (Math.abs(n - m) > max) return max + 1
  let prev2 = []
  let prev = Array.from({ length: m + 1 }, (_, j) => j)
  for (let i = 1; i <= n; i++) {
    const cur = [i]
    let rowMin = i
    for (let j = 1; j <= m; j++) {
      const cost = a[i - 1] === b[j - 1] ? 0 : 1
      let v = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + cost)
      if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) v = Math.min(v, prev2[j - 2] + 1)
      cur[j] = v
      rowMin = Math.min(rowMin, v)
    }
    if (rowMin > max) return max + 1
    prev2 = prev
    prev = cur
  }
  return prev[m]
}

function tokenScore(word, token, wlen, maxEdits) {
  if (token === word) return 1.0
  if (wlen >= 2 && token.startsWith(word)) return 0.85
  if (wlen >= 3 && token.includes(word)) return 0.7
  if (maxEdits > 0) {
    const tlen = len(token)
    if (Math.abs(tlen - wlen) <= maxEdits && editDistance(word, token, maxEdits) <= maxEdits) return 0.55
    if (wlen >= 5 && tlen > wlen && editDistance(word, chars(token).slice(0, wlen).join(''), 1) <= 1) return 0.45
  }
  return 0
}

function wordScore(word, entry, fields, fuzzy) {
  let best = 0
  const digit = hasDigit(word)
  const cw = compactCode(word)
  if (cw && (digit || len(cw) >= 3)) {
    for (const code of entry.codes_compact) {
      if (!code) continue
      const s = code === cw ? 1.5 : code.startsWith(cw) ? 1.25 : len(cw) >= 3 && code.includes(cw) ? 1.05 : 0
      best = Math.max(best, s)
    }
  }
  const wlen = len(word)
  const maxEdits = !fuzzy || digit || wlen < 4 ? 0 : wlen < 6 ? 1 : 2
  for (const field of fields) {
    const weight = WEIGHTS[field]
    if (weight <= best) continue
    for (const token of entry.tokens[field]) {
      const s = tokenScore(word, token, wlen, maxEdits)
      if (s > 0) {
        best = Math.max(best, s * weight)
        if (s >= 1) break
      }
    }
  }
  return best
}

function wholeCodeBonus(code, entry) {
  if (len(code) < 2) return 0
  let bonus = 0
  for (const c of entry.codes_compact) {
    if (!c) continue
    if (c === code) return 20
    if (c.startsWith(code)) bonus = Math.max(bonus, 8)
    else if (len(code) >= 4 && c.includes(code)) bonus = Math.max(bonus, 4)
  }
  return bonus
}

function nameBonus(q, entry, active) {
  if (!q.phrase || !active.length) return 0
  const name = entry.name_norm
  const bonus = name.startsWith(q.phrase) ? 2 : name.includes(q.phrase) ? 1 : 0
  for (const i of active) {
    const word = q.words[i]
    const found = entry.tokens.name.some((t) => t === word || t.startsWith(word) || (len(word) >= 3 && t.includes(word)))
    if (!found) return bonus
  }
  return bonus + 1
}

const natural = (a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' })
const compareForTies = (a, b) =>
  (a.item_code === '' ? 1 : 0) - (b.item_code === '' ? 1 : 0) ||
  natural(a.item_code, b.item_code) ||
  a.name.localeCompare(b.name, undefined, { sensitivity: 'base' }) ||
  (a.id ?? 0) - (b.id ?? 0)

const round = (n) => Math.round(n * 10000) / 10000

/**
 * Products matching the search, best first.
 * options.strict: no spelling corrections and no ignored words.
 * options.withLocation: also search shelf and store (default true).
 */
export function rankProducts(products, query, { strict = false, withLocation = true } = {}) {
  const q = parseQuery(query)
  if (!q.words.length && len(q.code) < 4) return []
  const fields = withLocation ? FIELDS : FIELDS.filter((f) => f !== 'shelf' && f !== 'store')
  const entries = products.map(entryOf)

  // Spelling corrections are only used for a word nothing matches as typed.
  const perWord = q.words.map((word) => {
    const scores = new Map()
    for (const fuzzy of [false, true]) {
      if (fuzzy && (strict || scores.size)) break
      entries.forEach((e, idx) => {
        const s = wordScore(word, e, fields, fuzzy)
        if (s > 0) scores.set(idx, s)
      })
    }
    return scores
  })
  const active = q.words.map((_, i) => i).filter((i) => perWord[i].size > 0 || strict)

  const results = []
  entries.forEach((e, idx) => {
    const codeBonus = wholeCodeBonus(q.code, e)
    let total = 0
    let matchedAll = active.length > 0
    for (const i of active) {
      const s = perWord[i].get(idx) ?? 0
      if (s <= 0) {
        matchedAll = false
        break
      }
      total += s
    }
    if (!matchedAll && codeBonus <= 0) return
    results.push({ product: products[idx], entry: e, score: round((matchedAll ? total : 0) + codeBonus + nameBonus(q, e, active)) })
  })

  return results.sort((a, b) => b.score - a.score || compareForTies(a.entry, b.entry))
}

export function searchProducts(products, query) {
  if (!lower(query).trim()) return products
  return rankProducts(products, query).map((r) => r.product)
}

/** Products whose code is exactly this: the Item Code wins, otherwise every Item No / Part No match. */
export function exactCodeMatches(products, value) {
  const code = compactCode(value)
  if (!code) return []
  const byCode = products.filter((p) => compactCode(p.item_code) === code)
  return byCode.length ? byCode : products.filter((p) => compactCode(p.item_no) === code || compactCode(p.part_no) === code)
}
