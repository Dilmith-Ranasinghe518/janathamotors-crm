import { useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { AlertTriangle, Info, Trash2 } from 'lucide-react'
import { settleDialog, subscribeDialogs } from '../lib/dialog'
import { Button, useScrollLock } from './ui'

/** Shows confirmDialog() / alertDialog() requests one at a time, above everything else. */
export function DialogHost() {
  const [dialogs, setDialogs] = useState([])
  useEffect(() => subscribeDialogs(setDialogs), [])
  const current = dialogs[0]
  // A new key per dialog, so each one starts fresh (focus, animation).
  return current ? <Dialog key={dialogs.length + current.title} dialog={current} /> : null
}

function Dialog({ dialog }) {
  useScrollLock()
  const isConfirm = dialog.kind === 'confirm'
  const cancelRef = useRef(null)
  const okRef = useRef(null)

  useEffect(() => {
    // Risky actions start on Cancel, so a stray Enter doesn't delete anything.
    ;(isConfirm && dialog.danger ? cancelRef : okRef).current?.focus()
    // Caught first and stopped, so Escape closes only this dialog, not a window underneath it.
    const onKey = (e) => {
      if (e.key === 'Escape') {
        e.preventDefault()
        e.stopImmediatePropagation()
        settleDialog(false)
      }
    }
    window.addEventListener('keydown', onKey, true)
    return () => window.removeEventListener('keydown', onKey, true)
  }, [isConfirm, dialog.danger])

  const Icon = isConfirm ? (dialog.danger ? Trash2 : AlertTriangle) : dialog.tone === 'info' ? Info : AlertTriangle
  const iconTone = (isConfirm && dialog.danger) || dialog.tone === 'error'
    ? 'bg-[var(--critical-soft)] text-[var(--critical)]'
    : isConfirm
      ? 'bg-[var(--warning-soft)] text-[var(--warning)]'
      : 'bg-[var(--accent-soft)] text-[var(--accent)]'

  return createPortal(
    <div
      className="fixed inset-0 z-[70] flex items-end justify-center bg-black/50 backdrop-blur-xs sm:items-center sm:p-4"
      onMouseDown={(e) => e.target === e.currentTarget && settleDialog(false)}
    >
      <div
        role={isConfirm ? 'alertdialog' : 'dialog'}
        aria-modal="true"
        aria-labelledby="app-dialog-title"
        aria-describedby={dialog.message ? 'app-dialog-message' : undefined}
        className="sheet-in w-full max-w-md rounded-t-3xl border border-[var(--line)] bg-[var(--surface)] px-5 pt-5 pb-[calc(1.25rem+env(safe-area-inset-bottom))] shadow-2xl sm:rounded-2xl sm:p-6"
      >
        <div className="flex items-start gap-3.5">
          <span className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-full ${iconTone}`} aria-hidden="true">
            <Icon className="h-5 w-5" />
          </span>
          <div className="min-w-0 flex-1 pt-1">
            <h2 id="app-dialog-title" className="text-base font-bold text-[var(--ink)]">{dialog.title}</h2>
            {dialog.message && (
              <p id="app-dialog-message" className="mt-1.5 whitespace-pre-line text-sm leading-relaxed text-[var(--muted)]">
                {dialog.message}
              </p>
            )}
          </div>
        </div>
        <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          {isConfirm && (
            <Button ref={cancelRef} variant="secondary" className="py-2.5 sm:py-2" onClick={() => settleDialog(false)}>
              {dialog.cancelLabel}
            </Button>
          )}
          <Button
            ref={okRef}
            variant={isConfirm && dialog.danger ? 'danger' : 'primary'}
            className="py-2.5 sm:py-2"
            onClick={() => settleDialog(true)}
          >
            {dialog.confirmLabel}
          </Button>
        </div>
      </div>
    </div>,
    document.body
  )
}
