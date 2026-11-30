import { expect, it, vi } from 'vitest'
import { fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { PoReadyPage } from './PoFlowPages'

const pi = { vendor_id: 7, vendor_name: 'PT VENDOR', unit_price: 1000, po_unit: 'PCS', po_unit_id: 1, po_qty: 4, ratio: 1, base_unit: null, variable: false, need_base: 4, price_type: null, ppn_rate: null, valid_until: null }
const line = (id: number, description: string, no: string | null, priced = false) => ({ id, item_id: id, item_code: `C${id}`, description, qty: 4, unit: 'PCS', unit_id: 1, stage: 'SIAP', po: null,
  ppb: no ? { id: 1, no_ppb: no, divisi: 'IT', peminta: 'Budi', tgl_ppb: null, tgl_diperlukan: null } : null, direct: no ? null : { date: '2026-11-26', requester: 'Fauzan', divisi: 'IT', needed: null, notes: null },
  pi: priced ? pi : null, quotes: [] })
const lines = [line(1, 'Bearing', 'PR/001'), line(2, 'Kabel', null), line(3, 'Baut', 'PR/002', true), line(4, 'Cat', 'PR/002'), line(5, 'Oli', 'PR/003', true)]

vi.mock('@/features/poDrafts/api', async (original) => ({ ...(await original<object>()), usePoDraftLines: () => ({ data: { data: lines, meta: { stages: {} } }, isLoading: false }), usePoDraftActions: () => ({}) }))
vi.mock('@/pages/PriceListDraftPages', () => ({ NewDraftModal: () => null }))
vi.mock('@/components/PoCreateModal', () => ({ PoCreateModal: () => null }))
vi.mock('@/auth/AuthContext', () => ({ useAuth: () => ({ hasPermission: () => true, user: null }) }))

const row = (no: string) => screen.getByText(no).closest('tr')!

it('Orders shows one row per Purchase Request number; the arrow opens its items', () => {
  render(<MemoryRouter><PoReadyPage /></MemoryRouter>)
  expect(screen.getByText('PR/001')).toBeInTheDocument()
  expect(screen.getByText('Non-PR')).toBeInTheDocument()
  expect(screen.queryByText('Bearing')).toBeNull() // closed
  fireEvent.click(screen.getByRole('button', { name: 'Show the items of PR/001' }))
  expect(screen.getByText('Bearing')).toBeInTheDocument()
  fireEvent.click(screen.getByRole('button', { name: 'Expand all' }))
  expect(screen.getByText('Kabel')).toBeInTheDocument()
  fireEvent.change(screen.getByLabelText('Source'), { target: { value: 'ITEM' } })
  expect(screen.queryByText('PR/001')).toBeNull()
  expect(screen.getByText('Non-PR')).toBeInTheDocument()
})

it('each Purchase Request says No PI yet, PI incomplete or Ready to PO, and can be filtered by it', () => {
  render(<MemoryRouter><PoReadyPage /></MemoryRouter>)
  expect(within(row('PR/001')).getByText('No PI yet')).toBeInTheDocument()
  expect(within(row('PR/002')).getByText('PI incomplete')).toBeInTheDocument()
  expect(within(row('PR/002')).getByText('1 of 2 ready')).toBeInTheDocument()
  expect(within(row('PR/003')).getByText('Ready to PO')).toBeInTheDocument()
  fireEvent.change(screen.getByLabelText('Status'), { target: { value: 'READY' } })
  expect(screen.queryByText('PR/001')).toBeNull()
  expect(screen.getByText('PR/003')).toBeInTheDocument()
})

it('the box of a Purchase Request ticks all its items', () => {
  render(<MemoryRouter><PoReadyPage /></MemoryRouter>)
  fireEvent.click(screen.getByLabelText('Select all items of PR/002'))
  expect(screen.getByText(/2 items selected · 1 ready for PO · 1 without PI/)).toBeInTheDocument()
})
