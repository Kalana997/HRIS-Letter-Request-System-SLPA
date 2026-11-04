import { test } from 'node:test'
import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import { createPinia, setActivePinia } from 'pinia'

registerHooks({
  resolve(specifier, context, nextResolve) {
    if (specifier.startsWith('@/'))
      return {
        url: new URL(`../src/${specifier.slice(2)}.js`, import.meta.url).href,
        shortCircuit: true,
      }
    return nextResolve(specifier, context)
  },
})
const { useAuthStore, dashboardFor } = await import('../src/stores/auth.js')
const { apiRequest } = await import('../src/services/api.js')

test('real request lifecycle, roles, errors, expiry and logout', async () => {
  const originalFetch = globalThis.fetch
  const originalStorage = globalThis.sessionStorage
  const saved = new Map()
  globalThis.sessionStorage = {
    getItem: (key) => saved.get(key) ?? null,
    setItem: (key, value) => saved.set(key, value),
    removeItem: (key) => saved.delete(key),
  }
  setActivePinia(createPinia())
  const auth = useAuthStore()
  const response = (data, status = 200) =>
    new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } })
  const signIn = (role = 'employee') =>
    response({ token: 'test-only-token', user: { username: 'fixture', role } })
  try {
    let requests = 0
    globalThis.fetch = async () => {
      requests++
      return signIn()
    }
    assert.equal(await auth.login('', ''), false)
    assert.equal(requests, 0)
    let complete
    let requestOptions
    globalThis.fetch = (_url, options) => {
      requestOptions = options
      return new Promise((resolve) => {
        complete = resolve
      })
    }
    const pending = auth.login(' fixture ', 'test-only-password')
    assert.equal(auth.loading, true)
    assert.deepEqual(JSON.parse(requestOptions.body), {
      username: 'fixture',
      password: 'test-only-password',
    })
    assert.equal(await auth.login('fixture', 'duplicate'), false)
    complete(signIn())
    assert.equal((await pending).role, 'employee')
    assert.equal(auth.loading, false)
    assert.equal(auth.isAuthenticated, true)
    assert.equal(dashboardFor(auth.user.role), 'employee')
    globalThis.fetch = async (_url, options) => {
      assert.equal(options.headers.Authorization, 'Bearer test-only-token')
      return response({ user: { username: 'fixture', role: 'admin' } })
    }
    await auth.verifySession()
    assert.equal(dashboardFor(auth.user.role), 'admin')
    globalThis.fetch = async () => response({}, 401)
    await assert.rejects(apiRequest('/user', { token: auth.token }))
    assert.equal(auth.isAuthenticated, false)
    assert.equal(saved.size, 0)
    for (const status of [401, 403, 422, 429, 500]) {
      globalThis.fetch = async () => response({ message: 'private server detail' }, status)
      assert.equal(await auth.login('fixture', 'wrong'), false)
      assert.equal(auth.loading, false)
      assert.ok(auth.error)
      assert.ok(!auth.error.includes('private server detail'))
    }
    globalThis.fetch = async () => signIn('admin')
    assert.equal((await auth.login('fixture', 'test-only-password')).role, 'admin')
    globalThis.fetch = async (url, options) => {
      assert.ok(url.endsWith('/logout'))
      assert.equal(options.method, 'POST')
      assert.equal(options.headers.Authorization, 'Bearer test-only-token')
      return response({ message: 'Logout successful.' })
    }
    await auth.logout()
    assert.equal(auth.token, null)
    assert.equal(auth.user, null)
    globalThis.fetch = async () => signIn()
    await auth.login('fixture', 'test-only-password')
    globalThis.fetch = async () => {
      throw new Error('network detail')
    }
    await auth.logout()
    assert.equal(auth.isAuthenticated, false)
    assert.equal(auth.loading, false)
    assert.equal(saved.size, 0)
    assert.equal(await auth.login('fixture', 'test-only-password'), false)
    assert.ok(auth.error.includes('Unable to connect'))
    for (const role of ['employee', 'admin']) {
      globalThis.fetch = async (url, options) => {
        assert.ok(url.endsWith('/api/login'))
        assert.deepEqual(JSON.parse(options.body), {
          username: 'fixture',
          password: 'test-only-password',
        })
        return signIn(role)
      }
      assert.equal((await auth.login('fixture', 'test-only-password')).role, role)
      auth.clearSession()
      assert.equal(auth.isAuthenticated, false)
      assert.equal(auth.user, null)
      assert.equal(auth.token, null)
      assert.equal(saved.size, 0)
    }
    globalThis.fetch = async () => signIn('unknown')
    assert.equal(await auth.login('fixture', 'test-only-password'), false)
  } finally {
    globalThis.fetch = originalFetch
    globalThis.sessionStorage = originalStorage
  }
})
