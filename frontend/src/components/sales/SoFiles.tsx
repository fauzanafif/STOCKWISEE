import { useRef } from 'react'
import { FileImage, FileSpreadsheet, FileText, Loader2, Paperclip, X } from 'lucide-react'
import { cn } from '@/lib/utils'

export const SO_FILE_ACCEPT = '.pdf,.jpg,.jpeg,.png,.webp,.heic,.doc,.docx,.xls,.xlsx,.csv,.txt'
const MAX_MB = 10

/** One document as an icon only: its name (and size) on hover; the kind told by the icon. */
function FileIcon({ name, mime, size, onOpen, onRemove }: { name: string; mime?: string | null; size?: number; onOpen?: () => void; onRemove?: () => void }) {
  const ext = name.split('.').pop()?.toLowerCase() ?? ''
  const Icon = (mime ?? '').startsWith('image/') || ['jpg', 'jpeg', 'png', 'webp', 'heic'].includes(ext) ? FileImage
    : ['xls', 'xlsx', 'csv'].includes(ext) ? FileSpreadsheet : FileText
  const title = `${name}${size ? ` · ${(size / 1024 / 1024).toFixed(size > 1024 * 1024 ? 1 : 2)} MB` : ''}`
  return (
    <span className="group relative inline-flex">
      <button type="button" title={title} aria-label={onOpen ? `Download ${name}` : name} onClick={onOpen} disabled={!onOpen}
        className={cn('flex size-9 items-center justify-center rounded-md border bg-card text-primary', onOpen ? 'hover:bg-primary/5' : 'cursor-default')}>
        <Icon className="size-5" />
      </button>
      {onRemove && (
        <button type="button" aria-label={`Remove ${name}`} title={`Remove ${name}`} onClick={onRemove}
          className="absolute -right-1.5 -top-1.5 hidden size-4 items-center justify-center rounded-full bg-destructive text-white group-hover:flex group-focus-within:flex">
          <X className="size-3" />
        </button>
      )}
    </span>
  )
}

/**
 * The documents of a Sales Order as icons, with one paperclip to add more: saved ones (open / remove) and, on a new
 * order, the ones picked that go up with it.
 */
export function SoFiles({ saved = [], pending = [], busy, onPick, onOpen, onRemoveSaved, onRemovePending, readOnly }: {
  saved?: { id: number; name: string; mime: string | null; size: number }[]
  pending?: File[]
  busy?: boolean
  onPick?: (files: File[], error?: string) => void
  onOpen?: (id: number) => void
  onRemoveSaved?: (id: number) => void
  onRemovePending?: (index: number) => void
  readOnly?: boolean
}) {
  const input = useRef<HTMLInputElement>(null)
  return (
    <div className="flex flex-wrap items-center gap-2">
      {saved.map((f) => <FileIcon key={f.id} name={f.name} mime={f.mime} size={f.size} onOpen={onOpen ? () => onOpen(f.id) : undefined} onRemove={!readOnly && onRemoveSaved ? () => onRemoveSaved(f.id) : undefined} />)}
      {pending.map((f, i) => <FileIcon key={`${f.name}-${i}`} name={`${f.name} (not uploaded yet)`} mime={f.type} size={f.size} onRemove={onRemovePending ? () => onRemovePending(i) : undefined} />)}
      {!readOnly && onPick && (
        <>
          <button type="button" title="Upload documents (PDF, image, Word, Excel; max 10 MB each)" aria-label="Upload documents" disabled={busy} onClick={() => input.current?.click()}
            className="flex size-9 items-center justify-center rounded-md border border-dashed text-muted-foreground hover:border-primary hover:text-primary disabled:opacity-50">
            {busy ? <Loader2 className="size-4 animate-spin" /> : <Paperclip className="size-4" />}
          </button>
          <input ref={input} type="file" multiple hidden accept={SO_FILE_ACCEPT} aria-label="Document files"
            onChange={(e) => {
              const files = Array.from(e.target.files ?? [])
              e.target.value = ''
              const big = files.find((f) => f.size > MAX_MB * 1024 * 1024)
              onPick(files.filter((f) => f.size <= MAX_MB * 1024 * 1024), big ? `${big.name} is over ${MAX_MB} MB.` : undefined)
            }} />
        </>
      )}
    </div>
  )
}
