<script setup>
import { computed, onMounted, onBeforeUnmount, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useNotificationsStore } from '@/stores/notifications'
import AdminIcon from '@/components/admin/AdminIcon.vue'

const props = defineProps({
  role: {
    type: String,
    required: true,
    validator: (value) => ['employee', 'admin'].includes(value),
  },
})
const route = useRoute(),
  auth = useAuthStore(),
  notifications = useNotificationsStore()
const count = computed(() => (auth.user?.role === props.role ? notifications.unreadCount : null))
const label = computed(() =>
  count.value > 0 ? `Notifications, ${count.value} unread` : 'Notifications',
)
function refresh() {
  notifications.refreshUnreadCount(props.role)
}
let timer
watch(() => [route.fullPath, auth.token, auth.user?.role, props.role], refresh, { immediate: true })
onMounted(() => {
  window.addEventListener('focus', refresh)
  timer = setInterval(refresh, 30000)
})
onBeforeUnmount(() => {
  window.removeEventListener('focus', refresh)
  clearInterval(timer)
})
</script>

<template>
  <RouterLink
    class="admin-icon-button admin-notification-button notification-bell"
    :to="`/${role}/notifications`"
    :aria-label="label"
    :title="notifications.readError || notifications.countError || label"
  >
    <AdminIcon name="notifications" />
    <span v-if="count > 0" class="notification-badge" aria-hidden="true">{{
      count > 9 ? '9+' : count
    }}</span>
  </RouterLink>
</template>

<style scoped>
.notification-bell {
  position: relative;
}
.notification-badge {
  position: absolute;
  top: -4px;
  right: -4px;
  display: grid;
  place-items: center;
  min-width: 19px;
  height: 19px;
  padding: 0 4px;
  border: 2px solid white;
  border-radius: 12px;
  background: #a43f52;
  color: white;
  font-size: 10px;
  font-weight: 700;
  line-height: 1;
}
</style>
