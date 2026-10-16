import { ref, watch, onBeforeUnmount } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { getAdminDashboardSummary, getEmployeeDashboardSummary } from '@/services/dashboard'

export function useDashboardSummary(role) {
  const auth = useAuthStore(), summary = ref(null), loading = ref(true), error = ref('')
  let sequence = 0
  async function load() {
    const current = ++sequence, token = auth.token
    summary.value = null; error.value = ''; loading.value = true
    if (!token || auth.user?.role !== role) { loading.value = false; return }
    try {
      const result = await (role === 'admin' ? getAdminDashboardSummary() : getEmployeeDashboardSummary())
      if (current === sequence && token === auth.token && auth.user?.role === role) summary.value = result
    } catch (failure) {
      if (current === sequence && token === auth.token) error.value = failure.message || 'Please try again.'
    } finally {
      if (current === sequence) loading.value = false
    }
  }
  watch(() => [auth.token, auth.user?.role], load, { immediate: true })
  onBeforeUnmount(() => { ++sequence })
  return { summary, loading, error, load }
}
