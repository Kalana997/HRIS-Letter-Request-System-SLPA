<script setup>
import AdminIcon from './AdminIcon.vue'
defineProps({ requests: { type: Array, default: () => [] }, loading: Boolean, error: String })
defineEmits(['retry'])
const statusNames = { pending: 'Pending', approved: 'Approved', rejected: 'Rejected' }
function letterNames(letters) {
  return (
    letters
      .map((letter) =>
        typeof letter === 'string' ? letter : letter?.template_name || letter?.letter_type,
      )
      .filter((label) => typeof label === 'string' && label.trim())
      .join(', ') || '—'
  )
}
function dateLabel(value) {
  if (!value) return '—'
  const date = new Date(value)
  return Number.isNaN(date.getTime())
    ? '—'
    : date.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' })
}
</script>
<template>
  <section
    class="admin-surface admin-request-section"
    aria-labelledby="recent-requests-title"
    :aria-busy="loading"
  >
    <div class="admin-section-heading">
      <div>
        <h2 id="recent-requests-title">Recent Letter Requests</h2>
        <p>Your employee request queue at a glance</p>
      </div>
    </div>
    <div class="admin-table-scroll" tabindex="0" role="region" aria-label="Letter requests table">
      <table
        class="admin-request-table"
        :class="{ 'is-empty': !loading && !error && !requests.length }"
      >
        <caption class="admin-sr-only">
          Recent employee letter requests
        </caption>
        <thead>
          <tr>
            <th
              v-for="label in [
                'Tracking ID',
                'Employee',
                'Letter Type',
                'Submitted',
                'Status',
                'Action',
              ]"
              :key="label"
              scope="col"
            >
              {{ label }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="loading">
            <td colspan="6"><p role="status" class="admin-empty">Loading recent requests...</p></td>
          </tr>
          <tr v-else-if="error">
            <td colspan="6">
              <div role="alert" class="admin-empty">
                <h3>Unable to load recent requests.</h3>
                <p>{{ error }}</p>
                <button type="button" class="admin-primary-button" @click="$emit('retry')">
                  Try again
                </button>
              </div>
            </td>
          </tr>
          <tr v-else-if="!requests.length">
            <td colspan="6">
              <div class="admin-empty">
                <span class="admin-empty-icon"><AdminIcon name="document" /></span>
                <h3>No letter requests to display yet.</h3>
                <p>New employee requests will appear here.</p>
              </div>
            </td>
          </tr>
          <template v-else
            ><tr v-for="request in requests" :key="request.id">
              <td>
                <strong class="admin-tracking-id">{{ request.tracking_id }}</strong>
              </td>
              <td>
                {{ request.employee?.full_name || 'Name unavailable'
                }}<small v-if="request.employee?.emp_no" class="employee-number">{{
                  request.employee.emp_no
                }}</small>
              </td>
              <td>{{ letterNames(request.requested_letters) }}</td>
              <td class="request-submitted">
                <time :datetime="request.submitted_at || undefined">{{
                  dateLabel(request.submitted_at)
                }}</time>
              </td>
              <td>
                <span class="request-status" :class="'status-' + request.status">{{
                  statusNames[request.status]
                }}</span>
              </td>
              <td>
                <RouterLink
                  class="admin-text-link admin-view-request"
                  :to="`/admin/requests/${encodeURIComponent(request.id)}`"
                  >View Request</RouterLink
                >
              </td>
            </tr></template
          >
        </tbody>
      </table>
    </div>
  </section>
</template>

<style scoped>
td {
  padding: 18px 26px;
  border-bottom: 1px solid #dbe5ed;
  font-size: 13px;
  vertical-align: top;
}
.employee-number {
  display: block;
  margin-top: 5px;
  color: var(--text-secondary);
}
.request-status {
  display: inline-flex;
  padding: 6px 12px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 700;
  white-space: nowrap;
}
.status-pending {
  color: #926417;
  background: #fff1cd;
  border: 1px solid #ead099;
}
.status-approved {
  color: #23734d;
  background: #ddf3e6;
  border: 1px solid #aad8bc;
}
.status-rejected {
  color: #a13939;
  background: #fbe4e4;
  border: 1px solid #e7b4b4;
}
</style>
