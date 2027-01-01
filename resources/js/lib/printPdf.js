import { api } from './api'

/** Phones and tablets can't print a PDF from a hidden frame, so they get the share sheet (it has Print). */
function isTouchDevice() {
  return typeof window !== 'undefined' && window.matchMedia?.('(pointer: coarse)').matches
}

/** Fetch an invoice PDF (bill, VAT bill or delivery note) as a Blob. */
export async function fetchInvoicePdf(id, type = 'normal') {
  const response = await api.get(`/invoices/${id}/${type === 'delivery' ? 'delivery-note' : 'pdf'}`, {
    params: { type: type === 'vat' ? 'vat' : undefined },
    responseType: 'blob',
  })
  return new Blob([response.data], { type: 'application/pdf' })
}

/**
 * Open the print dialog for an invoice PDF straight from the page.
 * Computers: the PDF loads in a hidden frame and the browser's print dialog opens.
 * Phones/tablets: the share sheet opens with the PDF (choose Print); if sharing isn't available
 * the PDF opens in a new tab to print from there.
 */
export async function printInvoicePdf(id, type = 'normal', fileName = 'invoice.pdf') {
  const blob = await fetchInvoicePdf(id, type)

  if (isTouchDevice()) {
    const file = new File([blob], fileName, { type: 'application/pdf' })
    if (navigator.canShare?.({ files: [file] })) {
      try {
        await navigator.share({ files: [file], title: fileName })
        return
      } catch (err) {
        if (err?.name === 'AbortError') return // closed the share sheet
      }
    }
    window.open(URL.createObjectURL(blob), '_blank')
    return
  }

  const url = URL.createObjectURL(blob)
  document.getElementById('invoice-print-frame')?.remove()
  const frame = document.createElement('iframe')
  frame.id = 'invoice-print-frame'
  frame.title = 'Invoice print'
  frame.setAttribute('aria-hidden', 'true')
  Object.assign(frame.style, { position: 'fixed', right: '0', bottom: '0', width: '0', height: '0', border: '0', visibility: 'hidden' })
  frame.src = url

  await new Promise((resolve) => {
    frame.onload = () => {
      // The PDF viewer needs a moment after load before it can print.
      setTimeout(() => {
        try {
          frame.contentWindow.focus()
          frame.contentWindow.print()
        } catch {
          window.open(url, '_blank') // browser blocked printing from a frame: print from the tab
        }
        resolve()
      }, 250)
    }
    document.body.appendChild(frame)
  })
  // Keep the frame until the dialog is done; clean it up a minute later.
  setTimeout(() => {
    frame.remove()
    URL.revokeObjectURL(url)
  }, 60000)
}
