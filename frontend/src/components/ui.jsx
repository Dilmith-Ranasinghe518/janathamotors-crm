import { useEffect, useRef, useState } from 'react'
import clsx from 'clsx'
import { createPortal } from 'react-dom'
import { Eye, EyeOff } from 'lucide-react'

export function Card({ className, children }) {
  return (
    <div
      className={clsx(
        'rounded-xl border border-[var(--line)] bg-[var(--surface)] shadow-sm',
        className
      )}
    >
      {children}
    </div>
  )
}

export function Button({ variant = 'primary', className, ...props }) {
  const base = 'inline-flex items-center justify-center gap-2 rounded-lg text-sm font-semibold px-4 py-2 transition disabled:opacity-50 disabled:cursor-not-allowed'
  const variants = {
    primary: 'bg-[var(--accent)] text-white hover:opacity-90',
    secondary: 'bg-transparent border border-[var(--line)] text-[var(--ink)] hover:bg-[var(--paper)]',
    ghost: 'bg-transparent text-[var(--muted)] hover:text-[var(--ink)]',
    danger: 'bg-[var(--critical)] text-white hover:opacity-90',
  }
  return <button className={clsx(base, variants[variant], className)} {...props} />
}

export function Input({ label, error, className, containerClassName, type, ...props }) {
  const [showPassword, setShowPassword] = useState(false)
  const isPassword = type === 'password'
  const currentType = isPassword ? (showPassword ? 'text' : 'password') : type

  const colSpanClass = className?.split(' ').filter((c) => c.startsWith('col-span') || c.startsWith('md:col-span') || c.startsWith('lg:col-span')).join(' ')
  const inputClass = className?.split(' ').filter((c) => !c.startsWith('col-span') && !c.startsWith('md:col-span') && !c.startsWith('lg:col-span')).join(' ')

  return (
    <label className={clsx('flex flex-col gap-1 text-sm', containerClassName, colSpanClass)}>
      {label && <span className="font-medium text-[var(--ink)]">{label}</span>}
      <div className="relative w-full">
        <input
          type={currentType}
          className={clsx(
            'w-full rounded-lg border border-[var(--line)] bg-[var(--paper)] px-3 py-2 text-[var(--ink)] outline-none focus:border-[var(--accent)]',
            isPassword && 'pr-9',
            inputClass
          )}
          {...props}
        />
        {isPassword && (
          <button
            type="button"
            onClick={() => setShowPassword((prev) => !prev)}
            className="absolute right-2.5 top-1/2 -translate-y-1/2 rounded p-1 text-[var(--muted)] hover:text-[var(--ink)] transition focus:outline-none"
            aria-label={showPassword ? 'Hide password' : 'Show password'}
            tabIndex={-1}
          >
            {showPassword ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}
          </button>
        )}
      </div>
      {error && <span className="text-xs text-[var(--critical)]">{error}</span>}
    </label>
  )
}

export function Select({ label, error, className, containerClassName, children, ...props }) {
  const colSpanClass = className?.split(' ').filter((c) => c.startsWith('col-span') || c.startsWith('md:col-span') || c.startsWith('lg:col-span')).join(' ')
  const inputClass = className?.split(' ').filter((c) => !c.startsWith('col-span') && !c.startsWith('md:col-span') && !c.startsWith('lg:col-span')).join(' ')

  return (
    <label className={clsx('flex flex-col gap-1 text-sm', containerClassName, colSpanClass)}>
      {label && <span className="font-medium text-[var(--ink)]">{label}</span>}
      <select
        className={clsx(
          'w-full rounded-lg border border-[var(--line)] bg-[var(--paper)] px-3 py-2 text-[var(--ink)] outline-none focus:border-[var(--accent)]',
          inputClass
        )}
        {...props}
      >
        {children}
      </select>
      {error && <span className="text-xs text-[var(--critical)]">{error}</span>}
    </label>
  )
}

export function PageHeader({ title, description, actions }) {
  return (
    <div className="flex flex-wrap items-start justify-between gap-4 mb-6">
      <div className="min-w-0">
        <h1 className="text-xl font-bold text-[var(--ink)] sm:text-2xl">{title}</h1>
        {description && <p className="text-sm text-[var(--muted)] mt-1">{description}</p>}
      </div>
      {actions && <div className="flex w-full flex-wrap gap-2 sm:w-auto">{actions}</div>}
    </div>
  )
}

const statusStyles = {
  paid: 'bg-[var(--success-soft)] text-[var(--success)]',
  partial: 'bg-[var(--warning-soft)] text-[var(--warning)]',
  due: 'bg-[var(--critical-soft)] text-[var(--critical)]',
  cancelled: 'bg-[var(--line)] text-[var(--muted)]',
}

export function StatusBadge({ status }) {
  return (
    <span
      className={clsx(
        'inline-block rounded-full px-2.5 py-0.5 text-xs font-semibold uppercase tracking-wide',
        statusStyles[status] || 'bg-[var(--line)] text-[var(--muted)]'
      )}
    >
      {status}
    </span>
  )
}

export function EmptyState({ message }) {
  return (
    <div className="py-16 text-center text-sm text-[var(--muted)]">{message}</div>
  )
}

/** Locks page scrolling while a sheet or dialog is open (nested sheets share one lock). */
let scrollLocks = 0
export function useScrollLock() {
  useEffect(() => {
    if (scrollLocks++ === 0) document.documentElement.classList.add('overflow-hidden')
    return () => {
      if (--scrollLocks === 0) document.documentElement.classList.remove('overflow-hidden')
    }
  }, [])
}

/**
 * Swipe-down-to-close for a bottom sheet: attach the returned handlers to its grab area and
 * `style` to the sheet. Only used on phones (the sheet is a centred dialog on larger screens).
 */
export function useSwipeToClose(onClose) {
  const start = useRef(null)
  const [drag, setDrag] = useState(0)
  const handlers = {
    onTouchStart: (e) => {
      start.current = e.touches[0].clientY
    },
    onTouchMove: (e) => {
      if (start.current !== null) setDrag(Math.max(0, e.touches[0].clientY - start.current))
    },
    onTouchEnd: () => {
      if (drag > 90) onClose?.()
      start.current = null
      setDrag(0)
    },
  }
  return { handlers, style: drag ? { transform: `translateY(${drag}px)`, transition: 'none' } : undefined }
}

export function Modal({ title, onClose, children, wide = false }) {
  useScrollLock()
  const swipe = useSwipeToClose(onClose)
  useEffect(() => {
    const onKey = (e) => e.key === 'Escape' && onClose?.()
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])

  // Rendered at the page root so a parent with a blur/transform (like the sticky header) can't trap or clip it.
  return createPortal(
    <div
      className="fixed inset-0 z-50 flex items-end justify-center overflow-y-auto bg-black/50 backdrop-blur-xs sm:items-start sm:p-4 sm:pt-12"
    >
      <div
        role="dialog"
        aria-modal="true"
        aria-label={typeof title === 'string' ? title : undefined}
        style={swipe.style}
        className={clsx(
          // Phones: a bottom sheet the width of the screen. Larger screens: a centred dialog.
          'sheet-in w-full max-h-[92dvh] overflow-y-auto rounded-t-3xl border border-[var(--line)] bg-[var(--surface)] px-4 pb-[calc(1rem+env(safe-area-inset-bottom))] shadow-2xl transition-transform sm:max-h-[90vh] sm:rounded-2xl sm:p-6',
          wide ? 'max-w-3xl' : 'max-w-md'
        )}
      >
        <div {...swipe.handlers} className="sticky top-0 z-10 -mx-4 mb-4 bg-[var(--surface)] px-4 pt-2 sm:static sm:mx-0 sm:px-0 sm:pt-0">
          <div className="mx-auto mb-2 h-1.5 w-10 rounded-full bg-[var(--line)] sm:hidden" aria-hidden="true" />
          <div className="flex items-center justify-between border-b border-[var(--line)] pb-3">
            <h2 className="text-base sm:text-lg font-bold text-[var(--ink)]">{title}</h2>
            <button
              onClick={onClose}
              className="flex h-9 w-9 items-center justify-center rounded-full text-[var(--muted)] hover:bg-[var(--paper)] hover:text-[var(--ink)]"
              aria-label="Close"
            >
              ✕
            </button>
          </div>
        </div>
        {children}
      </div>
    </div>,
    document.body
  )
}
