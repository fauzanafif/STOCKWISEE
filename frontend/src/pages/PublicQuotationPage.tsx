import { useState } from 'react'
import { useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, FileSignature, Loader2 } from 'lucide-react'
import { api, apiErrorMessage } from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'

type State = 'OPEN' | 'ANSWERED' | 'EXPIRED' | 'UPDATING' | 'CONFIRMED' | 'CANCELLED' | 'PENDING'
interface PublicQuotation {
  state: State; number: string; customer_name: string; quotation_date?: string; valid_until?: string
  payment_terms?: string | null; delivery_terms?: string | null; delivery_address?: string | null; delivery?: string | null; notes?: string | null
  ppn_rate?: number; subtotal?: number; ppn_amount?: number; total?: number
  lines?: { description: string | null; code: string | null; qty: number; unit: string | null; price: number; discount_pct: number; line_total: number; note: string | null }[]
  response?: { value: 'ACCEPTED' | 'CHANGES' | 'DECLINED'; name: string | null; at: string | null } | null
}
const rp = (n?: number) => 'Rp ' + (n ?? 0).toLocaleString('id-ID')
const day = (d?: string | null) => (d ? new Date(d).toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }) : '-')
const STATE: Record<State, string> = {
  OPEN: '', ANSWERED: 'Thank you, your answer was received.', EXPIRED: 'This quotation is no longer valid. Please contact us for a new one.',
  UPDATING: 'This quotation is being updated. You will receive the new version shortly.', CONFIRMED: 'This quotation was confirmed and is being processed.',
  CANCELLED: 'This quotation was withdrawn.', PENDING: 'This quotation is not ready yet.',
}
const ANSWER = { ACCEPTED: 'Accepted', CHANGES: 'Changes requested', DECLINED: 'Declined' }

/** /quotation/:token — the customer's view of a quotation (no account). Answering never creates an order. */
export function PublicQuotationPage() {
  const { token = '' } = useParams()
  const qc = useQueryClient()
  const { data, isLoading, isError, error } = useQuery({ queryKey: ['public-quotation', token], queryFn: async () => (await api.get<{ data: PublicQuotation }>(`/api/public/quotations/${token}`)).data.data, retry: false })
  const [choice, setChoice] = useState<'ACCEPTED' | 'CHANGES' | 'DECLINED' | null>(null)
  const [name, setName] = useState('')
  const [note, setNote] = useState('')
  const [po, setPo] = useState('')
  const [files, setFiles] = useState<File[]>([])
  const [website, setWebsite] = useState('')
  const [err, setErr] = useState<string | null>(null)
  const respond = useMutation({
    mutationFn: async () => {
      const form = new FormData()
      form.append('response', choice!)
      form.append('name', name.trim())
      if (note.trim()) form.append('note', note.trim())
      if (po.trim()) form.append('po_number', po.trim())
      form.append('website', website)
      files.forEach((f) => form.append('files[]', f))
      return (await api.post<{ data: PublicQuotation }>(`/api/public/quotations/${token}/respond`, form)).data.data
    },
    onSuccess: (d) => { qc.setQueryData(['public-quotation', token], d); setChoice(null) },
    onError: (e) => setErr(apiErrorMessage(e)),
  })
  const send = () => {
    setErr(null)
    if (!name.trim()) return setErr('Please fill in your name.')
    if (choice === 'CHANGES' && !note.trim()) return setErr('Please describe the changes you need.')
    respond.mutate()
  }

  return (
    <div className="min-h-screen bg-muted/30 px-4 py-8">
      <div className="mx-auto max-w-3xl space-y-4">
        <div className="flex items-center gap-2 text-sm text-muted-foreground"><FileSignature className="size-5" /> Sales Quotation</div>
        {isLoading && <div className="flex justify-center py-24"><Loader2 className="size-6 animate-spin text-muted-foreground" /></div>}
        {isError && <div className="rounded-lg border bg-card p-8 text-center text-sm">{apiErrorMessage(error)}</div>}
        {data && (
          <div className="space-y-4 rounded-lg border bg-card p-5 shadow-sm">
            <div className="flex flex-wrap items-end justify-between gap-2 border-b pb-3">
              <div><h1 className="font-mono text-xl font-semibold">{data.number}</h1><div className="text-sm text-muted-foreground">For {data.customer_name}</div></div>
              {data.valid_until && <div className="text-right text-sm"><div className="text-muted-foreground">Valid until</div><div className="font-medium">{day(data.valid_until)}</div></div>}
            </div>
            {STATE[data.state] && <p className="rounded-md bg-muted px-3 py-2 text-sm">{STATE[data.state]}{data.response ? ` (${ANSWER[data.response.value]} by ${data.response.name ?? '-'})` : ''}</p>}
            {data.lines && (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="text-left text-xs text-muted-foreground"><tr><th className="py-2">Description</th><th className="py-2 text-right">Qty</th><th className="py-2 text-right">Price</th><th className="py-2 text-right">Disc.</th><th className="py-2 text-right">Amount</th></tr></thead>
                  <tbody>{data.lines.map((l, i) => (
                    <tr key={i} className="border-t"><td className="py-2">{l.description}{l.note && <div className="text-xs text-muted-foreground">{l.note}</div>}</td>
                      <td className="whitespace-nowrap py-2 text-right tabular-nums">{l.qty.toLocaleString('id-ID')} {l.unit}</td><td className="whitespace-nowrap py-2 text-right tabular-nums">{rp(l.price)}</td>
                      <td className="py-2 text-right tabular-nums">{l.discount_pct ? `${l.discount_pct}%` : ''}</td><td className="whitespace-nowrap py-2 text-right tabular-nums">{rp(l.line_total)}</td></tr>
                  ))}</tbody>
                  <tfoot className="border-t text-right">
                    <tr><td colSpan={4} className="pt-2 text-muted-foreground">Subtotal</td><td className="pt-2 tabular-nums">{rp(data.subtotal)}</td></tr>
                    <tr><td colSpan={4} className="text-muted-foreground">{data.ppn_rate ? `PPN ${data.ppn_rate}%` : 'No PPN'}</td><td className="tabular-nums">{rp(data.ppn_amount)}</td></tr>
                    <tr className="font-semibold"><td colSpan={4} className="pb-2">Total</td><td className="pb-2 tabular-nums">{rp(data.total)}</td></tr>
                  </tfoot>
                </table>
              </div>
            )}
            <dl className="grid gap-2 text-sm sm:grid-cols-2">
              {data.payment_terms && <div><dt className="text-xs text-muted-foreground">Payment terms</dt><dd>{data.payment_terms}</dd></div>}
              {data.delivery_terms && <div><dt className="text-xs text-muted-foreground">Delivery terms</dt><dd>{data.delivery_terms}</dd></div>}
              {data.delivery && <div><dt className="text-xs text-muted-foreground">Delivery</dt><dd>{data.delivery}</dd></div>}
              {data.delivery_address && <div><dt className="text-xs text-muted-foreground">Delivery address</dt><dd>{data.delivery_address}</dd></div>}
              {data.notes && <div className="sm:col-span-2"><dt className="text-xs text-muted-foreground">Notes</dt><dd className="whitespace-pre-wrap">{data.notes}</dd></div>}
            </dl>
            {data.state === 'OPEN' && (
              <div className="space-y-3 border-t pt-4">
                {!choice ? (
                  <div className="flex flex-wrap gap-2">
                    <Button onClick={() => setChoice('ACCEPTED')}><CheckCircle2 className="size-4" /> Accept quotation</Button>
                    <Button variant="outline" onClick={() => setChoice('CHANGES')}>Request changes</Button>
                    <Button variant="outline" className="text-destructive" onClick={() => setChoice('DECLINED')}>Decline</Button>
                  </div>
                ) : (
                  <div className="space-y-3">
                    <div className="text-sm font-medium">{ANSWER[choice]}</div>
                    <Input aria-label="Your name" placeholder="Your name *" maxLength={150} value={name} onChange={(e) => setName(e.target.value)} />
                    {choice === 'ACCEPTED' && <>
                      <Input aria-label="PO number" placeholder="Your PO number (optional)" maxLength={60} value={po} onChange={(e) => setPo(e.target.value)} />
                      <label className="block text-sm"><span className="text-xs text-muted-foreground">Attach your PO document (optional, PDF / image, max 10 MB each)</span>
                        <Input type="file" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx" onChange={(e) => setFiles(Array.from(e.target.files ?? []).slice(0, 5))} /></label>
                    </>}
                    <Textarea rows={3} maxLength={1000} aria-label="Note" placeholder={choice === 'CHANGES' ? 'What should be changed? *' : 'Note (optional)'} value={note} onChange={(e) => setNote(e.target.value)} />
                    <input type="text" tabIndex={-1} autoComplete="off" className="hidden" aria-hidden value={website} onChange={(e) => setWebsite(e.target.value)} />
                    {err && <p className="text-sm text-destructive">{err}</p>}
                    <div className="flex gap-2"><Button variant="ghost" onClick={() => setChoice(null)}>Back</Button><Button disabled={respond.isPending} onClick={send}>{respond.isPending && <Loader2 className="size-4 animate-spin" />} Send answer</Button></div>
                  </div>
                )}
              </div>
            )}
          </div>
        )}
      </div>
    </div>
  )
}
