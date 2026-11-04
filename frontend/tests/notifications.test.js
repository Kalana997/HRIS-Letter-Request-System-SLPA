import test from 'node:test'
import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import { createPinia, setActivePinia } from 'pinia'

registerHooks({
  resolve(specifier, context, nextResolve) {
    if (specifier.startsWith('@/'))
      return nextResolve(
        new URL(
          `../src/${specifier.slice(2)}${specifier.endsWith('.js') ? '' : '.js'}`,
          import.meta.url,
        ).href,
        context,
      )
    if (
      context.parentURL?.includes('/src/') &&
      specifier.startsWith('.') &&
      !specifier.endsWith('.js')
    )
      return nextResolve(specifier + '.js', context)
    return nextResolve(specifier, context)
  },
})
const { useAuthStore } = await import('../src/stores/auth.js')
const { useNotificationsStore } = await import('../src/stores/notifications.js')
const services = await import('../src/services/notifications.js')

test('notification APIs use bounded server-side pagination, unread filtering, and existing read endpoints', async () => {
  const originalFetch = globalThis.fetch
  setActivePinia(createPinia())
  const auth = useAuthStore()
  auth.token = 'test-only-token'
  auth.user = { username: 'fixture', role: 'admin' }
  const row = {
    id: 'notification',
    type: 'letter_request_created',
    title: 'New Letter Request',
    message: 'LR-2026-000001',
    letter_request_id: 'request',
    is_read: false,
    read_at: null,
    created_at: '2026-11-03T05:15:00Z',
  }
  const requests = []
  globalThis.fetch = async (url, options) => {
    const parsed = new URL(url)
    requests.push({ parsed, options })
    assert.equal(options.headers.Authorization, 'Bearer test-only-token')
    if (parsed.pathname.endsWith('/unread-count'))
      return Response.json({ data: { unread_count: 1 } })
    if (parsed.pathname.endsWith('/read-all')) return Response.json({ data: { updated_count: 1 } })
    if (parsed.pathname.endsWith('/read'))
      return Response.json({ data: { ...row, is_read: true, read_at: '2026-11-03T05:20:00Z' } })
    return Response.json({
      data: [row],
      meta: { current_page: 2, per_page: 20, total: 21, last_page: 2, unread_count: 1 },
    })
  }
  try {
    const result = await services.getAdminNotifications({ page: 2, unread_only: true })
    assert.equal(result.meta.total, 21)
    assert.equal(requests[0].parsed.searchParams.get('per_page'), '20')
    assert.equal(requests[0].parsed.searchParams.get('page'), '2')
    assert.equal(requests[0].parsed.searchParams.get('unread_only'), 'true')
    assert.equal(await services.getAdminUnreadCount(), 1)
    assert.equal((await services.markAdminNotificationRead('notification')).is_read, true)
    assert.equal((await services.markAllAdminNotificationsRead()).updated_count, 1)
    assert.equal(requests[2].options.method, 'PATCH')
    assert.equal(requests[3].options.method, 'PATCH')
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('a stale unread response cannot overwrite a newer successful read count', async () => {
  const originalFetch = globalThis.fetch
  setActivePinia(createPinia())
  const auth = useAuthStore()
  auth.token = 'test-only-token'
  auth.user = { username: 'fixture', role: 'admin' }
  const store = useNotificationsStore()
  let resolve
  globalThis.fetch = () =>
    new Promise((done) => {
      resolve = done
    })
  try {
    const pending = store.refreshUnreadCount('admin')
    store.setUnreadCount('admin', 1)
    resolve(Response.json({ data: { unread_count: 99 } }))
    await pending
    assert.equal(store.unreadCount, 1)
    store.readError = 'A read update failed.'
    auth.clearSession()
    assert.equal(store.unreadCount, null)
    assert.equal(store.readError, '')
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('unread responses from a previous account cannot leak into a new role session', async () => {
  const originalFetch = globalThis.fetch
  setActivePinia(createPinia())
  const auth = useAuthStore()
  auth.token = 'admin-test-token'
  auth.user = { username: 'admin-fixture', role: 'admin' }
  const store = useNotificationsStore()
  let resolve
  globalThis.fetch = () =>
    new Promise((done) => {
      resolve = done
    })
  try {
    const pending = store.refreshUnreadCount('admin')
    auth.token = 'employee-test-token'
    auth.user = { username: 'employee-fixture', role: 'employee' }
    resolve(Response.json({ data: { unread_count: 9 } }))
    await pending
    assert.equal(store.unreadCount, null)
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('rehydrating the same authenticated profile does not reset unread counts or read warnings', () => {
  setActivePinia(createPinia())
  const auth = useAuthStore()
  auth.token = 'same-session-test-token'
  auth.user = { username: 'fixture', role: 'admin' }
  const store = useNotificationsStore()
  store.setUnreadCount('admin', 3)
  store.readError = 'Unable to mark this notification as read.'
  auth.user = { username: 'fixture', role: 'admin', email: 'admin@example.test' }
  assert.equal(store.unreadCount, 3)
  assert.equal(store.readError, 'Unable to mark this notification as read.')
})
