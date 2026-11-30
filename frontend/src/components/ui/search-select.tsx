import { useEffect, useId, useRef, useState } from 'react'
import { Check, ChevronDown, Search, X } from 'lucide-react'
import { cn } from '@/lib/utils'
import { matchesWords } from '@/lib/search'

interface Option { value: string; label: string }

/** A select for a long list: opens with a search box. Arrow keys, Enter and Escape work; an empty choice clears it. */
export function SearchSelect({ id, value, options, onChange, placeholder = 'Select…', disabled, 'aria-label': label }: {
  id?: string; value: string; options: Option[]; onChange: (value: string) => void; placeholder?: string; disabled?: boolean; 'aria-label'?: string
}) {
  const [open, setOpen] = useState(false)
  const [search, setSearch] = useState('')
  const [active, setActive] = useState(0)
  const root = useRef<HTMLDivElement>(null)
  const button = useRef<HTMLButtonElement>(null)
  const list = useRef<HTMLUListElement>(null)
  const listId = useId()
  const shown = options.filter((o) => matchesWords(o.label, search))
  const current = options.find((o) => o.value === value)

  useEffect(() => {
    if (!open) return
    const away = (e: MouseEvent) => { if (!root.current?.contains(e.target as Node)) setOpen(false) }
    document.addEventListener('mousedown', away)
    return () => document.removeEventListener('mousedown', away)
  }, [open])
  useEffect(() => { list.current?.children[active]?.scrollIntoView?.({ block: 'nearest' }) }, [active, open])

  const start = () => { setSearch(''); setActive(Math.max(0, options.findIndex((o) => o.value === value))); setOpen(true) }
  const pick = (v: string) => { onChange(v); setOpen(false); button.current?.focus() }
  const keys = (e: React.KeyboardEvent) => {
    if (e.key === 'ArrowDown') { e.preventDefault(); setActive((i) => Math.min(shown.length - 1, i + 1)) }
    else if (e.key === 'ArrowUp') { e.preventDefault(); setActive((i) => Math.max(0, i - 1)) }
    else if (e.key === 'Enter') { e.preventDefault(); if (shown[active]) pick(shown[active].value) }
    // only the list closes, not the form around it
    else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); e.nativeEvent.stopImmediatePropagation(); setOpen(false); button.current?.focus() }
    else if (e.key === 'Tab') setOpen(false)
  }

  return (
    <div ref={root} className="relative">
      <button ref={button} id={id} type="button" disabled={disabled} aria-label={label} aria-haspopup="listbox" aria-expanded={open} onClick={() => (open ? setOpen(false) : start())}
        className="flex h-9 w-full items-center gap-2 rounded-md border border-input bg-card px-3 text-left text-base transition-colors focus-visible:border-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/20 disabled:cursor-not-allowed disabled:bg-muted disabled:opacity-60 sm:text-sm">
        <span className={cn('min-w-0 flex-1 truncate', !current && !value && 'text-muted-foreground')}>{current?.label ?? (value || placeholder)}</span>
        {!value && <ChevronDown className="size-4 shrink-0 text-muted-foreground" />}
      </button>
      {value && !disabled && (
        <button type="button" aria-label={`Clear ${label ?? ''}`.trim()} onClick={() => onChange('')} className="absolute right-2 top-1/2 -translate-y-1/2 rounded p-0.5 text-muted-foreground hover:bg-muted hover:text-foreground"><X className="size-4" /></button>
      )}
      {open && (
        <div className="absolute z-30 mt-1 w-full min-w-[14rem] overflow-hidden rounded-md border bg-card shadow-lg">
          <div className="relative border-b">
            <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
            <input autoFocus value={search} onChange={(e) => { setSearch(e.target.value); setActive(0) }} onKeyDown={keys} placeholder="Search…" aria-label="Search options" aria-controls={listId}
              className="h-9 w-full bg-transparent pl-9 pr-3 text-base focus:outline-none sm:text-sm" />
          </div>
          <ul ref={list} id={listId} role="listbox" aria-label={label} className="max-h-56 overflow-y-auto py-1 text-sm">
            {shown.length === 0 && <li className="px-3 py-2 text-muted-foreground">No match.</li>}
            {shown.map((o, i) => (
              <li key={o.value} role="option" aria-selected={o.value === value} onMouseEnter={() => setActive(i)} onMouseDown={(e) => e.preventDefault()} onClick={() => pick(o.value)}
                className={cn('flex cursor-pointer items-center gap-2 px-3 py-1.5', i === active && 'bg-muted', o.value === value && 'font-medium text-primary')}>
                <span className="min-w-0 flex-1 truncate" title={o.label}>{o.label}</span>{o.value === value && <Check className="size-4 shrink-0" />}
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  )
}
