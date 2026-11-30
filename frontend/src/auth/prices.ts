import { useAuth } from '@/auth/AuthContext'

/** Who sees money (App\\Support\\Prices decides on the server; here only what to draw). */
export function usePrices() {
  const { hasPermission } = useAuth()
  return {
    purchase: ['po.view', 'po.create', 'po.approve_director', 'rfq.view'].some(hasPermission),
    sale: ['so.create', 'so.process', 'so.approve_manager', 'so.approve_director'].some(hasPermission),
  }
}
