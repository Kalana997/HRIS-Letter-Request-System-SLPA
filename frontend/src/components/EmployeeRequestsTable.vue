<script setup>
import { computed, onMounted, onBeforeUnmount, ref, watch } from 'vue'
import AdminIcon from '@/components/admin/AdminIcon.vue'
import ApprovedLetterDocuments from '@/components/ApprovedLetterDocuments.vue'
import { getMyLetterRequests } from '@/services/employeeLetterRequests'
import { finalDocuments } from '@/services/letterDocuments'

const props = defineProps({ recent: Boolean, rows: { type: Array, default: null }, summaryLoading: Boolean, summaryError: String })
const emit = defineEmits(['retry'])
const storedRequests = ref([]), meta = ref(null), storedLoading = ref(true), storedError = ref(''), status = ref('')
const requests = computed(() => props.rows ?? storedRequests.value)
const loading = computed(() => props.rows !== null ? props.summaryLoading : storedLoading.value)
const error = computed(() => props.rows !== null ? props.summaryError : storedError.value)
const statusNames = { pending: 'Pending', approved: 'Approved', rejected: 'Rejected' }
let sequence = 0, attemptedPage = 1
async function load(page = 1) {
  if (props.rows !== null) return
  const current = ++sequence
  attemptedPage = page
  storedLoading.value = true
  storedError.value = ''
  try {
    const result = await getMyLetterRequests({ status: status.value, page, per_page: props.recent ? 5 : 10 })
    if (current !== sequence) return
    storedRequests.value = result.data
    meta.value = result.meta
  } catch (failure) {
    if (current === sequence) {
      storedError.value = failure instanceof Error ? failure.message : 'Please try again.'
      meta.value = null
    }
  } finally {
    if (current === sequence) storedLoading.value = false
  }
}
function letterNames(letters) {
  return letters.map(letter => typeof letter === 'string' ? letter : letter?.template_name || letter?.letter_type)
    .filter(label => typeof label === 'string' && label.trim()).join(', ') || '—'
}
function dateLabel(value) {
  if (!value) return '—'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? '—' : date.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' })
}
watch(status, () => load())
onMounted(() => load())
onBeforeUnmount(() => { ++sequence })
</script>

<template>
  <div class="employee-requests" :aria-busy="loading">
    <div v-if="!recent" class="request-controls">
      <label>Status <select v-model="status"><option value="">All Statuses</option><option value="pending">Pending</option><option value="approved">Approved</option><option value="rejected">Rejected</option></select></label>
    </div>
    <div v-if="error && !loading" class="admin-empty" role="alert">
      <span class="admin-empty-icon"><AdminIcon name="document" /></span>
      <h3>Unable to load your letter requests.</h3><p>{{ error }}</p>
      <button class="admin-primary-button" type="button" @click="props.rows !== null ? emit('retry') : load(attemptedPage)">Retry</button>
    </div>
    <div v-else class="admin-table-scroll" tabindex="0" role="region" :aria-label="recent ? 'My recent requests' : 'My letter requests'">
      <table class="admin-request-table" :class="{ 'is-empty': !loading && !requests.length }">
        <caption class="admin-sr-only">{{ recent ? 'My recent letter requests' : 'My submitted letter requests' }}</caption>
        <thead><tr><th v-for="label in ['Tracking ID', 'Letter Type', 'Submitted Date', 'Status', 'Action']" :key="label" scope="col">{{ label }}</th></tr></thead>
        <tbody>
          <template v-if="loading"><tr v-for="row in 3" :key="row" class="skeleton-row" aria-hidden="true"><td v-for="column in 5" :key="column"><span class="skeleton"></span></td></tr></template>
          <tr v-else-if="!requests.length"><td colspan="5"><div class="admin-empty"><span class="admin-empty-icon"><AdminIcon name="document" /></span><h3>{{ status ? 'No matching letter requests.' : 'No letter requests yet.' }}</h3><p>{{ status ? 'No submitted requests match the selected status.' : 'Your submitted letter requests will appear here.' }}</p><RouterLink class="admin-primary-button" to="/employee/requests/new">Request New Letter</RouterLink></div></td></tr>
          <template v-else><tr v-for="request in requests" :key="request.id" class="request-row">
            <td><strong class="admin-tracking-id">{{ request.tracking_id }}</strong></td><td>{{ letterNames(request.requested_letters) }}</td><td>{{ dateLabel(request.submitted_at) }}</td>
            <td><span class="request-status" :class="'status-' + request.status">{{ statusNames[request.status] }}</span></td>
            <td><ApprovedLetterDocuments v-if="request.status === 'approved' && finalDocuments(request.documents).length" :request-id="request.id" :tracking-id="request.tracking_id" :documents="request.documents" actor="employee" /><details v-else-if="request.status === 'rejected' && typeof request.rejection_reason === 'string' && request.rejection_reason.trim()"><summary>View Rejection Reason</summary><p class="rejection-reason">{{ request.rejection_reason }}</p></details><span v-else>—</span></td>
          </tr></template>
        </tbody>
      </table>
    </div>
    <p v-if="loading" class="admin-sr-only" role="status">Loading your letter requests.</p>
    <footer v-if="!recent && meta && !loading && !error" class="request-pagination">
      <p>{{ meta.total }} letter requests</p>
      <nav aria-label="My Requests pagination"><button type="button" :disabled="meta.current_page <= 1" @click="load(meta.current_page - 1)">Previous</button><span aria-live="polite">Page {{ meta.current_page }} of {{ meta.last_page }}</span><button type="button" :disabled="meta.current_page >= meta.last_page" @click="load(meta.current_page + 1)">Next</button></nav>
    </footer>
  </div>
</template>

<style scoped>
.request-controls,.request-pagination { display:flex; align-items:center; justify-content:space-between; gap:16px; padding:20px 24px; font-size:13px; }
.request-controls select,.request-pagination button { padding:10px 14px; margin-left:10px; border:1px solid #bfd0dc; border-radius:10px; background:white; color:var(--text-primary); font:inherit; }
.request-controls label { color: #36566d; font-weight: 600; }
.admin-request-table { width: 100%; }
.admin-request-table th:last-child { width: 490px; }
.employee-requests .admin-request-table th { padding-inline: 16px; }
.request-pagination nav { display:flex; align-items:center; gap:12px; }
.request-pagination button { margin:0; cursor:pointer; }
.request-pagination button:disabled { opacity:.5; cursor:default; }
.request-row td,.skeleton-row td { padding:14px 16px; border-bottom:1px solid #dbe5ed; font-size:13px; vertical-align:top; }
.request-status { display:inline-flex; padding:6px 12px; border-radius:999px; font-size:12px; font-weight:700; white-space:nowrap; }
.status-pending { color:#926417; background:#fff1cd; border:1px solid #ead099; }
.status-approved { color:#23734d; background:#ddf3e6; border:1px solid #aad8bc; }
.status-rejected { color:#a13939; background:#fbe4e4; border:1px solid #e7b4b4; }
summary { cursor:pointer; color:#1769aa; }
.rejection-reason { white-space:pre-wrap; overflow-wrap:anywhere; max-width:320px; line-height:1.5; }
.skeleton { display:block; height:14px; border-radius:6px; background:#dce7ee; animation:pulse 1s ease-in-out infinite alternate; }
@keyframes pulse { to { opacity:.4; } }
@media(prefers-reduced-motion:reduce) { .skeleton { animation:none; } }
@media(max-width:640px) { .request-pagination { flex-direction:column; } .request-pagination nav { gap:8px; } }
</style>
