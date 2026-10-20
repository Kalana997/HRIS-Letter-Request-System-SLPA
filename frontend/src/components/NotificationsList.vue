<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useNotificationsStore } from '@/stores/notifications'
import * as services from '@/services/notifications'
import AdminIcon from '@/components/admin/AdminIcon.vue'
import { formatLocalDateTime, formatMessageDates } from '@/services/displayFormatting'

const props = defineProps({
  compact: { type: Boolean, default: false },
  role: {
    type: String,
    required: true,
    validator: (value) => ['employee', 'admin'].includes(value),
  },
})
const router = useRouter(),
  auth = useAuthStore(),
  counts = useNotificationsStore()
const records = ref([]),
  meta = ref(null),
  loading = ref(false),
  error = ref(''),
  actionError = ref('')
const unreadOnly = ref(false),
  busy = ref('')
const api = computed(() =>
  props.role === 'admin'
    ? {
        list: services.getAdminNotifications,
        read: services.markAdminNotificationRead,
        all: services.markAllAdminNotificationsRead,
      }
    : {
        list: services.getEmployeeNotifications,
        read: services.markEmployeeNotificationRead,
        all: services.markAllEmployeeNotificationsRead,
      },
)
let sequence = 0,
  attemptedPage = 1,
  disposed = false
function currentSession(token, role) {
  return !disposed && auth.token === token && auth.user?.role === role && props.role === role
}
async function load(page = 1) {
  const current = ++sequence,
    token = auth.token,
    role = props.role
  if (!token || auth.user?.role !== role) return
  attemptedPage = page
  loading.value = true
  error.value = ''
  records.value = []
  try {
    const result = await api.value.list({
      page,
      per_page: props.compact ? 5 : 20,
      unread_only: unreadOnly.value,
    })
    if (current !== sequence || !currentSession(token, role)) return
    if (!result.data.length && result.meta.current_page > result.meta.last_page)
      return await load(result.meta.last_page)
    records.value = result.data
    meta.value = result.meta
    counts.setUnreadCount(role, result.meta.unread_count)
  } catch (failure) {
    if (current === sequence && currentSession(token, role)) {
      error.value = failure.message || 'Please try again.'
      meta.value = null
    }
  } finally {
    if (current === sequence) loading.value = false
  }
}
async function openNotification(record) {
  if (busy.value || loading.value) return
  const token = auth.token,
    role = props.role,
    current = sequence
  busy.value = record.id
  actionError.value = ''
  try {
    const updated = await api.value.read(record.id)
    if (current !== sequence || !currentSession(token, role)) return
    counts.readError = ''
    if (!record.is_read && counts.unreadCount > 0)
      counts.setUnreadCount(role, counts.unreadCount - 1)
    Object.assign(record, updated)
    counts.refreshUnreadCount(role, true)
    if (!(await navigateNotification(updated, role)) && currentSession(token, role))
      await load(meta.value?.current_page || 1)
  } catch (failure) {
    if (currentSession(token, role)) {
      actionError.value = 'Unable to mark this notification as read. Please try again.'
      counts.readError = actionError.value
      if (![401, 403].includes(failure.status)) await navigateNotification(record, role)
    }
  } finally {
    if (currentSession(token, role)) busy.value = ''
  }
}
async function navigateNotification(record, role) {
  if (record.account_user_id && role === 'admin') {
    await router.push({ name: 'admin-employees', query: { account: record.account_user_id } })
    return true
  }
  if (record.letter_request_id) {
    await router.push(
      role === 'admin'
        ? `/admin/requests/${encodeURIComponent(record.letter_request_id)}`
        : '/employee/requests',
    )
    return true
  }
  return false
}
async function markAll() {
  if (busy.value || loading.value || !(counts.unreadCount > 0)) return
  const token = auth.token,
    role = props.role,
    current = sequence
  busy.value = 'all'
  actionError.value = ''
  try {
    await api.value.all()
    if (current !== sequence || !currentSession(token, role)) return
    counts.readError = ''
    counts.setUnreadCount(role, 0)
    await Promise.all([load(meta.value?.current_page || 1), counts.refreshUnreadCount(role, true)])
  } catch (failure) {
    if (currentSession(token, role))
      actionError.value =
        failure.message || 'Unable to mark notifications as read. Please try again.'
  } finally {
    if (currentSession(token, role)) busy.value = ''
  }
}
function dateLabel(value) {
  const formatted = formatLocalDateTime(value)
  return formatted === '—' ? 'Date unavailable' : formatted
}
function notificationTone(record) {
  if (record.type.includes('rejected')) return 'rejected'
  if (record.type.includes('approved') || record.type.includes('document_available'))
    return 'approved'
  if (record.account_user_id) return 'account'
  if (record.letter_request_id) return 'letter'
  return 'system'
}
function notificationIcon(record) {
  const tone = notificationTone(record)
  return {
    approved: 'approved',
    rejected: 'rejected',
    account: 'employees',
    letter: 'document',
    system: 'notifications',
  }[tone]
}
function typeLabel(record) {
  if (record.account_user_id) return 'Employee account'
  if (record.letter_request_id) return 'Letter request'
  return 'System update'
}
watch(unreadOnly, () => {
  actionError.value = ''
  load()
})
watch(
  [() => props.role, () => auth.token, () => auth.user?.role],
  () => {
    ++sequence
    records.value = []
    meta.value = null
    busy.value = ''
    error.value = ''
    actionError.value = ''
    loading.value = false
    load()
  },
  { immediate: true },
)
function refresh() {
  if (!disposed && !busy.value && !loading.value && document.visibilityState !== 'hidden')
    load(meta.value?.current_page || 1)
}
watch(
  () => counts.unreadCount,
  (count) => {
    if (count != null && meta.value && count !== meta.value.unread_count) refresh()
  },
)
let refreshTimer
onMounted(() => {
  refreshTimer = setInterval(refresh, 30000)
  window.addEventListener('focus', refresh)
})
onBeforeUnmount(() => {
  clearInterval(refreshTimer)
  window.removeEventListener('focus', refresh)
  disposed = true
  ++sequence
})
</script>

<template>
  <div
    class="notifications-list"
    :class="{ 'is-compact': compact, 'is-admin-center': role === 'admin' && !compact }"
    :aria-busy="loading || Boolean(busy)"
  >
    <div v-if="!compact" class="notification-controls">
      <div class="notification-toolbar-main">
        <div class="notification-filters" role="group" aria-label="Filter notifications">
          <button
            type="button"
            :aria-pressed="!unreadOnly"
            :disabled="loading || Boolean(busy)"
            @click="unreadOnly = false"
          >
            All activity
          </button>
          <button
            type="button"
            :aria-pressed="unreadOnly"
            :disabled="loading || Boolean(busy)"
            @click="unreadOnly = true"
          >
            Unread <span class="notification-count">{{ counts.unreadCount ?? '—' }}</span>
          </button>
        </div>
        <p class="notification-context">Account and letter activity, including read updates.</p>
      </div>
      <button
        v-if="counts.unreadCount > 0"
        class="notification-button"
        type="button"
        :disabled="loading || Boolean(busy)"
        @click="markAll"
      >
        {{ busy === 'all' ? 'Marking all as read...' : 'Mark all as read' }}
      </button>
      <span v-else-if="meta && !loading && !error" class="notification-caught-up" role="status"
        ><AdminIcon name="approved" /> All notifications read</span
      >
    </div>
    <p v-if="actionError || counts.readError" class="notification-error" role="alert">
      {{ actionError || counts.readError }}
    </p>
    <div v-if="loading" class="notification-loading" role="status">Loading notifications...</div>
    <div v-else-if="error" class="admin-empty" role="alert">
      <h3>Unable to load notifications.</h3>
      <p>{{ error }}</p>
      <button class="notification-button" type="button" @click="load(attemptedPage)">Retry</button>
    </div>
    <div v-else-if="!records.length" class="admin-empty">
      <span class="admin-empty-icon"><AdminIcon name="notifications" /></span>
      <h3>{{ unreadOnly ? 'You’re all caught up.' : 'No notifications yet.' }}</h3>
      <p>
        {{
          unreadOnly
            ? 'You have no unread notifications.'
            : role === 'admin'
              ? 'New account and letter activity will appear here.'
              : 'Updates about your letter requests will appear here.'
        }}
      </p>
      <button
        v-if="unreadOnly && !compact"
        class="notification-button"
        type="button"
        @click="unreadOnly = false"
      >
        View all activity
      </button>
    </div>
    <ul v-else class="notification-items">
      <li
        v-for="record in records"
        :key="record.id"
        class="notification-item"
        :class="[{ 'is-unread': !record.is_read }, 'notification-tone-' + notificationTone(record)]"
      >
        <button
          class="notification-open"
          type="button"
          :disabled="Boolean(busy)"
          :aria-label="`${record.title}, ${record.is_read ? 'read' : 'unread'}`"
          @click="openNotification(record)"
        >
          <span class="notification-heading"
            ><span v-if="!record.is_read" class="unread-dot" aria-hidden="true"></span
            ><span class="notification-type-icon" aria-hidden="true"
              ><AdminIcon :name="notificationIcon(record)" /></span
            ><strong>{{ record.title }}</strong
            ><span class="read-state">{{ record.is_read ? 'Read' : 'Unread' }}</span></span
          >
          <span class="notification-message">{{ formatMessageDates(record.message) }}</span>
          <span class="notification-meta"
            ><span class="notification-category">{{ typeLabel(record) }}</span
            ><time :datetime="record.created_at">{{ dateLabel(record.created_at) }}</time></span
          >
          <span class="notification-action">{{
            busy === record.id
              ? 'Opening notification...'
              : record.account_user_id && role === 'admin'
                ? 'Review Employee →'
                : record.letter_request_id
                  ? role === 'employee' && record.type === 'letter_request_approved'
                    ? 'View Letter →'
                    : 'View Request →'
                  : record.is_read
                    ? 'Open notification'
                    : 'Mark as read'
          }}</span>
        </button>
      </li>
    </ul>
    <footer v-if="meta && !compact && !loading && !error" class="notification-pagination">
      <span
        ><template v-if="meta.last_page > 1"
          >Showing {{ (meta.current_page - 1) * meta.per_page + 1 }}–{{
            Math.min(meta.current_page * meta.per_page, meta.total)
          }}
          of </template
        >{{ meta.total }} notification{{ meta.total === 1 ? '' : 's'
        }}<template v-if="meta.last_page > 1">
          &middot; Page {{ meta.current_page }} of {{ meta.last_page }}</template
        ></span
      >
      <nav v-if="meta.last_page > 1" aria-label="Notification pages">
        <button
          class="notification-button"
          type="button"
          :disabled="loading || Boolean(busy) || meta.current_page <= 1"
          @click="load(meta.current_page - 1)"
        >
          Previous</button
        ><button
          class="notification-button"
          type="button"
          :disabled="loading || Boolean(busy) || meta.current_page >= meta.last_page"
          @click="load(meta.current_page + 1)"
        >
          Next
        </button>
      </nav>
    </footer>
  </div>
</template>

<style scoped>
:global(
  #app
    .admin-workspace
    .notifications-list.is-admin-center
    .notification-filters
    button[aria-pressed='true']
) {
  background: #ffffff;
  border-color: #b8d8e8;
  color: #0369a1;
}
:global(#app .admin-workspace .notifications-list.is-admin-center .admin-empty) {
  min-height: 0;
  padding: 24px 16px;
}
.is-admin-center .admin-empty .admin-empty-icon {
  width: 50px;
  height: 50px;
  margin-bottom: 14px;
  background: #eaf6fc;
  color: #146f99;
  border: 1px solid #d6e8f2;
  box-shadow: none;
}
.is-admin-center .admin-empty .admin-empty-icon svg {
  width: 24px;
  height: 24px;
}
.is-admin-center .admin-empty p {
  max-width: 43ch;
  margin: 8px auto 0;
}
.is-admin-center .notification-items {
  gap: 0;
  border: 1px solid #e4edf4;
  border-radius: 12px;
  overflow: hidden;
}
:global(#app .admin-workspace .notifications-list.is-admin-center .notification-item) {
  border: 0;
  border-bottom: 1px solid #e4edf4;
  border-radius: 0;
  box-shadow: none;
}
:global(#app .admin-workspace .notifications-list.is-admin-center .notification-item:last-child) {
  border-bottom: 0;
}
:global(#app .admin-workspace .notifications-list.is-admin-center .notification-item.is-unread) {
  background: #f0f8fd;
  box-shadow: inset 3px 0 #0284c7;
}
:global(#app .admin-workspace .notifications-list.is-admin-center .notification-open) {
  position: relative;
  padding: 16px 18px;
  gap: 8px;
  border-radius: 0;
  transition: background 150ms ease;
}
.is-admin-center .notification-open:focus-visible {
  outline-offset: -3px;
}
.is-admin-center .notification-heading {
  flex-wrap: nowrap;
  align-items: center;
}
:global(#app .admin-workspace .notifications-list.is-admin-center .notification-heading strong) {
  min-width: 0;
  font-size: 15px;
  line-height: 1.5;
}
.is-admin-center .notification-type-icon {
  width: 40px;
  height: 40px;
  border-radius: 11px;
}
.is-admin-center .notification-type-icon svg {
  width: 20px;
  height: 20px;
}
.is-admin-center .notification-tone-letter .notification-type-icon {
  background: #eaf7fa;
  color: #196978;
}
.is-admin-center .notification-tone-approved .notification-type-icon {
  background: #edf8f1;
  color: #256447;
}
.is-admin-center .notification-tone-rejected .notification-type-icon {
  background: #fff0f2;
  color: #943b4c;
}
.is-admin-center .read-state {
  flex-shrink: 0;
}
.is-admin-center .unread-dot {
  position: absolute;
  left: 7px;
  top: 34px;
  width: 6px;
  height: 6px;
}
.is-admin-center .notification-message,
.is-admin-center .notification-meta,
.is-admin-center .notification-action {
  margin-left: 49px;
}
.is-admin-center .notification-action {
  justify-self: start;
  padding: 4px 0;
}
.is-admin-center .notification-meta time {
  font-variant-numeric: tabular-nums;
}
@media (max-width: 480px) {
  .is-admin-center .notification-heading {
    flex-wrap: wrap;
  }
  .is-admin-center .notification-heading strong {
    flex: 1;
  }
  .is-admin-center .notification-message,
  .is-admin-center .notification-meta,
  .is-admin-center .notification-action {
    margin-left: 0;
  }
  .is-admin-center .read-state {
    margin-left: 0;
  }
}
.notifications-list.is-compact {
  padding: 14px;
}
.is-compact .notification-items {
  gap: 10px;
}
.is-compact .notification-open {
  padding: 13px;
  gap: 7px;
}
.is-compact .notification-heading strong {
  font-size: 13px;
}
.is-compact .notification-message {
  font-size: 13px;
  line-height: 1.5;
}
.is-compact .notification-meta,
.is-compact .notification-action {
  font-size: 12px;
}
.is-compact .notification-type-icon {
  width: 24px;
  height: 24px;
}
.is-compact .admin-empty {
  padding: 24px 12px;
}
.notifications-list {
  padding: 24px;
}
.notification-controls,
.notification-pagination {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
}
.notification-controls {
  margin-bottom: 20px;
}
.notification-controls label {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 13px;
  color: var(--text-secondary);
}
.notification-controls select,
.notification-button {
  min-height: 40px;
  padding: 8px 14px;
  border: 1px solid #bfd0dc;
  border-radius: 10px;
  background: white;
  color: var(--blue-600);
  font: inherit;
  font-size: 13px;
}
.notification-button {
  font-weight: 600;
}
button:disabled {
  cursor: not-allowed;
  opacity: 0.6;
}
.notification-items {
  display: grid;
  gap: 12px;
  list-style: none;
  padding: 0;
  margin: 0;
}
.notification-item {
  border: 1px solid #d6e1e9;
  border-radius: 12px;
  background: #fff;
}
.notification-item.is-unread {
  background: #f4f8ff;
  border-color: #c8dcf2;
  box-shadow: inset 3px 0 #3981bc;
}
.notification-open {
  display: grid;
  gap: 8px;
  width: 100%;
  padding: 20px;
  text-align: left;
  color: var(--text-primary);
  background: transparent;
  border: 0;
  border-radius: 14px;
  font: inherit;
}
.notification-open:focus-visible,
.notification-button:focus-visible {
  outline: 3px solid #8ab6d6;
  outline-offset: 3px;
}
.notification-heading {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 9px;
}
.notification-heading strong {
  font-size: 15px;
  font-weight: 600;
  overflow-wrap: anywhere;
}
.is-unread .notification-heading strong {
  font-weight: 750;
}
.unread-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--blue-600);
  flex-shrink: 0;
}
.read-state {
  margin-left: auto;
  font-size: 11px;
  color: var(--text-secondary);
}
.notification-message {
  font-size: 13px;
  line-height: 1.6;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.notification-type-icon {
  display: inline-grid;
  place-items: center;
  width: 30px;
  height: 30px;
  border-radius: 9px;
  background: #edf4fc;
  color: #3779ad;
  flex-shrink: 0;
}
.notification-type-icon svg {
  width: 16px;
  height: 16px;
}
.notification-heading strong {
  font-size: 14px;
}
.notification-category {
  line-height: 1.5;
  padding: 3px 8px;
  border-radius: 5px;
  background: #f0f4f8;
  color: #5d7185;
  font-size: 12px;
}
.notification-meta {
  align-items: center;
  font-size: 11px;
}
.read-state {
  padding: 4px 8px;
  border-radius: 12px;
  background: #f1f5f9;
  font-size: 12px;
}
.is-unread .read-state {
  background: #e4efff;
  color: #2b639c;
}
.notification-open:hover {
  background: #f8fbff;
}
.notification-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 20px;
  color: var(--text-secondary);
  font-size: 12px;
  overflow-wrap: anywhere;
}
.notification-action {
  color: var(--blue-600);
  font-size: 12px;
  font-weight: 600;
}
.notification-error {
  color: #a43f52;
  font-size: 13px;
  line-height: 1.5;
}
.notification-loading {
  padding: 32px 0;
  color: var(--text-secondary);
  font-size: 14px;
}
.notification-pagination {
  margin-top: 22px;
  padding-top: 18px;
  border-top: 1px solid #d6e1e9;
  color: var(--text-secondary);
  font-size: 12px;
}
.notification-pagination > div {
  display: flex;
  gap: 8px;
}
@media (max-width: 640px) {
  .notifications-list {
    padding: 16px;
  }
  .notification-open {
    padding: 16px;
  }
  .notification-heading {
    align-items: flex-start;
  }
  .notification-pagination {
    align-items: flex-start;
    flex-direction: column;
  }
}
</style>
