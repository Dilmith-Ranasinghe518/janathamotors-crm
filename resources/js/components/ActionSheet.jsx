import { createPortal } from 'react-dom'
import { Link } from 'react-router-dom'
import clsx from 'clsx'
import { useScrollLock, useSwipeToClose } from './ui'

/**
 * A list of actions that slides up from the bottom (a centred menu on larger screens).
 * actions: [{ label, icon, onClick | to | href, danger, disabled, hint }] — falsy entries are skipped.
 * Tapping outside closes it (nothing is typed here, so nothing can be lost).
 */
export function ActionSheet({ title, subtitle, actions, onClose }) {
  useScrollLock()
  const swipe = useSwipeToClose(onClose)
  const items = actions.filter(Boolean)

  return createPortal(
    <div
      className="fixed inset-0 z-50 flex items-end justify-center bg-black/50 backdrop-blur-xs sm:items-center sm:p-4"
      onClick={(e) => e.target === e.currentTarget && onClose()}
    >
      <div
        role="dialog"
        aria-modal="true"
        aria-label={title}
        style={swipe.style}
        className="sheet-in w-full max-h-[85dvh] overflow-y-auto rounded-t-3xl border border-[var(--line)] bg-[var(--surface)] pb-[calc(0.75rem+env(safe-area-inset-bottom))] shadow-2xl transition-transform sm:max-w-sm sm:rounded-2xl sm:pb-3"
      >
        <div {...swipe.handlers} className="px-5 pb-2 pt-2 sm:pt-4">
          <div className="mx-auto mb-3 h-1.5 w-10 rounded-full bg-[var(--line)] sm:hidden" aria-hidden="true" />
          {title && <p className="text-base font-bold text-[var(--ink)]">{title}</p>}
          {subtitle && <p className="text-xs text-[var(--muted)]">{subtitle}</p>}
        </div>
        <div className="px-2">
          {items.map((a, i) => {
            const Icon = a.icon
            const cls = clsx(
              'flex w-full items-center gap-3.5 rounded-xl px-3.5 py-3.5 text-left text-[15px] font-semibold transition active:scale-[.99]',
              a.danger ? 'text-[var(--critical)] hover:bg-[var(--critical-soft)]' : 'text-[var(--ink)] hover:bg-[var(--paper)]',
              a.disabled && 'pointer-events-none opacity-45'
            )
            const body = (
              <>
                {Icon && (
                  <span
                    className={clsx(
                      'flex h-9 w-9 shrink-0 items-center justify-center rounded-full',
                      a.danger ? 'bg-[var(--critical-soft)]' : 'bg-[var(--paper)]'
                    )}
                    style={a.color ? { color: a.color } : undefined}
                  >
                    <Icon className="h-[18px] w-[18px]" />
                  </span>
                )}
                <span className="min-w-0 flex-1">
                  <span className="block">{a.label}</span>
                  {a.hint && <span className="block text-xs font-normal text-[var(--muted)]">{a.hint}</span>}
                </span>
              </>
            )
            const done = () => onClose()
            if (a.to) return <Link key={i} to={a.to} className={cls} onClick={done}>{body}</Link>
            if (a.href) return <a key={i} href={a.href} target="_blank" rel="noopener noreferrer" className={cls} onClick={done}>{body}</a>
            return (
              <button
                key={i}
                type="button"
                disabled={a.disabled}
                className={cls}
                onClick={() => {
                  onClose()
                  a.onClick?.()
                }}
              >
                {body}
              </button>
            )
          })}
        </div>
        <div className="px-4 pt-1 sm:hidden">
          <button type="button" onClick={onClose} className="w-full rounded-xl border border-[var(--line)] py-3 text-[15px] font-bold text-[var(--ink)]">
            Cancel
          </button>
        </div>
      </div>
    </div>,
    document.body
  )
}
