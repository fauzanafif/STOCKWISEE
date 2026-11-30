import { expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { SalesOrderFormPage } from './SalesOrderFormPage'

const save = vi.fn()
const customer = { id: 5, name: 'PT PELANGGAN', code: null, address: 'Jl. Satu', phone: null, email: null, tax_no: null, is_active: true }
vi.mock('@/features/salesOrders/api', () => ({ useCustomers: () => ({ data: [customer] }), useSaveSo: () => ({ mutate: save, isPending: false }), useSo: () => ({}) }))
vi.mock('@/features/inventory/api', () => ({ useItemLookup: (q: string) => ({ data: q.length >= 2 ? [{ id: 9, code: 'BUK.001', description: 'BUKU TULIS 58', unit: 'PCS' }] : [] }) }))
vi.mock('@/auth/AuthContext', () => ({ useAuth: () => ({ hasPermission: () => false }) }))
vi.mock('./CustomersPage', () => ({ CustomerForm: () => null }))

it('items are typed freely, no price; a suggestion of the master may be picked', () => {
  render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><SalesOrderFormPage /></MemoryRouter></QueryClientProvider>)
  expect(screen.queryByLabelText(/^Price/)).toBeNull()
  fireEvent.focus(screen.getByLabelText('Customer'))
  fireEvent.click(screen.getByText('PT PELANGGAN'))

  const names = () => screen.getAllByPlaceholderText(/thick notebook/)
  fireEvent.change(names()[0], { target: { value: 'buku tebal' } })
  fireEvent.change(screen.getByLabelText('Quantity 1'), { target: { value: '3' } })
  fireEvent.change(screen.getByLabelText('Unit 1'), { target: { value: 'pak' } })
  fireEvent.click(screen.getByRole('button', { name: /Add item/ }))
  fireEvent.change(names()[1], { target: { value: 'buku' } })
  fireEvent.click(screen.getAllByText(/BUKU TULIS 58/).at(-1)!)
  fireEvent.change(screen.getByLabelText('Quantity 2'), { target: { value: '2' } })
  fireEvent.click(screen.getByRole('radio', { name: /Picked up by the customer/ }))
  fireEvent.click(screen.getByRole('button', { name: /Save draft/ }))
  expect(save.mock.calls[0][0].data.delivery_method).toBe('PICKUP')

  expect(save.mock.calls[0][0].data.lines).toMatchObject([
    { item_id: null, description: 'buku tebal', qty: '3', unit: 'pak' },
    { item_id: 9, description: 'BUKU TULIS 58', qty: '2', unit: 'PCS' },
  ])
})
