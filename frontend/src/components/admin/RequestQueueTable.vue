<script setup>
import AdminIcon from './AdminIcon.vue'
import { formatDisplayName, formatLocalDateTime } from '@/services/displayFormatting'
defineProps({
  requests: { type: Array, default: () => [] },
  loading: Boolean,
  error: { type: String, default: '' },
  pagination: { type: Object, default: null },
})
defineEmits(['retry', 'page'])
const columns = [
  'Tracking ID',
  'Employee',
  'Employee No.',
  'Letter Type',
  'Submitted Date',
  'Status',
  'Action',
]
const statusNames = { pending: 'Pending', approved: 'Approved', rejected: 'Rejected' }
</script>
<template>
  <section
    class="admin-surface request-queue"
    aria-labelledby="request-queue-title"
    :aria-busy="loading"
  >
    <div class="admin-section-heading">
      <div>
        <h2 id="request-queue-title">Request Queue</h2>
        <p>Employee letter requests and review status</p>
      </div>
      <span class="queue-data-note">{{
        loading
          ? 'Loading requests'
          : pagination
            ? `${pagination.total} request${pagination.total === 1 ? '' : 's'}`
            : 'Letter requests'
      }}</span>
    </div>
    <div v-if="error && !loading" class="queue-error" role="alert">
      <span class="admin-empty-icon"><AdminIcon name="document" /></span>
      <h3>Unable to load letter requests.</h3>
      <p>{{ error }}</p>
      <button class="admin-primary-button" type="button" @click="$emit('retry')">Retry</button>
    </div>
    <div
      v-else
      class="admin-table-scroll"
      role="region"
      aria-label="Letter request queue"
      tabindex="0"
    >
      <table class="admin-request-table queue-table">
        <caption class="admin-sr-only">
          Employee letter requests awaiting administrator review
        </caption>
        <thead>
          <tr>
            <th v-for="column in columns" :key="column" scope="col">{{ column }}</th>
          </tr>
        </thead>
        <tbody>
          <template v-if="loading"
            ><tr v-for="row in 4" :key="row" aria-hidden="true" class="queue-skeleton-row">
              <td v-for="column in columns" :key="column">
                <span class="queue-skeleton"></span>
              </td></tr
          ></template>
          <tr v-else-if="!requests.length">
            <td :colspan="columns.length">
              <div class="admin-empty queue-empty">
                <span class="admin-empty-icon"><AdminIcon name="document" /></span>
                <h3>No letter requests found</h3>
                <p>Try adjusting your filters or search.</p>
              </div>
            </td>
          </tr>
          <tr
            v-for="request in loading ? [] : requests"
            v-else
            :key="request.id"
            class="queue-record"
          >
            <td class="queue-tracking">{{ request.trackingId }}</td>
            <td>{{ formatDisplayName(request.employeeName) }}</td>
            <td>{{ request.employeeNumber }}</td>
            <td>{{ request.letterType }}</td>
            <td class="queue-submitted">
              <time
                :datetime="
                  formatLocalDateTime(request.submittedDate) === '—'
                    ? undefined
                    : request.submittedDate
                "
                >{{ formatLocalDateTime(request.submittedDate) }}</time
              >
            </td>
            <td>
              <span class="queue-status" :class="'status-' + request.status">{{
                statusNames[request.status] || request.status
              }}</span>
            </td>
            <td>
              <RouterLink
                v-if="request.id != null && String(request.id).trim() !== ''"
                class="admin-text-link"
                :to="'/admin/requests/' + encodeURIComponent(request.id)"
                >View Request <AdminIcon name="arrow" /></RouterLink
              ><span v-else>—</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-if="loading" class="admin-sr-only" role="status">Loading letter requests.</p>
    <footer class="queue-pagination">
      <p>
        {{
          pagination
            ? pagination.total + ' letter request' + (pagination.total === 1 ? '' : 's')
            : 'Pagination is available after requests load.'
        }}
      </p>
      <nav aria-label="Request queue pagination">
        <button
          type="button"
          :disabled="loading || !pagination?.hasPrevious"
          @click="$emit('page', pagination.page - 1)"
        >
          Previous</button
        ><span aria-live="polite">{{
          pagination?.page ? 'Page ' + pagination.page + ' of ' + pagination.lastPage : 'Page —'
        }}</span
        ><button
          type="button"
          :disabled="loading || !pagination?.hasNext"
          @click="$emit('page', pagination.page + 1)"
        >
          Next
        </button>
      </nav>
    </footer>
  </section>
</template>
<style scoped>
.request-queue {
  background: #ffffff;
  border: 1px solid #c9d8e6;
  border-radius: 16px;
  box-shadow: 0 4px 14px rgba(15, 23, 42, 0.04);
}
.request-queue .admin-section-heading {
  background: #eaf4fa;
  padding: 20px 24px;
  border-bottom: 1px solid #b9cedb;
}
.request-queue .admin-section-heading h2 {
  font-size: 22px;
  font-weight: 700;
  line-height: 1.25;
}
.request-queue .admin-section-heading p {
  font-size: 13.5px;
  font-weight: 400;
  line-height: 1.4;
}
.queue-data-note {
  color: #587487;
  font-size: 12px;
  font-weight: 600;
  white-space: nowrap;
  padding: 5px 10px;
  border: 1px solid #c9d8e6;
  border-radius: 999px;
  background: #f8fbfe;
}
.queue-table {
  min-width: 850px;
  background: #f3f7fa;
  font-variant-numeric: tabular-nums;
  font-feature-settings: 'tnum' 1;
}
.queue-table th {
  background: #cedfea;
  border-bottom: 1px solid #afc5d4;
  padding: 16px 22px;
  font-size: 12.5px;
  font-weight: 700;
  line-height: 1.25;
  color: #466175;
}
.queue-empty {
  width: 100cqi;
  min-height: 0;
  padding: 28px 20px 32px;
  background: #ffffff;
}
.queue-empty .admin-empty-icon {
  width: 52px;
  height: 52px;
  background: #dcebf4;
  border: 1px solid #bfd6e4;
  border-radius: 13px;
  color: #3479a3;
}
.queue-empty h3 {
  font-size: 15px;
  font-weight: 650;
  line-height: 1.35;
  color: #29465a;
}
.queue-empty p {
  max-width: 390px;
  font-size: 12.5px;
  font-weight: 400;
  line-height: 1.4;
  color: #6f8494;
}
.queue-record td,
.queue-skeleton-row td {
  padding: 18px;
  border-bottom: 1px solid #d7e2ea;
  background: #ffffff;
  font-size: 13.5px;
  font-weight: 450;
  color: var(--text-primary);
  vertical-align: middle;
  line-height: 1.6;
  transition: background 150ms ease;
}
.queue-record:hover td {
  background: #f8fbfe;
}
.queue-record .admin-text-link {
  font-size: 13px;
  font-weight: 600;
  padding: 8px 10px;
  border-radius: 8px;
  color: #0369a1;
  white-space: nowrap;
  transition:
    background 150ms ease,
    color 150ms ease;
}
.queue-record .admin-text-link:hover {
  background: #eaf6fc;
  color: #075985;
}
.queue-record .admin-text-link svg {
  transition: transform 150ms ease;
}
.queue-record .admin-text-link:hover svg {
  transform: translateX(2px);
}
.queue-submitted {
  white-space: nowrap;
}
.queue-record .queue-tracking {
  font-weight: 500;
  color: #234b64;
  font-family: Consolas, 'Courier New', monospace;
}
.queue-tracking {
  color: var(--blue-600);
  font-weight: 600;
}
.queue-status {
  display: inline-block;
  padding: 5px 10px;
  border-radius: 20px;
  background: var(--surface-soft);
  font-size: 12px;
  font-weight: 600;
}
.status-pending {
  color: #876014;
  background: #fcf3df;
}
.status-approved {
  color: #20765b;
  background: #eaf7ef;
}
.status-rejected {
  color: #a43f52;
  background: #fceef0;
}
.queue-skeleton {
  display: block;
  width: 80%;
  height: 12px;
  border-radius: 5px;
  background: #eaf0f7;
}
.queue-error {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 44px 24px;
  text-align: center;
  border-top: 1px solid var(--border);
}
.queue-error h3 {
  margin: 0 0 10px;
  font-size: 16px;
}
.queue-error p {
  max-width: 440px;
  margin: 0 0 20px;
  font-size: 13px;
  color: var(--text-secondary);
  line-height: 1.6;
  overflow-wrap: anywhere;
}
.queue-pagination {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 20px;
  padding: 12px 20px;
  border-top: 1px solid var(--border);
}
.queue-pagination p {
  margin: 0;
  font-size: 13px;
  color: var(--text-secondary);
  line-height: 1.6;
}
.queue-pagination nav {
  display: flex;
  align-items: center;
  gap: 10px;
  white-space: nowrap;
  font-size: 13px;
  color: var(--text-secondary);
}
.queue-pagination button {
  border: 1px solid var(--border);
  background: white;
  color: var(--text-primary);
  border-radius: 9px;
  padding: 9px 12px;
  min-height: 36px;
  font-size: 13px;
}
.queue-pagination button:disabled {
  opacity: 1;
  color: #64748b;
  background: #f1f5f9;
  border-color: #d9e2ec;
  cursor: not-allowed;
}
@media (max-width: 640px) {
  .queue-pagination {
    flex-direction: column;
    align-items: flex-start;
    padding: 12px 16px;
  }
  .queue-data-note {
    display: none;
  }
}
@media (max-width: 1280px) {
  .request-queue .admin-section-heading h2 {
    font-size: 20px;
  }
}
:global(#app .letter-requests-page .request-queue .queue-table th) {
  background: #ddebf4;
  color: #234b64;
  font-size: 13px;
  font-weight: 700;
  padding: 15px 18px;
  vertical-align: middle;
  border-bottom: 1px solid #c9d8e6;
}
:global(#app .letter-requests-page .request-queue .admin-section-heading h2) {
  font-size: 21px;
}
</style>
