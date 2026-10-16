import { ref, watch } from 'vue'
import { defineStore } from 'pinia'
import { useAuthStore } from './auth'
import { getEmployeeUnreadCount, getAdminUnreadCount } from '@/services/notifications'

export const useNotificationsStore = defineStore('notifications', () => {
  const auth = useAuthStore(),
    unreadCount = ref(null),
    countError = ref(''),
    readError = ref('')
  let sequence = 0,
    pending = null
  watch(
    [() => auth.token, () => auth.user?.role],
    () => {
      ++sequence
      pending = null
      unreadCount.value = null
      countError.value = ''
      readError.value = ''
    },
    { flush: 'sync' },
  )

  function setUnreadCount(role, count) {
    if (!auth.token || auth.user?.role !== role) return
    ++sequence
    pending = null
    unreadCount.value = count
    countError.value = ''
  }

  async function refreshUnreadCount(role, force = false) {
    if (!auth.token || auth.user?.role !== role) return
    if (pending && !force) return pending
    const current = ++sequence,
      token = auth.token
    pending = (async () => {
      try {
        const count = await (role === 'admin' ? getAdminUnreadCount() : getEmployeeUnreadCount())
        if (current === sequence && token === auth.token && role === auth.user?.role) {
          unreadCount.value = count
          countError.value = ''
        }
      } catch (failure) {
        if (current === sequence) {
          unreadCount.value = null
          countError.value = failure.message || 'Unable to load unread notification count.'
        }
      } finally {
        if (current === sequence) pending = null
      }
    })()
    return pending
  }

  return { unreadCount, countError, readError, refreshUnreadCount, setUnreadCount }
})
