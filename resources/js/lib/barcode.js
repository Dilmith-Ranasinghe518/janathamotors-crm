/**
 * Code 128 barcodes (character set B), drawn as SVG. Janatha Accounts has the same generator in
 * PHP (app/Support/Barcode.php) so a part's barcode is identical in both systems.
 * It carries just the Item Code: a USB scanner "types" it, exactly like the QR's Item Code.
 */
const PATTERNS = [
  '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
  '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
  '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
  '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
  '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
  '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
  '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
  '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
  '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
  '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
  '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
]
const START_B = 104
const STOP = 106

/** Bar and space widths in modules, starting with a bar; null if the text can't be encoded. */
export function code128Widths(text) {
  const value = String(text ?? '')
  if (!value || !/^[\x20-\x7E]+$/.test(value)) return null
  const codes = [START_B, ...[...value].map((ch) => ch.charCodeAt(0) - 32)]
  const check = codes.reduce((sum, code, i) => sum + code * Math.max(i, 1), 0) % 103
  return [...codes, check, STOP].flatMap((code) => [...PATTERNS[code]].map(Number))
}

/** An SVG barcode. Width scales with the text: about 11 modules per character. */
export function barcodeSvg(text, { height = 60, module = 2, quiet = 10, label = true } = {}) {
  const widths = code128Widths(text)
  if (!widths) return ''
  const total = widths.reduce((a, b) => a + b, 0) + quiet * 2
  const textHeight = label ? 14 : 0
  let x = quiet
  const bars = widths
    .map((w, i) => {
      const rect = i % 2 === 0 ? `<rect x="${x}" y="0" width="${w}" height="${height}"/>` : ''
      x += w
      return rect
    })
    .join('')
  const escaped = String(text).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c])
  const caption = label ? `<text x="${total / 2}" y="${height + 12}" text-anchor="middle" font-family="monospace" font-size="12">${escaped}</text>` : ''
  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${total} ${height + textHeight}" width="${total * module}" height="${(height + textHeight) * module}" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><g fill="#000">${bars}</g>${caption}</svg>`
}
