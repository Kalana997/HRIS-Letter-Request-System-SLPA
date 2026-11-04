import test from 'node:test'
import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import { setImmediate } from 'node:timers'
import { effectScope, nextTick } from 'vue'
import { createPinia, setActivePinia } from 'pinia'

registerHooks({
  resolve(specifier, context, nextResolve) {
    if (specifier.startsWith('@/')) {
      return nextResolve(new URL(`../src/${specifier.slice(2)}.js`, import.meta.url).href, context)
    }
    return nextResolve(specifier, context)
  },
})
const { useAuthStore } = await import('../src/stores/auth.js')
const { useEmployeePhoto } = await import('../src/composables/useEmployeePhoto.js')
const flush = () => new Promise((resolve) => setImmediate(resolve))
function account(id = 'employee-one') {
  return { id, role: 'employee', employee: { full_name: 'Tharindhu Kamal', emp_no: 'T12345' } }
}
function session() {
  setActivePinia(createPinia())
  const auth = useAuthStore()
  auth.token = 'employee-token'
  auth.user = account()
  return auth
}

test('photo uses authenticated own-photo endpoint, falls back on decode error, and revokes its URL', { timeout: 2000 }, async () => {
  const originalFetch = globalThis.fetch
  const originalCreate = URL.createObjectURL
  const originalRevoke = URL.revokeObjectURL
  const revoked = []
  const loaded = Promise.withResolvers()
  const scope = effectScope()
  session()
  URL.createObjectURL = () => { loaded.resolve(); return 'blob:employee-photo' }
  URL.revokeObjectURL = (url) => revoked.push(url)
  globalThis.fetch = async (url, options) => {
    assert.ok(url.endsWith('/employee/profile/photo'))
    assert.equal(options.headers.Authorization, 'Bearer employee-token')
    return new Response(new Blob(['photo'], { type: 'image/png' }))
  }
  try {
    const avatar = scope.run(useEmployeePhoto)
    assert.equal(avatar.photo.value, '')
    assert.equal(avatar.initials.value, 'TH')
    await loaded.promise
    assert.equal(avatar.photo.value, 'blob:employee-photo')
    assert.equal(avatar.photoAlt.value, 'Tharindhu Kamal profile photo')
    avatar.discardPhoto()
    assert.equal(avatar.photo.value, '')
    assert.deepEqual(revoked, ['blob:employee-photo'])
  } finally {
    scope.stop()
    globalThis.fetch = originalFetch
    URL.createObjectURL = originalCreate
    URL.revokeObjectURL = originalRevoke
  }
})

test('missing or unavailable photos keep initials without failing the profile', async () => {
  const originalFetch = globalThis.fetch
  try {
    for (const status of [404, 503]) {
      session()
      globalThis.fetch = async () => Response.json({ message: 'Unavailable' }, { status })
      const scope = effectScope()
      try {
        const avatar = scope.run(useEmployeePhoto)
        await flush()
        assert.equal(avatar.photo.value, '')
        assert.equal(avatar.initials.value, 'TH')
      } finally { scope.stop() }
    }
  } finally { globalThis.fetch = originalFetch }
})

test('account switch ignores an old pending photo and logout revokes the current photo', async () => {
  const originalFetch = globalThis.fetch
  const originalCreate = URL.createObjectURL
  const originalRevoke = URL.revokeObjectURL
  const scope = effectScope()
  const auth = session()
  let finishOldRequest
  let requests = 0
  const revoked = []
  URL.createObjectURL = () => 'blob:current-employee'
  URL.revokeObjectURL = (url) => revoked.push(url)
  globalThis.fetch = async () => {
    requests++
    if (requests === 1) return new Promise((resolve) => { finishOldRequest = resolve })
    return new Response(new Blob(['new photo'], { type: 'image/jpeg' }))
  }
  try {
    const avatar = scope.run(useEmployeePhoto)
    auth.user = account('employee-two')
    await nextTick()
    await flush()
    assert.equal(avatar.photo.value, 'blob:current-employee')
    finishOldRequest(new Response(new Blob(['old photo'], { type: 'image/png' })))
    await flush()
    assert.equal(avatar.photo.value, 'blob:current-employee')
    auth.clearSession()
    await nextTick()
    assert.equal(avatar.photo.value, '')
    assert.deepEqual(revoked, ['blob:current-employee'])
    assert.equal(requests, 2)
  } finally {
    scope.stop()
    globalThis.fetch = originalFetch
    URL.createObjectURL = originalCreate
    URL.revokeObjectURL = originalRevoke
  }
})
