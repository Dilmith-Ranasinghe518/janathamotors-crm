import { useMemo } from 'react'
import { searchProducts } from '../lib/productSearch'
import { SearchSelect } from './SearchSelect'

const MAX_SHOWN = 100

const toOption = (p) => ({
  value: p.id,
  label: `${p.item_code || p.item_no} · ${p.name}`,
  detail: [p.part_no && `Part No: ${p.part_no}`, `Item No: ${p.item_no}`, p.brand?.name, p.vehicle_model?.name].filter(Boolean).join(' • '),
  hint: `Stock: ${Number(p.stock_on_hand ?? 0)}`,
})

/** Product picker: type any part of a code, part number, name, brand, vehicle, category or shelf. */
export function ProductSelect({ label, products, value, onChange, required, className }) {
  const options = useMemo(() => products.map(toOption), [products])
  return (
    <div className={className}>
      {label && <span className="mb-1.5 block text-sm font-medium text-[var(--ink)]">{label}</span>}
      <SearchSelect
        value={value}
        onChange={onChange}
        options={options}
        onSearch={(query) => searchProducts(products, query).slice(0, MAX_SHOWN).map(toOption)}
        placeholder="Select product…"
        searchPlaceholder="Part no, item code, name, vehicle…"
        required={required}
      />
    </div>
  )
}
