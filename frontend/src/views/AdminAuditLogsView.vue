<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import AdminLayout from '@/components/admin/AdminLayout.vue'
import AdminIcon from '@/components/admin/AdminIcon.vue'
import { useAuthStore } from '@/stores/auth'
import { fetchAuditLogs } from '@/services/auditLogs'
import { formatDisplayName, formatLocalDateTime } from '@/services/displayFormatting'

const auth = useAuthStore()
const filters = reactive({ search: '', action: '', actor_type: '', from_date: '', to_date: '' })
const records = ref([]),
  actions = ref([]),
  meta = ref(null),
  loading = ref(false),
  error = ref('')
const hasFilters = computed(() => Object.values(filters).some(Boolean))
const dateError = computed(() =>
  filters.from_date && filters.to_date && filters.from_date > filters.to_date
    ? 'From date must be on or before To date.'
    : '',
)
const range = computed(() => {
  if (!meta.value) return 'Activity history'
  if (!meta.value.total) return '0 records'
  const start = (meta.value.current_page - 1) * meta.value.per_page + 1
  return `Showing ${start}–${Math.min(start + records.value.length - 1, meta.value.total)} of ${meta.value.total} records`
})
let sequence = 0,
  debounce,
  disposed = false,
  attemptedPage = 1
function reset() {
  ++sequence
  clearTimeout(debounce)
  records.value = []
  meta.value = null
  error.value = ''
}
async function load(page = 1) {
  clearTimeout(debounce)
  if (dateError.value || !auth.token || auth.user?.role !== 'admin') return
  const current = ++sequence,
    token = auth.token
  attemptedPage = page
  loading.value = true
  error.value = ''
  records.value = []
  try {
    const result = await fetchAuditLogs({ ...filters, page }, token)
    if (disposed || current !== sequence || token !== auth.token || auth.user?.role !== 'admin')
      return
    if (result.meta.current_page > result.meta.last_page) return await load(result.meta.last_page)
    records.value = result.data
    actions.value = result.actions
    meta.value = result.meta
  } catch (failure) {
    if (!disposed && current === sequence && token === auth.token) {
      error.value = failure.message || 'Unable to load audit activity. Please try again.'
      meta.value = null
    }
  } finally {
    if (current === sequence) loading.value = false
  }
}
function clearFilters() {
  Object.assign(filters, { search: '', action: '', actor_type: '', from_date: '', to_date: '' })
}
watch(
  () => ({ ...filters }),
  (next, previous) => {
    reset()
    loading.value = !dateError.value
    if (dateError.value) return
    if (next.search !== previous.search) debounce = setTimeout(() => load(), 300)
    else load()
  },
)
watch(
  () => [auth.token, auth.user?.role],
  () => {
    reset()
    actions.value = []
    loading.value = false
    load()
  },
  { immediate: true },
)
onBeforeUnmount(() => {
  disposed = true
  reset()
})
const actorTypes = {
  admin: 'Administrator',
  employee: 'Employee',
  system: 'System',
  guest: 'Unauthenticated visitor',
  unknown: 'Unavailable account',
}
const categoryIcons = {
  authentication: 'shield',
  success: 'approved',
  failure: 'rejected',
  submission: 'document',
  warning: 'pending',
  administration: 'audit',
}
</script>

<template>
  <AdminLayout title="Audit Logs" class="audit-page">
    <section class="admin-section-intro audit-intro">
      <p class="admin-eyebrow">ADMINISTRATOR WORKSPACE</p>
      <h2>Audit Logs</h2>
      <p>Review administrative actions and system activity.</p>
    </section>
    <section class="admin-surface audit-filters" aria-label="Filter audit logs">
      <form @submit.prevent="load()">
        <div class="audit-filter-grid">
          <div class="audit-field audit-search">
            <label for="audit-search">Search</label
            ><input
              id="audit-search"
              v-model="filters.search"
              type="search"
              maxlength="100"
              placeholder="Search actor, email, employee no. or tracking ID"
            />
          </div>
          <div class="audit-field">
            <label for="audit-action">Event / Action</label
            ><select id="audit-action" v-model="filters.action">
              <option value="">All events</option>
              <option v-for="action in actions" :key="action.value" :value="action.value">
                {{ action.label }}
              </option>
            </select>
          </div>
          <div class="audit-field">
            <label for="audit-actor">Actor Type</label
            ><select id="audit-actor" v-model="filters.actor_type">
              <option value="">All actors</option>
              <option value="admin">Administrator</option>
              <option value="employee">Employee</option>
              <option value="system">System</option>
              <option value="guest">Unauthenticated visitor</option>
            </select>
          </div>
          <div class="audit-field">
            <label for="audit-from">From Date</label
            ><input
              id="audit-from"
              v-model="filters.from_date"
              type="date"
              :max="filters.to_date || undefined"
              :aria-invalid="Boolean(dateError)"
              :aria-describedby="dateError ? 'audit-date-error' : undefined"
            />
          </div>
          <div class="audit-field">
            <label for="audit-to">To Date</label
            ><input
              id="audit-to"
              v-model="filters.to_date"
              type="date"
              :min="filters.from_date || undefined"
              :aria-invalid="Boolean(dateError)"
              :aria-describedby="dateError ? 'audit-date-error' : undefined"
            />
          </div>
        </div>
        <div class="audit-filter-footer">
          <p v-if="dateError" id="audit-date-error" class="audit-date-error" role="alert">
            {{ dateError }}
          </p>
          <p v-else>Search the complete activity history. Dates use your local timezone.</p>
          <button type="button" :disabled="!hasFilters" @click="clearFilters">Clear Filters</button>
        </div>
      </form>
    </section>
    <section
      class="admin-surface audit-history"
      aria-labelledby="audit-history-title"
      :aria-busy="loading"
    >
      <header class="audit-heading">
        <div>
          <h2 id="audit-history-title">Activity History</h2>
          <p>Security and administrative events</p>
        </div>
        <span class="audit-readonly"><AdminIcon name="shield" />Read-only history</span>
      </header>
      <div v-if="dateError" class="audit-state">
        <AdminIcon name="pending" />
        <h3>Check the date range</h3>
        <p>Choose a From Date on or before the To Date.</p>
      </div>
      <div v-else-if="loading" class="audit-state" role="status">
        <AdminIcon name="audit" />
        <h3>Loading audit activity…</h3>
        <p>Retrieving the latest matching records.</p>
      </div>
      <div v-else-if="error" class="audit-state" role="alert">
        <AdminIcon name="audit" />
        <h3>Unable to load audit activity</h3>
        <p>{{ error }}</p>
        <button class="admin-primary-button" type="button" @click="load(attemptedPage)">
          Retry
        </button>
      </div>
      <div v-else-if="!records.length" class="audit-state">
        <span class="audit-empty-icon"><AdminIcon name="audit" /></span>
        <h3>{{ hasFilters ? 'No matching audit activity' : 'No audit activity recorded yet' }}</h3>
        <p>
          {{
            hasFilters
              ? 'Try adjusting your filters or search.'
              : 'Security and administrative activity will appear here as the system is used.'
          }}
        </p>
      </div>
      <div
        v-else
        class="audit-table-scroll"
        role="region"
        aria-label="Audit activity table"
        tabindex="0"
      >
        <table class="audit-table">
          <caption class="admin-sr-only">
            Read-only security and administrative activity, newest first
          </caption>
          <thead>
            <tr>
              <th scope="col">Date &amp; Time</th>
              <th scope="col">Event</th>
              <th scope="col">Actor</th>
              <th scope="col">Resource</th>
              <th scope="col">Details</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="record in records" :key="record.id">
              <td class="audit-date">
                <time :datetime="record.created_at || undefined">{{
                  formatLocalDateTime(record.created_at)
                }}</time>
              </td>
              <td>
                <span class="audit-event" :class="'event-' + record.category"
                  ><AdminIcon :name="categoryIcons[record.category] || 'audit'" />{{
                    record.event
                  }}</span
                >
              </td>
              <td class="audit-actor">
                <strong>{{
                  record.actor.type === 'employee'
                    ? formatDisplayName(record.actor.name)
                    : record.actor.name
                }}</strong
                ><span v-if="record.actor.email">{{ record.actor.email }}</span
                ><span v-if="record.actor.employee_number"
                  >Employee No. {{ record.actor.employee_number }}</span
                ><small>{{ actorTypes[record.actor.type] || 'Account' }}</small>
              </td>
              <td class="audit-resource">
                <strong>{{ record.resource }}</strong
                ><span v-if="record.resource !== record.resource_type">{{
                  record.resource_type
                }}</span>
              </td>
              <td class="audit-description">
                {{ record.description
                }}<small v-if="record.ip_address">IP {{ record.ip_address }}</small>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <footer class="audit-pagination">
        <p aria-live="polite">{{ loading ? 'Loading records…' : range }}</p>
        <nav aria-label="Audit log pagination">
          <button
            type="button"
            :disabled="loading || Boolean(dateError) || !meta || meta.current_page <= 1"
            @click="load(meta.current_page - 1)"
          >
            Previous</button
          ><span>Page {{ meta?.current_page || '—' }} of {{ meta?.last_page || '—' }}</span
          ><button
            type="button"
            :disabled="
              loading || Boolean(dateError) || !meta || meta.current_page >= meta.last_page
            "
            @click="load(meta.current_page + 1)"
          >
            Next
          </button>
        </nav>
      </footer>
    </section>
  </AdminLayout>
</template>

<style scoped>
:global(#app .audit-page) {
  --page-background: #f4f8fc;
}
.audit-intro h2 {
  margin: 8px 0 10px;
  font-size: clamp(30px, 2.7vw, 40px);
  font-weight: 700;
  line-height: 1.2;
}
.audit-intro .admin-eyebrow {
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.08em;
}
.audit-filters,
.audit-history {
  background: #fff;
  border: 1px solid #d9e2ec;
  border-radius: 15px;
  box-shadow: 0 4px 14px rgba(15, 23, 42, 0.04);
}
.audit-filters {
  padding: 22px 24px;
  margin-bottom: 24px;
}
.audit-filter-grid {
  display: grid;
  grid-template-columns: minmax(260px, 2fr) minmax(170px, 1.2fr) minmax(150px, 1fr) repeat(
      2,
      minmax(135px, 1fr)
    );
  gap: 16px;
}
.audit-field {
  min-width: 0;
}
.audit-field label {
  display: block;
  margin-bottom: 8px;
  font-size: 14px;
  font-weight: 600;
  color: #102a43;
}
:global(#app .audit-page .audit-field input),
:global(#app .audit-page .audit-field select) {
  width: 100%;
  min-width: 0;
  height: 52px;
  min-height: 52px;
  padding: 0 12px;
  border: 1px solid #b8cad9;
  border-radius: 11px;
}
:global(#app .audit-page .audit-field input:focus-visible),
:global(#app .audit-page .audit-field select:focus-visible) {
  outline: 3px solid rgba(2, 132, 199, 0.12);
  outline-offset: 2px;
  border-color: #0284c7;
}
.audit-field input::placeholder {
  font-size: 13px;
  color: #62788b;
}
.audit-filter-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  margin-top: 14px;
}
.audit-filter-footer p {
  margin: 0;
  color: #526d82;
  font-size: 13px;
  line-height: 1.6;
}
.audit-filter-footer .audit-date-error {
  color: #943b4c;
}
.audit-filter-footer button,
.audit-pagination button {
  min-height: 40px;
  padding: 8px 14px;
  border: 1px solid #bfd6e6;
  border-radius: 9px;
  background: #f8fbfe;
  color: #0369a1;
  font-size: 13px;
  font-weight: 600;
}
.audit-filter-footer button:hover:not(:disabled),
.audit-pagination button:hover:not(:disabled) {
  background: #eaf6fc;
  border-color: #7cc4e8;
}
.audit-filter-footer button:disabled,
.audit-pagination button:disabled {
  background: #f1f5f9;
  color: #64748b;
  border-color: #d9e2ec;
  opacity: 1;
  cursor: not-allowed;
}
.audit-heading {
  padding: 20px 24px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 14px;
  background: #eaf4fa;
  border-bottom: 1px solid #d9e2ec;
}
.audit-heading h2 {
  margin: 0;
  padding-left: 12px;
  border-left: 3px solid #2588b0;
  font-size: 21px;
  font-weight: 700;
  color: #102a43;
}
.audit-heading p {
  margin: 7px 0 0;
  color: #526d82;
  font-size: 13px;
}
.audit-readonly {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  color: #526d82;
}
.audit-readonly svg {
  width: 16px;
  height: 16px;
}
.audit-state {
  display: flex;
  align-items: center;
  justify-content: center;
  flex-direction: column;
  padding: 40px 24px;
  text-align: center;
  min-height: 230px;
}
.audit-state > svg {
  color: #146f99;
  margin-bottom: 12px;
}
.audit-empty-icon {
  display: grid;
  place-items: center;
  width: 44px;
  height: 44px;
  border-radius: 12px;
  background: #eaf6fc;
  color: #146f99;
  margin-bottom: 14px;
}
.audit-state h3 {
  margin: 0;
  font-size: 17px;
  color: #102a43;
}
.audit-state p {
  margin: 8px 0 0;
  max-width: 55ch;
  font-size: 14px;
  color: #526d82;
  line-height: 1.6;
}
.audit-state button {
  margin-top: 18px;
}
.audit-table-scroll {
  overflow-x: auto;
}
.audit-table-scroll:focus-visible {
  outline-offset: -3px;
}
.audit-table {
  width: 100%;
  min-width: 890px;
  border-collapse: collapse;
  text-align: left;
}
.audit-table th {
  padding: 15px 18px;
  font-size: 13px;
  font-weight: 700;
  background: #ddebf4;
  color: #234b64;
  border-bottom: 1px solid #c9d8e6;
}
.audit-table td {
  padding: 18px;
  font-size: 14px;
  line-height: 1.6;
  vertical-align: top;
  border-bottom: 1px solid #e5edf3;
  color: #102a43;
}
.audit-table tr:last-child td {
  border-bottom: 0;
}
.audit-table tbody tr:hover {
  background: #f8fbfe;
}
.audit-date {
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}
.audit-event {
  display: inline-flex;
  align-items: flex-start;
  gap: 6px;
  padding: 5px 9px;
  border-radius: 9px;
  font-size: 12px;
  font-weight: 600;
  background: #edf3f8;
  color: #3d5a70;
  line-height: 1.5;
}
.audit-event svg {
  width: 15px;
  height: 15px;
  margin-top: 1px;
}
.event-authentication {
  background: #eaf3fc;
  color: #245d86;
}
.event-success {
  background: #edf8f1;
  color: #256447;
}
.event-failure {
  background: #fff0f2;
  color: #943b4c;
}
.event-submission {
  background: #eaf7fa;
  color: #196978;
}
.event-warning {
  background: #fff6e4;
  color: #845e19;
}
.audit-actor {
  min-width: 170px;
  max-width: 240px;
  overflow-wrap: anywhere;
}
.audit-actor strong,
.audit-resource strong {
  display: block;
  font-weight: 600;
}
.audit-actor span,
.audit-resource span,
.audit-description small {
  display: block;
  color: #526d82;
  font-size: 12px;
  margin-top: 3px;
}
.audit-actor small {
  display: block;
  color: #62788b;
  font-size: 12px;
  margin-top: 5px;
}
.audit-resource {
  min-width: 140px;
  overflow-wrap: anywhere;
}
.audit-description {
  min-width: 180px;
  max-width: 320px;
}
.audit-pagination {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 14px;
  padding: 14px 20px;
  border-top: 1px solid #d9e2ec;
}
.audit-pagination p {
  margin: 0;
  font-size: 13px;
  color: #526d82;
}
.audit-pagination nav {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  font-size: 13px;
  color: #526d82;
}
@media (max-width: 1280px) {
  .audit-filter-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .audit-search {
    grid-column: span 2;
  }
}
@media (max-width: 700px) {
  .audit-filter-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .audit-search {
    grid-column: auto;
  }
  .audit-filters {
    padding: 20px;
  }
  .audit-heading {
    padding: 18px 20px;
  }
  .audit-pagination {
    padding: 12px 16px;
  }
}
</style>
