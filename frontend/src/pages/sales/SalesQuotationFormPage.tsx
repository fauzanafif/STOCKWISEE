import { useRef, useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { Info, Loader2, Plus, Trash2, Type, X } from 'lucide-react'
import { apiErrorMessage } from '@/lib/api'
import { toast } from '@/lib/notify'
import { useAuth } from '@/auth/AuthContext'
import type { Customer } from '@/features/salesOrders/api'
import { useSaveSq, useSiReference, useSq, type SiRow, type SqDetail } from '@/features/salesQuotations/api'
import { DeliveryMethodField, type DeliveryMethod } from '@/components/sales/DeliveryMethod'
import { useItemLookup, type ItemLookupResult } from '@/features/inventory/api'
import { CustomerPicker, UnitSelect } from './SalesOrderFormPage'
import { rupiah } from './SalesOrderDetailPage'
import { BackLink } from '@/components/BackLink'
import { DetailFallback } from '@/components/DetailFallback'
import { PageHeader } from '@/components/PageHeader'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'

interface Line {
  key: string; type: 'ITEM' | 'TEXT'; item_id: number | null; code: string | null; description: string; unit: string; baseUnit: string | null
  qty: string; price: string; discount: string; note: string
}
let seq = 0
const emptyLine = (type: Line['type'] = 'ITEM'): Line => ({ key: `n${++seq}`, type, item_id: null, code: null, description: '', unit: '', baseUnit: null, qty: '', price: '', discount: '', note: '' })
/** "1.250,5" and "1250.5" both read as the number */
const num = (v: string) => {
  const t = v.trim().replace(/\s/g, '')
  if (/^\d{1,3}(\.\d{3})+(,\d+)?$/.test(t)) return Number(t.replace(/\./g, '').replace(',', '.'))
  return Number(t.replace(',', '.') || 0)
}
const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const inDays = (n: number) => { const d = new Date(); d.setDate(d.getDate() + n); return ymd(d) }
const lineTotal = (l: Line) => Math.round(num(l.qty) * num(l.price) * (1 - Math.min(Math.max(num(l.discount), 0), 100) / 100) * 100) / 100

/** An item of the Product Master: a quotation line is always one (text lines aside). */
function ItemPicker({ line, onPick, onClear }: { line: Line; onPick: (it: ItemLookupResult) => void; onClear: () => void }) {
  const [q, setQ] = useState('')
  const [open, setOpen] = useState(false)
  const lookup = useItemLookup(open ? q : '')
  if (line.item_id) {
    return (
      <div className="flex items-start justify-between gap-2 rounded-md border px-2.5 py-1.5 text-sm">
        <div className="min-w-0"><div className="font-medium">{line.description}</div><div className="text-[11px] text-muted-foreground">{line.code}</div></div>
        <button type="button" aria-label="Change item" className="text-muted-foreground hover:text-foreground" onClick={onClear}><X className="size-4" /></button>
      </div>
    )
  }
  const found = (lookup.data ?? []).slice(0, 10)
  return (
    <div className="relative" onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setOpen(false) }}>
      <Input data-name aria-label={`Item ${line.key}`} placeholder="Search the Product Master…" value={q} onFocus={() => setOpen(true)} onChange={(e) => { setQ(e.target.value); setOpen(true) }} />
      {open && q.trim().length >= 2 && (
        <ul className="absolute z-20 mt-1 max-h-64 w-full min-w-[20rem] overflow-auto rounded-md border bg-card text-sm shadow-md">
          {lookup.isLoading && <li className="px-3 py-2 text-muted-foreground">Searching…</li>}
          {!lookup.isLoading && found.length === 0 && <li className="px-3 py-2 text-muted-foreground">Not in the Product Master. A service or special description? Use a text line.</li>}
          {found.map((it) => (
            <li key={it.id}><button type="button" className="block w-full px-3 py-2 text-left hover:bg-muted" onClick={() => { onPick(it); setOpen(false); setQ('') }}>
              <span className="text-[13px] text-muted-foreground">{it.code}</span> {it.description}</button></li>
          ))}
        </ul>
      )}
    </div>
  )
}

/** Sales Information found for this customer and item: a hint the user may copy, nothing more. */
function SiHint({ rows, line, onUse }: { rows: SiRow[]; line: Line; onUse: (price: number, unit: string | null) => void }) {
  const hit = rows.find((r) => r.kind === 'PRICE' && r.item_id === line.item_id && r.price != null)
  if (!hit) return null
  return (
    <div className="mt-0.5 flex flex-wrap items-center gap-1 text-[11px] text-sky-700 dark:text-sky-300">
      <Info className="size-3" /> SI: {rupiah(hit.price)}{hit.unit ? ` / ${hit.unit}` : ''} · {hit.title}{hit.customer_name ? '' : ' (all customers)'}
      <button type="button" className="underline" onClick={() => onUse(hit.price!, hit.unit)}>use</button>
    </div>
  )
}

function SqForm({ sq }: { sq?: SqDetail }) {
  const navigate = useNavigate()
  const save = useSaveSq()
  const { hasPermission } = useAuth()
  const [customer, setCustomer] = useState<Customer | null>(sq?.customer ?? null)
  const [h, setH] = useState({
    quotation_date: sq?.quotation_date ?? ymd(new Date()), valid_until: sq?.valid_until ?? inDays(14), payment_terms: sq?.payment_terms ?? '', delivery_terms: sq?.delivery_terms ?? '',
    delivery_address: sq?.delivery_address ?? '', delivery_note: sq?.delivery_note ?? '', notes: sq?.notes ?? '', ppn_rate: String(sq?.ppn_rate ?? 11),
  })
  const [method, setMethod] = useState<DeliveryMethod | ''>(sq?.delivery_method ?? '')
  const [lines, setLines] = useState<Line[]>(() => (sq?.lines.length ? sq.lines.map((l) => ({
    key: `l${l.id}`, type: l.line_type, item_id: l.item_id, code: l.item_code, description: l.description ?? '', unit: l.unit ?? '', baseUnit: l.base_unit,
    qty: String(l.qty), price: String(l.price), discount: l.discount_pct ? String(l.discount_pct) : '', note: l.note ?? '',
  })) : [emptyLine()]))
  const [err, setErr] = useState<string | null>(null)
  const root = useRef<HTMLDivElement>(null)
  const si = useSiReference(customer?.id ?? null, lines.flatMap((l) => (l.item_id ? [l.item_id] : [])), hasPermission('si.view'))
  const set = (k: keyof typeof h) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement>) => setH((x) => ({ ...x, [k]: e.target.value }))
  const change = (key: string, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  const remove = (key: string) => setLines((ls) => (ls.length > 1 ? ls.filter((l) => l.key !== key) : [emptyLine()]))
  const add = (type: Line['type']) => { setLines((ls) => [...ls, emptyLine(type)]); setTimeout(() => { const all = root.current?.querySelectorAll<HTMLInputElement>('[data-name]'); all?.[all.length - 1]?.focus() }, 0) }
  const filled = lines.filter((l) => l.item_id || l.description.trim() || l.qty.trim() || l.price.trim())
  const subtotal = filled.reduce((s, l) => s + lineTotal(l), 0)
  const ppn = Math.round(subtotal * Number(h.ppn_rate)) / 100
  const terms = (si.data ?? []).filter((r) => r.kind !== 'PRICE')

  const submit = () => {
    setErr(null)
    if (!customer) return setErr('Select the customer.')
    if (!h.valid_until) return setErr('Fill in how long the quotation is valid.')
    if (filled.length === 0) return setErr('Add at least one line.')
    const bad = filled.findIndex((l) => (l.type === 'ITEM' ? !l.item_id : !l.description.trim()) || !(num(l.qty) > 0) || l.price.trim() === '' || num(l.price) < 0)
    if (bad >= 0) return setErr(`Line ${bad + 1}: ${filled[bad].type === 'ITEM' ? 'pick the item from the Product Master' : 'write the description'}, the quantity (more than 0) and the price.`)
    save.mutate({
      id: sq?.id,
      data: {
        customer_id: customer.id, quotation_date: h.quotation_date, valid_until: h.valid_until, payment_terms: h.payment_terms.trim() || null, delivery_terms: h.delivery_terms.trim() || null,
        delivery_address: h.delivery_address.trim() || null, delivery_method: method || null, delivery_note: h.delivery_note.trim() || null, ppn_rate: Number(h.ppn_rate), notes: h.notes.trim() || null,
        lines: filled.map((l) => ({ line_type: l.type, item_id: l.type === 'ITEM' ? l.item_id : null, description: l.description.trim() || null, qty: String(num(l.qty)), unit: l.unit.trim() || null,
          price: String(num(l.price)), discount_pct: String(num(l.discount)), note: l.note.trim() || null })),
      },
    }, {
      onSuccess: (d) => { toast.success(sq ? 'Quotation saved.' : `${d.label} created.`); navigate(`/sales-quotations/${d.id}`, { replace: true }) },
      onError: (e) => setErr(apiErrorMessage(e)),
    })
  }

  return (
    <div className="space-y-4">
      <BackLink to={sq ? `/sales-quotations/${sq.id}` : '/sales-quotations'} label={sq ? sq.label : 'Sales Quotations'} />
      <PageHeader title={sq ? `Edit ${sq.label}` : 'New Sales Quotation'} actions={<Button size="sm" disabled={save.isPending} onClick={submit}>{save.isPending && <Loader2 className="size-4 animate-spin" />} Save draft</Button>} />
      {sq?.revision_reason && <Card className="border-amber-300 bg-amber-50/60 p-3 text-sm dark:bg-amber-950/30">Revision {sq.revision}: {sq.revision_reason}</Card>}
      {sq?.decision?.value === 'REVISION' && sq.decision.note && <Card className="border-orange-300 bg-orange-50/60 p-3 text-sm dark:bg-orange-950/30">The Director asks: {sq.decision.note}</Card>}
      <Card className="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4">
        <div className="space-y-1.5 sm:col-span-2"><Label>Customer *</Label>
          {sq && sq.revision > 0 ? <div className="rounded-md border px-3 py-2 text-sm font-medium">{customer?.name}</div>
            : <CustomerPicker value={customer} onChange={(c) => { setCustomer(c); if (c?.address && !h.delivery_address) setH((x) => ({ ...x, delivery_address: c.address ?? '' })) }} />}
        </div>
        <div className="space-y-1.5"><Label htmlFor="sq-date">Quotation date *</Label><Input id="sq-date" type="date" value={h.quotation_date} onChange={set('quotation_date')} /></div>
        <div className="space-y-1.5"><Label htmlFor="sq-valid">Valid until *</Label><Input id="sq-valid" type="date" min={h.quotation_date} value={h.valid_until} onChange={set('valid_until')} /></div>
        <div className="space-y-1.5"><Label htmlFor="sq-pay">Payment terms</Label><Input id="sq-pay" maxLength={100} placeholder="e.g. Net 30" value={h.payment_terms} onChange={set('payment_terms')} /></div>
        <div className="space-y-1.5"><Label htmlFor="sq-dterms">Delivery terms</Label><Input id="sq-dterms" maxLength={255} placeholder="e.g. Franco customer's warehouse" value={h.delivery_terms} onChange={set('delivery_terms')} /></div>
        <div className="space-y-1.5 sm:col-span-2"><Label htmlFor="sq-addr">Delivery address</Label><Input id="sq-addr" maxLength={255} value={h.delivery_address} onChange={set('delivery_address')} /></div>
        <div className="space-y-1.5 sm:col-span-2 lg:col-span-4"><Label>Delivery</Label>
          <DeliveryMethodField value={method} note={h.delivery_note} onChange={setMethod} onNote={(n) => setH((x) => ({ ...x, delivery_note: n }))} /></div>
        {terms.length > 0 && (
          <div className="space-y-1 rounded-md border border-sky-200 bg-sky-50/60 p-3 text-xs sm:col-span-2 lg:col-span-4 dark:border-sky-900 dark:bg-sky-950/30">
            <div className="font-medium text-sky-800 dark:text-sky-200">Sales Information for {customer?.name} (reference only)</div>
            {terms.map((t) => <div key={t.id}><span className="font-medium">{t.kind_label}: {t.title}</span>{[t.item_code, t.payment_terms && `payment ${t.payment_terms}`, t.delivery_terms && `delivery ${t.delivery_terms}`, t.content].filter(Boolean).map((x) => ` · ${x}`)}</div>)}
          </div>
        )}
      </Card>

      <div ref={root} className="overflow-visible rounded-lg border bg-card">
        <div className="flex items-center justify-between border-b bg-muted/40 px-3 py-2">
          <span className="text-sm font-semibold">Lines</span>
          <span className="text-xs text-muted-foreground">Items from the Product Master; a text line is a service or description and never touches stock</span>
        </div>
        <div className="hidden grid-cols-[2rem_minmax(0,1.8fr)_6rem_7rem_8rem_5rem_8rem_2.25rem] gap-2 border-b px-3 py-2 text-xs font-medium text-muted-foreground lg:grid">
          <span>#</span><span>Item / description *</span><span className="text-right">Qty *</span><span>Unit</span><span className="text-right">Price *</span><span className="text-right">Disc. %</span><span className="text-right">Subtotal</span><span />
        </div>
        <ul className="divide-y">
          {lines.map((l, i) => (
            <li key={l.key} className="grid grid-cols-2 gap-2 px-3 py-2.5 lg:grid-cols-[2rem_minmax(0,1.8fr)_6rem_7rem_8rem_5rem_8rem_2.25rem] lg:items-start">
              <span className="hidden pt-2 text-sm tabular-nums text-muted-foreground lg:block">{i + 1}</span>
              <div className="col-span-2 lg:col-span-1">
                {l.type === 'ITEM'
                  ? <ItemPicker line={l} onPick={(it) => change(l.key, { item_id: it.id, code: it.code, description: it.description, unit: it.unit ?? '', baseUnit: it.unit })} onClear={() => change(l.key, { item_id: null, code: null, description: '', unit: '', baseUnit: null })} />
                  : <Input data-name aria-label={`Description ${i + 1}`} placeholder="Service or description, e.g. Delivery cost" maxLength={400} value={l.description} onChange={(e) => change(l.key, { description: e.target.value })} />}
                <div className="mt-0.5 text-[11px] text-muted-foreground">{l.type === 'TEXT' ? 'Text line · no stock' : null}</div>
                {l.item_id && <SiHint rows={si.data ?? []} line={l} onUse={(price, unit) => change(l.key, { price: String(price), ...(unit ? { unit } : {}) })} />}
                <Input className="mt-1 h-8 text-xs" aria-label={`Notes ${i + 1}`} placeholder="Line note (optional)" maxLength={255} value={l.note} onChange={(e) => change(l.key, { note: e.target.value })} />
              </div>
              <Input className="text-right tabular-nums" inputMode="decimal" aria-label={`Quantity ${i + 1}`} placeholder="0" value={l.qty} onChange={(e) => change(l.key, { qty: e.target.value })} />
              {l.item_id ? <UnitSelect line={l} onChange={(unit) => change(l.key, { unit })} />
                : <Input aria-label={`Unit ${i + 1}`} placeholder={l.type === 'TEXT' ? 'LOT' : '—'} disabled={l.type === 'ITEM'} maxLength={20} value={l.unit} onChange={(e) => change(l.key, { unit: e.target.value })} />}
              <Input className="text-right tabular-nums" inputMode="decimal" aria-label={`Price ${i + 1}`} placeholder="0" value={l.price} onChange={(e) => change(l.key, { price: e.target.value })} />
              <Input className="text-right tabular-nums" inputMode="decimal" aria-label={`Discount ${i + 1}`} placeholder="0" value={l.discount} onChange={(e) => change(l.key, { discount: e.target.value })} />
              <div className="pt-2 text-right text-sm font-medium tabular-nums">{rupiah(lineTotal(l))}</div>
              <Button variant="ghost" size="sm" aria-label={`Remove line ${i + 1}`} onClick={() => remove(l.key)}><Trash2 className="size-4" /></Button>
            </li>
          ))}
        </ul>
        <div className="flex flex-wrap gap-2 border-t px-3 py-2">
          <Button variant="outline" size="sm" onClick={() => add('ITEM')}><Plus className="size-4" /> Add item</Button>
          <Button variant="outline" size="sm" onClick={() => add('TEXT')}><Type className="size-4" /> Add text line</Button>
        </div>
        <div className="grid gap-4 border-t p-4 sm:grid-cols-[1fr_18rem]">
          <div className="space-y-1.5"><Label htmlFor="sq-notes">Notes</Label><Textarea id="sq-notes" rows={3} maxLength={2000} value={h.notes} onChange={set('notes')} /></div>
          <dl className="space-y-1 text-sm">
            <div className="flex justify-between"><dt className="text-muted-foreground">Subtotal</dt><dd className="tabular-nums">{rupiah(subtotal)}</dd></div>
            <div className="flex items-center justify-between gap-2"><dt><Select aria-label="PPN" className="h-8 w-28" value={h.ppn_rate} onChange={set('ppn_rate')}><option value="0">No PPN</option><option value="11">PPN 11%</option><option value="12">PPN 12%</option></Select></dt><dd className="tabular-nums">{rupiah(ppn)}</dd></div>
            <div className="flex justify-between border-t pt-1 font-semibold"><dt>Total</dt><dd className="tabular-nums">{rupiah(subtotal + ppn)}</dd></div>
          </dl>
        </div>
      </div>
      {err && <p role="alert" className="text-sm text-destructive">{err}</p>}
    </div>
  )
}

/** New Sales Quotation, or a draft / a version sent back for revision. */
export function SalesQuotationFormPage() {
  const { id } = useParams()
  return id ? <EditForm id={Number(id)} /> : <SqForm />
}

function EditForm({ id }: { id: number }) {
  const { data, isLoading } = useSq(id)
  if (isLoading || !data) return <DetailFallback loading={isLoading} />
  if (!data.can.edit) return <p className="mt-10 text-center text-sm text-muted-foreground">{data.label} can no longer be edited. An approved quotation is changed with a revision.</p>
  return <SqForm key={data.id} sq={data} />
}
