import { computed, ref, watch } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { apiRequest } from '@/services/api'

export function useEmployeePhoto() {
  const auth = useAuthStore()
  const photo = ref('')
  const initials = computed(() =>
    (auth.user?.employee?.full_name?.trim() || auth.user?.employee?.emp_no || 'Employee')
      .slice(0, 2).toUpperCase(),
  )
  const photoAlt = computed(() => `${auth.user?.employee?.full_name || 'Employee'} profile photo`)
  function discardPhoto() {
    if (photo.value) URL.revokeObjectURL(photo.value)
    photo.value = ''
  }
  watch(() => [auth.token, auth.user?.id, auth.user?.role], ([token, id, role], _previous, onCleanup) => {
    let active = true
    discardPhoto()
    onCleanup(() => { active = false; discardPhoto() })
    if (!token || !id || role !== 'employee') return
    apiRequest('/employee/profile/photo', { token, responseType: 'blob' })
      .then((blob) => {
        if (active && ['image/jpeg', 'image/png', 'image/webp'].includes(blob.type)) {
          photo.value = URL.createObjectURL(blob)
        }
      })
      .catch(() => { /* Initials remain visible when a photo is missing or unavailable. */ })
  }, { immediate: true })
  return { photo, initials, photoAlt, discardPhoto }
}
