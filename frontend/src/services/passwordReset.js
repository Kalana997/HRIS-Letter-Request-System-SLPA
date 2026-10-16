import { apiRequest } from './api.js'

export const requestPasswordReset = (portal, email) =>
  apiRequest(`/${portal}/password/forgot`, {
    method: 'POST',
    body: { email: email.trim().toLowerCase() },
  })
export const resetPassword = (portal, email, resetToken, password, confirmation) =>
  apiRequest(`/${portal}/password/reset`, {
    method: 'POST',
    body: { email, reset_token: resetToken, password, password_confirmation: confirmation },
  })
