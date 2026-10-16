import { apiRequest, ApiError } from './api.js'

export async function fetchAuditLogs(filters, token) {
  const params = new URLSearchParams({
    page: String(filters.page || 1),
    per_page: '20',
    timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
  })
  for (const key of ['search', 'action', 'actor_type', 'from_date', 'to_date']) {
    const value = filters[key]?.trim()
    if (value) params.set(key, value)
  }
  const result = await apiRequest(`/admin/audit-logs?${params}`, { token })
  const meta = result.meta
  if (
    !Array.isArray(result.data) ||
    !Array.isArray(result.actions) ||
    !meta ||
    !['current_page', 'per_page', 'last_page'].every(
      (key) => Number.isInteger(meta[key]) && meta[key] > 0,
    ) ||
    !Number.isInteger(meta.total) ||
    meta.total < 0 ||
    result.data.some(
      (row) =>
        !row ||
        typeof row.id !== 'string' ||
        typeof row.event !== 'string' ||
        typeof row.description !== 'string' ||
        typeof row.resource !== 'string' ||
        !row.actor ||
        typeof row.actor.name !== 'string',
    ) ||
    result.actions.some(
      (item) => !item || typeof item.value !== 'string' || typeof item.label !== 'string',
    )
  ) {
    throw new ApiError('The service returned an unexpected audit response. Please try again.')
  }
  return result
}
