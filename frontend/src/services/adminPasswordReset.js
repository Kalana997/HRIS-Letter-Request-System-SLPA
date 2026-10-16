import { requestPasswordReset, resetPassword } from './passwordReset.js'

export const requestAdminPasswordReset = (email) => requestPasswordReset('admin', email)
export const resetAdminPassword = (email, resetToken, password, confirmation) =>
  resetPassword('admin', email, resetToken, password, confirmation)
