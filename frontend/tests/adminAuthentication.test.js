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
const { requestAdminPasswordReset, resetAdminPassword } =
  await import('../src/services/adminPasswordReset.js')

test('Administrator login requires OTP before a session token is accepted', async () => {
  const originalFetch = globalThis.fetch
  setActivePinia(createPinia())
  const auth = useAuthStore()
  globalThis.fetch = async (url, options) => {
    if (new URL(url).pathname.endsWith('/login/otp'))
      return Response.json({
        token: 'test-session-token',
        user: { username: 'admin-fixture', email: 'admin@example.test', role: 'admin' },
      })
    const body = JSON.parse(options.body)
    assert.equal(body.email, 'admin@example.test')
    assert.equal(body.portal, 'admin')
    return Response.json({
      challenge_id: 'test-challenge',
      expires_at: '2026-11-03T10:05:00Z',
      resend_at: '2026-11-03T10:01:00Z',
      masked_email: 'ad****@example.test',
    })
  }
  try {
    assert.equal(await auth.login(' ADMIN@example.test ', 'test-only passphrase', 'admin'), true)
    assert.equal(auth.token, null)
    assert.equal(auth.isAuthenticated, false)
    assert.equal(auth.verificationRequired, false)
    assert.equal((await auth.verifyOtp('123456', 'admin')).role, 'admin')
    assert.equal(auth.isAuthenticated, true)
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('Admin verification notice is enabled only for a credential-validated unverified response', async () => {
  const originalFetch = globalThis.fetch
  setActivePinia(createPinia())
  const auth = useAuthStore()
  let status = 403,
    message = 'Please verify your email.'
  globalThis.fetch = async () => Response.json({ message }, { status })
  try {
    assert.equal(await auth.login('admin@example.test', 'test-only passphrase', 'admin'), false)
    assert.equal(auth.verificationRequired, true)
    assert.equal(auth.error, 'Please verify your email address before signing in.')
    status = 422
    message = 'Invalid email or password.'
    await auth.login('unknown@example.test', 'test-only passphrase', 'admin')
    assert.equal(auth.verificationRequired, false)
    assert.equal(auth.error, 'Invalid sign-in details.')
    status = 403
    message = 'Your account is inactive.'
    await auth.login('admin@example.test', 'test-only passphrase', 'admin')
    assert.equal(auth.error, 'Your Administrator account is not active.')
    status = 503
    message = 'Private SMTP diagnostics'
    await auth.login('admin@example.test', 'test-only passphrase', 'admin')
    assert.equal(auth.error, 'The service is temporarily unavailable. Please try again.')
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('Admin recovery sends secrets only in the POST body and never attaches a stale bearer token', async () => {
  const originalFetch = globalThis.fetch
  const calls = []
  globalThis.fetch = async (url, options) => {
    calls.push({ url, options })
    assert.equal(options.method, 'POST')
    assert.equal(options.headers.Authorization, undefined)
    return Response.json({ message: 'Controlled success response.' })
  }
  try {
    await requestAdminPasswordReset(' ADMIN@example.test ')
    await resetAdminPassword(
      'admin@example.test',
      'test-only-reset-secret',
      'new test-only passphrase',
      'new test-only passphrase',
    )
    assert.equal(JSON.parse(calls[0].options.body).email, 'admin@example.test')
    assert.deepEqual(JSON.parse(calls[1].options.body), {
      email: 'admin@example.test',
      reset_token: 'test-only-reset-secret',
      password: 'new test-only passphrase',
      password_confirmation: 'new test-only passphrase',
    })
    assert(!calls[1].url.includes('test-only-reset-secret'))
  } finally {
    globalThis.fetch = originalFetch
  }
})
