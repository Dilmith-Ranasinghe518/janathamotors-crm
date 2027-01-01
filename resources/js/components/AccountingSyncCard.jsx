import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, apiErrorMessage } from '../lib/api'
import { Button, Card } from './ui'
import { confirmDialog } from '../lib/dialog'

/** Settings: state of the invoice sync to the separate accounting system. */
export function AccountingSyncCard() {
  const queryClient = useQueryClient()
  const { data: s } = useQuery({
    queryKey: ['accounting-status'],
    queryFn: () => api.get('/accounting/status').then((r) => r.data),
  })
  const action = useMutation({
    mutationFn: (name) => api.post(`/accounting/${name}`).then((r) => r.data),
    onSuccess: (data) => queryClient.setQueryData(['accounting-status'], data),
  })
  if (!s) return null

  const waiting = s.pending + s.rejected

  return (
    <Card className="max-w-3xl p-6">
      <h2 className="mb-1 text-base font-bold text-[var(--ink)]">Accounting system sync</h2>
      {!s.enabled ? (
        <p className="text-sm text-[var(--muted)]">
          Not connected. Add ACCOUNTING_WEBHOOK_URL and ACCOUNTING_WEBHOOK_SECRET to the server’s .env file to send invoices to the accounting system.
        </p>
      ) : (
        <>
          <p className="mb-4 text-xs text-[var(--muted)]">Every new invoice and every change is sent automatically to {s.url}</p>
          <div className="mb-4 grid grid-cols-3 gap-3 text-sm">
            <p>Sent<br /><strong className="text-lg tabular-nums">{s.sent}</strong></p>
            <p>Waiting<br /><strong className="text-lg tabular-nums">{s.pending}</strong></p>
            <p>Rejected<br /><strong className="text-lg tabular-nums">{s.rejected}</strong></p>
          </div>
          <p className="mb-3 text-xs text-[var(--muted)]">Last sent: {s.last_sent_at ? new Date(s.last_sent_at).toLocaleString() : 'never'}</p>
          {waiting > 0 && s.last_error && <p className="mb-3 break-words text-sm text-[var(--critical)]">{s.last_error}</p>}
          {action.isError && <p className="mb-3 text-sm text-[var(--critical)]">{apiErrorMessage(action.error)}</p>}
          {action.data?.queued !== undefined && <p className="mb-3 text-sm text-[var(--success)]">{action.data.queued} invoices queued. Any still waiting are sent in the background.</p>}
          <div className="flex flex-wrap gap-2">
            <Button
              variant="secondary"
              disabled={action.isPending}
              onClick={async () => (await confirmDialog({ title: `Send all ${s.invoices} invoices?`, message: 'They go to the accounting system. Ones it already has are skipped.', confirmLabel: 'Send all' })) && action.mutate('sync')}
            >
              {action.isPending ? 'Working…' : 'Send all existing invoices'}
            </Button>
            {waiting > 0 && <Button disabled={action.isPending} onClick={() => action.mutate('retry')}>Retry now</Button>}
          </div>
        </>
      )}
    </Card>
  )
}
