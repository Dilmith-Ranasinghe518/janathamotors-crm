import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import { api, apiErrorMessage } from '../lib/api'
import { Button, Card, EmptyState, Input, PageHeader, StatusBadge } from '../components/ui'
import { useAuth } from '../context/AuthContext'

const money = (v) => Number(v ?? 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const day = (v) => (v ? new Date(v).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '—')

function Stat({ label, children, className }) {
  return (
    <Card className="p-4">
      <p className="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">{label}</p>
      <p className={clsx('mt-1.5 text-xl font-bold tabular-nums', className)}>{children}</p>
    </Card>
  )
}

export function CustomerDetailPage() {
  const { id } = useParams()
  const { data: customer, isLoading } = useQuery({
    queryKey: ['customers', 'detail', id],
    queryFn: () => api.get(`/customers/${id}`).then((r) => r.data),
  })

  if (isLoading) return <p className="text-sm text-[var(--muted)]">Loading…</p>
  if (!customer) return <EmptyState message="Customer not found." />

  const summary = customer.summary ?? {}
  const vehicles = [...new Set([customer.vehicle_no, ...(summary.vehicles ?? [])].filter(Boolean))]

  return (
    <div>
      <PageHeader
        title={customer.name}
        description={[customer.phone, customer.address, customer.tin && `TIN ${customer.tin}`].filter(Boolean).join(' · ') || 'No contact details on file'}
      />

      <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Stat label="Total purchases (LKR)">{money(summary.total_spent)}</Stat>
        <Stat label="Invoices">{summary.invoices ?? 0}</Stat>
        <Stat label="Last purchase">{day(summary.last_purchase)}</Stat>
        <Stat label="Current due (LKR)" className={Number(customer.current_due) > 0 && 'text-[var(--critical)]'}>{money(customer.current_due)}</Stat>
      </div>
      <p className="mb-4 text-sm text-[var(--muted)]">
        {vehicles.length > 0 && <>Vehicles: <span className="font-semibold text-[var(--ink)]">{vehicles.join(', ')}</span> · </>}
        Customer since {day(summary.first_purchase ?? customer.created_at)} · Opening balance {money(customer.opening_balance)}
      </p>

      <PurchaseHistory key={id} customerId={id} customerName={customer.name} />
    </div>
  )
}

function PurchaseHistory({ customerId, customerName }) {
  const [view, setView] = useState('invoices')
  const [typed, setTyped] = useState('')
  const [search, setSearch] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [page, setPage] = useState(1)

  useEffect(() => {
    const t = setTimeout(() => setSearch(typed.trim()), 300)
    return () => clearTimeout(t)
  }, [typed])
  useEffect(() => setPage(1), [view, search, from, to])

  const historyQuery = useQuery({
    queryKey: ['customers', 'history', customerId, view, search, from, to, page],
    queryFn: () =>
      api
        .get(`/customers/${customerId}/history`, {
          params: { view, page, search: search || undefined, from: from || undefined, to: to || undefined },
        })
        .then((r) => ({ ...r.data, view })),
    // Keep the rows on screen while filtering, but never show one view's rows in the other's layout.
    placeholderData: (prev) => (prev?.view === view ? prev : undefined),
  })
  const rows = historyQuery.data?.data ?? []
  const lastPage = historyQuery.data?.last_page ?? 1
  const filtered = Boolean(search || from || to)

  return (
    <Card>
      <div className="flex flex-wrap items-end justify-between gap-3 border-b border-[var(--line)] p-4">
        <div>
          <p className="mb-2 text-sm font-semibold">Purchase history</p>
          <div className="inline-flex rounded-lg border border-[var(--line)] p-0.5 text-xs font-semibold">
            {[['invoices', 'By invoice'], ['items', 'Items bought']].map(([key, label]) => (
              <button
                key={key}
                type="button"
                aria-pressed={view === key}
                onClick={() => setView(key)}
                className={clsx('rounded-md px-3 py-1.5', view === key ? 'bg-[var(--accent)] text-white' : 'text-[var(--muted)] hover:text-[var(--ink)]')}
              >
                {label}
              </button>
            ))}
          </div>
        </div>
        <div className="flex w-full flex-wrap items-end gap-2 sm:w-auto">
          <Input label="Search" placeholder="Part no, item, invoice…" value={typed} onChange={(e) => setTyped(e.target.value)} />
          <Input label="From" type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
          <Input label="To" type="date" value={to} onChange={(e) => setTo(e.target.value)} />
        </div>
      </div>

      {historyQuery.isLoading ? (
        <p className="p-6 text-sm text-[var(--muted)]">Loading…</p>
      ) : historyQuery.isError ? (
        <p className="p-6 text-sm text-[var(--critical)]">{apiErrorMessage(historyQuery.error, 'Could not load the purchase history.')}</p>
      ) : rows.length === 0 ? (
        <EmptyState message={filtered ? 'Nothing matches these filters.' : 'No purchases yet for this customer.'} />
      ) : view === 'items' ? (
        <ItemRows rows={rows} />
      ) : (
        <ul className="divide-y divide-[var(--line)]">
          {rows.map((inv) => <InvoiceRow key={inv.id} inv={inv} customerName={customerName} />)}
        </ul>
      )}

      {lastPage > 1 && (
        <div className="flex items-center justify-between border-t border-[var(--line)] px-4 py-3 text-xs text-[var(--muted)]">
          <span>Page {page} of {lastPage}</span>
          <div className="flex gap-2">
            <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</Button>
            <Button variant="secondary" disabled={page >= lastPage} onClick={() => setPage(page + 1)}>Next</Button>
          </div>
        </div>
      )}
    </Card>
  )
}

function InvoiceRow({ inv, customerName }) {
  const { can } = useAuth()
  return (
    <li className={clsx('p-4', inv.status === 'cancelled' && 'opacity-60')}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
          <span className="font-semibold">{day(inv.created_at)}</span>
          {can('create_invoice') ? (
            <Link to={`/invoices/${inv.id}`} className="font-mono text-xs text-[var(--accent-2)] hover:underline">{inv.invoice_no}</Link>
          ) : (
            <span className="font-mono text-xs">{inv.invoice_no}</span>
          )}
          <StatusBadge status={inv.status} />
          {inv.vehicle_no && <span className="text-xs text-[var(--muted)]">{[inv.vehicle_no, inv.vehicle_model].filter(Boolean).join(' · ')}</span>}
          {inv.customer_name && inv.customer_name.toLowerCase() !== customerName.toLowerCase() && (
            <span className="text-xs text-[var(--muted)]">Billed as {inv.customer_name}</span>
          )}
        </div>
        <div className="text-right text-sm tabular-nums">
          <span className="font-bold">{money(inv.total)}</span>
          {Number(inv.due_amount) > 0 && <span className="ml-2 text-xs font-semibold text-[var(--critical)]">Due {money(inv.due_amount)}</span>}
        </div>
      </div>
      <ul className="mt-2 space-y-1 text-sm">
        {inv.items.map((item) => (
          <li key={item.id} className="flex justify-between gap-3 text-[var(--muted)]">
            <span className="min-w-0">
              <span className="text-[var(--ink)]">{item.product?.name ?? 'Deleted product'}</span>
              {item.product?.item_code && <span className="ml-2 font-mono text-xs">{item.product.item_code}</span>}
            </span>
            <span className="shrink-0 tabular-nums">{item.quantity} × {money(item.unit_price)}</span>
          </li>
        ))}
      </ul>
    </li>
  )
}

function ItemRows({ rows }) {
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead>
          <tr className="border-b border-[var(--line)] text-left text-xs uppercase tracking-wide text-[var(--muted)]">
            <th className="px-4 py-3">Item</th>
            <th className="px-4 py-3 text-right">Qty</th>
            <th className="px-4 py-3 text-right">Invoices</th>
            <th className="px-4 py-3 text-right">Total (LKR)</th>
            <th className="px-4 py-3 whitespace-nowrap">Last bought</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((p) => (
            <tr key={p.id} className="border-b border-[var(--line)] last:border-0">
              <td className="px-4 py-3">
                <span className="font-medium">{p.name}</span>
                <span className="block font-mono text-xs text-[var(--muted)]">{[p.item_code, p.part_no].filter(Boolean).join(' · ')}</span>
              </td>
              <td className="px-4 py-3 text-right font-semibold tabular-nums">{Number(p.quantity)}</td>
              <td className="px-4 py-3 text-right tabular-nums">{p.times}</td>
              <td className="px-4 py-3 text-right tabular-nums">{money(p.total)}</td>
              <td className="px-4 py-3 whitespace-nowrap">{day(`${String(p.last_bought).replace(' ', 'T')}Z`)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}
