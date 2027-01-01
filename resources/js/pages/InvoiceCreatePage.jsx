import { useMemo, useState, useRef, useEffect } from 'react'
import { useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { useMutation, useQuery } from '@tanstack/react-query'
import {
  User,
  Phone,
  Car,
  Calendar,
  Package,
  CreditCard,
  Plus,
  Trash2,
  Search,
  FileText,
  X,
  Save,
  AlertTriangle,
  MapPin,
} from 'lucide-react'
import { api, apiErrorMessage } from '../lib/api'
import { codeFromQr } from '../lib/qr'
import { searchProducts } from '../lib/productSearch'
import { useAllProducts } from '../lib/useAllProducts'
import { Button, Card, PageHeader } from '../components/ui'
import { CustomerSelect } from '../components/CustomerSelect'
import { PaymentReferenceModal, needsReference } from '../components/PaymentReferenceModal'

const blankLine = { product_id: '', new_product_name: '', product_name: '', product_data: null, quantity: 1, unit_price: '', discount: 0 }

/**
 * Customer Auto-suggest Input Component with clean Lucide icons
 */
function CustomerSearchInput({ customers, customerName, onSelectCustomer, onNameChange }) {
  const [query, setQuery] = useState(customerName || '')
  const [isOpen, setIsOpen] = useState(false)
  const wrapperRef = useRef(null)

  useEffect(() => {
    setQuery(customerName || '')
  }, [customerName])

  const filteredCustomers = useMemo(() => {
    if (!query.trim()) return []
    const q = query.toLowerCase()
    return customers
      .filter((c) => c.name.toLowerCase().includes(q) || (c.phone && c.phone.includes(q)))
      .slice(0, 8)
  }, [customers, query])

  useEffect(() => {
    function handleClickOutside(e) {
      if (wrapperRef.current && !wrapperRef.current.contains(e.target)) {
        setIsOpen(false)
      }
    }
    document.addEventListener('mousedown', handleClickOutside)
    return () => document.removeEventListener('mousedown', handleClickOutside)
  }, [])

  function handleInputChange(e) {
    const val = e.target.value
    setQuery(val)
    onNameChange(val)
    setIsOpen(true)
  }

  return (
    <div ref={wrapperRef} className="relative">
      <label className="mb-1.5 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-[var(--muted)]">
        <User className="h-3.5 w-3.5 text-[var(--accent)]" />
        <span>Customer Name</span>
      </label>

      <div className="relative flex items-center">
        <input
          type="text"
          placeholder="Search customer name or phone…"
          value={query}
          onChange={handleInputChange}
          onFocus={() => setIsOpen(true)}
          className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-3.5 py-2.5 text-sm font-medium text-[var(--ink)] placeholder-[var(--muted)] transition focus:border-[var(--accent)] focus:bg-[var(--surface)] focus:outline-none focus:ring-2 focus:ring-[var(--accent-soft)]"
        />
        {query && (
          <button
            type="button"
            onClick={() => {
              setQuery('')
              onNameChange('')
            }}
            className="absolute right-3 text-[var(--muted)] hover:text-[var(--ink)]"
          >
            <X className="h-4 w-4" />
          </button>
        )}
      </div>

      {isOpen && filteredCustomers.length > 0 && (
        <ul className="absolute left-0 right-0 z-50 mt-1.5 max-h-60 overflow-y-auto rounded-xl border border-[var(--line)] bg-[var(--surface)] p-1.5 shadow-xl">
          {filteredCustomers.map((customer) => (
            <li
              key={customer.id}
              onClick={() => {
                onSelectCustomer(customer)
                setIsOpen(false)
              }}
              className="flex cursor-pointer items-center justify-between rounded-lg px-3 py-2 text-sm transition hover:bg-[var(--accent-soft)] hover:text-[var(--accent)]"
            >
              <span className="font-semibold text-[var(--ink)]">{customer.name}</span>
              {customer.phone && <span className="font-mono text-xs text-[var(--muted)]">{customer.phone}</span>}
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}

/**
 * Product Auto-suggest Input Component with Item No / Part No / Item Code search
 */
function ProductSearchInput({ products, productsLoading, line, index, onSelectProduct, onClearProduct, onCreateNew }) {
  const [query, setQuery] = useState(line.product_name || '')
  const [isOpen, setIsOpen] = useState(false)
  const wrapperRef = useRef(null)

  useEffect(() => {
    setQuery(line.product_name || '')
  }, [line.product_name])

  const filteredProducts = useMemo(() => {
    if (!query.trim() || line.product_id || line.new_product_name) return []
    const scanned = codeFromQr(query)
    if (scanned !== query) {
      // A scanned QR label: match its Item Code exactly.
      return products.filter((p) => p.item_code?.toLowerCase() === scanned.toLowerCase())
    }
    return searchProducts(products, query).slice(0, 30)
  }, [products, query, line.product_id, line.new_product_name])
  const isScan = codeFromQr(query) !== query
  const isPicked = Boolean(line.product_id || line.new_product_name)

  useEffect(() => {
    function handleClickOutside(e) {
      if (wrapperRef.current && !wrapperRef.current.contains(e.target)) {
        setIsOpen(false)
      }
    }
    document.addEventListener('mousedown', handleClickOutside)
    return () => document.removeEventListener('mousedown', handleClickOutside)
  }, [])

  return (
    <div ref={wrapperRef} className="relative w-full">
      <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
        Select Product / Part
      </label>

      <div className="relative flex items-center">
        <div className="pointer-events-none absolute left-3 text-[var(--muted)]">
          <Search className="h-4 w-4" />
        </div>

        <input
          type="text"
          placeholder="Type item no, part no, item code, name, or vehicle model…"
          value={query}
          onChange={(e) => {
            setQuery(e.target.value)
            if (isPicked) onClearProduct(index)
            setIsOpen(true)
          }}
          onFocus={() => setIsOpen(true)}
          className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] pl-9 pr-8 py-2.5 text-sm font-semibold text-[var(--ink)] placeholder-[var(--muted)] focus:border-[var(--accent)] focus:bg-[var(--surface)] focus:outline-none"
        />

        {isPicked && (
          <button
            type="button"
            onClick={() => {
              setQuery('')
              onClearProduct(index)
            }}
            className="absolute right-2.5 rounded-md p-1 text-[var(--muted)] hover:bg-[var(--line)] hover:text-[var(--ink)]"
          >
            <X className="h-4 w-4" />
          </button>
        )}
      </div>

      {line.new_product_name && (
        <p className="mt-1 text-[11px] font-semibold text-[var(--accent)]">
          New item — enter its selling price; it will be added to Inventory when the invoice is saved.
        </p>
      )}

      {isOpen && !isPicked && query.trim() && (filteredProducts.length > 0 || !isScan) && (
        <ul className="absolute left-0 right-0 z-50 mt-1.5 max-h-64 overflow-y-auto rounded-xl border border-[var(--line)] bg-[var(--surface)] p-1.5 shadow-2xl">
          {filteredProducts.length === 0 && (
            <li className="px-3 py-2 text-xs text-[var(--muted)]">
              {productsLoading
                ? 'Loading products…'
                : products.length === 0
                  ? 'The product list is not on this device. Go online and open this page once.'
                  : 'No matching product in inventory.'}
            </li>
          )}
          {filteredProducts.map((product) => (
            <li
              key={product.id}
              onClick={() => {
                onSelectProduct(index, product)
                setIsOpen(false)
              }}
              className="flex cursor-pointer items-center justify-between rounded-lg px-3 py-2.5 text-sm transition hover:bg-[var(--accent-soft)]"
            >
              <div className="flex flex-col">
                <span className="font-bold text-[var(--ink)]">{product.name}</span>
                <span className="text-xs text-[var(--muted)]">
                  Item No: <strong className="font-mono text-[var(--ink)]">{product.item_no}</strong>
                  {product.item_code && <> • Code: <strong className="font-mono text-[var(--ink)]">{product.item_code}</strong></>}
                  {product.part_no && <> • Part No: <strong className="font-mono text-[var(--ink)]">{product.part_no}</strong></>}
                  {product.brand && ` • Brand: ${product.brand.name}`}
                </span>
                {(product.store_stock?.length > 0 || product.shelf_location) && (
                  <span className="mt-1 flex flex-wrap gap-1">
                    {product.shelf_location && !product.store_stock?.some((st) => st.store_id === product.store_id) && (
                      <span className="inline-flex items-center gap-1 rounded border border-[var(--line)] bg-[var(--paper)] px-1.5 py-0.5 font-mono text-[10px] font-bold text-[var(--muted)]">
                        <MapPin className="h-3 w-3" />
                        {product.store?.code ? `${product.store.code} · ` : ''}{product.shelf_location}
                      </span>
                    )}
                    {product.store_stock?.map((st) => (
                      <span
                        key={st.store_id}
                        title={st.name}
                        className={`inline-flex items-center gap-1 rounded border px-1.5 py-0.5 font-mono text-[10px] font-bold ${
                          st.quantity > 0
                            ? 'border-[var(--line)] bg-[var(--accent-soft)] text-[var(--accent)]'
                            : 'border-[var(--critical-soft)] bg-[var(--critical-soft)] text-[var(--critical)]'
                        }`}
                      >
                        <MapPin className="h-3 w-3" />
                        {st.code ?? st.name}: {st.quantity}
                        {st.store_id === product.store_id && product.shelf_location && ` · ${product.shelf_location}`}
                      </span>
                    ))}
                  </span>
                )}
              </div>
              <div className="flex flex-col items-end">
                <span className="font-mono font-bold text-[var(--accent)]">
                  LKR {Number(product.selling_price).toFixed(2)}
                </span>
                <span
                  className={`text-[10px] font-bold px-2 py-0.5 rounded-full ${
                    product.stock_on_hand > 0
                      ? 'bg-[var(--success-soft)] text-[var(--success)]'
                      : 'bg-[var(--critical-soft)] text-[var(--critical)]'
                  }`}
                >
                  {product.stock_on_hand > 0 ? `${product.stock_on_hand} in stock` : `Out of Stock${product.stock_on_hand < 0 ? ` (${product.stock_on_hand})` : ''}`}
                </span>
              </div>
            </li>
          ))}
          {!isScan && (
            <li
              onClick={() => {
                onCreateNew(index, query.trim())
                setIsOpen(false)
              }}
              className="mt-1 flex cursor-pointer items-center gap-2 rounded-lg border-t border-[var(--line)] px-3 py-2.5 text-sm font-semibold text-[var(--accent)] transition hover:bg-[var(--accent-soft)]"
            >
              <Plus className="h-4 w-4" />
              <span>Add “{query.trim()}” as a new item</span>
            </li>
          )}
        </ul>
      )}
    </div>
  )
}

export function InvoiceCreatePage() {
  const navigate = useNavigate()
  const { id } = useParams()
  const isEdit = Boolean(id)
  const [searchParams] = useSearchParams()

  const [customerId, setCustomerId] = useState('')
  const [customerName, setCustomerName] = useState('')
  const [customerPhone, setCustomerPhone] = useState('')
  const [vehicleNo, setVehicleNo] = useState('')
  const [vehicleModel, setVehicleModel] = useState('')
  const [vehicleYear, setVehicleYear] = useState('')

  const [lines, setLines] = useState([{ ...blankLine }])
  const [discount, setDiscount] = useState('0')
  // Tax-invoice (VAT bill) details
  const [customerTin, setCustomerTin] = useState('')
  const [customerAddress, setCustomerAddress] = useState('')
  const [deliveryDate, setDeliveryDate] = useState(new Date().toISOString().slice(0, 10))
  const [placeOfSupply, setPlaceOfSupply] = useState('')
  const [paymentMode, setPaymentMode] = useState(searchParams.get('type') === 'credit' ? 'credit' : 'cash')
  const [additionalInfo, setAdditionalInfo] = useState('')
  const [paidAmount, setPaidAmount] = useState('0')
  // Bank transfer / cheque reference, asked for in a popup when the bill is saved.
  const [paymentReference, setPaymentReference] = useState(null)
  const [pendingPayload, setPendingPayload] = useState(null)
  // New sales invoices default to fully paid (the amount paid follows the total);
  // credit bills start unpaid, and an edited invoice takes its saved state.
  const [isFullyPaid, setIsFullyPaid] = useState(() => !isEdit && searchParams.get('type') !== 'credit')
  const [error, setError] = useState('')

  const customersQuery = useQuery({ queryKey: ['customers', 'all'], queryFn: () => api.get('/customers').then((r) => r.data) })
  const productsQuery = useAllProducts()
  const vehicleModelsQuery = useQuery({ queryKey: ['vehicle-models'], queryFn: () => api.get('/vehicle-models').then((r) => r.data) })
  const settingsQuery = useQuery({ queryKey: ['settings'], queryFn: () => api.get('/settings').then((r) => r.data) })

  const existingInvoiceQuery = useQuery({
    queryKey: ['invoices', id],
    queryFn: () => api.get(`/invoices/${id}`).then((r) => r.data),
    enabled: isEdit,
  })

  // Credit bills: a registered customer is mandatory (picked from the select dropdown).
  const isCredit = isEdit ? Boolean(existingInvoiceQuery.data?.is_credit) : searchParams.get('type') === 'credit'
  const selectedCustomer = customerId ? { id: customerId, name: customerName, phone: customerPhone } : null
  const billLabel = isCredit ? 'Credit Bill' : 'Invoice'

  const products = productsQuery.data?.data ?? []
  const customers = customersQuery.data?.data ?? []
  const vehicleModels = vehicleModelsQuery.data ?? []

  useEffect(() => {
    if (isEdit && existingInvoiceQuery.data) {
      const inv = existingInvoiceQuery.data
      setCustomerId(inv.customer_id ? String(inv.customer_id) : '')
      setCustomerName(inv.customer_name || inv.customer?.name || '')
      setCustomerPhone(inv.customer_phone || inv.customer?.phone || '')
      setVehicleNo(inv.vehicle_no || '')
      setVehicleModel(inv.vehicle_model || '')
      setVehicleYear(inv.vehicle_year || '')
      setDiscount(String(inv.discount || '0'))
      setCustomerTin(inv.customer_tin || '')
      setCustomerAddress(inv.customer_address || '')
      setDeliveryDate(String(inv.delivery_date || inv.created_at || '').slice(0, 10))
      setPlaceOfSupply(inv.place_of_supply || '')
      setPaymentMode(inv.payment_mode || (inv.is_credit ? 'credit' : 'cash'))
      const firstPayment = inv.payments?.[0]
      if (firstPayment?.reference_no) {
        setPaymentReference({
          reference_no: firstPayment.reference_no,
          bank_name: firstPayment.bank_name || '',
          cheque_date: String(firstPayment.cheque_date || '').slice(0, 10),
        })
      }
      setAdditionalInfo(inv.additional_info || '')

      setPaidAmount(String(inv.paid_amount || '0'))
      setIsFullyPaid(Number(inv.due_amount) <= 0)

      if (inv.items && inv.items.length > 0) {
        setLines(
          inv.items.map((item) => ({
            product_id: item.product_id,
            product_name: `${item.product?.name || ''} (${item.product?.item_no || ''})`,
            product_data: item.product,
            quantity: item.quantity,
            unit_price: String(item.unit_price),
            discount: item.discount || 0,
          }))
        )
      }
    }
  }, [isEdit, existingInvoiceQuery.data])

  const subtotal = useMemo(
    () => lines.reduce((sum, l) => sum + (Number(l.quantity) || 0) * (Number(l.unit_price) || 0) - (Number(l.discount) || 0), 0),
    [lines]
  )

  // Selling prices already include VAT, so the total is never increased — VAT is broken out of it.
  const total = subtotal - (Number(discount) || 0)
  const vatRate = Number(isEdit ? existingInvoiceQuery.data?.vat_rate : settingsQuery.data?.tax_rate) || 0
  const vatAmount = Math.max(0, total) * vatRate / (100 + vatRate)
  const valueOfSupply = Math.max(0, total) - vatAmount
  const money = (v) => v.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

  useEffect(() => {
    if (isFullyPaid) {
      setPaidAmount(Math.max(0, total).toFixed(2))
    }
  }, [isFullyPaid, total])
  const balanceDue = Math.max(0, total - (Number(paidAmount) || 0))

  const saveMutation = useMutation({
    mutationFn: (payload) => (isEdit ? api.put(`/invoices/${id}`, payload) : api.post('/invoices', payload)),
    // Offline: the bill is saved on this device and uploaded when back online.
    onSuccess: ({ data }) => (data?.offline ? navigate('/invoices', { state: { savedOffline: true } }) : navigate(`/invoices/${data.id}`)),
    onError: (err) => setError(apiErrorMessage(err, `Could not ${isEdit ? 'update' : 'create'} the invoice.`)),
  })

  function updateLine(index, patch) {
    setLines((prev) => prev.map((l, i) => (i === index ? { ...l, ...patch } : l)))
  }

  function addLine() {
    setLines((prev) => [...prev, { ...blankLine }])
  }

  function removeLine(index) {
    setLines((prev) => (prev.length > 1 ? prev.filter((_, i) => i !== index) : [{ ...blankLine }]))
  }

  function handleSelectCustomer(customer) {
    setCustomerId(customer.id)
    setCustomerName(customer.name)
    setCustomerPhone(customer.phone || '')
    if (customer.vehicle_no) setVehicleNo(customer.vehicle_no)
    if (customer.tin) setCustomerTin(customer.tin)
    if (customer.address) setCustomerAddress(customer.address)
  }

  function handleSelectProduct(index, product) {
    updateLine(index, {
      product_id: product.id,
      product_name: `${product.name} (${product.item_no})`,
      product_data: product,
      unit_price: product.selling_price,
    })
  }

  // An item not in inventory: invoiced by name and price, and created in Inventory on save.
  function handleCreateNew(index, name) {
    updateLine(index, {
      product_id: '',
      new_product_name: name,
      product_name: name,
      product_data: null,
      unit_price: '',
    })
  }

  function handleClearProduct(index) {
    updateLine(index, {
      new_product_name: '',
      product_id: '',
      product_name: '',
      product_data: null,
      unit_price: '',
    })
  }

  function handleSubmit(e) {
    e.preventDefault()
    setError('')

    const items = lines
      .filter((l) => (l.product_id || l.new_product_name) && Number(l.quantity) > 0)
      .map((l) => ({
        ...(l.product_id ? { product_id: Number(l.product_id) } : { new_product_name: l.new_product_name }),
        quantity: Number(l.quantity),
        unit_price: Number(l.unit_price),
        discount: Number(l.discount) || 0,
      }))

    if (items.length === 0) {
      setError('Please select at least one valid product line item.')
      return
    }

    const unpriced = lines.find((l) => l.new_product_name && !(Number(l.unit_price) > 0))
    if (unpriced) {
      setError(`Enter a selling price for the new item "${unpriced.new_product_name}".`)
      return
    }

    if (isCredit && !customerId) {
      setError('Please select a customer for this credit bill.')
      return
    }

    const payload = {
      customer_id: customerId || null,
      customer_name: customerName || null,
      customer_phone: customerPhone || null,
      vehicle_no: vehicleNo || null,
      vehicle_model: vehicleModel || null,
      vehicle_year: vehicleYear || null,
      discount: Number(discount) || 0,
      customer_tin: customerTin || null,
      customer_address: customerAddress || null,
      delivery_date: deliveryDate || null,
      place_of_supply: placeOfSupply || null,
      payment_mode: paymentMode || null,
      additional_info: additionalInfo || null,
      paid_amount: Number(paidAmount) || 0,
      is_credit: isCredit,
      items,
    }

    // A bank transfer or cheque taken now asks for its reference number first.
    if (!isCredit && needsReference(paymentMode) && Number(paidAmount) > 0) {
      setPendingPayload(payload)
      return
    }
    saveMutation.mutate(payload)
  }

  function saveWithReference(ref) {
    setError('')
    setPaymentReference(ref)
    saveMutation.mutate({
      ...pendingPayload,
      payment_reference_no: ref.reference_no,
      payment_bank_name: ref.bank_name || null,
      payment_cheque_date: ref.cheque_date || null,
    })
  }

  return (
    <div className="max-w-7xl mx-auto pb-12">
      <PageHeader
        title={isEdit ? `Edit ${billLabel} #${existingInvoiceQuery.data?.invoice_no || ''}` : isCredit ? 'New Credit Bill' : 'New Sales Invoice'}
        description={
          isEdit
            ? `Update customer details, vehicle information, or item quantities for this ${billLabel.toLowerCase()}.`
            : isCredit
              ? 'Sell on credit to a registered customer. The unpaid balance is added to their account.'
              : 'Create a new spare parts invoice with instant product lookup & vehicle details.'
        }
      />

      <form onSubmit={handleSubmit} className="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
        {/* Main Left Column (Customer & Vehicle Info + Line Items Table) */}
        <div className="lg:col-span-8 flex flex-col gap-6">
          {/* Card 1: Customer & Vehicle Information */}
          <Card className="p-6">
            <div className="mb-4 flex items-center justify-between border-b border-[var(--line)] pb-3">
              <h2 className="text-base font-bold text-[var(--ink)] flex items-center gap-2">
                <FileText className="h-5 w-5 text-[var(--accent)]" />
                <span>Customer & Vehicle Details</span>
              </h2>
              <span className={`text-xs ${isCredit ? 'font-semibold text-[var(--critical)]' : 'text-[var(--muted)]'}`}>
                {isCredit ? 'Customer is required for credit bills' : 'Optional for walk-in sales'}
              </span>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-12 gap-4">
              <div className="md:col-span-6">
                {isCredit ? (
                  <CustomerSelect
                    required
                    value={selectedCustomer}
                    invalid={Boolean(error) && !customerId}
                    onChange={(customer) => {
                      if (customer) {
                        handleSelectCustomer(customer)
                      } else {
                        setCustomerId('')
                        setCustomerName('')
                        setCustomerPhone('')
                      }
                    }}
                  />
                ) : (
                  <CustomerSearchInput
                    customers={customers}
                    customerName={customerName}
                    onSelectCustomer={handleSelectCustomer}
                    onNameChange={(name) => {
                      setCustomerId('')
                      setCustomerName(name)
                    }}
                  />
                )}
              </div>

              <div className="md:col-span-6">
                <label className="mb-1.5 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-[var(--muted)]">
                  <Phone className="h-3.5 w-3.5 text-[var(--accent)]" />
                  <span>Phone Number</span>
                </label>
                <input
                  type="text"
                  placeholder="e.g. 0771234567"
                  value={customerPhone}
                  onChange={(e) => setCustomerPhone(e.target.value)}
                  className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-3.5 py-2.5 text-sm font-medium text-[var(--ink)] placeholder-[var(--muted)] transition focus:border-[var(--accent)] focus:bg-[var(--surface)] focus:outline-none focus:ring-2 focus:ring-[var(--accent-soft)]"
                />
              </div>

              <div className="md:col-span-4">
                <label className="mb-1.5 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-[var(--muted)]">
                  <Car className="h-3.5 w-3.5 text-[var(--accent)]" />
                  <span>Vehicle Reg. Number</span>
                </label>
                <input
                  type="text"
                  placeholder="e.g. WP CAD-1234"
                  value={vehicleNo}
                  onChange={(e) => setVehicleNo(e.target.value.toUpperCase())}
                  className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-3.5 py-2.5 font-mono text-sm font-bold uppercase text-[var(--ink)] placeholder-[var(--muted)] transition focus:border-[var(--accent)] focus:bg-[var(--surface)] focus:outline-none focus:ring-2 focus:ring-[var(--accent-soft)]"
                />
              </div>

              <div className="md:col-span-5">
                <label className="mb-1.5 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-[var(--muted)]">
                  <Car className="h-3.5 w-3.5 text-[var(--accent)]" />
                  <span>Vehicle Model</span>
                </label>
                <select
                  value={vehicleModel}
                  onChange={(e) => setVehicleModel(e.target.value)}
                  className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-3.5 py-2.5 text-sm font-medium text-[var(--ink)] transition focus:border-[var(--accent)] focus:bg-[var(--surface)] focus:outline-none focus:ring-2 focus:ring-[var(--accent-soft)]"
                >
                  <option value="">Select Vehicle Model…</option>
                  {vehicleModels.map((m) => {
                    const label = m.vehicle_brand ? `${m.vehicle_brand.name} — ${m.name}` : m.name
                    return (
                      <option key={m.id} value={m.name}>
                        {label}
                      </option>
                    )
                  })}
                </select>
              </div>

              <div className="md:col-span-3">
                <label className="mb-1.5 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-[var(--muted)]">
                  <Calendar className="h-3.5 w-3.5 text-[var(--accent)]" />
                  <span>Year</span>
                </label>
                <input
                  type="text"
                  placeholder="e.g. 2018"
                  value={vehicleYear}
                  onChange={(e) => setVehicleYear(e.target.value)}
                  className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-3.5 py-2.5 text-sm font-medium text-[var(--ink)] placeholder-[var(--muted)] transition focus:border-[var(--accent)] focus:bg-[var(--surface)] focus:outline-none focus:ring-2 focus:ring-[var(--accent-soft)]"
                />
              </div>
            </div>
          </Card>

          {/* Card 2: Line Items Section */}
          <Card className="p-6 overflow-visible">
            <div className="mb-4 flex items-center justify-between border-b border-[var(--line)] pb-3">
              <h2 className="text-base font-bold text-[var(--ink)] flex items-center gap-2">
                <Package className="h-5 w-5 text-[var(--accent)]" />
                <span>Spare Parts & Items</span>
              </h2>
              <span className="text-xs text-[var(--muted)]">Stock automatically updates upon save</span>
            </div>

            <div className="flex flex-col gap-4">
              {lines.map((line, index) => {
                const product = line.product_data || products.find((p) => String(p.id) === String(line.product_id))
                const isOverStock = product && Number(line.quantity) > Number(product.stock_on_hand ?? 0)
                const lineSubtotal = (Number(line.quantity) || 0) * (Number(line.unit_price) || 0) - (Number(line.discount) || 0)

                return (
                  <div
                    key={index}
                    className="rounded-2xl border border-[var(--line)] bg-[var(--surface)] p-4 shadow-xs transition hover:border-[var(--accent-soft)] flex flex-col gap-3"
                  >
                    <div className="flex items-center justify-between text-xs text-[var(--muted)] border-b border-[var(--line)] pb-2">
                      <span className="font-bold text-[var(--accent)] uppercase tracking-wider">Item #{index + 1}</span>
                      {product && (
                        <div className="flex items-center gap-3">
                          {(product.store || product.shelf_location) && (
                            <span className="flex items-center gap-1">
                              <MapPin className="h-3 w-3 text-[var(--accent)]" />
                              <strong className="text-[var(--ink)]">
                                {[product.store?.code, product.shelf_location].filter(Boolean).join(' · ')}
                              </strong>
                            </span>
                          )}
                          {product.brand && <span>Brand: <strong className="text-[var(--ink)]">{product.brand.name}</strong></span>}
                          {isOverStock ? (
                            <span className="flex items-center gap-1 font-bold text-[var(--critical)] bg-[var(--critical-soft)] px-2.5 py-0.5 rounded-full">
                              <AlertTriangle className="h-3 w-3" />
                              <span>
                                Stock: {Number(product.stock_on_hand ?? 0)}
                                {!isEdit && ` → ${Number(product.stock_on_hand ?? 0) - Number(line.quantity)} after this sale`}
                              </span>
                            </span>
                          ) : (
                            <span className="font-medium text-[var(--muted)]">
                              Stock Available: <strong className="text-[var(--ink)]">{product.stock_on_hand}</strong>
                            </span>
                          )}
                        </div>
                      )}
                    </div>

                    <div className="grid grid-cols-[4.25rem_minmax(0,1.5fr)_minmax(0,1fr)] gap-2 sm:gap-3 md:grid-cols-12 items-end">
                      <div className="col-span-3 md:col-span-5">
                        <ProductSearchInput
                          products={products}
                          productsLoading={productsQuery.isLoading}
                          line={line}
                          index={index}
                          onSelectProduct={handleSelectProduct}
                          onClearProduct={handleClearProduct}
                          onCreateNew={handleCreateNew}
                        />
                      </div>

                      <div className="col-span-1 md:col-span-2">
                        <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
                          Qty
                        </label>
                        <input
                          type="number"
                          min="1"
                          value={line.quantity}
                          onChange={(e) => updateLine(index, { quantity: e.target.value })}
                          className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-2.5 py-2.5 text-center font-bold text-sm text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
                        />
                      </div>

                      <div className="col-span-1 md:col-span-2">
                        <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
                          Price (LKR)
                        </label>
                        <input
                          type="number"
                          step="0.01"
                          placeholder="0.00"
                          value={line.unit_price}
                          onChange={(e) => updateLine(index, { unit_price: e.target.value })}
                          className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-2.5 py-2.5 text-right font-mono text-sm text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
                        />
                      </div>

                      <div className="col-span-1 md:col-span-2">
                        <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
                          Discount
                        </label>
                        <input
                          type="number"
                          step="0.01"
                          placeholder="0.00"
                          value={line.discount}
                          onChange={(e) => updateLine(index, { discount: e.target.value })}
                          className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-2.5 py-2.5 text-right font-mono text-sm text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
                        />
                      </div>

                      <div className="col-span-3 md:col-span-1 flex justify-end pb-1">
                        <button
                          type="button"
                          onClick={() => removeLine(index)}
                          className="rounded-lg p-2.5 text-xs font-semibold text-[var(--critical)] hover:bg-[var(--critical-soft)] transition"
                          title="Remove item line"
                        >
                          <Trash2 className="h-4 w-4" />
                        </button>
                      </div>
                    </div>

                    <div className="flex items-center justify-between pt-2 border-t border-[var(--line)] text-xs">
                      <span className="text-[var(--muted)] font-medium">Line Total:</span>
                      <span className="font-mono font-bold text-sm text-[var(--ink)]">
                        LKR {Math.max(0, lineSubtotal).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                      </span>
                    </div>
                  </div>
                )
              })}
            </div>

            <button
              type="button"
              onClick={addLine}
              className="mt-4 flex w-full items-center justify-center gap-2 rounded-xl border border-dashed border-[var(--line)] bg-[var(--paper)] p-3 text-sm font-bold text-[var(--accent)] hover:bg-[var(--accent-soft)] transition"
            >
              <Plus className="h-4 w-4" />
              <span>Add Another Item Line</span>
            </button>
          </Card>

          {/* Card 3: Tax invoice (VAT bill) details */}
          <Card className="p-6">
            <div className="mb-4 flex items-center justify-between border-b border-[var(--line)] pb-3">
              <h2 className="text-base font-bold text-[var(--ink)] flex items-center gap-2">
                <FileText className="h-5 w-5 text-[var(--accent)]" />
                <span>Tax Invoice Details</span>
              </h2>
              <span className="text-xs text-[var(--muted)]">Enter the purchaser's TIN to issue a VAT bill</span>
            </div>
            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
              {[
                { label: "Purchaser's TIN / VAT No", value: customerTin, set: setCustomerTin, placeholder: 'e.g. 228580392-7000' },
                { label: 'Place of Supply', value: placeOfSupply, set: setPlaceOfSupply, placeholder: 'e.g. Colombo 10' },
              ].map((f) => (
                <label key={f.label} className="flex flex-col gap-1.5">
                  <span className="text-xs font-semibold uppercase tracking-wider text-[var(--muted)]">{f.label}</span>
                  <input
                    value={f.value}
                    placeholder={f.placeholder}
                    onChange={(e) => f.set(e.target.value)}
                    className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-3.5 py-2.5 text-sm text-[var(--ink)] placeholder-[var(--muted)] focus:border-[var(--accent)] focus:outline-none"
                  />
                </label>
              ))}
              <label className="flex flex-col gap-1.5 md:col-span-2">
                <span className="text-xs font-semibold uppercase tracking-wider text-[var(--muted)]">Purchaser's Address</span>
                <textarea
                  rows={2}
                  value={customerAddress}
                  onChange={(e) => setCustomerAddress(e.target.value)}
                  className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-3.5 py-2.5 text-sm text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
                />
              </label>
              <label className="flex flex-col gap-1.5">
                <span className="text-xs font-semibold uppercase tracking-wider text-[var(--muted)]">Date of Delivery</span>
                <input
                  type="date"
                  value={deliveryDate}
                  onChange={(e) => setDeliveryDate(e.target.value)}
                  className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-3.5 py-2.5 text-sm text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
                />
              </label>
              <label className="flex flex-col gap-1.5 md:col-span-2">
                <span className="text-xs font-semibold uppercase tracking-wider text-[var(--muted)]">Additional Information</span>
                <input
                  value={additionalInfo}
                  placeholder="Anything else to print on the bill (PO number, remarks…)"
                  onChange={(e) => setAdditionalInfo(e.target.value)}
                  className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-3.5 py-2.5 text-sm text-[var(--ink)] placeholder-[var(--muted)] focus:border-[var(--accent)] focus:outline-none"
                />
              </label>
            </div>
          </Card>
        </div>

        {/* Right Sidebar Column: Billing Summary & Payment Actions */}
        <div className="lg:col-span-4 flex flex-col gap-6 sticky top-6">
          <Card className="p-6 shadow-md border-2 border-[var(--line)]">
            <h2 className="mb-4 text-base font-bold text-[var(--ink)] border-b border-[var(--line)] pb-3 flex items-center gap-2">
              <CreditCard className="h-5 w-5 text-[var(--accent)]" />
              <span>Payment & Invoice Summary</span>
            </h2>

            <div className="flex flex-col gap-4 text-sm">
              <div className="flex items-center justify-between text-[var(--muted)]">
                <span>Subtotal ({lines.filter((l) => l.product_id).length} items)</span>
                <span className="font-mono font-bold text-[var(--ink)]">
                  LKR {subtotal.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                </span>
              </div>

              <div>
                <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
                  Invoice Overall Discount (LKR)
                </label>
                <input
                  type="number"
                  step="0.01"
                  value={discount}
                  onChange={(e) => setDiscount(e.target.value)}
                  className="w-full rounded-xl border border-[var(--line)] bg-[var(--paper)] px-3.5 py-2 text-right font-mono text-sm font-bold text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
                />
              </div>

              <div className="rounded-xl bg-[var(--accent-soft)] p-4 border border-[var(--accent)]/20 my-1">
                <p className="text-xs uppercase font-bold tracking-wider text-[var(--muted)]">Grand Total Amount</p>
                <p className="mt-1 font-mono text-2xl font-black text-[var(--accent)]">
                  LKR {Math.max(0, total).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                </p>
                {customerTin.trim() && <p className="mt-0.5 text-[11px] text-[var(--muted)]">Including VAT</p>}
              </div>

              {/* VAT breakdown: Total = (Total − VAT) + VAT — only for VAT bills (purchaser has a TIN) */}
              {customerTin.trim() && (
              <div className="rounded-xl border border-[var(--line)] bg-[var(--paper)] p-3 text-xs shadow-xs">
                <p className="mb-2 font-bold uppercase tracking-wider text-[var(--ink)]">VAT Breakdown</p>
                <div className="flex justify-between py-0.5 text-[var(--muted)]">
                  <span>Value of supply (excl. VAT)</span>
                  <span className="font-mono font-semibold text-[var(--ink)]">{money(valueOfSupply)}</span>
                </div>
                <div className="flex justify-between py-0.5 text-[var(--muted)]">
                  <span>VAT @ {vatRate}%</span>
                  <span className="font-mono font-semibold text-[var(--ink)]">{money(vatAmount)}</span>
                </div>
                <div className="mt-1 flex justify-between border-t border-[var(--line)] pt-1.5 font-bold text-[var(--ink)]">
                  <span>Total incl. VAT</span>
                  <span className="font-mono">{money(Math.max(0, total))}</span>
                </div>
                {vatRate === 0 && (
                  <p className="mt-1.5 text-[10px] text-[var(--muted)]">Set the VAT rate in Settings to show VAT on bills.</p>
                )}
              </div>
              )}

              <div className="rounded-xl border border-[var(--line)] bg-[var(--paper)] p-3.5 shadow-xs">
                <label className="flex items-center gap-2 cursor-pointer select-none mb-2 border-b border-[var(--line)] pb-2">
                  <input
                    type="checkbox"
                    checked={isFullyPaid}
                    onChange={(e) => {
                      const checked = e.target.checked
                      setIsFullyPaid(checked)
                      if (checked) {
                        setPaidAmount(Math.max(0, total).toFixed(2))
                      }
                    }}
                    className="h-4 w-4 rounded border-[var(--line)] text-[var(--success)] focus:ring-[var(--success)] accent-[var(--success)] cursor-pointer"
                  />
                  <span className="text-xs font-bold uppercase tracking-wider text-[var(--ink)]">
                    Mark as Fully Paid
                  </span>
                </label>

                <div>
                  <label className="mb-1 block text-[11px] font-semibold uppercase tracking-wide text-[var(--muted)]">
                    Amount Paid Now (LKR)
                  </label>
                  <input
                    type="number"
                    step="0.01"
                    value={paidAmount}
                    onChange={(e) => {
                      setPaidAmount(e.target.value)
                      if (Number(e.target.value) !== total) {
                        setIsFullyPaid(false)
                      }
                    }}
                    className="w-full rounded-xl border border-[var(--line)] bg-[var(--surface)] px-3.5 py-2 text-right font-mono text-base font-black text-[var(--success)] focus:border-[var(--accent)] focus:outline-none"
                  />
                </div>

                {!isCredit && (
                  <div className="mt-3">
                    <label className="mb-1 block text-[11px] font-semibold uppercase tracking-wide text-[var(--muted)]">
                      Mode of Payment
                    </label>
                    <select
                      value={paymentMode}
                      onChange={(e) => setPaymentMode(e.target.value)}
                      className="w-full rounded-xl border border-[var(--line)] bg-[var(--surface)] px-3.5 py-2 text-sm font-semibold text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
                    >
                      <option value="cash">Cash</option>
                      <option value="card">Card</option>
                      <option value="bank_transfer">Bank Transfer</option>
                      <option value="cheque">Cheque</option>
                      {/* keep an older bill's other mode (e.g. online) selectable when editing */}
                      {paymentMode && !['cash', 'card', 'bank_transfer', 'cheque'].includes(paymentMode) && (
                        <option value={paymentMode}>{paymentMode.replace('_', ' ')}</option>
                      )}
                    </select>
                  </div>
                )}
              </div>

              <div className="flex items-center justify-between rounded-xl bg-[var(--paper)] p-3 border border-[var(--line)]">
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--muted)]">Balance Due</p>
                  <p className="font-mono text-lg font-bold text-[var(--critical)]">
                    LKR {balanceDue.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                  </p>
                </div>
                <span
                  className={`rounded-full px-3 py-1 text-xs font-bold uppercase tracking-wider ${
                    balanceDue <= 0
                      ? 'bg-[var(--success-soft)] text-[var(--success)]'
                      : Number(paidAmount) > 0
                      ? 'bg-[var(--warning-soft)] text-[var(--warning)]'
                      : 'bg-[var(--critical-soft)] text-[var(--critical)]'
                  }`}
                >
                  {balanceDue <= 0 ? 'PAID' : Number(paidAmount) > 0 ? 'PARTIAL' : 'DUE'}
                </span>
              </div>
            </div>

            {error && <p className="mt-4 text-xs font-bold text-[var(--critical)] bg-[var(--critical-soft)] p-3 rounded-lg">{error}</p>}

            <Button
              type="submit"
              disabled={saveMutation.isPending}
              className="mt-6 w-full py-3 text-base font-black tracking-wide shadow-lg flex items-center justify-center gap-2"
            >
              <Save className="h-5 w-5" />
              <span>
                {saveMutation.isPending
                  ? 'Saving Invoice…'
                  : isEdit
                  ? 'Update Invoice'
                  : 'Create & Complete Invoice'}
              </span>
            </Button>
          </Card>
        </div>
      </form>

      {pendingPayload && (
        <PaymentReferenceModal
          method={paymentMode}
          amount={pendingPayload.paid_amount}
          initial={paymentReference}
          busy={saveMutation.isPending}
          error={error}
          onConfirm={saveWithReference}
          onClose={() => {
            setPendingPayload(null)
            setError('')
          }}
        />
      )}
    </div>
  )
}
