import { useEffect, useState } from 'react'
import { Link, useLocation } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Ban, Eye, FileDown, Pencil, Star, StickyNote, Trash2, Truck, Plus, CreditCard, Search, X, ChevronLeft, ChevronRight, MoreHorizontal, SlidersHorizontal, MessageCircle, Printer } from 'lucide-react'
import { api, apiErrorMessage } from '../lib/api'
import { Button, Card, EmptyState, Input, Modal, PageHeader, Select, StatusBadge } from '../components/ui'
import { ActionSheet } from '../components/ActionSheet'
import { useAuth } from '../context/AuthContext'
import { PartsFinderButton } from '../components/PartsFinder'
import { useNetwork } from '../context/NetworkContext'
import { WhatsAppSendButton, WhatsAppSendModal } from '../components/WhatsAppSend'
import { printInvoicePdf } from '../lib/printPdf'
import { DeliveryNoteModal } from '../components/DeliveryNoteModal'

/** A delivery note needs the customer's name plus an address or phone number. */
const emptyFilters = { status: '', type: '', store_id: '', from: '', to: '', starred: '' }

/** Star toggle: filled amber when the invoice is starred. */
function StarButton({ starred, disabled, onToggle, className = '' }) {
  return (
    <button
      type="button"
      onClick={onToggle}
      disabled={disabled}
      aria-pressed={starred}
      aria-label={starred ? 'Remove star' : 'Star this invoice'}
      title={starred ? 'Remove star' : 'Star this invoice'}
      className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg transition hover:bg-[var(--paper)] disabled:cursor-default disabled:hover:bg-transparent ${starred ? 'text-[#d99a1e]' : 'text-[var(--muted)] opacity-60 hover:opacity-100'} ${className}`}
    >
      <Star className="h-[18px] w-[18px]" fill={starred ? 'currentColor' : 'none'} strokeWidth={2} />
    </button>
  )
}

function StarredFilter({ value, onChange }) {
  return (
    <button
      type="button"
      onClick={() => onChange(value ? '' : '1')}
      aria-pressed={Boolean(value)}
      className={`inline-flex h-[38px] items-center gap-2 rounded-lg border px-3 text-sm font-semibold transition ${value ? 'border-[#d99a1e] bg-[#d99a1e]/10 text-[#b57d10]' : 'border-[var(--line)] bg-[var(--surface)] text-[var(--ink)] hover:bg-[var(--paper)]'}`}
    >
      <Star className="h-4 w-4" fill={value ? 'currentColor' : 'none'} /> Starred only
    </button>
  )
}

function RemarkModal({ invoice, busy, error, onSave, onClose }) {
  const [text, setText] = useState(invoice.remark || '')
  return (
    <Modal title={`Remark · ${invoice.invoice_no}`} onClose={onClose}>
      <form
        onSubmit={(e) => {
          e.preventDefault()
          onSave(text.trim())
        }}
        className="flex flex-col gap-4"
      >
        <label className="flex flex-col gap-1 text-sm">
          <span className="font-medium text-[var(--ink)]">Remark</span>
          <textarea
            autoFocus
            rows={3}
            maxLength={500}
            value={text}
            onChange={(e) => setText(e.target.value)}
            placeholder="e.g. Customer will collect on Monday"
            className="w-full rounded-lg border border-[var(--line)] bg-[var(--paper)] px-3 py-2 text-[var(--ink)] outline-none focus:border-[var(--accent)]"
          />
          <span className="text-right text-xs text-[var(--muted)]">{text.length}/500 · shown in the invoice list, not on the bill</span>
        </label>
        {error && <p className="text-sm text-[var(--critical)]">{error}</p>}
        <div className="flex justify-end gap-2">
          {invoice.remark && <Button type="button" variant="secondary" className="mr-auto" onClick={() => onSave('')}>Remove</Button>}
          <Button type="button" variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save remark'}</Button>
        </div>
      </form>
    </Modal>
  )
}

export function InvoicesPage() {
  const { can, user, hasRole } = useAuth()
  const { queue } = useNetwork()
  const location = useLocation()
  const isAdmin = hasRole ? hasRole('Admin') : Boolean(user?.roles?.includes('Admin'))
  const queryClient = useQueryClient()
  const [search, setSearch] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [filters, setFilters] = useState(emptyFilters)
  const [page, setPage] = useState(1)
  const [downloadingId, setDownloadingId] = useState(null)
  const [filtersOpen, setFiltersOpen] = useState(false)
  const [actionsFor, setActionsFor] = useState(null)
  const [whatsappFor, setWhatsappFor] = useState(null)
  const [deliveryFor, setDeliveryFor] = useState(null)
  const [remarkFor, setRemarkFor] = useState(null)
  const [remarkError, setRemarkError] = useState('')

  useEffect(() => {
    const t = setTimeout(() => {
      setDebouncedSearch(search.trim())
      setPage(1)
    }, 300)
    return () => clearTimeout(t)
  }, [search])

  function setFilter(key, value) {
    setFilters((f) => ({ ...f, [key]: value }))
    setPage(1)
  }

  const hasFilters = search || Object.values(filters).some(Boolean)
  const activeFilters = Object.values(filters).filter(Boolean).length
  function clearFilters() {
    setSearch('')
    setDebouncedSearch('')
    setFilters(emptyFilters)
    setPage(1)
  }

  const storesQuery = useQuery({
    queryKey: ['stores', 'all'],
    queryFn: () => api.get('/stores', { params: { all: true } }).then((r) => r.data),
  })
  const stores = storesQuery.data?.data ?? []

  const invoicesQuery = useQuery({
    queryKey: ['invoices', debouncedSearch, filters, page],
    queryFn: () =>
      api
        .get('/invoices', {
          params: {
            page,
            search: debouncedSearch || undefined,
            status: filters.status || undefined,
            type: filters.type || undefined,
            store_id: filters.store_id || undefined,
            from: filters.from || undefined,
            to: filters.to || undefined,
            starred: filters.starred || undefined,
          },
        })
        .then((r) => r.data),
    placeholderData: (prev) => prev,
  })
  const meta = invoicesQuery.data
  const canFlag = can('create_invoice')

  // Star / remark: shown at once, then saved; a failed save puts the list back.
  const flagMutation = useMutation({
    mutationFn: ({ id, ...changes }) => api.patch(`/invoices/${id}/flag`, changes).then((r) => r.data),
    onMutate: async ({ id, ...changes }) => {
      const key = ['invoices', debouncedSearch, filters, page]
      await queryClient.cancelQueries({ queryKey: key })
      const previous = queryClient.getQueryData(key)
      queryClient.setQueryData(key, (old) => old && { ...old, data: old.data.map((inv) => (inv.id === id ? { ...inv, ...changes } : inv)) })
      return { key, previous }
    },
    onError: (err, _vars, ctx) => {
      if (ctx?.previous) queryClient.setQueryData(ctx.key, ctx.previous)
      setRemarkError(apiErrorMessage(err, 'Could not save.'))
      if (!remarkFor) alert(apiErrorMessage(err, 'Could not save the star.'))
    },
    onSuccess: () => setRemarkFor(null),
    onSettled: () => queryClient.invalidateQueries({ queryKey: ['invoices'] }),
  })
  const toggleStar = (inv) => flagMutation.mutate({ id: inv.id, is_starred: !inv.is_starred })
  const openRemark = (inv) => {
    setRemarkError('')
    setRemarkFor(inv)
  }

  const voidMutation = useMutation({
    mutationFn: (id) => api.post(`/invoices/${id}/void`),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['invoices'] })
    },
  })

  const deleteMutation = useMutation({
    mutationFn: (id) => api.delete(`/invoices/${id}`),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['invoices'] }),
    onError: (err) => alert(apiErrorMessage(err, 'Could not delete the invoice.')),
  })

  const invoices = invoicesQuery.data?.data ?? []

  // type: 'normal' bill or 'vat' tax invoice
  async function openPdf(inv, type = 'normal') {
    setDownloadingId(`${inv.id}-${type}`)
    try {
      const response = await api.get(`/invoices/${inv.id}/${type === 'delivery' ? 'delivery-note' : 'pdf'}`, {
        params: { type: type === 'vat' ? 'vat' : undefined },
        responseType: 'blob',
      })
      const file = new Blob([response.data], { type: 'application/pdf' })
      const url = URL.createObjectURL(file)
      window.open(url, '_blank')
    } finally {
      setDownloadingId(null)
    }
  }

  async function printBill(inv, type = 'normal') {
    setDownloadingId(`${inv.id}-print-${type}`)
    try {
      const suffix = type === 'vat' ? '-VAT' : type === 'delivery' ? '-delivery-note' : ''
      await printInvoicePdf(inv.id, type, `${inv.invoice_no}${suffix}.pdf`.replace(/[\\/]/g, '-'))
    } catch {
      window.alert('Could not prepare the bill for printing. Please try again.')
    } finally {
      setDownloadingId(null)
    }
  }

  function handleDelete(inv) {
    if (window.confirm(`Permanently delete ${inv.invoice_no}? This cannot be undone.\n\nIts stock is put back, its payments are removed and any unpaid balance comes off the customer's account.`)) {
      deleteMutation.mutate(inv.id)
    }
  }

  function handleVoid(inv) {
    if (window.confirm(`Are you sure you want to void invoice ${inv.invoice_no}? Stock will be restored.`)) {
      voidMutation.mutate(inv.id)
    }
  }

  return (
    <div>
      <PageHeader
        title="Invoices"
        description="Create sales, track payments and dues."
        actions={
          can('create_invoice') && (
            <div className="flex flex-wrap items-center gap-2">
              <PartsFinderButton />
              <Link
                to="/invoices/new?type=credit"
                className="inline-flex items-center justify-center gap-2 rounded-xl border border-[var(--accent)] px-4 py-2.5 text-sm font-bold text-[var(--accent)] hover:bg-[var(--accent-soft)] transition"
              >
                <CreditCard className="h-4 w-4" />
                <span>Create Credit Bill</span>
              </Link>
              <Link
                to="/invoices/new"
                className="inline-flex items-center justify-center gap-2 rounded-xl bg-[var(--accent)] px-4 py-2.5 text-sm font-bold text-white hover:opacity-90 transition shadow-md"
              >
                <Plus className="h-4 w-4" />
                <span>New Sales Invoice</span>
              </Link>
            </div>
          )
        }
      />

      {location.state?.savedOffline && (
        <div className="mb-4 rounded-xl border border-[var(--warning)] bg-[var(--warning-soft)] px-4 py-3 text-sm font-semibold text-[var(--warning)]">
          Bill saved on this device (offline). It gets its invoice number and appears in this list once you switch back to online mode.
        </div>
      )}
      {queue.length > 0 && (
        <Card className="mb-4 p-4">
          <p className="mb-2 text-sm font-bold text-[var(--ink)]">
            Unsynced bills on this device ({queue.length})
            <span className="ml-2 text-xs font-normal text-[var(--muted)]">Uploaded automatically when you switch to online mode</span>
          </p>
          <ul className="divide-y divide-[var(--line)] text-xs">
            {queue.map((bill) => (
              <li key={bill.clientRef} className="flex flex-wrap items-center justify-between gap-2 py-2">
                <span className="font-semibold text-[var(--ink)]">
                  {bill.payload.is_credit ? 'Credit bill' : 'Sales invoice'} · {bill.payload.customer_name || 'Walk-in'}
                </span>
                <span className="text-[var(--muted)]">{new Date(bill.savedAt).toLocaleString('en-GB', { timeZone: 'Asia/Colombo' })}</span>
                {bill.error ? (
                  <span className="font-semibold text-[var(--critical)]">Upload failed: {bill.error}</span>
                ) : (
                  <span className="rounded-full bg-[var(--warning-soft)] px-2 py-0.5 font-bold text-[var(--warning)]">Waiting to upload</span>
                )}
              </li>
            ))}
          </ul>
        </Card>
      )}

      <div className="mb-4 flex flex-wrap items-end gap-3">
        <div className="relative min-w-0 flex-1 sm:w-80 sm:flex-none">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--muted)]" />
          <input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search invoice no, customer, vehicle no, part no or item…"
            className="w-full rounded-lg border border-[var(--line)] bg-[var(--surface)] py-2 pl-9 pr-3 text-sm text-[var(--ink)] outline-none focus:border-[var(--accent)]"
          />
        </div>
        <button
          type="button"
          onClick={() => setFiltersOpen(true)}
          className="relative inline-flex h-[38px] items-center gap-2 rounded-lg border border-[var(--line)] bg-[var(--surface)] px-3 text-sm font-semibold text-[var(--ink)] sm:hidden"
          aria-label="Filters"
        >
          <SlidersHorizontal className="h-4 w-4" /> Filters
          {activeFilters > 0 && <span className="rounded-full bg-[var(--accent)] px-1.5 text-[11px] font-bold text-white">{activeFilters}</span>}
        </button>
        <div className="hidden flex-wrap items-end gap-3 sm:flex">
        <div className="w-36">
          <Select value={filters.status} onChange={(e) => setFilter('status', e.target.value)}>
            <option value="">All statuses</option>
            <option value="due">Due</option>
            <option value="partial">Partial</option>
            <option value="paid">Paid</option>
            <option value="cancelled">Cancelled</option>
          </Select>
        </div>
        <div className="w-40">
          <Select value={filters.type} onChange={(e) => setFilter('type', e.target.value)}>
            <option value="">All bill types</option>
            <option value="regular">Sales invoices</option>
            <option value="credit">Credit bills</option>
          </Select>
        </div>
        <div className="min-w-[9rem] flex-1 sm:w-44 sm:flex-none">
          <Select value={filters.store_id} onChange={(e) => setFilter('store_id', e.target.value)}>
            <option value="">All stores</option>
            {stores.map((s) => (
              <option key={s.id} value={s.id}>{s.name} ({s.code})</option>
            ))}
          </Select>
        </div>
        <div className="flex items-end gap-2">
          <div className="w-36">
            <Input type="date" aria-label="From date" title="From date" value={filters.from} onChange={(e) => setFilter('from', e.target.value)} />
          </div>
          <span className="pb-2 text-xs text-[var(--muted)]">to</span>
          <div className="w-36">
            <Input type="date" aria-label="To date" title="To date" value={filters.to} min={filters.from || undefined} onChange={(e) => setFilter('to', e.target.value)} />
          </div>
        </div>
        <StarredFilter value={filters.starred} onChange={(v) => setFilter('starred', v)} />
        </div>
        {hasFilters && (
          <button
            type="button"
            onClick={clearFilters}
            className="inline-flex items-center gap-1 pb-2 text-xs font-semibold text-[var(--muted)] hover:text-[var(--ink)]"
          >
            <X className="h-3.5 w-3.5" /> Clear filters
          </button>
        )}
      </div>
      {filtersOpen && (
        <Modal title="Filters" onClose={() => setFiltersOpen(false)}>
          <div className="space-y-3 [&>div]:w-full [&>div]:flex-none">
        <div className="w-full">
          <Select value={filters.status} onChange={(e) => setFilter('status', e.target.value)}>
            <option value="">All statuses</option>
            <option value="due">Due</option>
            <option value="partial">Partial</option>
            <option value="paid">Paid</option>
            <option value="cancelled">Cancelled</option>
          </Select>
        </div>
        <div className="w-full">
          <Select value={filters.type} onChange={(e) => setFilter('type', e.target.value)}>
            <option value="">All bill types</option>
            <option value="regular">Sales invoices</option>
            <option value="credit">Credit bills</option>
          </Select>
        </div>
        <div className="w-full">
          <Select value={filters.store_id} onChange={(e) => setFilter('store_id', e.target.value)}>
            <option value="">All stores</option>
            {stores.map((s) => (
              <option key={s.id} value={s.id}>{s.name} ({s.code})</option>
            ))}
          </Select>
        </div>
        <div className="grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-end gap-2">
          <div className="w-full">
            <Input type="date" aria-label="From date" title="From date" value={filters.from} onChange={(e) => setFilter('from', e.target.value)} />
          </div>
          <span className="pb-2 text-xs text-[var(--muted)]">to</span>
          <div className="w-full">
            <Input type="date" aria-label="To date" title="To date" value={filters.to} min={filters.from || undefined} onChange={(e) => setFilter('to', e.target.value)} />
          </div>
        </div>
        <StarredFilter value={filters.starred} onChange={(v) => setFilter('starred', v)} />
          </div>
          <div className="mt-5 flex gap-2">
            <Button variant="secondary" className="flex-1 py-3" onClick={() => { clearFilters(); setFiltersOpen(false) }}>Clear</Button>
            <Button className="flex-1 py-3" onClick={() => setFiltersOpen(false)}>Show invoices</Button>
          </div>
        </Modal>
      )}

      <Card className="overflow-x-auto">
        {invoicesQuery.isLoading ? (
          <p className="p-6 text-sm text-[var(--muted)]">Loading invoices…</p>
        ) : invoices.length === 0 ? (
          <EmptyState message={hasFilters ? "No invoices match your search or filters." : "No invoices found."} />
        ) : (
          <>
          <ul className="divide-y divide-[var(--line)] md:hidden">
            {invoices.map((inv) => (
              <li key={inv.id} className="flex items-stretch">
                <div className="flex w-11 shrink-0 items-start justify-center pt-2.5">
                  <StarButton starred={inv.is_starred} disabled={!canFlag} onToggle={() => toggleStar(inv)} />
                </div>
                <Link to={`/invoices/${inv.id}`} className="min-w-0 flex-1 py-3.5 pr-4 active:bg-[var(--paper)]">
                  <div className="flex items-center gap-2">
                    <span className="truncate font-mono text-[13px] font-extrabold text-[var(--ink)]">{inv.invoice_no}</span>
                    {inv.is_credit && <span className="rounded-full bg-[var(--warning-soft)] px-2 py-0.5 text-[10px] font-bold uppercase text-[var(--warning)]">Credit</span>}
                    <span className="ml-auto shrink-0"><StatusBadge status={inv.status} /></span>
                  </div>
                  <div className="mt-1 flex items-baseline justify-between gap-3">
                    <span className="truncate text-sm font-semibold text-[var(--ink)]">{inv.customer_name || inv.customer?.name || 'Walk-in Customer'}</span>
                    <span className="shrink-0 text-[15px] font-bold tabular-nums text-[var(--ink)]">{Number(inv.total).toLocaleString('en-US', { minimumFractionDigits: 2 })}</span>
                  </div>
                  <div className="mt-0.5 flex items-baseline justify-between gap-3 text-xs text-[var(--muted)]">
                    <span className="truncate">{new Date(inv.created_at).toLocaleDateString()}{(inv.customer_phone || inv.customer?.phone) ? ` · ${inv.customer_phone || inv.customer?.phone}` : ''}</span>
                    {Number(inv.due_amount) > 0 && <span className="shrink-0 font-semibold tabular-nums text-[var(--critical)]">Due {Number(inv.due_amount).toLocaleString('en-US', { minimumFractionDigits: 2 })}</span>}
                  </div>
                  {inv.remark && (
                    <p className="mt-1.5 flex items-start gap-1.5 rounded-md bg-[var(--paper)] px-2 py-1 text-xs text-[var(--ink)]">
                      <StickyNote className="mt-px h-3.5 w-3.5 shrink-0 text-[var(--muted)]" />
                      <span className="line-clamp-2">{inv.remark}</span>
                    </p>
                  )}
                </Link>
                <button
                  type="button"
                  onClick={() => setActionsFor(inv)}
                  className="flex w-12 shrink-0 items-center justify-center border-l border-[var(--line)] text-[var(--muted)] active:bg-[var(--paper)]"
                  aria-label={`Actions for ${inv.invoice_no}`}
                >
                  <MoreHorizontal className="h-5 w-5" />
                </button>
              </li>
            ))}
          </ul>
          <table className="hidden w-full text-sm md:table">
            <thead>
              <tr className="border-b border-[var(--line)] text-left text-xs uppercase tracking-wide text-[var(--muted)]">
                <th className="w-12 py-3 pl-3"><span className="sr-only">Starred</span><Star className="mx-auto h-3.5 w-3.5" /></th>
                <th className="px-4 py-3">Invoice No</th>
                <th className="px-4 py-3">Customer</th>
                <th className="px-4 py-3">Date</th>
                <th className="px-4 py-3 text-right">Total (LKR)</th>
                <th className="px-4 py-3 text-right">Due (LKR)</th>
                <th className="px-4 py-3">Status</th>
                <th className="px-4 py-3">Remark</th>
                <th className="px-4 py-3 text-center">Actions</th>
              </tr>
            </thead>
            <tbody>
              {invoices.map((inv) => (
                <tr key={inv.id} className="border-b border-[var(--line)] last:border-0 hover:bg-[var(--paper)] transition">
                  <td className="py-3 pl-3 text-center">
                    <StarButton starred={inv.is_starred} disabled={!canFlag} onToggle={() => toggleStar(inv)} />
                  </td>
                  <td className="px-4 py-3">
                    <span className="inline-block rounded-lg border border-[var(--line)] bg-[var(--paper)] px-2.5 py-1 font-mono text-xs font-extrabold text-[var(--ink)] shadow-2xs">
                      {inv.invoice_no}
                    </span>
                    {inv.is_credit && (
                      <span className="mt-1 block w-fit rounded-full bg-[var(--warning-soft)] px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider text-[var(--warning)]">
                        Credit
                      </span>
                    )}
                  </td>
                  <td className="px-4 py-3 font-semibold text-[var(--ink)]">
                    {inv.customer_name || inv.customer?.name || 'Walk-in Customer'}
                    {(inv.customer_phone || inv.customer?.phone) && (
                      <span className="block text-xs font-normal text-[var(--muted)]">📞 {inv.customer_phone || inv.customer?.phone}</span>
                    )}
                  </td>
                  <td className="px-4 py-3 text-[var(--muted)]">{new Date(inv.created_at).toLocaleDateString()}</td>
                  <td className="px-4 py-3 text-right tabular-nums font-bold text-[var(--ink)]">
                    {Number(inv.total).toLocaleString('en-US', { minimumFractionDigits: 2 })}
                  </td>
                  <td className="px-4 py-3 text-right tabular-nums font-bold text-[var(--critical)]">
                    {Number(inv.due_amount).toLocaleString('en-US', { minimumFractionDigits: 2 })}
                  </td>
                  <td className="px-4 py-3">
                    <StatusBadge status={inv.status} />
                  </td>
                  <td className="max-w-[14rem] px-4 py-3">
                    {inv.remark ? (
                      <button
                        type="button"
                        disabled={!canFlag}
                        onClick={() => openRemark(inv)}
                        title={inv.remark}
                        className="block w-full rounded-md px-1.5 py-1 text-left text-xs text-[var(--ink)] hover:bg-[var(--surface)] disabled:cursor-default"
                      >
                        <span className="line-clamp-2">{inv.remark}</span>
                      </button>
                    ) : canFlag ? (
                      <button
                        type="button"
                        onClick={() => openRemark(inv)}
                        className="inline-flex items-center gap-1 rounded-md px-1.5 py-1 text-xs font-semibold text-[var(--muted)] hover:bg-[var(--surface)] hover:text-[var(--ink)]"
                      >
                        <Plus className="h-3.5 w-3.5" /> Add
                      </button>
                    ) : (
                      <span className="text-xs text-[var(--muted)]">—</span>
                    )}
                  </td>
                  <td className="px-4 py-3">
                    <div className="flex items-center justify-center gap-1.5">
                      <Link
                        to={`/invoices/${inv.id}`}
                        className="flex items-center gap-1 rounded-lg border border-[var(--line)] bg-[var(--surface)] px-2.5 py-1 text-xs font-bold text-[var(--ink)] hover:bg-[var(--paper)] transition shadow-2xs"
                        title="View invoice details"
                      >
                        <Eye className="h-3.5 w-3.5 text-[var(--accent)]" />
                        <span>View</span>
                      </Link>

                      <button
                        onClick={() => printBill(inv)}
                        disabled={downloadingId === `${inv.id}-print-normal`}
                        className="flex items-center gap-1 rounded-lg border border-[var(--line)] bg-[var(--surface)] px-2.5 py-1 text-xs font-bold text-[var(--ink)] hover:bg-[var(--paper)] transition shadow-2xs disabled:opacity-50"
                        title="Print bill"
                        aria-label={`Print ${inv.invoice_no}`}
                      >
                        <Printer className="h-3.5 w-3.5 text-[var(--accent)]" />
                        <span>{downloadingId === `${inv.id}-print-normal` ? '…' : 'Print'}</span>
                      </button>

                      <button
                        onClick={() => openPdf(inv)}
                        disabled={downloadingId === `${inv.id}-normal`}
                        className="flex items-center gap-1 rounded-lg border border-[var(--line)] bg-[var(--surface)] px-2.5 py-1 text-xs font-bold text-[var(--accent-2)] hover:bg-[var(--accent-soft)] transition shadow-2xs disabled:opacity-50"
                        title="Download bill (PDF)"
                      >
                        <FileDown className="h-3.5 w-3.5" />
                        <span>{downloadingId === `${inv.id}-normal` ? '…' : 'PDF'}</span>
                      </button>

                      <WhatsAppSendButton invoice={inv} compact />

                      <button
                        type="button"
                        onClick={() => setActionsFor(inv)}
                        className="flex items-center rounded-lg border border-[var(--line)] bg-[var(--surface)] px-2 py-1 text-[var(--muted)] hover:bg-[var(--paper)] hover:text-[var(--ink)] transition shadow-2xs"
                        title="More: delivery note, VAT bill, edit, void, delete"
                        aria-label={`More actions for ${inv.invoice_no}`}
                      >
                        <MoreHorizontal className="h-4 w-4" />
                      </button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          </>
        )}
        {meta && meta.total > 0 && (
          <div className="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--line)] px-4 py-3 text-xs text-[var(--muted)]">
            <span>
              Showing <strong className="text-[var(--ink)]">{meta.from}–{meta.to}</strong> of{' '}
              <strong className="text-[var(--ink)]">{meta.total}</strong> {meta.total === 1 ? 'invoice' : 'invoices'}
            </span>
            {meta.last_page > 1 && (
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  disabled={page <= 1}
                  onClick={() => setPage((p) => p - 1)}
                  className="inline-flex items-center gap-1 rounded-lg border border-[var(--line)] px-2.5 py-1.5 font-semibold text-[var(--ink)] hover:bg-[var(--paper)] disabled:opacity-40"
                >
                  <ChevronLeft className="h-3.5 w-3.5" /> Prev
                </button>
                <span>
                  Page {meta.current_page} of {meta.last_page}
                </span>
                <button
                  type="button"
                  disabled={page >= meta.last_page}
                  onClick={() => setPage((p) => p + 1)}
                  className="inline-flex items-center gap-1 rounded-lg border border-[var(--line)] px-2.5 py-1.5 font-semibold text-[var(--ink)] hover:bg-[var(--paper)] disabled:opacity-40"
                >
                  Next <ChevronRight className="h-3.5 w-3.5" />
                </button>
              </div>
            )}
          </div>
        )}
      </Card>

      {actionsFor && (
        <ActionSheet
          title={actionsFor.invoice_no}
          subtitle={`${actionsFor.customer_name || actionsFor.customer?.name || 'Walk-in Customer'} · LKR ${Number(actionsFor.total).toLocaleString('en-US', { minimumFractionDigits: 2 })}`}
          onClose={() => setActionsFor(null)}
          actions={[
            { label: 'View invoice', icon: Eye, to: `/invoices/${actionsFor.id}` },
            { label: 'Print bill', icon: Printer, onClick: () => printBill(actionsFor) },
            { label: 'Bill PDF', icon: FileDown, onClick: () => openPdf(actionsFor) },
            actionsFor.status !== 'cancelled' && { label: 'Send on WhatsApp', icon: MessageCircle, color: '#1fa855', onClick: () => setWhatsappFor(actionsFor) },
            can('create_invoice') && { label: 'Delivery note', hint: 'Check or edit the details, then open or print', icon: Truck, onClick: () => setDeliveryFor(actionsFor) },
            (actionsFor.customer_tin || actionsFor.customer?.tin) && { label: 'VAT bill', icon: FileDown, onClick: () => openPdf(actionsFor, 'vat') },
            (actionsFor.customer_tin || actionsFor.customer?.tin) && { label: 'Print VAT bill', icon: Printer, onClick: () => printBill(actionsFor, 'vat') },
            canFlag && { label: actionsFor.is_starred ? 'Remove star' : 'Star invoice', icon: Star, onClick: () => toggleStar(actionsFor) },
            canFlag && { label: actionsFor.remark ? 'Edit remark' : 'Add remark', icon: StickyNote, onClick: () => openRemark(actionsFor) },
            { label: 'Edit invoice', icon: Pencil, to: `/invoices/${actionsFor.id}/edit` },
            actionsFor.status !== 'cancelled' && can('void_invoice') && { label: 'Void invoice', hint: 'Cancels it and restores stock', icon: Ban, danger: true, onClick: () => handleVoid(actionsFor) },
            isAdmin && { label: 'Delete invoice', hint: 'Admin only, cannot be undone', icon: Trash2, danger: true, onClick: () => handleDelete(actionsFor) },
          ]}
        />
      )}
      {deliveryFor && <DeliveryNoteModal invoice={deliveryFor} onClose={() => setDeliveryFor(null)} />}
      {whatsappFor && <WhatsAppSendModal invoice={whatsappFor} onClose={() => setWhatsappFor(null)} />}
      {remarkFor && (
        <RemarkModal
          invoice={remarkFor}
          busy={flagMutation.isPending}
          error={remarkError}
          onSave={(remark) => {
            setRemarkError('')
            flagMutation.mutate({ id: remarkFor.id, remark })
          }}
          onClose={() => setRemarkFor(null)}
        />
      )}
    </div>
  )
}
