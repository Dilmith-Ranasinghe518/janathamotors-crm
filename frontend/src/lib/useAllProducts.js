import { useQuery } from '@tanstack/react-query'
import { api } from './api'

/** Every active product, for pickers that search in the browser (and keep working offline). */
export function useAllProducts() {
  return useQuery({
    queryKey: ['products', 'all'],
    queryFn: async () => {
      const first = (await api.get('/products', { params: { per_page: 1000 } })).data
      const all = [...first.data]
      for (let page = 2; page <= first.last_page; page++) {
        all.push(...(await api.get('/products', { params: { per_page: 1000, page } })).data.data)
      }
      return { ...first, data: all }
    },
  })
}
