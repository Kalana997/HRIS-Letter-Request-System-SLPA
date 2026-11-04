import test from 'node:test'
import assert from 'node:assert/strict'
import {
  formatDisplayName,
  formatLocalDateTime,
  formatDateOnly,
  formatMessageDates,
} from '../src/services/displayFormatting.js'

test('formats employee names for display while preserving punctuation and non-Latin names', () => {
  assert.equal(formatDisplayName('lahiru kalana'), 'Lahiru Kalana')
  assert.equal(formatDisplayName('A. O’NEILL-PERERA'), 'A. O’Neill-Perera')
  assert.equal(formatDisplayName('සිංහල නම'), 'සිංහල නම')
  assert.equal(formatDisplayName('admin@example.test'), 'admin@example.test')
  assert.equal(formatDisplayName('AB123'), 'AB123')
  assert.equal(formatDisplayName(null), '—')
  assert.equal(formatDisplayName('  '), '—')
})

test('formats submitted timestamps in the local timezone with a readable date and AM/PM time', () => {
  const localDate = new Date(2026, 10, 2, 10, 25, 33)
  const timestamp = localDate.toISOString()
  assert.equal(formatLocalDateTime(timestamp), '02 Nov 2026, 10:25 AM')
  assert.equal(formatLocalDateTime(new Date(2026, 10, 2, 22, 25)), '02 Nov 2026, 10:25 PM')
  assert.equal(timestamp, localDate.toISOString())
})

test('missing or invalid submitted dates display a neutral placeholder', () => {
  for (const value of [null, undefined, '', '—', 'not-a-date', {}, 0]) {
    assert.equal(formatLocalDateTime(value), '—')
  }
})

test('formats calendar dates without shifting them across timezones', () => {
  assert.equal(formatDateOnly('1989-10-02'), '02 Oct 1989')
  assert.equal(formatDateOnly('2026-11-03T00:00:00+05:30'), '03 Nov 2026')
  assert.equal(formatDateOnly('2024-02-29'), '29 Feb 2024')
})

test('rejects missing, invalid and impossible calendar dates', () => {
  for (const value of [
    null,
    '',
    'invalid',
    '2026-02-29',
    '2026-04-31',
    '2026-13-01',
    '2026-00-01',
    '2026-11-00',
  ]) {
    assert.equal(formatDateOnly(value), '—')
  }
})

test('formats ISO dates embedded in notification text while preserving the message and identifiers', () => {
  const timestamp = new Date(2026, 10, 3, 10, 45).toISOString()
  assert.equal(
    formatMessageDates(`LR-2026-000002 - Employee - ${timestamp}`),
    'LR-2026-000002 - Employee - 03 Nov 2026, 10:45 AM',
  )
  assert.equal(
    formatMessageDates('Your letter request was approved.'),
    'Your letter request was approved.',
  )
  assert.equal(formatMessageDates(null), '')
})
