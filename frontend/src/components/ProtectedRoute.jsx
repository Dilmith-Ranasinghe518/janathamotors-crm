import { Navigate, Outlet, useLocation } from 'react-router-dom'
import { useAuth } from '../context/AuthContext'

export function ProtectedRoute({ permission, role }) {
  const { user, loading, can, hasRole } = useAuth()
  const location = useLocation()

  if (loading) {
    return (
      <div className="flex h-screen items-center justify-center text-sm text-[var(--muted)]">
        Loading…
      </div>
    )
  }

  // Remember where they were going (e.g. a scanned Stock In label) so sign-in can take them there.
  if (!user) return <Navigate to="/login" replace state={{ from: location.pathname + location.search }} />

  if ((permission && !can(permission)) || (role && !hasRole(role))) {
    return (
      <div className="flex h-screen flex-col items-center justify-center gap-2 text-center">
        <p className="text-lg font-semibold text-[var(--ink)]">Access restricted</p>
        <p className="text-sm text-[var(--muted)]">You don't have permission to view this page.</p>
      </div>
    )
  }

  return <Outlet />
}
