import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { Paginated } from '@/types/inventory'

/** Stable step keys written by AccurateSyncService::run() — translated here, not on the backend, so wording can change without touching sync logic. */
export const SYNC_STEP_LABELS: Record<string, string> = {
  staging: 'Connecting to Accurate & copying staging data',
  items: 'Item Master Sync',
  npbg: 'NPBG Sync',
  npbg_renumber: 'Aligning changed NPBG numbers to the tracking modules',
  stpp: 'Creating STPP from NPBG',
  ppb: 'PPB Sync',
  po: 'Purchase Order Sync',
  ppb_status: 'Calculating PPB status from PO',
  ppb_approval: 'Checking PPB approval before PO',
  ri: 'RI Sync',
  ri_renumber: 'Aligning changed RI numbers to the tracking modules',
  used_returns: 'Creating Used Item Returns from RI',
  lend_borrow: 'Creating Lend & Borrow from NPBG/RI',
  tyres: 'Creating Outer Tyre tracking from NPBG/RI',
  stock_opname: 'Physical Inventory Sync',
  stockwise_purge: 'Removing STOCKWISE-made data (pure Accurate data)',
}

export const SYNC_STEP_ORDER = ['staging', 'items', 'npbg', 'npbg_renumber', 'stpp', 'ppb', 'po', 'ppb_status', 'ri', 'ri_renumber', 'used_returns', 'lend_borrow', 'tyres', 'stock_opname', 'stockwise_purge']

/** One field that really changed (same rule as the sync — backend App\Support\SyncDiff). */
export interface SyncFieldChange {
  field: string
  /** e.g. "Nomor NPBG", "Baris 2 (MAI.0828) · Qty diterima" */
  label: string
  from: string | null
  to: string | null
}

export interface SyncLogRow {
  id: number
  entity: string
  /** NPBG / PPB / RI / PO / Barang / Stock Opname — or the tracking module for a renumber */
  entity_label: string
  source_id: string
  action: 'INSERT' | 'UPDATE' | 'DELETE' | 'SKIP' | 'ERROR'
  status: 'SUCCESS' | 'FAILED'
  message: string | null
  /** document number (NPBG/PPB/RI/PO/opname) */
  document: string | null
  /** the previous number when Accurate changed it */
  document_old: string | null
  item_code: string | null
  /** Master Barang id — only for logs about one item (item/npbg/ppb/ri) */
  item_id: number | null
  item_name: string | null
  changes: SyncFieldChange[]
  created_at: string
}

export interface SyncBatchRow {
  id: number
  sync_code: string
  source: string
  status: 'PENDING' | 'RUNNING' | 'SUCCESS' | 'PARTIAL' | 'FAILED'
  current_step: string | null
  started_at: string
  finished_at: string | null
  duration_seconds: number | null
  total_records: number
  inserted_records: number
  updated_records: number
  skipped_records: number
  deleted_records: number
  error_records: number
  error_message: string | null
}

export interface SyncBatchDetail extends SyncBatchRow {
  logs: SyncLogRow[]
  /** real changes per data type (updates without a real change are not counted) */
  log_summary: { entity: string; label: string; actions: Partial<Record<SyncLogRow['action'], number>> }[]
  log_total: number
  log_shown: number
  /** older logs: "updated" rows where nothing really changed — hidden */
  log_no_change: number
}

export interface SyncLogFilters {
  entity?: string
  action?: string
  search?: string
}

/** The last sync batch (an archive: the Accurate agent was removed, nothing runs any more). */
export function useSyncStatus(enabled = true) {
  return useQuery({
    queryKey: ['sync', 'status'],
    queryFn: async () => (await api.get<{ data: SyncBatchRow | null }>('/api/sync/status')).data.data,
    enabled,
  })
}

export function useSyncHistory(page: number) {
  return useQuery({
    queryKey: ['sync', 'history', page],
    queryFn: async () => (await api.get<Paginated<SyncBatchRow>>('/api/sync/history', { params: { page } })).data,
  })
}

/** One Sync Agent run from sync.log — includes runs that never reached the API (failed before a batch started, or snapshot-only). */
export function useSyncBatchDetail(id: number | null, filters: SyncLogFilters = {}) {
  return useQuery({
    queryKey: ['sync', 'history', 'detail', id, filters],
    queryFn: async () => (await api.get<{ data: SyncBatchDetail }>(`/api/sync/history/${id}`, { params: filters })).data.data,
    enabled: id != null,
    placeholderData: (prev) => prev,
  })
}
