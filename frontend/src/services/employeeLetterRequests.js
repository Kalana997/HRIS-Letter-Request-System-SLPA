import { apiRequest, ApiError } from './api'
import { useAuthStore } from '@/stores/auth'
import { validatedPdf } from './letterDocuments'

export async function downloadEmployeeFinalPdf(requestId, documentId) {
  return validatedPdf(
    await apiRequest(
      `/employee/letter-requests/${encodeURIComponent(requestId)}/documents/${encodeURIComponent(documentId)}/pdf`,
      {
        token: useAuthStore().token,
        responseType: 'blob',
        expectedStatus: 200,
      },
    ),
  )
}

export async function getMyLetterRequests({ status, page = 1, per_page = 10 } = {}) {
  const query = new URLSearchParams({ page: String(page), per_page: String(per_page) })
  if (status) query.set('status', status)
  const result = await apiRequest(`/employee/letter-requests?${query}`, {
    token: useAuthStore().token,
  })
  const meta = result.meta
  if (
    !Array.isArray(result.data) ||
    result.data.some(
      (record) =>
        !record ||
        typeof record.id !== 'string' ||
        !record.id.trim() ||
        typeof record.tracking_id !== 'string' ||
        !Array.isArray(record.requested_letters) ||
        !['pending', 'approved', 'rejected'].includes(record.status),
    ) ||
    !meta ||
    !['current_page', 'per_page', 'last_page'].every(
      (key) => Number.isInteger(meta[key]) && meta[key] > 0,
    ) ||
    !Number.isInteger(meta.total) ||
    meta.total < 0
  ) {
    throw new ApiError('The service returned an unexpected response. Please try again.')
  }
  return { data: result.data, meta }
}

export async function submitEmployeeLetterRequest({
  template_ids,
  request_data = {},
  recipient_ids = {},
}) {
  const result = await apiRequest('/employee/letter-requests', {
    method: 'POST',
    token: useAuthStore().token,
    body: { template_ids, request_data, recipient_ids },
    expectedStatus: 201,
  })
  if (
    !result.data ||
    typeof result.data.id !== 'string' ||
    !result.data.id.trim() ||
    typeof result.data.tracking_id !== 'string' ||
    !result.data.tracking_id.trim() ||
    result.data.status !== 'pending'
  ) {
    throw new ApiError('The service could not confirm the request submission.')
  }
  return result.data
}

export async function getEmployeeLetterTypes() {
  const result = await apiRequest('/employee/letter-types', { token: useAuthStore().token })
  if (
    !Array.isArray(result.data) ||
    result.data.some(
      (record) =>
        !record ||
        typeof record.id !== 'string' ||
        !record.id.trim() ||
        typeof record.template_name !== 'string' ||
        typeof record.letter_type !== 'string',
    )
  ) {
    throw new ApiError('The service returned an unexpected response. Please try again.')
  }
  return result.data.map((record) => ({
    id: record.id,
    label: record.template_name,
    letterType: record.letter_type,
    language: record.language,
    version: record.version,
  }))
}

export async function getSelectedTemplateRequirements(templateIds, recipientIds = {}) {
  const result = await apiRequest('/employee/letter-types/requirements', {
    method: 'POST',
    token: useAuthStore().token,
    body: { template_ids: templateIds, recipient_ids: recipientIds },
  })
  return result.data
}
