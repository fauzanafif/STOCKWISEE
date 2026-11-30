/**
 * The flexible search of every list that filters in the browser, as the server's lists do it: each word must be in the
 * text, in any order, whatever the case; "Ø" is read as "O" and a no-break space as a space.
 */
const fold = (s: string) => s.toLowerCase().replace(/[ø⌀]/g, 'o').replace(/ /g, ' ')

// ------------------------------------------------------------------ smart (ranked) search of a picker

/** written either way in the data (TYRE / TIRE are BAN; KOTAK and BOX both used), as the server's Smart Search */
const SYNONYMS: Record<string, string[]> = { tyre: ['ban'], tire: ['ban'], kotak: ['box'], box: ['kotak'] }

/** words of a text: punctuation is a space, and letters and numbers run together are also read apart ("M12" → m12, m, 12) */
function smartTokens(s: string): string[] {
  const out: string[] = []
  for (const w of fold(s).split(/[^a-z0-9]+/).filter(Boolean)) {
    out.push(w)
    const parts = w.split(/(?<=[a-z])(?=\d)|(?<=\d)(?=[a-z])/)
    if (parts.length > 1) out.push(...parts)
  }
  return out
}

/** edit distance, given up past `max` */
function distance(a: string, b: string, max: number): number {
  if (Math.abs(a.length - b.length) > max) return max + 1
  let prev = Array.from({ length: b.length + 1 }, (_, i) => i)
  for (let i = 1; i <= a.length; i++) {
    const cur = [i]
    let best = i
    for (let j = 1; j <= b.length; j++) {
      cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1))
      best = Math.min(best, cur[j])
    }
    if (best > max) return max + 1
    prev = cur
  }
  return prev[b.length]
}

/**
 * How well a text matches what was typed, 0 = not at all; higher is better (sort by it). Every typed word must be found:
 * exactly, through a synonym, as the start of a word, inside the text with the punctuation left out ("aut0001" finds
 * "AUT.0001"), or with a typo (1 letter for 4–7 letters, 2 for longer; never in a number). Any order, any case.
 */
export function smartScore(text: string, search: string): number {
  const words = fold(search).split(/[^a-z0-9]+/).filter(Boolean)
  if (words.length === 0) return 1
  const tokens = smartTokens(text)
  const compact = fold(text).replace(/[^a-z0-9]+/g, '')
  const typed = words.join('')
  const one = (w: string): number => {
    const alts = [w, ...(SYNONYMS[w] ?? [])]
    let best = 0
    for (const t of tokens) {
      if (alts.includes(t)) return 10
      if (alts.some((a) => t.startsWith(a))) best = 6
    }
    if (best === 0 && w.length >= 2 && compact.includes(w)) best = 4
    if (best === 0 && w.length >= 4 && !/\d/.test(w)) {
      const max = w.length >= 8 ? 2 : 1
      if (tokens.some((t) => !/\d/.test(t) && distance(w, t, max) <= max)) best = 2
    }
    return best
  }
  let score = compact.startsWith(typed) ? 50 : 0 // a code typed from its start
  for (const w of words) {
    let best = one(w)
    // letters and numbers typed together ("bearing32207", "baut12"): each part found is as good
    const parts = w.split(/(?<=[a-z])(?=\d)|(?<=\d)(?=[a-z])/)
    if (best === 0 && parts.length > 1) {
      const each = parts.map(one)
      if (each.every((x) => x > 0)) best = Math.min(...each)
    }
    if (best === 0) return 0
    score += best
  }
  return score
}

export function matchesWords(text: string, search: string): boolean {
  const words = fold(search).split(/\s+/).filter(Boolean)
  if (words.length === 0) return true
  const t = fold(text)
  return words.every((w) => t.includes(w))
}
