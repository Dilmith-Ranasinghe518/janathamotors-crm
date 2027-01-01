import { useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ExternalLink, Printer, RotateCcw } from 'lucide-react'
import { api, apiErrorMessage } from '../lib/api'
import { fetchInvoicePdf, printInvoicePdf } from '../lib/printPdf'
import { Button, Input, Modal } from './ui'

const FIELDS = ['name', 'address', 'phone', 'via']
const clean = (v) => (v ?? '').trim()

/**
 * Delivery note dialog: shows what the note will print, lets the user change it for this invoice,
 * then opens or prints the note. Changes are saved on the invoice's delivery note only; the bill
 * and the customer's record stay as they are.
 */
export function DeliveryNoteModal({ invoice, onClose }) {
  const queryClient = useQueryClient()
  const queryKey = ['invoices', String(invoice.id), 'delivery-details']
  const { data, isLoading, isError } = useQuery({
    queryKey,
    queryFn: () => api.get(`/invoices/${invoice.id}/delivery-details`).then((r) => r.data),
  })

  const [form, setForm] = useState(null)
  const [busy, setBusy] = useState('')
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')

  useEffect(() => {
    if (data && !form) setForm(Object.fromEntries(FIELDS.map((f) => [f, data[f] ?? ''])))
  }, [data, form])

  const field = (name) => (e) => {
    setForm((f) => ({ ...f, [name]: e.target.value }))
    setNotice('')
  }
  const changed = Boolean(form && data) && FIELDS.some((f) => clean(form[f]) !== clean(data[f]))
  const differsFromInvoice = Boolean(form && data) && FIELDS.some((f) => clean(form[f]) !== clean(data.defaults?.[f]))
  const missing = form && (!clean(form.name) || (!clean(form.address) && !clean(form.phone)))

  async function save() {
    const { data: saved } = await api.put(`/invoices/${invoice.id}/delivery-details`, form)
    queryClient.setQueryData(queryKey, saved)
    setForm(Object.fromEntries(FIELDS.map((f) => [f, saved[f] ?? ''])))
  }

  async function run(kind) {
    setError('')
    setNotice('')
    if (kind !== 'save' && missing) {
      setError('Add the name and an address or phone number to make a delivery note.')
      return
    }
    setBusy(kind)
    try {
      if (changed || kind === 'save') await save()
      const fileName = `${invoice.invoice_no}-delivery-note.pdf`.replace(/[\\/]/g, '-')
      if (kind === 'open') {
        const blob = await fetchInvoicePdf(invoice.id, 'delivery')
        window.open(URL.createObjectURL(blob), '_blank')
      } else if (kind === 'print') {
        await printInvoicePdf(invoice.id, 'delivery', fileName)
      } else {
        setNotice('Saved for this invoice\u2019s delivery note.')
      }
    } catch (err) {
      setError(await blobAwareMessage(err))
    } finally {
      setBusy('')
    }
  }

  function resetToInvoice() {
    setForm(Object.fromEntries(FIELDS.map((f) => [f, data.defaults?.[f] ?? ''])))
    setNotice('')
    setError('')
  }

  return (
    <Modal title={`Delivery note · ${invoice.invoice_no}`} onClose={onClose}>
      {isLoading || !form ? (
        <p className="py-6 text-center text-sm text-[var(--muted)]">{isError ? 'Could not load the delivery details.' : 'Loading…'}</p>
      ) : (
        <form
          onSubmit={(e) => {
            e.preventDefault()
            run('open')
          }}
          className="flex flex-col gap-4"
        >
          <p className="text-xs text-[var(--muted)]">
            Check the details printed on the label. Changes apply to this invoice&rsquo;s delivery note only; the bill and the customer record stay as they are.
          </p>

          <Input label="Deliver to (name)" value={form.name} onChange={field('name')} maxLength={255} />

          <label className="flex flex-col gap-1 text-sm">
            <span className="font-medium text-[var(--ink)]">Address</span>
            <textarea
              rows={3}
              value={form.address}
              onChange={field('address')}
              maxLength={1000}
              placeholder="House no, street, town"
              className="w-full rounded-lg border border-[var(--line)] bg-[var(--paper)] px-3 py-2 text-sm text-[var(--ink)] outline-none focus:border-[var(--accent)]"
            />
            <span className="text-[11px] text-[var(--muted)]">Each comma or new line starts a new line on the label.</span>
          </label>

          <Input label="Phone" type="tel" inputMode="tel" value={form.phone} onChange={field('phone')} maxLength={50} />
          <Input label="Via (courier, bus, tracking no.)" placeholder="Optional, e.g. Domex (TRK12345)" value={form.via} onChange={field('via')} maxLength={255} />

          {differsFromInvoice && (
            <button
              type="button"
              onClick={resetToInvoice}
              className="inline-flex items-center gap-1.5 self-start text-xs font-semibold text-[var(--accent-2)] hover:underline"
            >
              <RotateCcw className="h-3.5 w-3.5" /> Use the invoice&rsquo;s details
            </button>
          )}

          {error && <p className="text-sm text-[var(--critical)]">{error}</p>}
          {notice && <p className="text-sm font-medium text-[var(--success)]">{notice}</p>}

          <div className="grid grid-cols-2 gap-2 sm:flex sm:justify-end">
            <Button type="button" variant="secondary" onClick={() => run('save')} disabled={Boolean(busy) || !changed} className="py-2.5">
              {busy === 'save' ? 'Saving…' : 'Save'}
            </Button>
            <Button type="button" variant="secondary" onClick={() => run('print')} disabled={Boolean(busy)} className="py-2.5">
              <Printer className="h-4 w-4" /> {busy === 'print' ? 'Preparing…' : 'Print'}
            </Button>
            <Button type="submit" disabled={Boolean(busy)} className="col-span-2 py-3 text-base sm:py-2.5 sm:text-sm">
              <ExternalLink className="h-4 w-4" /> {busy === 'open' ? 'Preparing…' : 'Open delivery note'}
            </Button>
          </div>
        </form>
      )}
    </Modal>
  )
}

/** PDF requests ask for a Blob, so a server error message arrives as a Blob too. */
async function blobAwareMessage(err) {
  const body = err?.response?.data
  if (body instanceof Blob) {
    try {
      return JSON.parse(await body.text()).message || 'Could not prepare the delivery note.'
    } catch {
      return 'Could not prepare the delivery note.'
    }
  }
  return apiErrorMessage(err, 'Could not prepare the delivery note.')
}
