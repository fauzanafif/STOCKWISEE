import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, within } from '@testing-library/react'
import { ItemFormModal } from './ItemFormModal'

const create = vi.fn()
const update = vi.fn()
const options = { induk: ['Office Needs', 'Assets'], anak_1: ['FLANGE', 'PIPE', 'REDUCING NIPPLE'], anak_2: [], anak_3: [], uom: [{ id: 20, code: 'PCS', name: 'Pieces', kind: 'REFERENCE' }], uom_rules: {}, uom_fixed: [20] }
vi.mock('@/features/inventory/api', () => ({
  useItemOptions: () => ({ data: options }), useWarehouses: () => ({ data: [{ id: 5, code: 'GD1', name: 'Gudang Utama' }] }),
  useWarehouseLocations: () => ({ data: [{ id: 9, code: 'R-01', description: null }] }),
  useCreateItem: () => ({ mutate: create, isPending: false }), useUpdateItem: () => ({ mutate: update, isPending: false }), useSaveItemNames: () => ({ mutate: vi.fn(), isPending: false }),
}))
vi.mock('@/features/uom/api', () => ({ useUomActions: () => ({ saveItemConversion: { mutate: vi.fn(), isPending: false } }) }))
vi.mock('@/features/purchasing/api', () => ({ useVendors: () => ({ data: [] }) }))
vi.mock('@/auth/AuthContext', () => ({ useAuth: () => ({ hasPermission: () => true }) }))

describe('the product form', () => {
  beforeEach(() => { create.mockReset(); update.mockReset() })

  it('says at the field what is missing, and saves what was chosen', () => {
    render(<ItemFormModal open onClose={() => {}} />)
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))
    expect(screen.getAllByText('Fill in the product code.').length).toBeGreaterThan(0)
    expect(screen.getByText('Fill in the product name.')).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()

    fireEvent.change(screen.getByLabelText(/Product code/), { target: { value: 'ABC.1' } })
    fireEvent.change(screen.getByLabelText(/Product name/), { target: { value: 'Baut M10' } })
    // a long list is searched
    fireEvent.click(screen.getByRole('button', { name: 'Sub Category 1' }))
    fireEvent.change(screen.getByLabelText('Search options'), { target: { value: 'nipple' } })
    expect(within(screen.getByRole('listbox', { name: 'Sub Category 1' })).getAllByRole('option')).toHaveLength(1)
    fireEvent.keyDown(screen.getByLabelText('Search options'), { key: 'Enter' })
    fireEvent.change(screen.getByLabelText('Warehouse'), { target: { value: '5' } })
    fireEvent.click(screen.getByRole('button', { name: 'Rack' }))
    fireEvent.click(screen.getByText('R-01'))
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))
    expect(create.mock.calls[0][0]).toMatchObject({ code: 'ABC.1', description: 'Baut M10', accurate_category_anak_1: 'REDUCING NIPPLE', default_warehouse_id: 5, default_location_id: 9, is_active: true, product_kind: 'BARANG' })
  })

  it('save & add another keeps the category for the next product', () => {
    const onClose = vi.fn()
    create.mockImplementation((_p, o) => o.onSuccess({ id: 1 }))
    render(<ItemFormModal open onClose={onClose} />)
    fireEvent.change(screen.getByLabelText(/Product code/), { target: { value: 'ABC.1' } })
    fireEvent.change(screen.getByLabelText(/Product name/), { target: { value: 'Baut' } })
    fireEvent.click(screen.getByRole('button', { name: 'Main Category' }))
    fireEvent.click(screen.getByText('Assets'))
    fireEvent.click(screen.getByRole('button', { name: 'Save & add another' }))
    expect(onClose).not.toHaveBeenCalled()
    expect(screen.getByLabelText(/Product code/)).toHaveValue('')
    expect(screen.getByRole('button', { name: 'Main Category' })).toHaveTextContent('Assets')
  })

  it('a service has no storage or blueprint; an edit keeps what the product has', () => {
    const item = { id: 3, code: 'X.1', description: 'LAMA', category_breakdown: { induk: 'Assets', anak_1: 'KATEGORI LAMA', anak_2: null, anak_3: null }, unit: { id: 99, code: 'ROL' }, needs_blueprint: false, lead_time_days: 0, is_active: true, product_kind: 'BARANG', names: [] }
    render(<ItemFormModal open onClose={() => {}} item={item as never} />)
    expect(screen.queryByRole('button', { name: 'Save & add another' })).toBeNull()
    expect(screen.getByRole('button', { name: 'Sub Category 1' })).toHaveTextContent('KATEGORI LAMA')
    expect(screen.getByLabelText('Lead time')).toHaveValue(0)
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))
    expect(update.mock.calls[0][0]).toMatchObject({ unit_id: 99, accurate_category_anak_1: 'KATEGORI LAMA', lead_time_days: 0 })
    fireEvent.click(screen.getByRole('radio', { name: /Service/ }))
    expect(screen.queryByText('Storage')).toBeNull()
    expect(screen.queryByText('Blueprint')).toBeNull()
  })
})
