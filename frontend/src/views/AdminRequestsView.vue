<script setup>
import { reactive, ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import AdminLayout from '@/components/admin/AdminLayout.vue'
import RequestQueueTable from '@/components/admin/RequestQueueTable.vue'
import { useAuthStore } from '@/stores/auth'
import { fetchLetterRequests } from '@/services/letterRequests'

const auth = useAuthStore()
const filters = reactive({ search: '', status: '', letterType: '', from: '', to: '' })
const requests = ref([]),
  loading = ref(false),
  error = ref(''),
  pagination = ref(null),
  letterTypes = ref([])
const dateError = computed(() =>
  filters.from && filters.to && filters.from > filters.to
    ? 'From date must be on or before To date.'
    : '',
)
const hasFilters = computed(() => Object.values(filters).some(Boolean))
let sequence = 0,
  debounce
async function loadRequests(page = 1) {
  clearTimeout(debounce)
  if (dateError.value) return
  const current = ++sequence
  loading.value = true
  error.value = ''
  try {
    const result = await fetchLetterRequests({ ...filters, page, perPage: 10 }, auth.token)
    if (current !== sequence) return
    requests.value = result.requests
    pagination.value = result.pagination ?? null
    const knownTypes = new Map(letterTypes.value.map((type) => [type.id, type]))
    result.letterTypes.forEach((type) => knownTypes.set(type.id, type))
    letterTypes.value = [...knownTypes.values()]
  } catch (failure) {
    if (current === sequence)
      error.value =
        failure instanceof Error ? failure.message : 'Unable to load requests. Please try again.'
  } finally {
    if (current === sequence) loading.value = false
  }
}
function clearFilters() {
  Object.assign(filters, { search: '', status: '', letterType: '', from: '', to: '' })
}
watch(
  () => ({ ...filters }),
  (next, previous) => {
    ++sequence
    requests.value = []
    pagination.value = null
    error.value = ''
    loading.value = !dateError.value
    clearTimeout(debounce)
    if (dateError.value) return
    if (next.search !== previous.search) debounce = setTimeout(() => loadRequests(), 300)
    else loadRequests()
  },
)
onMounted(() => loadRequests())
onBeforeUnmount(() => {
  ++sequence
  clearTimeout(debounce)
})
</script>
<template>
  <AdminLayout title="Letter Requests" class="letter-requests-page">
    <section class="admin-section-intro">
      <p class="admin-eyebrow">ADMINISTRATOR WORKSPACE</p>
      <h2>Letter Requests</h2>
      <p>Review and manage employee letter requests.</p>
    </section>
    <section class="admin-surface request-filters" aria-label="Filter letter requests">
      <form @submit.prevent="loadRequests()">
        <div class="request-filter-grid">
          <div class="request-filter search-filter">
            <label for="request-search">Search</label
            ><input
              id="request-search"
              v-model="filters.search"
              type="search"
              placeholder="Search tracking ID, employee, or number"
            />
          </div>
          <div class="request-filter">
            <label for="request-status">Status</label
            ><select id="request-status" v-model="filters.status">
              <option value="">All Statuses</option>
              <option value="pending">Pending</option>
              <option value="approved">Approved</option>
              <option value="rejected">Rejected</option>
            </select>
          </div>
          <div class="request-filter">
            <label for="request-type">Letter Type</label
            ><select id="request-type" v-model="filters.letterType">
              <option value="">All Letter Types</option>
              <option v-for="type in letterTypes" :key="type.id" :value="type.id">
                {{ type.label }}
              </option>
            </select>
          </div>
          <div class="request-filter">
            <label for="request-from">From Date</label
            ><input
              id="request-from"
              v-model="filters.from"
              type="date"
              :max="filters.to || undefined"
              :aria-invalid="Boolean(dateError)"
              :aria-describedby="dateError ? 'request-date-error' : undefined"
            />
          </div>
          <div class="request-filter">
            <label for="request-to">To Date</label
            ><input
              id="request-to"
              v-model="filters.to"
              type="date"
              :min="filters.from || undefined"
              :aria-invalid="Boolean(dateError)"
              :aria-describedby="dateError ? 'request-date-error' : undefined"
            />
          </div>
        </div>
        <div class="request-filter-footer">
          <p v-if="dateError" id="request-date-error" class="request-date-error" role="alert">
            {{ dateError }}
          </p>
          <p v-else>Use the filters to search and review employee letter requests.</p>
          <button type="button" class="request-clear" :disabled="!hasFilters" @click="clearFilters">
            Clear Filters
          </button>
        </div>
      </form>
    </section>
    <RequestQueueTable
      :requests="requests"
      :loading="loading"
      :error="error"
      :pagination="pagination"
      @retry="loadRequests()"
      @page="loadRequests"
    />
  </AdminLayout>
</template>
<style scoped>
:deep(.admin-topbar) {
  border-bottom: 1px solid #bcd0de;
  box-shadow: 0 3px 10px rgba(18, 52, 80, 0.06);
}
:deep(.admin-topbar p) {
  font-size: 14.5px;
  font-weight: 450;
  line-height: 1.4;
}
:deep(.admin-session strong) {
  font-size: 14.5px;
  font-weight: 700;
}
.admin-section-intro .admin-eyebrow {
  color: #3e769d;
  text-transform: uppercase;
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.08em;
  margin: 0 0 8px;
}
.admin-section-intro h2 {
  font-size: clamp(36px, 2.7vw, 40px);
  font-weight: 700;
  line-height: 1.15;
  letter-spacing: -0.025em;
}
.admin-section-intro p:not(.admin-eyebrow) {
  font-size: 16px;
  font-weight: 450;
  line-height: 1.5;
}
.request-filters {
  padding: 22px 24px;
  margin-bottom: 24px;
  background: #ffffff;
  border: 1px solid #c9d8e6;
  border-radius: 16px;
  box-shadow: 0 4px 14px rgba(15, 23, 42, 0.04);
}
.request-filter-grid {
  display: grid;
  grid-template-columns: minmax(310px, 2.6fr) repeat(2, minmax(130px, 1fr)) repeat(
      2,
      minmax(135px, 1fr)
    );
  gap: 16px;
}
.request-filter {
  min-width: 0;
}
.request-filter label {
  display: block;
  color: var(--text-primary);
  font-size: 13px;
  font-weight: 700;
  line-height: 1.25;
  margin-bottom: 9px;
}
.request-filter input,
.request-filter select {
  width: 100%;
  min-width: 0;
  min-height: 50px;
  padding: 0 14px;
  border: 1px solid #bfd0dc;
  border-radius: 12px;
  background: #ffffff;
  color: var(--text-primary);
  font: inherit;
  font-size: 14px;
  font-weight: 450;
  box-shadow: 0 2px 5px rgba(24, 50, 69, 0.025);
  outline-offset: 2px;
}
.request-filter input::placeholder {
  font-size: 13.5px;
  color: #7a8d9d;
}
.request-filter input:focus,
.request-filter select:focus {
  border-color: #5f95b9;
  box-shadow: 0 0 0 3px rgba(23, 105, 170, 0.12);
  outline: none;
}
.request-filter-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 18px;
  margin-top: 14px;
}
.request-filter-footer p {
  font-size: 13px;
  font-weight: 450;
  line-height: 1.4;
  color: var(--text-secondary);
  margin: 0;
}
.request-filter-footer .request-date-error {
  color: #a43f52;
}
.request-clear {
  min-height: 42px;
  padding: 0 16px;
  border: 1px solid #bfd6e6;
  border-radius: 10px;
  background: #f8fbfe;
  color: #0369a1;
  font-size: 13px;
  font-weight: 600;
  white-space: nowrap;
}
.request-clear:hover:not(:disabled) {
  background: #eaf6fc;
  border-color: #7cc4e8;
  color: #075985;
}
.request-clear:disabled {
  opacity: 0.5;
  cursor: default;
}
@media (max-width: 1400px) {
  .request-filter-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .search-filter {
    grid-column: span 2;
  }
}
@media (max-width: 1280px) {
  .admin-section-intro h2 {
    font-size: 36px;
  }
}
@media (max-width: 640px) {
  .admin-section-intro h2 {
    font-size: 30px;
  }
}
@media (max-width: 700px) {
  .request-filters {
    padding: 20px;
  }
  .request-filter-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .request-filter-footer {
    align-items: flex-start;
  }
}
@media (max-width: 380px) {
  .request-filter-grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .search-filter {
    grid-column: auto;
  }
  .request-filter-footer {
    flex-direction: column;
  }
}
:global(#app .letter-requests-page) {
  --page-background: #f4f8fc;
}
:global(#app .letter-requests-page .request-filter label) {
  font-size: 14px;
  font-weight: 600;
}
:global(#app .letter-requests-page .request-filter input),
:global(#app .letter-requests-page .request-filter select) {
  height: 52px;
  min-height: 52px;
  border: 1px solid #b8cad9;
  border-radius: 11px;
  padding: 0 12px;
  box-shadow: none;
}
:global(#app .letter-requests-page .request-filter input:focus),
:global(#app .letter-requests-page .request-filter select:focus) {
  border-color: #0284c7;
  box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.1);
  outline: 2px solid transparent;
  outline-offset: 2px;
}
:global(#app .letter-requests-page .request-filter input[aria-invalid='true']) {
  border-color: #a43f52;
}
</style>
