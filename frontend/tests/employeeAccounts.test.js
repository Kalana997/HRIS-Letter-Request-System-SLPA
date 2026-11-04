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
const { useAuthStore } = await import('../src/stores/auth.js')
const { listEmployeeAccounts, reviewEmployeeAccount, updateEmployeeAccount } =
  await import('../src/services/employeeAccounts.js')

test('admin account service sends filters, bearer token, and rejection reason to the correct endpoints', async () => {
  const originalFetch = globalThis.fetch
  setActivePinia(createPinia())
  const auth = useAuthStore()
  auth.token = 'admin-test-token'
  auth.user = { username: 'admin', role: 'admin' }
  try {
    globalThis.fetch = async (url, options) => {
      assert.equal(options.headers.Authorization, 'Bearer admin-test-token')
      const parsed = new URL(url)
      assert.equal(parsed.pathname, '/api/admin/employee-accounts')
      assert.equal(parsed.searchParams.get('status'), 'pending')
      assert.equal(parsed.searchParams.get('page'), '2')
      return new Response(JSON.stringify({ data: [], meta: { total: 0 } }))
    }
    await listEmployeeAccounts({ page: 2 })
    globalThis.fetch = async (url, options) => {
      assert.ok(url.endsWith('/employee-accounts/test-id/reject'))
      assert.equal(options.method, 'POST')
      assert.deepEqual(JSON.parse(options.body), { rejection_reason: 'Correct your Sinhala name.' })
      return new Response(JSON.stringify({ data: { approval_status: 'rejected' } }))
    }
    const result = await reviewEmployeeAccount('test-id', false, 'Correct your Sinhala name.')
    assert.equal(result.data.approval_status, 'rejected')
    globalThis.fetch = async (url, options) => {
      assert.ok(url.endsWith('/employee-accounts/test-id/approve'))
      assert.deepEqual(JSON.parse(options.body), { template_ids: [], account_revision: 2 })
      return new Response(JSON.stringify({ data: { approval_status: 'approved' } }))
    }
    await reviewEmployeeAccount('test-id', true, '', [], 2)
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('admin corrections send profile details and revision to the account update endpoint', async () => {
  const originalFetch = globalThis.fetch
  setActivePinia(createPinia())
  const auth = useAuthStore()
  auth.token = 'admin-test-token'
  const details = { full_name: 'Corrected Employee', preferred_letter_language: 'Both', account_revision: 1 }
  globalThis.fetch = async (url, options) => {
    assert.ok(url.endsWith('/employee-accounts/test-id'))
    assert.equal(options.method, 'PUT')
    assert.equal(options.headers.Authorization, 'Bearer admin-test-token')
    assert.deepEqual(JSON.parse(options.body), details)
    return Response.json({ data: { employee: details, account_revision: 2 } })
  }
  try {
    const result = await updateEmployeeAccount('test-id', details)
    assert.equal(result.data.account_revision, 2)
  } finally {
    globalThis.fetch = originalFetch
  }
})
