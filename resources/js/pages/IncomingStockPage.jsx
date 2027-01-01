import { useState } from 'react'
import clsx from 'clsx'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, PackageCheck, Sparkles, Store, XCircle } from 'lucide-react'
import { api, apiErrorMessage } from '../lib/api'
import { Button, Card, EmptyState, Modal, PageHeader } from '../components/ui'
import { Pagination } from '../components/Pagination'
import { alertDialog, confirmDialog } from '../lib/dialog'

const TABS = [
  { key: 'pending', label: 'Waiting' },
  { key: 'received', label: 'Received' },
  { key: 'rejected', label: 'Rejected' },
]

const when = (iso) => (iso ? new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '')
const units = (items) => items.reduce((sum, i) => sum + i.quantity, 0)

/** Stock sent from Janatha Accounts: check the goods, then receive them into the store or reject them. */
export function IncomingStockPage() {
  const queryClient = useQueryClient()
  const [status, setStatus] = useState('pending')
  const [page, setPage] = useState(1)
  const [rejecting, setRejecting] = useState(null)

  const query = useQuery({
    queryKey: ['accounts-stock', status, page],
    queryFn: () => api.get('/accounts-stock', { params: { status, page } }).then((r) => r.data),
    refetchInterval: status === 'pending' ? 60_000 : false,
  })
  const list = query.data?.dispatches
  const counts = query.data?.counts ?? {}

  const refresh = () => {
    queryClient.invalidateQueries({ queryKey: ['accounts-stock'] })
    queryClient.invalidateQueries({ queryKey: ['products'] })
  }

  const receive = useMutation({
    mutationFn: (d) => api.post(`/accounts-stock/${d.id}/receive`).then((r) => r.data),
    onSuccess: refresh,
    onError: (e) => { refresh(); alertDialog(apiErrorMessage(e), { title: 'Could not receive the stock' }) },
  })

  const askReceive = async (d) => {
    const fresh = d.items.filter((i) => !i.match).length
    const ok = await confirmDialog({
      title: `Receive ${d.dispatch_no}?`,
      message:
        `${units(d.items)} units in ${d.items.length} ${d.items.length === 1 ? 'line' : 'lines'} will be added to ${d.store?.name ?? 'the store'}.` +
        (fresh ? ` ${fresh} ${fresh === 1 ? 'part is' : 'parts are'} not in the inventory yet and will be added as new ${fresh === 1 ? 'product' : 'products'}; check their selling price afterwards.` : '') +
        ' Only receive it once the goods have been counted.',
      confirmLabel: 'Receive stock',
    })
    if (ok) receive.mutate(d)
  }

  const rows = list?.data ?? []

  return (
    <div>
      <PageHeader
        title="Stock from Accounts"
        description="Stock sent from Janatha Accounts. Count the goods, then receive them into the store, or reject them to send them back."
      />

      <div className="mb-4 flex gap-1 overflow-x-auto rounded-xl border border-[var(--line)] bg-[var(--surface)] p-1 sm:w-fit" role="tablist">
        {TABS.map((t) => (
          <button
            key={t.key}
            role="tab"
            aria-selected={status === t.key}
            onClick={() => { setStatus(t.key); setPage(1) }}
            className={clsx(
              'flex flex-1 items-center justify-center gap-2 whitespace-nowrap rounded-lg px-4 py-2 text-sm font-semibold transition sm:flex-none',
              status === t.key ? 'bg-[var(--accent)] text-white' : 'text-[var(--muted)] hover:text-[var(--ink)]'
            )}
          >
            {t.label}
            {counts[t.key] > 0 && (
              <span className={clsx('rounded-full px-1.5 text-[11px] font-bold', status === t.key ? 'bg-white/25' : t.key === 'pending' ? 'bg-[var(--warning-soft)] text-[var(--warning)]' : 'bg-[var(--line)]')}>
                {counts[t.key]}
              </span>
            )}
          </button>
        ))}
      </div>

      {query.isLoading ? (
        <Card><EmptyState message="Loading…" /></Card>
      ) : query.isError ? (
        <Card><EmptyState message={apiErrorMessage(query.error)} /></Card>
      ) : rows.length === 0 ? (
        <Card>
          <EmptyState message={status === 'pending' ? 'Nothing waiting. Stock sent from Janatha Accounts appears here.' : `No ${status} stock yet.`} />
        </Card>
      ) : (
        <div className="space-y-4">
          {rows.map((d) => (
            <Card key={d.id} className="overflow-hidden">
              <div className="flex flex-wrap items-start justify-between gap-3 border-b border-[var(--line)] p-4">
                <div className="min-w-0">
                  <div className="flex flex-wrap items-center gap-2">
                    <h2 className="text-base font-bold text-[var(--ink)]">{d.dispatch_no}</h2>
                    <StatusPill status={d.status} />
                  </div>
                  <p className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-[var(--muted)]">
                    <span className="inline-flex items-center gap-1"><Store className="h-3.5 w-3.5" /> To {d.store?.name ?? '—'}{d.store?.code ? ` (${d.store.code})` : ''}</span>
                    <span>Sent {when(d.sent_at)}{d.sent_by ? ` by ${d.sent_by}` : ''}</span>
                    <span>{units(d.items)} units · {d.items.length} {d.items.length === 1 ? 'line' : 'lines'}</span>
                  </p>
                  {d.notes && <p className="mt-2 text-sm text-[var(--ink)]">{d.notes}</p>}
                  {d.status !== 'pending' && (
                    <p className="mt-2 text-xs text-[var(--muted)]">
                      {d.status === 'received' ? 'Received' : 'Rejected'} {when(d.decided_at)}{d.decider ? ` by ${d.decider.name}` : ''}
                      {d.reject_reason && <> · <span className="text-[var(--ink)]">{d.reject_reason}</span></>}
                    </p>
                  )}
                </div>
                {d.status === 'pending' && (
                  <div className="flex w-full gap-2 sm:w-auto">
                    <Button variant="secondary" className="flex-1 sm:flex-none" onClick={() => setRejecting(d)} disabled={receive.isPending}>
                      <XCircle className="h-4 w-4" /> Reject
                    </Button>
                    <Button className="flex-1 sm:flex-none" onClick={() => askReceive(d)} disabled={receive.isPending}>
                      <PackageCheck className="h-4 w-4" /> {receive.isPending && receive.variables?.id === d.id ? 'Receiving…' : 'Receive'}
                    </Button>
                  </div>
                )}
              </div>

              <ul className="divide-y divide-[var(--line)] sm:hidden">
                {d.items.map((i) => (
                  <li key={i.id} className="flex items-start justify-between gap-3 px-4 py-3">
                    <div className="min-w-0">
                      <p className="font-medium text-[var(--ink)]">{i.name}</p>
                      <p className="text-xs text-[var(--muted)]">{i.part_no}</p>
                      <ProductNote item={i} status={d.status} />
                    </div>
                    <span className="shrink-0 text-base font-bold text-[var(--ink)]">{i.quantity} <span className="text-xs font-normal text-[var(--muted)]">{i.unit || 'pc'}</span></span>
                  </li>
                ))}
              </ul>
              <div className="hidden overflow-x-auto sm:block">
                <table className="w-full text-sm">
                  <thead className="bg-[var(--paper)] text-left text-xs uppercase tracking-wide text-[var(--muted)]">
                    <tr><th className="px-4 py-2">Part no</th><th className="px-4 py-2">Name</th><th className="px-4 py-2">In the CRM</th><th className="px-4 py-2 text-right">Cost</th><th className="px-4 py-2 text-right">Qty</th></tr>
                  </thead>
                  <tbody className="divide-y divide-[var(--line)]">
                    {d.items.map((i) => (
                      <tr key={i.id}>
                        <td className="px-4 py-2 font-mono text-xs text-[var(--ink)]">{i.part_no}</td>
                        <td className="px-4 py-2 text-[var(--ink)]">{i.name}</td>
                        <td className="px-4 py-2"><ProductNote item={i} status={d.status} /></td>
                        <td className="px-4 py-2 text-right text-[var(--muted)]">{Number(i.cost_price).toLocaleString(undefined, { minimumFractionDigits: 2 })}</td>
                        <td className="px-4 py-2 text-right font-bold text-[var(--ink)]">{i.quantity} <span className="text-xs font-normal text-[var(--muted)]">{i.unit || 'pc'}</span></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          ))}
          {list.last_page > 1 && (
            <Card><Pagination meta={list} page={page} onPage={setPage} noun="deliveries" /></Card>
          )}
        </div>
      )}

      {rejecting && <RejectModal dispatch={rejecting} onClose={() => setRejecting(null)} onDone={() => { setRejecting(null); refresh() }} />}
    </div>
  )
}

function StatusPill({ status }) {
  const style = {
    pending: 'bg-[var(--warning-soft)] text-[var(--warning)]',
    received: 'bg-[var(--success-soft)] text-[var(--success)]',
    rejected: 'bg-[var(--critical-soft)] text-[var(--critical)]',
  }[status]
  const label = { pending: 'Waiting', received: 'Received', rejected: 'Rejected' }[status] ?? status
  return <span className={clsx('rounded-full px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide', style)}>{label}</span>
}

/** Which CRM product a line matches (waiting), or went to (received). */
function ProductNote({ item, status }) {
  if (status === 'pending') {
    return item.match ? (
      <span className="inline-flex items-center gap-1 text-xs text-[var(--success)]"><CheckCircle2 className="h-3.5 w-3.5" /> {item.match.item_code} · {item.match.name}</span>
    ) : (
      <span className="inline-flex items-center gap-1 text-xs text-[var(--warning)]"><Sparkles className="h-3.5 w-3.5" /> New product</span>
    )
  }
  if (status === 'received' && item.product) {
    return <span className="text-xs text-[var(--muted)]">{item.product.item_code}{item.created_product ? ' · added as new' : ''}</span>
  }
  return <span className="text-xs text-[var(--muted)]">—</span>
}

function RejectModal({ dispatch, onClose, onDone }) {
  const [reason, setReason] = useState('')
  const [error, setError] = useState('')
  const reject = useMutation({
    mutationFn: () => api.post(`/accounts-stock/${dispatch.id}/reject`, { reason }).then((r) => r.data),
    onSuccess: onDone,
    onError: (e) => setError(apiErrorMessage(e)),
  })

  return (
    <Modal title={`Reject ${dispatch.dispatch_no}`} onClose={onClose}>
      <form
        onSubmit={(e) => { e.preventDefault(); if (reason.trim()) reject.mutate() }}
        className="space-y-4"
      >
        <p className="text-sm text-[var(--muted)]">
          Nothing is added to the CRM. Janatha Accounts gets the stock back and sees your reason.
        </p>
        <label className="block">
          <span className="mb-1 block text-sm font-medium text-[var(--ink)]">Reason</span>
          <textarea
            autoFocus
            required
            maxLength={500}
            rows={3}
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            placeholder="e.g. 2 boxes missing, wrong part delivered"
            className="w-full rounded-lg border border-[var(--line)] bg-[var(--surface)] px-3 py-2 text-base text-[var(--ink)] outline-none focus:border-[var(--accent)] sm:text-sm"
          />
        </label>
        {error && <p className="text-sm text-[var(--critical)]">{error}</p>}
        <div className="flex gap-2 sm:justify-end">
          <Button type="button" variant="secondary" className="flex-1 sm:flex-none" onClick={onClose}>Cancel</Button>
          <Button type="submit" variant="danger" className="flex-1 sm:flex-none" disabled={!reason.trim() || reject.isPending}>
            {reject.isPending ? 'Rejecting…' : 'Reject stock'}
          </Button>
        </div>
      </form>
    </Modal>
  )
}
