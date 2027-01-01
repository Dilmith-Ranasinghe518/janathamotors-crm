import { useState, useEffect } from 'react'
import { NavLink, Outlet, useLocation, Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import {
  LayoutDashboard,
  Wallet,
  Receipt,
  Package,
  Car,
  Users,
  Truck,
  Store,
  ArrowLeftRight,
  Ship,
  MessageCircle,
  BarChart3,
  History,
  UserCheck,
  Shield,
  Settings,
  Sun,
  Moon,
  LogOut,
  X,
  PanelLeftClose,
  PanelLeftOpen,
  AlertTriangle,
  PackagePlus,
  PackageCheck,
  LayoutGrid,
} from 'lucide-react'
import { useAuth } from '../context/AuthContext'
import { useTheme } from '../context/ThemeContext'
import { api } from '../lib/api'
import logo from '../assets/logo.webp'
import { SoftwareCredit } from './SoftwareCredit'
import { InstallAppButton } from './InstallApp'
import { RefreshButton } from './RefreshButton'
import { NetworkBanners, NetworkStatusPill } from './NetworkStatus'
import { useScrollLock, useSwipeToClose } from './ui'

const NAV = [
  { to: '/', label: 'Dashboard', permission: 'view_dashboard', icon: LayoutDashboard, end: true },
  // Staff home; hidden for users who have the main Dashboard.
  { to: '/staff-dashboard', label: 'Staff Dashboard', permission: 'find_parts|create_stock_transfer', hideIf: 'view_dashboard', icon: LayoutDashboard },
  { to: '/petty-cash', label: 'Petty Cash', permission: 'view_petty_cash', icon: Wallet },
  { to: '/invoices', label: 'Invoices', permission: 'create_invoice', icon: Receipt },
  { to: '/whatsapp-orders', label: 'WhatsApp Orders', permission: 'manage_orders', icon: MessageCircle },
  // Hidden from everyone but Admins while it is switched off in Settings.
  { to: '/stock-in', label: 'Stock In', permission: 'stock_in|manage_stock_in', feature: 'stock_in', icon: PackagePlus },
  { to: '/products', label: 'Inventory', permission: 'manage_products', icon: Package },
  { to: '/brands', label: 'Brands & Vehicles', permission: 'manage_products', icon: Car },
  { to: '/customers', label: 'Customers', permission: 'manage_customers', icon: Users },
  { to: '/suppliers', label: 'Suppliers & Purchases', permission: 'manage_suppliers', icon: Truck },
  { to: '/stores', label: 'Stores & Outlets', permission: 'manage_stores', icon: Store },
  { to: '/stock-transfers', label: 'Stock Transfers', permission: 'manage_stock|create_stock_transfer', icon: ArrowLeftRight },
  { to: '/stock-from-accounts', label: 'From Accounts', permission: 'manage_stock', icon: PackageCheck },
  { to: '/shipments', label: 'Shipments', permission: 'manage_shipments', icon: Ship },
  { to: '/reports', label: 'Reports', permission: 'view_reports', icon: BarChart3 },
  { to: '/users', label: 'Users', permission: 'manage_users', icon: UserCheck },
  { to: '/roles', label: 'Roles & Permissions', permission: 'manage_roles', icon: Shield },
  { to: '/activity-log', label: 'Activity Log', role: 'Admin', icon: History },
  { to: '/settings', label: 'Settings', icon: Settings },
]

/** Phone tab bar: the first four of these the user can open, then "More". Short labels fit five tabs. */
const TAB_ORDER = ['/', '/staff-dashboard', '/invoices', '/stock-in', '/products', '/petty-cash', '/whatsapp-orders', '/customers', '/stock-transfers', '/reports']
const TAB_LABELS = { '/': 'Home', '/staff-dashboard': 'Home', '/products': 'Inventory', '/whatsapp-orders': 'Orders', '/stock-transfers': 'Transfers' }

/** Everything in the menu, as a grid in a bottom sheet (phones). */
function MoreSheet({ items, user, onLogout, onClose }) {
  useScrollLock()
  const swipe = useSwipeToClose(onClose)
  return (
    <div className="fixed inset-0 z-50 flex items-end bg-black/50 backdrop-blur-xs md:hidden" onClick={(e) => e.target === e.currentTarget && onClose()}>
      <div
        role="dialog"
        aria-modal="true"
        aria-label="Menu"
        style={swipe.style}
        className="sheet-in max-h-[88dvh] w-full overflow-y-auto rounded-t-3xl border-t border-[var(--line)] bg-[var(--surface)] px-4 pb-[calc(1rem+env(safe-area-inset-bottom))] shadow-2xl transition-transform"
      >
        <div {...swipe.handlers} className="sticky top-0 z-10 -mx-4 bg-[var(--surface)] px-4 pb-3 pt-2">
          <div className="mx-auto mb-3 h-1.5 w-10 rounded-full bg-[var(--line)]" aria-hidden="true" />
          <div className="flex items-center justify-between gap-3">
            <div className="flex min-w-0 items-center gap-3">
              <div className="flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-full border border-[var(--line)] bg-white p-1">
                <img src={logo} alt="" className="h-full w-full rounded-full object-contain" />
              </div>
              <div className="min-w-0">
                <p className="truncate text-sm font-bold">{user?.name}</p>
                <p className="truncate text-xs text-[var(--muted)]">{user?.roles?.[0]}</p>
              </div>
            </div>
            <button onClick={onClose} className="flex h-9 w-9 items-center justify-center rounded-full text-[var(--muted)] hover:bg-[var(--paper)]" aria-label="Close menu">
              <X className="h-5 w-5" />
            </button>
          </div>
        </div>
        <nav className="grid grid-cols-3 gap-2 pt-1">
          {items.map((item) => {
            const Icon = item.icon
            return (
              <NavLink
                key={item.to}
                to={item.to}
                end={item.end}
                onClick={onClose}
                className={({ isActive }) =>
                  clsx(
                    'flex min-h-[86px] flex-col items-center justify-center gap-2 rounded-2xl border px-2 py-3 text-center text-xs font-semibold leading-tight transition active:scale-[.97]',
                    isActive ? 'border-[var(--accent)] bg-[var(--accent-soft)] text-[var(--accent)]' : 'border-[var(--line)] text-[var(--ink)] hover:bg-[var(--paper)]'
                  )
                }
              >
                <Icon className="h-5 w-5" />
                <span>{item.label}</span>
              </NavLink>
            )
          })}
        </nav>
        <button
          onClick={onLogout}
          className="mt-4 flex w-full items-center justify-center gap-2 rounded-xl border border-[var(--line)] py-3 text-sm font-bold text-[var(--critical)] hover:bg-[var(--critical-soft)]"
        >
          <LogOut className="h-4 w-4" /> Log out
        </button>
        <SoftwareCredit className="mt-4 w-full justify-center" />
      </div>
    </div>
  )
}

function ThemeToggle() {
  const { theme, toggleTheme } = useTheme()
  return (
    <button
      onClick={toggleTheme}
      className="flex items-center gap-1.5 rounded-full border border-[var(--line)] bg-[var(--surface)] px-3 py-1.5 text-xs font-semibold text-[var(--ink)] hover:bg-[var(--paper)] transition"
      aria-label="Toggle theme"
    >
      {theme === 'dark' ? <Moon className="h-3.5 w-3.5 text-amber-400" /> : <Sun className="h-3.5 w-3.5 text-amber-500" />}
      <span className="hidden sm:inline">{theme === 'dark' ? 'Dark' : 'Light'}</span>
    </button>
  )
}

export function AppShell() {
  const { user, can, logout, hasRole } = useAuth()
  const [mobileOpen, setMobileOpen] = useState(false)
  const [showLogoutConfirm, setShowLogoutConfirm] = useState(false)
  const [loggingOut, setLoggingOut] = useState(false)
  const [collapsed, setCollapsed] = useState(() => {
    try {
      return localStorage.getItem('jms_sidebar_collapsed') === 'true'
    } catch {
      return false
    }
  })
  const location = useLocation()

  const { data: maintenanceInfo } = useQuery({
    queryKey: ['maintenance-status'],
    queryFn: () => api.get('/maintenance-status').then((r) => r.data),
    refetchInterval: 30000,
  })

  const handleConfirmLogout = async () => {
    try {
      setLoggingOut(true)
      await logout()
    } finally {
      setLoggingOut(false)
      setShowLogoutConfirm(false)
    }
  }

  const toggleCollapse = () => {
    setCollapsed((prev) => {
      const next = !prev
      try {
        localStorage.setItem('jms_sidebar_collapsed', String(next))
      } catch {
        // ignore storage errors
      }
      return next
    })
  }

  // Auto-close mobile drawer on navigation
  useEffect(() => {
    setMobileOpen(false)
  }, [location.pathname])

  const visibleNavItems = NAV.filter(
    (item) =>
      (!item.permission || can(item.permission)) &&
      (!item.hideIf || !can(item.hideIf)) &&
      (!item.feature || user?.features?.[item.feature] !== false || (hasRole ? hasRole('Admin') : false)) &&
      (!item.role || (hasRole ? hasRole(item.role) : user?.roles?.includes(item.role)))
  )

  const tabs = TAB_ORDER.map((to) => visibleNavItems.find((item) => item.to === to)).filter(Boolean).slice(0, 4)
  const moreActive = !tabs.some((t) => (t.end ? location.pathname === t.to : location.pathname.startsWith(t.to)))

  return (
    <div className="flex min-h-screen bg-[var(--paper)] text-[var(--ink)]">
      {/* Desktop Sidebar */}
      <aside
        className={clsx(
          'hidden shrink-0 flex-col border-r border-[var(--line)] bg-[var(--surface)] sticky top-0 h-screen transition-all duration-300 ease-in-out md:flex z-30',
          collapsed ? 'w-20 p-3' : 'w-64 p-5'
        )}
      >
        {/* Sidebar Brand Header */}
        <div
          className={clsx(
            'mb-6 flex items-center transition-all duration-300',
            collapsed ? 'flex-col gap-2.5 justify-center' : 'justify-between gap-3'
          )}
        >
          <div className="flex items-center gap-3 overflow-hidden">
            <div className="flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-full bg-white p-1 border border-[var(--line)] shadow-xs">
              <img src={logo} alt="Janatha Motors" className="h-full w-full object-contain rounded-full" />
            </div>
            {!collapsed && (
              <div className="truncate min-w-0">
                <p className="text-sm font-extrabold leading-tight tracking-tight truncate">Janatha Motors</p>
                <p className="text-xs text-[var(--muted)] truncate">Invoice & Inventory</p>
              </div>
            )}
          </div>

          {/* Collapse/Expand Toggle Button */}
          <button
            onClick={toggleCollapse}
            className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-[var(--line)] text-[var(--muted)] hover:bg-[var(--paper)] hover:text-[var(--ink)] transition"
            title={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
            aria-label={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
          >
            {collapsed ? <PanelLeftOpen className="h-4 w-4" /> : <PanelLeftClose className="h-4 w-4" />}
          </button>
        </div>

        {/* Navigation Links */}
        <nav className="flex flex-col gap-1.5 flex-1 overflow-y-auto pr-0.5">
          {visibleNavItems.map((item) => {
            const Icon = item.icon
            return (
              <NavLink
                key={item.to}
                to={item.to}
                end={item.end}
                className={({ isActive }) =>
                  clsx(
                    'group relative flex items-center rounded-xl text-sm font-semibold transition',
                    collapsed ? 'justify-center p-3' : 'gap-3 px-3.5 py-2.5',
                    isActive
                      ? 'bg-[var(--accent-soft)] text-[var(--accent)] font-bold shadow-xs'
                      : 'text-[var(--muted)] hover:bg-[var(--paper)] hover:text-[var(--ink)]'
                  )
                }
              >
                <Icon className={clsx('shrink-0', collapsed ? 'h-5 w-5' : 'h-4 w-4')} />
                {!collapsed ? (
                  <span className="truncate">{item.label}</span>
                ) : (
                  /* Floating Tooltip when Collapsed */
                  <span className="pointer-events-none absolute left-full ml-3.5 z-50 hidden rounded-md bg-[var(--ink)] px-2.5 py-1 text-xs font-semibold text-[var(--surface)] shadow-lg whitespace-nowrap group-hover:block">
                    {item.label}
                  </span>
                )}
              </NavLink>
            )
          })}
        </nav>

        {/* Sidebar Footer (User details or quick logout) */}
        <div className="pt-3 mt-2 border-t border-[var(--line)]">
          {!collapsed ? (
            <div className="flex items-center justify-between gap-2">
              <div className="truncate min-w-0">
                <p className="text-xs font-bold leading-tight truncate">{user?.name}</p>
                <p className="text-[11px] text-[var(--muted)] truncate">{user?.roles?.[0]}</p>
              </div>
              <button
                onClick={() => setShowLogoutConfirm(true)}
                className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-[var(--muted)] hover:bg-[var(--paper)] hover:text-[var(--critical)] transition"
                title="Log out"
                aria-label="Log out"
              >
                <LogOut className="h-4 w-4" />
              </button>
            </div>
          ) : (
            <div className="flex justify-center">
              <button
                onClick={() => setShowLogoutConfirm(true)}
                className="group relative flex h-9 w-9 items-center justify-center rounded-xl text-[var(--muted)] hover:bg-[var(--paper)] hover:text-[var(--critical)] transition"
                aria-label="Log out"
              >
                <LogOut className="h-4.5 w-4.5" />
                <span className="pointer-events-none absolute left-full ml-3.5 z-50 hidden rounded-md bg-[var(--ink)] px-2.5 py-1 text-xs font-semibold text-[var(--surface)] shadow-lg whitespace-nowrap group-hover:block">
                  Log out ({user?.name})
                </span>
              </button>
            </div>
          )}
          <div className={clsx('mt-3 flex', collapsed ? 'justify-center' : '')}>
            <SoftwareCredit compact={collapsed} />
          </div>
        </div>
      </aside>

      {mobileOpen && (
        <MoreSheet
          items={visibleNavItems}
          user={user}
          onClose={() => setMobileOpen(false)}
          onLogout={() => {
            setMobileOpen(false)
            setShowLogoutConfirm(true)
          }}
        />
      )}

      {/* Main Content Area */}
      <div className="flex min-w-0 flex-1 flex-col">
        {maintenanceInfo?.maintenance_mode && (
          <div className="bg-amber-500 text-amber-950 px-4 py-2 text-xs font-bold flex items-center justify-between border-b border-amber-600/30 shrink-0 z-30 shadow-xs">
            <div className="flex items-center gap-2">
              <span className="relative flex h-2 w-2">
                <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-amber-900 opacity-75"></span>
                <span className="relative inline-flex rounded-full h-2 w-2 bg-amber-950"></span>
              </span>
              <AlertTriangle className="h-4 w-4 shrink-0 text-amber-950" />
              <span>MAINTENANCE MODE ACTIVE — Non-admin users are locked out and sessions terminated.</span>
            </div>
            {can('manage_settings') && (
              <Link to="/settings" className="underline hover:text-black shrink-0 ml-3">
                Manage in Settings →
              </Link>
            )}
          </div>
        )}

        <header className="sticky top-0 z-20 flex items-center justify-between gap-2 border-b border-[var(--line)] bg-[var(--surface)]/90 backdrop-blur-md px-4 pb-3 pt-[calc(0.75rem+env(safe-area-inset-top))] sm:px-6 sm:py-3.5">
          <div className="flex min-w-0 items-center gap-3">
            {/* Mobile Open Drawer Button */}

            {/* Mobile Brand Title */}
            <div className="flex min-w-0 items-center gap-2 md:hidden">
              <img src={logo} alt="Janatha Motors" className="h-8 w-8 shrink-0 rounded-full border border-[var(--line)] bg-white object-contain p-0.5" />
              <span className="truncate text-[15px] font-extrabold tracking-tight">Janatha Motors</span>
            </div>
          </div>

          <div className="flex shrink-0 items-center gap-3">
            <div className="flex items-center gap-1.5 sm:gap-2">
              <InstallAppButton />
              <NetworkStatusPill />
              <RefreshButton />
              <ThemeToggle />
            </div>
          </div>
        </header>

        <main className="flex-1 overflow-y-auto p-4 pb-[calc(5.5rem+env(safe-area-inset-bottom))] sm:p-6 md:pb-6">
          <NetworkBanners />
          {localStorage.getItem('jms_weak_password') === '1' && location.pathname !== '/settings' && (
            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[var(--critical)] bg-[var(--critical-soft)] px-4 py-3 text-sm font-semibold text-[var(--critical)]">
              <span>You signed in with a well-known default password. Change it now to keep the system safe.</span>
              <Link to="/settings" className="rounded-lg bg-[var(--critical)] px-3 py-1.5 text-xs font-bold text-white hover:opacity-90">
                Change password
              </Link>
            </div>
          )}
          <Outlet />
        </main>
      </div>

      {/* Phone tab bar (the installed app's main navigation) */}
      <nav
        className="fixed inset-x-0 bottom-0 z-30 border-t border-[var(--line)] bg-[var(--surface)]/95 pb-[env(safe-area-inset-bottom)] backdrop-blur-md md:hidden"
        aria-label="Main"
      >
        <div className="mx-auto grid max-w-lg" style={{ gridTemplateColumns: `repeat(${tabs.length + 1}, minmax(0, 1fr))` }}>
          {tabs.map((item) => {
            const Icon = item.icon
            return (
              <NavLink
                key={item.to}
                to={item.to}
                end={item.end}
                className={({ isActive }) =>
                  clsx(
                    'flex flex-col items-center gap-1 pb-2 pt-2.5 text-[11px] font-semibold transition active:scale-95',
                    isActive ? 'text-[var(--accent)]' : 'text-[var(--muted)]'
                  )
                }
              >
                {({ isActive }) => (
                  <>
                    <span className={clsx('flex h-7 w-12 items-center justify-center rounded-full transition', isActive && 'bg-[var(--accent-soft)]')}>
                      <Icon className="h-5 w-5" />
                    </span>
                    <span className="max-w-full truncate px-1">{TAB_LABELS[item.to] ?? item.label}</span>
                  </>
                )}
              </NavLink>
            )
          })}
          <button
            onClick={() => setMobileOpen(true)}
            className={clsx('flex flex-col items-center gap-1 pb-2 pt-2.5 text-[11px] font-semibold transition active:scale-95', moreActive ? 'text-[var(--accent)]' : 'text-[var(--muted)]')}
            aria-label="More pages"
          >
            <span className={clsx('flex h-7 w-12 items-center justify-center rounded-full', moreActive && 'bg-[var(--accent-soft)]')}>
              <LayoutGrid className="h-5 w-5" />
            </span>
            <span>More</span>
          </button>
        </div>
      </nav>

      {/* Logout Confirmation Dialog */}
      {showLogoutConfirm && (
        <div
          className="fixed inset-0 z-50 flex items-end justify-center bg-black/50 backdrop-blur-xs sm:items-center sm:p-4"
          onClick={() => !loggingOut && setShowLogoutConfirm(false)}
        >
          <div
            className="sheet-in w-full rounded-t-3xl border border-[var(--line)] bg-[var(--surface)] p-6 pb-[calc(1.5rem+env(safe-area-inset-bottom))] shadow-2xl sm:max-w-sm sm:rounded-2xl sm:pb-6"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center gap-3.5 mb-4">
              <div className="flex h-12 w-12 shrink-0 items-center justify-center overflow-hidden rounded-full bg-white p-1 border border-[var(--line)] shadow-xs">
                <img src={logo} alt="Janatha Motors" className="h-full w-full object-contain rounded-full" />
              </div>
              <div>
                <h3 className="text-base font-bold text-[var(--ink)]">Log Out</h3>
                <p className="text-xs text-[var(--muted)]">Sign out of Janatha Motors</p>
              </div>
            </div>

            <p className="text-sm text-[var(--muted)] leading-relaxed mb-4">
              Are you sure you want to log out? Any unsaved changes in current forms will be lost.
            </p>

            {user && (
              <div className="mb-5 rounded-xl border border-[var(--line)] bg-[var(--paper)] p-3 text-xs">
                <p className="font-semibold text-[var(--ink)]">{user.name}</p>
                <p className="text-[var(--muted)] truncate">{user.username || user.email || user.roles?.[0]}</p>
              </div>
            )}

            <div className="flex items-center justify-end gap-2.5">
              <button
                type="button"
                disabled={loggingOut}
                onClick={() => setShowLogoutConfirm(false)}
                className="rounded-lg border border-[var(--line)] px-4 py-2 text-sm font-semibold text-[var(--ink)] hover:bg-[var(--paper)] transition disabled:opacity-50"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={loggingOut}
                onClick={handleConfirmLogout}
                className="flex items-center gap-1.5 rounded-lg bg-[var(--critical)] px-4 py-2 text-sm font-semibold text-white hover:opacity-90 transition disabled:opacity-50 shadow-xs"
              >
                <LogOut className="h-4 w-4" />
                <span>{loggingOut ? 'Logging out…' : 'Log out'}</span>
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
