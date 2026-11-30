import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'

/** Master Warehouse: the warehouses, the levels each one names itself, and their locations (racks). */
export interface WarehouseRow {
  id: number
  code: string
  name: string
  site: { id: number; code: string; name: string } | null
  site_id: number
  location_levels: string[]
  location_separator: string
  address: string | null
  notes: string | null
  is_active: boolean
  locations_count?: number
  active_locations_count?: number
  items_count?: number
}

export interface LocationRow {
  id: number
  code: string
  /** the value of each level, as it was made */
  parts: Record<string, string> | null
  description: string | null
  capacity: number | null
  capacity_unit: string | null
  is_active: boolean
  items_count: number
  deletable: boolean
}

export interface WarehouseDetail extends WarehouseRow { locations: LocationRow[] }
export interface LocationItem { id: number; code: string; description: string; unit: string | null; qty: number }
export interface GenerateInput { levels: { name: string; values: string }[]; separator: string; preview?: boolean }
export interface GenerateResult { new: number; existing: number; sample: string[] }

const KEY = 'warehouse-master'
const base = '/api/master/warehouses'

export function useWarehouseMaster(params: { search?: string; is_active?: string }) {
  return useQuery({ queryKey: [KEY, 'list', params], queryFn: async () => (await api.get<{ data: WarehouseRow[] }>(base, { params })).data.data })
}

export function useWarehouseDetail(id: number) {
  return useQuery({ queryKey: [KEY, id], queryFn: async () => (await api.get<{ data: WarehouseDetail }>(`${base}/${id}`)).data.data })
}

export function useLocationItems(warehouseId: number, locationId: number) {
  return useQuery({ queryKey: [KEY, warehouseId, 'items', locationId], queryFn: async () => (await api.get<{ data: LocationItem[] }>(`${base}/${warehouseId}/locations/${locationId}/items`)).data.data })
}

export function useSaveWarehouse() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, ...data }: Partial<WarehouseRow> & { id?: number }) => (id ? await api.put<{ data: WarehouseRow }>(`${base}/${id}`, data) : await api.post<{ data: WarehouseRow }>(base, data)).data.data,
    onSuccess: () => { void qc.invalidateQueries({ queryKey: [KEY] }); void qc.invalidateQueries({ queryKey: ['warehouses'] }) },
  })
}

export function useWarehouseLocationsActions(id: number) {
  const qc = useQueryClient()
  const onSuccess = () => { void qc.invalidateQueries({ queryKey: [KEY] }); void qc.invalidateQueries({ queryKey: ['warehouse-locations'] }); void qc.invalidateQueries({ queryKey: ['items'] }) }
  return {
    save: useMutation({
      mutationFn: async ({ locationId, ...data }: { locationId?: number } & Partial<LocationRow>) =>
        (locationId ? await api.put(`${base}/${id}/locations/${locationId}`, data) : await api.post(`${base}/${id}/locations`, data)).data,
      onSuccess,
    }),
    preview: useMutation({ mutationFn: async (d: GenerateInput) => (await api.post<{ data: GenerateResult }>(`${base}/${id}/locations/generate`, { ...d, preview: true })).data.data, meta: { successMessage: false } }),
    generate: useMutation({ mutationFn: async (d: GenerateInput) => (await api.post<{ data: GenerateResult }>(`${base}/${id}/locations/generate`, d)).data.data, onSuccess }),
    bulk: useMutation({ mutationFn: async (d: { ids: number[]; action: 'activate' | 'deactivate' | 'delete' }) => (await api.post<{ data: { done: number; kept: number } }>(`${base}/${id}/locations/bulk`, d)).data.data, onSuccess }),
    assign: useMutation({ mutationFn: async ({ locationId, ...d }: { locationId: number; item_ids: number[]; remove?: boolean }) => (await api.post(`${base}/${id}/locations/${locationId}/items`, d)).data, onSuccess }),
  }
}
