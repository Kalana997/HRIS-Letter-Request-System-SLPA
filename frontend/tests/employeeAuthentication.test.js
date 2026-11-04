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
const { requestPasswordReset, resetPassword } = await import('../src/services/passwordReset.js')
const requestEmployeePasswordReset = (email) => requestPasswordReset('employee', email)
const resetEmployeePassword = (...args) => resetPassword('employee', ...args)

test('refresh restores the saved session and temporary failures preserve its token', async () => {
  const originalFetch = globalThis.fetch
  const originalStorage = globalThis.sessionStorage
  const saved = new Map([['slpa.auth.token', 'saved-session']])
  globalThis.sessionStorage = {
    getItem: (key) => saved.get(key) ?? null,
    setItem: (key, value) => saved.set(key, value),
    removeItem: (key) => saved.delete(key),
  }
  try {
    setActivePinia(createPinia())
    const auth = useAuthStore()
    globalThis.fetch = async () => { throw new Error('Offline') }
    await auth.verifySession()
    assert.equal(auth.token, 'saved-session')
    assert.equal(saved.get('slpa.auth.token'), 'saved-session')
    assert.equal(auth.isAuthenticated, false)
    globalThis.fetch = async (_url, options) => {
      assert.equal(options.headers.Authorization, 'Bearer saved-session')
      return Response.json({ user: { role: 'employee', employee: { emp_no: 'AB123' } } })
    }
    await auth.verifySession()
    assert.equal(auth.isAuthenticated, true)
    globalThis.fetch = async () => Response.json({}, { status: 503 })
    await auth.verifySession()
    assert.equal(auth.isAuthenticated, true)
    globalThis.fetch = async () => Response.json({}, { status: 401 })
    await auth.verifySession()
    assert.equal(auth.token, null)
    assert.equal(saved.size, 0)
  } finally {
    globalThis.fetch = originalFetch
    globalThis.sessionStorage = originalStorage
  }
})

test('Employee Number and password open a session without OTP', async () => {
  const originalFetch = globalThis.fetch
  setActivePinia(createPinia())
  const auth = useAuthStore()
  globalThis.fetch = async (url, options) => {
    if (new URL(url).pathname.endsWith('/login/otp'))
      return Response.json({
        token: 'test-session-token',
        user: { username: 'employee-fixture', email: 'employee@example.test', role: 'employee' },
      })
    const body = JSON.parse(options.body)
    assert.equal(body.employee_number, 'AB123')
    assert.equal(body.emp_no, undefined)
    assert.equal(body.email, undefined)
    assert.equal(body.username, undefined)
    assert.equal(body.password, 'test-only passphrase')
    assert.equal(body.portal, 'employee')
    return Response.json({
      token: 'employee-session',
      user: { employee: { emp_no: 'AB123', full_name: 'Test Employee' }, role: 'employee' },
    })
  }
  try {
    assert.equal(await auth.login(' ab123 ', 'test-only passphrase', 'employee'), true)
    assert.equal(auth.token, 'employee-session')
    assert.equal(auth.challenge, null)
    assert.equal(auth.verificationRequired, false)
    assert.equal(auth.isAuthenticated, true)
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('old stored email and username never replace the supplied Employee Number', async () => {
  const originalFetch = globalThis.fetch
  const originalStorage = globalThis.sessionStorage
  const originalLocalStorage = globalThis.localStorage
  const reads = []
  const saved = new Map([['email', 'old@example.test'], ['username', 'employee.legacy']])
  globalThis.sessionStorage = {
    getItem(key) { reads.push(key); return saved.get(key) ?? null },
    setItem(key, value) { saved.set(key, value) },
    removeItem(key) { saved.delete(key) },
  }
  globalThis.localStorage = { getItem() { throw new Error('Login must not restore a saved identifier') } }
  setActivePinia(createPinia())
  const auth = useAuthStore()
  globalThis.fetch = async (_url, options) => {
    assert.deepEqual(JSON.parse(options.body), { employee_number: 'C1234', password: 'test-only passphrase', portal: 'employee' })
    return Response.json({ token: 'employee-session', user: { role: 'employee', employee: { emp_no: 'C1234' } } })
  }
  try {
    assert.equal(await auth.login('c1234', 'test-only passphrase', 'employee'), true)
    assert.deepEqual(reads, ['slpa.auth.token'])
    assert.equal(auth.user.employee.emp_no, 'C1234')
  } finally {
    globalThis.fetch = originalFetch
    globalThis.sessionStorage = originalStorage
    globalThis.localStorage = originalLocalStorage
  }
})

test('saved email cannot be submitted as an Employee Number', async () => {
  const originalFetch = globalThis.fetch
  setActivePinia(createPinia())
  const auth = useAuthStore()
  let requests = 0
  globalThis.fetch = async () => {
    requests++
    return Response.json({})
  }
  try {
    assert.equal(await auth.login('it23407916@my.sliit.lk', 'test-only passphrase', 'employee'), false)
    assert.equal(requests, 0)
    assert.equal(auth.error, 'Please enter your Employee Number and SLPA Login Password.')
    assert.equal(auth.token, null)
    assert.equal(auth.challenge, null)
    assert.equal(auth.verificationRequired, false)
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('Employee login never requires email verification', async () => {
  const originalFetch = globalThis.fetch
  setActivePinia(createPinia())
  const auth = useAuthStore()
  let status = 403,
    message = 'Please verify your email.'
  globalThis.fetch = async () => Response.json({ message }, { status })
  try {
    assert.equal(
      await auth.login('AB123', 'test-only passphrase', 'employee'),
      false,
    )
    assert.equal(auth.verificationRequired, false)
    status = 422
    message = 'Invalid email or password.'
    await auth.login('UNKNOWN', 'test-only passphrase', 'employee')
    assert.equal(auth.verificationRequired, false)
    assert.equal(auth.error, 'Invalid sign-in details.')
    status = 403
    message = 'Your account is inactive.'
    await auth.login('AB123', 'test-only passphrase', 'employee')
    assert.equal(auth.error, 'Your employee account is not active.')
    status = 503
    message = 'Private SMTP diagnostics'
    await auth.login('AB123', 'test-only passphrase', 'employee')
    assert.equal(auth.error, 'The service is temporarily unavailable. Please try again.')
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('Employee recovery sends secrets only in the POST body and never attaches a stale bearer token', async () => {
  const originalFetch = globalThis.fetch
  const calls = []
  globalThis.fetch = async (url, options) => {
    calls.push({ url, options })
    assert.equal(options.method, 'POST')
    assert.equal(options.headers.Authorization, undefined)
    return Response.json({ message: 'Controlled success response.' })
  }
  try {
    await requestEmployeePasswordReset(' EMPLOYEE@example.test ')
    await resetEmployeePassword(
      'employee@example.test',
      'test-only-reset-secret',
      'new test-only passphrase',
      'new test-only passphrase',
    )
    assert.equal(JSON.parse(calls[0].options.body).email, 'employee@example.test')
    assert.deepEqual(JSON.parse(calls[1].options.body), {
      email: 'employee@example.test',
      reset_token: 'test-only-reset-secret',
      password: 'new test-only passphrase',
      password_confirmation: 'new test-only passphrase',
    })
    assert(!calls[1].url.includes('test-only-reset-secret'))
  } finally {
    globalThis.fetch = originalFetch
  }
})

test('Employee approval states use controlled messages without enabling verification resend', async () => {
  const originalFetch = globalThis.fetch
  setActivePinia(createPinia())
  const auth = useAuthStore()
  try {
    for (const [message, expected] of [
      [
        'Your employee account is awaiting Administrator approval.',
        'Your employee account is awaiting Administrator approval.',
      ],
      [
        'Your employee account request was rejected. Please check your application status.',
        'Your employee account request was rejected. Please check your application status.',
      ],
      ['Your employee account is not active.', 'Your employee account is not active.'],
      [
        'Your account is awaiting administrator approval.',
        'Your employee account is awaiting Administrator approval.',
      ],
      [
        'Your account was rejected. Check application status to see the reason and resubmit.',
        'Your employee account request was rejected.',
      ],
      ['Your account is inactive.', 'Your employee account is not active.'],
    ]) {
      globalThis.fetch = async () => Response.json({ message }, { status: 403 })
      assert.equal(
        await auth.login('AB123', 'test-only passphrase', 'employee'),
        false,
      )
      assert.equal(auth.error, expected)
      assert.equal(auth.verificationRequired, false)
      assert.equal(auth.token, null)
    }
  } finally {
    globalThis.fetch = originalFetch
  }
})
