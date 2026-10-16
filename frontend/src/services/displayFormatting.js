export function formatDisplayName(value) {
  if (typeof value !== 'string' || !value.trim()) return '—'
  if (value.includes('@') || /\d/u.test(value)) return value
  return value
    .toLocaleLowerCase()
    .replace(/(^|[\s'’-])(\p{L})/gu, (_, prefix, letter) => prefix + letter.toLocaleUpperCase())
}

export function formatLocalDateTime(value) {
  if (!value || (typeof value !== 'string' && !(value instanceof Date))) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  return date
    .toLocaleString('en-GB', {
      day: '2-digit',
      month: 'short',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      hour12: true,
    })
    .replace(/\b(am|pm)\b/giu, (period) => period.toUpperCase())
}

export function formatDateOnly(value) {
  if (typeof value !== 'string') return '—'
  const match = /^(\d{4})-(\d{2})-(\d{2})(?:$|T)/u.exec(value)
  if (!match) return '—'
  const [, year, month, day] = match.map(Number)
  const date = new Date(0)
  date.setUTCFullYear(year, month - 1, day)
  if (
    date.getUTCFullYear() !== year ||
    date.getUTCMonth() !== month - 1 ||
    date.getUTCDate() !== day
  )
    return '—'
  return date.toLocaleDateString('en-GB', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    timeZone: 'UTC',
  })
}

export function formatMessageDates(value) {
  if (typeof value !== 'string') return ''
  return value.replace(
    /\b\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\b/gu,
    (timestamp) => formatLocalDateTime(timestamp),
  )
}
