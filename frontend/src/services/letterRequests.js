import { apiRequest, ApiError } from './api'
import { useAuthStore } from '@/stores/auth'
import { finalDocuments, validatedPdf } from './letterDocuments'

export async function downloadAdminFinalPdf(requestId, documentId) {
  return validatedPdf(
    await apiRequest(
      `/admin/letter-requests/${encodeURIComponent(requestId)}/documents/${encodeURIComponent(documentId)}/pdf`,
      {
        token: useAuthStore().token,
        responseType: 'blob',
        expectedStatus: 200,
      },
    ),
  )
}

export async function fetchAdminLetterRequest(id) {
  const result = await apiRequest(`/admin/letter-requests/${encodeURIComponent(id)}`, {
    token: useAuthStore().token,
  })
  const row = result.data?.request
  if (
    !row ||
    typeof row.id !== 'string' ||
    row.id !== id ||
    !Array.isArray(row.requested_letters) ||
    !['pending', 'approved', 'rejected'].includes(row.status)
  ) {
    throw new ApiError('The service returned an unexpected response. Please try again.')
  }
  return {
    id: row.id,
    trackingId: row.tracking_id,
    submittedDate: row.submitted_at,
    status: row.status,
    employee: result.data.employee,
    details: row.request_data || {},
    recipients: Object.values(row.recipient_selections || {}),
    rejectionReason: row.rejection_reason,
    reviewer: result.data.reviewer,
    reviewedAt: row.reviewed_at,
    documents: row.status === 'approved' ? finalDocuments(row.documents) : [],
    letterTypes: row.requested_letters.map((letter) =>
      typeof letter === 'string'
        ? { label: letter }
        : {
            label: letter.template_name || letter.letter_type,
            version: letter.version,
          },
    ),
  }
}

async function reviewAdminLetterRequest(id, action, body) {
  const result = await apiRequest(`/admin/letter-requests/${encodeURIComponent(id)}/${action}`, {
    method: 'POST',
    token: useAuthStore().token,
    body,
    expectedStatus: 200,
    ...(action === 'approve' ? { timeoutMs: 300000 } : {}),
  })
  if (
    result.data?.id !== id ||
    result.data.status !== (action === 'approve' ? 'approved' : 'rejected')
  ) {
    throw new ApiError(
      'The service could not confirm the review. Reload the request before trying again.',
    )
  }
  return result.data
}
export const approveAdminLetterRequest = (id) => reviewAdminLetterRequest(id, 'approve')
export const rejectAdminLetterRequest = (id, rejection_reason) =>
  reviewAdminLetterRequest(id, 'reject', { rejection_reason })

export async function generateAdminLetterPreview(id) {
  const result = await apiRequest(`/admin/letter-requests/${encodeURIComponent(id)}/preview`, {
    method: 'POST',
    token: useAuthStore().token,
    expectedStatus: 200,
  })
  const data = result.data
  if (
    !data ||
    typeof data.tracking_id !== 'string' ||
    !Array.isArray(data.documents) ||
    !data.documents.length ||
    data.documents.some(
      (document) =>
        !document ||
        document.format !== 'docx' ||
        !['template_id', 'template_code', 'template_name', 'preview_id'].every(
          (key) => typeof document[key] === 'string' && document[key].trim(),
        ),
    )
  ) {
    throw new ApiError('The service returned an unexpected preview response. Please try again.')
  }
  return {
    tracking_id: data.tracking_id,
    documents: data.documents.map(
      ({ template_id, template_code, template_name, preview_id, format }) => ({
        template_id,
        template_code,
        template_name,
        preview_id,
        format,
      }),
    ),
  }
}

export async function downloadAdminLetterPreview(id, previewId) {
  const file = await apiRequest(
    `/admin/letter-requests/${encodeURIComponent(id)}/preview/${encodeURIComponent(previewId)}`,
    {
      token: useAuthStore().token,
      responseType: 'blob',
      expectedStatus: 200,
    },
  )
  if (
    !(file instanceof Blob) ||
    !file.size ||
    file.type.split(';')[0] !==
      'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
  ) {
    throw new ApiError('The service returned an unexpected preview file. Please try again.')
  }
  return file
}

function letters(value) {
  const items = Array.isArray(value) ? value : value == null ? [] : [value]
  return items.flatMap((item) => {
    if (typeof item === 'string') return [{ id: item, label: item }]
    if (!item || typeof item !== 'object') return []
    const label = item.template_name ?? item.label ?? item.name ?? item.letter_type ?? item.type
    const id = item.id ?? item.letter_type ?? item.type ?? label
    return typeof label === 'string' && id != null ? [{ id: String(id), label }] : []
  })
}

export async function fetchLetterRequests(filters, token) {
  const params = new URLSearchParams({
    page: String(filters.page),
    per_page: String(filters.perPage),
  })
  for (const [key, value] of Object.entries({
    search: filters.search.trim(),
    status: filters.status,
    letter_type: filters.letterType,
    from_date: filters.from,
    to_date: filters.to,
  })) {
    if (value) params.set(key, value)
  }
  const result = await apiRequest(`/admin/letter-requests?${params}`, { token })
  const meta = result.meta
  if (
    !Array.isArray(result.data) ||
    !meta ||
    !['current_page', 'per_page', 'total', 'last_page'].every((key) =>
      Number.isInteger(meta[key]),
    ) ||
    meta.current_page < 1 ||
    meta.per_page < 1 ||
    meta.total < 0 ||
    meta.last_page < 1
  ) {
    throw new ApiError('The service returned an unexpected response. Please try again.')
  }
  const letterTypes = new Map()
  const requests = result.data.map((row) => {
    const types = letters(row.requested_letters)
    types.forEach((type) => letterTypes.set(type.id, type))
    return {
      id: row.id,
      trackingId: row.tracking_id ?? '—',
      employeeName: row.employee?.full_name ?? '—',
      employeeNumber: row.employee?.emp_no ?? '—',
      letterType: types.map((type) => type.label).join(', ') || '—',
      submittedDate: row.submitted_at ?? '—',
      status: row.status,
    }
  })
  return {
    requests,
    letterTypes: [...letterTypes.values()],
    pagination: {
      page: meta.current_page,
      perPage: meta.per_page,
      total: meta.total,
      lastPage: meta.last_page,
      hasPrevious: meta.current_page > 1,
      hasNext: meta.current_page < meta.last_page,
    },
  }
}
