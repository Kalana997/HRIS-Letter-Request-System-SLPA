import { apiRequest, ApiError } from './api'
import { useAuthStore } from '@/stores/auth'

async function summary(role) {
  const result = await apiRequest(`/${role}/dashboard/summary`, { token: useAuthStore().token })
  const data = result.data
  const countKeys = ['pending_requests', 'approved_requests', 'rejected_requests', role === 'admin' ? 'active_templates' : 'total_requests']
  if (!data?.counts || !countKeys.every(key => Number.isInteger(data.counts[key]) && data.counts[key] >= 0) ||
    !Array.isArray(data.recent_requests) || data.recent_requests.length > 5 ||
    data.recent_requests.some(row => !row || typeof row.id !== 'string' || !row.id.trim() ||
      typeof row.tracking_id !== 'string' || !Array.isArray(row.requested_letters) ||
      !['pending', 'approved', 'rejected'].includes(row.status) ||
      !(row.submitted_at == null || typeof row.submitted_at === 'string') ||
      (role === 'admin' && row.employee != null &&
        (typeof row.employee.id !== 'string' || typeof row.employee.full_name !== 'string')))) {
    throw new ApiError('The service returned an unexpected dashboard response. Please try again.')
  }
  return {
    counts: Object.fromEntries(countKeys.map(key => [key, data.counts[key]])),
    recent_requests: data.recent_requests.map(row => ({
      id: row.id, tracking_id: row.tracking_id, requested_letters: row.requested_letters,
      status: row.status, submitted_at: row.submitted_at ?? null,
      ...(role === 'admin' ? { employee: row.employee ? {
        id: row.employee.id, emp_no: row.employee.emp_no, full_name: row.employee.full_name, designation: row.employee.designation,
      } : null } : { reviewed_at: row.reviewed_at ?? null, rejection_reason: row.rejection_reason ?? null }),
    })),
  }
}

export const getAdminDashboardSummary = () => summary('admin')
export const getEmployeeDashboardSummary = () => summary('employee')
