import { useEffect, useRef, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { QRCodeSVG } from 'qrcode.react'
import clsx from 'clsx'
import { Download, Edit, Minus, PackagePlus, Plus, Printer, QrCode, Search } from 'lucide-react'
import { api, apiErrorMessage } from '../lib/api'
import { printWritten } from '../lib/printWindow'
import { useAuth } from '../context/AuthContext'
import { Button, Card, EmptyState, Input, Modal, PageHeader, Select } from '../components/ui'
import { QrScanBar } from '../components/QrScanner'
import { confirmDialog } from '../lib/dialog'

/** The label links straight to this page, so a phone's own camera app opens the right item. */
export function stockInLink(code) {
  return `${window.location.origin}/stock-in?code=${encodeURIComponent(code)}`
}

function codeFromScan(text) {
  const match = /[?&]code=([^&#\s]+)/.exec(String(text ?? ''))
  return match ? decodeURIComponent(match[1]).trim() : String(text ?? '').trim()
}

const esc = (t) => String(t ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c])

/** A4 sheet of labels, 4 across. `win` is opened in the click handler so pop-up blockers allow it. */
function printLabels(items, win) {
  const cells = items
    .map((i) => {
      const svg = renderToStaticMarkup(<QRCodeSVG value={stockInLink(i.code)} size={256} level="M" marginSize={0} />)
      return `<div class="cell">${svg}<div class="code">${esc(i.code)}</div><div class="name">${esc(i.name)}</div>${i.location ? `<div class="loc">${esc(i.location)}</div>` : ''}</div>`
    })
    .join('')
  win.document.open()
  win.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>Stock In labels (${items.length})</title><style>
    @page { size: A4; margin: 8mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: Arial, sans-serif; }
    .grid { display: grid; grid-template-columns: repeat(4, 1fr); }
    .cell { border: 0.2mm dashed #bbb; padding: 3mm; text-align: center; break-inside: avoid; height: 56mm; display: flex; flex-direction: column; align-items: center; justify-content: center; overflow: hidden; }
    .cell svg { width: 32mm; height: 32mm; }
    .code { font-family: monospace; font-weight: bold; font-size: 10pt; margin-top: 2mm; }
    .name { font-size: 8pt; line-height: 1.15; max-height: 2.3em; overflow: hidden; margin-top: 1mm; }
    .loc { font-size: 7pt; color: #444; margin-top: 0.5mm; }
    .hint { font-size: 6pt; color: #666; margin-top: 1mm; }
  </style></head><body><div class="grid">${cells}</div></body></html>`)
  printWritten(win)
}

function Tabs({ tab, setTab, tabs }) {
  return (
    <div className="mb-5 flex gap-1 overflow-x-auto border-b border-[var(--line)]">
      {tabs.map(([key, label]) => (
        <button
          key={key}
          type="button"
          onClick={() => setTab(key)}
          className={clsx(
            '-mb-px whitespace-nowrap border-b-2 px-4 py-2.5 text-sm font-semibold transition',
            tab === key ? 'border-[var(--accent)] text-[var(--accent)]' : 'border-transparent text-[var(--muted)] hover:text-[var(--ink)]'
          )}
        >
          {label}
        </button>
      ))}
    </div>
  )
}

function when(value) {
  return new Date(value).toLocaleString(undefined, { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' })
}

function Qty({ value }) {
  return <span className={clsx('font-bold tabular-nums', value < 0 ? 'text-[var(--critical)]' : 'text-[var(--success)]')}>{value > 0 ? `+${value}` : value}</span>
}

/* ---------------- Record a stock-in ---------------- */

function StockInSheet({ item, onClose, onDone }) {
  const { can } = useAuth()
  const [qty, setQty] = useState('')
  const [note, setNote] = useState('')
  const [correction, setCorrection] = useState(false)
  const [error, setError] = useState('')
  const qtyRef = useRef(null)

  useEffect(() => qtyRef.current?.focus(), [])

  const save = useMutation({
    mutationFn: () => api.post(`/stock-in/items/${item.id}/entries`, { quantity: (correction ? -1 : 1) * Number(qty), note: note || null }).then((r) => r.data),
    onSuccess: onDone,
    onError: (err) => setError(apiErrorMessage(err, 'Could not save. Try again.')),
  })

  const step = (d) => setQty((q) => String(Math.max(1, (Number(q) || 0) + d)))
  const n = Number(qty) || 0

  return (
    <Modal title={correction ? 'Correct stock' : 'Stock in'} onClose={onClose}>
      <form
        onSubmit={(e) => {
          e.preventDefault()
          setError('')
          if (n < 1) return setError('Enter how many.')
          save.mutate()
        }}
        className="flex flex-col gap-4"
      >
        <div className="rounded-xl border border-[var(--line)] bg-[var(--paper)] p-3">
          <p className="text-base font-bold text-[var(--ink)]">{item.name}</p>
          <p className="text-xs text-[var(--muted)]">
            <span className="font-mono">{item.code}</span>
            {item.location && ` · ${item.location}`}
          </p>
          <p className="mt-1 text-sm">
            In stock now: <strong>{item.quantity}</strong> {item.unit}
          </p>
          {!item.is_active && <p className="mt-1 text-xs font-semibold text-[var(--critical)]">This item is switched off.</p>}
        </div>

        <div>
          <span className="text-sm font-medium text-[var(--ink)]">{correction ? `How many to take away (${item.unit})` : `How many came in (${item.unit})`}</span>
          <div className="mt-1 flex items-stretch gap-2">
            <button type="button" onClick={() => step(-1)} aria-label="One less" className="flex w-14 items-center justify-center rounded-lg border border-[var(--line)] text-[var(--ink)] hover:bg-[var(--paper)]">
              <Minus className="h-5 w-5" />
            </button>
            <input
              ref={qtyRef}
              value={qty}
              onChange={(e) => setQty(e.target.value.replace(/\D/g, '').slice(0, 7))}
              inputMode="numeric"
              placeholder="0"
              aria-label="Quantity"
              className="w-full min-w-0 rounded-lg border border-[var(--line)] bg-[var(--paper)] px-3 py-3 text-center text-2xl font-bold text-[var(--ink)] outline-none focus:border-[var(--accent)]"
            />
            <button type="button" onClick={() => step(1)} aria-label="One more" className="flex w-14 items-center justify-center rounded-lg border border-[var(--line)] text-[var(--ink)] hover:bg-[var(--paper)]">
              <Plus className="h-5 w-5" />
            </button>
          </div>
          {n > 0 && (
            <p className="mt-1.5 text-xs text-[var(--muted)]">
              Stock after saving: <strong className="text-[var(--ink)]">{item.quantity + (correction ? -n : n)}</strong> {item.unit}
            </p>
          )}
        </div>

        <Input label={correction ? 'Reason (required)' : 'Note (optional)'} value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} placeholder={correction ? 'e.g. Miscounted on 18 Dec' : 'e.g. Supplier, delivery note no'} />

        {can('manage_stock_in') && (
          <label className="flex items-center gap-2 text-sm text-[var(--muted)]">
            <input type="checkbox" checked={correction} onChange={(e) => setCorrection(e.target.checked)} className="h-4 w-4 accent-[var(--accent)]" />
            This is a correction (take stock away)
          </label>
        )}

        {error && <p className="text-sm font-medium text-[var(--critical)]">{error}</p>}
        <Button type="submit" disabled={save.isPending} className="w-full py-3 text-base" variant={correction ? 'danger' : 'primary'}>
          {save.isPending ? 'Saving…' : n === 0 ? (correction ? 'Take away' : 'Add to stock') : correction ? `Take away ${n} ${item.unit}` : `Add ${n} ${item.unit} to stock`}
        </Button>
      </form>
    </Modal>
  )
}

function RecordTab() {
  const { can } = useAuth()
  const queryClient = useQueryClient()
  const [params, setParams] = useSearchParams()
  const [search, setSearch] = useState('')
  const [selected, setSelected] = useState(null)
  const [message, setMessage] = useState(null)

  const items = useQuery({
    queryKey: ['stock-in-items', 'record', search],
    queryFn: () => api.get('/stock-in/items', { params: { search: search || undefined, per_page: 20 } }).then((r) => r.data),
  })
  const recent = useQuery({
    queryKey: ['stock-in-entries', 'recent'],
    queryFn: () => api.get('/stock-in/entries', { params: { per_page: 10, mine: can('manage_stock_in') ? undefined : 1 } }).then((r) => r.data),
  })

  async function open(text) {
    const code = codeFromScan(text)
    if (!code) return
    try {
      const { data } = await api.get('/stock-in/items/lookup', { params: { code } })
      setMessage(null)
      setSelected(data)
    } catch (err) {
      setMessage({ ok: false, text: apiErrorMessage(err, `No item with the code ${code}.`) })
    }
  }

  // Opened from a label scanned with the phone's camera app
  const linked = params.get('code')
  useEffect(() => {
    if (!linked) return
    open(linked)
    setParams({}, { replace: true })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [linked])

  function done(entry) {
    setSelected(null)
    setMessage({ ok: true, text: `${entry.quantity > 0 ? 'Added' : 'Took away'} ${Math.abs(entry.quantity)} ${entry.item.unit} · ${entry.item.name}. Now ${entry.balance_after} in stock.` })
    queryClient.invalidateQueries({ queryKey: ['stock-in-items'] })
    queryClient.invalidateQueries({ queryKey: ['stock-in-entries'] })
  }

  const list = items.data?.data ?? []

  return (
    <div className="grid gap-5 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
      <div className="flex flex-col gap-4">
        <QrScanBar onScan={open} message={message} placeholder="Scan a Stock In label, or type its code and press Enter…" />
        <Card className="p-4">
          <div className="relative mb-3">
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--muted)]" />
            <input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="No label? Search by name, code or location"
              className="w-full rounded-lg border border-[var(--line)] bg-[var(--paper)] py-2.5 pl-9 pr-3 text-sm text-[var(--ink)] outline-none focus:border-[var(--accent)]"
            />
          </div>
          {items.isLoading ? (
            <EmptyState message="Loading…" />
          ) : list.length === 0 ? (
            <EmptyState message={search ? 'No items match.' : can('manage_stock_in') ? 'No items yet. Add them in the Items tab.' : 'No items yet. Ask a manager to add them.'} />
          ) : (
            <ul className="divide-y divide-[var(--line)]">
              {list.map((i) => (
                <li key={i.id}>
                  <button type="button" onClick={() => setSelected(i)} className="flex w-full items-center gap-3 rounded-lg px-2 py-3 text-left transition hover:bg-[var(--paper)]">
                    <div className="min-w-0 flex-1">
                      <p className="truncate text-sm font-semibold text-[var(--ink)]">{i.name}</p>
                      <p className="truncate text-xs text-[var(--muted)]">
                        <span className="font-mono">{i.code}</span>
                        {i.location && ` · ${i.location}`}
                      </p>
                    </div>
                    <span className="shrink-0 text-right text-sm">
                      <strong className="tabular-nums">{i.quantity}</strong> <span className="text-xs text-[var(--muted)]">{i.unit}</span>
                    </span>
                    <PackagePlus className="h-5 w-5 shrink-0 text-[var(--accent)]" />
                  </button>
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>

      <Card className="h-fit p-4">
        <h2 className="mb-2 text-sm font-bold text-[var(--ink)]">{can('manage_stock_in') ? 'Latest stock-ins' : 'Your latest stock-ins'}</h2>
        {(recent.data?.data ?? []).length === 0 ? (
          <EmptyState message="Nothing recorded yet." />
        ) : (
          <ul className="divide-y divide-[var(--line)]">
            {recent.data.data.map((e) => (
              <li key={e.id} className="flex items-start justify-between gap-3 py-2.5 text-sm">
                <div className="min-w-0">
                  <p className="truncate font-medium text-[var(--ink)]">{e.item?.name}</p>
                  <p className="text-xs text-[var(--muted)]">
                    {when(e.created_at)}
                    {can('manage_stock_in') && e.user && ` · ${e.user.name}`}
                    {e.note && ` · ${e.note}`}
                  </p>
                </div>
                <span className="shrink-0 text-right">
                  <Qty value={e.quantity} />
                  <span className="block text-[11px] text-[var(--muted)]">now {e.balance_after}</span>
                </span>
              </li>
            ))}
          </ul>
        )}
      </Card>

      {selected && <StockInSheet item={selected} onClose={() => setSelected(null)} onDone={done} />}
    </div>
  )
}

/* ---------------- Items (managers) ---------------- */

const blank = { code: '', name: '', unit: 'pcs', location: '', notes: '', is_active: true }

function ItemForm({ item, onClose, onSaved }) {
  const [form, setForm] = useState(item ? { ...blank, ...item, location: item.location ?? '', notes: item.notes ?? '' } : blank)
  const [error, setError] = useState('')
  const save = useMutation({
    mutationFn: () => (item ? api.put(`/stock-in/items/${item.id}`, form) : api.post('/stock-in/items', form)).then((r) => r.data),
    onSuccess: onSaved,
    onError: (err) => setError(apiErrorMessage(err, 'Could not save the item.')),
  })
  const set = (k) => (e) => setForm({ ...form, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value })

  return (
    <Modal title={item ? 'Edit item' : 'Add item'} onClose={onClose}>
      <form onSubmit={(e) => { e.preventDefault(); setError(''); save.mutate() }} className="flex flex-col gap-4">
        <Input label="Name" required value={form.name} onChange={set('name')} maxLength={255} />
        <div className="grid grid-cols-2 gap-3">
          <Input label={item ? 'Code' : 'Code (blank = automatic)'} value={form.code} onChange={set('code')} maxLength={50} placeholder="SI-00001" required={Boolean(item)} />
          <Input label="Unit" required value={form.unit} onChange={set('unit')} maxLength={30} placeholder="pcs, boxes, litres" />
        </div>
        <Input label="Location (optional)" value={form.location} onChange={set('location')} maxLength={255} placeholder="e.g. Store room, Rack B" />
        <Input label="Notes (optional)" value={form.notes} onChange={set('notes')} maxLength={1000} />
        {item && (
          <label className="flex items-center gap-2 text-sm text-[var(--ink)]">
            <input type="checkbox" checked={form.is_active} onChange={set('is_active')} className="h-4 w-4 accent-[var(--accent)]" /> In use (staff can stock in)
          </label>
        )}
        {item && form.code !== item.code && <p className="text-xs text-[var(--warning)]">Changing the code means labels already printed stop working. Print new ones.</p>}
        {error && <p className="text-sm font-medium text-[var(--critical)]">{error}</p>}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={save.isPending}>{save.isPending ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}

function LabelModal({ item, onClose }) {
  return (
    <Modal title="QR label" onClose={onClose}>
      <div className="flex flex-col items-center gap-3 text-center">
        <div className="rounded-xl border border-[var(--line)] bg-white p-4">
          <QRCodeSVG value={stockInLink(item.code)} size={220} level="M" marginSize={1} />
        </div>
        <div>
          <p className="font-mono text-lg font-bold text-[var(--ink)]">{item.code}</p>
          <p className="text-sm font-semibold text-[var(--ink)]">{item.name}</p>
          {item.location && <p className="text-xs text-[var(--muted)]">{item.location}</p>}
        </div>
        <p className="text-xs text-[var(--muted)]">Scanning it with a phone camera opens this item in Stock In, after signing in.</p>
        <div className="flex w-full justify-end border-t border-[var(--line)] pt-3">
          <Button type="button" onClick={() => printLabels([item], window.open('', '_blank', 'width=900,height=700'))}>
            <Printer className="h-4 w-4" /> Print label
          </Button>
        </div>
      </div>
    </Modal>
  )
}

function ItemsTab() {
  const queryClient = useQueryClient()
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState('active')
  const [page, setPage] = useState(1)
  const [picked, setPicked] = useState({})
  const [editing, setEditing] = useState(null)
  const [label, setLabel] = useState(null)
  const [note, setNote] = useState('')

  const items = useQuery({
    queryKey: ['stock-in-items', 'manage', search, status, page],
    queryFn: () => api.get('/stock-in/items', { params: { search: search || undefined, status, page, per_page: 50 } }).then((r) => r.data),
    placeholderData: (prev) => prev,
  })
  const list = items.data?.data ?? []
  const chosen = Object.values(picked)
  const allOnPage = list.length > 0 && list.every((i) => picked[i.id])

  function saved() {
    setEditing(null)
    queryClient.invalidateQueries({ queryKey: ['stock-in-items'] })
  }

  async function remove(item) {
    if (!(await confirmDialog({ title: `Remove ${item.name}?`, message: 'If it already has stock-ins it is switched off instead, so its history stays.', confirmLabel: 'Remove', danger: true }))) return
    try {
      const { data } = await api.delete(`/stock-in/items/${item.id}`)
      setNote(data?.message || `${item.name} removed.`)
      queryClient.invalidateQueries({ queryKey: ['stock-in-items'] })
    } catch (err) {
      setNote(apiErrorMessage(err, 'Could not remove it.'))
    }
  }

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-end gap-2">
        <div className="relative min-w-[220px] flex-1">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--muted)]" />
          <input
            value={search}
            onChange={(e) => { setSearch(e.target.value); setPage(1) }}
            placeholder="Search name, code or location"
            className="w-full rounded-lg border border-[var(--line)] bg-[var(--paper)] py-2 pl-9 pr-3 text-sm text-[var(--ink)] outline-none focus:border-[var(--accent)]"
          />
        </div>
        <Select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }} aria-label="Status" containerClassName="w-36">
          <option value="active">In use</option>
          <option value="inactive">Switched off</option>
          <option value="all">All</option>
        </Select>
        <Button variant="secondary" disabled={!chosen.length} onClick={() => printLabels(chosen, window.open('', '_blank', 'width=900,height=700'))}>
          <QrCode className="h-4 w-4" /> Print {chosen.length || ''} label{chosen.length === 1 ? '' : 's'}
        </Button>
        <Button onClick={() => setEditing('new')}>
          <Plus className="h-4 w-4" /> Add item
        </Button>
      </div>
      {note && <p className="text-sm text-[var(--muted)]">{note}</p>}

      <Card className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead>
            <tr className="border-b border-[var(--line)] text-left text-xs uppercase tracking-wide text-[var(--muted)]">
              <th className="w-10 px-4 py-3">
                <input
                  type="checkbox"
                  aria-label="Select all on this page"
                  checked={allOnPage}
                  onChange={() => setPicked((p) => {
                    const next = { ...p }
                    list.forEach((i) => (allOnPage ? delete next[i.id] : (next[i.id] = i)))
                    return next
                  })}
                  className="h-4 w-4 accent-[var(--accent)]"
                />
              </th>
              <th className="px-4 py-3">Code</th>
              <th className="px-4 py-3">Item</th>
              <th className="px-4 py-3">Location</th>
              <th className="px-4 py-3 text-right">In stock</th>
              <th className="px-4 py-3 text-right">Actions</th>
            </tr>
          </thead>
          <tbody>
            {list.length === 0 ? (
              <tr><td colSpan={6}><EmptyState message={items.isLoading ? 'Loading…' : 'No items. Add the first one.'} /></td></tr>
            ) : (
              list.map((i) => (
                <tr key={i.id} className={clsx('border-b border-[var(--line)] last:border-0', !i.is_active && 'opacity-60')}>
                  <td className="px-4 py-3">
                    <input type="checkbox" aria-label={`Select ${i.name}`} checked={Boolean(picked[i.id])} onChange={() => setPicked((p) => { const n = { ...p }; n[i.id] ? delete n[i.id] : (n[i.id] = i); return n })} className="h-4 w-4 accent-[var(--accent)]" />
                  </td>
                  <td className="px-4 py-3 font-mono text-xs">{i.code}</td>
                  <td className="px-4 py-3">
                    <span className="font-medium text-[var(--ink)]">{i.name}</span>
                    {!i.is_active && <span className="ml-2 rounded-full bg-[var(--line)] px-2 py-0.5 text-[11px] font-semibold text-[var(--muted)]">Off</span>}
                  </td>
                  <td className="px-4 py-3 text-[var(--muted)]">{i.location || '—'}</td>
                  <td className="px-4 py-3 text-right tabular-nums"><strong>{i.quantity}</strong> <span className="text-xs text-[var(--muted)]">{i.unit}</span></td>
                  <td className="px-4 py-3">
                    <div className="flex justify-end gap-1">
                      <button onClick={() => setLabel(i)} className="rounded-lg p-2 text-[var(--muted)] hover:bg-[var(--paper)] hover:text-[var(--ink)]" title="QR label" aria-label={`QR label for ${i.name}`}><QrCode className="h-4 w-4" /></button>
                      <button onClick={() => setEditing(i)} className="rounded-lg p-2 text-[var(--muted)] hover:bg-[var(--paper)] hover:text-[var(--ink)]" title="Edit" aria-label={`Edit ${i.name}`}><Edit className="h-4 w-4" /></button>
                      {i.is_active && <button onClick={() => remove(i)} className="rounded-lg p-2 text-xs font-semibold text-[var(--muted)] hover:bg-[var(--critical-soft)] hover:text-[var(--critical)]">Remove</button>}
                    </div>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </Card>
      <Pager data={items.data} page={page} setPage={setPage} />

      {editing && <ItemForm item={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={saved} />}
      {label && <LabelModal item={label} onClose={() => setLabel(null)} />}
    </div>
  )
}

function Pager({ data, page, setPage }) {
  if (!data || data.last_page <= 1) return null
  return (
    <div className="flex items-center justify-between text-sm text-[var(--muted)]">
      <span>{data.from}–{data.to} of {data.total}</span>
      <div className="flex gap-2">
        <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</Button>
        <Button variant="secondary" disabled={page >= data.last_page} onClick={() => setPage(page + 1)}>Next</Button>
      </div>
    </div>
  )
}

/* ---------------- History ---------------- */

function HistoryTab() {
  const { can } = useAuth()
  const [filters, setFilters] = useState({ search: '', from: '', to: '' })
  const [page, setPage] = useState(1)
  const [error, setError] = useState('')
  const params = { search: filters.search || undefined, from: filters.from || undefined, to: filters.to || undefined }
  const entries = useQuery({
    queryKey: ['stock-in-entries', 'history', filters, page],
    queryFn: () => api.get('/stock-in/entries', { params: { ...params, page, per_page: 50 } }).then((r) => r.data),
    placeholderData: (prev) => prev,
  })
  const set = (k) => (e) => { setFilters({ ...filters, [k]: e.target.value }); setPage(1) }

  async function exportCsv() {
    setError('')
    try {
      const { data } = await api.get('/stock-in/entries', { params: { ...params, format: 'csv' }, responseType: 'blob' })
      const url = URL.createObjectURL(new Blob([data], { type: 'text/csv;charset=utf-8;' }))
      const a = document.createElement('a')
      a.href = url
      a.download = `stock-in-${new Date().toISOString().slice(0, 10)}.csv`
      a.click()
      URL.revokeObjectURL(url)
    } catch (err) {
      setError(apiErrorMessage(err, 'Could not export.'))
    }
  }

  const list = entries.data?.data ?? []
  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-end gap-2">
        <Input label="Item" value={filters.search} onChange={set('search')} placeholder="Name or code" containerClassName="min-w-[200px] flex-1" />
        <Input label="From" type="date" value={filters.from} onChange={set('from')} />
        <Input label="To" type="date" value={filters.to} onChange={set('to')} />
        <Button variant="secondary" onClick={exportCsv}><Download className="h-4 w-4" /> Export CSV</Button>
      </div>
      {!can('manage_stock_in') && <p className="text-xs text-[var(--muted)]">Showing only the stock-ins you recorded.</p>}
      {error && <p className="text-sm text-[var(--critical)]">{error}</p>}
      <Card className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead>
            <tr className="border-b border-[var(--line)] text-left text-xs uppercase tracking-wide text-[var(--muted)]">
              <th className="px-4 py-3">When</th>
              <th className="px-4 py-3">Item</th>
              <th className="px-4 py-3 text-right">Qty</th>
              <th className="px-4 py-3 text-right">Stock after</th>
              <th className="px-4 py-3">By</th>
              <th className="px-4 py-3">Note</th>
            </tr>
          </thead>
          <tbody>
            {list.length === 0 ? (
              <tr><td colSpan={6}><EmptyState message={entries.isLoading ? 'Loading…' : 'No stock-ins found.'} /></td></tr>
            ) : (
              list.map((e) => (
                <tr key={e.id} className="border-b border-[var(--line)] last:border-0">
                  <td className="whitespace-nowrap px-4 py-3 text-[var(--muted)]">{when(e.created_at)}</td>
                  <td className="px-4 py-3"><span className="font-medium">{e.item?.name}</span> <span className="font-mono text-xs text-[var(--muted)]">{e.item?.code}</span></td>
                  <td className="px-4 py-3 text-right"><Qty value={e.quantity} /> <span className="text-xs text-[var(--muted)]">{e.item?.unit}</span></td>
                  <td className="px-4 py-3 text-right tabular-nums">{e.balance_after}</td>
                  <td className="px-4 py-3">{e.user?.name ?? '—'}</td>
                  <td className="px-4 py-3 text-[var(--muted)]">{e.note || '—'}</td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </Card>
      <Pager data={entries.data} page={page} setPage={setPage} />
    </div>
  )
}

export function StockInPage() {
  const { can, user, hasRole } = useAuth()
  const [tab, setTab] = useState('record')
  const enabled = user?.features?.stock_in !== false
  const tabs = [['record', 'Stock in'], ...(can('manage_stock_in') ? [['items', 'Items & QR labels']] : []), ['history', 'History']]

  if (!enabled && !hasRole('Admin')) {
    return (
      <Card className="mx-auto mt-10 max-w-md p-8 text-center">
        <p className="text-lg font-bold text-[var(--ink)]">Stock In is turned off</p>
        <p className="mt-1 text-sm text-[var(--muted)]">An administrator has switched this section off. Ask them to turn it on again.</p>
      </Card>
    )
  }

  return (
    <div>
      <PageHeader title="Stock In" description="A separate stock list, not linked to Inventory. Scan an item's QR label and enter what came in." />
      {!enabled && (
        <div className="mb-4 rounded-xl border border-[var(--warning)] bg-[var(--warning-soft)] px-4 py-3 text-sm font-medium text-[var(--warning)]">
          Stock In is turned off for staff. Only Admins can use it. Turn it on in Settings.
        </div>
      )}
      <Tabs tab={tab} setTab={setTab} tabs={tabs} />
      {tab === 'record' && <RecordTab />}
      {tab === 'items' && <ItemsTab />}
      {tab === 'history' && <HistoryTab />}
    </div>
  )
}
