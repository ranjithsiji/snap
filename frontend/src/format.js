/**
 * Shared formatting helpers, so dates and counts read the same everywhere.
 */

/** "2026-08-31 · in 8 days", matching the round dashboard. */
export function formatDeadline(iso) {
  if (!iso) return 'No deadline'

  const date = new Date(iso)
  const dateText = date.toISOString().slice(0, 10)
  const days = Math.ceil((date - new Date()) / 86400000)

  if (days < 0) return `${dateText} · closed`
  if (days === 0) return `${dateText} · closes today`

  return `${dateText} · in ${days} day${days === 1 ? '' : 's'}`
}

export function formatDate(iso) {
  return iso ? new Date(iso).toISOString().slice(0, 10) : '—'
}

export function formatNumber(value) {
  return typeof value === 'number' ? value.toLocaleString() : '0'
}

/** Pixel counts read better as megapixels once they get large. */
export function formatPixels(pixels) {
  if (!pixels) return '—'
  if (pixels >= 1_000_000) return `${(pixels / 1_000_000).toFixed(1)} MP`

  return formatNumber(pixels)
}

// The accent palette defined in styles.css (.accent-<name>).
const ACCENTS = ['teal', 'blue', 'purple', 'pink', 'amber', 'green']

/**
 * A stable accent colour for a name, so a campaign or project keeps the
 * same colour everywhere it appears and neighbours in a list differ.
 */
export function accentFor(name) {
  let hash = 0

  for (const char of String(name ?? '')) {
    hash = (hash * 31 + char.codePointAt(0)) >>> 0
  }

  return `accent-${ACCENTS[hash % ACCENTS.length]}`
}

// Words every Wiki Loves name shares, which would make every tile "WL".
const COMMON_WORDS = new Set(['wiki', 'loves', 'in', 'of', 'the', 'and', 'for', 'on'])

/**
 * Initials for an avatar tile, from the words that tell names apart:
 * "Wiki Loves Earth 2026 in India" → "EI", "Wiki Loves Folklore" → "FO".
 */
export function initialsOf(name) {
  const words = String(name ?? '')
    .split(/\s+/)
    .filter((w) => /^\p{L}/u.test(w) && !COMMON_WORDS.has(w.toLowerCase()))

  if (words.length === 0) return '?'
  if (words.length === 1) return [...words[0]].slice(0, 2).join('').toUpperCase()

  return words.slice(0, 2).map((w) => [...w][0].toUpperCase()).join('')
}
