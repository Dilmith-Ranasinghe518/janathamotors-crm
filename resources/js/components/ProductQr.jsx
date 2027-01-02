import { useRef, useState } from 'react'
import { renderToStaticMarkup } from 'react-dom/server'
import { QRCodeSVG } from 'qrcode.react'
import { Download, Printer } from 'lucide-react'
import { Button, Modal } from './ui'
import { qrPayload } from '../lib/qr'
import { barcodeSvg } from '../lib/barcode'
import { printWritten } from '../lib/printWindow'

/**
 * The QR carries Item Code, Item Name, Store and Store location (see qrPayload); scan inputs
 * extract the Item Code from it with codeFromQr.
 */
export function ProductQrThumb({ product, onClick }) {
  return (
    <button
      type="button"
      onClick={onClick}
      title="View / print QR label"
      className="rounded-md border border-[var(--line)] bg-white p-1 transition hover:border-[var(--accent)] hover:shadow-sm"
    >
      <QRCodeSVG value={qrPayload(product)} size={40} level="L" />
    </button>
  )
}

const labelCode = (p) => p.item_code || p.item_no

export function ProductQrModal({ product, onClose }) {
  const svgWrapRef = useRef(null)
  const [kind, setKind] = useState('qr')
  const barcode = barcodeSvg(labelCode(product))

  function svgMarkup() {
    return svgWrapRef.current?.querySelector('svg')?.outerHTML ?? ''
  }

  function escapeHtml(text) {
    return String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c])
  }

  function handlePrint() {
    const win = window.open('', '_blank', 'width=400,height=500')
    if (!win) return
    win.document.write(`<!doctype html><html><head><title>${escapeHtml(product.item_code || product.item_no)}</title>
      <style>
        body { font-family: Arial, sans-serif; margin: 0; padding: 16px; text-align: center; }
        .label { display: inline-block; border: 1px dashed #999; padding: 12px; }
        .label svg { max-width: 260px; height: auto; }
        .no { font-family: monospace; font-weight: bold; font-size: 14px; margin-top: 6px; }
        .meta { font-size: 11px; color: #333; margin-top: 2px; max-width: 200px; }
        @media print { .label { border: none; } }
      </style></head><body>
      <div class="label">
        ${svgMarkup()}
        <div class="no">${escapeHtml(product.item_code || product.item_no)}</div>
        <div class="meta"><b>${escapeHtml(product.name)}</b></div>
        ${product.store ? `<div class="meta">Store: ${escapeHtml(product.store.code)}</div>` : ''}
        ${product.shelf_location ? `<div class="meta">Location: ${escapeHtml(product.shelf_location)}</div>` : ''}
      </div>
      </body></html>`)
    printWritten(win, { closeAfter: true })
  }

  function handleDownload() {
    const blob = new Blob([svgMarkup()], { type: 'image/svg+xml' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `${kind === 'qr' ? 'qr' : 'barcode'}-${product.item_code || product.item_no}.svg`
    a.click()
    URL.revokeObjectURL(url)
  }

  return (
    <Modal title="Part label" onClose={onClose}>
      <div className="flex flex-col items-center gap-3">
        <div className="flex w-full gap-1 rounded-xl border border-[var(--line)] p-1" role="tablist">
          {[['qr', 'QR code'], ['barcode', 'Barcode']].map(([key, label]) => (
            <button
              key={key}
              type="button"
              role="tab"
              aria-selected={kind === key}
              onClick={() => setKind(key)}
              className={`flex-1 rounded-lg px-3 py-2 text-sm font-semibold ${kind === key ? 'bg-[var(--accent)] text-white' : 'text-[var(--muted)] hover:text-[var(--ink)]'}`}
            >
              {label}
            </button>
          ))}
        </div>
        <div ref={svgWrapRef} className="flex min-h-[236px] w-full items-center justify-center rounded-xl border border-[var(--line)] bg-white p-4 [&_svg]:h-auto [&_svg]:max-w-full">
          {kind === 'qr' ? (
            <QRCodeSVG value={qrPayload(product)} size={220} level="M" marginSize={1} />
          ) : barcode ? (
            <div dangerouslySetInnerHTML={{ __html: barcode }} />
          ) : (
            <p className="text-center text-sm text-gray-600">This Item Code has characters a barcode can't hold.</p>
          )}
        </div>
        <div className="text-center">
          <div className="text-xs text-[var(--muted)]">Item Code</div>
          <div className="font-mono text-lg font-bold text-[var(--ink)]">{product.item_code || product.item_no}</div>
          <div className="mt-1 text-sm font-semibold text-[var(--ink)]">{product.name}</div>
          <div className="mt-1 text-xs text-[var(--muted)]">
            Store: <span className="text-[var(--ink)]">{product.store?.code || '—'}</span>
          </div>
          <div className="text-xs text-[var(--muted)]">
            Location: <span className="text-[var(--ink)]">{product.shelf_location || '—'}</span>
          </div>
        </div>
        <div className="flex w-full justify-end gap-2 border-t border-[var(--line)] pt-3">
          <Button type="button" variant="secondary" onClick={handleDownload}>
            <Download className="h-4 w-4" /> Download
          </Button>
          <Button type="button" onClick={handlePrint}>
            <Printer className="h-4 w-4" /> Print label
          </Button>
        </div>
      </div>
    </Modal>
  )
}

const SHEET_COLS = 7
const SHEET_ROWS = 9

function escapeSheetHtml(text) {
  return String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c])
}

/**
 * Opens a print-ready A4 sheet packing SHEET_COLS × SHEET_ROWS QR labels per page
 * (Item Code, name, store / shelf location). Use the browser's "Save as PDF" to export.
 * `win` must be opened synchronously in the click handler, or pop-up blockers stop it.
 */
export function printQrSheet(products, win, kind = 'qr') {
  if (kind === 'barcode') return printBarcodeSheet(products, win)
  const perPage = SHEET_COLS * SHEET_ROWS
  const pages = []
  for (let i = 0; i < products.length; i += perPage) pages.push(products.slice(i, i + perPage))

  const pagesHtml = pages
    .map(
      (page) => `<section class="page">${page
        .map((p) => {
          const svg = renderToStaticMarkup(<QRCodeSVG value={qrPayload(p)} size={256} level="L" marginSize={0} />)
          const location = [p.store?.code, p.shelf_location].filter(Boolean).join(' · ')
          return `<div class="cell">${svg}<div class="no">${escapeSheetHtml(p.item_code || p.item_no)}</div><div class="name">${escapeSheetHtml(p.name)}</div><div class="loc">${escapeSheetHtml(location || '—')}</div></div>`
        })
        .join('')}</section>`
    )
    .join('')

  win.document.open()
  win.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>QR Labels (${products.length})</title>
    <style>
      @page { size: A4; margin: 6mm; }
      * { box-sizing: border-box; }
      body { margin: 0; font-family: Arial, sans-serif; }
      .page { display: grid; grid-template-columns: repeat(${SHEET_COLS}, 1fr); grid-auto-rows: ${Math.floor(2850 / SHEET_ROWS) / 10}mm;
              width: 198mm; break-after: page; page-break-after: always; }
      .page:last-child { break-after: auto; page-break-after: auto; }
      .cell { border: 0.2mm dashed #bbb; padding: 1.2mm; display: flex; flex-direction: column; align-items: center; justify-content: center; overflow: hidden; }
      .cell svg { width: 20mm; height: 20mm; }
      .no { font-family: monospace; font-weight: bold; font-size: 7pt; margin-top: 0.8mm; text-align: center; word-break: break-all; line-height: 1.1; }
      .name { font-size: 5.5pt; text-align: center; line-height: 1.1; max-height: 2.2em; overflow: hidden; }
      .loc { font-size: 6pt; color: #333; text-align: center; line-height: 1.1; word-break: break-word; }
      @media screen { body { background: #eee; } .page { background: #fff; margin: 8mm auto; padding: 6mm; width: 210mm; box-shadow: 0 1px 4px rgba(0,0,0,.2); } }
    </style></head><body>${pagesHtml}
    </body></html>`)
  printWritten(win)
}

const BAR_COLS = 4
const BAR_ROWS = 12

/** Like printQrSheet, with a Code 128 barcode of the Item Code: BAR_COLS × BAR_ROWS labels per A4 page. */
export function printBarcodeSheet(products, win) {
  const perPage = BAR_COLS * BAR_ROWS
  const pages = []
  for (let i = 0; i < products.length; i += perPage) pages.push(products.slice(i, i + perPage))

  const pagesHtml = pages
    .map(
      (page) => `<section class="page">${page
        .map((p) => {
          const svg = barcodeSvg(labelCode(p), { label: false }) || '<div class="none">No barcode</div>'
          const location = [p.store?.code, p.shelf_location].filter(Boolean).join(' · ')
          return `<div class="cell">${svg}<div class="no">${escapeSheetHtml(labelCode(p))}</div><div class="name">${escapeSheetHtml(p.name)}</div><div class="loc">${escapeSheetHtml(location || '—')}</div></div>`
        })
        .join('')}</section>`
    )
    .join('')

  win.document.open()
  win.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>Barcode labels (${products.length})</title>
    <style>
      @page { size: A4; margin: 6mm; }
      * { box-sizing: border-box; }
      body { margin: 0; font-family: Arial, sans-serif; }
      .page { display: grid; grid-template-columns: repeat(${BAR_COLS}, 1fr); grid-auto-rows: ${Math.floor(2850 / BAR_ROWS) / 10}mm;
              width: 198mm; break-after: page; page-break-after: always; }
      .page:last-child { break-after: auto; page-break-after: auto; }
      .cell { border: 0.2mm dashed #bbb; padding: 1.5mm 2mm; display: flex; flex-direction: column; align-items: center; justify-content: center; overflow: hidden; }
      .cell svg { width: 100%; max-width: 44mm; height: 11mm; }
      .none { font-size: 7pt; color: #900; }
      .no { font-family: monospace; font-weight: bold; font-size: 8pt; margin-top: 0.6mm; text-align: center; word-break: break-all; line-height: 1.1; }
      .name { font-size: 6pt; text-align: center; line-height: 1.1; max-height: 2.2em; overflow: hidden; }
      .loc { font-size: 6pt; color: #333; text-align: center; line-height: 1.1; }
      @media screen { body { background: #eee; } .page { background: #fff; margin: 8mm auto; padding: 6mm; width: 210mm; box-shadow: 0 1px 4px rgba(0,0,0,.2); } }
    </style></head><body>${pagesHtml}
    </body></html>`)
  printWritten(win)
}
