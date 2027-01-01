import { useState } from 'react'
import { Button, Input, Modal } from './ui'

/** Payment methods that must carry a reference (transfer reference or cheque number). */
export const NEEDS_REFERENCE = ['bank_transfer', 'cheque']
export const needsReference = (method) => NEEDS_REFERENCE.includes(method)

export const EMPTY_REFERENCE = { reference_no: '', bank_name: '', cheque_date: '' }

const money = (n) => Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

/** e.g. "Cheque No. 004512 · BOC · dated 2027-01-15", or null when there is no reference. */
export function referenceLabel(p) {
  if (!p?.reference_no) return null
  return [
    `${p.method === 'cheque' ? 'Cheque No.' : 'Ref.'} ${p.reference_no}`,
    p.bank_name,
    p.cheque_date && `dated ${String(p.cheque_date).slice(0, 10)}`,
  ].filter(Boolean).join(' · ')
}

/**
 * Asks for the reference of a bank transfer or cheque before the payment is saved.
 * onConfirm gets { reference_no, bank_name, cheque_date }.
 */
export function PaymentReferenceModal({ method, amount, initial, busy = false, error = '', onConfirm, onClose }) {
  const isCheque = method === 'cheque'
  const [form, setForm] = useState({ ...EMPTY_REFERENCE, ...(initial || {}) })
  const [missing, setMissing] = useState(false)
  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }))

  function submit(e) {
    e.preventDefault()
    const reference_no = form.reference_no.trim()
    if (!reference_no) {
      setMissing(true)
      return
    }
    onConfirm({
      reference_no,
      bank_name: form.bank_name.trim(),
      cheque_date: isCheque ? form.cheque_date : '',
    })
  }

  return (
    <Modal title={isCheque ? 'Cheque details' : 'Bank transfer details'} onClose={onClose}>
      <form onSubmit={submit} className="flex flex-col gap-4">
        <p className="text-sm text-[var(--muted)]">
          {isCheque ? 'Cheque' : 'Bank transfer'} of <span className="font-semibold text-[var(--ink)]">LKR {money(amount)}</span>.
          The reference is saved with the payment and printed on the bill.
        </p>
        <Input
          label={isCheque ? 'Cheque number' : 'Transfer reference number'}
          autoFocus
          inputMode={isCheque ? 'numeric' : undefined}
          placeholder={isCheque ? 'e.g. 004512' : 'e.g. FT2701015523'}
          value={form.reference_no}
          onChange={(e) => {
            setMissing(false)
            set('reference_no')(e)
          }}
          error={missing ? 'Enter the reference number.' : undefined}
        />
        <Input label="Bank (optional)" placeholder="e.g. BOC, Commercial Bank" value={form.bank_name} onChange={set('bank_name')} />
        {isCheque && <Input label="Cheque date (optional)" type="date" value={form.cheque_date} onChange={set('cheque_date')} />}
        {error && <p className="text-sm text-[var(--critical)]">{error}</p>}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Back</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save payment'}</Button>
        </div>
      </form>
    </Modal>
  )
}
