import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { apiRequest, ApiError, onUnauthorized } from '@/services/api'
const storageKey = 'slpa.auth.token'
export const dashboardFor = (role) => (role === 'admin' ? 'admin' : 'employee')
const validUser = (user) =>
  user && ['employee', 'admin'].includes(user.role) &&
  (user.role === 'employee' || typeof user.username === 'string')
export const useAuthStore = defineStore('auth', () => {
  const user = ref(null)
  const token = ref(null)
  const challenge = ref(null)
  const loading = ref(false)
  const error = ref('')
  const verificationRequired = ref(false)
  const notice = ref('')
  let verification = null
  try {
    token.value = sessionStorage.getItem(storageKey)
  } catch {
    /* In-memory authentication remains available. */
  }
  const isAuthenticated = computed(() => Boolean(token.value && validUser(user.value)))
  function clearSession() {
    token.value = null
    user.value = null
    challenge.value = null
    verificationRequired.value = false
    try {
      sessionStorage.removeItem(storageKey)
    } catch {
      /* Storage can be disabled. */
    }
  }
  onUnauthorized((expiredToken) => {
    if (expiredToken !== token.value) return
    clearSession()
    error.value = 'Your session has expired. Please sign in again.'
  })
  async function login(identifier, password, portal) {
    if (loading.value) return false
    if (portal === 'employee' && identifier.includes('@')) {
      clearSession()
      error.value = 'Please enter your Employee Number and SLPA Login Password.'
      return false
    }
    error.value = ''
    notice.value = ''
    loading.value = true
    try {
      clearSession()
      const data = await apiRequest('/login', {
        method: 'POST',
        body: {
          [portal === 'employee' ? 'employee_number' : 'email']:
            portal === 'employee' ? identifier.trim().toUpperCase() : identifier.trim().toLowerCase(),
          password,
          portal,
        },
      })
      if (portal === 'employee') {
        if (typeof data.token !== 'string' || !data.token || !validUser(data.user) || data.user.role !== portal)
          throw new ApiError('Unable to open your account. Please contact the administrator.')
        token.value = data.token
        user.value = data.user
        try {
          sessionStorage.setItem(storageKey, data.token)
        } catch {
          /* Keep session in memory. */
        }
        return true
      }
      if (typeof data.challenge_id !== 'string' || !data.expires_at || !data.resend_at)
        throw new ApiError('Unable to start verification. Please try again.')
      challenge.value = data
      return true
    } catch (failure) {
      verificationRequired.value =
        portal === 'admin' && failure.status === 403 && failure.details?.message === 'Please verify your email.'
      const employeeStates = {
        'Your employee account is awaiting Administrator approval.':
          'Your employee account is awaiting Administrator approval.',
        'Your employee account request was rejected. Please check your application status.':
          'Your employee account request was rejected. Please check your application status.',
        'Your employee account is not active.': 'Your employee account is not active.',
        'Your account is awaiting administrator approval.':
          'Your employee account is awaiting Administrator approval.',
        'Your account has not been approved. Please contact the administrator.':
          'Your employee account is awaiting Administrator approval.',
        'Your account was rejected. Check application status to see the reason and resubmit.':
          'Your employee account request was rejected.',
        'Your account is inactive.': 'Your employee account is not active.',
      }
      error.value = verificationRequired.value
        ? 'Please verify your email address before signing in.'
        : failure.status === 422
          ? 'Invalid sign-in details.'
          : failure.status === 429
            ? 'Too many sign-in attempts. Please wait a minute before trying again.'
            : portal === 'employee' &&
                failure.status === 403 &&
                employeeStates[failure.details?.message]
              ? employeeStates[failure.details.message]
              : portal === 'admin' &&
                  failure.status === 403 &&
                  failure.details?.message === 'Your account is inactive.'
                ? 'Your Administrator account is not active.'
                : 'The service is temporarily unavailable. Please try again.'
      return false
    } finally {
      loading.value = false
    }
  }
  async function verifyOtp(otp, portal) {
    if (loading.value || !challenge.value) return false
    loading.value = true
    error.value = ''
    try {
      const data = await apiRequest('/login/otp', {
        method: 'POST',
        body: { challenge_id: challenge.value.challenge_id, otp },
      })
      if (typeof data.token !== 'string' || !data.token || !validUser(data.user))
        throw new ApiError('Unable to open your account. Please contact the administrator.')
      if (data.user.role !== portal) {
        await apiRequest('/logout', { method: 'POST', token: data.token })
        throw new ApiError('This account does not have access to this portal.')
      }
      token.value = data.token
      user.value = data.user
      challenge.value = null
      try {
        sessionStorage.setItem(storageKey, data.token)
      } catch {
        /* Keep session in memory. */
      }
      return data.user
    } catch (failure) {
      error.value =
        failure instanceof ApiError ? failure.message : 'Unable to verify. Please try again.'
      return false
    } finally {
      loading.value = false
    }
  }
  async function resendOtp() {
    if (loading.value || !challenge.value) return
    loading.value = true
    error.value = ''
    try {
      challenge.value = await apiRequest('/login/otp/resend', {
        method: 'POST',
        body: { challenge_id: challenge.value.challenge_id },
      })
    } catch (failure) {
      error.value =
        failure instanceof ApiError ? failure.message : 'Unable to resend. Please try again.'
    } finally {
      loading.value = false
    }
  }
  async function verifySession() {
    if (!token.value) return
    if (verification) return verification
    const currentToken = token.value
    verification = (async () => {
      try {
        const data = await apiRequest('/user', { token: currentToken })
        if (token.value !== currentToken) return
        if (!validUser(data.user))
          throw new ApiError('Unable to open your account. Please contact the administrator.')
        user.value = data.user
        error.value = ''
      } catch (failure) {
        if (token.value === currentToken && failure.status === 401) clearSession()
        error.value = failure instanceof ApiError ? failure.message : 'Please sign in again.'
      } finally {
        verification = null
      }
    })()
    return verification
  }
  async function logout() {
    if (loading.value) return
    loading.value = true
    error.value = ''
    try {
      if (token.value) await apiRequest('/logout', { method: 'POST', token: token.value })
    } catch (failure) {
      if (!(failure instanceof ApiError && failure.status === 401))
        error.value =
          'You are signed out on this device. The service could not confirm logout; your server session will expire automatically.'
    } finally {
      clearSession()
      loading.value = false
    }
  }
  return {
    user,
    token,
    challenge,
    verifyOtp,
    resendOtp,
    loading,
    error,
    isAuthenticated,
    verificationRequired,
    notice,
    login,
    logout,
    verifySession,
    clearSession,
  }
})
