import { apiRequest, ApiError } from './api'
import { useAuthStore } from '@/stores/auth'

const unexpected = () =>
  new ApiError('The service returned an unexpected notification response. Please try again.')
const isCount = (value) => Number.isInteger(value) && value >= 0

function notification(value) {
  if (
    !value ||
    !['id', 'type', 'title', 'message'].every((key) => typeof value[key] === 'string') ||
    !value.id.trim() ||
    typeof value.is_read !== 'boolean' ||
    !(value.letter_request_id == null || typeof value.letter_request_id === 'string') ||
    !(value.read_at == null || typeof value.read_at === 'string') ||
    typeof value.created_at !== 'string'
  ) {
    throw unexpected()
  }
  const { id, type, title, message, is_read, created_at } = value
  return {
    id,
    type,
    title,
    message,
    account_user_id: value.account_user_id ?? null,
    letter_request_id: value.letter_request_id ?? null,
    is_read,
    read_at: value.read_at ?? null,
    created_at,
  }
}

async function list(role, { page = 1, per_page = 20, unread_only = false } = {}) {
  const query = new URLSearchParams({
    page: String(page),
    per_page: String(per_page),
    unread_only: String(unread_only),
  })
  const result = await apiRequest(`/${role}/notifications?${query}`, {
    token: useAuthStore().token,
  })
  const meta = result.meta
  if (
    !Array.isArray(result.data) ||
    !meta ||
    !['current_page', 'last_page', 'per_page'].every(
      (key) => Number.isInteger(meta[key]) && meta[key] > 0,
    ) ||
    !isCount(meta.total) ||
    !isCount(meta.unread_count)
  )
    throw unexpected()
  return {
    data: result.data.map(notification),
    meta: {
      current_page: meta.current_page,
      last_page: meta.last_page,
      per_page: meta.per_page,
      total: meta.total,
      unread_count: meta.unread_count,
    },
  }
}

async function unreadCount(role) {
  const result = await apiRequest(`/${role}/notifications/unread-count`, {
    token: useAuthStore().token,
  })
  if (!isCount(result.data?.unread_count)) throw unexpected()
  return result.data.unread_count
}

async function markRead(role, id) {
  const result = await apiRequest(`/${role}/notifications/${encodeURIComponent(id)}/read`, {
    method: 'PATCH',
    token: useAuthStore().token,
  })
  const record = notification(result.data)
  if (record.id !== id || !record.is_read || !record.read_at) throw unexpected()
  return record
}

async function markAllRead(role) {
  const result = await apiRequest(`/${role}/notifications/read-all`, {
    method: 'PATCH',
    token: useAuthStore().token,
  })
  if (!isCount(result.data?.updated_count)) throw unexpected()
  return { updated_count: result.data.updated_count }
}

export const getEmployeeNotifications = (params) => list('employee', params)
export const getEmployeeUnreadCount = () => unreadCount('employee')
export const markEmployeeNotificationRead = (id) => markRead('employee', id)
export const markAllEmployeeNotificationsRead = () => markAllRead('employee')
export const getAdminNotifications = (params) => list('admin', params)
export const getAdminUnreadCount = () => unreadCount('admin')
export const markAdminNotificationRead = (id) => markRead('admin', id)
export const markAllAdminNotificationsRead = () => markAllRead('admin')
