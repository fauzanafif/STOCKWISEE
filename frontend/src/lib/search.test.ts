import { describe, expect, it } from 'vitest'
import { smartScore } from './search'

const tyre = 'AUT.0001 (VULKANISIR) BAN LUAR NYLON - BRIDGESTONE / 7.50-16 TT / MIGHTY RIB'
const bolt = 'SSP.2609 BAUT M12 DYNABOLT GI (ISO) - 10mm(1.5) / P = 100mm'
const bearing = 'BEARING RODA DEPAN LUAR U/CANTER - KOYO / 32207JRYA3'

describe('smartScore', () => {
  it('finds words in any order and case', () => {
    expect(smartScore(tyre, 'bridgestone ban')).toBeGreaterThan(0)
    expect(smartScore(bolt, 'dynabolt baut')).toBeGreaterThan(0)
  })
  it('finds a code without its punctuation, and ranks a code typed from its start first', () => {
    expect(smartScore(tyre, 'aut0001')).toBeGreaterThan(50)
  })
  it('reads letters and numbers typed together apart', () => {
    expect(smartScore(bearing, 'bearing32207')).toBeGreaterThan(0)
    expect(smartScore(bolt, 'baut12')).toBeGreaterThan(0)
  })
  it('allows a typo in a word, never in a number', () => {
    expect(smartScore(bearing, 'bearng')).toBeGreaterThan(0)
    expect(smartScore(bearing, 'bearing 32208')).toBe(0)
  })
  it('knows the synonyms of the data', () => {
    expect(smartScore(tyre, 'tyre 7.50-16')).toBeGreaterThan(0)
  })
  it('needs every word', () => {
    expect(smartScore(tyre, 'ban michelin')).toBe(0)
  })
  it('ranks an exact word above a start and a typo', () => {
    expect(smartScore(bearing, 'bearing')).toBeGreaterThan(smartScore(bearing, 'bear'))
    expect(smartScore(bearing, 'bear')).toBeGreaterThan(smartScore(bearing, 'bearng'))
  })
})
