import { ChevronLeft, ChevronRight } from 'lucide-react'

/**
 * List footer: the range shown, rows per page, and page numbers with Prev / Next.
 * `noun` is what the list holds ("products", "invoices"); `sizes` the rows-per-page choices.
 */
export function Pagination({ meta, page, onPage, perPage, onPerPage, noun = 'items', sizes = [25, 50, 100, 200] }) {
  const last = meta.last_page
  // Page numbers around the current one, with the first and last always reachable.
  const pages = [...new Set([1, page - 1, page, page + 1, last])].filter((p) => p >= 1 && p <= last).sort((a, b) => a - b)
  const btn = 'inline-flex min-w-8 items-center justify-center gap-1 rounded-lg border border-[var(--line)] px-2.5 py-1.5 font-semibold text-[var(--ink)] hover:bg-[var(--paper)] disabled:opacity-40'

  return (
    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--line)] px-4 py-3 text-xs text-[var(--muted)]">
      <div className="flex items-center gap-3">
        <span>
          Showing <strong className="text-[var(--ink)]">{meta.from}–{meta.to}</strong> of{' '}
          <strong className="text-[var(--ink)]">{meta.total}</strong> {noun}
        </span>
        <label className="flex items-center gap-1.5">
          <span>Rows</span>
          <select
            value={perPage}
            onChange={(e) => onPerPage(Number(e.target.value))}
            className="rounded-md border border-[var(--line)] bg-[var(--surface)] px-1.5 py-1 text-xs text-[var(--ink)]"
          >
            {sizes.map((n) => (
              <option key={n} value={n}>{n}</option>
            ))}
          </select>
        </label>
      </div>

      {last > 1 && (
        <nav aria-label="Pages" className="flex flex-wrap items-center gap-1.5">
          <button type="button" className={btn} disabled={page <= 1} onClick={() => onPage(page - 1)}>
            <ChevronLeft className="h-3.5 w-3.5" /> Prev
          </button>
          {pages.map((p, i) => (
            <span key={p} className="flex items-center gap-1.5">
              {i > 0 && p - pages[i - 1] > 1 && <span>…</span>}
              <button
                type="button"
                onClick={() => onPage(p)}
                aria-current={p === page ? 'page' : undefined}
                className={p === page ? `${btn} border-[var(--accent)] bg-[var(--accent-soft)] text-[var(--accent)]` : btn}
              >
                {p}
              </button>
            </span>
          ))}
          <button type="button" className={btn} disabled={page >= last} onClick={() => onPage(page + 1)}>
            Next <ChevronRight className="h-3.5 w-3.5" />
          </button>
        </nav>
      )}
    </div>
  )
}
