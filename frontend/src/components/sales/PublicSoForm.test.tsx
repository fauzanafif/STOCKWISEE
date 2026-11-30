import { expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { PublicSoForm } from './PublicSoForm'

const post = vi.fn(async (url: string, _body?: unknown) => { void _body
  if (url.endsWith('/customers')) return { data: { data: [{ id: 5, name: 'PT PELANGGAN', code: null, address: 'Jl. Satu' }] } }
  if (url.endsWith('/items')) return { data: { data: [] } }
  return { data: { data: { number: 'SO/26/XI/009' } } }
})
vi.mock('@/lib/api', () => ({ api: { post: (url: string, body: unknown) => post(url, body) }, apiErrorMessage: () => 'x' }))

it('a Sales Order link: the customer, the items typed freely, sent', async () => {
  render(<QueryClientProvider client={new QueryClient()}><PublicSoForm token="t" session="s" me={{ name: 'SARI', username: 'sari', contact: null, divisi: null, position: null }} onSignOut={() => {}} onExpired={() => {}} /></QueryClientProvider>)
  fireEvent.focus(screen.getByLabelText('Customer *'))
  fireEvent.click(await screen.findByText('PT PELANGGAN'))
  expect(screen.getByLabelText('Delivery address')).toHaveValue('Jl. Satu')
  fireEvent.change(screen.getByPlaceholderText(/thick notebook/), { target: { value: 'pulpen biru' } })
  fireEvent.change(screen.getByLabelText('Quantity 1'), { target: { value: '5' } })
  // how the goods reach the customer is always asked
  fireEvent.click(screen.getByRole('button', { name: /Send Sales Order/ }))
  expect(await screen.findByText(/Choose how the goods reach the customer/)).toBeInTheDocument()
  fireEvent.click(screen.getByRole('radio', { name: /Parcel \/ courier/ }))
  fireEvent.change(screen.getByLabelText('Delivery note'), { target: { value: 'JNE' } })
  fireEvent.click(screen.getByRole('button', { name: /Send Sales Order/ }))
  await waitFor(() => expect(screen.getByText('SO/26/XI/009')).toBeInTheDocument())
  expect(post.mock.calls.find((c) => c[0].endsWith('/sales-order'))![1]).toMatchObject({ session: 's', customer_id: 5, delivery_method: 'COURIER', delivery_note: 'JNE', lines: [{ item_id: null, description: 'pulpen biru', qty: '5' }] })
})
