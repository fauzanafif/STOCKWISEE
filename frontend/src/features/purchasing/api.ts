import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { Paginated } from '@/types/inventory'
import { showBlob } from '@/components/ui/lightbox'

// ---------------------------------------------------------------- Purchase Order

export interface PoLine {
  id: number
  item_id?: number | null
  item_code: string | null
  description: string
  /** the vendor of this item (one PO number may hold items of several vendors) */
  vendor_id?: number | null
  vendor_name?: string | null
  qty: number
  unit: string | null
  /** frozen as ordered, and the item's Base UOM when it differs */
  unit_ratio?: number | null
  base_unit?: string | null
  /** the content of the ordered unit varies: counted at receipt */
  variable?: boolean
  /** what was requested, in the item's own unit, when the PO orders it in another */
  requested_base_qty?: number | null
  unit_price: number
  line_total: number
  qty_received: number
  line_status: string
  /** the last 3 updates of this vendor's price in the Purchase Information, newest first */
  price_updates?: { price: number; unit: string | null; at: string | null; by: string | null; note: string | null }[]
  /** the last 3 prices the item was bought at (other POs, any vendor), newest first */
  price_history?: { po: string; date: string | null; vendor: string | null; unit_price: number; unit?: string | null }[]
  /** STOCKWISE PO: this line against the Direktur's vendor pick */
  director_pick?: { status: 'PILIHAN' | 'BUKAN'; vendor: string | null; unit_price: number | null } | null
  /** Accurate's own PODET.REQID/REQSEQ chain — the PPB (mirror) line this PO line was raised from, if any. */
  source_ppb?: { id: number; no_ppb: string | null } | null
  /** RI lines that received against this PO line. */
  received_via?: { id: number; no_ri: string | null; kuantitas: number | null; tgl_ri: string | null }[]
}

export interface PurchaseOrder {
  id: number
  number: string
  status: string
  date: string | null
  vendor_name?: string | null
  vendor?: { id: number; name: string } | null
  /** every vendor of its items */
  vendors?: { id: number; name: string }[]
  /** kept on the PO: the supplier's address and where the goods are sent to */
  supplier_address?: string | null
  ship_to_name?: string | null
  ship_to_address?: string | null
  ship_to_ready?: boolean
  items_count?: number
  total: number
  expected_date?: string | null
  notes?: string | null
  created_at: string
  approved_at?: string | null
  items?: PoLine[]
  receivings?: { id: number; number: string; status: string }[]
  /** Non-null when this row was synced straight from Accurate PO/PODET — read-only, no internal approve/send/cancel. */
  accurate_po_id?: number | null
  /** true untuk PO yang dibuat manual di Stockwise (bukan Sync Accurate). */
  is_manual?: boolean
  accurate_synced_at?: string | null
  /** Chain PPB -> PO -> RI is per line (Accurate's own PODET/APITMDET) — a multi-item PO can span several, joined "A, B". */
  item_code?: string | null
  description?: string | null
  ppb_no?: string | null
  ppb_date?: string | null
  ri_no?: string | null
  ri_date?: string | null
  divisi?: string | null
  keterangan?: string | null
  /** STOCKWISE PO: the Direktur's approval and its log */
  approval_status?: 'MENUNGGU_DIREKTUR' | 'DIKEMBALIKAN' | 'DISETUJUI' | null
  approval_log?: { id: number; action: 'DIAJUKAN' | 'APPROVE' | 'REJECT' | 'DIBELI'; note: string | null; user_name: string | null; created_at: string | null }[]
  /** made from the approval of this PPB ("Menunggu PO" entry) */
  from_ppb_approval?: string | null
  /** purchasing can complete it (vendor / price) or fix it */
  can_complete?: boolean
  /** the Direktur can approve / send it back now */
  can_approve?: boolean
  /** the proof of purchase (nota / invoice) — uploaded once approved, the PO is then "Sudah dibeli" (DIBELI) */
  proof?: { file_name: string | null; mime: string | null; at: string | null } | null
  can_upload_proof?: boolean
}

/**
 * One row per item line (like PPB/RI) — a multi-item PO shows as several rows
 * sharing the same Nomor PO, each with its own kode barang/qty/status, instead
 * of one crowded row with every item joined into a single cell.
 */
export interface PoListRow {
  id: number
  /** approval of this line's PPB before PO; po_without_approval = Accurate made the PO first (red) */
  ppb_approval?: import('@/features/ppb/api').PpbApproval | null
  po_id: number
  po_number: string
  po_date: string | null
  vendor_name: string | null
  item_code: string | null
  description: string | null
  qty: number
  /** received so far by RI (a partial one: less than qty) */
  received?: number
  unit: string | null
  /** Status baris ini sendiri (PENDING/PARTIAL_RECEIVED/RECEIVED/CLOSED) — bukan status header PO. */
  status: string
  ppb_no: string | null
  ppb_date: string | null
  /** Baris ini bisa diterima lewat lebih dari satu RI seiring waktu — digabung "A, B". */
  ri_no: string | null
  ri_date: string | null
  divisi: string | null
  keterangan: string | null
  accurate_po_id: number | null
  is_manual?: boolean
}

export function usePoList(params: { status?: string; search?: string; page?: number; date_from?: string; date_to?: string; source?: string }) {
  return useQuery({
    queryKey: ['purchase-orders', params],
    queryFn: async () => (await api.get<Paginated<PoListRow>>('/api/purchase-orders', { params })).data,
    placeholderData: keepPreviousData,
  })
}

export function usePo(id: number | null) {
  return useQuery({
    queryKey: ['purchase-orders', id],
    enabled: id != null,
    queryFn: async () => (await api.get<{ data: PurchaseOrder }>(`/api/purchase-orders/${id}`)).data.data,
  })
}

export function usePoAction(id: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ action, body }: { action: string; body?: unknown }) =>
      (await api.post<{ data: PurchaseOrder }>(`/api/purchase-orders/${id}/${action}`, body ?? {})).data.data,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['purchase-orders'] }),
  })
}

/** Real, evolving list (Accurate department names) for the Divisi filter dropdown — not a fixed enum. */
export function usePoDivisiOptions() {
  return useQuery({
    queryKey: ['purchase-orders', 'divisi-options'],
    queryFn: async () => (await api.get<{ data: string[] }>('/api/purchase-orders/divisi-options')).data.data,
    staleTime: 5 * 60_000,
  })
}

/** The head of a new PO: one supplier, with its address and the ship-to (kept on the PO as they are now). */
export interface PoHeadPayload {
  vendor_id: number
  site_id: number | null
  date: string
  expected_date?: string | null
  notes?: string | null
  supplier_address?: string | null
  ship_to_name?: string | null
  ship_to_address?: string | null
  save_supplier_address?: boolean
}

/** A supplier the Director picked in the Purchase Information: `waiting` = approved requested items it is the pick of. */
export interface PoSupplier { id: number; name: string; code: string | null; address: string | null; phone: string | null; email: string | null; items: number; waiting: number }

export function usePoSuppliers() {
  return useQuery({
    queryKey: ['po-draft-lines', 'suppliers'],
    queryFn: async () => (await api.get<{ data: PoSupplier[]; meta: { places: { key: string; name: string; address: string | null; site_id: number | null }[]; ship_to_ready: boolean } }>('/api/po-suppliers')).data,
  })
}

/** What can be ordered from a supplier, at the Purchase Information price. */
export function usePoSupplierItems(vendorId: number | null) {
  return useQuery({
    queryKey: ['po-draft-lines', 'suppliers', vendorId],
    enabled: vendorId != null,
    queryFn: async () => (await api.get<{ data: { item_id: number; code: string; description: string; price: number; unit: string | null; stock_unit: string | null; variable: boolean; updates: import('@/components/purchasing/LastUpdate').PriceUpdate[] }[] }>(`/api/po-suppliers/${vendorId}/items`)).data.data,
  })
}

/** Items ordered directly: the vendor, unit and price are the Director's pick in the Purchase Information. */
export interface PoCreatePayload extends PoHeadPayload {
  /** confirmed: not the same as a recent look-alike (App\\Support\\DuplicateGuard) */
  allow_duplicate?: boolean
  items: { item_id: number; qty: number }[]
}

export function useCreatePo() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (payload: PoCreatePayload) => (await api.post<{ data: { id: number; number: string; vendor_id: number; total: number; lines: number }[] }>('/api/purchase-orders', payload)).data.data,
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ['purchase-orders'] }); void qc.invalidateQueries({ queryKey: ['po-draft-lines'] }) },
  })
}

export interface Site {
  id: number
  code: string
  name: string
}

export function useSites() {
  return useQuery({
    queryKey: ['sites'],
    queryFn: async () => (await api.get<{ data: Site[] }>('/api/sites')).data.data,
    staleTime: 10 * 60_000,
  })
}

// ---------------------------------------------------------------- Vendors

export interface Vendor {
  id: number
  name: string
  code: string | null
  phone: string | null
  email: string | null
  /** Master Vendor & Supplier */
  address?: string | null
  /** 'accurate' = from the Accurate sync */
  source?: string | null
  is_active: boolean
  needs_review: boolean
}

export function useVendors(params: { search?: string; limit?: number; is_active?: string } = {}, enabled = true) {
  return useQuery({
    enabled,
    queryKey: ['vendors', params],
    queryFn: async () => (await api.get<{ data: Vendor[] }>('/api/vendors', { params })).data.data,
  })
}

export function useSaveVendor() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, ...body }: Partial<Vendor> & { id?: number }) =>
      id
        ? (await api.put<{ data: Vendor }>(`/api/vendors/${id}`, body)).data.data
        : (await api.post<{ data: Vendor }>('/api/vendors', body)).data.data,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['vendors'] }),
  })
}

/** STOCKWISE PO approved: upload the proof of purchase (photo / PDF) → "Sudah dibeli". */
export function useUploadPoProof(id: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (file: File) => {
      const form = new FormData()
      form.append('file', file)
      return (await api.post<{ data: PurchaseOrder }>(`/api/purchase-orders/${id}/proof`, form)).data.data
    },
    meta: { successMessage: 'Purchase proof uploaded; the PO is now purchased.' },
    onSuccess: () => qc.invalidateQueries({ queryKey: ['purchase-orders'] }),
  })
}

/** The proof of purchase: a photo in the popup, a PDF in a new tab (fetched with the session token). */
export async function openPoProof(id: number) {
  const blob = (await api.get(`/api/purchase-orders/${id}/proof`, { responseType: 'blob' })).data as Blob
  showBlob(blob, { alt: 'Purchase proof', name: 'bukti-pembelian' })
}

/** STOCKWISE PO: vendor, prices (and quantities) — then it waits for the Direktur. */
export function useCompletePo(id: number) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (body: { vendor_id: number | null; expected_date?: string | null; notes?: string | null; supplier_address?: string | null; ship_to_name?: string | null; ship_to_address?: string | null; lines: { id: number; qty: number; unit_price: number; vendor_id?: number | null }[]; removed_line_ids?: number[] }) =>
      (await api.put<{ data: PurchaseOrder }>(`/api/purchase-orders/${id}/complete`, body)).data.data,
    meta: { successMessage: 'PO submitted to the Director.' },
    onSuccess: () => qc.invalidateQueries({ queryKey: ['purchase-orders'] }),
  })
}
