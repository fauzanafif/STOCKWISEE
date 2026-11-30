import { cn } from '@/lib/utils'

const fmt = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 4 })

/**
 * The vendor's unit (what a price is per) → the warehouse's stock unit: "1 KG → 20 PCS", "1 PCS → 1 PCS".
 * Variable content or no ratio yet: "? PCS". `onUnit` makes the left box a button (to change the purchase unit).
 */
export function UomConvert({ item, onUnit, rightOnly, className }: {
  item: { code?: string; unit: string | null; unit_id?: number | null; stock_unit?: string | null; stock_unit_id?: number | null; ratio?: number | null; conversion?: string | null }
  onUnit?: () => void
  /** only "→ 20 PCS" (the left one is a unit picker beside it) */
  rightOnly?: boolean
  className?: string
}) {
  const same = item.unit_id == null || item.unit_id === item.stock_unit_id || item.unit === item.stock_unit
  const unknown = item.conversion === 'VARIABLE' || (!same && item.ratio == null)
  const qty = same ? '1' : unknown ? '?' : fmt(item.ratio!)
  const box = 'rounded border px-1.5 py-0.5 font-medium'
  // qty [UOM] -> qty [UOM]: the vendor's unit, then the same in the warehouse's stock unit
  return (
    <div className={cn('flex flex-wrap items-center gap-1 text-xs tabular-nums', className)} title={unknown && item.conversion === 'VARIABLE' ? 'Content varies: counted at receipt' : 'Vendor unit → stock unit (warehouse)'}>
      {rightOnly ? null : <>
        <span className="font-semibold">1</span>
        {onUnit
          ? <button type="button" className={cn(box, 'border-primary/40 text-primary hover:bg-primary/5')} aria-label={`Purchase unit of ${item.code ?? ''}`.trim()} onClick={onUnit}>{item.unit}</button>
          : <span className={box}>{item.unit}</span>}
      </>}
      <span aria-hidden className="px-0.5 text-muted-foreground">→</span>
      <span className={cn('font-semibold', unknown && 'text-sky-700 dark:text-sky-300')}>{qty}</span>
      <span className={cn(box, unknown ? 'border-sky-300 text-sky-700 dark:text-sky-300' : 'bg-muted/40')}>{item.stock_unit ?? item.unit}</span>
    </div>
  )
}
