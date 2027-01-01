import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ThemeProvider } from './context/ThemeContext'
import { AuthProvider, useAuth } from './context/AuthContext'
import { NetworkProvider } from './context/NetworkContext'
import { ProtectedRoute } from './components/ProtectedRoute'
import { AppShell } from './components/AppShell'
import { LoginPage } from './pages/LoginPage'
import { DashboardPage } from './pages/DashboardPage'
import { ProductsPage } from './pages/ProductsPage'
import { BrandsPage } from './pages/BrandsPage'
import { CustomersPage } from './pages/CustomersPage'
import { CustomerDetailPage } from './pages/CustomerDetailPage'
import { SuppliersPage } from './pages/SuppliersPage'
import { InvoicesPage } from './pages/InvoicesPage'
import { InvoiceCreatePage } from './pages/InvoiceCreatePage'
import { InvoiceDetailPage } from './pages/InvoiceDetailPage'
import { PettyCashPage } from './pages/PettyCashPage'
import { StaffDashboardPage } from './pages/StaffDashboardPage'
import { UsersPage } from './pages/UsersPage'
import { RolesPage } from './pages/RolesPage'
import { SettingsPage } from './pages/SettingsPage'
import { StoresPage } from './pages/StoresPage'
import { StockInPage } from './pages/StockInPage'
import { StockTransfersPage } from './pages/StockTransfersPage'
import { IncomingStockPage } from './pages/IncomingStockPage'
import { ShipmentsPage } from './pages/ShipmentsPage'
import { WhatsappOrdersPage } from './pages/WhatsappOrdersPage'
import { ReportsPage } from './pages/ReportsPage'
import { ActivityLogPage } from './pages/ActivityLogPage'
import { DialogHost } from './components/DialogHost'

const queryClient = new QueryClient({
  defaultOptions: { queries: { retry: 1, refetchOnWindowFocus: false } },
})

// After login, go to the first page this user may open (Cashiers have no Dashboard).
const HOME_PAGES = [
  ['view_dashboard', '/dashboard'],
  ['create_invoice', '/invoices'],
  ['manage_orders', '/whatsapp-orders'],
  ['manage_products', '/products'],
  ['manage_stock', '/stock-transfers'],
  ['manage_customers', '/customers'],
  ['manage_suppliers', '/suppliers'],
  ['manage_shipments', '/shipments'],
  ['view_reports', '/reports'],
  ['find_parts|create_stock_transfer', '/staff-dashboard'],
  ['view_petty_cash', '/petty-cash'],
]

function HomeRedirect() {
  const { can } = useAuth()
  const target = HOME_PAGES.find(([permission]) => can(permission))?.[1] ?? '/settings'
  return <Navigate to={target} replace />
}

function NotFound() {
  return (
    <div className="flex h-screen flex-col items-center justify-center gap-2 text-center">
      <p className="text-lg font-semibold text-[var(--ink)]">Page not found</p>
      <p className="text-sm text-[var(--muted)]">Check the address or use the navigation.</p>
    </div>
  )
}

export default function App() {
  return (
    <QueryClientProvider client={queryClient}>
      <ThemeProvider>
        <AuthProvider>
          <NetworkProvider>
          <BrowserRouter>
            <Routes>
              <Route path="/login" element={<LoginPage />} />

              <Route element={<ProtectedRoute />}>
                <Route element={<AppShell />}>
                  <Route path="/" element={<HomeRedirect />} />
                  <Route element={<ProtectedRoute permission="view_dashboard" />}>
                    <Route path="/dashboard" element={<DashboardPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="find_parts|create_stock_transfer" />}>
                    <Route path="/staff-dashboard" element={<StaffDashboardPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="create_invoice" />}>
                    <Route path="/invoices" element={<InvoicesPage />} />
                    <Route path="/invoices/new" element={<InvoiceCreatePage />} />
                    <Route path="/invoices/:id/edit" element={<InvoiceCreatePage />} />
                    <Route path="/invoices/:id" element={<InvoiceDetailPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="view_petty_cash" />}>
                    <Route path="/petty-cash" element={<PettyCashPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="manage_products" />}>
                    <Route path="/products" element={<ProductsPage />} />
                    <Route path="/brands" element={<BrandsPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="manage_customers" />}>
                    <Route path="/customers" element={<CustomersPage />} />
                    <Route path="/customers/:id" element={<CustomerDetailPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="manage_suppliers" />}>
                    <Route path="/suppliers" element={<SuppliersPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="manage_stores" />}>
                    <Route path="/stores" element={<StoresPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="stock_in|manage_stock_in" />}>
                    <Route path="/stock-in" element={<StockInPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="manage_stock|create_stock_transfer" />}>
                    <Route path="/stock-transfers" element={<StockTransfersPage />} />
                  </Route>
                  <Route element={<ProtectedRoute permission="manage_stock" />}>
                    <Route path="/stock-from-accounts" element={<IncomingStockPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="view_reports" />}>
                    <Route path="/reports" element={<ReportsPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="manage_orders" />}>
                    <Route path="/whatsapp-orders" element={<WhatsappOrdersPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="manage_shipments" />}>
                    <Route path="/shipments" element={<ShipmentsPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="manage_users" />}>
                    <Route path="/users" element={<UsersPage />} />
                  </Route>

                  <Route element={<ProtectedRoute role="Admin" />}>
                    <Route path="/activity-log" element={<ActivityLogPage />} />
                  </Route>

                  <Route element={<ProtectedRoute permission="manage_roles" />}>
                    <Route path="/roles" element={<RolesPage />} />
                  </Route>

                  <Route path="/settings" element={<SettingsPage />} />
                </Route>
              </Route>

              <Route path="*" element={<NotFound />} />
            </Routes>
          </BrowserRouter>
          </NetworkProvider>
        </AuthProvider>
        <DialogHost />
      </ThemeProvider>
    </QueryClientProvider>
  )
}
