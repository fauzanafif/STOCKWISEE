import { useMemo, useState } from 'react'
import { ChevronDown, ChevronRight, DatabaseZap, X } from 'lucide-react'
import { useSyncBatchDetail, useSyncHistory, type SyncBatchRow, type SyncFieldChange, type SyncLogFilters, type SyncLogRow } from '@/features/sync/api'
import { SyncStatusCard } from '@/components/SyncStatusCard'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { useInfiniteRows } from '@/components/InfiniteRows'

function statusBadge(status: SyncBatchRow['status']) {
  const map: Record<SyncBatchRow['status'], 'success' | 'warning' | 'danger' | 'default' | 'neutral'> = {
    SUCCESS: 'success',
    PARTIAL: 'warning',
    FAILED: 'danger',
    RUNNING: 'default',
    PENDING: 'neutral',
  }
  const label: Record<SyncBatchRow['status'], string> = {
    SUCCESS: 'Successful', PARTIAL: 'Partial', FAILED: 'Failed', RUNNING: 'Running', PENDING: 'Waiting',
  }
  return <Badge variant={map[status]}>{label[status] ?? status}</Badge>
}

/** SyncLog.action in plain words: INSERT = data baru, UPDATE = diubah, DELETE = sudah tidak ada di Accurate, ERROR = gagal. */
const actionBadge: Record<string, { label: string; variant: 'success' | 'default' | 'neutral' | 'danger' }> = {
  INSERT: { label: 'New', variant: 'success' },
  UPDATE: { label: 'Changed', variant: 'default' },
  DELETE: { label: 'Deleted', variant: 'danger' },
  SKIP: { label: 'Unchanged', variant: 'neutral' },
  ERROR: { label: 'Failed', variant: 'danger' },
}

/** "Kolom: sebelum → sesudah" — the first few inline, all of them when the row is opened. */
function ChangeList({ changes, limit }: { changes: SyncFieldChange[]; limit?: number }) {
  const shown = limit ? changes.slice(0, limit) : changes
  return (
    <ul className="space-y-0.5">
      {shown.map((c) => (
        <li key={c.field} className="leading-snug">
          <span className="text-muted-foreground">{c.label}: </span>
          <span className="text-muted-foreground line-through decoration-muted-foreground/50">{c.from ?? '(empty)'}</span>
          <span className="px-1 text-muted-foreground">→</span>
          <span className="font-medium">{c.to ?? '(empty)'}</span>
        </li>
      ))}
 {limit && changes.length > limit && <li className="text-primary">+{changes.length - limit} other changes; click to see all</li>}
    </ul>
  )
}

function LogRow({ log }: { log: SyncLogRow }) {
  const [open, setOpen] = useState(false)
  const many = log.changes.length > 3

  return (
    <tr className={`border-t align-top ${many ? 'cursor-pointer hover:bg-muted/40' : ''}`} onClick={() => many && setOpen((v) => !v)}>
      <td className="px-2 py-1.5 whitespace-nowrap">
        <span className="inline-flex items-center gap-1">
          {many && (open ? <ChevronDown className="size-3" /> : <ChevronRight className="size-3" />)}
          {log.entity_label}
        </span>
      </td>
      <td className="px-2 py-1.5 whitespace-nowrap">
        {log.document_old ? (
          <div>
            <div className="text-muted-foreground line-through">{log.document_old}</div>
            <div className="font-semibold">{log.document}</div>
          </div>
 ) : (log.document ?? (log.entity === 'renumber' ? '' : ''))}
      </td>
      <td className="px-2 py-1.5">
        {log.item_code ? (
          <>
            <span className="">{log.item_code}</span>
            {log.item_name && <div className="text-muted-foreground">{log.item_name}</div>}
          </>
 ) : ''}
      </td>
      <td className="px-2 py-1.5">
        <Badge variant={actionBadge[log.action]?.variant ?? 'neutral'}>{actionBadge[log.action]?.label ?? log.action}</Badge>
      </td>
      <td className="px-2 py-1.5">
        {log.changes.length > 0 ? (
          <ChangeList changes={log.changes} limit={open ? undefined : 3} />
        ) : (
          <span className="text-muted-foreground">{log.message}</span>
        )}
        {log.changes.length > 0 && log.document_old && <div className="mt-0.5 text-muted-foreground">{log.message}</div>}
      </td>
    </tr>
  )
}

const ACTION_FILTERS: Array<[string, string]> = [['', 'Semua status'], ['UPDATE', 'Diubah'], ['INSERT', 'New'], ['DELETE', 'Dihapus'], ['ERROR', 'Failed']]

function DetailPanel({ id, onClose }: { id: number; onClose: () => void }) {
  const [filters, setFilters] = useState<SyncLogFilters>({})
  const [search, setSearch] = useState('')
  const { data, isLoading, isFetching } = useSyncBatchDetail(id, filters)
  const entities = useMemo(() => data?.log_summary ?? [], [data?.log_summary])

  return (
    <Card className="border-primary/30 bg-muted/30">
      <CardContent className="space-y-3 p-4">
        <div className="flex items-center justify-between">
          <h3 className="font-medium">Detail Sync {data?.sync_code ?? ''}</h3>
          <button onClick={onClose} className="text-muted-foreground hover:text-foreground">
            <X className="size-4" />
          </button>
        </div>

        {isLoading && <p className="text-sm text-muted-foreground">Loading…</p>}

        {data && (
          <>
            <dl className="grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
              <div><dt className="text-muted-foreground">Status</dt><dd>{statusBadge(data.status)}</dd></div>
              <div><dt className="text-muted-foreground">Start</dt><dd>{new Date(data.started_at).toLocaleString('en-GB')}</dd></div>
 <div><dt className="text-muted-foreground">Done</dt><dd>{data.finished_at ? new Date(data.finished_at).toLocaleString('en-GB') : ''}</dd></div>
 <div><dt className="text-muted-foreground">Duration</dt><dd>{data.duration_seconds != null ? `${data.duration_seconds.toFixed(1)}s` : ''}</dd></div>
            </dl>
            {data.error_message && (
              <p className="rounded-md bg-destructive/10 p-3 text-sm text-destructive">{data.error_message}</p>
            )}

 {/* real changes per data type click one to filter */}
            <div className="flex flex-wrap gap-2 text-xs">
              {entities.length === 0 && !filters.entity && <span className="text-muted-foreground">No data changes in this sync.</span>}
              {(filters.entity ? [{ entity: filters.entity, label: 'All data types', actions: {} }] : entities).map((e) => {
                const active = filters.entity === e.entity
                const parts = Object.entries(e.actions).map(([a, n]) => `${n} ${actionBadge[a]?.label.toLowerCase() ?? a}`)
                return (
                  <button
                    key={e.entity}
                    onClick={() => setFilters((f) => ({ ...f, entity: active ? undefined : e.entity }))}
                    className={`rounded-md border px-2 py-1 transition ${active ? 'border-primary bg-primary/10' : 'bg-card hover:border-primary/40'}`}
                  >
                    {active ? <>× Clear data type filter</> : <><span className="font-medium">{e.label}</span> · {parts.join(', ')}</>}
                  </button>
                )
              })}
            </div>

            <form
              className="flex flex-wrap items-center gap-2"
              onSubmit={(ev) => { ev.preventDefault(); setFilters((f) => ({ ...f, search: search.trim() || undefined })) }}
            >
              <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search document no. / item code…" className="h-9 w-64 text-xs" />
              <Select value={filters.action ?? ''} onChange={(e) => setFilters((f) => ({ ...f, action: e.target.value || undefined }))} className="h-9 w-40 text-xs">
                {ACTION_FILTERS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
              </Select>
              <button type="submit" className="h-9 rounded-md border bg-card px-3 text-xs hover:border-primary/40">Search</button>
              {isFetching && <span className="text-xs text-muted-foreground">Loading…</span>}
            </form>

            <p className="text-xs text-muted-foreground">
              {data.log_shown < data.log_total
 ? `Showing ${data.log_shown.toLocaleString('id-ID')} from ${data.log_total.toLocaleString('id-ID')} changes; use the filter / search to narrow down.`
                : `${data.log_total.toLocaleString('id-ID')} changes.`}
              {data.log_no_change > 0 && ` ${data.log_no_change.toLocaleString('id-ID')} rows logged as "changed" with no real change (old log) are hidden.`}
            </p>

            <div className="max-h-[28rem] overflow-y-auto rounded-md border bg-card">
              <table className="w-full text-xs">
                <thead className="sticky top-0 bg-muted text-left">
                  <tr>
                    <th className="px-2 py-1.5">Data</th>
                    <th className="px-2 py-1.5">Document</th>
                    <th className="px-2 py-1.5">Item</th>
                    <th className="px-2 py-1.5">Status</th>
                    <th className="px-2 py-1.5">What changed (before → after)</th>
                  </tr>
                </thead>
                <tbody>
                  {data.logs.length === 0 && (
                    <tr><td colSpan={5} className="px-2 py-4 text-center text-muted-foreground">No logs.</td></tr>
                  )}
                  {data.logs.map((l) => (
                    <LogRow key={l.id} log={l} />
                  ))}
                </tbody>
              </table>
            </div>
          </>
        )}
      </CardContent>
    </Card>
  )
}

/** Tab 1 — riwayat sync per batch (sisi STOCKWISE: apa yang masuk ke database). */
function SyncHistoryTab() {
  const [page, setPage] = useState(1)
  const [detailId, setDetailId] = useState<number | null>(null)
  const { data, isLoading } = useSyncHistory(page)
  // scroll to the end instead of Sebelumnya/Berikutnya (pages appended while scrolling)
  const { rows: scrollRows, footer: scrollFooter } = useInfiniteRows(data, page, setPage)

  const columns: Column<SyncBatchRow>[] = [
    { key: 'code', header: 'Code', cell: (r) => <span className="text-[13px]">{r.sync_code}</span> },
    { key: 'date', header: 'Date', cell: (r) => new Date(r.started_at).toLocaleString('en-GB') },
    { key: 'status', header: 'Status', cell: (r) => statusBadge(r.status) },
    { key: 'read', header: 'Read', cell: (r) => <span className="tabular-nums">{r.total_records}</span> },
    { key: 'insert', header: 'New', cell: (r) => <span className="tabular-nums">{r.inserted_records}</span> },
    { key: 'update', header: 'Changed', cell: (r) => <span className="tabular-nums">{r.updated_records}</span> },
    {
      key: 'delete',
      header: 'Deleted',
      cell: (r) => <span className={`tabular-nums ${r.deleted_records > 0 ? 'text-destructive' : ''}`}>{r.deleted_records}</span>,
    },
    {
      key: 'error',
      header: 'Error',
      cell: (r) => <span className={`tabular-nums ${r.error_records > 0 ? 'text-destructive' : ''}`}>{r.error_records}</span>,
    },
  ]

  return (
    <div className="space-y-4">
      <SyncStatusCard />

      <div className="flex items-center justify-between pt-2">
        <h2 className="text-base font-semibold">Sync History</h2>
        <span className="text-xs text-muted-foreground">Click a row to see details</span>
      </div>

      {detailId != null && <DetailPanel id={detailId} onClose={() => setDetailId(null)} />}

      <DataTable
        columns={columns}
        rows={scrollRows}
        footer={scrollFooter}
        rowKey={(r) => r.id}
        isLoading={isLoading}
        onRowClick={(r) => setDetailId(r.id)}
        emptyText="No sync history yet."
      />
    </div>
  )
}

/**
 * Riwayat sync Accurate — arsip saja. Sync Agent di server lama (192.168.2.41) dihapus 2026-11-28:
 * tidak ada data Accurate baru yang masuk; yang pernah masuk tetap bisa ditelusuri di sini.
 */
export function SyncPage() {
  return (
    <div className="space-y-4">
      <PageHeader title="Accurate Sync History" subtitle="Archive only: the Accurate sync agent was removed, no new Accurate data comes in." icon={<DatabaseZap className="size-5" />} />
      <SyncHistoryTab />
    </div>
  )
}
