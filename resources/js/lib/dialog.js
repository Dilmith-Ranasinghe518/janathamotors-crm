/**
 * In-app confirmation and message dialogs, used instead of the browser's confirm() / alert().
 *
 *   if (await confirmDialog({ title: 'Delete customer?', message: '…', confirmLabel: 'Delete', danger: true })) …
 *   await alertDialog('Could not save.', { title: 'Something went wrong' })
 *
 * <DialogHost /> (mounted once in App) shows them one at a time.
 */
let listener = null
const queue = []

function open(dialog) {
  return new Promise((resolve) => {
    queue.push({ ...dialog, resolve })
    listener?.([...queue])
  })
}

/** Resolves true when confirmed, false when cancelled or closed. */
export function confirmDialog({ title = 'Are you sure?', message = '', confirmLabel = 'Confirm', cancelLabel = 'Cancel', danger = false } = {}) {
  return open({ kind: 'confirm', title, message, confirmLabel, cancelLabel, danger })
}

/** A message with a single OK button; resolves when it is closed. */
export function alertDialog(message, { title = 'Something went wrong', okLabel = 'OK', tone = 'error' } = {}) {
  return open({ kind: 'alert', title, message, confirmLabel: okLabel, tone })
}

/** For DialogHost only. */
export function subscribeDialogs(fn) {
  listener = fn
  fn([...queue])
  return () => {
    if (listener === fn) listener = null
  }
}

export function settleDialog(result) {
  const current = queue.shift()
  current?.resolve(current.kind === 'alert' ? undefined : result)
  listener?.([...queue])
}
