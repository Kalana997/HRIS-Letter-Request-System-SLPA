import test from 'node:test'
import assert from 'node:assert/strict'
import { fetchAuditLogs } from '../src/services/auditLogs.js'

test('audit retrieval sends backend pagination, filters, timezone and bearer authentication', async () => {
  const originalFetch = globalThis.fetch
  const payload = {
    data: [
      {
        id: 'audit-record',
        event: 'Signed out',
        description: 'The account signed out.',
        resource: 'Account',
        actor: { name: 'Administrator' },
      },
    ],
    meta: { current_page: 2, per_page: 20, total: 21, last_page: 2 },
    actions: [{ value: 'LOGOUT', label: 'Signed out' }],
  }
  globalThis.fetch = async (url, options) => {
    const parsed = new URL(url)
    assert.equal(parsed.pathname, '/api/admin/audit-logs')
    assert.equal(parsed.searchParams.get('search'), 'name+tag@example.test')
    assert.equal(parsed.searchParams.get('action'), 'LOGOUT')
    assert.equal(parsed.searchParams.get('actor_type'), 'admin')
    assert.equal(parsed.searchParams.get('from_date'), '2026-11-01')
    assert.equal(parsed.searchParams.get('to_date'), '2026-11-03')
    assert.equal(parsed.searchParams.get('page'), '2')
    assert.equal(parsed.searchParams.get('per_page'), '20')
    assert.equal(
      parsed.searchParams.get('timezone'),
      Intl.DateTimeFormat().resolvedOptions().timeZone,
    )
    assert.equal(options.headers.Authorization, 'Bearer test-only-token')
    return Response.json(payload)
  }
  try {
    assert.deepEqual(
      await fetchAuditLogs(
        {
          page: 2,
          search: ' name+tag@example.test ',
          action: 'LOGOUT',
          actor_type: 'admin',
          from_date: '2026-11-01',
          to_date: '2026-11-03',
        },
        'test-only-token',
      ),
      payload,
    )
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('malformed audit pagination and actor responses are rejected', async () => {
  const originalFetch = globalThis.fetch
  try {
    for (const payload of [
      { data: [], meta: { current_page: 1, per_page: 20, last_page: 1, total: -1 }, actions: [] },
      {
        data: [{ id: 'record', event: 'Signed out' }],
        meta: { current_page: 1, per_page: 20, last_page: 1, total: 1 },
        actions: [],
      },
    ]) {
      globalThis.fetch = async () => Response.json(payload)
      await assert.rejects(fetchAuditLogs({}, 'test-only-token'), /unexpected audit response/)
    }
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('audit API access failures remain controlled', async () => {
  const originalFetch = globalThis.fetch
  globalThis.fetch = async () =>
    Response.json({ message: 'Internal diagnostic text' }, { status: 403 })
  try {
    await assert.rejects(
      fetchAuditLogs({}, 'test-only-token'),
      (failure) =>
        failure.status === 403 &&
        failure.message === 'You do not have permission to access this service.',
    )
  } finally {
    globalThis.fetch = originalFetch
  }
})
