import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { screen } from '@testing-library/react'
import { api } from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { SyncPage } from './SyncPage'

describe('SyncPage (archive of past Accurate syncs)', () => {
  beforeEach(() => localStorage.setItem('stockwise_token', 't'))
  afterEach(() => {
    vi.restoreAllMocks()
    localStorage.clear()
  })

  it('shows the sync history and nothing to start a sync', async () => {
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
      if (url === '/api/me') return Promise.resolve({ data: { user: { permissions: ['sync.accurate.view', 'sync.accurate.trigger'], roles: [] } } }) as never
      if (url === '/api/sync/status') return Promise.resolve({ data: { data: null } }) as never
      if (url === '/api/sync/history') return Promise.resolve({ data: { data: [], meta: { page: 1, per_page: 25, total: 0, last_page: 1 } } }) as never
      return Promise.resolve({ data: { data: [] } }) as never
    })
    renderWithProviders(<SyncPage />)

    expect(await screen.findByText('Sync History')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Sync Now/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Agent Log' })).not.toBeInTheDocument()
  })
})
