import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { api, apiErrorMessage } from '../lib/api'
import { useAuth } from '../context/AuthContext'
import { Button, Card } from './ui'

/** Admins switch the Stock In section on or off for everyone else. */
export function StockInSettingsCard() {
  const { user, refreshUser } = useAuth()
  const enabled = user?.features?.stock_in !== false
  const [error, setError] = useState('')
  const toggle = useMutation({
    mutationFn: () => api.post('/settings/stock-in', { enabled: !enabled }),
    onSuccess: () => refreshUser(),
    onError: (err) => setError(apiErrorMessage(err, 'Could not change the setting.')),
  })

  return (
    <Card className="max-w-3xl p-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="text-base font-bold text-[var(--ink)]">Stock In</h2>
          <p className="mt-1 max-w-xl text-xs text-[var(--muted)]">
            A separate stock list with QR labels. Staff scan a label with their phone and enter what came in. When it is off, only Admins can open it.
          </p>
        </div>
        <span className={`rounded-full px-3 py-1 text-xs font-bold ${enabled ? 'bg-[var(--success-soft)] text-[var(--success)]' : 'bg-[var(--line)] text-[var(--muted)]'}`}>
          {enabled ? 'ON' : 'OFF'}
        </span>
      </div>
      {error && <p className="mt-3 text-sm text-[var(--critical)]">{error}</p>}
      <Button className="mt-4" variant={enabled ? 'secondary' : 'primary'} disabled={toggle.isPending} onClick={() => { setError(''); toggle.mutate() }}>
        {toggle.isPending ? 'Saving…' : enabled ? 'Turn off for staff' : 'Turn on'}
      </Button>
    </Card>
  )
}
