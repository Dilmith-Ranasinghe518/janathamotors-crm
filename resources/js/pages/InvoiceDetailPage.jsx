import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Ban, FileDown, Hash, MessageCircle, MoreHorizontal, Pencil, Printer, Trash2, Truck } from 'lucide-react'
import { api, apiErrorMessage } from '../lib/api'
import { Button, Card, EmptyState, Input, Modal, PageHeader, Select, StatusBadge } from '../components/ui'
import { useAuth } from '../context/AuthContext'
import { WhatsAppSendButton, WhatsAppSendModal } from '../components/WhatsAppSend'
import { ActionSheet } from '../components/ActionSheet'
import { printInvoicePdf } from '../lib/printPdf'
import { DeliveryNoteModal } from '../components/DeliveryNoteModal'
import { PaymentEditModal, PaymentReferenceModal, needsReference, referenceLabel } from '../components/PaymentReferenceModal'
import { alertDialog, confirmDialog } from '../lib/dialog'

export function InvoiceDetailPage() {
  const { id } = useParams()
  const { can, user, hasRole } = useAuth()
  const isAdmin = hasRole ? hasRole('Admin') : Boolean(user?.roles?.includes('Admin'))
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const [payOpen, setPayOpen] = useState(false)
  const [amount, setAmount] = useState('')
  const [method, setMethod] = useState('cash')
  const [error, setError] = useState('')
  const [referenceOpen, setReferenceOpen] = useState(false)
  const [reference, setReference] = useState(null)
  const [deliveryOpen, setDeliveryOpen] = useState(false)
  const [downloading, setDownloading] = useState(false)
  const [moreOpen, setMoreOpen] = useState(false)
  const [whatsappOpen, setWhatsappOpen] = useState(false)

  const { data: invoice, isLoading } = useQuery({
    queryKey: ['invoices', id],
    queryFn: () => api.get(`/invoices/${id}`).then((r) => r.data),
  })

  const payMutation = useMutation({
    mutationFn: (payload) => api.post(`/invoices/${id}/payments`, payload),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['invoices', id] })
      setPayOpen(false)
      setReferenceOpen(false)
      setReference(null)
      setAmount('')
    },
    onError: (err) => setError(apiErrorMessage(err, 'Could not record payment.')),
  })

  const [editingPayment, setEditingPayment] = useState(null)
  const [editError, setEditError] = useState('')
  const editPaymentMutation = useMutation({
    mutationFn: (payload) => api.put(`/invoices/${id}/payments/${editingPayment.id}`, payload),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['invoices', id] })
      setEditingPayment(null)
    },
    onError: (err) => setEditError(apiErrorMessage(err, 'Could not save the payment.')),
  })

  const deleteMutation = useMutation({
    mutationFn: () => api.delete(`/invoices/${id}`),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['invoices'] })
      navigate('/invoices')
    },
    onError: (err) => alertDialog(apiErrorMessage(err, 'Could not delete the invoice.')),
  })

  const [numberOpen, setNumberOpen] = useState(false)
  const [newNumber, setNewNumber] = useState('')
  const [numberError, setNumberError] = useState('')
  const numberMutation = useMutation({
    mutationFn: () => api.patch(`/invoices/${id}/number`, { invoice_no: newNumber }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['invoices'] })
      setNumberOpen(false)
    },
    onError: (err) => setNumberError(apiErrorMessage(err, 'Could not change the invoice number.')),
  })

  const voidMutation = useMutation({
    mutationFn: () => api.post(`/invoices/${id}/void`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['invoices', id] }),
  })

  async function downloadPdf(type = 'normal') {
    setDownloading(type)
    try {
      const response = await api.get(`/invoices/${id}/${type === 'delivery' ? 'delivery-note' : 'pdf'}`, {
        params: { type: type === 'vat' ? 'vat' : undefined },
        responseType: 'blob',
      })
      const file = new Blob([response.data], { type: 'application/pdf' })
      const url = URL.createObjectURL(file)
      window.open(url, '_blank')
    } finally {
      setDownloading(null)
    }
  }

  async function confirmVoid() {
    if (await confirmDialog({ title: `Void ${invoice.invoice_no}?`, message: 'The invoice is cancelled and its stock is put back. It stays in the list as Cancelled.', confirmLabel: 'Void invoice', danger: true })) voidMutation.mutate()
  }

  async function confirmDelete() {
    if (await confirmDialog({ title: `Delete ${invoice.invoice_no} permanently?`, message: "Its stock is put back, its payments are removed and any unpaid balance comes off the customer's account. This cannot be undone.", confirmLabel: 'Delete invoice', danger: true })) deleteMutation.mutate()
  }

  async function printBill(type = 'normal') {
    setDownloading(`print-${type}`)
    try {
      const suffix = type === 'vat' ? '-VAT' : type === 'delivery' ? '-delivery-note' : ''
      await printInvoicePdf(id, type, `${invoice.invoice_no}${suffix}.pdf`.replace(/[\\/]/g, '-'))
    } catch {
      alertDialog('Could not prepare the bill for printing. Please try again.')
    } finally {
      setDownloading(null)
    }
  }

  if (isLoading) return <p className="text-sm text-[var(--muted)]">Loading…</p>
  if (!invoice) return <EmptyState message="Invoice not found." />
  const canEditPayments = invoice.status !== 'cancelled' && can('create_invoice')

  return (
    <div>
      <PageHeader
        title={invoice.is_credit ? `${invoice.invoice_no} · Credit Bill` : invoice.invoice_no}
        description={`Created ${new Date(invoice.created_at).toLocaleString()}`}
        actions={
          <>
            {/* Phones: the main three actions, the rest in a bottom sheet */}
            <div className="grid w-full grid-cols-4 gap-2 sm:hidden">
              {invoice.status !== 'cancelled' && can('create_invoice') ? (
                <Button variant="secondary" className="py-2.5" onClick={() => setWhatsappOpen(true)}>
                  <MessageCircle className="h-4 w-4" style={{ color: '#1fa855' }} /> WhatsApp
                </Button>
              ) : <span />}
              <Button variant="secondary" className="py-2.5" onClick={() => downloadPdf('normal')} disabled={Boolean(downloading)}>
                <FileDown className="h-4 w-4" /> {downloading === 'normal' ? '…' : 'PDF'}
              </Button>
              <Button variant="secondary" className="py-2.5" onClick={() => printBill('normal')} disabled={Boolean(downloading)}>
                <Printer className="h-4 w-4" /> {downloading === 'print-normal' ? '…' : 'Print'}
              </Button>
              <Button variant="secondary" className="py-2.5" onClick={() => setMoreOpen(true)}>
                <MoreHorizontal className="h-4 w-4" /> More
              </Button>
              {invoice.due_amount > 0 && invoice.status !== 'cancelled' && can('create_invoice') && (
                <Button className="col-span-4 py-3 text-base" onClick={() => setPayOpen(true)}>Record payment</Button>
              )}
            </div>
            <div className="hidden flex-wrap items-center gap-2 sm:flex">
            {invoice.status !== 'cancelled' && can('create_invoice') && (
              <Link
                to={`/invoices/${invoice.id}/edit`}
                className="inline-flex items-center justify-center gap-1.5 rounded-xl border border-[var(--line)] bg-[var(--surface)] px-4 py-2 text-sm font-bold text-[var(--ink)] hover:bg-[var(--paper)] transition shadow-xs"
              >
                <Pencil className="h-4 w-4 text-[var(--accent)]" />
                <span>Edit Invoice</span>
              </Link>
            )}
            {can('edit_invoice_number') && (
              <Button
                variant="secondary"
                onClick={() => {
                  setNewNumber(invoice.invoice_no)
                  setNumberError('')
                  setNumberOpen(true)
                }}
              >
                Change number
              </Button>
            )}
            <Button variant="secondary" onClick={() => printBill('normal')} disabled={Boolean(downloading)}>
              <Printer className="h-4 w-4 text-[var(--accent)]" /> {downloading === 'print-normal' ? 'Preparing…' : 'Print'}
            </Button>
            <Button variant="secondary" onClick={() => downloadPdf('normal')} disabled={Boolean(downloading)}>
              {downloading === 'normal' ? 'Preparing…' : 'PDF'}
            </Button>
            {can('create_invoice') && <WhatsAppSendButton invoice={invoice} />}
            {can('create_invoice') && (
              <Button variant="secondary" onClick={() => setDeliveryOpen(true)}>
                <Truck className="h-4 w-4 text-[var(--accent)]" /> Delivery Note
              </Button>
            )}
            {(invoice.customer_tin || invoice.customer?.tin) && (
              <Button variant="secondary" onClick={() => downloadPdf('vat')} disabled={Boolean(downloading)}>
                {downloading === 'vat' ? 'Preparing…' : 'VAT Bill'}
              </Button>
            )}
            {invoice.due_amount > 0 && invoice.status !== 'cancelled' && can('create_invoice') && (
              <Button onClick={() => setPayOpen(true)}>Record payment</Button>
            )}
            {invoice.status !== 'cancelled' && can('void_invoice') && (
              <Button variant="danger" onClick={confirmVoid}>
                Void invoice
              </Button>
            )}
            {isAdmin && (
              <Button
                variant="danger"
                disabled={deleteMutation.isPending}
                onClick={confirmDelete}
              >
                {deleteMutation.isPending ? 'Deleting…' : 'Delete invoice'}
              </Button>
            )}
            </div>
          </>
        }
      />

      {moreOpen && (
        <ActionSheet
          title={invoice.invoice_no}
          onClose={() => setMoreOpen(false)}
          actions={[
            invoice.status !== 'cancelled' && can('create_invoice') && { label: 'Edit invoice', icon: Pencil, onClick: () => navigate(`/invoices/${invoice.id}/edit`) },
            can('edit_invoice_number') && { label: 'Change number', icon: Hash, onClick: () => { setNewNumber(invoice.invoice_no); setNumberError(''); setNumberOpen(true) } },
            can('create_invoice') && { label: 'Delivery note', hint: 'Check or edit the details, then open or print', icon: Truck, onClick: () => setDeliveryOpen(true) },
            (invoice.customer_tin || invoice.customer?.tin) && { label: 'VAT bill', icon: FileDown, onClick: () => downloadPdf('vat') },
            (invoice.customer_tin || invoice.customer?.tin) && { label: 'Print VAT bill', icon: Printer, onClick: () => printBill('vat') },
            invoice.status !== 'cancelled' && can('void_invoice') && { label: 'Void invoice', hint: 'Cancels it and restores stock', icon: Ban, danger: true, onClick: confirmVoid },
            isAdmin && { label: 'Delete invoice', hint: 'Cannot be undone', icon: Trash2, danger: true, onClick: confirmDelete },
          ]}
        />
      )}
      {deliveryOpen && <DeliveryNoteModal invoice={invoice} onClose={() => setDeliveryOpen(false)} />}
      {whatsappOpen && <WhatsAppSendModal invoice={invoice} onClose={() => setWhatsappOpen(false)} />}

      {numberOpen && (
        <Modal title="Change invoice number" onClose={() => setNumberOpen(false)}>
          <form
            onSubmit={(e) => {
              e.preventDefault()
              setNumberError('')
              numberMutation.mutate()
            }}
            className="flex flex-col gap-4"
          >
            <Input label="Invoice number" required maxLength={50} value={newNumber} onChange={(e) => setNewNumber(e.target.value)} />
            <p className="text-xs text-[var(--muted)]">
              Copies already printed or sent keep the old number. New invoices carry on from the normal sequence.
            </p>
            {numberError && <p className="text-sm text-[var(--critical)]">{numberError}</p>}
            <div className="flex justify-end gap-2">
              <Button type="button" variant="secondary" onClick={() => setNumberOpen(false)}>Cancel</Button>
              <Button type="submit" disabled={numberMutation.isPending || !newNumber.trim() || newNumber.trim() === invoice.invoice_no}>
                {numberMutation.isPending ? 'Saving…' : 'Save number'}
              </Button>
            </div>
          </form>
        </Modal>
      )}

      <div className="mb-6 grid grid-cols-2 gap-4 sm:grid-cols-4">
        <Card className="p-4">
          <p className="text-xs uppercase text-[var(--muted)]">Status</p>
          <div className="mt-2"><StatusBadge status={invoice.status} /></div>
        </Card>
        <Card className="p-4">
          <p className="text-xs uppercase text-[var(--muted)]">Total (incl. VAT)</p>
          <p className="mt-2 text-lg font-bold tabular-nums">{Number(invoice.total).toFixed(2)}</p>
          {Number(invoice.vat_amount) > 0 && (invoice.customer_tin || invoice.customer?.tin) && (
            <p className="mt-1 text-[11px] text-[var(--muted)]">
              Supply {(Number(invoice.total) - Number(invoice.vat_amount)).toFixed(2)} + VAT {Number(invoice.vat_rate)}%{' '}
              {Number(invoice.vat_amount).toFixed(2)}
            </p>
          )}
        </Card>
        <Card className="p-4">
          <p className="text-xs uppercase text-[var(--muted)]">Paid</p>
          <p className="mt-2 text-lg font-bold tabular-nums text-[var(--success)]">{Number(invoice.paid_amount).toFixed(2)}</p>
        </Card>
        <Card className="p-4">
          <p className="text-xs uppercase text-[var(--muted)]">Due</p>
          <p className="mt-2 text-lg font-bold tabular-nums text-[var(--critical)]">{Number(invoice.due_amount).toFixed(2)}</p>
        </Card>
      </div>

      <Card className="mb-6 p-4">
        <div className="flex flex-wrap items-center justify-between gap-4">
          <div>
            <p className="text-xs uppercase text-[var(--muted)]">Customer</p>
            <p className="text-base font-semibold text-[var(--ink)]">
              {invoice.customer ? (
                <Link to={`/customers/${invoice.customer.id}`} className="text-[var(--accent-2)] hover:underline">
                  {invoice.customer_name || invoice.customer.name}
                </Link>
              ) : (
                invoice.customer_name || 'Walk-in Customer'
              )}
              {(invoice.customer_phone || invoice.customer?.phone) && (
                <span className="ml-2 text-xs font-normal text-[var(--muted)]">
                  📞 {invoice.customer_phone || invoice.customer?.phone}
                </span>
              )}
            </p>
          </div>

          {(invoice.vehicle_no || invoice.vehicle_model || invoice.vehicle_year) && (
            <div className="rounded-lg bg-[var(--paper)] px-4 py-2 border border-[var(--line)] text-xs">
              <span className="font-bold text-[var(--ink)] block mb-0.5">Vehicle Information</span>
              <div className="flex flex-wrap items-center gap-3 text-[var(--muted)]">
                {invoice.vehicle_no && <span>Reg No: <strong className="font-mono text-[var(--accent)]">{invoice.vehicle_no}</strong></span>}
                {invoice.vehicle_model && <span>Model: <strong className="text-[var(--ink)]">{invoice.vehicle_model}</strong></span>}
                {invoice.vehicle_year && <span>Year: <strong className="text-[var(--ink)]">{invoice.vehicle_year}</strong></span>}
              </div>
            </div>
          )}
        </div>
      </Card>

      <Card className="mb-6 overflow-x-auto">
        <ul className="divide-y divide-[var(--line)] sm:hidden">
          {invoice.items.map((item) => (
            <li key={item.id} className="px-4 py-3">
              <p className="text-sm font-semibold text-[var(--ink)]">
                {item.product.name}
                {item.product.item_code && <span className="font-normal text-[var(--muted)]"> ({item.product.item_code})</span>}
              </p>
              <div className="mt-1 flex items-baseline justify-between gap-3 text-xs text-[var(--muted)]">
                <span className="tabular-nums">
                  {item.quantity} × {Number(item.unit_price).toFixed(2)}
                  {Number(item.discount) > 0 && ` − ${Number(item.discount).toFixed(2)}`}
                </span>
                <span className="text-sm font-bold tabular-nums text-[var(--ink)]">{Number(item.line_total).toFixed(2)}</span>
              </div>
            </li>
          ))}
        </ul>
        <table className="hidden w-full text-sm sm:table">
          <thead>
            <tr className="border-b border-[var(--line)] text-left text-xs uppercase tracking-wide text-[var(--muted)]">
              <th className="px-4 py-3">Item</th>
              <th className="px-4 py-3 text-right">Qty</th>
              <th className="px-4 py-3 text-right">Unit price</th>
              <th className="px-4 py-3 text-right">Discount</th>
              <th className="px-4 py-3 text-right">Line total</th>
            </tr>
          </thead>
          <tbody>
            {invoice.items.map((item) => (
              <tr key={item.id} className="border-b border-[var(--line)] last:border-0">
                <td className="px-4 py-3">{item.product.name}{item.product.item_code && <span className="text-xs text-[var(--muted)]"> ({item.product.item_code})</span>}</td>
                <td className="px-4 py-3 text-right tabular-nums">{item.quantity}</td>
                <td className="px-4 py-3 text-right tabular-nums">{Number(item.unit_price).toFixed(2)}</td>
                <td className="px-4 py-3 text-right tabular-nums">{Number(item.discount).toFixed(2)}</td>
                <td className="px-4 py-3 text-right tabular-nums">{Number(item.line_total).toFixed(2)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </Card>

      <Card className="overflow-x-auto">
        <p className="border-b border-[var(--line)] px-4 py-3 text-sm font-semibold">Payments</p>
        {invoice.payments?.length ? (
          <table className="w-full text-sm">
            <tbody>
              {invoice.payments.map((p) => (
                <tr key={p.id} className="border-b border-[var(--line)] last:border-0">
                  <td className="px-4 py-3">{new Date(p.paid_at).toLocaleString()}</td>
                  <td className="px-4 py-3">
                    <span className="capitalize">{p.method.replace('_', ' ')}</span>
                    {referenceLabel(p) && <span className="block text-xs text-[var(--muted)]">{referenceLabel(p)}</span>}
                  </td>
                  <td className="px-4 py-3 text-right tabular-nums">{Number(p.amount).toFixed(2)}</td>
                  {canEditPayments && (
                    <td className="w-12 py-2 pr-3 text-right">
                      <button
                        type="button"
                        onClick={() => {
                          setEditError('')
                          setEditingPayment(p)
                        }}
                        className="inline-flex h-9 w-9 items-center justify-center rounded-lg text-[var(--muted)] hover:bg-[var(--paper)] hover:text-[var(--ink)]"
                        aria-label={`Edit payment of ${Number(p.amount).toFixed(2)}`}
                        title="Edit payment"
                      >
                        <Pencil className="h-4 w-4" />
                      </button>
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        ) : (
          <EmptyState message="No payments recorded yet." />
        )}
      </Card>

      {payOpen && (
        <Modal title="Record payment" onClose={() => setPayOpen(false)}>
          <form
            onSubmit={(e) => {
              e.preventDefault()
              setError('')
              // Bank transfers and cheques ask for their reference first.
              if (needsReference(method)) {
                setPayOpen(false)
                setReferenceOpen(true)
                return
              }
              payMutation.mutate({ amount: Number(amount), method })
            }}
            className="flex flex-col gap-4"
          >
            <p className="text-sm text-[var(--muted)]">Outstanding due: {Number(invoice.due_amount).toFixed(2)}</p>
            <Input label="Amount" type="number" step="0.01" required value={amount} onChange={(e) => setAmount(e.target.value)} />
            <Select label="Method" value={method} onChange={(e) => setMethod(e.target.value)}>
              <option value="cash">Cash</option>
              <option value="card">Card</option>
              <option value="bank_transfer">Bank transfer</option>
              <option value="cheque">Cheque</option>
              <option value="other">Other</option>
            </Select>
            {error && <p className="text-sm text-[var(--critical)]">{error}</p>}
            <div className="flex justify-end gap-2">
              <Button type="button" variant="secondary" onClick={() => setPayOpen(false)}>Cancel</Button>
              <Button type="submit" disabled={payMutation.isPending}>{needsReference(method) ? 'Next' : 'Save payment'}</Button>
            </div>
          </form>
        </Modal>
      )}

      {editingPayment && (
        <PaymentEditModal
          payment={editingPayment}
          maxAmount={Number(editingPayment.amount) + Number(invoice.due_amount)}
          busy={editPaymentMutation.isPending}
          error={editError}
          onSave={(payload) => {
            setEditError('')
            editPaymentMutation.mutate(payload)
          }}
          onClose={() => setEditingPayment(null)}
        />
      )}

      {referenceOpen && (
        <PaymentReferenceModal
          method={method}
          amount={amount}
          initial={reference}
          busy={payMutation.isPending}
          error={error}
          onConfirm={(ref) => {
            setError('')
            setReference(ref)
            payMutation.mutate({ amount: Number(amount), method, ...ref, cheque_date: ref.cheque_date || null })
          }}
          onClose={() => {
            setReferenceOpen(false)
            setError('')
            setPayOpen(true)
          }}
        />
      )}
    </div>
  )
}
