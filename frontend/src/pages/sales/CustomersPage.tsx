import { useEffect, useState } from 'react'
import { Pencil, Plus, Users } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { useCustomers, useSaveCustomer, type Customer } from '@/features/salesOrders/api'
import { apiErrorMessage } from '@/lib/api'
import { invalidTo, toast } from '@/lib/notify'
import { PageHeader } from '@/components/PageHeader'
import { DataTable, type Column } from '@/components/DataTable'
import { FilterBar } from '@/components/FilterBar'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Modal } from '@/components/ui/modal'
import { Select } from '@/components/ui/select'

const FIELDS = [['code', 'Code', 30], ['phone', 'Phone', 40], ['email', 'Email', 150], ['tax_no', 'NPWP', 40]] as const

/** Add / edit one customer. */
export function CustomerForm({ customer, name, onClose, onSaved }: { customer?: Customer; name?: string; onClose: () => void; onSaved?: (c: Customer) => void }) {
  const save = useSaveCustomer()
  const [d, setD] = useState({ name: customer?.name ?? name ?? '', code: customer?.code ?? '', phone: customer?.phone ?? '', email: customer?.email ?? '', tax_no: customer?.tax_no ?? '', address: customer?.address ?? '', is_active: customer?.is_active ?? true })
  const [err, setErr] = useState<string | null>(null)
  const submit = () => {
    setErr(null)
    if (!d.name.trim()) return invalidTo(setErr, 'The customer name is required.')
    const opt = (v: string) => v.trim() || null
    save.mutate({ id: customer?.id, name: d.name.trim(), code: opt(d.code), phone: opt(d.phone), email: opt(d.email), tax_no: opt(d.tax_no), address: opt(d.address), ...(customer ? { is_active: d.is_active } : {}) }, {
      onSuccess: (c) => { toast.success('Customer saved.'); onSaved?.(c); onClose() }, onError: (e) => setErr(apiErrorMessage(e)),
    })
  }
  return (
    <Modal open form onClose={onClose} title={customer ? `Edit ${customer.name}` : 'New Customer'} className="max-w-lg"
      footer={<><Button variant="outline" size="sm" onClick={onClose}>Cancel</Button><Button size="sm" disabled={save.isPending} onClick={submit}>{save.isPending ? 'Saving…' : 'Save'}</Button></>}>
      <div className="space-y-3">
        <div className="space-y-1.5"><Label htmlFor="cu-name">Name *</Label><Input id="cu-name" maxLength={200} value={d.name} onChange={(e) => setD((x) => ({ ...x, name: e.target.value }))} /></div>
        <div className="grid grid-cols-2 gap-3">
          {FIELDS.map(([k, label, max]) => <div key={k} className="space-y-1.5"><Label htmlFor={`cu-${k}`}>{label}</Label><Input id={`cu-${k}`} maxLength={max} value={d[k]} onChange={(e) => setD((x) => ({ ...x, [k]: e.target.value }))} /></div>)}
        </div>
        <div className="space-y-1.5"><Label htmlFor="cu-addr">Address</Label><Input id="cu-addr" maxLength={255} value={d.address} onChange={(e) => setD((x) => ({ ...x, address: e.target.value }))} /></div>
        {customer && <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4 accent-primary" checked={d.is_active} onChange={(e) => setD((x) => ({ ...x, is_active: e.target.checked }))} /> Active</label>}
        {err && <p className="text-sm text-destructive">{err}</p>}
      </div>
    </Modal>
  )
}

export function CustomersPage() {
  const { hasPermission } = useAuth()
  const canManage = hasPermission('master.customer.manage')
  const [typed, setTyped] = useState('')
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState('')
  const [form, setForm] = useState<Customer | 'new' | null>(null)
  useEffect(() => { const t = setTimeout(() => setSearch(typed), 300); return () => clearTimeout(t) }, [typed])
  const { data, isLoading } = useCustomers({ search: search || undefined, is_active: status || undefined })
  const columns: Column<Customer>[] = [
    { key: 'name', header: 'Name', cell: (c) => <span className="font-medium">{c.name}</span> },
    { key: 'code', header: 'Code', cell: (c) => c.code ?? '' },
    { key: 'phone', header: 'Phone', cell: (c) => <span className="whitespace-nowrap">{c.phone ?? ''}</span> },
    { key: 'email', header: 'Email', cell: (c) => c.email ?? '' },
    { key: 'tax', header: 'NPWP', cell: (c) => c.tax_no ?? '' },
    { key: 'address', header: 'Address', className: 'max-w-xs', cell: (c) => <span className="block truncate" title={c.address ?? undefined}>{c.address ?? ''}</span> },
    { key: 'status', header: 'Status', cell: (c) => (c.is_active ? <Badge variant="success">Active</Badge> : <Badge variant="neutral">Inactive</Badge>) },
    ...(canManage ? [{ key: 'edit', header: <span className="sr-only">Actions</span>, className: 'text-right', cell: (c: Customer) => <Button size="sm" variant="ghost" className="h-8" onClick={() => setForm(c)}><Pencil className="size-3.5" /> Edit</Button> }] : []),
  ]
  return (
    <div className="space-y-4">
      <PageHeader title="Customers" icon={<Users className="size-5" />} actions={canManage && <Button size="sm" onClick={() => setForm('new')}><Plus className="size-4" /> New Customer</Button>} />
      <FilterBar>
        <Input className="w-full sm:max-w-sm" placeholder="Search customer…" value={typed} onChange={(e) => setTyped(e.target.value)} />
        <div className="w-full sm:w-44"><Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value)}><option value="">All statuses</option><option value="1">Active</option><option value="0">Inactive</option></Select></div>
      </FilterBar>
      <DataTable columns={columns} rows={data ?? []} rowKey={(c) => c.id} isLoading={isLoading} emptyText="No customers for this filter." />
      {form && <CustomerForm customer={form === 'new' ? undefined : form} onClose={() => setForm(null)} />}
    </div>
  )
}
