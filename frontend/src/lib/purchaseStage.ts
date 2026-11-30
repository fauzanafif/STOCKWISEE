/** Where the purchase of a line stands, for who waits for the goods: no prices, only whether it is ordered yet. */
export function purchaseStage(stage: string): { label: string; tone: string } {
  if (stage === 'Diterima (RI)') return { label: 'Arrived', tone: 'text-emerald-700' }
  if (stage === 'Diterima sebagian (RI)') return { label: 'Partly arrived', tone: 'text-teal-700' }
  if (stage.startsWith('Sudah dibeli')) return { label: 'Bought, waiting to arrive', tone: 'text-indigo-700' }
  if (stage.startsWith('PO dikirim')) return { label: 'Ordered, waiting to arrive', tone: 'text-indigo-700' }
  if (stage === 'PO menunggu approval') return { label: 'Order waiting for approval', tone: 'text-blue-700' }
  if (stage === 'PPB ditolak') return { label: 'Purchase rejected', tone: 'text-red-700' }
  if (stage === 'PPB disetujui, menunggu PO') return { label: 'Approved, not ordered yet', tone: 'text-amber-700' }
  if (stage.startsWith('PPB')) return { label: 'Purchase Request in approval', tone: 'text-amber-700' }
  return { label: 'Not requested yet', tone: 'text-amber-700' }
}
