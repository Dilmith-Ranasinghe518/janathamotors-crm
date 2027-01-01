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

const METHOD_LABELS = { cash: 'Cash', card: 'Card', bank_transfer: 'Bank transfer', cheque: 'Cheque', other: 'Other' }

/**
 * Correct a recorded payment: amount, method, and for a bank transfer or cheque its reference.
 * maxAmount is the most this payment can be (its amount plus what is still due).
 */
export function PaymentEditModal({ payment, maxAmount, busy = false, error = '', onSave, onClose }) {
  const [form, setForm] = useState({
    amount: String(Number(payment.amount)),
    method: payment.method,
    reference_no: payment.reference_no || '',
    bank_name: payment.bank_name || '',
    cheque_date: String(payment.cheque_date || '').slice(0, 10),
  })
  const [missing, setMissing] = useState(false)
  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }))
  const withRef = needsReference(form.method)
  const isCheque = form.method === 'cheque'

  function submit(e) {
    e.preventDefault()
    if (withRef && !form.reference_no.trim()) {
      setMissing(true)
      return
    }
    onSave({
      amount: Number(form.amount),
      method: form.method,
      reference_no: withRef ? form.reference_no.trim() : null,
      bank_name: withRef ? form.bank_name.trim() || null : null,
      cheque_date: isCheque ? form.cheque_date || null : null,
    })
  }

  return (
    <Modal title="Edit payment" onClose={onClose}>
      <form onSubmit={submit} className="flex flex-col gap-4">
        <p className="text-sm text-[var(--muted)]">
          Recorded {new Date(payment.paid_at).toLocaleString()}. The invoice's paid and due amounts follow any change to the amount.
        </p>
        <Input label="Amount" type="number" step="0.01" min="0.01" max={maxAmount} required value={form.amount} onChange={set('amount')} />
        <label className="flex flex-col gap-1 text-sm">
          <span className="font-medium text-[var(--ink)]">Method</span>
          <select
            value={form.method}
            onChange={set('method')}
            className="w-full rounded-lg border border-[var(--line)] bg-[var(--paper)] px-3 py-2 text-[var(--ink)] outline-none focus:border-[var(--accent)]"
          >
            {Object.entries(METHOD_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </select>
        </label>
        {withRef && (
          <>
            <Input
              label={isCheque ? 'Cheque number' : 'Transfer reference number'}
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
          </>
        )}
        {error && <p className="text-sm text-[var(--critical)]">{error}</p>}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save changes'}</Button>
        </div>
      </form>
    </Modal>
  )
}
