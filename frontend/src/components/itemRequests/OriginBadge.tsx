import { Factory, ClipboardList, Truck, Unplug } from 'lucide-react'
import { cn } from '@/lib/utils'
import type { RequestOrigin } from '@/features/itemRequests/api'

const KIND = {
  SO: { label: 'Sales Order', icon: Truck, tone: 'bg-orange-50 text-orange-800 dark:bg-orange-950/40 dark:text-orange-200' },
  MO: { label: 'Manufacturing', icon: Factory, tone: 'bg-indigo-50 text-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-200' },
  DSA: { label: 'Disassembly', icon: Unplug, tone: 'bg-indigo-50 text-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-200' },
}

/** Whose request it is at a glance: a Sales Order's (shipped to a customer), production's, or an employee's own. */
export function OriginBadge({ origin, withNumber }: { origin?: RequestOrigin | null; withNumber?: boolean }) {
  const k = origin ? KIND[origin.type] : null
  const Icon = k?.icon ?? ClipboardList
  return (
    <span className={cn('inline-flex items-center gap-1 whitespace-nowrap rounded px-1.5 py-0.5 text-xs font-medium', k?.tone ?? 'bg-muted text-muted-foreground')}>
      <Icon className="size-3.5" />{k?.label ?? 'Item Request'}{withNumber && origin ? ` ${origin.number}` : ''}
    </span>
  )
}
