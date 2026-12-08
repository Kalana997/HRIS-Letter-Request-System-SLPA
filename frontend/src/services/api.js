const baseUrl = (import.meta.env?.VITE_API_BASE_URL || 'http://127.0.0.1:8000/api').replace(
  /\/$/,
  '',
)
let unauthorizedHandler = () => {}
export function onUnauthorized(handler) {
  unauthorizedHandler = handler
}
export class ApiError extends Error {
  constructor(message, status = 0) {
    super(message)
    this.status = status
  }
}
export async function apiRequest(
  path,
  { method = 'GET', body, token, expectedStatus, responseType = 'json', timeoutMs = 30000 } = {},
) {
  let response
  const multipart = body instanceof FormData
  try {
    response = await fetch(`${baseUrl}${path}`, {
      method,
      headers: {
        Accept: 'application/json',
        ...(body && !multipart ? { 'Content-Type': 'application/json' } : {}),
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
      ...(body ? { body: multipart ? body : JSON.stringify(body) } : {}),
      signal: AbortSignal.timeout(timeoutMs),
    })
  } catch (error) {
    if (error?.name === 'TimeoutError' && timeoutMs > 30000) {
      throw new ApiError('PDF generation is taking longer than expected. Reload the request to check its status before retrying.')
    }
    throw new ApiError(
      'Unable to connect to the service. Please check your connection and try again.',
    )
  }
  const data =
    response.ok && responseType === 'blob'
      ? await response.blob()
      : await response.json().catch(() => null)
  if (!response.ok) {
    if (token && response.status === 401) unauthorizedHandler(token)
    const messages = {
      409: 'This account or request changed. Refresh and try again.',
      401: token
        ? 'Your session has expired. Please sign in again.'
        : 'The email or password is incorrect.',
      403:
        path === '/login'
          ? 'Your account is inactive. Please contact the administrator.'
          : 'You do not have permission to access this service.',
      422: 'Please check the information entered and try again.',
      429: 'Too many sign-in attempts. Please wait a minute before trying again.',
    }
    const accountMessages = [
      'Your account was rejected. Check application status to see the reason and resubmit.',
      'Your account is awaiting administrator approval.',
      'Your account has not been approved. Please contact the administrator.',
      'Your account is inactive.',
      'Please verify your email.',
      'Invalid email or password.',
      'Invalid verification code.',
      'Verification code expired.',
      'Verification expired. Please sign in again.',
      'Verification is no longer available. Please sign in again.',
      'Too many verification attempts. Please sign in again.',
      'Account details changed. Please sign in again.',
      'This account does not have access to this portal.',
      'Please wait 60 seconds before requesting another code.',
    ]
    const candidate = data?.errors?.otp?.[0] || data?.errors?.email?.[0] || data?.message
    const loginError = path.startsWith('/login') && accountMessages.includes(candidate) ? candidate : ''
    const error = new ApiError(
      loginError ||
        messages[response.status] ||
        'The service is temporarily unavailable. Please try again later.',
      response.status,
    )
    error.errors = data?.errors || {}
    error.details = data || {}
    throw error
  }
  if (expectedStatus != null && response.status !== expectedStatus)
    throw new ApiError(
      'The service returned an unexpected response. Please try again.',
      response.status,
    )
  if (!data) throw new ApiError('The service returned an unexpected response. Please try again.')
  return data
}
