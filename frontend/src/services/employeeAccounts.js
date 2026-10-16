import { apiRequest } from './api.js'
import { useAuthStore } from '@/stores/auth'

export function listEmployeeAccounts({ status = 'pending', page = 1, per_page = 10 } = {}) {
  const query = new URLSearchParams({ status, page, per_page })
  return apiRequest(`/admin/employee-accounts?${query}`, { token: useAuthStore().token })
}
export function getEmployeeAccount(id) {
  return apiRequest(`/admin/employee-accounts/${encodeURIComponent(id)}`, {
    token: useAuthStore().token,
  })
}
export function updateEmployeeAccount(id, details) {
  return apiRequest(`/admin/employee-accounts/${encodeURIComponent(id)}`, {
    method: 'PUT', token: useAuthStore().token, body: details,
  })
}
export function reviewEmployeeAccount(id, approve, reason = '', templateIds = [], accountRevision) {
  return apiRequest(
    `/admin/employee-accounts/${encodeURIComponent(id)}/${approve ? 'approve' : 'reject'}`,
    {
      method: 'POST',
      token: useAuthStore().token,
      body: {
        ...(approve ? { template_ids: templateIds } : { rejection_reason: reason }),
        ...(accountRevision == null ? {} : { account_revision: accountRevision }),
      },
    },
  )
}
export function getEmployeePhoto(id) {
  return apiRequest(`/admin/employee-accounts/${encodeURIComponent(id)}/photo`, {
    token: useAuthStore().token,
    responseType: 'blob',
  })
}

export function listLetterTemplates() {
  return apiRequest('/admin/letter-templates', { token: useAuthStore().token })
}
export function assignEmployeeTemplates(id, templateIds) {
  return apiRequest(`/admin/employee-accounts/${encodeURIComponent(id)}/templates`, {
    method: 'PUT',
    token: useAuthStore().token,
    body: { template_ids: templateIds },
  })
}
export function importLetterTemplates() {
  return apiRequest('/admin/letter-templates/import', {
    method: 'POST',
    token: useAuthStore().token,
    body: {},
  })
}
export function uploadLetterTemplate(body) {
  return apiRequest('/admin/letter-templates', {
    method: 'POST',
    token: useAuthStore().token,
    body,
    expectedStatus: 201,
  })
}

export function getTemplateMappings(id) {
  return apiRequest(`/admin/letter-templates/${encodeURIComponent(id)}`, {
    token: useAuthStore().token,
  })
}
export function saveTemplateMappings(id, version, bindings, settings = {}) {
  return apiRequest(`/admin/letter-templates/${encodeURIComponent(id)}`, {
    method: 'PUT',
    token: useAuthStore().token,
    body: { version, bindings, ...settings },
  })
}
